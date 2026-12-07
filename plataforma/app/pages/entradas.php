<?php
defined('APP_ROOT') || exit;
$db   = db();
$s    = settings_all();
$min  = (int)$s['min_prefix'];
$self = function (array $extra = []): string {
    $keep = array_filter([
        'q'      => $_GET['q'] ?? '',
        'estado' => $_GET['estado'] ?? '',
        'pg'     => $_GET['pg'] ?? '',
    ], fn ($v) => $v !== '');
    return url('entradas', $extra + $keep);
};

$form     = ['linhas' => '', 'motivo' => '', 'expira' => 'nunca', 'expira_data' => ''];
// Separadores: «lista» (entradas) e «bloquear» (formulário, importação e exportação)
$vista = ($_GET['vista'] ?? '') === 'bloquear' ? 'bloquear' : 'lista';
// Vindo da página Utilização («Bloquear…»): preenche o formulário
if (isset($_GET['bloquear']) && filter_var((string)$_GET['bloquear'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    $form['linhas'] = (string)$_GET['bloquear'];
    $vista = 'bloquear';
}
$errors   = [];
$warnings = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'adicionar') {
        $form = [
            'linhas'      => (string)($_POST['linhas'] ?? ''),
            'motivo'      => trim((string)($_POST['motivo'] ?? '')),
            'expira'      => (string)($_POST['expira'] ?? 'nunca'),
            'expira_data' => (string)($_POST['expira_data'] ?? ''),
        ];
        // «Confirmo» só vale para as linhas que tiveram aviso no envio anterior (as que o administrador viu)
        $confirm = !empty($_POST['confirmar']) ? (array)($_SESSION['entradas_avisados'] ?? []) : false;

        $tokens = [];
        foreach (preg_split('/\R/', $form['linhas']) as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line));
            if ($line === '') {
                continue;
            }
            $tokens[] = preg_split('/[\s,;]+/', $line)[0];
        }
        $tokens = array_values(array_unique($tokens));

        $expErr  = null;
        $expires = parse_expiry($form['expira'], $form['expira_data'], $expErr);

        if (!$tokens) {
            $errors[] = 'Indique pelo menos um IP ou rede.';
        } elseif (count($tokens) > 500) {
            $errors[] = 'No máximo 500 linhas de cada vez.';
        }
        if ($form['motivo'] === '') {
            $errors[] = 'Indique o motivo. Fica no histórico e ajuda a responder a pedidos de remoção.';
        } elseif (mb_strlen($form['motivo']) > 200) {
            $errors[] = 'O motivo pode ter no máximo 200 caracteres.';
        }
        if ($expires === false) {
            $errors[] = $expErr;
        }

        $added   = [];
        $pending = [];
        $failed  = [];
        if (!$errors) {
            $items = array_map(fn ($t) => ['token' => $t, 'motivo' => $form['motivo'], 'expira' => $expires], $tokens);
            $res = entries_add($db, $items, $confirm);
            $_SESSION['entradas_avisados'] = $res['avisados'];
            $added    = $res['added'];
            $pending  = $res['pending'];
            $failed   = $res['failed'];
            $errors   = array_merge($errors, $res['errors']);
            $warnings = array_merge($warnings, $res['warnings']);
        }

        if ($added) {
            zone_write_flash();
            flash('success', count($added) === 1
                ? "{$added[0]} foi bloqueado."
                : count($added) . ' entradas bloqueadas.');
        }
        if (!$errors && !$pending) {
            redirect($self());
        }
        // Se alguma linha foi tratada, o formulário fica só com o que falta resolver.
        if ($added || $failed || $pending) {
            $form['linhas'] = implode("\n", array_merge($failed, $pending));
        }
        $vista = 'bloquear';
    }

    if ($acao === 'importar') {
        $relatorio = ['errors' => [], 'warnings' => [], 'pending' => [], 'added' => 0, 'lidas' => 0];
        try {
            $f = $_FILES['csv'] ?? null;
            if ((int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
                throw new RuntimeException('Escolha o ficheiro CSV.');
            }
            if ((int)$f['size'] > 2 * 1024 * 1024) {
                throw new RuntimeException('O ficheiro tem mais de 2 MB.');
            }
            $motivoPadrao = trim((string)($_POST['motivo_padrao'] ?? ''));
            if (mb_strlen($motivoPadrao) > 200) {
                throw new RuntimeException('O motivo pode ter no máximo 200 caracteres.');
            }
            $expErr = null;
            $expPadrao = parse_expiry((string)($_POST['expira'] ?? 'nunca'), (string)($_POST['expira_data'] ?? ''), $expErr);
            if ($expPadrao === false) {
                throw new RuntimeException($expErr);
            }
            $rows = csv_read((string)file_get_contents((string)$f['tmp_name']));
            $temCabecalho = $rows && !preg_match('/^[0-9]/', (string)($rows[0][0] ?? ''));
            if (count($rows) - ($temCabecalho ? 1 : 0) > 5000) {
                throw new RuntimeException('O ficheiro tem mais de 5000 linhas de dados. Divida-o em partes.');
            }
            $items = [];
            foreach ($rows as $i => $row) {
                $tok = (string)($row[0] ?? '');
                if ($i === 0 && !preg_match('/^[0-9]/', $tok)) {
                    continue; // cabeçalho
                }
                $relatorio['lidas']++;
                $motivo = trim((string)($row[1] ?? '')) !== '' ? trim((string)$row[1]) : $motivoPadrao;
                if ($motivo === '') {
                    $relatorio['errors'][] = "«{$tok}»: sem motivo (preencha a coluna 2 ou o motivo por omissão).";
                    continue;
                }
                $motivo = mb_substr($motivo, 0, 200);
                $exp = $expPadrao;
                if (isset($row[2]) && trim((string)$row[2]) !== '') {
                    $exp = csv_expiry((string)$row[2]);
                    if ($exp === false) {
                        $relatorio['errors'][] = "«{$tok}»: data de expiração inválida ou no passado ({$row[2]}).";
                        continue;
                    }
                }
                $items[] = ['token' => $tok, 'motivo' => $motivo, 'expira' => $exp];
            }
            if (!$items && !$relatorio['errors']) {
                throw new RuntimeException('O ficheiro não tem linhas com IPs.');
            }
            $res = entries_add($db, $items, !empty($_POST['confirmar']) ? (array)($_SESSION['importacao_avisados'] ?? []) : false);
            $_SESSION['importacao_avisados'] = $res['avisados'];
            $relatorio['added']    = count($res['added']);
            $relatorio['errors']   = array_merge($relatorio['errors'], $res['errors']);
            $relatorio['warnings'] = $res['warnings'];
            $relatorio['pending']  = $res['pending'];
            if ($res['added']) {
                zone_write_flash();
            }
            log_history('lista_importada', (string)$f['name'], "{$relatorio['added']} bloqueadas de {$relatorio['lidas']} linhas");
            flash($relatorio['added'] ? 'success' : 'warn', "Importação: {$relatorio['added']} de {$relatorio['lidas']} linhas bloqueadas"
                . ($relatorio['errors'] || $relatorio['pending'] ? '. Veja abaixo as que ficaram de fora.' : '.'));
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
            $relatorio = null;
        }
        if ($relatorio && ($relatorio['errors'] || $relatorio['pending'])) {
            $_SESSION['importacao'] = $relatorio;
            redirect(url('entradas', ['vista' => 'bloquear']));
        }
        redirect($relatorio ? url('entradas') : url('entradas', ['vista' => 'bloquear']));
    }

    if ($acao === 'remover' || $acao === 'reativar') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $db->prepare('SELECT * FROM entries WHERE id = ?');
        $st->execute([$id]);
        $e = $st->fetch();
        if (!$e) {
            flash('error', 'Entrada não encontrada.');
            redirect($self());
        }
        if ($acao === 'remover') {
            if ($e['removed_at'] === null) {
                zone_mark_dirty();
                $db->prepare('UPDATE entries SET removed_at = ?, removed_by = ?, updated_at = ? WHERE id = ?')
                   ->execute([now(), username(), now(), $id]);
                log_history('entrada_removida', $e['cidr'], $e['reason']);
                zone_write_flash();
                flash('success', "{$e['cidr']} foi removido da lista.");
            }
        } else {
            $r = ip_parse((string)$e['cidr']) ?: ['start' => (int)$e['ip_start'], 'end' => (int)$e['ip_end'], 'prefix' => 32, 'cidr' => $e['cidr']];
            $proprio = $r['prefix'] === 32 ? ip_servidor_proprio((string)$e['cidr']) : null;
            $propriosDentro = $r['prefix'] < 32 ? servidores_proprios_dentro($db, $r) : [];
            if ($r['prefix'] < $min) {
                flash('error', "Não é possível reativar {$e['cidr']}: é maior do que o limite atual de /{$min} (Definições).");
            } elseif ($why = ip_reserved_match($r)) {
                flash('error', "Não é possível reativar {$e['cidr']}: está num intervalo reservado ({$why}).");
            } elseif ($proprio) {
                flash('error', "Não é possível reativar {$e['cidr']}: é um servidor próprio ({$proprio}).");
            } elseif ($propriosDentro) {
                flash('error', "Não é possível reativar {$e['cidr']}: inclui servidores próprios (" . implode(', ', array_keys($propriosDentro))
                    . '). Para bloquear a rede deixando-os de fora, use «Bloquear» (ficam em Protegidos ao confirmar).');
            } elseif ($p = find_protected_containing($db, $r)) {
                flash('error', "Não é possível reativar {$e['cidr']}: está dentro do intervalo protegido {$p['cidr']}."
                    . ($p['origem'] === 'remocao' ? ' É uma exceção por pedido de remoção: para voltar a bloquear, use «Bloquear» (retira a exceção ao confirmar).' : ''));
            } elseif ($pv = fornecedor_que_contem($db, $r)) {
                flash('error', "Não é possível reativar {$e['cidr']}: pertence a {$pv['name']} (rede {$pv['cidr']}).");
            } elseif ($c = find_covering_active($db, $r, $id, null)) {
                flash('error', "{$e['cidr']} já está bloqueado pela entrada {$c['cidr']}.");
            } else {
                zone_mark_dirty();
                $db->prepare('UPDATE entries SET removed_at = NULL, removed_by = NULL, expires_at = NULL, expired_logged = 0, updated_at = ? WHERE id = ?')
                   ->execute([now(), $id]);
                log_history('entrada_reativada', $e['cidr'], $e['reason'] . ' (sem expiração)');
                zone_write_flash();
                $inside = find_protected_inside($db, $r);
                flash('success', "{$e['cidr']} voltou a ser bloqueado, sem data de expiração."
                    . ($inside ? ' Os intervalos protegidos que inclui ficam de fora: ' . implode(', ', array_column($inside, 'cidr')) . '.' : ''));
            }
        }
        redirect($self());
    }
}

