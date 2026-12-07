<?php
defined('APP_ROOT') || exit;

$req     = upd_requirements();
$pending = upd_pending_path();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');
    if (in_array($acao, ['enviar', 'gh_descarregar', 'gh_config', 'instalar', 'repor'], true)) {
        reauth_exigir('atualizacoes', 'instalar ou configurar atualizações');
    }

    if ($acao === 'enviar') {
        $f = $_FILES['pacote'] ?? null;
        $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
        if (is_file($pending)) {
            // Um segundo envio (outro separador ou outro administrador) não substitui o pacote em revisão
            flash('error', 'Já há um pacote carregado à espera de instalação. Instale-o ou cancele-o antes de enviar outro.');
        } elseif ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            flash('error', 'O ficheiro é maior do que o PHP do site permite (upload_max_filesize).');
        } elseif ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
            flash('error', 'Escolha o ZIP da nova versão.');
        } elseif ((int)$f['size'] > UPD_MAX_UPLOAD) {
            flash('error', 'O ficheiro é demasiado grande para ser uma versão da DNSBL.');
        } elseif (!@move_uploaded_file((string)$f['tmp_name'], $pending)) {
            flash('error', 'Não foi possível guardar o ficheiro em data/atualizacoes/. Verifique as permissões da pasta data/.');
        } else {
            $info = upd_inspect($pending);
            if (!$info['ok']) {
                @unlink($pending);
                flash('error', $info['error']);
            } else {
                file_put_contents($pending . '.json', json_encode(['name' => (string)$f['name'], 'at' => now()]));
            }
        }
        redirect(url('atualizacoes'));
    }

    if ($acao === 'gh_verificar') {
        $g = gh_check(true);
        if (empty($g['ok'])) {
            flash('error', $g['error']);
        } elseif ($v = gh_update_available()) {
            flash('success', "Há uma versão nova no GitHub: v{$v}.");
        } else {
            flash('success', 'Já tem a versão mais recente publicada no GitHub' . (!empty($g['version']) ? " (v{$g['version']})" : '') . '.');
        }
        redirect(url('atualizacoes'));
    }

    if ($acao === 'gh_descarregar') {
        try {
            $rel = gh_download_pending();
            flash('success', "Versão {$rel['version']} descarregada do GitHub e verificada. Confirme a instalação abaixo.");
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect(url('atualizacoes'));
    }

    if ($acao === 'gh_config') {
        $repo  = trim((string)($_POST['github_repo'] ?? ''));
        $token = trim((string)($_POST['github_token'] ?? ''));
        if ($repo !== '' && !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            flash('error', 'O repositório tem de estar no formato dono/nome, por exemplo naoavr/dnsbl.');
            redirect(url('atualizacoes'));
        }
        setting_set('github_repo', $repo);
        if (!empty($_POST['remover_token'])) {
            setting_set('github_token', '');
        } elseif ($token !== '') {
            setting_set('github_token', $token);
        }
        setting_set('github_cache', '');
        log_history('definicoes_alteradas', 'GitHub', 'repositório ' . ($repo !== '' ? $repo : '(nenhum)')
            . (!empty($_POST['remover_token']) ? '; token removido' : ($token !== '' ? '; token alterado' : '')));
        flash('success', 'Configuração do GitHub guardada.');
        redirect(url('atualizacoes'));
    }

    if ($acao === 'cancelar') {
        @unlink($pending);
        @unlink($pending . '.json');
        redirect(url('atualizacoes'));
    }

    if ($acao === 'instalar') {
        $info = is_file($pending) ? upd_inspect($pending) : ['ok' => false, 'error' => 'Não há nenhum pacote carregado.'];
        if (!$info['ok']) {
            flash('error', $info['error']);
        } elseif (!hash_equals((string)$info['sha256'], (string)($_POST['sha256'] ?? ''))) {
            // O pacote mudou depois de ter sido mostrado (outro envio): instala-se só o que foi revisto
            flash('error', 'O pacote carregado já não é o que estava a ver (SHA-256 diferente). Reveja-o de novo antes de instalar.');
        } elseif (version_compare($info['version'], APP_VERSION, '<')) {
            flash('error', "O pacote é da versão {$info['version']}, mais antiga do que a instalada (" . APP_VERSION . '). Para voltar atrás, use uma cópia de segurança.');
        } else {
            $from = APP_VERSION;
            // Origem do pacote (GitHub ou ficheiro carregado), lida antes de apagar o pendente
            $meta = is_file($pending . '.json') ? (json_decode((string)file_get_contents($pending . '.json'), true) ?: []) : [];
            $r = upd_apply($pending, $info);
            if ($r['ok']) {
                @unlink($pending);
                @unlink($pending . '.json');
                log_history('atualizacao', "v{$from} → v{$info['version']}", $r['count'] . ' ficheiros; cópia ' . basename($r['code_backup'])
                    . (!empty($meta['origem']) ? '; origem ' . $meta['origem'] : '; origem ficheiro carregado'));
                flash('success', "Atualizado para a versão {$info['version']} ({$r['count']} ficheiros). Foi guardada uma cópia da versão {$from}.");
            } else {
                log_history('atualizacao_falhada', "v{$from} → v{$info['version']}", $r['error']);
                flash('error', 'A atualização não foi instalada: ' . $r['error']);
            }
        }
        redirect(url('atualizacoes'));
    }

    if ($acao === 'repor') {
        $file = basename((string)($_POST['ficheiro'] ?? ''));
        $path = upd_dir('copias') . '/' . $file;
        if (!preg_match('/^codigo-v.+\.zip$/', $file) || !is_file($path)) {
            flash('error', 'Cópia de segurança não encontrada.');
        } else {
            $info = upd_inspect($path);
            if (!$info['ok']) {
                flash('error', $info['error']);
            } elseif (version_compare($info['version'], '2.7', '<')) {
                // Anterior à verificação em dois passos e aos segredos cifrados: incompatível com a base de dados atual
                flash('error', "A cópia é da versão {$info['version']}, anterior à v2.7 (verificação em dois passos e segredos cifrados), e já não é compatível com a base de dados.");
            } else {
                $from = APP_VERSION;
                $r = upd_apply($path, $info);
                if ($r['ok']) {
                    log_history('atualizacao', "v{$from} → v{$info['version']}", 'Reposição da cópia ' . $file);
                    flash('success', "Reposta a versão {$info['version']}. A versão {$from} ficou guardada como cópia.");
                } else {
                    flash('error', 'A cópia não foi reposta: ' . $r['error']);
                }
            }
        }
        redirect(url('atualizacoes'));
    }
}

