<?php
defined('APP_ROOT') || exit;

$errs = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');

    if ($acao === 'guardar') {
        reauth_exigir('alertas', 'mudar o servidor de email');
        $v = [
            'smtp_host'      => trim((string)($_POST['smtp_host'] ?? '')),
            'smtp_port'      => trim((string)($_POST['smtp_port'] ?? '')),
            'smtp_seguranca' => (string)($_POST['smtp_seguranca'] ?? 'tls'),
            'smtp_user'      => trim((string)($_POST['smtp_user'] ?? '')),
            'email_de'       => trim((string)($_POST['email_de'] ?? '')),
            'alertas_para'   => trim((string)($_POST['alertas_para'] ?? '')),
            'alertas_ativos' => !empty($_POST['alertas_ativos']) ? '1' : '0',
        ];
        if ($v['smtp_host'] !== '' && !preg_match('/^[A-Za-z0-9.-]+$/', $v['smtp_host'])) {
            $errs[] = 'O servidor SMTP tem de ser um nome ou IP, por exemplo mail.3rhost.pt.';
        }
        if (!ctype_digit($v['smtp_port']) || (int)$v['smtp_port'] < 1 || (int)$v['smtp_port'] > 65535) {
            $errs[] = 'Porta SMTP inválida.';
        }
        if (!in_array($v['smtp_seguranca'], ['tls', 'ssl', 'nenhuma'], true)) {
            $errs[] = 'Segurança SMTP inválida.';
        } elseif ($v['smtp_seguranca'] === 'nenhuma' && $v['smtp_user'] !== '' && !servidor_local($v['smtp_host'])) {
            $errs[] = 'Com autenticação, a segurança SMTP tem de ser SSL/TLS ou STARTTLS (só um servidor local, 127.0.0.1, pode usar «Nenhuma»).';
        }
        if ($v['email_de'] !== '' && !filter_var($v['email_de'], FILTER_VALIDATE_EMAIL)) {
            $errs[] = 'O remetente tem de ser um email válido.';
        }
        foreach (preg_split('/[\s,;]+/', $v['alertas_para']) as $e) {
            if (trim($e) !== '' && !filter_var(trim($e), FILTER_VALIDATE_EMAIL)) {
                $errs[] = "«{$e}» não é um email válido.";
            }
        }
        if ($v['alertas_ativos'] === '1' && ($v['smtp_host'] === '' || $v['email_de'] === '' || $v['alertas_para'] === '')) {
            $errs[] = 'Para ativar os alertas preencha o servidor SMTP, o remetente e os destinatários.';
        }
        if (!$errs) {
            // A palavra-passe guardada só serve para o servidor e utilizador onde foi escrita: se mudarem,
            // é apagada (salvo se vier uma nova), para nunca ser enviada a outro servidor
            $mudou = false;
            foreach (['smtp_host', 'smtp_port', 'smtp_seguranca', 'smtp_user'] as $k) {
                $mudou = $mudou || setting($k) !== $v[$k];
            }
            foreach ($v as $k => $x) {
                setting_set($k, $x);
            }
            $novaPass = (string)($_POST['smtp_pass'] ?? '');
            if (!empty($_POST['remover_pass'])) {
                setting_set('smtp_pass', '');
            } elseif ($novaPass !== '') {
                setting_set('smtp_pass', $novaPass);
            } elseif ($mudou && setting('smtp_pass') !== '') {
                setting_set('smtp_pass', '');
                flash('warn', 'O servidor, a porta, a segurança ou o utilizador SMTP mudaram: a palavra-passe guardada foi apagada. Escreva-a de novo, se for precisa.');
            }
            log_history('definicoes_alteradas', 'alertas', ($v['alertas_ativos'] === '1' ? 'ativos' : 'inativos') . '; SMTP ' . ($v['smtp_host'] ?: '—'));
            flash('success', 'Configuração dos alertas guardada.');
            redirect(url('alertas'));
        }
    }

    if ($acao === 'teste') {
        if (!alertas_configurados()) {
            flash('error', 'Preencha e guarde primeiro o servidor SMTP, o remetente e os destinatários.');
        } elseif (alerta_enviar('Email de teste', "Este é um email de teste enviado a pedido de " . username() . ".\nSe o recebeu, os alertas da DNSBL estão bem configurados.", true)) {
            flash('success', 'Email de teste enviado para ' . implode(', ', alertas_destinatarios()) . '.');
        } else {
            $h = db()->query("SELECT details FROM history WHERE action = 'alerta_falhou' ORDER BY id DESC LIMIT 1")->fetchColumn();
            flash('error', 'O email de teste não foi enviado: ' . $h);
        }
        redirect(url('alertas'));
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'queixas') {
    $max = (int)($_POST['queixas_max_dia'] ?? 50);
    $dias = (int)($_POST['queixas_repetir_dias'] ?? 30);
    if ($max < 1 || $max > 500 || $dias < 1 || $dias > 365) {
        flash('error', 'Valores inválidos: máximo por dia entre 1 e 500, intervalo entre 1 e 365 dias.');
    } else {
        setting_set('queixas_ativas', !empty($_POST['queixas_ativas']) ? '1' : '0');
        setting_set('queixas_auto_fornecedores', !empty($_POST['queixas_auto_fornecedores']) ? '1' : '0');
        setting_set('queixas_max_dia', (string)$max);
        setting_set('queixas_repetir_dias', (string)$dias);
        log_history('definicoes_alteradas', 'queixas ao abuse', setting('queixas_ativas') === '1' ? "ativas (máx. {$max}/dia, 1 a cada {$dias} dias)" : 'desligadas');
        flash('success', 'Queixas ao abuse: configuração guardada.');
        if (setting('queixas_ativas') === '1' && !queixas_smtp_ok()) {
            flash('warn', 'Falta o servidor SMTP ou o remetente: sem eles, nenhuma queixa é enviada.');
        }
    }
    redirect(url('alertas'));
}

