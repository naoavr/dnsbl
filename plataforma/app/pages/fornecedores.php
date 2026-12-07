<?php
defined('APP_ROOT') || exit;

$db = db();
$errs = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);
    if ($acao === 'atualizar') {
        @set_time_limit(600);
        $res = fornecedores_atualizar(true);
        $ok = count(array_filter($res, 'is_int'));
        log_history('fornecedores_atualizados', 'fornecedores', "{$ok} de " . count($res) . ' atualizados');
        zone_write_flash();
        flash($ok === count($res) ? 'success' : 'warn', "Atualizados {$ok} de " . count($res) . ' fornecedores.' . ($ok < count($res) ? ' Veja os erros na tabela.' : ''));
        redirect(url('fornecedores'));
    }
    if ($acao === 'ativar' || $acao === 'desativar') {
        $st = $db->prepare('SELECT * FROM providers WHERE id = ?');
        $st->execute([$id]);
        if ($p = $st->fetch()) {
            zone_mark_dirty();
            $db->prepare('UPDATE providers SET active = ? WHERE id = ?')->execute([$acao === 'ativar' ? 1 : 0, $id]);
            log_history('fornecedores_atualizados', $p['name'], $acao === 'ativar' ? 'Proteção ativada' : 'Proteção desativada');
            zone_write_flash();
            flash($acao === 'ativar' ? 'success' : 'warn', $acao === 'ativar'
                ? "As redes de {$p['name']} voltam a estar protegidas."
                : "As redes de {$p['name']} deixam de estar protegidas: entradas que as incluam passam a bloqueá-las.");
        }
        redirect(url('fornecedores'));
    }
    if ($acao === 'eliminar') {
        $st = $db->prepare('SELECT * FROM providers WHERE id = ? AND builtin = 0');
        $st->execute([$id]);
        if ($p = $st->fetch()) {
            zone_mark_dirty();
            $db->prepare('DELETE FROM provider_ranges WHERE provider_id = ?')->execute([$id]);
            $db->prepare('DELETE FROM providers WHERE id = ?')->execute([$id]);
            log_history('fornecedores_atualizados', $p['name'], 'Fornecedor eliminado');
            zone_write_flash();
            flash('success', "{$p['name']} foi eliminado.");
        }
        redirect(url('fornecedores'));
    }
    if ($acao === 'criar') {
        $nome = trim((string)($_POST['nome'] ?? ''));
        $dom  = strtolower(trim((string)($_POST['dominio'] ?? '')));
        $suf  = strtolower(trim(preg_replace('/[\s,;]+/', ' ', (string)($_POST['ptr_suffix'] ?? ''))));
        foreach (array_filter(explode(' ', $suf)) as $x) {
            if (!preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $x) || substr_count($x, '.') < 1 || preg_match('/^(com|org|net|co)\.[a-z]{2}$/', $x)) {
                $errs[] = "Sufixo do nome reverso inválido ou demasiado largo: «{$x}» (ex.: mtasv.net).";
            }
        }
        if ($nome === '' || mb_strlen($nome) > 60) {
            $errs[] = 'Indique o nome (até 60 caracteres).';
        }
        if (!preg_match('/^([a-z0-9_]([a-z0-9_-]*[a-z0-9])?\.)+[a-z]{2,}$/', $dom)) {
            $errs[] = 'Indique o domínio de onde se lê o SPF, por exemplo _spf.exemplo.com ou exemplo.com.';
        }
        if (!$errs) {
            $st = $db->prepare('SELECT 1 FROM providers WHERE spf_domain = ?');
            $st->execute([$dom]);
            if ($st->fetchColumn()) {
                $errs[] = 'Já existe um fornecedor com esse domínio.';
            }
        }
        if (!$errs) {
            try {
                $db->prepare('INSERT INTO providers (name, spf_domain, ptr_suffix) VALUES (?, ?, ?)')->execute([$nome, $dom, $suf]);
                $p = ['id' => (int)$db->lastInsertId(), 'spf_domain' => $dom, 'builtin' => 0];
                @set_time_limit(300);
                $n = fornecedor_atualizar($p);
                zone_mark_dirty();
                zone_write_flash();
                log_history('fornecedores_atualizados', $nome, "Fornecedor acrescentado ({$n} redes)");
                flash('success', "{$nome} acrescentado com {$n} redes protegidas.");
                redirect(url('fornecedores'));
            } catch (Throwable $e) {
                $db->prepare('UPDATE providers SET error = ? WHERE spf_domain = ?')->execute([$e->getMessage(), $dom]);
                flash('warn', "{$nome} acrescentado, mas: " . $e->getMessage());
                redirect(url('fornecedores'));
            }
        }
    }
}