$pend = null;
if (is_file($pending)) {
    $pend = upd_inspect($pending);
    $meta = is_file($pending . '.json') ? json_decode((string)file_get_contents($pending . '.json'), true) : [];
    $pend['name']   = $meta['name'] ?? 'pacote.zip';
    $pend['at']     = $meta['at'] ?? '';
    $pend['origem'] = $meta['origem'] ?? 'Ficheiro carregado';
}
$backups = upd_backups();
$maxUp   = ini_get('upload_max_filesize');
$gh      = gh_cached();
$ghNova  = gh_update_available();
?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Atualizações pelo GitHub</h2>
                <p class="muted">
                    <?= gh_repo() !== '' ? 'Repositório ' . h(gh_repo()) : 'Nenhum repositório configurado' ?>
                    <?= !empty($gh['checked_at']) ? ' · verificado em ' . h(fmt_dt($gh['checked_at'])) : '' ?>
                </p>
            </div>
            <form method="post" action="<?= h(url('atualizacoes')) ?>">
                <?= csrf_field() ?><input type="hidden" name="acao" value="gh_verificar">
                <button class="btn btn-soft btn-sm" type="submit"<?= gh_repo() === '' ? ' disabled' : '' ?>><?= icon('refresh') ?>Verificar agora</button>
            </form>
        </header>
        <div class="card-body form-stack">
            <?php if (empty($gh)): ?>
                <p class="empty">Ainda não foi verificado. A verificação também corre sozinha a cada 12 horas.</p>
            <?php elseif (empty($gh['ok'])): ?>
                <p class="note note-warn"><?= h($gh['error']) ?></p>
            <?php else: ?>
                <dl class="stats">
                    <div><dt>Versão mais recente publicada</dt><dd>v<?= h($gh['version']) ?><?= $ghNova ? ' <span class="badge badge-warn">Nova</span>' : ' <span class="badge badge-ok">Instalada</span>' ?></dd></div>
                    <div><dt>Publicada em</dt><dd><?= h(fmt_dt($gh['published'] ?? '')) ?></dd></div>
                    <?php if (!empty($gh['asset'])): ?>
                        <div><dt>Pacote</dt><dd class="mono small"><?= h($gh['asset']['name']) ?> · <?= h(fmt_bytes((int)$gh['asset']['size'])) ?></dd></div>
                    <?php endif; ?>
                    <?php if (!empty($gh['html_url'])): ?>
                        <div><dt>Página da versão</dt><dd><a href="<?= h($gh['html_url']) ?>" target="_blank" rel="noopener noreferrer">Abrir no GitHub</a></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if (!empty($gh['error'])): ?>
                    <p class="note note-warn"><?= h($gh['error']) ?></p>
                <?php endif; ?>
                <?php if (trim((string)($gh['notes'] ?? '')) !== ''): ?>
                    <div>
                        <p class="muted small">Notas da versão</p>
                        <pre class="log"><?= h($gh['notes']) ?></pre>
                    </div>
                <?php endif; ?>
                <?php if ($ghNova && !empty($gh['asset'])): ?>
                    <form method="post" action="<?= h(url('atualizacoes')) ?>" class="form-actions">
                        <?= csrf_field() ?><input type="hidden" name="acao" value="gh_descarregar">
                        <button class="btn btn-primary" type="submit"<?= $req['zip'] ? '' : ' disabled' ?>><?= icon('download') ?>Descarregar v<?= h($ghNova) ?></button>
                        <span class="muted small">O pacote é verificado antes; a instalação é confirmada no cartão abaixo.</span>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>

    <form class="card" method="post" action="<?= h(url('atualizacoes')) ?>">
        <?= csrf_field() ?><input type="hidden" name="acao" value="gh_config">
        <header class="card-head">
            <div>
                <h2>Repositório</h2>
                <p class="muted">De onde vêm as atualizações</p>
            </div>
        </header>
        <div class="card-body form-stack">
            <label class="field">
                <span>Repositório GitHub</span>
                <input type="text" name="github_repo" class="mono" value="<?= h(setting('github_repo')) ?>" placeholder="dono/nome">
                <small>Por exemplo naoavr/dnsbl. Vazio desativa as atualizações pelo GitHub.</small>
            </label>
            <label class="field">
                <span>Token (só para repositórios privados)</span>
                <input type="password" name="github_token" autocomplete="off" placeholder="<?= setting('github_token') !== '' ? 'Guardado — escreva para substituir' : 'Não necessário em repositórios públicos' ?>">
                <small>Use um token só de leitura do conteúdo, limitado a este repositório.</small>
            </label>
            <?php if (setting('github_token') !== ''): ?>
                <label class="check"><input type="checkbox" name="remover_token" value="1"> Remover o token guardado</label>
            <?php endif; ?>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Guardar</button></div>
        </div>
    </form>
