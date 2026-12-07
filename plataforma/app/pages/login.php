<?php
defined('APP_ROOT') || exit;
/** Página de início de sessão (fora do layout). */

if (current_user()) {
    redirect(url('painel'));
}

$db    = db();
if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
    redirect(url('instalar'));
}
$error = '';
$userIn = '';
$ip    = client_ip();
$ipKey = login_ip_chave($ip);
$since = date('Y-m-d H:i:s', strtotime('-15 minutes'));
// Limites: 5 falhas por IP (ou rede /64 IPv6) e 10 falhas por utilizador, em 15 minutos
const LOGIN_MAX_IP         = 5;
const LOGIN_MAX_UTILIZADOR = 10;
const LOGIN_HASH_FICTICIO  = '$2y$10$ubelHTHivErwVq2nAvb1HObsofp4qMznI6ak0sW3Nu4F2zXcLUQIW'; // para nomes que não existem

$db->prepare('DELETE FROM login_attempts WHERE created_at < ?')->execute([date('Y-m-d H:i:s', strtotime('-1 day'))]);
$st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at >= ?');
$st->execute([$ipKey, $since]);
$attempts = (int)$st->fetchColumn();
$locked   = $attempts >= LOGIN_MAX_IP;

/** Conclui o início de sessão (depois da palavra-passe e, se ativa, do código TOTP). */
$iniciar = function (array $u) use ($db, $ip, $ipKey): void {
    session_regenerate_id(true);
    unset($_SESSION['2fa_uid'], $_SESSION['2fa_t'], $_SESSION['2fa_sv'], $_SESSION['csrf']); // ficha CSRF nova depois do login
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['inicio'] = time();
    $_SESSION['reauth_t'] = time(); // acabou de escrever a palavra-passe
    dispositivo_conhecido_marcar($u);
    $_SESSION['sv']  = (int)($u['session_ver'] ?? 0);
    $_SESSION['last_activity'] = time();
    $db->prepare('DELETE FROM login_attempts WHERE ip = ? OR username = ?')->execute([$ipKey, mb_strtolower($u['username'])]);
    $db->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute([now(), $u['id']]);
    log_history('sessao_iniciada', $u['username'], 'IP ' . $ip . ((int)$u['totp_ativo'] === 1 ? ' · com código TOTP' : ''), $u['username']);
    redirect(url('painel'));
};

