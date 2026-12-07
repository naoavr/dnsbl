<?php
defined('APP_ROOT') || exit;
/** Página pública: consultar um IP e pedir a remoção (sem sessão de utilizador). */

$brand   = $GLOBALS['CONFIG']['brand'] ?? 'DNSBL';
$zona    = setting('zone');
$ativa   = setting('remocao_ativa', '1') === '1';
$ipIn    = trim((string)($_GET['ip'] ?? $_POST['ip'] ?? ''));
$erro    = '';
$errosPedido = [];
$entrada = null;
$valido  = false;
$enviado = false;
$form    = ['email' => '', 'nome' => '', 'mensagem' => ''];

if ($ipIn !== '') {
    if (filter_var($ipIn, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        $erro = "«{$ipIn}» não é um endereço IPv4 válido. / Not a valid IPv4 address.";
    } elseif (($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['acao'] ?? '') !== 'pedido') && !pub_limite('consulta', PUB_CONSULTAS_HORA)) {
        // Conta todas as consultas (GET ou POST); o envio de um pedido tem o seu próprio limite
        $erro = 'Demasiadas consultas. Tente daqui a uma hora. / Too many lookups, please try again in an hour.';
    } else {
        $valido  = true;
        $entrada = pub_estado_ip($ipIn);
    }
}

if ($valido && $ativa && $entrada && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'pedido') {
    csrf_check();
    $form = [
        'email'    => trim((string)($_POST['email'] ?? '')),
        'nome'     => trim((string)($_POST['nome'] ?? '')),
        'mensagem' => trim((string)($_POST['mensagem'] ?? '')),
    ];
    $robo = trim((string)($_POST['website'] ?? '')) !== '';
    if (!pub_desafio_ok(trim((string)($_POST['pow'] ?? ''))) || $robo) {
        $errosPedido[] = 'A verificação automática do browser falhou ou expirou. Aguarde que termine e envie de novo. / The browser verification failed or expired; wait for it to finish and send again.';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $form['email'])) {
        $errosPedido[] = 'Indique um email válido. / Please enter a valid email.';
    }
    if (mb_strlen($form['mensagem']) < 10 || mb_strlen($form['mensagem']) > 2000) {
        $errosPedido[] = 'Explique em 10 a 2000 caracteres porque deve ser removido. / Please explain (10–2000 characters).';
    }
    if (mb_strlen($form['nome']) > 120) {
        $errosPedido[] = 'O nome é demasiado longo. / Name too long.';
    }
    if (!$errosPedido) {
        $st = db()->prepare("SELECT COUNT(*) FROM removal_requests WHERE ip = ? AND status = 'pendente'");
        $st->execute([$ipIn]);
        if ((int)$st->fetchColumn() > 0) {
            $errosPedido[] = 'Já existe um pedido pendente para este IP. Será analisado em breve. / A request for this IP is already pending.';
        } elseif (!pub_limite('pedido', PUB_PEDIDOS_HORA)) {
            $errosPedido[] = 'Demasiados pedidos. Tente daqui a uma hora. / Too many requests, please try again in an hour.';
        }
    }
    if (!$errosPedido) {
        db()->prepare('INSERT INTO removal_requests (ip, entry_id, email, name, message, client_ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$ipIn, $entrada['id'], $form['email'], $form['nome'], $form['mensagem'], client_ip(), now()]);
        log_history('remocao_pedida', $ipIn, $form['email'] . ($form['nome'] !== '' ? " ({$form['nome']})" : ''), 'público');
        if (setting('alertas_ativos') === '1' && alertas_configurados()) {
            alerta_enviar("Pedido de remoção: {$ipIn}", "Foi pedido a remoção de {$ipIn} (entrada {$entrada['cidr']}).\n\n"
                . "Requerente: {$form['email']}" . ($form['nome'] !== '' ? " ({$form['nome']})" : '') . "\n\nMensagem:\n{$form['mensagem']}\n\n"
                . 'Decida em Lista negra → Pedidos de remoção.');
        }
        $enviado = true;
    }
}

