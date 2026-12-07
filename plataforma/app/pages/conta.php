<?php
defined('APP_ROOT') || exit;
$db     = db();
$user   = current_user();
$errors = [];
$errosTotp = [];

$st = $db->prepare('SELECT * FROM users WHERE id = ?');
$st->execute([$user['id']]);
$eu = $st->fetch();
$totpAtivo = (int)$eu['totp_ativo'] === 1;

/** Termina as outras sessões deste utilizador; a atual continua. */
$terminarOutras = function () use ($db, $user): void {
    $db->prepare('UPDATE users SET session_ver = session_ver + 1 WHERE id = ?')->execute([$user['id']]);
    $st = $db->prepare('SELECT session_ver FROM users WHERE id = ?');
    $st->execute([$user['id']]);
    $_SESSION['sv'] = (int)$st->fetchColumn();
};

// Chave nova em configuração (fica na sessão até ser confirmada com um código; 15 minutos)
if (!empty($_SESSION['totp_nova']) && time() - (int)($_SESSION['totp_nova_t'] ?? 0) > 900) {
    unset($_SESSION['totp_nova'], $_SESSION['totp_nova_t']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? 'palavra_passe');

    if ($acao === 'totp_iniciar' && !$totpAtivo) {
        $_SESSION['totp_nova']   = totp_nova_chave();
        $_SESSION['totp_nova_t'] = time();
        redirect(url('conta') . '#dois-passos');

    } elseif ($acao === 'totp_cancelar') {
        unset($_SESSION['totp_nova'], $_SESSION['totp_nova_t']);
        redirect(url('conta'));

    } elseif ($acao === 'totp_ativar' && !$totpAtivo) {
        $chave = (string)($_SESSION['totp_nova'] ?? '');
        $c = $chave !== '' ? totp_verificar($chave, (string)($_POST['codigo'] ?? '')) : null;
        if ($chave === '') {
            $errosTotp[] = 'A configuração expirou. Comece de novo.';
        } elseif ($c === null) {
            $errosTotp[] = 'O código não está correto. Confirme que a hora do telemóvel está certa e escreva o código atual.';
        } elseif (segredo_cifrar($chave) === $chave) {
            $errosTotp[] = 'Não foi possível guardar a chave cifrada (config/ sem permissão de escrita para criar config/segredos.key).';
        } else {
            $db->prepare('UPDATE users SET totp_secret = ?, totp_ativo = 1, totp_ultimo = ? WHERE id = ?')
               ->execute([segredo_cifrar($chave), $c, $user['id']]);
            unset($_SESSION['totp_nova'], $_SESSION['totp_nova_t']);
            $terminarOutras();
            session_regenerate_id(true);
            log_history('totp_ativado', $user['username'], 'As outras sessões abertas foram terminadas');
            flash('success', 'Verificação em dois passos ativada. A partir de agora, o início de sessão pede o código da aplicação.');
            redirect(url('conta'));
        }

    } elseif ($acao === 'totp_desativar' && $totpAtivo) {
        if (totp_obrigatorio()) {
            $errosTotp[] = 'A verificação em dois passos é obrigatória para todos os utilizadores (Utilizadores).';
        } elseif (!password_verify((string)($_POST['palavra_passe'] ?? ''), (string)$eu['password_hash'])) {
            $errosTotp[] = 'A palavra-passe não está correta.';
        } elseif (!totp_validar_utilizador($db, $eu, (string)($_POST['codigo'] ?? ''))) {
            $errosTotp[] = 'O código não está correto ou já foi usado.';
        } else {
            $db->prepare("UPDATE users SET totp_secret = '', totp_ativo = 0, totp_ultimo = 0 WHERE id = ?")->execute([$user['id']]);
            log_history('totp_desativado', $user['username'], 'Pelo próprio');
            flash('success', 'Verificação em dois passos desativada.');
            redirect(url('conta'));
        }

    } elseif ($acao === 'palavra_passe') {
        $atual = (string)($_POST['atual'] ?? '');
        $nova  = (string)($_POST['nova'] ?? '');
        $conf  = (string)($_POST['confirmar'] ?? '');

        if (!password_verify($atual, (string)$eu['password_hash'])) {
            $errors[] = 'A palavra-passe atual não está correta.';
        }
        if (mb_strlen($nova) < 10) {
            $errors[] = 'A nova palavra-passe tem de ter pelo menos 10 caracteres.';
        }
        if ($nova !== $conf) {
            $errors[] = 'A confirmação não coincide com a nova palavra-passe.';
        }
        if (!$errors) {
            $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($nova, PASSWORD_DEFAULT), $user['id']]);
            $terminarOutras(); // esta sessão continua; as outras terminam
            log_history('palavra_passe_alterada', $user['username'], 'As outras sessões abertas foram terminadas');
            session_regenerate_id(true);
            flash('success', 'Palavra-passe alterada. As sessões abertas noutros dispositivos foram terminadas.');
            redirect(url('painel'));
        }
    }
}
$nova = (string)($_SESSION['totp_nova'] ?? '');
?>
<div class="stack">
<section class="card">
    <header class="card-head">
        <div>
            <h2>Alterar palavra-passe</h2>
            <p class="muted">Utilizador <?= h($user['username']) ?></p>
        </div>
    </header>
    <form class="card-body form-stack" method="post" action="<?= h(url('conta')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="acao" value="palavra_passe">
        <?php if ($errors): ?>
            <div class="alert alert-error"><ul><?php foreach ($errors as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <div class="field-row">
            <label class="field field-grow"><span>Palavra-passe atual</span><input type="password" name="atual" autocomplete="current-password" required></label>
            <label class="field field-grow"><span>Nova palavra-passe</span><input type="password" name="nova" autocomplete="new-password" minlength="10" required><small>Pelo menos 10 caracteres.</small></label>
            <label class="field field-grow"><span>Confirmar nova palavra-passe</span><input type="password" name="confirmar" autocomplete="new-password" minlength="10" required></label>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Alterar palavra-passe</button></div>
    </form>
</section>

<section class="card" id="dois-passos">
    <header class="card-head">
        <div>
            <h2>Verificação em dois passos</h2>
            <p class="muted">Além da palavra-passe, o início de sessão pede um código de 6 dígitos de uma aplicação de autenticação (Google Authenticator, Microsoft Authenticator, Aegis, 1Password, Bitwarden…).</p>
        </div>
        <?= $totpAtivo ? '<span class="badge badge-ok">Ativa</span>' : '<span class="badge badge-warn">Desativada</span>' ?>
    </header>
    <div class="card-body form-stack">
        <?php if ($errosTotp): ?>
            <div class="alert alert-error"><ul><?php foreach ($errosTotp as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <?php if (totp_obrigatorio() && !$totpAtivo): ?>
            <div class="alert alert-warn">A verificação em dois passos é obrigatória. Ative-a para poder usar o backoffice.</div>
        <?php endif; ?>

        <?php if ($totpAtivo): ?>
            <p>Para desativar, confirme com a palavra-passe e o código atual da aplicação.<?= totp_obrigatorio() ? ' Neste momento é obrigatória para todos e não pode ser desativada.' : '' ?></p>
            <?php if (!totp_obrigatorio()): ?>
            <form method="post" action="<?= h(url('conta')) ?>#dois-passos" class="form-stack">
                <?= csrf_field() ?>
                <input type="hidden" name="acao" value="totp_desativar">
                <div class="field-row">
                    <label class="field field-grow"><span>Palavra-passe</span><input type="password" name="palavra_passe" autocomplete="current-password" required></label>
                    <label class="field field-grow"><span>Código da aplicação</span><input type="text" name="codigo" inputmode="numeric" maxlength="7" autocomplete="one-time-code" class="mono" required></label>
                </div>
                <div class="form-actions"><button class="btn btn-ghost" type="submit">Desativar</button></div>
            </form>
            <?php endif; ?>

        <?php elseif ($nova !== ''): ?>
            <div class="totp-config">
                <div class="totp-qr" data-qr="<?= h(totp_uri($nova, $user['username'])) ?>" aria-label="Código QR para a aplicação de autenticação"></div>
                <div class="form-stack">
                    <p><strong>1.</strong> Na aplicação de autenticação, acrescente uma conta lendo o código QR.<br>
                       Se não conseguir ler, escreva esta chave:</p>
                    <div class="copy-field">
                        <input type="text" id="totp-chave" class="mono" value="<?= h(trim(chunk_split($nova, 4, ' '))) ?>" readonly aria-label="Chave">
                        <button class="btn btn-soft" type="button" data-copy="#totp-chave"><?= icon('copy') ?>Copiar</button>
                    </div>
                    <p><strong>2.</strong> Escreva o código de 6 dígitos que a aplicação mostra, para confirmar.</p>
                    <form method="post" action="<?= h(url('conta')) ?>#dois-passos" class="form-stack">
                        <?= csrf_field() ?>
                        <input type="hidden" name="acao" value="totp_ativar">
                        <label class="field"><span>Código</span><input type="text" name="codigo" inputmode="numeric" maxlength="7" autocomplete="one-time-code" class="mono codigo-2fa" required autofocus></label>
                        <div class="form-actions">
                            <button class="btn btn-primary" type="submit">Ativar</button>
                        </div>
                    </form>
                    <form method="post" action="<?= h(url('conta')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="acao" value="totp_cancelar">
                        <button class="btn btn-ghost" type="submit">Cancelar</button>
                    </form>
                </div>
            </div>
            <script src="assets/vendor/qrcode.js?v=<?= h(APP_VERSION) ?>"></script>

        <?php else: ?>
            <p>Se perder o telemóvel, outro utilizador pode desativar a sua verificação em <strong>Utilizadores</strong>; no servidor: <code>php bin/desativar-2fa.php <?= h($user['username']) ?></code>.</p>
            <form method="post" action="<?= h(url('conta')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="acao" value="totp_iniciar">
                <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('lock') ?>Ativar a verificação em dois passos</button></div>
            </form>
        <?php endif; ?>
    </div>
</section>
</div>
