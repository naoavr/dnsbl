<?php
defined('APP_ROOT') || exit;
$db = db();
$id = (int)($_GET['id'] ?? 0);
$st = $db->prepare('SELECT * FROM entries WHERE id = ?');
$st->execute([$id]);
$e = $st->fetch();
if (!$e) {
    flash('error', 'Entrada não encontrada.');
    redirect(url('entradas'));
}

$errors = [];
$form   = ['motivo' => $e['reason'], 'expira' => 'manter', 'expira_data' => ''];
$status = entry_status($e);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'guardar') {
    $form = [
        'motivo'      => trim((string)($_POST['motivo'] ?? '')),
        'expira'      => (string)($_POST['expira'] ?? 'manter'),
        'expira_data' => (string)($_POST['expira_data'] ?? ''),
    ];
    if ($form['motivo'] === '') {
        $errors[] = 'Indique o motivo.';
    } elseif (mb_strlen($form['motivo']) > 200) {
        $errors[] = 'O motivo pode ter no máximo 200 caracteres.';
    }
    $expires = $e['expires_at'];
    if ($status !== 'ativa' && $form['expira'] !== 'manter') {
        // Mudar a expiração de uma entrada inativa reativá-la-ia sem as verificações de «Reativar»
        $errors[] = 'Esta entrada não está ativa. Para voltar a bloqueá-la use «Reativar» na lista de entradas.';
    } elseif ($form['expira'] !== 'manter') {
        $err = null;
        $expires = parse_expiry($form['expira'], $form['expira_data'], $err);
        if ($expires === false) {
            $errors[] = $err;
        }
    }
    if (!$errors) {
        $changes = [];
        if ($form['motivo'] !== $e['reason']) {
            $changes[] = 'motivo: «' . $form['motivo'] . '»';
        }
        if ($expires !== $e['expires_at']) {
            $changes[] = 'expiração: ' . ($expires ? fmt_dt($expires) : 'não expira');
        }
        if ($changes) {
            zone_mark_dirty();
            $db->prepare('UPDATE entries SET reason = ?, expires_at = ?, expired_logged = CASE WHEN ? THEN 0 ELSE expired_logged END, updated_at = ? WHERE id = ?')
               ->execute([$form['motivo'], $expires, $expires !== $e['expires_at'] ? 1 : 0, now(), $id]);
            log_history('entrada_editada', $e['cidr'], implode('; ', $changes));
            zone_write_flash();
            flash('success', "{$e['cidr']} foi atualizado.");
        }
        redirect(url('entradas', ['q' => $e['cidr'], 'estado' => 'todas']));
    }
}

$r      = ['start' => (int)$e['ip_start'], 'end' => (int)$e['ip_end']];
$count  = ip_count($r);
$ptr    = $count === 1 ? ip_ptr($e['cidr']) : null;

$st = $db->prepare('SELECT * FROM history WHERE target = ? ORDER BY id DESC LIMIT 30');
$st->execute([$e['cidr']]);
$hist = $st->fetchAll();
?>
<p><a class="back-link" href="<?= h(url('entradas')) ?>"><?= icon('back', 'icon icon-sm') ?>Voltar às entradas</a></p>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2 class="mono"><?= h($e['cidr']) ?></h2>
                <p class="muted"><?= h(fmt_num($count)) ?> <?= $count === 1 ? 'endereço' : 'endereços' ?></p>
            </div>
            <?= status_badge($status) ?>
        </header>
        <form class="card-body form-stack" method="post" action="<?= h(url('entrada', ['id' => $id])) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="acao" value="guardar">
            <?php if ($errors): ?>
                <div class="alert alert-error"><ul><?php foreach ($errors as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <label class="field">
                <span>Motivo</span>
                <input type="text" name="motivo" maxlength="200" value="<?= h($form['motivo']) ?>" required>
            </label>
            <?php if ($status === 'ativa'): ?>
            <div class="field-row">
                <label class="field">
                    <span>Expiração</span>
                    <select name="expira" data-expiry>
                        <option value="manter"<?= $form['expira'] === 'manter' ? ' selected' : '' ?>>Manter (<?= $e['expires_at'] ? h(fmt_dt($e['expires_at'])) : 'não expira' ?>)</option>
                        <?php foreach (expiry_options() as $k => $v): ?>
                            <option value="<?= h($k) ?>"<?= $form['expira'] === $k ? ' selected' : '' ?>><?= h($v) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field" data-expiry-date<?= $form['expira'] === 'data' ? '' : ' hidden' ?>>
                    <span>Data</span>
                    <input type="date" name="expira_data" value="<?= h($form['expira_data']) ?>" min="<?= h(date('Y-m-d', strtotime('+1 day'))) ?>">
                </label>
            </div>
            <?php else: ?>
                <input type="hidden" name="expira" value="manter">
                <p class="note note-warn">Esta entrada não está ativa, por isso só o motivo pode ser alterado. Para voltar a bloqueá-la use «Reativar» na lista de entradas.</p>
            <?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Guardar alterações</button>
                <a class="btn btn-ghost" href="<?= h(url('entradas')) ?>">Cancelar</a>
            </div>
        </form>
    </section>

    <section class="card">
        <header class="card-head"><div><h2>Detalhes</h2></div></header>
        <div class="card-body">
            <dl class="stats">
                <div><dt>Adicionado</dt><dd><?= h(fmt_dt($e['created_at'])) ?> · <?= h($e['created_by']) ?></dd></div>
                <?php if ($e['updated_at']): ?><div><dt>Última alteração</dt><dd><?= h(fmt_dt($e['updated_at'])) ?></dd></div><?php endif; ?>
                <?php if ($e['removed_at']): ?><div><dt>Removido</dt><dd><?= h(fmt_dt($e['removed_at'])) ?> · <?= h($e['removed_by']) ?></dd></div><?php endif; ?>
                <div><dt>Primeiro endereço</dt><dd class="mono"><?= h(long2ip($r['start'])) ?></dd></div>
                <div><dt>Último endereço</dt><dd class="mono"><?= h(long2ip($r['end'])) ?></dd></div>
                <?php if ($count === 1): ?><div><dt>Nome reverso (PTR)</dt><dd class="mono"><?= h($ptr ?? 'sem PTR') ?></dd></div><?php endif; ?>
            </dl>
            <p><a class="btn btn-soft btn-sm" href="<?= h(url('testar', ['ip' => long2ip($r['start'])])) ?>"><?= icon('search') ?>Testar na zona</a></p>
        </div>
    </section>
</div>

<section class="card">
    <header class="card-head"><div><h2>Histórico deste intervalo</h2></div></header>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Data</th><th>Ação</th><th>Detalhes</th><th>Utilizador</th></tr></thead>
            <tbody>
            <?php foreach ($hist as $x): ?>
                <tr>
                    <td class="nowrap"><?= h(fmt_dt($x['created_at'])) ?></td>
                    <td><span class="badge badge-<?= h(history_tone($x['action'])) ?>"><?= h(history_label($x['action'])) ?></span></td>
                    <td class="cell-wrap"><?= h($x['details']) ?></td>
                    <td><?= h($x['username']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
