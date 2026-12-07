<?php
defined('APP_ROOT') || exit;

/** Entradas ativas que abrangem o intervalo (deixam de estar omitidas quando a proteção sai). */
function protegido_entradas_dentro(PDO $db, array $p): array
{
    $st = $db->prepare('SELECT cidr FROM entries WHERE ' . sql_active() . ' AND ip_start <= :e AND ip_end >= :s ORDER BY ip_start LIMIT 50');
    $st->execute([':now' => now(), ':s' => $p['ip_start'], ':e' => $p['ip_end']]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

$db     = db();
$errors = [];
$form   = ['cidr' => '', 'descricao' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'adicionar') {
        $form = [
            'cidr'      => trim((string)($_POST['cidr'] ?? '')),
            'descricao' => trim((string)($_POST['descricao'] ?? '')),
        ];
        $err = null;
        $r = ip_parse($form['cidr'], $err);
        if (!$r) {
            $errors[] = $err;
        } elseif ($r['prefix'] < 8) {
            $errors[] = 'O intervalo é demasiado grande (máximo /8).';
        } elseif (!empty($r['adjusted'])) {
            $errors[] = "«{$form['cidr']}» tem bits de máquina: a rede correspondente é {$r['cidr']} (" . fmt_num(ip_count($r)) . ' endereços). Escreva-a assim para confirmar, ou use /32 para um só IP.';
        }
        if ($form['descricao'] === '') {
            $errors[] = 'Indique uma descrição, por exemplo «Nó zeus» ou «Gmail».';
        } elseif (mb_strlen($form['descricao']) > 120) {
            $errors[] = 'A descrição pode ter no máximo 120 caracteres.';
        }
        if (!$errors) {
            $st = $db->prepare('SELECT origem FROM protected WHERE cidr = ?');
            $st->execute([$r['cidr']]);
            $jaExiste = $st->fetchColumn();
            if ($jaExiste === 'remocao') {
                // Era uma exceção por pedido de remoção: passa a proteção manual (permanente)
                $db->prepare("UPDATE protected SET origem = 'manual', description = ?, created_at = ?, created_by = ? WHERE cidr = ?")
                   ->execute([$form['descricao'], now(), username(), $r['cidr']]);
                log_history('protegido_adicionado', $r['cidr'], $form['descricao'] . ' (era exceção por pedido de remoção)');
                flash('success', "{$r['cidr']} passou a proteção manual: deixa de ser retirado se voltar a ser bloqueado.");
                redirect(url('protegidos'));
            } elseif ($jaExiste !== false) {
                $errors[] = "{$r['cidr']} já está protegido.";
            }
        }
        if (!$errors) {
            zone_mark_dirty();
            $db->prepare('INSERT INTO protected (cidr, ip_start, ip_end, description, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)')
               ->execute([$r['cidr'], $r['start'], $r['end'], $form['descricao'], now(), username()]);
            log_history('protegido_adicionado', $r['cidr'], $form['descricao']);

            $st = $db->prepare('SELECT COUNT(*) FROM entries WHERE ' . sql_active() . ' AND ip_start <= :e AND ip_end >= :s');
            $st->execute([':now' => now(), ':s' => $r['start'], ':e' => $r['end']]);
            $hit = (int)$st->fetchColumn();

            zone_write_flash();
            flash('success', "{$r['cidr']} está protegido e nunca será publicado na zona."
                . ($hit ? " {$hit} " . ($hit === 1 ? 'entrada ativa abrange' : 'entradas ativas abrangem') . ' este intervalo; os endereços protegidos deixam de ser bloqueados.' : ''));
            redirect(url('protegidos'));
        }
    }

    if ($acao === 'servidores') {
        $erro = null;
        $pad = servidores_padroes_validar((string)($_POST['den_servidores'] ?? ''), $erro);
        if ($pad === null) {
            flash('error', $erro);
        } else {
            setting_set('den_servidores', $pad);
            log_history('definicoes_alteradas', 'servidores próprios', $pad);
            flash('success', 'Servidores próprios guardados.');
        }
        redirect(url('protegidos'));
    }

    if ($acao === 'remover') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $db->prepare('SELECT * FROM protected WHERE id = ?');
        $st->execute([$id]);
        if ($p = $st->fetch()) {
            zone_mark_dirty();
            $db->prepare('DELETE FROM protected WHERE id = ?')->execute([$id]);
            log_history('protegido_removido', $p['cidr'], $p['description']);
            zone_write_flash();
            $voltam = protegido_entradas_dentro($db, $p);
            flash('success', "{$p['cidr']} deixou de estar protegido."
                . ($voltam ? ' ' . count($voltam) . (count($voltam) === 1 ? ' entrada volta a ser publicada: ' : ' entradas voltam a ser publicadas: ') . implode(', ', array_slice($voltam, 0, 10)) . (count($voltam) > 10 ? ', …' : '') . '.' : ''));
        }
        redirect(url('protegidos'));
    }
}

