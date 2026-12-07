<?php
/*
 * DNSBL v2.9 — cifra dos segredos guardados na base de dados
 *
 * As palavras-passe SMTP e POP3, o token do GitHub e as chaves TOTP ficam cifrados na
 * base de dados. A chave está em config/segredos.key, fora de data/: as cópias da base
 * de dados (Cópias, atualizações) não a levam, e as cópias do código também não.
 *
 * Para repor uma cópia da base de dados noutro servidor é preciso copiar também
 * config/segredos.key; sem ela, os segredos ficam vazios e têm de ser escritos de novo.
 *
 * Formato: «enc:v1:» + base64(nonce + texto cifrado) — libsodium (secretbox, XSalsa20-Poly1305),
 * ou AES-256-GCM pelo OpenSSL quando o sodium não existe («enc:g1:»).
 */
defined('APP_ROOT') || exit;

const SEGREDOS_CHAVES = ['smtp_pass', 'den_pass', 'github_token'];

function segredos_ficheiro(): string
{
    return APP_ROOT . '/config/segredos.key';
}

/** Chave de 32 bytes; criada na primeira utilização (permissões 0600, dono = utilizador do site). */
function segredos_chave(): ?string
{
    static $chave = null;
    if ($chave !== null) {
        return $chave;
    }
    $f = segredos_ficheiro();
    if (!is_file($f)) {
        $nova = base64_encode(random_bytes(32));
        $tmp  = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $fh   = @fopen($tmp, 'x');
        if ($fh === false) {
            return null; // config/ sem permissão de escrita
        }
        fwrite($fh, $nova . "\n");
        fclose($fh);
        @chmod($tmp, 0600);
        @link($tmp, $f); // se outro processo a criou entretanto, fica a dele
        @unlink($tmp);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($f, (int)fileowner(dirname($f))); // criada pelo root: passa para o dono do site
            @chgrp($f, (int)filegroup(dirname($f)));
        }
    }
    $bin = base64_decode(trim((string)@file_get_contents($f)), true);
    if ($bin === false || strlen($bin) !== 32) {
        return null;
    }
    return $chave = $bin;
}

function segredo_cifrado(string $v): bool
{
    return str_starts_with($v, 'enc:v1:') || str_starts_with($v, 'enc:g1:');
}

function segredo_cifrar(string $texto): string
{
    if ($texto === '' || segredo_cifrado($texto)) {
        return $texto;
    }
    $k = segredos_chave();
    if ($k === null) {
        return $texto; // sem chave: fica como estava (o Painel avisa)
    }
    if (function_exists('sodium_crypto_secretbox')) {
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'enc:v1:' . base64_encode($n . sodium_crypto_secretbox($texto, $n, $k));
    }
    $n   = random_bytes(12);
    $tag = '';
    $c   = openssl_encrypt($texto, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $n, $tag);
    return 'enc:g1:' . base64_encode($n . $tag . $c);
}

/** Devolve o texto decifrado; '' se a chave não existir ou não for a mesma. */
function segredo_decifrar(string $v): string
{
    if (!segredo_cifrado($v)) {
        return $v; // valor antigo, ainda por cifrar
    }
    $k   = segredos_chave();
    $bin = base64_decode(substr($v, 7), true);
    if ($k === null || $bin === false) {
        return '';
    }
    if (str_starts_with($v, 'enc:v1:')) {
        if (!function_exists('sodium_crypto_secretbox_open') || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $n = substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $r = sodium_crypto_secretbox_open(substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $n, $k);
        return $r === false ? '' : $r;
    }
    if (strlen($bin) <= 28) {
        return '';
    }
    $r = openssl_decrypt(substr($bin, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($bin, 0, 12), substr($bin, 12, 16));
    return $r === false ? '' : $r;
}

/** Há segredos guardados que não se conseguem decifrar (ex.: base de dados reposta sem a chave)? */
function segredos_ilegiveis(): array
{
    $out = [];
    foreach (SEGREDOS_CHAVES as $k) {
        $v = (string)(settings_all()[$k] ?? '');
        if ($v !== '' && segredo_cifrado($v) && segredo_decifrar($v) === '') {
            $out[] = $k;
        }
    }
    $n = (int)db()->query("SELECT COUNT(*) FROM users WHERE totp_secret <> ''")->fetchColumn();
    if ($n > 0) {
        foreach (db()->query("SELECT totp_secret FROM users WHERE totp_secret <> ''")->fetchAll(PDO::FETCH_COLUMN) as $s) {
            if (segredo_decifrar((string)$s) === '') {
                $out[] = 'totp';
                break;
            }
        }
    }
    return $out;
}

/** Cifra os segredos que ainda estão em texto simples (atualização a partir de versões anteriores). */
function segredos_migrar(PDO $pdo): void
{
    if (segredos_chave() === null) {
        return;
    }
    $st = $pdo->prepare('UPDATE settings SET value = ? WHERE key = ?');
    foreach ($pdo->query("SELECT key, value FROM settings WHERE key IN ('" . implode("','", SEGREDOS_CHAVES) . "')") as $row) {
        $v = (string)$row['value'];
        if ($v !== '' && !segredo_cifrado($v)) {
            $st->execute([segredo_cifrar($v), $row['key']]);
        }
    }
}
