<?php
defined('APP_ROOT') || exit;
/** Exportação da lista em CSV (separador ; e UTF-8 com BOM, para abrir no Excel). */

$estado = (string)($_GET['estado'] ?? 'ativas');
$db = db();
$where = $estado === 'todas' ? '1' : sql_active();
$st = $db->prepare("SELECT * FROM entries WHERE {$where} ORDER BY ip_start, ip_end");
$st->execute($estado === 'todas' ? [] : [':now' => now()]);

$nome = 'dnsbl-lista-' . ($estado === 'todas' ? 'todas-' : '') . date('Ymd-His') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $nome . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, ['ip_ou_rede', 'motivo', 'estado', 'adicionado_em', 'adicionado_por', 'expira_em', 'removido_em'], ';', '"', '');
$labels = ['ativa' => 'bloqueada', 'expirada' => 'expirada', 'removida' => 'removida'];
foreach ($st as $e) {
    fputcsv($out, [
        $e['cidr'],
        csv_cell((string)$e['reason']),
        $labels[entry_status($e)] ?? entry_status($e),
        (string)$e['created_at'],
        csv_cell((string)$e['created_by']),
        (string)($e['expires_at'] ?? ''),
        (string)($e['removed_at'] ?? ''),
    ], ';', '"', '');
}
fclose($out);
log_history('lista_exportada', $nome, $estado === 'todas' ? 'Todas as entradas' : 'Entradas bloqueadas');