$importacao = $_SESSION['importacao'] ?? null;
unset($_SESSION['importacao']);
if ($importacao) {
    $vista = 'bloquear';
}
$nAtivas = (int)(function () use ($db) {
    $st = $db->prepare('SELECT COUNT(*) FROM entries WHERE ' . sql_active());
    $st->execute([':now' => now()]);
    return $st->fetchColumn();
})();

/* Listagem */
$q      = trim((string)($_GET['q'] ?? ''));
$estado = (string)($_GET['estado'] ?? 'ativas');
$states = ['ativas' => 'Bloqueadas', 'expiradas' => 'Expiradas', 'removidas' => 'Removidas', 'todas' => 'Todas'];
if (!isset($states[$estado])) {
    $estado = 'ativas';
}
$pg  = max(1, min(1000000, (int)($_GET['pg'] ?? 1)));
$per = 50;

$where  = [];
$params = [':now' => now()];
switch ($estado) {
    case 'ativas':    $where[] = sql_active(); break;
    case 'expiradas': $where[] = '(removed_at IS NULL AND expires_at IS NOT NULL AND expires_at <= :now)'; break;
    case 'removidas': $where[] = 'removed_at IS NOT NULL'; break;
}
if ($q !== '') {
    if (filter_var($q, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $where[] = '(ip_start <= :ip AND ip_end >= :ip)';
        $params[':ip'] = ip2long($q);
    } else {
        $where[] = "(cidr LIKE :like ESCAPE '\\' OR reason LIKE :like ESCAPE '\\' OR origin LIKE :like ESCAPE '\\')";
        $params[':like'] = '%' . addcslashes($q, '%_\\') . '%';
    }
}
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
if (strpos($sqlWhere, ':now') === false) {
    unset($params[':now']);
}

$st = $db->prepare("SELECT COUNT(*) FROM entries {$sqlWhere}");
$st->execute($params);
$total = (int)$st->fetchColumn();
$pg = min($pg, max(1, (int)ceil($total / $per))); // página fora do intervalo: vai para a última

$st = $db->prepare("SELECT * FROM entries {$sqlWhere} ORDER BY created_at DESC, id DESC LIMIT {$per} OFFSET " . (($pg - 1) * $per));
$st->execute($params);
$rows = $st->fetchAll();
?>
<nav class="tabs tabs-pagina" aria-label="Entradas">
    <a class="tab<?= $vista === 'lista' ? ' is-active' : '' ?>" href="<?= h(url('entradas')) ?>"><?= icon('ban') ?>Lista de entradas <span class="tab-count"><?= h(fmt_num($nAtivas)) ?></span></a>
    <a class="tab<?= $vista === 'bloquear' ? ' is-active' : '' ?>" href="<?= h(url('entradas', ['vista' => 'bloquear'])) ?>"><?= icon('plus') ?>Bloquear, importar e exportar</a>
</nav>

<?php if ($vista === 'bloquear'): ?>
<section class="card">
    <header class="card-head">
        <div>
            <h2>Bloquear IPs</h2>
            <p class="muted">Um IP ou rede por linha, por exemplo 92.118.39.58 ou 92.118.39.0/24</p>
        </div>
    </header>
    <form class="card-body form-add" method="post" action="<?= h($self()) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="acao" value="adicionar">

        <?php if ($errors): ?>
            <div class="alert alert-error"><strong>Não foi possível bloquear:</strong>
                <ul><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
        <?php if ($warnings): ?>
            <div class="alert alert-warn"><strong>Confirme antes de bloquear:</strong>
                <ul><?php foreach ($warnings as $w): ?><li><?= h($w) ?></li><?php endforeach; ?></ul>
                <label class="check"><input type="checkbox" name="confirmar" value="1"> Confirmo que quero bloquear estes endereços na mesma</label>
            </div>
        <?php endif; ?>

        <div class="form-add-grid">
            <label class="field field-grow">
                <span>IPs ou redes</span>
                <textarea name="linhas" rows="5" spellcheck="false" class="mono" placeholder="92.118.39.58&#10;185.220.101.0/24" required><?= h($form['linhas']) ?></textarea>
            </label>
            <div class="form-add-side">
                <label class="field">
                    <span>Motivo</span>
                    <input type="text" name="motivo" maxlength="200" value="<?= h($form['motivo']) ?>" placeholder="Ex.: tentativas de relay com remetente falsificado" required>
                </label>
                <div class="field-row">
                    <label class="field">
                        <span>Expiração</span>
                        <select name="expira" data-expiry>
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
                <button class="btn btn-primary" type="submit"><?= icon('ban') ?>Bloquear</button>
            </div>
        </div>
    </form>
</section>

<?php if ($importacao): ?>
<section class="card">
    <header class="card-head">
        <div>
            <h2>Linhas da importação que ficaram de fora</h2>
            <p class="muted"><?= (int)$importacao['added'] ?> bloqueadas de <?= (int)$importacao['lidas'] ?> linhas</p>
        </div>
    </header>
    <div class="card-body form-stack">
        <?php if ($importacao['errors']): ?>
            <div class="alert alert-error"><strong>Recusadas (<?= count($importacao['errors']) ?>):</strong>
                <ul><?php foreach (array_slice($importacao['errors'], 0, 50) as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul>
                <?php if (count($importacao['errors']) > 50): ?><p class="small">… e mais <?= count($importacao['errors']) - 50 ?>.</p><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($importacao['warnings']): ?>
            <div class="alert alert-warn"><strong>Por confirmar (<?= count($importacao['pending']) ?>):</strong> volte a importar com «Confirmo» assinalado, ou acrescente-as no formulário acima.
                <ul><?php foreach (array_slice($importacao['warnings'], 0, 50) as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Importar CSV</h2>
                <p class="muted">Coluna 1: IP ou rede · coluna 2 (opcional): motivo · coluna 3 (opcional): expira em (AAAA-MM-DD ou DD/MM/AAAA)</p>
            </div>
        </header>
        <form class="card-body form-stack" method="post" action="<?= h($self()) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="acao" value="importar">
            <div class="field-row">
                <label class="field field-grow"><span>Ficheiro CSV</span><input type="file" name="csv" accept=".csv,.txt,text/csv" required></label>
                <label class="field field-grow"><span>Motivo por omissão</span><input type="text" name="motivo_padrao" maxlength="200" placeholder="Para linhas sem motivo"></label>
            </div>
            <div class="field-row">
                <label class="field">
                    <span>Expiração por omissão</span>
                    <select name="expira" data-expiry>
                        <?php foreach (expiry_options() as $k => $v): ?><option value="<?= h($k) ?>"><?= h($v) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="field" data-expiry-date hidden>
                    <span>Data</span>
                    <input type="date" name="expira_data" min="<?= h(date('Y-m-d', strtotime('+1 day'))) ?>">
                </label>
            </div>
            <label class="check"><input type="checkbox" name="confirmar" value="1"> Confirmo redes grandes, fornecedores partilhados e redes com IPs protegidos (sem isto ficam por confirmar)</label>
            <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('download') ?>Importar</button></div>
            <p class="muted small">Separador ; ou , (detetado sozinho). Uma primeira linha com títulos é ignorada. No máximo 5000 linhas e 2 MB. Aplicam-se as mesmas regras do formulário de bloqueio.</p>
        </form>
    </section>

    <section class="card">
        <header class="card-head">
            <div>
                <h2>Exportar CSV</h2>
                <p class="muted">Para Excel ou outra folha de cálculo</p>
            </div>
        </header>
        <div class="card-body form-stack">
            <a class="btn btn-soft" href="<?= h(url('exportar_lista', ['estado' => 'ativas'])) ?>"><?= icon('download') ?>Entradas bloqueadas</a>
            <a class="btn btn-ghost" href="<?= h(url('exportar_lista', ['estado' => 'todas'])) ?>"><?= icon('download') ?>Todas (incluindo expiradas e removidas)</a>
            <p class="muted small">O ficheiro exportado pode ser importado noutra instalação.</p>
        </div>
    </section>
</div>
<?php else: ?>

<section class="card">
    <header class="card-head card-head-filters">
        <form class="filters" method="get" action="index.php">
            <input type="hidden" name="p" value="entradas">
            <input type="hidden" name="estado" value="<?= h($estado) ?>">
            <label class="search">
                <?= icon('search') ?>
                <input type="search" name="q" value="<?= h($q) ?>" placeholder="Procurar IP, rede ou motivo" aria-label="Procurar">
            </label>
        </form>
        <nav class="tabs" aria-label="Estado">
            <?php foreach ($states as $k => $label): ?>
                <a class="tab<?= $estado === $k ? ' is-active' : '' ?>" href="<?= h(url('entradas', array_filter(['estado' => $k, 'q' => $q]))) ?>"><?= h($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <span class="muted count"><?= h(fmt_num($total)) ?> <?= $total === 1 ? 'resultado' : 'resultados' ?></span>
    </header>

    <div class="table-wrap">
        <?php if (!$rows): ?>
            <p class="empty pad"><?= $q !== '' ? 'Nenhuma entrada corresponde à pesquisa.' : 'Não há entradas neste estado.' ?></p>
        <?php else: ?>
        <table class="table">
            <thead>
                <tr><th>IP ou rede</th><th>Motivo</th><th>Estado</th><th>Adicionado</th><th>Expira</th><th class="right">Ações</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $e): $stt = entry_status($e); ?>
                <tr>
                    <td class="mono nowrap"><a href="<?= h(url('entrada', ['id' => $e['id']])) ?>"><?= h($e['cidr']) ?></a><?= origem_html(origem_cidr((string)$e['cidr'])) ?></td>
                    <td class="cell-wrap"><?= h($e['reason']) ?><?php if (($e['origin'] ?? '') !== ''): ?><div class="muted small"><?= h(str_replace(['dominio:', 'denuncia:'], ['domínio ', 'denúncia #'], $e['origin'])) ?></div><?php endif; ?></td>
                    <td><?= status_badge($stt) ?></td>
                    <td class="nowrap"><?= h(fmt_dt($e['created_at'])) ?><div class="muted small"><?= h($e['created_by']) ?></div></td>
                    <td class="nowrap"><?= $e['expires_at'] ? h(fmt_dt($e['expires_at'])) : '<span class="muted">Não expira</span>' ?></td>
                    <td class="right nowrap">
                        <a class="icon-btn" href="<?= h(url('entrada', ['id' => $e['id']])) ?>" title="Editar" aria-label="Editar <?= h($e['cidr']) ?>"><?= icon('edit') ?></a>
                        <?php if ($stt === 'ativa'): ?>
                            <form method="post" action="<?= h($self()) ?>" class="inline" data-confirm="Remover <?= h($e['cidr']) ?> da lista? Deixa de ser bloqueado em todos os servidores.">
                                <?= csrf_field() ?><input type="hidden" name="acao" value="remover"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
                                <button class="icon-btn icon-btn-danger" type="submit" title="Remover" aria-label="Remover <?= h($e['cidr']) ?>"><?= icon('trash') ?></button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="<?= h($self()) ?>" class="inline" data-confirm="Voltar a bloquear <?= h($e['cidr']) ?>, sem data de expiração?">
                                <?= csrf_field() ?><input type="hidden" name="acao" value="reativar"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
                                <button class="icon-btn" type="submit" title="Reativar" aria-label="Reativar <?= h($e['cidr']) ?>"><?= icon('undo') ?></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?= pagination($total, $pg, $per, 'entradas', array_filter(['q' => $q, 'estado' => $estado])) ?>
</section>
<?php endif; ?>
