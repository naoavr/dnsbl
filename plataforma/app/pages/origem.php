<?php
defined('APP_ROOT') || exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'atualizar') {
    // A transferência demora: fica para as tarefas automáticas (no minuto seguinte)
    setting_set('origem_pedido', '1');
    flash('success', 'Atualização pedida. Os dados de origem são descarregados no próximo minuto, pelas tarefas automáticas.');
    redirect(url('origem'));
}

$fonteIn   = $_GET['fonte'] ?? '';
$periodoIn = $_GET['periodo'] ?? '';
$fonte   = is_string($fonteIn) && isset(ORIGEM_FONTES[$fonteIn]) ? $fonteIn : 'bloqueios';
$periodo = is_string($periodoIn) && isset(ORIGEM_PERIODOS[$periodoIn]) ? $periodoIn : '30d';
$info    = origem_info();
$erro    = setting('origem_erro');
$e       = $info ? origem_estatisticas($fonte, $periodo) : null;

$unidade = match ($fonte) {
    'bloqueios' => ['tentativa bloqueada', 'tentativas bloqueadas'],
    'denuncias' => ['denúncia', 'denúncias'],
    default     => ['entrada', 'entradas'],
};
$descr = match ($fonte) {
    'bloqueios' => 'Ligações de IPs listados aos vossos servidores de correio, recusadas pela lista (registo de consultas).',
    'denuncias' => 'Denúncias recebidas por email, pelo IP de origem do spam.',
    default     => 'IPs e redes acrescentados à lista (manualmente, por domínio, por denúncia ou importação).',
};
$link = fn (array $q) => url('origem', $q + ['fonte' => $fonte, 'periodo' => $periodo]);
$top  = 12;
?>
<section class="card">
    <header class="card-head card-head-filters">
        <nav class="tabs" aria-label="Dados">
            <?php foreach (ORIGEM_FONTES as $k => $v): ?>
                <a class="tab<?= $k === $fonte ? ' is-active' : '' ?>" href="<?= h($link(['fonte' => $k])) ?>"><?= h($v) ?></a>
            <?php endforeach; ?>
        </nav>
        <nav class="tabs" aria-label="Período">
            <?php foreach (ORIGEM_PERIODOS as $k => $v): ?>
                <a class="tab<?= $k === $periodo ? ' is-active' : '' ?>" href="<?= h($link(['periodo' => $k])) ?>"><?= h($v) ?></a>
            <?php endforeach; ?>
        </nav>
    </header>
    <div class="card-body">
        <p class="muted"><?= h($descr) ?>
        <?php if ($fonte === 'bloqueios' && in_array($periodo, ['12m', 'tudo'], true)): ?>
            O registo por IP consultado é guardado <?= (int)UTIL_IPS_GUARDADOS ?> dias: neste período só aparecem os últimos <?= (int)UTIL_IPS_GUARDADOS ?> dias.
        <?php endif; ?></p>
    </div>
</section>

<?php if (!$info): ?>
<div class="alert alert-<?= $erro !== '' ? 'error' : 'warn' ?>">
    <?= $erro !== ''
        ? 'Não foi possível descarregar os dados de origem: ' . h($erro)
        : 'Os dados de origem (país e rede) ainda não foram descarregados. As tarefas automáticas fazem-no no próximo minuto; também pode pedir abaixo.' ?>
</div>
<?php else: ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div><h2>Evolução</h2><p class="muted"><?= h(ucfirst($unidade[1])) ?> por <?= in_array($periodo, ['12m', 'tudo'], true) ? 'mês' : 'dia' ?></p></div>
        </header>
        <div class="card-body chart-wrap">
            <?= chart_line($e['serie'][1], $e['serie'][0], 'Evolução') ?>
        </div>
    </section>
    <section class="card card-feature">
        <div class="feature-body">
            <h2><?= h(ORIGEM_FONTES[$fonte]) ?> · <?= h(ORIGEM_PERIODOS[$periodo]) ?></h2>
            <div class="feature-number"><?= h(fmt_num($e['total'])) ?></div>
            <p><?= h($e['total'] === 1 ? $unidade[0] : $unidade[1]) ?> · <?= h(fmt_num($e['ips'])) ?> <?= $e['ips'] === 1 ? 'IP ou rede' : 'IPs ou redes' ?></p>
            <p class="small mt-8"><?= h(fmt_num(count($e['paises']))) ?> <?= count($e['paises']) === 1 ? 'país' : 'países' ?> · <?= h(fmt_num(count($e['redes']))) ?> <?= count($e['redes']) === 1 ? 'rede' : 'redes' ?><?= $e['sem_origem'] ? ' · ' . h(fmt_num($e['sem_origem'])) . ' sem origem conhecida' : '' ?></p>
        </div>
    </section>
