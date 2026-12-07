<?php
defined('APP_ROOT') || exit;
$db   = db();
$tipo = (string)($_GET['tipo'] ?? '');
$q    = trim((string)($_GET['q'] ?? ''));
$pg   = max(1, min(1000000, (int)($_GET['pg'] ?? 1)));
$per  = 50;
$labels = history_labels();

$where = [];
$params = [];
if ($tipo !== '' && isset($labels[$tipo])) {
    $where[] = 'action = :tipo';
    $params[':tipo'] = $tipo;
} else {
    $tipo = '';
}
if ($q !== '') {
    $where[] = "(target LIKE :q ESCAPE '\\' OR details LIKE :q ESCAPE '\\' OR username LIKE :q ESCAPE '\\')";
    $params[':q'] = '%' . addcslashes($q, '%_\\') . '%';
}
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$st = $db->prepare("SELECT COUNT(*) FROM history {$sqlWhere}");
$st->execute($params);
$total = (int)$st->fetchColumn();
$pg = min($pg, max(1, (int)ceil($total / $per)));

$st = $db->prepare("SELECT * FROM history {$sqlWhere} ORDER BY id DESC LIMIT {$per} OFFSET " . (($pg - 1) * $per));
$st->execute($params);
$rows = $st->fetchAll();
?>
<section class="card">
    <header class="card-head card-head-filters">
        <form class="filters" method="get" action="index.php">
            <input type="hidden" name="p" value="historico">
            <label class="search">
                <?= icon('search') ?>
                <input type="search" name="q" value="<?= h($q) ?>" placeholder="Procurar IP, detalhe ou utilizador" aria-label="Procurar">
            </label>
            <select name="tipo" aria-label="Tipo de ação" data-envia-ao-mudar>
                <option value="">Todas as ações</option>
                <?php foreach ($labels as $k => $v): ?>
                    <option value="<?= h($k) ?>"<?= $tipo === $k ? ' selected' : '' ?>><?= h($v) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
        <span class="muted count"><?= h(fmt_num($total)) ?> <?= $total === 1 ? 'registo' : 'registos' ?></span>
    </header>
    <div class="table-wrap">
        <?php if (!$rows): ?>
            <p class="empty pad">Nenhum registo corresponde aos filtros.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Data</th><th>Ação</th><th>Alvo</th><th>Detalhes</th><th>Utilizador</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td class="nowrap"><?= h(fmt_dt($r['created_at'])) ?></td>
                    <td><span class="badge badge-<?= h(history_tone($r['action'])) ?>"><?= h(history_label($r['action'])) ?></span></td>
                    <td class="mono"><?= h($r['target']) ?></td>
                    <td class="cell-wrap"><?= h($r['details']) ?></td>
                    <td><?= h($r['username']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?= pagination($total, $pg, $per, 'historico', array_filter(['q' => $q, 'tipo' => $tipo])) ?>
</section>
