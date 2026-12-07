<?php
/*
 * DNSBL v2.9 — verificação em dois passos (TOTP, RFC 6238)
 *
 * Códigos de 6 dígitos, períodos de 30 segundos, HMAC-SHA1 (compatível com Google Authenticator,
 * Microsoft Authenticator, Aegis, 1Password, Bitwarden…). Aceita o período anterior e o seguinte
 * (relógios ligeiramente desacertados) e nunca aceita duas vezes o mesmo código.
 * A chave de cada utilizador fica cifrada na base de dados (segredos.php).
 */
defined('APP_ROOT') || exit;

const TOTP_PERIODO = 30;
const TOTP_DIGITOS = 6;
const TOTP_JANELA  = 1;

function base32_codificar(string $bin): string
{
    $alf = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $g) {
        $out .= $alf[bindec(str_pad($g, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function base32_descodificar(string $b32): string
{
    $alf = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[\s=-]+/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $p = strpos($alf, $c);
        if ($p === false) {
            return '';
        }
        $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** Chave nova (160 bits), em base32. */
function totp_nova_chave(): string
{
    return base32_codificar(random_bytes(20));
}

function totp_codigo(string $chaveB32, int $contador): string
{
    $k = base32_descodificar($chaveB32);
    $h = hash_hmac('sha1', pack('N2', 0, $contador), $k, true);
    $o = ord($h[19]) & 0x0F;
    $n = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % (10 ** TOTP_DIGITOS)), TOTP_DIGITOS, '0', STR_PAD_LEFT);
}

/**
 * Verifica um código. Devolve o contador usado (para impedir a reutilização) ou null.
 * $ultimo: último contador aceite para este utilizador; códigos desse período ou anteriores são recusados.
 */
function totp_verificar(string $chaveB32, string $codigo, int $ultimo = 0): ?int
{
    $codigo = preg_replace('/\D/', '', $codigo);
    if ($chaveB32 === '' || strlen($codigo) !== TOTP_DIGITOS) {
        return null;
    }
    $agora = intdiv(time(), TOTP_PERIODO);
    for ($i = -TOTP_JANELA; $i <= TOTP_JANELA; $i++) {
        $c = $agora + $i;
        if ($c <= $ultimo) {
            continue;
        }
        if (hash_equals(totp_codigo($chaveB32, $c), $codigo)) {
            return $c;
        }
    }
    return null;
}

/** Endereço otpauth:// para a aplicação de autenticação (código QR). */
function totp_uri(string $chaveB32, string $utilizador): string
{
    $emissor = 'DNSBL ' . (string)($GLOBALS['CONFIG']['brand'] ?? '3rhost');
    return 'otpauth://totp/' . rawurlencode($emissor . ':' . $utilizador)
        . '?secret=' . $chaveB32 . '&issuer=' . rawurlencode($emissor)
        . '&algorithm=SHA1&digits=' . TOTP_DIGITOS . '&period=' . TOTP_PERIODO;
}

/** Chave TOTP (decifrada) de um utilizador com a verificação ativa, ou ''. */
function totp_chave_utilizador(array $u): string
{
    if ((int)($u['totp_ativo'] ?? 0) !== 1) {
        return '';
    }
    return segredo_decifrar((string)($u['totp_secret'] ?? ''));
}

/** Verifica o código de um utilizador e regista-o como usado. */
function totp_validar_utilizador(PDO $db, array $u, string $codigo): bool
{
    $c = totp_verificar(totp_chave_utilizador($u), $codigo, (int)($u['totp_ultimo'] ?? 0));
    if ($c === null) {
        return false;
    }
    // Só aceita se ninguém usou entretanto este período (duas sessões ao mesmo tempo)
    $st = $db->prepare('UPDATE users SET totp_ultimo = ? WHERE id = ? AND totp_ultimo < ?');
    $st->execute([$c, (int)$u['id'], $c]);
    return $st->rowCount() === 1;
}

function totp_obrigatorio(): bool
{
    return setting('totp_obrigatorio') === '1';
}
