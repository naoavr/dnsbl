<?php
defined('APP_ROOT') || exit;

$db = db();
$alvo = trim((string)($_GET['alvo'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'bloquear') {
        $dominio = (string)($_POST['dominio'] ?? '');
        $cidrs   = array_values(array_filter(array_map('strval', (array)($_POST['cidrs'] ?? []))));
        $motivo  = trim((string)($_POST['motivo'] ?? ''));
        $expErr  = null;
        $exp     = parse_expiry((string)($_POST['expira'] ?? 'nunca'), (string)($_POST['expira_data'] ?? ''), $expErr);
        try {
            [$dominio] = dominio_alvo($dominio);
            // Só se aceitam linhas que a proposta, refeita agora, permite escolher
            $permitidas = [];
            foreach (dominio_proposta($dominio)['linhas'] as $l) {
                if (in_array($l['estado'], ['ok', 'aviso'], true)) {
                    $permitidas[$l['cidr']] = true;
                }
            }
            $cidrs = array_values(array_filter($cidrs, fn ($c) => isset($permitidas[$c])));
            if (!$cidrs) {
                throw new RuntimeException('Escolha pelo menos uma rede ou IP que possa ser bloqueado.');
            }
            if ($motivo === '' || mb_strlen($motivo) > 200) {
                throw new RuntimeException('Indique o motivo (até 200 caracteres).');
            }
            if ($exp === false) {
                throw new RuntimeException($expErr);
            }
            $items = array_map(fn ($c) => ['token' => $c, 'motivo' => $motivo, 'expira' => $exp, 'origem' => 'dominio:' . $dominio], $cidrs);
            // A proposta foi revista: os avisos não pedem nova confirmação; as regras de proteção aplicam-se sempre
            $res = entries_add($db, $items, true);
            if ($res['added']) {
                zone_write_flash();
            }
            log_history('dominio_bloqueado', $dominio, count($res['added']) . ' entradas: ' . implode(', ', array_slice($res['added'], 0, 10)) . (count($res['added']) > 10 ? '…' : ''));
            flash($res['added'] && !$res['pending'] ? 'success' : 'warn', count($res['added']) . " entradas bloqueadas para {$dominio}."
                . ($res['errors'] ? ' Recusadas: ' . implode(' ', array_slice($res['errors'], 0, 3)) : '')
                . ($res['pending'] ? ' Ficaram por bloquear ' . count($res['pending']) . ': ' . implode(' ', array_slice($res['warnings'], 0, 3)) : ''));
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
            redirect(url('dominios', ['alvo' => $dominio]));
        }
        redirect(url('dominios'));
    }

    if ($acao === 'remover_dominio') {
        $dominio = (string)($_POST['dominio'] ?? '');
        $st = $db->prepare("SELECT id, cidr FROM entries WHERE origin = :o AND " . sql_active());
        $st->execute([':o' => 'dominio:' . $dominio, ':now' => now()]);
        $lista = $st->fetchAll();
        if ($lista) {
            zone_mark_dirty();
            $up = $db->prepare('UPDATE entries SET removed_at = ?, removed_by = ?, updated_at = ? WHERE id = ?');
            foreach ($lista as $e) {
                $up->execute([now(), username(), now(), $e['id']]);
                log_history('entrada_removida', $e['cidr'], "Remoção das entradas de {$dominio}");
            }
            zone_write_flash();
        }
        flash('success', count($lista) . " entradas de {$dominio} removidas.");
        redirect(url('dominios'));
    }
}

$prop = null;
$erro = '';
if ($alvo !== '') {
    try {
        $prop = dominio_proposta($alvo);
    } catch (Throwable $e) {
        $erro = $e->getMessage();
    }
}
$estados = [
    'ok'         => ['danger', 'Pode ser bloqueado'],
    'aviso'      => ['warn', 'Confirmar'],
    'fornecedor' => ['ok', 'Fornecedor protegido'],
    'protegido'  => ['ok', 'Protegido'],
    'bloqueado'  => ['neutral', 'Já bloqueado'],
    'grande'     => ['neutral', 'Demasiado grande'],
    'reservado'  => ['neutral', 'Reservado'],
];
$lista = dominios_bloqueados();
?>
<section class="card">
    <header class="card-head">
        <div>
            <h2>Bloquear por domínio ou email</h2>
            <p class="muted">A lista só bloqueia IPs: o domínio é convertido nos servidores de onde envia correio (SPF e MX). Revê a proposta antes de bloquear.</p>
        </div>
    </header>
    <form class="card-body test-form" method="get" action="index.php">
        <input type="hidden" name="p" value="dominios">
        <label class="search search-lg">
            <?= icon('search') ?>
            <input type="text" name="alvo" value="<?= h($alvo) ?>" class="mono" placeholder="Ex.: exemplo-spam.com ou vendas@exemplo-spam.com" aria-label="Domínio ou email" required>
        </label>
        <button class="btn btn-primary" type="submit">Analisar</button>
    </form>
    <?php if ($erro !== ''): ?>
        <div class="card-body"><div class="alert alert-error"><?= h($erro) ?></div></div>
    <?php endif; ?>
</section>

<?php if ($prop): $escolhiveis = count(array_filter($prop['linhas'], fn ($l) => in_array($l['estado'], ['ok', 'aviso'], true))); ?>
<form class="card" method="post" action="<?= h(url('dominios')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="acao" value="bloquear">
    <input type="hidden" name="dominio" value="<?= h($prop['dominio']) ?>">
    <header class="card-head">
        <div>
            <h2 class="mono"><?= h($prop['dominio']) ?></h2>
            <p class="muted">
                <?= $prop['tem_spf'] ? 'Com SPF' : 'Sem SPF' ?> · <?= $prop['mx'] ? 'MX: ' . h(implode(', ', $prop['mx'])) : 'sem MX' ?>
                · <?= count($prop['linhas']) ?> redes ou IPs encontrados
            </p>
        </div>
    </header>
    <div class="card-body form-stack">
        <?php if ($prop['email'] !== ''): ?>
            <p class="note note-warn">Bloquear por IP não bloqueia só <?= h($prop['email']) ?>: bloqueia tudo o que esses servidores enviam, incluindo outros remetentes.</p>
        <?php endif; ?>
        <?php if (!$prop['linhas']): ?>
            <p class="empty">Não foi encontrado nenhum servidor de envio para este domínio (sem SPF nem MX).</p>
        <?php elseif ($escolhiveis === 0): ?>
            <p class="note note-ok">Nada a bloquear: todos os servidores deste domínio estão protegidos ou já bloqueados. Se envia por um fornecedor partilhado (por exemplo Google ou Microsoft), não pode ser bloqueado por IP.</p>
        <?php else: ?>
            <p class="muted small">Atenção a domínios em alojamento partilhado: o IP pode ser usado por muitos outros domínios. Veja o nome reverso (PTR) antes de escolher.</p>
        <?php endif; ?>
    </div>
    <?php if ($prop['linhas']): ?>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th></th><th>IP ou rede</th><th>Origem</th><th>Nome reverso</th><th>Estado</th><th>Detalhe</th></tr></thead>
            <tbody>
            <?php foreach ($prop['linhas'] as $i => $l): [$tom, $rot] = $estados[$l['estado']] ?? ['neutral', $l['estado']]; $pode = in_array($l['estado'], ['ok', 'aviso'], true); ?>
                <tr>
                    <td><?php if ($pode): ?><input type="checkbox" name="cidrs[]" value="<?= h($l['cidr']) ?>"<?= $l['escolher'] ? ' checked' : '' ?> aria-label="Escolher <?= h($l['cidr']) ?>"><?php endif; ?></td>
                    <td class="mono nowrap"><?= h($l['cidr']) ?><?= $l['ips'] > 1 ? '<div class="muted small">' . h(fmt_num($l['ips'])) . ' endereços</div>' : '' ?></td>
                    <td class="small"><?= h($l['via']) ?></td>
                    <td class="mono small"><?= h($l['ptr'] !== '' ? $l['ptr'] : ($l['ips'] === 1 ? '—' : '')) ?></td>
                    <td><span class="badge badge-<?= h($tom) ?>"><?= h($rot) ?></span></td>
                    <td class="cell-wrap small"><?= h($l['detalhe']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($escolhiveis): ?>
    <div class="card-body form-stack">
        <div class="field-row">
            <label class="field field-grow"><span>Motivo</span><input type="text" name="motivo" maxlength="200" value="<?= h('Spam de ' . ($prop['email'] !== '' ? $prop['email'] : $prop['dominio'])) ?>" required></label>
            <label class="field">
                <span>Expiração</span>
                <select name="expira" data-expiry>
                    <?php foreach (expiry_options() as $k => $v): ?><option value="<?= h($k) ?>"<?= $k === '30d' ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="field" data-expiry-date hidden><span>Data</span><input type="date" name="expira_data" min="<?= h(date('Y-m-d', strtotime('+1 day'))) ?>"></label>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= icon('ban') ?>Bloquear os escolhidos</button>
            <span class="muted small">As entradas ficam ligadas a <?= h($prop['dominio']) ?>. Os IPs mudam: use «Resolver de novo» de vez em quando.</span>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</form>
<?php endif; ?>

<section class="card">
    <header class="card-head"><div><h2>Domínios bloqueados</h2><p class="muted">Entradas criadas a partir de um domínio</p></div></header>
    <div class="table-wrap">
        <?php if (!$lista): ?>
            <p class="empty pad">Ainda não há domínios bloqueados.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Domínio</th><th class="right">Entradas ativas</th><th class="right">Total</th><th>Última</th><th class="right">Ações</th></tr></thead>
            <tbody>
            <?php foreach ($lista as $d): ?>
                <tr>
                    <td class="mono"><a href="<?= h(url('entradas', ['q' => 'dominio:' . $d['dominio'], 'estado' => 'todas'])) ?>"><?= h($d['dominio']) ?></a></td>
                    <td class="right"><?= (int)$d['ativas'] ?></td>
                    <td class="right"><?= (int)$d['total'] ?></td>
                    <td class="nowrap"><?= h(fmt_dt($d['ultima'])) ?></td>
                    <td class="right nowrap">
                        <a class="btn btn-ghost btn-sm" href="<?= h(url('dominios', ['alvo' => $d['dominio']])) ?>"><?= icon('refresh') ?>Resolver de novo</a>
                        <?php if ((int)$d['ativas'] > 0): ?>
                        <form method="post" action="<?= h(url('dominios')) ?>" class="inline" data-confirm="Remover as <?= (int)$d['ativas'] ?> entradas ativas de <?= h($d['dominio']) ?>?">
                            <?= csrf_field() ?><input type="hidden" name="acao" value="remover_dominio"><input type="hidden" name="dominio" value="<?= h($d['dominio']) ?>">
                            <button class="icon-btn icon-btn-danger" type="submit" title="Remover entradas" aria-label="Remover entradas de <?= h($d['dominio']) ?>"><?= icon('trash') ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</section>
