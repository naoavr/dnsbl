<?php
defined('APP_ROOT') || exit;

$db = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'nome') {
    $ip   = (string)($_POST['ip'] ?? '');
    $nome = mb_substr(trim((string)($_POST['nome'] ?? '')), 0, 60);
    $db->prepare('UPDATE usage_sources SET name = ? WHERE ip = ?')->execute([$nome, $ip]);
    flash('success', "Nome de {$ip} guardado.");
    redirect(url('utilizacao'));
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'processar') {
    try {
        $n = utilizacao_processar();
        flash('success', "Lidas {$n} consultas novas.");
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect(url('utilizacao'));
}

$disp = consultas_disponivel();
$h24  = date('Y-m-d H:00', strtotime('-23 hours'));
$d7   = date('Y-m-d', strtotime('-6 days'));

$tot = $db->prepare('SELECT COALESCE(SUM(queries),0) q, COALESCE(SUM(listed),0) b, COUNT(DISTINCT source) f FROM usage_hour WHERE hour >= ?');
$tot->execute([$h24]);
$t24 = $tot->fetch();
$tot->execute([$d7 . ' 00:00']);
$t7 = $tot->fetch();

// Série por hora (48 h) e por dia (30 dias)
$serie = function (string $sql, array $chaves) use ($db): array {
    $v = array_fill_keys($chaves, 0);
    foreach ($db->query($sql) as $r) {
        if (array_key_exists($r['k'], $v)) {
            $v[$r['k']] = (int)$r['q'];
        }
    }
    return $v;
};
$horas = [];
for ($i = 47; $i >= 0; $i--) {
    $horas[] = date('Y-m-d H:00', strtotime("-{$i} hours"));
}
$sh = $serie("SELECT hour k, SUM(queries) q FROM usage_hour WHERE hour >= '{$horas[0]}' GROUP BY hour", $horas);
$dias = [];
for ($i = 29; $i >= 0; $i--) {
    $dias[] = date('Y-m-d', strtotime("-{$i} days"));
}
$sd = $serie("SELECT substr(hour,1,10) k, SUM(queries) q FROM usage_hour WHERE hour >= '{$dias[0]} 00:00' GROUP BY k", $dias);

$fontes = $db->prepare('SELECT s.ip, s.name, s.ptr, s.last_seen, COALESCE(SUM(u.queries),0) q, COALESCE(SUM(u.listed),0) b
    FROM usage_sources s LEFT JOIN usage_hour u ON u.source = s.ip AND u.hour >= ?
    GROUP BY s.ip ORDER BY q DESC, s.last_seen DESC LIMIT 50');
$fontes->execute([$d7 . ' 00:00']);
$fontes = $fontes->fetchAll();

$topBloq = $db->prepare('SELECT ip, SUM(queries) q FROM usage_ip WHERE day >= ? AND listed > 0 GROUP BY ip ORDER BY q DESC LIMIT 15');
$topBloq->execute([$d7]);
$topBloq = $topBloq->fetchAll();
$topLivres = $db->prepare('SELECT ip, SUM(queries) q FROM usage_ip WHERE day >= ? GROUP BY ip HAVING SUM(listed) = 0 ORDER BY q DESC LIMIT 15');
$topLivres->execute([$d7]);
$topLivres = $topLivres->fetchAll();
$pct = (int)$t24['q'] > 0 ? round($t24['b'] / $t24['q'] * 100, 1) : 0;
?>
<?php if (!$disp): ?>
    <div class="alert alert-warn">O registo de consultas do servidor DNS ainda não existe (<code><?= h(consultas_log()) ?></code>).
        Volte a correr o instalador do servidor (v2.6 ou superior) para o ativar.</div>
<?php endif; ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div><h2>Consultas por hora</h2><p class="muted">Últimas 48 horas</p></div>
            <form method="post" action="<?= h(url('utilizacao')) ?>">
                <?= csrf_field() ?><input type="hidden" name="acao" value="processar">
                <button class="btn btn-soft btn-sm" type="submit"<?= $disp ? '' : ' disabled' ?>><?= icon('refresh') ?>Atualizar</button>
            </form>
        </header>
        <div class="card-body chart-wrap">
            <?= chart_line(array_values($sh), array_map(fn ($x) => substr($x, 11, 2) . 'h', $horas), 'Consultas por hora') ?>
        </div>
    </section>
    <section class="card card-feature">
        <div class="feature-body">
            <h2>Consultas nas últimas 24 horas</h2>
            <div class="feature-number"><?= h(fmt_num($t24['q'])) ?></div>
            <p><?= h(fmt_num($t24['b'])) ?> bloqueadas (<?= h(str_replace('.', ',', (string)$pct)) ?>%) · <?= (int)$t24['f'] ?> <?= (int)$t24['f'] === 1 ? 'fonte' : 'fontes' ?></p>
            <p class="small" style="margin-top:8px">7 dias: <?= h(fmt_num($t7['q'])) ?> consultas, <?= h(fmt_num($t7['b'])) ?> bloqueadas</p>
            <?php if (setting('consultas_em') !== ''): ?><p class="small">Lido em <?= h(fmt_dt(setting('consultas_em'))) ?></p><?php endif; ?>
        </div>
        <?= chart_spark(array_values($sd)) ?>
    </section>
</div>

<section class="card">
    <header class="card-head">
        <div><h2>Quem consulta</h2><p class="muted">Últimos 7 dias. A fonte é o servidor que faz a pergunta: o próprio servidor de correio, ou o resolver DNS que ele usa.</p></div>
    </header>
    <div class="table-wrap">
        <?php if (!$fontes): ?>
            <p class="empty pad">Ainda não há consultas registadas.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>IP</th><th>Nome</th><th>Nome reverso (PTR)</th><th class="right">Consultas</th><th class="right">Bloqueadas</th><th>Última</th></tr></thead>
            <tbody>
            <?php foreach ($fontes as $f): ?>
                <tr>
                    <td class="mono nowrap"><?= h($f['ip']) ?></td>
                    <td>
                        <form method="post" action="<?= h(url('utilizacao')) ?>" class="nome-fonte">
                            <?= csrf_field() ?><input type="hidden" name="acao" value="nome"><input type="hidden" name="ip" value="<?= h($f['ip']) ?>">
                            <input type="text" name="nome" value="<?= h($f['name']) ?>" placeholder="Ex.: gaia" maxlength="60" aria-label="Nome de <?= h($f['ip']) ?>">
                            <button class="icon-btn" type="submit" title="Guardar" aria-label="Guardar nome"><?= icon('edit') ?></button>
                        </form>
                    </td>
                    <td class="mono small"><?= h($f['ptr'] !== '' ? $f['ptr'] : '…') ?></td>
                    <td class="right"><?= h(fmt_num($f['q'])) ?></td>
                    <td class="right"><?= h(fmt_num($f['b'])) ?></td>
                    <td class="nowrap"><?= h(fmt_dt($f['last_seen'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</section>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head"><div><h2>IPs bloqueados que tentaram enviar</h2><p class="muted">Últimos 7 dias — bloqueios efetivos</p></div></header>
        <div class="table-wrap">
            <?php if (!$topBloq): ?>
                <p class="empty pad">Nenhum IP da lista tentou enviar correio nos últimos 7 dias.</p>
            <?php else: ?>
            <table class="table">
                <thead><tr><th>IP</th><th class="right">Tentativas</th><th class="right">Ver</th></tr></thead>
                <tbody>
                <?php foreach ($topBloq as $r): ?>
                    <tr><td class="mono"><?= h($r['ip']) ?></td><td class="right"><?= h(fmt_num($r['q'])) ?></td>
                        <td class="right"><a class="btn btn-ghost btn-sm" href="<?= h(url('testar', ['ip' => $r['ip']])) ?>">Testar</a></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>
    <section class="card">
        <header class="card-head"><div><h2>IPs não listados mais consultados</h2><p class="muted">Candidatos a análise</p></div></header>
        <div class="table-wrap">
            <?php if (!$topLivres): ?>
                <p class="empty pad">Sem dados.</p>
            <?php else: ?>
            <table class="table">
                <thead><tr><th>IP</th><th class="right">Consultas</th><th class="right">Ação</th></tr></thead>
                <tbody>
                <?php foreach ($topLivres as $r): $pv = fornecedor_de_ip($r['ip']); ?>
                    <tr>
                        <td class="mono"><?= h($r['ip']) ?><?= $pv ? '<div class="muted small">' . h($pv['name']) . '</div>' : '' ?></td>
                        <td class="right"><?= h(fmt_num($r['q'])) ?></td>
                        <td class="right"><?= $pv ? '<span class="badge badge-ok">Fornecedor</span>'
                            : '<a class="btn btn-ghost btn-sm" href="' . h(url('entradas', ['bloquear' => $r['ip']])) . '">Bloquear…</a>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>
</div>
