<?php
defined('APP_ROOT') || exit;

$estado   = ssl_estado();
$pendente = ssl_pedido_pendente();

// Regista no Histórico o resultado da última operação do agente (uma só vez)
if (!empty($estado['ultimo']['id']) && setting('ssl_ultimo_registado') !== $estado['ultimo']['id']) {
    $u = $estado['ultimo'];
    log_history(($u['resultado'] ?? '') === 'ok' ? 'ssl_concluido' : 'ssl_falhou', (string)($estado['dominio'] ?? ''),
        ssl_acao_label((string)$u['acao']) . ': ' . (string)($u['mensagem'] ?? ''), 'sistema');
    setting_set('ssl_ultimo_registado', (string)$u['id']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    reauth_exigir('ssl', 'mexer no certificado');
    $acao = (string)($_POST['acao'] ?? '');
    try {
        switch ($acao) {
            case 'emitir':
                $email = trim((string)($_POST['email'] ?? ''));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new RuntimeException("Indique um email válido. O Let's Encrypt usa-o para avisos de expiração.");
                }
                ssl_pedir(['acao' => 'emitir', 'email' => $email]);
                log_history('ssl_pedido', setting('zone'), "Emitir certificado Let's Encrypt ({$email})");
                break;

            case 'renovar':
                ssl_pedir(['acao' => 'renovar', 'forcar' => !empty($_POST['forcar'])]);
                log_history('ssl_pedido', setting('zone'), 'Renovar certificado' . (!empty($_POST['forcar']) ? ' (forçado)' : ''));
                break;

            case 'carregar':
                // Antes de mexer em upload/: com outra operação em curso, não grava a chave nem estraga a outra
                if (ssl_pedido_pendente() !== null) {
                    throw new RuntimeException('Já há uma operação em curso. Aguarde que termine.');
                }
                $files = ['certificado' => true, 'chave' => true, 'cadeia' => false];
                $up = ssl_dir('upload');
                foreach (glob($up . '/*') ?: [] as $old) {
                    @unlink($old);
                }
                try {
                foreach ($files as $campo => $obrigatorio) {
                    $f = $_FILES[$campo] ?? null;
                    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
                    if ($err === UPLOAD_ERR_NO_FILE && !$obrigatorio) {
                        continue;
                    }
                    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
                        throw new RuntimeException($campo === 'chave' ? 'Escolha o ficheiro da chave privada.' : 'Escolha o ficheiro do certificado.');
                    }
                    if ((int)$f['size'] > 100 * 1024) {
                        throw new RuntimeException('Os ficheiros de certificado têm no máximo alguns KB; este é demasiado grande.');
                    }
                    $txt = (string)file_get_contents((string)$f['tmp_name']);
                    if (strpos($txt, '-----BEGIN ') === false) {
                        throw new RuntimeException("O ficheiro «{$f['name']}» não está em formato PEM (texto que começa por -----BEGIN).");
                    }
                    $dest = $up . '/' . $campo . '.pem';
                    if (@file_put_contents($dest, $txt) === false) {
                        throw new RuntimeException('Não foi possível guardar o ficheiro em data/ssl/upload/.');
                    }
                    @chmod($dest, 0600);
                }
                ssl_pedir(['acao' => 'carregar']);
                } catch (Throwable $e) {
                    // A chave privada nunca fica esquecida na pasta do site
                    foreach (glob($up . '/*') ?: [] as $old) {
                        @unlink($old);
                    }
                    throw $e;
                }
                log_history('ssl_pedido', setting('zone'), 'Instalar certificado próprio');
                break;

            case 'https':
                $on = !empty($_POST['forcar_https']);
                ssl_pedir(['acao' => 'https', 'forcar_https' => $on]);
                log_history('ssl_pedido', setting('zone'), $on ? 'Ativar HTTPS obrigatório' : 'Desativar HTTPS obrigatório');
                break;

            case 'remover':
                ssl_pedir(['acao' => 'remover']);
                log_history('ssl_pedido', setting('zone'), 'Remover certificado');
                break;

            case 'atualizar':
                ssl_pedir(['acao' => 'estado']);
                break;

            default:
                throw new RuntimeException('Ação desconhecida.');
        }
        flash('success', 'Pedido enviado ao servidor. O resultado aparece abaixo dentro de segundos.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect(url('ssl'));
}

$cert   = $estado['certificado'] ?? null;
$modo   = (string)($estado['modo'] ?? 'nenhum');
$ultimo = $estado['ultimo'] ?? null;
$dias   = $cert ? (int)$cert['dias'] : null;
$modos  = ['nenhum' => 'Sem certificado', 'letsencrypt' => "Let's Encrypt", 'proprio' => 'Certificado próprio'];
$emCurso = ssl_em_curso();
// Pedido por ler há mais de 30 s, ou operação em curso há mais do tempo máximo do serviço (15 minutos)
$agenteParado = $pendente !== null && ($emCurso === null ? $pendente > 30 : $pendente > 960);
?>
<?php if ($estado === null): ?>
    <div class="alert alert-warn">
        O agente SSL ainda não está instalado neste servidor. Volte a correr o instalador do servidor (versão 2.2 ou superior)
        para poder gerir os certificados a partir daqui.
    </div>
<?php endif; ?>

<?php if ($pendente !== null): ?>
    <div class="alert <?= $agenteParado ? 'alert-error' : 'alert-warn' ?>" <?= $agenteParado ? '' : 'data-auto-refresh="3"' ?>>
        <?php if ($agenteParado): ?>
            <?= $emCurso ? 'A operação está em curso há ' . (int)$pendente . ' segundos, mais do que o tempo máximo.' : 'O pedido está à espera há ' . (int)$pendente . ' segundos e o agente SSL não respondeu.' ?> Confirme no servidor:
            <code>systemctl status dnsbl-ssl.path</code>
        <?php else: ?>
            <?= $emCurso && ($emCurso['acao'] ?? '') !== '' ? 'A executar: ' . h(ssl_acao_label((string)$emCurso['acao'])) . ' (há ' . (int)$pendente . ' s)…' : 'A executar a operação no servidor…' ?> Esta página atualiza sozinha.
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Certificado atual</h2>
                <p class="muted"><?= h($estado['dominio'] ?? setting('zone')) ?></p>
            </div>
            <?php if ($estado !== null): ?>
            <form method="post" action="<?= h(url('ssl')) ?>">
                <?= csrf_field() ?><input type="hidden" name="acao" value="atualizar">
                <button class="btn btn-soft btn-sm" type="submit"<?= $pendente !== null ? ' disabled' : '' ?>><?= icon('refresh') ?>Atualizar estado</button>
            </form>
            <?php endif; ?>
        </header>
        <div class="card-body">
            <dl class="stats">
                <div><dt>Tipo</dt><dd><?= h($modos[$modo] ?? $modo) ?></dd></div>
                <?php if ($cert): ?>
                    <div><dt>Emitido por</dt><dd><?= h($cert['emissor']) ?></dd></div>
                    <div><dt>Nomes</dt><dd class="mono small"><?= h(implode(', ', $cert['dominios'])) ?></dd></div>
                    <div>
                        <dt>Válido até</dt>
                        <dd>
                            <?= h(fmt_dt($cert['valido_ate'])) ?>
                            <?php if ($dias < 0): ?><span class="badge badge-danger">Expirado</span>
                            <?php elseif ($dias <= 14): ?><span class="badge badge-warn"><?= $dias ?> dias</span>
                            <?php else: ?><span class="badge badge-ok"><?= $dias ?> dias</span><?php endif; ?>
                        </dd>
                    </div>
                <?php endif; ?>
                <div>
                    <dt>HTTPS obrigatório</dt>
                    <dd><?= !empty($estado['forcar_https']) ? '<span class="badge badge-ok">Ativo</span>' : '<span class="badge badge-neutral">Inativo</span>' ?></dd>
                </div>
                <?php if ($modo === 'letsencrypt'): ?>
                <div>
                    <dt>Renovação automática</dt>
                    <dd><?= !empty($estado['renovacao_auto']) ? '<span class="badge badge-ok">Ativa</span>' : '<span class="badge badge-warn">Inativa</span>' ?></dd>
                </div>
                <?php endif; ?>
                <?php if (!empty($estado['quando'])): ?>
                <div><dt>Estado lido em</dt><dd class="muted"><?= h(fmt_dt($estado['quando'])) ?></dd></div>
                <?php endif; ?>
            </dl>

            <?php if ($modo !== 'nenhum'): ?>
                <form method="post" action="<?= h(url('ssl')) ?>" class="form-actions">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="https">
                    <?php if (!empty($estado['forcar_https'])): ?>
                        <input type="hidden" name="forcar_https" value="0">
                        <button class="btn btn-ghost" type="submit"<?= $pendente !== null ? ' disabled' : '' ?>>Desativar HTTPS obrigatório</button>
                    <?php else: ?>
                        <input type="hidden" name="forcar_https" value="1">
                        <button class="btn btn-primary" type="submit"<?= $pendente !== null ? ' disabled' : '' ?>><?= icon('lock') ?>Ativar HTTPS obrigatório</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head">
            <div>
                <h2>Última operação</h2>
                <p class="muted"><?= $ultimo ? h(ssl_acao_label((string)$ultimo['acao'])) . ' · ' . h(fmt_dt($ultimo['quando'] ?? '')) : 'Nenhuma' ?></p>
            </div>
            <?php if ($ultimo): ?>
                <?= ($ultimo['resultado'] ?? '') === 'ok' ? '<span class="badge badge-ok">Concluída</span>' : '<span class="badge badge-danger">Falhou</span>' ?>
            <?php endif; ?>
        </header>
        <div class="card-body">
            <?php if ($ultimo): ?>
                <p class="<?= ($ultimo['resultado'] ?? '') === 'ok' ? 'note note-ok' : 'note note-warn' ?>"><?= h($ultimo['mensagem'] ?? '') ?></p>
                <?php if (!empty($ultimo['log'])): ?>
                    <pre class="log"><?= h($ultimo['log']) ?></pre>
                <?php endif; ?>
            <?php else: ?>
                <p class="empty">Ainda não foi feita nenhuma operação.</p>
            <?php endif; ?>
        </div>
    </section>
</div>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Let's Encrypt</h2>
                <p class="muted">Certificado gratuito, renovado automaticamente antes de expirar</p>
            </div>
        </header>
        <div class="card-body form-stack">
            <p class="muted small">
                Requisitos: <strong><?= h($estado['dominio'] ?? setting('zone')) ?></strong> tem de apontar na internet para
                <strong><?= h($estado['ip_publico'] ?? 'o IP deste servidor') ?></strong> (delegação ativa) e a porta 80 tem de estar acessível.
                O servidor confirma o DNS antes de pedir o certificado.
            </p>
            <?php if ($modo === 'letsencrypt'): ?>
                <form method="post" action="<?= h(url('ssl')) ?>" class="form-actions" data-confirm="Pedir a renovação do certificado agora?">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="renovar">
                    <button class="btn btn-primary" type="submit"<?= $pendente !== null ? ' disabled' : '' ?>><?= icon('refresh') ?>Renovar agora</button>
                    <label class="check"><input type="checkbox" name="forcar" value="1"> Forçar, mesmo que ainda não esteja perto do fim</label>
                </form>
                <p class="muted small">Sem «forçar», só renova se faltarem menos de 30 dias. O Let's Encrypt limita as renovações forçadas a poucas por semana.</p>
            <?php else: ?>
                <form method="post" action="<?= h(url('ssl')) ?>" class="upload-form">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="emitir">
                    <label class="field">
                        <span>Email para avisos</span>
                        <input type="text" name="email" value="<?= h($estado['email'] ?? '') ?>" placeholder="Ex.: admin@3rhost.pt" required>
                    </label>
                    <button class="btn btn-primary" type="submit"<?= ($pendente !== null || $estado === null) ? ' disabled' : '' ?>><?= icon('lock') ?>Emitir certificado</button>
                </form>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head">
            <div>
                <h2>Certificado próprio</h2>
                <p class="muted">Por exemplo, um certificado comprado ou um curinga *.3rhost.pt</p>
            </div>
        </header>
        <form class="card-body form-stack" method="post" action="<?= h(url('ssl')) ?>" enctype="multipart/form-data"
              data-confirm="Instalar este certificado? Substitui o certificado atual.">
            <?= csrf_field() ?><input type="hidden" name="acao" value="carregar">
            <label class="field"><span>Certificado (.crt / .pem)</span><input type="file" name="certificado" required></label>
            <label class="field"><span>Chave privada (.key)</span><input type="file" name="chave" required><small>Sem palavra-passe.</small></label>
            <label class="field"><span>Cadeia intermédia (opcional)</span><input type="file" name="cadeia"></label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit"<?= ($pendente !== null || $estado === null) ? ' disabled' : '' ?>><?= icon('lock') ?>Instalar certificado</button>
            </div>
            <p class="muted small">O servidor confirma que a chave corresponde ao certificado, que o certificado cobre o domínio e que não está expirado. A chave fica guardada só no servidor, com acesso apenas do root.</p>
        </form>
    </section>
</div>

<?php if ($modo !== 'nenhum'): ?>
<section class="card">
    <header class="card-head">
        <div>
            <h2>Remover certificado</h2>
            <p class="muted">O site volta a funcionar só por HTTP</p>
        </div>
        <form method="post" action="<?= h(url('ssl')) ?>" data-confirm="Remover o certificado? O site passa a funcionar só por HTTP. Com o HTTPS obrigatório ativo, os browsers que já visitaram o site por HTTPS podem continuar a exigi-lo até um ano (HSTS).">
            <?= csrf_field() ?><input type="hidden" name="acao" value="remover">
            <button class="btn btn-ghost" type="submit"<?= $pendente !== null ? ' disabled' : '' ?>><?= icon('trash') ?>Remover</button>
        </form>
    </header>
</section>
<?php endif; ?>
