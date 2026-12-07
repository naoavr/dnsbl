<?php
/*
 * DNSBL v2.11 — confirmar identidade antes de ações sensíveis
 * (utilizadores, atualizações, servidores de email, certificado SSL).
 * Uma sessão roubada não chega para estas ações sem a palavra-passe (e o código, com dois passos).
 */
defined('APP_ROOT') || exit;
$db    = db();
$user  = current_user();
$erro  = '';
$volta = (string)($_SESSION['reauth_volta'] ?? 'painel');
if (!preg_match('/^[a-z_]+$/', $volta)) {
    $volta = 'painel';
}

$st = $db->prepare('SELECT * FROM users WHERE id = ?');
$st->execute([$user['id']]);
$eu = $st->fetch();
$comCodigo = (int)$eu['totp_ativo'] === 1;

// As falhas contam para o limite de tentativas do início de sessão (por utilizador)
$since = date('Y-m-d H:i:s', strtotime('-15 minutes'));
$st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at >= ?');
$st->execute([mb_strtolower($eu['username']), $since]);
$bloqueado = (int)$st->fetchColumn() >= 10;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass = (string)($_POST['palavra_passe'] ?? '');
    if ($bloqueado) {
        $erro = 'Demasiadas tentativas falhadas. Aguarde 15 minutos.';
    } elseif (!password_verify($pass, (string)$eu['password_hash'])
        || ($comCodigo && !totp_validar_utilizador($db, $eu, (string)($_POST['codigo'] ?? '')))) {
        $db->prepare('INSERT INTO login_attempts (ip, username, created_at) VALUES (?, ?, ?)')
           ->execute([login_ip_chave(client_ip()), mb_strtolower($eu['username']), now()]);
        log_history('sessao_falhada', $eu['username'], 'Confirmação de identidade falhada; IP ' . client_ip());
        $erro = $comCodigo ? 'A palavra-passe ou o código não estão corretos.' : 'A palavra-passe não está correta.';
    } else {
        $_SESSION['reauth_t'] = time();
        unset($_SESSION['reauth_volta']);
        redirect(url($volta));
    }
}
?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Confirmar identidade</h2>
                <p class="muted">A operação pedida é sensível. A confirmação vale 10 minutos.</p>
            </div>
        </header>
        <form class="card-body form-stack" method="post" action="<?= h(url('reautenticar')) ?>">
            <?= csrf_field() ?>
            <?php if ($erro !== ''): ?><div class="alert alert-error"><?= h($erro) ?></div><?php endif; ?>
            <label class="field"><span>Palavra-passe de <?= h($eu['username']) ?></span>
                <input type="password" name="palavra_passe" autocomplete="current-password" required autofocus></label>
            <?php if ($comCodigo): ?>
                <label class="field"><span>Código da aplicação de autenticação</span>
                    <input type="text" name="codigo" inputmode="numeric" pattern="[0-9 ]{6,7}" autocomplete="one-time-code" required></label>
            <?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Confirmar</button>
                <a class="btn btn-ghost" href="<?= h(url($volta)) ?>">Cancelar</a>
            </div>
        </form>
    </section>
    <section class="card">
        <header class="card-head"><div><h2>Porquê?</h2></div></header>
        <div class="card-body">
            <p class="muted small">Gerir utilizadores, instalar atualizações, mudar os servidores de email ou o certificado SSL e mexer na exportação da zona exigem que confirme a palavra-passe (e o código, se tiver a verificação em dois passos). Assim, quem tiver acesso a uma sessão aberta, por exemplo num computador esquecido, não consegue fazer estas operações.</p>
        </div>
    </section>
</div>