// Segundo passo pendente (palavra-passe certa, falta o código): válido durante 5 minutos
$pend = null;
if (!empty($_SESSION['2fa_uid']) && time() - (int)($_SESSION['2fa_t'] ?? 0) <= 300) {
    $st = $db->prepare('SELECT * FROM users WHERE id = ? AND active = 1');
    $st->execute([(int)$_SESSION['2fa_uid']]);
    $pend = $st->fetch() ?: null;
    // A palavra-passe ou a verificação em dois passos mudou entretanto: o passo pendente deixa de valer
    if ($pend !== null && (int)($pend['session_ver'] ?? 0) !== (int)($_SESSION['2fa_sv'] ?? -1)) {
        $pend = null;
    }
}
if ($pend !== null) {
    // Muitas falhas para este utilizador (de qualquer IP) também cancelam o passo pendente
    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at >= ?');
    $st->execute([mb_strtolower($pend['username']), $since]);
    if ((int)$st->fetchColumn() >= LOGIN_MAX_UTILIZADOR) {
        $pend  = null;
        $error = 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.';
    }
}
if ($pend === null) {
    unset($_SESSION['2fa_uid'], $_SESSION['2fa_t'], $_SESSION['2fa_sv']);
}
if (isset($_GET['cancelar'])) {
    unset($_SESSION['2fa_uid'], $_SESSION['2fa_t'], $_SESSION['2fa_sv']);
    redirect(url('login'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $pend !== null && isset($_POST['codigo'])) {
    csrf_check();
    if ($locked) {
        $error = 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.';
    } elseif (totp_validar_utilizador($db, $pend, (string)$_POST['codigo'])) {
        $iniciar($pend);
    } else {
        $db->prepare('INSERT INTO login_attempts (ip, username, created_at) VALUES (?, ?, ?)')->execute([$ipKey, mb_strtolower($pend['username']), now()]);
        log_history('sessao_falhada', $pend['username'], 'Código TOTP errado; IP ' . $ip, '—');
        $error = ($attempts + 1 >= LOGIN_MAX_IP)
            ? 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.'
            : 'Código incorreto ou já usado. Escreva o código atual da aplicação.';
        $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at >= ?');
        $st->execute([mb_strtolower($pend['username']), $since]);
        $porUtilizador = (int)$st->fetchColumn() >= LOGIN_MAX_UTILIZADOR;
        if ($porUtilizador) {
            $error = 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.';
        }
        if ($attempts + 1 >= LOGIN_MAX_IP || $porUtilizador) {
            unset($_SESSION['2fa_uid'], $_SESSION['2fa_t'], $_SESSION['2fa_sv']);
            $pend = null;
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['codigo']) && !isset($_POST['utilizador'])) {
    // Código enviado depois de o passo pendente ter expirado ou sido cancelado: recomeça pela palavra-passe
    csrf_check();
    if ($error === '') {
        $error = 'O pedido do código expirou. Inicie sessão novamente.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    unset($_SESSION['2fa_uid'], $_SESSION['2fa_t'], $_SESSION['2fa_sv']);
    $pend = null;
    $userIn = trim((string)($_POST['utilizador'] ?? ''));
    $pass   = (string)($_POST['palavra_passe'] ?? '');

    $st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND username <> \'\' AND created_at >= ?');
    $st->execute([mb_strtolower(mb_substr($userIn, 0, 64)), $since]);
    if ((int)$st->fetchColumn() >= LOGIN_MAX_UTILIZADOR && !dispositivo_conhecido($userIn)) {
        // Muitas falhas para este utilizador, vindas de vários IPs. Não se aplica a um browser onde
        // este utilizador já entrou (cookie de dispositivo conhecido): quem tenta adivinhar não o bloqueia
        $locked = true;
    }

    if ($locked) {
        $error = 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.';
    } else {
        $st = $db->prepare('SELECT * FROM users WHERE username = ?');
        $st->execute([$userIn]);
        $u = $st->fetch();
        // Mesmo custo com ou sem utilizador: o tempo de resposta não revela se o nome existe
        $passOk = password_verify($pass, $u ? (string)$u['password_hash'] : LOGIN_HASH_FICTICIO) && $u;
        if ($u && (int)($u['active'] ?? 1) !== 1 && $passOk) {
            log_history('sessao_falhada', $userIn, 'Utilizador desativado; IP ' . $ip, '—');
            $error = 'Este utilizador está desativado.';
        } elseif ($u && $passOk) {
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                   ->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
            }
            if ((int)$u['totp_ativo'] === 1) {
                if (totp_chave_utilizador($u) === '') {
                    // Chave ilegível (ex.: base de dados reposta sem config/segredos.key): nunca entra sem o segundo passo
                    log_history('sessao_falhada', $u['username'], 'Chave TOTP ilegível; IP ' . $ip, '—');
                    $error = 'Não é possível validar o código deste utilizador (chave ilegível). Desative a verificação em dois passos no servidor: php bin/desativar-2fa.php ' . $u['username'];
                } else {
                    // Palavra-passe certa: falta o código da aplicação
                    session_regenerate_id(true);
                    $_SESSION['2fa_uid'] = (int)$u['id'];
                    $_SESSION['2fa_t']   = time();
                    $_SESSION['2fa_sv']  = (int)($u['session_ver'] ?? 0);
                    redirect(url('login'));
                }
            } else {
                $iniciar($u);
            }
        }
        if ($error === '') { // (com a palavra-passe certa, os ramos acima já redirecionaram ou deram erro)
            $db->prepare('INSERT INTO login_attempts (ip, username, created_at) VALUES (?, ?, ?)')->execute([$ipKey, mb_strtolower(mb_substr($userIn, 0, 64)), now()]);
            log_history('sessao_falhada', $userIn, 'IP ' . $ip, '—');
            $error = ($attempts + 1 >= LOGIN_MAX_IP)
                ? 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.'
                : 'Utilizador ou palavra-passe incorretos.';
        }
    }
}

$brand    = $GLOBALS['CONFIG']['brand'] ?? 'DNSBL';
?><!doctype html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Iniciar sessão · <?= h($brand) ?> DNSBL</title>
<link rel="stylesheet" href="assets/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body class="login">
<section class="login-side">
    <div class="login-brand"><?= brand_mark() ?></div>
    <div class="login-pitch">
        <h1>Gerir a lista negra<span>de <?= h($brand) ?>.</span></h1>
        <p>IPs bloqueados, intervalos protegidos e a zona DNS consultada pelos servidores de correio, a partir de um só painel.</p>
    </div>
    <div class="login-foot">© <?= date('Y') ?> <?= h($brand) ?> · DNSBL v<?= h(APP_VERSION) ?></div>
</section>
<section class="login-main">
    <form class="login-form" method="post" action="<?= h(url('login')) ?>" novalidate>
        <?= csrf_field() ?>
        <h2><?= $pend !== null ? 'Verificação em dois passos' : 'Iniciar sessão' ?></h2>
        <p class="muted"><?= $pend !== null ? 'Confirme a entrada com o código da sua aplicação de autenticação.' : 'Aceda ao backoffice da lista negra.' ?></p>

        <?php foreach (flashes() as [$type, $msg]): ?>
            <div class="alert alert-<?= h($type) ?>" role="status"><?= h($msg) ?></div>
        <?php endforeach; ?>
        <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if ($pend !== null): ?>
        <label class="field">
            <span>Código da aplicação de autenticação</span>
            <input type="text" name="codigo" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" class="mono codigo-2fa" required autofocus>
            <small>Utilizador <?= h($pend['username']) ?>. Escreva os 6 dígitos que a aplicação mostra agora.</small>
        </label>
        <button class="btn btn-primary btn-block btn-lg" type="submit">Confirmar</button>
        <p class="login-alt"><a href="<?= h(url('login', ['cancelar' => 1])) ?>">Cancelar e voltar ao início</a></p>
        <?php else: ?>
        <label class="field">
            <span>Utilizador</span>
            <input type="text" name="utilizador" value="<?= h($userIn) ?>" autocomplete="username" required autofocus>
        </label>
        <label class="field">
            <span>Palavra-passe</span>
            <input type="password" name="palavra_passe" autocomplete="current-password" required>
        </label>
        <button class="btn btn-primary btn-block btn-lg" type="submit">Entrar</button>
        <?php endif; ?>
    </form>
</section>
</body>
</html>
