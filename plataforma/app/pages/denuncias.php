<?php
defined('APP_ROOT') || exit;

$db = db();
$aba = (string)($_GET['aba'] ?? 'pendentes');
$errs = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'config') {
        reauth_exigir('denuncias', 'mudar a caixa de denúncias');
        $v = [
            'den_ativa'      => !empty($_POST['den_ativa']) ? '1' : '0',
            'den_host'       => trim((string)($_POST['den_host'] ?? '')),
            'den_port'       => trim((string)($_POST['den_port'] ?? '')),
            'den_seguranca'  => (string)($_POST['den_seguranca'] ?? 'ssl'),
            'den_user'       => trim((string)($_POST['den_user'] ?? '')),
            'den_apagar'     => !empty($_POST['den_apagar']) ? '1' : '0',
            'den_servidores' => trim((string)($_POST['den_servidores'] ?? '')),
            'den_remetentes' => trim((string)($_POST['den_remetentes'] ?? '')),
            'den_responder'  => !empty($_POST['den_responder']) ? '1' : '0',
        ];
        if ($v['den_host'] !== '' && !preg_match('/^[A-Za-z0-9.-]+$/', $v['den_host'])) $errs[] = 'Servidor POP3 inválido.';
        if (!ctype_digit($v['den_port']) || (int)$v['den_port'] < 1 || (int)$v['den_port'] > 65535) $errs[] = 'Porta inválida.';
        if (!in_array($v['den_seguranca'], ['ssl', 'tls', 'nenhuma'], true)) $errs[] = 'Segurança inválida.';
        elseif ($v['den_seguranca'] === 'nenhuma' && $v['den_host'] !== '' && !servidor_local($v['den_host'])) $errs[] = 'A segurança POP3 tem de ser SSL/TLS ou STARTTLS (só um servidor local, 127.0.0.1, pode usar «Nenhuma»).';
        $erroPad = null;
        $padOk = servidores_padroes_validar($v['den_servidores'], $erroPad);
        if ($padOk === null) {
            $errs[] = $erroPad;
        } else {
            $v['den_servidores'] = $padOk;
        }
        if ($v['den_ativa'] === '1' && ($v['den_host'] === '' || $v['den_user'] === '')) $errs[] = 'Para ativar, indique o servidor e o utilizador da caixa.';
        if (!$errs) {
            // A palavra-passe guardada só serve para o servidor e utilizador onde foi escrita (ver Alertas)
            $mudou = false;
            foreach (['den_host', 'den_port', 'den_seguranca', 'den_user'] as $k) {
                $mudou = $mudou || setting($k) !== $v[$k];
            }
            foreach ($v as $k => $x) {
                setting_set($k, $x);
            }
            $novaPass = (string)($_POST['den_pass'] ?? '');
            if (!empty($_POST['remover_pass'])) {
                setting_set('den_pass', '');
            } elseif ($novaPass !== '') {
                setting_set('den_pass', $novaPass);
            } elseif ($mudou && setting('den_pass') !== '') {
                setting_set('den_pass', '');
                flash('warn', 'O servidor, a porta, a segurança ou o utilizador POP3 mudaram: a palavra-passe guardada foi apagada. Escreva-a de novo.');
            }
            log_history('definicoes_alteradas', 'denúncias', ($v['den_ativa'] === '1' ? 'ativas' : 'inativas') . '; POP3 ' . ($v['den_host'] ?: '—'));
            flash('success', 'Configuração das denúncias guardada.');
            redirect(url('denuncias'));
        }
    }

    if ($acao === 'ler') {
        if (setting('den_ativa') !== '1') {
            flash('error', 'Ative primeiro a leitura da caixa de denúncias.');
        } else {
            @set_time_limit(180);
            $r = den_processar(true);
            flash($r['erro'] === '' ? 'success' : 'error', $r['erro'] !== '' ? $r['erro'] : "Lidas {$r['lidas']} mensagens, {$r['denuncias']} denúncias.");
        }
        redirect(url('denuncias'));
    }

    if ($acao === 'bloquear' || $acao === 'ignorar') {
        $ip = (string)($_POST['ip'] ?? '');
        $st = $db->prepare("SELECT id FROM reports WHERE ip = ? AND status = 'pendente'");
        $st->execute([$ip]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            flash('error', 'Não há denúncias pendentes para este IP.');
            redirect(url('denuncias'));
        }
        if ($acao === 'bloquear') {
            $motivo = trim((string)($_POST['motivo'] ?? ''));
            $expErr = null;
            $exp = parse_expiry((string)($_POST['expira'] ?? '30d'), '', $expErr);
            if ($exp === false) {
                flash('error', 'Não foi bloqueado: ' . ($expErr ?: 'expiração inválida.'));
                redirect(url('denuncias'));
            }
            // Os avisos (nome reverso de fornecedor, redes protegidas, …) só são ignorados com «Bloquear mesmo assim»
            $mesmoAssim = !empty($_POST['mesmo_assim']);
            $res = entries_add($db, [['token' => $ip, 'motivo' => $motivo !== '' ? mb_substr($motivo, 0, 200) : 'Spam denunciado', 'expira' => $exp,
                'origem' => 'denuncia:' . $ids[0], 'forcar_fornecedor' => $mesmoAssim]], $mesmoAssim);
            if (!$res['added']) {
                $msg = $res['errors'] ?: $res['warnings'];
                flash($res['errors'] ? 'error' : 'warn', 'Não foi bloqueado: ' . implode(' ', $msg)
                    . ($mesmoAssim ? '' : ' Se tem a certeza, marque «Bloquear mesmo assim» e repita.'));
                redirect(url('denuncias'));
            }
            zone_write_flash();
            $novo = 'bloqueado';
            flash('success', "{$ip} bloqueado (" . count($ids) . ' ' . (count($ids) === 1 ? 'denúncia' : 'denúncias') . ').');
        } else {
            $novo = 'ignorado';
            flash('success', "Denúncias de {$ip} ignoradas.");
        }
        $up = $db->prepare('UPDATE reports SET status = ?, decided_at = ?, decided_by = ? WHERE id = ?');
        foreach ($ids as $id) {
            $up->execute([$novo, now(), username(), $id]);
        }
        log_history('denuncia_decidida', $ip, ($novo === 'bloqueado' ? 'Bloqueado' : 'Ignorado') . ' (' . count($ids) . ' denúncias)');
        redirect(url('denuncias'));
    }
}

