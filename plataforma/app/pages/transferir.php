<?php
defined('APP_ROOT') || exit;
/** Transferência de uma cópia de segurança (só para utilizadores com sessão). */

$f = copia_caminho((string)($_GET['f'] ?? ''));
if ($f === null) {
    http_response_code(404);
    exit('Cópia não encontrada.');
}
log_history('copia_transferida', basename($f), 'Transferida por ' . username());
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . basename($f) . '"');
header('Content-Length: ' . filesize($f));
header('Cache-Control: no-store');
readfile($f);