</div>

<div class="grid grid-origem">
    <section class="card">
        <header class="card-head"><div><h2>Países</h2><p class="muted">Os <?= $top ?> com mais <?= h($unidade[1]) ?></p></div></header>
        <div class="card-body">
            <?php if (!$e['paises']): ?>
                <p class="empty">Sem dados neste período.</p>
            <?php else: $max = max($e['paises']); ?>
            <ul class="bars">
                <?php foreach (array_slice($e['paises'], 0, $top, true) as $cc => $n): ?>
                    <li>
                        <span class="bar-label" title="<?= h(pais_nome((string)$cc)) ?>"><span class="cc"><?= h($cc !== '' ? (string)$cc : '—') ?></span><?= h(pais_nome((string)$cc)) ?></span>
                        <span class="bar-track"><span class="bar-fill <?= barra_classe($n / $max) ?>"></span></span>
                        <span class="bar-value" title="<?= h(round($n / max(1, $e['total']) * 100, 1) . '%') ?>"><?= h(fmt_num($n)) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </section>
    <section class="card">
        <header class="card-head"><div><h2>Redes (operadores)</h2><p class="muted">As <?= $top ?> com mais <?= h($unidade[1]) ?> · número de rede (ASN) e operador</p></div></header>
        <div class="card-body">
            <?php if (!$e['redes']): ?>
                <p class="empty">Sem dados neste período.</p>
            <?php else: $max = max(array_column($e['redes'], 'n')); ?>
            <ul class="bars">
                <?php foreach (array_slice($e['redes'], 0, $top, true) as $asn => $r): ?>
                    <li>
                        <span class="bar-label" title="AS<?= (int)$asn ?> <?= h($r['operador']) ?> (<?= h(pais_nome($r['pais'])) ?>)"><span class="cc"><?= h($r['pais'] !== '' ? $r['pais'] : '—') ?></span><span class="mono small">AS<?= (int)$asn ?></span> <?= h($r['operador']) ?></span>
                        <span class="bar-track"><span class="bar-fill <?= barra_classe($r['n'] / $max) ?>"></span></span>
                        <span class="bar-value"><?= h(fmt_num($r['n'])) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </section>
</div>
<?php endif; ?>

<section class="card">
    <header class="card-head">
        <div>
            <h2>Dados de origem</h2>
            <p class="muted">País e rede de cada IP, do <a href="https://iptoasn.com/" rel="noopener" target="_blank">iptoasn.com</a>. Ficam neste servidor e são atualizados automaticamente a cada <?= (int)ORIGEM_DIAS ?> dias; nenhum IP é enviado a terceiros.</p>
        </div>
        <form method="post" action="<?= h(url('origem')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="atualizar">
            <button class="btn btn-soft btn-sm" type="submit"<?= setting('origem_pedido') === '1' ? ' disabled' : '' ?>><?= icon('refresh') ?><?= setting('origem_pedido') === '1' ? 'Atualização pedida' : 'Atualizar agora' ?></button>
        </form>
    </header>
    <div class="card-body">
        <dl class="stats">
            <div><dt>Última atualização</dt><dd><?= $info ? h(fmt_dt($info['atualizado'])) : '<span class="muted">nunca</span>' ?></dd></div>
            <div><dt>Intervalos de IPs</dt><dd><?= $info ? h(fmt_num($info['redes'])) : '—' ?></dd></div>
            <div><dt>Operadores (ASN)</dt><dd><?= $info ? h(fmt_num($info['operadores'])) : '—' ?></dd></div>
            <?php if ($erro !== ''): ?><div><dt>Último erro</dt><dd class="cell-wrap small"><?= h($erro) ?></dd></div><?php endif; ?>
        </dl>
    </div>
</section>