$lista = $db->query('SELECT * FROM providers ORDER BY builtin DESC, name')->fetchAll();
$total = (int)$db->query('SELECT COUNT(*) FROM provider_ranges pr JOIN providers p ON p.id = pr.provider_id WHERE p.active = 1')->fetchColumn();
$enderecos = [];
foreach ($db->query('SELECT provider_id, SUM(ip_end - ip_start + 1) AS n FROM provider_ranges GROUP BY provider_id') as $row) {
    $enderecos[(int)$row['provider_id']] = (int)$row['n'];
}
?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Fornecedores de email protegidos</h2>
                <p class="muted"><?= h(fmt_num($total)) ?> redes protegidas · atualizadas <?= setting('fornecedores_em') !== '' ? 'em ' . h(fmt_dt(setting('fornecedores_em'))) : 'ainda não' ?></p>
            </div>
            <form method="post" action="<?= h(url('fornecedores')) ?>">
                <?= csrf_field() ?><input type="hidden" name="acao" value="atualizar">
                <button class="btn btn-soft btn-sm" type="submit"><?= icon('refresh') ?>Atualizar agora</button>
            </form>
        </header>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Fornecedor</th><th>SPF</th><th class="right">Redes</th><th class="right">Endereços</th><th>Estado</th><th class="right">Ações</th></tr></thead>
                <tbody>
                <?php foreach ($lista as $p): ?>
                    <tr>
                        <td><strong><?= h($p['name']) ?></strong><?= (int)$p['builtin'] ? '' : ' <span class="muted small">(acrescentado)</span>' ?>
                            <?php if ($p['error'] !== ''): ?><div class="small texto-aviso"><?= h($p['error']) ?></div><?php endif; ?></td>
                        <td class="mono small"><?= h($p['spf_domain']) ?><?php if (($p['ptr_suffix'] ?? '') !== ''): ?><div class="muted">PTR: <?= h($p['ptr_suffix']) ?></div><?php endif; ?></td>
                        <td class="right"><?= h(fmt_num($p['range_count'])) ?></td>
                        <td class="right"><?= h(fmt_num($enderecos[(int)$p['id']] ?? 0)) ?></td>
                        <td><?= (int)$p['active'] ? '<span class="badge badge-ok">Protegido</span>' : '<span class="badge badge-warn">Desativado</span>' ?></td>
                        <td class="right nowrap">
                            <form method="post" action="<?= h(url('fornecedores')) ?>" class="inline"<?= (int)$p['active'] ? ' data-confirm="Desativar a proteção de ' . h($p['name']) . '? As entradas que incluam as suas redes passam a bloqueá-las."' : '' ?>>
                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <input type="hidden" name="acao" value="<?= (int)$p['active'] ? 'desativar' : 'ativar' ?>">
                                <button class="btn btn-ghost btn-sm" type="submit"><?= (int)$p['active'] ? 'Desativar' : 'Ativar' ?></button>
                            </form>
                            <?php if (!(int)$p['builtin']): ?>
                                <form method="post" action="<?= h(url('fornecedores')) ?>" class="inline" data-confirm="Eliminar <?= h($p['name']) ?>?">
                                    <?= csrf_field() ?><input type="hidden" name="acao" value="eliminar"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button class="icon-btn icon-btn-danger" type="submit" title="Eliminar" aria-label="Eliminar <?= h($p['name']) ?>"><?= icon('trash') ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <form class="card" method="post" action="<?= h(url('fornecedores')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="criar">
            <header class="card-head"><div><h2>Acrescentar fornecedor</h2><p class="muted">Outro serviço de email partilhado</p></div></header>
            <div class="card-body form-stack">
                <?php if ($errs): ?><div class="alert alert-error"><ul><?php foreach ($errs as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
                <label class="field"><span>Nome</span><input type="text" name="nome" maxlength="60" value="<?= h($_POST['nome'] ?? '') ?>" placeholder="Ex.: Postmark"></label>
                <label class="field"><span>Domínio do SPF</span><input type="text" name="dominio" class="mono" value="<?= h($_POST['dominio'] ?? '') ?>" placeholder="Ex.: spf.mtasv.net"><small>O nome cujo registo SPF lista as redes de envio do fornecedor. Redes maiores que /<?= FORNECEDOR_MAX_PREFIXO ?> são ignoradas.</small></label>
                <label class="field"><span>Sufixo do nome reverso <span class="muted">(opcional)</span></span><input type="text" name="ptr_suffix" class="mono" value="<?= h($_POST['ptr_suffix'] ?? '') ?>" placeholder="Ex.: mtasv.net"><small>Os servidores cujo nome reverso termina assim (e aponta de volta para o IP) também nunca são bloqueados, mesmo fora das redes do SPF.</small></label>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('plus') ?>Acrescentar</button></div>
            </div>
        </form>
        <section class="card">
            <header class="card-head"><div><h2>Como funciona</h2></div></header>
            <div class="card-body">
                <p class="muted small">As redes de envio de cada fornecedor são lidas do registo SPF que ele próprio publica e atualizadas uma vez por dia. Um IP destas redes nunca é publicado na zona: não pode ser bloqueado, e uma rede bloqueada que o inclua deixa-o de fora.</p>
                <p class="muted small">Se alguma consulta do SPF falhar, a atualização é cancelada e as redes anteriores mantêm-se. Uma leitura automática que reduza muito as redes também fica suspensa até «Atualizar agora».</p>
            </div>
        </section>
    </div>
</div>