$rows = $db->query('SELECT * FROM protected ORDER BY ip_start')->fetchAll();
?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Intervalos protegidos</h2>
                <p class="muted">Nunca são publicados na zona, mesmo que estejam dentro de uma entrada bloqueada</p>
            </div>
        </header>
        <div class="table-wrap">
            <?php if (!$rows): ?>
                <p class="empty pad">Nenhum intervalo protegido. Comece pelos IPs dos seus servidores de correio e de DNS.</p>
            <?php else: ?>
            <table class="table">
                <thead><tr><th>IP ou rede</th><th>Descrição</th><th>Adicionado</th><th class="right">Ações</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $p): ?>
                    <tr>
                        <td class="mono nowrap"><?= h($p['cidr']) ?></td>
                        <td class="cell-wrap"><?= h($p['description']) ?><?php if (($p['origem'] ?? 'manual') === 'remocao'): ?> <span class="badge badge-neutral" title="Criada ao aprovar um pedido de remoção. É retirada se o IP voltar a ser bloqueado.">Pedido de remoção</span><?php endif; ?></td>
                        <td class="nowrap"><?= h(fmt_dt($p['created_at'])) ?><div class="muted small"><?= h($p['created_by']) ?></div></td>
                        <td class="right">
                            <form method="post" action="<?= h(url('protegidos')) ?>" class="inline" data-confirm="Retirar a proteção de <?= h($p['cidr']) ?>?<?php $nv = count(protegido_entradas_dentro($db, $p)); ?><?= $nv ? ' ' . ($nv >= 50 ? '50 ou mais' : $nv) . ($nv === 1 ? ' entrada ativa abrange-o e passa' : ' entradas ativas abrangem-no e passam') . ' a bloqueá-lo.' : ' Nenhuma entrada ativa o abrange.' ?>">
                                <?= csrf_field() ?><input type="hidden" name="acao" value="remover"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <button class="icon-btn icon-btn-danger" type="submit" title="Retirar proteção" aria-label="Retirar proteção de <?= h($p['cidr']) ?>"><?= icon('trash') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head">
            <div>
                <h2>Proteger</h2>
                <p class="muted">Um IP ou uma rede</p>
            </div>
        </header>
        <form class="card-body form-stack" method="post" action="<?= h(url('protegidos')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="acao" value="adicionar">
            <?php if ($errors): ?>
                <div class="alert alert-error"><ul><?php foreach ($errors as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <label class="field">
                <span>IP ou rede</span>
                <input type="text" name="cidr" class="mono" value="<?= h($form['cidr']) ?>" placeholder="Ex.: 185.12.64.0/24" required>
            </label>
            <label class="field">
                <span>Descrição</span>
                <input type="text" name="descricao" maxlength="120" value="<?= h($form['descricao']) ?>" placeholder="Ex.: Nó zeus" required>
            </label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"><?= icon('shield') ?>Proteger</button>
            </div>
        </form>

        <form class="card-body form-stack borda-topo" method="post" action="<?= h(url('protegidos')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="servidores">
            <h3 class="form-section">Servidores próprios</h3>
            <label class="field">
                <span>Nomes dos meus servidores</span>
                <input type="text" name="den_servidores" class="mono" value="<?= h(setting('den_servidores')) ?>" placeholder="*.3rhost.pt">
                <small>Um IP cujo nome reverso corresponda a estes nomes (e esse nome aponte de volta para o mesmo IP) nunca é bloqueado, mesmo que não esteja na lista acima. Aceita * e vários nomes separados por espaços. Também é usado nas Denúncias.</small>
            </label>
            <div class="form-actions"><button class="btn btn-ghost" type="submit">Guardar</button></div>
        </form>
    </section>
</div>
