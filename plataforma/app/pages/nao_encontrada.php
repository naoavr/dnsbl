<?php
defined('APP_ROOT') || exit;
?>
<section class="card">
    <header class="card-head">
        <div>
            <h2>Esta página não existe</h2>
            <p class="muted">O endereço pode estar incompleto ou a página pode ter mudado de nome.</p>
        </div>
    </header>
    <div class="card-body form-actions">
        <a class="btn btn-primary" href="<?= h(url('painel')) ?>"><?= icon('home') ?>Ir para o Painel</a>
        <a class="btn btn-ghost" href="<?= h(url('entradas')) ?>"><?= icon('ban') ?>Entradas</a>
        <a class="btn btn-ghost" href="<?= h(url('testar')) ?>"><?= icon('search') ?>Testar IP</a>
    </div>
</section>