$desafio = ($valido && $entrada && $ativa && !$enviado) ? pub_desafio() : '';
$publicarMotivo = setting('publish_reason') === '1';
?><!doctype html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Consultar a lista negra <?= h($zona) ?></title>
<link rel="stylesheet" href="assets/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body class="login publico">
<section class="login-side">
    <div class="login-brand"><?= brand_mark() ?></div>
    <div class="login-pitch">
        <h1>Lista negra<span><?= h($zona) ?></span></h1>
        <p>Verifique se um endereço IP está bloqueado pelos servidores de correio da <?= h($brand) ?> e, se estiver por engano, peça a sua remoção.</p>
        <p class="en">Check whether an IP address is blocked by <?= h($brand) ?> mail servers and request its removal if it was listed by mistake.</p>
    </div>
    <div class="login-foot">© <?= date('Y') ?> <?= h($brand) ?></div>
</section>
<section class="login-main">
    <div class="login-form publico-form">
        <h2>Consultar um IP</h2>
        <p class="muted">Check an IP address</p>

        <form method="get" action="index.php" class="test-form">
            <input type="hidden" name="p" value="verificar">
            <label class="search search-lg">
                <?= icon('search') ?>
                <input type="text" name="ip" value="<?= h($ipIn) ?>" class="mono" placeholder="Ex.: 192.0.2.10" aria-label="Endereço IP" required>
            </label>
            <button class="btn btn-primary" type="submit">Consultar</button>
        </form>

        <?php if ($erro !== ''): ?>
            <div class="alert alert-error"><?= h($erro) ?></div>
        <?php elseif ($valido && !$entrada): ?>
            <div class="alert alert-success"><strong><?= h($ipIn) ?> não está listado.</strong><br>
                <span class="small">Not listed. Se o seu email foi rejeitado, a causa é outra: contacte o destinatário.</span></div>
        <?php elseif ($valido && $entrada): ?>
            <div class="alert alert-error">
                <strong><?= h($ipIn) ?> está listado</strong> desde <?= h(fmt_dt($entrada['created_at'], false)) ?><?= $entrada['expires_at'] ? ' até ' . h(fmt_dt($entrada['expires_at'], false)) : '' ?>.
                <?php if ($publicarMotivo && trim((string)$entrada['reason']) !== ''): ?><br>Motivo: <?= h($entrada['reason']) ?><?php endif; ?>
                <br><span class="small">This IP is listed<?= $entrada['cidr'] !== $ipIn ? ' (network ' . h($entrada['cidr']) . ')' : '' ?>.</span>
            </div>

            <?php if ($enviado): ?>
                <div class="alert alert-success">Pedido recebido. Vai ser analisado e, se indicou o email, receberá a resposta.<br>
                    <span class="small">Request received. You will be notified by email.</span></div>
            <?php elseif (!$ativa): ?>
                <p class="muted">Os pedidos de remoção estão temporariamente indisponíveis.</p>
            <?php else: ?>
                <form method="post" action="index.php?p=verificar" class="form-stack" data-pow="<?= h($desafio) ?>" data-pow-bits="<?= PUB_POW_BITS ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="acao" value="pedido">
                    <input type="hidden" name="ip" value="<?= h($ipIn) ?>">
                    <h3 class="form-section">Pedir a remoção <span class="muted small">/ Request removal</span></h3>
                    <?php if ($errosPedido): ?>
                        <div class="alert alert-error"><ul><?php foreach ($errosPedido as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
                    <?php endif; ?>
                    <label class="field"><span>Email <span class="muted small">/ Email</span></span><input type="email" name="email" value="<?= h($form['email']) ?>" required></label>
                    <label class="field"><span>Nome ou empresa <span class="muted small">/ Name or company (opcional)</span></span><input type="text" name="nome" maxlength="120" value="<?= h($form['nome']) ?>"></label>
                    <label class="field">
                        <span>Porque deve ser removido? <span class="muted small">/ Why should it be removed?</span></span>
                        <textarea name="mensagem" rows="4" maxlength="2000" required><?= h($form['mensagem']) ?></textarea>
                        <small>Indique o servidor de correio, o domínio e o que foi corrigido. / Tell us your mail server, domain and what was fixed.</small>
                    </label>
                    <input type="hidden" name="pow" value="">
                    <div class="hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
                    <div class="pow-estado" hidden><span class="dot"></span><span class="pow-texto">A verificar o browser (alguns segundos)… / Verifying your browser (a few seconds)…</span></div>
                    <noscript><div class="alert alert-warn">É preciso JavaScript para enviar o pedido. / JavaScript is required to send the request.</div></noscript>
                    <button class="btn btn-primary btn-block" type="submit">Enviar pedido / Send request</button>
                </form>
                <script src="assets/pow.js?v=<?= h(APP_VERSION) ?>"></script>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
</body>
</html>
