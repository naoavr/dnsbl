<?php
defined('APP_ROOT') || exit;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'criar') {
    try {
        $f = copia_manual();
        log_history('copia_criada', basename($f), 'Cópia manual');
        flash('success', 'Cópia criada: ' . basename($f) . '.');
    } catch (Throwable $e) {
        log_history('copia_falhou', 'cópia manual', $e->getMessage());
        flash('error', $e->getMessage());
    }
    redirect(url('copias'));
}

$lista  = copias_lista();
$codigo = upd_backups();
$erro   = setting('copia_erro');
?>
<?php if ($erro !== ''): ?>
    <div class="alert alert-error">A última cópia diária falhou: <?= h($erro) ?></div>
<?php endif; ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Base de dados</h2>
                <p class="muted">Lista, protegidos, histórico, utilizadores e definições</p>
            </div>
            <form method="post" action="<?= h(url('copias')) ?>">
                <?= csrf_field() ?><input type="hidden" name="acao" value="criar">
                <button class="btn btn-soft btn-sm" type="submit"><?= icon('plus') ?>Criar cópia agora</button>
            </form>
        </header>
        <div class="table-wrap">
            <?php if (!$lista): ?>
                <p class="empty pad">Ainda não há cópias. A primeira cópia diária é criada automaticamente nos próximos minutos.</p>
            <?php else: ?>
            <table class="table">
                <thead><tr><th>Data</th><th>Tipo</th><th>Tamanho</th><th>Ficheiro</th><th class="right">Transferir</th></tr></thead>
                <tbody>
                <?php foreach ($lista as $c): ?>
                    <tr>
                        <td class="nowrap"><?= h(fmt_dt($c['date'])) ?></td>
                        <td><?= h($c['tipo']) ?></td>
                        <td class="nowrap"><?= h(fmt_bytes($c['size'])) ?></td>
                        <td class="mono small"><?= h($c['file']) ?></td>
                        <td class="right"><a class="btn btn-ghost btn-sm" href="<?= h(url('transferir', ['f' => $c['file']])) ?>"><?= icon('download') ?>Transferir</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head"><div><h2>Como funciona</h2></div></header>
        <div class="card-body">
            <dl class="stats">
                <div><dt>Cópia diária</dt><dd><?= setting('copia_diaria_em') !== '' ? 'Última: ' . h(fmt_dt(setting('copia_diaria_em'), false)) : 'Ainda não feita' ?></dd></div>
                <div><dt>Diárias guardadas</dt><dd><?= COPIAS_DIARIAS ?> dias</dd></div>
                <div><dt>Manuais guardadas</dt><dd><?= COPIAS_MANUAIS ?></dd></div>
                <div><dt>Antes de atualizações</dt><dd><?= UPD_KEEP_BACKUPS ?></dd></div>
                <div><dt>Pasta</dt><dd class="mono small">data/copias/</dd></div>
            </dl>
            <p class="muted small">As cópias ficam no próprio servidor. Transfira regularmente uma cópia para fora dele, para o caso de o servidor se perder.</p>
            <p class="muted small">Para repor uma cópia: pare o site, substitua <code>data/dnsbl.sqlite</code> pelo ficheiro transferido (e apague <code>dnsbl.sqlite-wal</code> e <code>dnsbl.sqlite-shm</code>, se existirem) e volte a abrir o site.</p>
        </div>
    </section>
</div>

<section class="card">
    <header class="card-head">
        <div>
            <h2>Código da plataforma</h2>
            <p class="muted">Criadas antes de cada atualização; repõem-se em Atualizações</p>
        </div>
    </header>
    <div class="table-wrap">
        <?php if (!$codigo): ?>
            <p class="empty pad">Ainda não há cópias do código.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Versão</th><th>Data</th><th>Tamanho</th><th>Ficheiro</th><th class="right">Transferir</th></tr></thead>
            <tbody>
            <?php foreach ($codigo as $b): ?>
                <tr>
                    <td>v<?= h($b['version']) ?></td>
                    <td class="nowrap"><?= h(fmt_dt($b['date'])) ?></td>
                    <td class="nowrap"><?= h(fmt_bytes($b['size'])) ?></td>
                    <td class="mono small"><?= h($b['file']) ?></td>
                    <td class="right"><a class="btn btn-ghost btn-sm" href="<?= h(url('transferir', ['f' => $b['file']])) ?>"><?= icon('download') ?>Transferir</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</section>
