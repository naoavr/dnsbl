<?php
/*
 * DNSBL v2.9 — criar um utilizador ou redefinir a palavra-passe
 * Uso (com o utilizador do PHP): sudo -u UTILIZADOR_PHP php bin/criar-admin.php <utilizador>
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Só pode ser executado na linha de comandos.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';
cli_require_data_owner();

$user = $argv[1] ?? '';
if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $user)) {
    fwrite(STDERR, "Uso: php bin/criar-admin.php <utilizador>\n(3 a 32 caracteres: letras, números, ponto, hífen ou _)\n");
    exit(1);
}

function ask(string $prompt): string
{
    echo $prompt;
    $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : true;
    if ($tty) { @shell_exec('stty -echo 2>/dev/null'); }
    $v = rtrim((string)fgets(STDIN), "\r\n");
    if ($tty) { @shell_exec('stty echo 2>/dev/null'); }
    echo "\n";
    return $v;
}

$p1 = ask('Palavra-passe (mínimo 10 caracteres): ');
$p2 = ask('Repetir palavra-passe: ');
if (mb_strlen($p1) < 10) {
    fwrite(STDERR, "A palavra-passe tem de ter pelo menos 10 caracteres.\n");
    exit(1);
}
if ($p1 !== $p2) {
    fwrite(STDERR, "As palavras-passe não coincidem.\n");
    exit(1);
}

$db = db();
$st = $db->prepare('SELECT id FROM users WHERE username = ?');
$st->execute([$user]);
$hash = password_hash($p1, PASSWORD_DEFAULT);

$sc = $db->prepare('SELECT username FROM users WHERE lower(username) = lower(?) AND username <> ?');
$sc->execute([$user, $user]);
if (!($id = $st->fetchColumn()) && ($outro = $sc->fetchColumn()) !== false) {
    fwrite(STDERR, "Já existe o utilizador «{$outro}» (só muda em maiúsculas/minúsculas). Use esse nome.\n");
    exit(1);
}
if ($id) {
    // Termina também as sessões abertas deste utilizador (v2.7)
    $db->prepare('UPDATE users SET password_hash = ?, session_ver = session_ver + 1 WHERE id = ?')->execute([$hash, $id]);
    log_history('palavra_passe_alterada', $user, 'Redefinida na linha de comandos; sessões abertas terminadas');
    echo "Palavra-passe de «{$user}» redefinida. As sessões abertas deste utilizador foram terminadas.\n";
} else {
    $db->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)')->execute([$user, $hash, now()]);
    log_history('utilizador_criado', $user, 'Criado na linha de comandos');
    echo "Utilizador «{$user}» criado.\n";
}
