<?php
/*
 * DNSBL v2.11 — trocar a chave dos segredos (config/segredos.key)
 * Uso (com o utilizador do PHP): sudo -u UTILIZADOR_PHP php bin/rodar-chave.php
 *
 * Decifra todos os segredos (palavras-passe SMTP e POP3, token do GitHub, chaves TOTP) com a chave atual,
 * gera uma chave nova e volta a cifrar tudo numa só transação. A chave antiga fica em
 * config/segredos.key.anterior: apague-a quando confirmar que está tudo bem (e guarde a nova em lugar seguro).
 * Útil depois de uma cópia do servidor ter saído para fora, ou de alguém com acesso ter saído.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Só pode ser executado na linha de comandos.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';
cli_require_data_owner();

$f = segredos_ficheiro();
if (!is_file($f) || segredos_chave() === null) {
    fwrite(STDERR, "Não há chave dos segredos legível em {$f}.\n");
    exit(1);
}
if ($il = segredos_ilegiveis()) {
    fwrite(STDERR, 'Há segredos que já não se leem com a chave atual (' . implode(', ', $il) . "). Resolva isso antes de trocar a chave.\n");
    exit(1);
}

// Bloqueio das tarefas: a tarefa cron não lê segredos durante a troca
$lock = fopen(APP_ROOT . '/data/.tarefas.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX)) {
    fwrite(STDERR, "Não foi possível obter o bloqueio das tarefas.\n");
    exit(1);
}

$db   = db();
$nova = random_bytes(32);
$trocada = false;
$db->exec('BEGIN IMMEDIATE');
try {
    $n = 0;
    $st = $db->prepare('UPDATE settings SET value = ? WHERE key = ?');
    foreach (SEGREDOS_CHAVES as $k) {
        $v = (string)$db->query('SELECT value FROM settings WHERE key = ' . $db->quote($k))->fetchColumn();
        if ($v === '') {
            continue;
        }
        $st->execute([segredo_cifrar_com(segredo_decifrar($v), $nova), $k]);
        $n++;
    }
    $su = $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?');
    foreach ($db->query("SELECT id, totp_secret FROM users WHERE totp_secret <> ''")->fetchAll() as $u) {
        $su->execute([segredo_cifrar_com(segredo_decifrar((string)$u['totp_secret']), $nova), $u['id']]);
        $n++;
    }
    // Grava a chave nova (0600) antes de confirmar a transação; a antiga fica guardada
    $tmp = $f . '.nova.' . bin2hex(random_bytes(4));
    $antes = umask(0077);
    $ok = file_put_contents($tmp, base64_encode($nova) . "\n") !== false;
    umask($antes);
    if (!$ok || !copy($f, $f . '.anterior') || !chmod($f . '.anterior', 0600) || !rename($tmp, $f)) {
        @unlink($tmp);
        throw new RuntimeException('Não foi possível gravar a chave nova em config/.');
    }
    $trocada = true;
    $db->exec('COMMIT');
} catch (Throwable $e) {
    $db->exec('ROLLBACK');
    if ($trocada) {
        @copy($f . '.anterior', $f); // a base de dados ficou como estava: a chave também
    }
    fwrite(STDERR, 'Falhou: ' . $e->getMessage() . "\nNada foi alterado.\n");
    exit(1);
} finally {
    flock($lock, LOCK_UN);
}
log_history('definicoes_alteradas', 'chave dos segredos', "Chave trocada na linha de comandos ({$n} segredos cifrados de novo)", 'sistema');
echo "Chave trocada: {$n} segredos cifrados de novo.\n";
echo "A chave antiga ficou em config/segredos.key.anterior: apague-a quando confirmar que está tudo bem.\n";
echo "Guarde a chave nova em lugar seguro (Cópias → Transferir a chave dos segredos).\n";
