<?php
/*
 * DNSBL v2.9 — desativar a verificação em dois passos de um utilizador (ex.: telemóvel perdido)
 * Uso (com o utilizador do PHP): sudo -u UTILIZADOR_PHP php bin/desativar-2fa.php <utilizador>
 * Também termina as sessões abertas desse utilizador.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Só pode ser executado na linha de comandos.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';
cli_require_data_owner();

$user = $argv[1] ?? '';
if ($user === '') {
    fwrite(STDERR, "Uso: php bin/desativar-2fa.php <utilizador>\n");
    exit(1);
}
$db = db();
$st = $db->prepare('SELECT id, totp_ativo FROM users WHERE username = ?');
$st->execute([$user]);
$u = $st->fetch();
if (!$u) {
    fwrite(STDERR, "O utilizador «{$user}» não existe.\n");
    exit(1);
}
if ((int)$u['totp_ativo'] !== 1) {
    echo "«{$user}» não tem a verificação em dois passos ativa.\n";
    exit(0);
}
$db->prepare("UPDATE users SET totp_secret = '', totp_ativo = 0, totp_ultimo = 0, session_ver = session_ver + 1 WHERE id = ?")->execute([$u['id']]);
log_history('totp_desativado', $user, 'Na linha de comandos; sessões abertas terminadas');
echo "Verificação em dois passos de «{$user}» desativada. As sessões abertas foram terminadas.\n";
if (totp_obrigatorio()) {
    echo "Atenção: é obrigatória para todos; «{$user}» terá de a ativar de novo ao entrar.\n";
}
