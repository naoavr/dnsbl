<?php
defined('APP_ROOT') || exit;
/** @var array $PAGE */
/** @var string $CONTENT */
$user    = current_user();
$nav     = $PAGE['nav'] ?? '';
$zoneErr = setting('last_generated_error');
$zoneAt  = setting('last_generated_at');
$dnsBad  = dns_health_problems();

$navLink = function (string $route, string $label, string $icon, string $extra = '') use ($nav): string {
    $active = $nav === $route ? ' is-active' : '';
    $aria   = $nav === $route ? ' aria-current="page"' : '';
    return '<a class="nav-link' . $active . '" href="' . h(url($route)) . '"' . $aria . '>'
        . icon($icon) . '<span>' . h($label) . '</span>' . $extra . '</a>';
};

$activeCount = (function (): int {
    $st = db()->prepare('SELECT COUNT(*) FROM entries WHERE ' . sql_active());
    $st->execute([':now' => now()]);
    return (int)$st->fetchColumn();
})();
?><!doctype html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#13293d">
<title><?= h($PAGE['title']) ?> · <?= h($GLOBALS['CONFIG']['brand'] ?? 'DNSBL') ?> DNSBL</title>
<link rel="stylesheet" href="assets/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body class="app">
<aside class="sidebar" id="sidebar">
    <div class="sidebar-top">
        <a class="brand" href="<?= h(url('painel')) ?>"><?= brand_mark() ?></a>
        <button class="icon-btn sidebar-close" type="button" data-close-sidebar aria-label="Fechar menu"><?= icon('close') ?></button>
    </div>
    <nav class="nav" aria-label="Navegação principal">
        <div class="nav-group">Geral</div>
        <?= $navLink('painel', 'Painel', 'home') ?>

        <div class="nav-group">Lista negra</div>
        <?= $navLink('entradas', 'Entradas', 'ban', '<span class="nav-count">' . h(fmt_num($activeCount)) . '</span>') ?>
        <?= $navLink('dominios', 'Por domínio', 'globe') ?>
        <?php $den = den_pendentes(); ?>
        <?= $navLink('denuncias', 'Denúncias', 'mail', $den ? '<span class="nav-count nav-count-alerta">' . h((string)$den) . '</span>' : '') ?>
        <?= $navLink('protegidos', 'Protegidos', 'shield') ?>
        <?= $navLink('fornecedores', 'Fornecedores', 'building') ?>
        <?php $pend = pub_pedidos_pendentes(); ?>
        <?= $navLink('pedidos', 'Pedidos de remoção', 'inbox', $pend ? '<span class="nav-count nav-count-alerta">' . h((string)$pend) . '</span>' : '') ?>

        <div class="nav-group">Ferramentas</div>
        <?= $navLink('testar', 'Testar IP', 'search') ?>
        <?= $navLink('utilizacao', 'Utilização', 'chart') ?>
        <?= $navLink('origem', 'Origem', 'globe') ?>
        <?= $navLink('historico', 'Histórico', 'history') ?>

    </nav>
</aside>
<div class="sidebar-backdrop" data-close-sidebar></div>

<div class="main">
    <header class="topbar">
        <button class="icon-btn menu-btn" type="button" data-toggle-sidebar aria-label="Abrir menu" aria-controls="sidebar" aria-expanded="false"><?= icon('menu') ?></button>
        <div class="page-heading">
            <div class="crumb"><?= h($PAGE['group']) ?></div>
            <h1><?= h($PAGE['title']) ?></h1>
        </div>
        <div class="top-actions">
            <?php if ($zoneErr !== ''): ?>
                <a class="pill pill-status is-error" href="<?= h(url('definicoes')) ?>" title="<?= h($zoneErr) ?>"><span class="dot"></span>Erro na zona</a>
            <?php elseif ($dnsBad): ?>
                <a class="pill pill-status is-warn" href="<?= h(url('definicoes')) ?>" title="<?= h(implode('; ', array_column($dnsBad, 'host'))) ?>"><span class="dot"></span>DNS com problemas</a>
            <?php elseif ($zoneAt === ''): ?>
                <a class="pill pill-status is-warn" href="<?= h(url('definicoes')) ?>"><span class="dot"></span>Zona por gerar</a>
            <?php else: ?>
                <a class="pill pill-status is-ok" href="<?= h(url('definicoes')) ?>" title="Gerada em <?= h(fmt_dt($zoneAt)) ?>"><span class="dot"></span>Zona atualizada</a>
            <?php endif; ?>
            <?php if ($novaVersao = gh_update_available()): ?>
                <a class="pill pill-status is-warn" href="<?= h(url('atualizacoes')) ?>"><span class="dot"></span>Nova versão v<?= h($novaVersao) ?></a>
            <?php endif; ?>
            <span class="pill pill-version">v<?= h(APP_VERSION) ?></span>
            <span class="top-date"><?= h(date('d/m/Y')) ?></span>
            <?php
            // Sistema: no canto superior direito (v2.9), em vez da barra lateral
            $sistema = [
                'definicoes'   => ['Definições', 'settings'],
                'utilizadores' => ['Utilizadores', 'users'],
                'alertas'      => ['Alertas', 'bell'],
                'ssl'          => ['Certificado SSL', 'lock'],
                'copias'       => ['Cópias', 'database'],
                'atualizacoes' => ['Atualizações', 'download'],
            ];
            $atual     = (string)($PAGE['route'] ?? '');
            $emSistema = isset($sistema[$atual]);
            ?>
            <div class="user-menu menu-sistema">
                <button class="pill<?= $emSistema ? ' is-active' : '' ?>" type="button" data-user-menu aria-haspopup="true" aria-expanded="false" aria-label="Definições e sistema">
                    <?= icon('settings') ?><span class="menu-sistema-txt">Definições</span><?= icon('chevron', 'icon icon-sm') ?>
                </button>
                <div class="dropdown" role="menu">
                    <?php foreach ($sistema as $pg => [$rot, $ic]): ?>
                        <a role="menuitem" href="<?= h(url($pg)) ?>"<?= $atual === $pg ? ' class="is-current" aria-current="page"' : '' ?>><?= icon($ic) ?><?= h($rot) ?></a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="user-menu">
                <button class="pill user-btn" type="button" data-user-menu aria-haspopup="true" aria-expanded="false">
                    <span class="avatar"><?= h(mb_strtoupper(mb_substr($user['username'], 0, 1))) ?></span>
                    <span class="user-name"><?= h($user['username']) ?></span><?= icon('chevron', 'icon icon-sm') ?>
                </button>
                <div class="dropdown" role="menu">
                    <a role="menuitem" href="<?= h(url('conta')) ?>"><?= icon('key') ?>Palavra-passe e verificação</a>
                    <a role="menuitem" href="<?= h(url('logout', ['t' => csrf_token()])) ?>"><?= icon('logout') ?>Terminar sessão</a>
                </div>
            </div>
        </div>
    </header>

    <?php $fl = flashes(); if ($fl): ?>
    <div class="flashes">
        <?php foreach ($fl as [$type, $msg]): ?>
            <div class="alert alert-<?= h($type) ?>" role="status"><?= h($msg) ?></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <main class="content">
        <?= $CONTENT ?>
    </main>
</div>
<script src="assets/app.js?v=<?= h(APP_VERSION) ?>"></script>
</body>
</html>