$recentes = db()->query("SELECT * FROM history WHERE action IN ('alerta_enviado', 'alerta_falhou') ORDER BY id DESC LIMIT 15")->fetchAll();
$val = fn (string $k) => h($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST[$k]) ? (string)$_POST[$k] : setting($k));
?>
<?php if ($errs): ?>
    <div class="alert alert-error"><strong>A configuração não foi guardada:</strong>
        <ul><?php foreach ($errs as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<div class="grid grid-main">
    <form class="card" method="post" action="<?= h(url('alertas')) ?>">
        <?= csrf_field() ?><input type="hidden" name="acao" value="guardar">
        <header class="card-head">
            <div>
                <h2>Alertas por email</h2>
                <p class="muted">Avisos enviados quando algo precisa de atenção, mesmo sem abrir o backoffice</p>
            </div>
            <button class="btn btn-primary btn-sm" type="submit">Guardar</button>
        </header>
        <div class="card-body form-stack">
            <label class="check"><input type="checkbox" name="alertas_ativos" value="1"<?= setting('alertas_ativos') === '1' ? ' checked' : '' ?>> Enviar alertas</label>

            <label class="field">
                <span>Destinatários</span>
                <textarea name="alertas_para" rows="2" class="mono" placeholder="admin@3rhost.pt"><?= $val('alertas_para') ?></textarea>
                <small>Um ou mais emails, separados por linhas ou vírgulas.</small>
            </label>

            <h3 class="form-section">Servidor de envio (SMTP)</h3>
            <div class="field-row">
                <label class="field field-grow"><span>Servidor</span><input type="text" name="smtp_host" class="mono" value="<?= $val('smtp_host') ?>" placeholder="mail.3rhost.pt"></label>
                <label class="field"><span>Porta</span><input type="number" name="smtp_port" min="1" max="65535" value="<?= $val('smtp_port') ?>"></label>
                <label class="field">
                    <span>Segurança</span>
                    <select name="smtp_seguranca">
                        <?php foreach (['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'nenhuma' => 'Nenhuma (25)'] as $k => $l): ?>
                            <option value="<?= $k ?>"<?= setting('smtp_seguranca') === $k ? ' selected' : '' ?>><?= h($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="field-row">
                <label class="field field-grow"><span>Utilizador</span><input type="text" name="smtp_user" value="<?= $val('smtp_user') ?>" autocomplete="off" placeholder="Normalmente o email da conta"></label>
                <label class="field field-grow">
                    <span>Palavra-passe</span>
                    <input type="password" name="smtp_pass" autocomplete="new-password" placeholder="<?= setting('smtp_pass') !== '' ? 'Guardada — escreva para substituir' : '' ?>">
                </label>
            </div>
            <?php if (setting('smtp_pass') !== ''): ?>
                <label class="check"><input type="checkbox" name="remover_pass" value="1"> Remover a palavra-passe guardada</label>
            <?php endif; ?>
            <label class="field">
                <span>Remetente</span>
                <input type="text" name="email_de" class="mono" value="<?= $val('email_de') ?>" placeholder="dnsbl@3rhost.pt">
                <small>Use um endereço do domínio do servidor SMTP, para o email não ser rejeitado.</small>
            </label>
            <p class="muted small">Sugestão: crie uma caixa de correio própria no ISPmanager (por exemplo dnsbl@3rhost.pt) e use-a aqui.</p>
        </div>
    </form>

    <div class="stack">
        <section class="card">
            <header class="card-head">
                <div><h2>Testar</h2><p class="muted">Envia um email aos destinatários</p></div>
            </header>
            <div class="card-body">
                <form method="post" action="<?= h(url('alertas')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="teste">
                    <button class="btn btn-soft" type="submit"<?= alertas_configurados() ? '' : ' disabled' ?>><?= icon('refresh') ?>Enviar email de teste</button>
                </form>
            </div>
        </section>
        <section class="card">
            <header class="card-head"><div><h2>Quando é enviado um alerta</h2></div></header>
            <div class="card-body">
                <dl class="stats">
                    <div><dt>Servidor DNS sem serviço</dt><dd>no início e quando recupera</dd></div>
                    <div><dt>Certificado SSL</dt><dd>a 14, 7, 3 e 1 dias do fim, no próprio dia e quando expira</dd></div>
                    <div><dt>Erro na geração da zona</dt><dd>no início e quando resolve</dd></div>
                    <div><dt>Nova versão no GitHub</dt><dd>uma vez por versão</dd></div>
                    <div><dt>Cópia diária falhada</dt><dd>uma vez por erro</dd></div>
                    <div><dt>Denúncias novas</dt><dd>no máximo uma vez por hora</dd></div>
                    <div><dt>Pedidos de remoção novos</dt><dd>resumo, no máximo uma vez por hora</dd></div>
                    <div><dt>Spam de um servidor próprio</dt><dd>no máximo uma vez por hora</dd></div>
                </dl>
                <p class="muted small">Os alertas são enviados pela tarefa cron. Depois de uma falha de envio, ficam 15 minutos em pausa.</p>
            </div>
        </section>
        <form class="card" method="post" action="<?= h(url('alertas')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="queixas">
            <header class="card-head">
                <div><h2>Queixas ao abuse do operador</h2><p class="muted">Usa o servidor de email configurado acima</p></div>
                <button class="btn btn-primary btn-sm" type="submit">Guardar</button>
            </header>
            <div class="card-body form-stack">
                <label class="check"><input type="checkbox" name="queixas_ativas" value="1"<?= setting('queixas_ativas') === '1' ? ' checked' : '' ?>> Enviar queixas ao abuse do operador</label>
                <label class="check"><input type="checkbox" name="queixas_auto_fornecedores" value="1"<?= setting('queixas_auto_fornecedores') === '1' ? ' checked' : '' ?>> Enviar automaticamente as queixas de spam vindo de fornecedores protegidos</label>
                <div class="field-row">
                    <label class="field"><span>Máximo por dia</span><input type="number" name="queixas_max_dia" min="1" max="500" value="<?= h(setting('queixas_max_dia', '50')) ?>"></label>
                    <label class="field"><span>Uma por IP a cada (dias)</span><input type="number" name="queixas_repetir_dias" min="1" max="365" value="<?= h(setting('queixas_repetir_dias', '30')) ?>"></label>
                </div>
                <p class="muted small">Ao bloquear um IP nas Denúncias, a queixa vai para o contacto de abuse do operador da rede (obtido do RDAP), com o email da denúncia em anexo, tal como o cliente o enviou. Nos fornecedores protegidos (Gmail, SendGrid…) a queixa indica a conta responsável. Os servidores próprios nunca geram queixas para fora: geram um alerta para nós. As queixas são enviadas pela tarefa cron; as que passam do limite diário ficam para o dia seguinte.</p>
            </div>
        </form>
    </div>
</div>

<section class="card">
    <header class="card-head"><div><h2>Últimos alertas</h2></div></header>
    <div class="table-wrap">
        <?php if (!$recentes): ?>
            <p class="empty pad">Ainda não foi enviado nenhum alerta.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Data</th><th>Resultado</th><th>Assunto</th><th>Detalhes</th></tr></thead>
            <tbody>
            <?php foreach ($recentes as $r): ?>
                <tr>
                    <td class="nowrap"><?= h(fmt_dt($r['created_at'])) ?></td>
                    <td><span class="badge badge-<?= h(history_tone($r['action'])) ?>"><?= $r['action'] === 'alerta_enviado' ? 'Enviado' : 'Falhou' ?></span></td>
                    <td><?= h($r['target']) ?></td>
                    <td class="cell-wrap"><?= h($r['details']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</section>
