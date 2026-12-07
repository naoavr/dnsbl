<?php
defined('APP_ROOT') || exit;
/** Criação do primeiro administrador pelo browser (só existe enquanto não houver utilizadores). */

$db = db();
if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
    redirect(url('login'));
}

$codeFile = APP_ROOT . '/data/codigo-instalacao.txt';
if (!is_file($codeFile)) {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code  = '';
    for ($i = 0; $i < 8; $i++) {
        $code .= $chars[random_int(0, strlen($chars) - 1)];
    }
    $code = substr($code, 0, 4) . '-' . substr($code, 4);
    @file_put_contents($codeFile, "Código de instalação da DNSBL: {$code}\n\nEste ficheiro é apagado automaticamente depois de criar o administrador.\n");
    @chmod($codeFile, 0640);
}
$expected = '';
if (is_file($codeFile) && preg_match('/([A-Z0-9]{4}-[A-Z0-9]{4})/', (string)file_get_contents($codeFile), $m)) {
    $expected = $m[1];
}

$ip     = client_ip();
$errors = [];
$form   = ['utilizador' => 'admin'];

$st = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at >= ?');
$st->execute([$ip, date('Y-m-d H:i:s', strtotime('-15 minutes'))]);
$locked = (int)$st->fetchColumn() >= 5;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $form['utilizador'] = trim((string)($_POST['utilizador'] ?? ''));
    $codigo = strtoupper(trim((string)($_POST['codigo'] ?? '')));
    $pass   = (string)($_POST['palavra_passe'] ?? '');
    $conf   = (string)($_POST['confirmar'] ?? '');

    if ($locked) {
        $errors[] = 'Demasiadas tentativas falhadas. Aguarde 15 minutos e tente novamente.';
    } elseif ($expected === '' || !hash_equals($expected, $codigo)) {
        $db->prepare('INSERT INTO login_attempts (ip, created_at) VALUES (?, ?)')->execute([$ip, now()]);
        $errors[] = 'O código de instalação não está correto.';
    } else {
        if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $form['utilizador'])) {
            $errors[] = 'O utilizador tem de ter 3 a 32 caracteres: letras, números, ponto, hífen ou _.';
        }
        if (mb_strlen($pass) < 10) {
            $errors[] = 'A palavra-passe tem de ter pelo menos 10 caracteres.';
        }
        if ($pass !== $conf) {
            $errors[] = 'A confirmação não coincide com a palavra-passe.';
        }
    }

    if (!$errors) {
        $db->prepare('INSERT INTO users (username, password_hash, created_at, last_login_at) VALUES (?, ?, ?, ?)')
           ->execute([$form['utilizador'], password_hash($pass, PASSWORD_DEFAULT), now(), now()]);
        $uid = (int)$db->lastInsertId();
        @unlink($codeFile);
        $db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
        log_history('utilizador_criado', $form['utilizador'], 'Instalação pelo browser', $form['utilizador']);
        session_regenerate_id(true);
        $_SESSION['uid'] = $uid;
        $_SESSION['sv']  = 0;
        $_SESSION['last_activity'] = time();
        flash('success', 'Administrador criado. Comece por rever as Definições e adicionar os IPs dos seus servidores em Protegidos.');
        redirect(url('definicoes'));
    }
}

$brand = $GLOBALS['CONFIG']['brand'] ?? 'DNSBL';
?><!doctype html>
<html lang="pt-PT">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Instalação · <?= h($brand) ?> DNSBL</title>
<link rel="stylesheet" href="assets/app.css?v=<?= h(APP_VERSION) ?>">
</head>
<body class="login">
<section class="login-side">
    <div class="login-brand"><?= brand_mark() ?></div>
    <div class="login-pitch">
        <h1>Instalar a lista negra<span>de <?= h($brand) ?>.</span></h1>
        <p>Crie o administrador do backoffice. Depois disso esta página deixa de existir.</p>
    </div>
    <div class="login-foot">© <?= date('Y') ?> <?= h($brand) ?> · DNSBL v<?= h(APP_VERSION) ?></div>
</section>
<section class="login-main">
    <form class="login-form" method="post" action="<?= h(url('instalar')) ?>" novalidate>
        <?= csrf_field() ?>
        <h2>Criar administrador</h2>
        <p class="muted">Para confirmar que é o responsável pelo site, abra no gestor de ficheiros do ISPmanager o ficheiro <code>data/codigo-instalacao.txt</code> e copie o código.</p>

        <?php if ($expected === ''): ?>
            <div class="alert alert-error">Não foi possível criar o código de instalação: a pasta <code>data/</code> não tem permissão de escrita para o PHP.</div>
        <?php endif; ?>
        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert"><ul><?php foreach ($errors as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>

        <label class="field">
            <span>Código de instalação</span>
            <input type="text" name="codigo" class="mono" placeholder="XXXX-XXXX" autocomplete="off" required autofocus>
        </label>
        <label class="field">
            <span>Utilizador</span>
            <input type="text" name="utilizador" value="<?= h($form['utilizador']) ?>" autocomplete="username" required>
        </label>
        <label class="field">
            <span>Palavra-passe</span>
            <input type="password" name="palavra_passe" autocomplete="new-password" minlength="10" required>
        </label>
        <label class="field">
            <span>Confirmar palavra-passe</span>
            <input type="password" name="confirmar" autocomplete="new-password" minlength="10" required>
        </label>
        <button class="btn btn-primary btn-block btn-lg" type="submit">Criar administrador</button>
    </form>
</section>
</body>
</html>
