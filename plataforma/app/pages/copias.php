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

// Transferir a chave dos segredos (v2.11): sem ela, as cópias da base de dados não servem sozinhas noutro servidor
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'chave') {
    reauth_exigir('copias', 'transferir a chave dos segredos');
    $kf = APP_ROOT . '/config/segredos.key';
    if (!is_file($kf) || is_link($kf)) {
        flash('error', 'A chave dos segredos (config/segredos.key) não existe.');
        redirect(url('copias'));
    }
    log_history('copia_transferida', 'segredos.key', 'Chave dos segredos transferida');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="segredos.key"');
    header('Content-Length: ' . filesize($kf));
    header('Cache-Control: no-store');
    readfile($kf);
    exit;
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
            <p class="muted small"><strong>Guarde também, uma vez e em lugar seguro, a chave dos segredos</strong> (<code>config/segredos.key</code>): sem ela, as palavras-passe SMTP e POP3, o token do GitHub e as chaves da verificação em dois passos de uma cópia não se conseguem ler.</p>
            <p class="muted small">Para repor uma cópia: pare o site e a tarefa cron (<code>/etc/cron.d/dnsbl</code>), substitua <code>data/dnsbl.sqlite</code> pelo ficheiro transferido (e apague <code>dnsbl.sqlite-wal</code> e <code>dnsbl.sqlite-shm</code>, se existirem), copie a <code>segredos.key</code> de origem para <code>config/</code> se for outro servidor, e volte a ligar o site e a tarefa cron. A zona é gerada de novo automaticamente.</p>
            <form method="post" action="<?= h(url('copias')) ?>" data-confirm="Transferir a chave dos segredos? Guarde-a num lugar seguro: quem a tiver, com uma cópia da base de dados, lê as palavras-passe guardadas.">
                <?= csrf_field() ?><input type="hidden" name="acao" value="chave">
                <button class="btn btn-soft btn-sm" type="submit"><?= icon('download') ?>Transferir a chave dos segredos</button>
            </form>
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