</div>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Instalar atualização</h2>
                <p class="muted">Carregue o ZIP da nova versão. A configuração e os dados nunca são substituídos.</p>
            </div>
        </header>
        <div class="card-body form-stack">
            <?php if (!$req['zip']): ?>
                <div class="alert alert-error">O PHP deste site não tem a extensão <strong>zip</strong> ativa. Ative-a no ISPmanager, na versão de PHP do site, para poder atualizar por aqui.</div>
            <?php elseif (!$req['writable']): ?>
                <div class="alert alert-error">O PHP não tem permissão de escrita nas pastas do site. As atualizações precisam dela.</div>
            <?php endif; ?>

            <?php if ($pend && $pend['ok']): $cmp = version_compare($pend['version'], APP_VERSION); ?>
                <div class="update-box">
                    <dl class="stats">
                        <div><dt>Ficheiro</dt><dd><?= h($pend['name']) ?></dd></div>
                        <div><dt>Origem</dt><dd><?= h($pend['origem']) ?></dd></div>
                        <div><dt>Versão do pacote</dt><dd>v<?= h($pend['version']) ?></dd></div>
                        <div><dt>Versão instalada</dt><dd>v<?= h(APP_VERSION) ?></dd></div>
                        <div><dt>Ficheiros a instalar</dt><dd><?= h(fmt_num(count($pend['files']))) ?><?= $pend['skipped'] ? ' <span class="muted small">(' . (int)$pend['skipped'] . ((int)$pend['skipped'] === 1 ? ' ignorado' : ' ignorados') . ': configuração e dados)</span>' : '' ?></dd></div>
                        <div><dt>Tamanho</dt><dd><?= h(fmt_bytes($pend['size'])) ?></dd></div>
                        <div><dt>SHA-256</dt><dd class="mono small"><?= h($pend['sha256']) ?></dd></div>
                    </dl>
                    <?php if ($cmp < 0): ?>
                        <p class="note note-warn">Este pacote é mais antigo do que a versão instalada. Para voltar a uma versão anterior, use as cópias de segurança.</p>
                    <?php elseif ($cmp === 0): ?>
                        <p class="note note-warn">É a mesma versão que já está instalada. Instalar volta a copiar todos os ficheiros.</p>
                    <?php endif; ?>
                    <div class="form-actions">
                        <?php if ($cmp >= 0): ?>
                        <form method="post" action="<?= h(url('atualizacoes')) ?>" data-confirm="Instalar a versão <?= h($pend['version']) ?>? É feita antes uma cópia do código e da base de dados.">
                            <?= csrf_field() ?><input type="hidden" name="acao" value="instalar"><input type="hidden" name="sha256" value="<?= h($pend['sha256']) ?>">
                            <button class="btn btn-primary" type="submit"><?= icon('download') ?>Instalar v<?= h($pend['version']) ?></button>
                        </form>
                        <?php endif; ?>
                        <form method="post" action="<?= h(url('atualizacoes')) ?>">
                            <?= csrf_field() ?><input type="hidden" name="acao" value="cancelar">
                            <button class="btn btn-ghost" type="submit">Cancelar</button>
                        </form>
                    </div>
                </div>
            <?php else: ?>
                <form class="upload-form" method="post" action="<?= h(url('atualizacoes')) ?>" enctype="multipart/form-data">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="enviar">
                    <label class="field field-grow">
                        <span>Pacote (ZIP)</span>
                        <input type="file" name="pacote" accept=".zip,application/zip" required<?= $req['zip'] ? '' : ' disabled' ?>>
                    </label>
                    <button class="btn btn-primary" type="submit"<?= $req['zip'] ? '' : ' disabled' ?>><?= icon('download') ?>Carregar e verificar</button>
                </form>
                <p class="muted small">Por exemplo dnsbl-v1.5.zip. Tamanho máximo permitido pelo PHP: <?= h($maxUp) ?>. Primeiro o pacote é verificado; só é instalado depois de confirmar.</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head">
            <div>
                <h2>Sistema</h2>
                <p class="muted">Versão e requisitos</p>
            </div>
        </header>
        <div class="card-body">
            <dl class="stats">
                <div><dt>Versão instalada</dt><dd>v<?= h(APP_VERSION) ?></dd></div>
                <div><dt>PHP</dt><dd><?= h(PHP_VERSION) ?></dd></div>
                <div><dt>Extensão pdo_sqlite</dt><dd><?= $req['sqlite'] ? '<span class="badge badge-ok">Ativa</span>' : '<span class="badge badge-danger">Em falta</span>' ?></dd></div>
                <div><dt>Extensão zip</dt><dd><?= $req['zip'] ? '<span class="badge badge-ok">Ativa</span>' : '<span class="badge badge-danger">Em falta</span>' ?></dd></div>
                <div><dt>Escrita nas pastas do site</dt><dd><?= $req['writable'] ? '<span class="badge badge-ok">Sim</span>' : '<span class="badge badge-danger">Não</span>' ?></dd></div>
            </dl>
        </div>
    </section>
