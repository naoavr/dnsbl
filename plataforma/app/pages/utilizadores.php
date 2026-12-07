<?php
defined('APP_ROOT') || exit;

$db   = db();
$eu   = current_user();
$errs = [];
$form = ['utilizador' => ''];

$ativos = fn (): int => (int)$db->query('SELECT COUNT(*) FROM users WHERE active = 1')->fetchColumn();
$obter  = function (int $id) use ($db): ?array {
    $st = $db->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
};
$validarSenha = function (string $p1, string $p2): ?string {
    if (mb_strlen($p1) < 10) return 'A palavra-passe tem de ter pelo menos 10 caracteres.';
    if ($p1 !== $p2) return 'A confirmação não coincide com a palavra-passe.';
    return null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    reauth_exigir('utilizadores', 'gerir utilizadores');
    $acao = (string)($_POST['acao'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($acao === 'criar') {
        $form['utilizador'] = trim((string)($_POST['utilizador'] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9._-]{3,32}$/', $form['utilizador'])) {
            $errs[] = 'O utilizador tem de ter 3 a 32 caracteres: letras, números, ponto, hífen ou _.';
        }
        if ($e = $validarSenha((string)($_POST['palavra_passe'] ?? ''), (string)($_POST['confirmar'] ?? ''))) {
            $errs[] = $e;
        }
        // Sem distinguir maiúsculas: «Admin» ao lado de «admin» confundia o histórico e os limites
        $st = $db->prepare('SELECT username FROM users WHERE lower(username) = lower(?)');
        $st->execute([$form['utilizador']]);
        if (($existe = $st->fetchColumn()) !== false) {
            $errs[] = "Já existe o utilizador «{$existe}».";
        }
        if (!$errs) {
            $db->prepare('INSERT INTO users (username, password_hash, created_at, active) VALUES (?, ?, ?, 1)')
               ->execute([$form['utilizador'], password_hash((string)$_POST['palavra_passe'], PASSWORD_DEFAULT), now()]);
            log_history('utilizador_criado', $form['utilizador'], 'Criado por ' . $eu['username']);
            flash('success', "Utilizador «{$form['utilizador']}» criado.");
            redirect(url('utilizadores'));
        }
    } elseif ($acao === 'totp_obrigatorio') {
        $v = !empty($_POST['obrigatorio']) ? '1' : '0';
        setting_set('totp_obrigatorio', $v);
        log_history('definicoes_alteradas', 'Verificação em dois passos', $v === '1' ? 'Obrigatória para todos' : 'Opcional', $eu['username']);
        flash('success', $v === '1'
            ? 'A verificação em dois passos passou a ser obrigatória. Quem não a tiver ativa só consegue abrir a página da conta, para a ativar.'
            : 'A verificação em dois passos passou a ser opcional.');
        redirect(url('utilizadores'));
    } elseif (in_array($acao, ['desativar', 'ativar', 'eliminar', 'redefinir', 'totp_desativar'], true)) {
        $u = $obter($id);
        if (!$u) {
            flash('error', 'Utilizador não encontrado.');
            redirect(url('utilizadores'));
        }
        $proprio = (int)$u['id'] === (int)$eu['id'];

        if ($acao === 'desativar') {
            if ($proprio) {
                flash('error', 'Não pode desativar o seu próprio utilizador.');
            } elseif ((int)$u['active'] === 1 && $ativos() <= 1) {
                flash('error', 'Tem de ficar pelo menos um utilizador ativo.');
            } else {
                $db->prepare('UPDATE users SET active = 0, session_ver = session_ver + 1 WHERE id = ?')->execute([$id]);
                log_history('utilizador_desativado', $u['username'], 'Por ' . $eu['username']);
                flash('success', "«{$u['username']}» foi desativado; as sessões abertas terminam no próximo pedido.");
            }
        } elseif ($acao === 'ativar') {
            $db->prepare('UPDATE users SET active = 1, session_ver = session_ver + 1 WHERE id = ?')->execute([$id]);
            log_history('utilizador_ativado', $u['username'], 'Por ' . $eu['username']);
            flash('success', "«{$u['username']}» foi ativado.");
        } elseif ($acao === 'eliminar') {
            if ($proprio) {
                flash('error', 'Não pode eliminar o seu próprio utilizador.');
            } elseif ((int)$u['active'] === 1) {
                flash('error', 'Desative o utilizador antes de o eliminar.');
            } else {
                $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
                log_history('utilizador_eliminado', $u['username'], 'Por ' . $eu['username']);
                flash('success', "«{$u['username']}» foi eliminado. O histórico das suas ações mantém-se.");
            }
        } elseif ($acao === 'totp_desativar') {
            // Ex.: telemóvel perdido. O próprio desativa na página da conta (com palavra-passe e código).
            if ($proprio) {
                flash('error', 'Desative a sua verificação em dois passos na página da conta.');
            } else {
                $db->prepare("UPDATE users SET totp_secret = '', totp_ativo = 0, totp_ultimo = 0, session_ver = session_ver + 1 WHERE id = ?")->execute([$id]);
                log_history('totp_desativado', $u['username'], 'Por ' . $eu['username'] . '; sessões abertas terminadas');
                flash('success', "Verificação em dois passos de «{$u['username']}» desativada; as sessões abertas desse utilizador foram terminadas."
                    . (totp_obrigatorio() ? ' Como é obrigatória, terá de a ativar de novo ao entrar.' : ''));
            }
        } elseif ($acao === 'redefinir') {
            if ($e = $validarSenha((string)($_POST['palavra_passe'] ?? ''), (string)($_POST['confirmar'] ?? ''))) {
                flash('error', $e);
            } else {
                $db->prepare('UPDATE users SET password_hash = ?, session_ver = session_ver + 1 WHERE id = ?')
                   ->execute([password_hash((string)$_POST['palavra_passe'], PASSWORD_DEFAULT), $id]);
                if ($proprio) {
                    $st = $db->prepare('SELECT session_ver FROM users WHERE id = ?');
                    $st->execute([$id]);
                    $_SESSION['sv'] = (int)$st->fetchColumn(); // a sessão de quem redefine continua
                }
                log_history('palavra_passe_alterada', $u['username'], 'Redefinida por ' . $eu['username'] . '; sessões abertas terminadas');
                flash('success', "Palavra-passe de «{$u['username']}» redefinida. As sessões abertas desse utilizador foram terminadas.");
            }
        }
        redirect(url('utilizadores'));
    }
}

$users = $db->query('SELECT * FROM users ORDER BY active DESC, username')->fetchAll();
?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Utilizadores</h2>
                <p class="muted">Todos os utilizadores têm acesso total ao backoffice</p>
            </div>
        </header>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Utilizador</th><th>Estado</th><th>Dois passos</th><th>Criado</th><th>Último acesso</th><th class="right">Ações</th></tr></thead>
                <tbody>
                <?php foreach ($users as $u): $proprio = (int)$u['id'] === (int)$eu['id']; ?>
                    <tr>
                        <td><strong><?= h($u['username']) ?></strong><?= $proprio ? ' <span class="muted small">(você)</span>' : '' ?></td>
                        <td><?= (int)$u['active'] === 1 ? '<span class="badge badge-ok">Ativo</span>' : '<span class="badge badge-neutral">Desativado</span>' ?></td>
                        <td><?= (int)$u['totp_ativo'] === 1 ? '<span class="badge badge-ok">Ativa</span>' : '<span class="badge ' . (totp_obrigatorio() ? 'badge-warn' : 'badge-neutral') . '">Desativada</span>' ?></td>
                        <td class="nowrap"><?= h(fmt_dt($u['created_at'])) ?></td>
                        <td class="nowrap"><?= h(fmt_dt($u['last_login_at'])) ?></td>
                        <td class="right nowrap">
                            <?php if (!$proprio): ?>
                                <?php if ((int)$u['totp_ativo'] === 1): ?>
                                    <form method="post" action="<?= h(url('utilizadores')) ?>" class="inline" data-confirm="Desativar a verificação em dois passos de «<?= h($u['username']) ?>»? Use isto se a pessoa perdeu o telemóvel.">
                                        <?= csrf_field() ?><input type="hidden" name="acao" value="totp_desativar"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-ghost btn-sm" type="submit">Desativar dois passos</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ((int)$u['active'] === 1): ?>
                                    <form method="post" action="<?= h(url('utilizadores')) ?>" class="inline" data-confirm="Desativar «<?= h($u['username']) ?>»? Deixa de conseguir entrar.">
                                        <?= csrf_field() ?><input type="hidden" name="acao" value="desativar"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-ghost btn-sm" type="submit">Desativar</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="<?= h(url('utilizadores')) ?>" class="inline">
                                        <?= csrf_field() ?><input type="hidden" name="acao" value="ativar"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn btn-soft btn-sm" type="submit">Ativar</button>
                                    </form>
                                    <form method="post" action="<?= h(url('utilizadores')) ?>" class="inline" data-confirm="Eliminar «<?= h($u['username']) ?>» definitivamente?">
                                        <?= csrf_field() ?><input type="hidden" name="acao" value="eliminar"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                        <button class="icon-btn icon-btn-danger" type="submit" title="Eliminar" aria-label="Eliminar <?= h($u['username']) ?>"><?= icon('trash') ?></button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                <a class="btn btn-ghost btn-sm" href="<?= h(url('conta')) ?>">Alterar palavra-passe</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div class="stack">
        <form class="card" method="post" action="<?= h(url('utilizadores')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="totp_obrigatorio">
            <header class="card-head"><div><h2>Verificação em dois passos</h2><p class="muted">Código de uma aplicação de autenticação, além da palavra-passe. Cada utilizador ativa-a na sua conta.</p></div></header>
            <div class="card-body form-stack">
                <label class="check"><input type="checkbox" name="obrigatorio" value="1"<?= totp_obrigatorio() ? ' checked' : '' ?>> Obrigatória para todos os utilizadores</label>
                <small class="muted">Quem ainda não a tiver ativa só consegue abrir a página da conta até a ativar.</small>
                <div class="form-actions"><button class="btn btn-primary" type="submit">Guardar</button></div>
            </div>
        </form>

        <form class="card" method="post" action="<?= h(url('utilizadores')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="criar">
            <header class="card-head"><div><h2>Novo utilizador</h2></div></header>
            <div class="card-body form-stack">
                <?php if ($errs): ?>
                    <div class="alert alert-error"><ul><?php foreach ($errs as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <label class="field"><span>Utilizador</span><input type="text" name="utilizador" value="<?= h($form['utilizador']) ?>" autocomplete="off" required></label>
                <label class="field"><span>Palavra-passe</span><input type="password" name="palavra_passe" autocomplete="new-password" minlength="10" required><small>Pelo menos 10 caracteres.</small></label>
                <label class="field"><span>Confirmar palavra-passe</span><input type="password" name="confirmar" autocomplete="new-password" minlength="10" required></label>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('plus') ?>Criar utilizador</button></div>
            </div>
        </form>

        <?php $outros = array_values(array_filter($users, fn ($u) => (int)$u['id'] !== (int)$eu['id'])); ?>
        <?php if ($outros): ?>
        <form class="card" method="post" action="<?= h(url('utilizadores')) ?>">
            <?= csrf_field() ?><input type="hidden" name="acao" value="redefinir">
            <header class="card-head"><div><h2>Redefinir palavra-passe</h2><p class="muted">De outro utilizador</p></div></header>
            <div class="card-body form-stack">
                <label class="field">
                    <span>Utilizador</span>
                    <select name="id"><?php foreach ($outros as $u): ?><option value="<?= (int)$u['id'] ?>"><?= h($u['username']) ?></option><?php endforeach; ?></select>
                </label>
                <label class="field"><span>Nova palavra-passe</span><input type="password" name="palavra_passe" autocomplete="new-password" minlength="10" required></label>
                <label class="field"><span>Confirmar</span><input type="password" name="confirmar" autocomplete="new-password" minlength="10" required></label>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><?= icon('key') ?>Redefinir</button></div>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
