<?php
/*
 * DNSBL v2.11 — exportação da zona para os servidores rbldnsd (modelo "pull").
 * O token (Definições) é enviado no cabeçalho X-DNSBL-Token.
 * Por compatibilidade com a v1.0 ainda é aceite em ?token=, mas fica nos registos do servidor web.
 */
declare(strict_types=1);

define('DNSBL_NO_SESSION', true);
require __DIR__ . '/app/bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (upd_em_curso()) {
    http_response_code(503);
    header('Retry-After: 30');
    exit("Em atualização.\n");
}

// Desligada por omissão (v2.7): com a zona escrita localmente pelo backoffice não é precisa.
// Ativa-se em Definições → Exportação da zona.
if (setting('export_ativo') !== '1') {
    http_response_code(404);
    exit("Exportação desligada.\n");
}

$expected = setting('export_token');
$token    = (string)($_SERVER['HTTP_X_DNSBL_TOKEN'] ?? $_GET['token'] ?? '');
if ($expected === '' || !hash_equals($expected, $token)) {
    http_response_code(403);
    exit("Acesso negado.\n");
}

$allowed = array_filter(array_map('trim', preg_split('/\R/', setting('export_allowed_ips'))));
if ($allowed) {
    $ip  = ip2long(client_ip());
    $ok  = false;
    foreach ($allowed as $a) {
        $r = ip_parse($a);
        if ($r && $ip !== false && $ip >= $r['start'] && $ip <= $r['end']) {
            $ok = true;
            break;
        }
    }
    if (!$ok) {
        http_response_code(403);
        exit("IP sem autorização.\n");
    }
}

// Tarefas automáticas: os servidores DNS chamam este endereço de minuto a minuto,
// por isso as expirações e a verificação dos servidores correm sem cron.
try {
    run_periodic_tasks();
} catch (Throwable $e) {
    error_log('DNSBL tarefas: ' . $e->getMessage());
}

$file = setting('zone_file');
if ($file === '' || !is_file($file)) {
    http_response_code(503);
    exit("A zona ainda não foi gerada.\n");
}

clearstatcache(true, $file);
$mtime = (int)filemtime($file);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

$since = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
if ($since !== '' && ($t = strtotime($since)) !== false && $t >= $mtime) {
    http_response_code(304);
    exit;
}

header('Content-Type: text/plain; charset=us-ascii');
header('Content-Length: ' . filesize($file));
readfile($file);