</div>

<section class="card">
    <header class="card-head">
        <div>
            <h2>Cópias de segurança</h2>
            <p class="muted">Criadas automaticamente antes de cada atualização. São mantidas as <?= UPD_KEEP_BACKUPS ?> mais recentes, em data/copias/, com uma cópia da base de dados de cada vez.</p>
        </div>
    </header>
    <div class="table-wrap">
        <?php if (!$backups): ?>
            <p class="empty pad">Ainda não há cópias. A primeira é criada na próxima atualização.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Versão</th><th>Data</th><th>Tamanho</th><th>Ficheiro</th><th class="right">Ações</th></tr></thead>
            <tbody>
            <?php foreach ($backups as $b): ?>
                <tr>
                    <td>v<?= h($b['version']) ?></td>
                    <td class="nowrap"><?= h(fmt_dt($b['date'])) ?></td>
                    <td class="nowrap"><?= h(fmt_bytes($b['size'])) ?></td>
                    <td class="mono small"><?= h($b['file']) ?></td>
                    <td class="right">
                        <form method="post" action="<?= h(url('atualizacoes')) ?>" class="inline" data-confirm="Repor a versão <?= h($b['version']) ?>? A versão atual fica guardada como cópia. A base de dados não é alterada<?= version_compare($b['version'], APP_VERSION, '<') ? ': atenção, é uma versão mais antiga, sem as correções das versões seguintes' : '' ?>.">
                            <?= csrf_field() ?><input type="hidden" name="acao" value="repor"><input type="hidden" name="ficheiro" value="<?= h($b['file']) ?>">
                            <button class="btn btn-ghost btn-sm" type="submit"<?= $req['zip'] ? '' : ' disabled' ?>><?= icon('undo') ?>Repor</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</section>