$grupos = $db->query("SELECT ip, COUNT(*) n, MIN(received_at) primeira, MAX(received_at) ultima,
        GROUP_CONCAT(DISTINCT reporter) quem, MAX(ptr) ptr, GROUP_CONCAT(DISTINCT dominio) dominios
    FROM reports WHERE status = 'pendente' GROUP BY ip ORDER BY n DESC, ultima DESC LIMIT 100")->fetchAll();
$totalPendentes = den_pendentes();
// Denúncias por domínio responsável nos últimos 30 dias (abusos repetidos da mesma conta ou domínio)
$porDominio = [];
$stD = $db->prepare("SELECT dominio, COUNT(*) n FROM reports WHERE dominio <> '' AND received_at >= ? GROUP BY dominio");
$stD->execute([date('Y-m-d H:i:s', strtotime('-30 days'))]);
foreach ($stD as $row) {
    $porDominio[$row['dominio']] = (int)$row['n'];
}
$assuntos = $db->prepare("SELECT spam_subject, spam_from FROM reports WHERE ip = ? AND status = 'pendente' ORDER BY id DESC LIMIT 3");
$tratadas = $db->query("SELECT * FROM reports WHERE status <> 'pendente' ORDER BY id DESC LIMIT 100")->fetchAll();
$rotulos = ['bloqueado' => ['danger', 'Bloqueado'], 'ignorado' => ['neutral', 'Ignorado'], 'fornecedor' => ['ok', 'Fornecedor protegido'],
            'ja_bloqueado' => ['neutral', 'Já estava bloqueado'], 'erro' => ['warn', 'Não processada'], 'proprio' => ['ok', 'Servidor próprio'],
            'repetida' => ['neutral', 'Repetida']];
?>
<?php if (setting('den_erro') !== ''): ?>
    <div class="alert alert-error">Última leitura da caixa falhou: <?= h(setting('den_erro')) ?></div>
<?php endif; ?>
<?php if ($errs): ?>
    <div class="alert alert-error"><ul><?php foreach ($errs as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head card-head-filters">
            <div>
                <h2>Denúncias</h2>
                <p class="muted">Spam reencaminhado como anexo pelos clientes<?= setting('den_em') !== '' ? ' · lida em ' . h(fmt_dt(setting('den_em'))) : '' ?></p>
            </div>
            <nav class="tabs" aria-label="Estado">
                <a class="tab<?= $aba === 'pendentes' ? ' is-active' : '' ?>" href="<?= h(url('denuncias')) ?>">Pendentes<?= $totalPendentes ? ' (' . $totalPendentes . ')' : '' ?></a>
                <a class="tab<?= $aba === 'tratadas' ? ' is-active' : '' ?>" href="<?= h(url('denuncias', ['aba' => 'tratadas'])) ?>">Tratadas</a>
            </nav>
        </header>

        <?php if ($aba === 'pendentes'): ?>
            <?php if (!$grupos): ?>
                <p class="empty pad">Não há denúncias pendentes.</p>
            <?php endif; ?>
            <?php foreach ($grupos as $g): $assuntos->execute([$g['ip']]); $ex = $assuntos->fetchAll(); ?>
                <article class="pedido">
                    <div class="pedido-cab">
                        <div>
                            <a class="mono pedido-ip" href="<?= h(url('testar', ['ip' => $g['ip']])) ?>"><?= h($g['ip']) ?></a>
                            <span class="muted small"> · <?= (int)$g['n'] ?> <?= (int)$g['n'] === 1 ? 'denúncia' : 'denúncias' ?> · de <?= h(fmt_dt($g['primeira'])) ?> a <?= h(fmt_dt($g['ultima'])) ?></span>
                        </div>
                        <span class="badge badge-warn">Pendente</span>
                    </div>
                    <dl class="stats">
                        <div><dt>Denunciado por</dt><dd class="cell-wrap"><?= h(str_replace(',', ', ', (string)$g['quem'])) ?></dd></div>
                        <?php if ($og = origem_ip((string)$g['ip'])): ?><div><dt>Origem</dt><dd><?= h(pais_nome($og['pais'])) ?> · AS<?= (int)$og['asn'] ?> <?= h($og['operador']) ?></dd></div><?php endif; ?>
                        <?php $gPtr = $g['ptr'] !== '-' ? (string)$g['ptr'] : ''; ?>
                        <div><dt>Nome reverso</dt><dd class="mono small"><?= h($g['ptr'] === '' ? 'por verificar (tarefa cron)' : ($gPtr !== '' ? $gPtr : 'sem PTR')) ?></dd></div>
                        <?php foreach (array_filter(explode(',', (string)$g['dominios'])) as $dom): ?>
                            <div><dt>Domínio responsável</dt><dd class="mono small"><?= h($dom) ?><span class="muted"> · <?= (int)($porDominio[$dom] ?? 0) ?> <?= (int)($porDominio[$dom] ?? 0) === 1 ? 'denúncia' : 'denúncias' ?> em 30 dias</span></dd></div>
                        <?php endforeach; ?>
                        <?php foreach ($ex as $x): ?>
                            <div><dt>Mensagem</dt><dd class="cell-wrap"><?= h($x['spam_subject'] !== '' ? $x['spam_subject'] : '(sem assunto)') ?><div class="muted small"><?= h($x['spam_from']) ?></div></dd></div>
                        <?php endforeach; ?>
                    </dl>
                    <?php if ($gProv = ptr_provider($gPtr)): ?>
                        <p class="note note-warn">O nome reverso indica <?= h($gProv) ?>: pode ser um servidor de um fornecedor partilhado. Bloqueá-lo afetaria todos os remetentes desse fornecedor.</p>
                    <?php endif; ?>
                    <form method="post" action="<?= h(url('denuncias')) ?>" class="field-row">
                        <?= csrf_field() ?><input type="hidden" name="ip" value="<?= h($g['ip']) ?>">
                        <label class="field field-grow"><span>Motivo</span><input type="text" name="motivo" maxlength="200" value="<?= h('Spam denunciado (' . (int)$g['n'] . ' ' . ((int)$g['n'] === 1 ? 'denúncia' : 'denúncias') . ')') ?>"></label>
                        <label class="field">
                            <span>Expiração</span>
                            <select name="expira"><?php foreach (expiry_options() as $k => $v): if ($k === 'data') continue; ?><option value="<?= h($k) ?>"<?= $k === '30d' ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
                        </label>
                        <label class="check fim"><input type="checkbox" name="mesmo_assim" value="1"> <span>Bloquear mesmo assim<span class="muted small"> (ignora os avisos)</span></span></label>
                        <div class="form-actions fim">
                            <button class="btn btn-primary" type="submit" name="acao" value="bloquear"><?= icon('ban') ?>Bloquear</button>
                            <button class="btn btn-ghost" type="submit" name="acao" value="ignorar">Ignorar</button>
                        </div>
                    </form>
                </article>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="table-wrap">
                <?php if (!$tratadas): ?>
                    <p class="empty pad">Ainda não há denúncias tratadas.</p>
                <?php else: ?>
                <table class="table">
                    <thead><tr><th>Recebida</th><th>IP</th><th>Denunciado por</th><th>Mensagem</th><th>Estado</th><th>Detalhe</th></tr></thead>
                    <tbody>
                    <?php foreach ($tratadas as $t): [$tom, $rot] = $rotulos[$t['status']] ?? ['neutral', $t['status']]; ?>
                        <tr>
                            <td class="nowrap"><?= h(fmt_dt($t['received_at'])) ?></td>
                            <td class="mono"><?= h($t['ip'] !== '' ? $t['ip'] : '—') ?></td>
                            <td class="small"><?= h($t['reporter']) ?></td>
                            <td class="cell-wrap small"><?= h($t['spam_subject']) ?></td>
                            <td><span class="badge badge-<?= h($tom) ?>"><?= h($rot) ?></span></td>
                            <td class="cell-wrap small"><?= h($t['detail']) ?><?= $t['decided_by'] ? ' · ' . h($t['decided_by']) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="stack">
        <form class="card" method="post" action="<?= h(url('denuncias')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="config">
            <header class="card-head">
                <div><h2>Caixa de denúncias</h2><p class="muted">Lida por POP3 de 5 em 5 minutos</p></div>
                <button class="btn btn-primary btn-sm" type="submit">Guardar</button>
            </header>
            <div class="card-body form-stack">
                <label class="check"><input type="checkbox" name="den_ativa" value="1"<?= setting('den_ativa') === '1' ? ' checked' : '' ?>> Ler a caixa de denúncias</label>
                <div class="field-row">
                    <label class="field field-grow"><span>Servidor POP3</span><input type="text" name="den_host" class="mono" value="<?= h(setting('den_host')) ?>" placeholder="mail.3rhost.pt"></label>
                    <label class="field"><span>Porta</span><input type="number" name="den_port" value="<?= h(setting('den_port')) ?>"></label>
                </div>
                <label class="field">
                    <span>Segurança</span>
                    <select name="den_seguranca"><?php foreach (['ssl' => 'SSL/TLS (995)', 'tls' => 'STARTTLS (110)', 'nenhuma' => 'Nenhuma (110)'] as $k => $l): ?><option value="<?= $k ?>"<?= setting('den_seguranca') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
                </label>
                <div class="field-row">
                    <label class="field field-grow"><span>Utilizador</span><input type="text" name="den_user" value="<?= h(setting('den_user')) ?>" placeholder="spam@3rhost.pt" autocomplete="off"></label>
                    <label class="field field-grow"><span>Palavra-passe</span><input type="password" name="den_pass" autocomplete="new-password" placeholder="<?= setting('den_pass') !== '' ? 'Guardada — escreva para substituir' : '' ?>"></label>
                </div>
                <?php if (setting('den_pass') !== ''): ?>
                    <label class="check"><input type="checkbox" name="remover_pass" value="1"> Remover a palavra-passe guardada</label>
                <?php endif; ?>
                <label class="check"><input type="checkbox" name="den_apagar" value="1"<?= setting('den_apagar') === '1' ? ' checked' : '' ?>> Apagar as mensagens depois de lidas</label>
                <label class="check"><input type="checkbox" name="den_responder" value="1"<?= setting('den_responder', '1') === '1' ? ' checked' : '' ?>> Responder ao cliente quando a denúncia não pode ser processada (com as instruções para reencaminhar como anexo; no máximo uma por remetente e <?= DEN_RESPOSTAS_DIA ?> no total por dia)</label>
                <?php if (setting('smtp_host') === ''): ?><p class="muted small">A resposta usa o servidor SMTP configurado em Alertas, que ainda não está preenchido.</p><?php endif; ?>
                <label class="field">
                    <span>Os meus servidores de correio</span>
                    <input type="text" name="den_servidores" class="mono" value="<?= h(setting('den_servidores')) ?>">
                    <small>Nomes que aparecem em «Received: … by …», separados por espaços. Aceita * (ex.: *.3rhost.pt). Só se confia nos cabeçalhos escritos por estes servidores. É a mesma lista de «Servidores próprios» em Protegidos.</small>
                </label>
                <label class="field">
                    <span>Quem pode denunciar (opcional)</span>
                    <input type="text" name="den_remetentes" class="mono" value="<?= h(setting('den_remetentes')) ?>" placeholder="Vazio = qualquer remetente">
                    <small>Emails ou domínios separados por espaços (ex.: @cliente.pt). Com a lista preenchida, a denúncia tem também de ser enviada com autenticação pelos nossos servidores (o remetente pode ser falsificado). As denúncias ficam sempre pendentes de decisão.</small>
                </label>
            </div>
        </form>
        <section class="card">
            <header class="card-head">
                <div><h2>Ler agora</h2></div>
                <form method="post" action="<?= h(url('denuncias')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="ler">
                    <button class="btn btn-soft btn-sm" type="submit"<?= setting('den_ativa') === '1' ? '' : ' disabled' ?>><?= icon('refresh') ?>Ler a caixa</button>
                </form>
            </header>
            <div class="card-body">
                <p class="muted small"><strong>Instruções para os clientes:</strong> reencaminhar o spam <strong>como anexo</strong> para a caixa de denúncias. No Outlook: selecionar a mensagem → Reencaminhar como anexo (no novo Outlook: … → Reencaminhar → Reencaminhar como anexo). No Gmail: selecionar a mensagem → ⋮ → Reencaminhar como anexo. O reencaminhamento normal perde os cabeçalhos e a denúncia não pode ser processada.</p>
            </div>
        </section>
    </div>
</div>
