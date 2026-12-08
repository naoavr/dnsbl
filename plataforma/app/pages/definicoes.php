<?php
defined('APP_ROOT') || exit;
$db     = db();
$s      = settings_all();
$errors = [];
$form   = $s;

$isHost = fn (string $v): bool => (bool)preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $v);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');

    if (in_array($acao, ['exportacao', 'token'], true)) {
        reauth_exigir('definicoes', 'mudar a exportação da zona');
    }

    if ($acao === 'gerar') {
        $r = zone_write();
        if ($r['ok']) {
            log_history('zona_gerada', setting('zone'), $r['entries'] . ' entradas, ' . $r['protected'] . ' exclusões (manual)');
            flash('success', 'Zona gerada com ' . $r['entries'] . ' entradas e ' . $r['protected'] . ' exclusões.');
        } else {
            flash('error', 'A zona não foi gerada: ' . $r['error']);
        }
        redirect(url('definicoes'));
    }

    if ($acao === 'verificar') {
        $res = dns_health_run();
        $bad = array_filter($res['servers'], fn ($x) => dns_status_is_problem($x['status']));
        if (!$res['servers']) {
            flash('error', 'Não há servidores de nomes definidos.');
        } elseif ($bad) {
            flash('error', count($bad) . ' de ' . count($res['servers']) . ' servidores DNS com problemas. Veja os detalhes abaixo.');
        } else {
            flash('success', 'Todos os servidores DNS responderam.');
        }
        redirect(url('definicoes'));
    }

    if ($acao === 'exportacao') {
        $v = !empty($_POST['ativo']) ? '1' : '0';
        setting_set('export_ativo', $v);
        log_history('definicoes_alteradas', 'exportação da zona', $v === '1' ? 'Ativada' : 'Desligada');
        flash('success', $v === '1' ? 'Exportação da zona (exportar.php) ativada.' : 'Exportação da zona (exportar.php) desligada.');
        redirect(url('definicoes'));
    }

    if ($acao === 'token') {
        setting_set('export_token', bin2hex(random_bytes(24)));
        log_history('token_renovado', 'exportação', 'O token anterior deixou de funcionar');
        flash('success', 'Token renovado. Atualize o endereço nos servidores DNS.');
        redirect(url('definicoes'));
    }

    if ($acao === 'guardar') {
        $form = [
            'zone'               => strtolower(trim((string)($_POST['zone'] ?? ''))),
            'response_ip'        => trim((string)($_POST['response_ip'] ?? '')),
            'ttl'                => trim((string)($_POST['ttl'] ?? '')),
            'ns_hosts'           => strtolower(trim((string)($_POST['ns_hosts'] ?? ''))),
            'soa_email'          => strtolower(trim((string)($_POST['soa_email'] ?? ''))),
            'default_txt'        => trim((string)($_POST['default_txt'] ?? '')),
            'txt_contact'        => trim((string)($_POST['txt_contact'] ?? '')),
            'publish_reason'     => !empty($_POST['publish_reason']) ? '1' : '0',
            'min_prefix'         => trim((string)($_POST['min_prefix'] ?? '')),
            'zone_file'          => trim((string)($_POST['zone_file'] ?? '')),
            'export_allowed_ips' => trim((string)($_POST['export_allowed_ips'] ?? $s['export_allowed_ips'])),
        ] + $s;

        if (!$isHost($form['zone'])) {
            $errors[] = 'A zona tem de ser um nome de domínio, por exemplo dnsbl.3rhost.pt.';
        }
        if (!preg_match('/^127\.0\.0\.(\d{1,3})$/', $form['response_ip'], $m) || (int)$m[1] < 2 || (int)$m[1] > 254) {
            $errors[] = 'A resposta tem de ser um endereço entre 127.0.0.2 e 127.0.0.254.';
        }
        if (!ctype_digit($form['ttl']) || (int)$form['ttl'] < 60 || (int)$form['ttl'] > 86400) {
            $errors[] = 'O TTL tem de estar entre 60 e 86400 segundos.';
        }
        $ns = array_values(array_filter(array_map('trim', preg_split('/\R/', $form['ns_hosts']))));
        if (!$ns) {
            $errors[] = 'Indique pelo menos um servidor de nomes.';
        }
        foreach ($ns as $n) {
            if (!$isHost($n)) {
                $errors[] = "«{$n}» não é um nome de servidor válido.";
            }
        }
        $form['ns_hosts'] = implode("\n", $ns);
        if (strpos($form['soa_email'], '@') !== false) {
            $form['soa_email'] = str_replace('@', '.', $form['soa_email']);
        }
        if (!$isHost($form['soa_email'])) {
            $errors[] = 'O contacto SOA tem de ser um email, por exemplo hostmaster@3rhost.pt.';
        }
        if ($form['default_txt'] === '' || mb_strlen($form['default_txt']) > 200) {
            $errors[] = 'O texto de rejeição é obrigatório e pode ter no máximo 200 caracteres.';
        }
        if ($form['txt_contact'] !== '' && (mb_strlen($form['txt_contact']) > 60 || preg_match('/[^\x20-\x7E]/', $form['txt_contact']))) {
            $errors[] = 'O contacto pode ter no máximo 60 caracteres, sem acentos (ex.: abuse@3rhost.pt ou https://3rhost.pt/remocao).';
        }
        if (!$errors) {
            $cortado = false;
            zone_compose_txt($form['default_txt'], true, $form['txt_contact'], $form['zone'], $cortado);
            if ($cortado) {
                $errors[] = 'O texto de rejeição com o contacto não cabe num registo TXT (cerca de 250 caracteres, contando 15 por cada $): encurte o texto ou o contacto.';
            }
        }
        if (!ctype_digit($form['min_prefix']) || (int)$form['min_prefix'] < 8 || (int)$form['min_prefix'] > 32) {
            $errors[] = 'O tamanho máximo de rede tem de estar entre /8 e /32.';
        }
        if ($form['zone_file'] === '' || $form['zone_file'][0] !== '/') {
            $errors[] = 'O caminho do ficheiro da zona tem de ser absoluto.';
        }
        $allowed = array_values(array_filter(array_map('trim', preg_split('/\R/', $form['export_allowed_ips']))));
        foreach ($allowed as $a) {
            $err = null;
            if (!ip_parse($a, $err)) {
                $errors[] = 'IPs autorizados: ' . $err;
            }
        }
        $form['export_allowed_ips'] = implode("\n", $allowed);

        if (!$errors) {
            $keys = ['zone', 'response_ip', 'ttl', 'ns_hosts', 'soa_email', 'default_txt', 'txt_contact', 'publish_reason', 'min_prefix', 'zone_file', 'export_allowed_ips'];
            $changed = [];
            foreach ($keys as $k) {
                if ((string)($s[$k] ?? '') !== (string)$form[$k]) {
                    $changed[] = $k;
                }
            }
            if ($changed) {
                zone_mark_dirty();
                foreach ($changed as $k) {
                    setting_set($k, (string)$form[$k]);
                }
            }
            if ($changed) {
                log_history('definicoes_alteradas', 'definições', implode(', ', $changed));
                zone_write_flash();
                flash('success', 'Definições guardadas.');
                if (in_array('zone', $changed, true)) {
                    flash('warn', "O nome da zona mudou de {$s['zone']} para {$form['zone']}. Para ter efeito, altere também: a linha ExecStart do serviço rbldnsd em cada servidor DNS, os registos NS da delegação e o domínio em Proteção anti-spam → DNSBL em cada nó ISPmanager.");
                }
                if (in_array('ns_hosts', $changed, true)) {
                    flash('warn', 'Os servidores de nomes mudaram. Confirme que coincidem com os registos NS da delegação.');
                }
            } else {
                flash('success', 'Não havia alterações para guardar.');
            }
            redirect(url('definicoes'));
        }
    }
}

$zoneAt    = setting('last_generated_at');
$zoneErr   = setting('last_generated_error');
$zoneFile  = setting('zone_file');
$exportUrl = base_url() . '/exportar.php';
$cron      = cron_status();
$health    = dns_health_get();
// Instalação num só servidor: a zona é escrita diretamente para o rbldnsd e a exportação não é usada
$zonaLocal = strpos(str_replace('\\', '/', $zoneFile), APP_ROOT . '/') !== 0;
?>
<?php if ($errors): ?>
    <div class="alert alert-error"><strong>As definições não foram guardadas:</strong>
        <ul><?php foreach ($errors as $x): ?><li><?= h($x) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<div class="grid grid-main">
    <form class="card" method="post" action="<?= h(url('definicoes')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="acao" value="guardar">
        <header class="card-head">
            <div>
                <h2>Zona DNS</h2>
                <p class="muted">O que os servidores de correio consultam</p>
            </div>
            <button class="btn btn-primary btn-sm" type="submit">Guardar</button>
        </header>
        <div class="card-body form-stack">
            <div class="field-row">
                <label class="field field-grow">
                    <span>Nome da zona</span>
                    <input type="text" name="zone" class="mono" value="<?= h($form['zone']) ?>" required
                           data-confirm-if-changed="Mudar o nome da zona só tem efeito depois de alterar também o serviço rbldnsd, a delegação NS e o campo DNSBL de cada nó ISPmanager. Continuar?">
                    <small>É este nome que se adiciona em Proteção anti-spam → DNSBL em cada nó ISPmanager. Mudá-lo aqui não altera os servidores DNS nem os nós.</small>
                </label>
                <label class="field">
                    <span>Resposta</span>
                    <input type="text" name="response_ip" class="mono" value="<?= h($form['response_ip']) ?>" required>
                </label>
                <label class="field">
                    <span>TTL (segundos)</span>
                    <input type="number" name="ttl" min="60" max="86400" value="<?= h($form['ttl']) ?>" required>
                </label>
            </div>
            <div class="field-row">
                <label class="field field-grow">
                    <span>Servidores de nomes da zona</span>
                    <textarea name="ns_hosts" rows="2" class="mono" required><?= h($form['ns_hosts']) ?></textarea>
                    <small>Um por linha. Têm de coincidir com os registos NS que delegam a zona.</small>
                </label>
                <label class="field field-grow">
                    <span>Contacto SOA</span>
                    <input type="text" name="soa_email" class="mono" value="<?= h($form['soa_email']) ?>" required>
                    <small>Email do responsável, por exemplo hostmaster@3rhost.pt.</small>
                </label>
            </div>

            <h3 class="form-section">Mensagem de rejeição</h3>
            <label class="field">
                <span>Texto enviado ao remetente</span>
                <input type="text" name="default_txt" maxlength="200" value="<?= h($form['default_txt']) ?>" required>
                <small>$ é substituído pelo IP e {zona} pelo nome da zona. Acentos são removidos, porque as respostas SMTP só aceitam ASCII.</small>
            </label>
            <label class="field">
                <span>Contacto para pedidos de remoção</span>
                <input type="text" name="txt_contact" maxlength="60" class="mono" value="<?= h($form['txt_contact']) ?>" placeholder="Ex.: abuse@3rhost.pt">
                <small>Acrescentado a todas as mensagens de rejeição, para quem for bloqueado por engano saber a quem pedir a remoção. Confirme que o endereço existe.</small>
            </label>
            <?php if (trim((string)$form['txt_contact']) === ''): ?>
                <p class="note note-warn">Recomendado: indique um contacto. Sem ele, quem for bloqueado por engano não sabe a quem pedir a remoção.</p>
            <?php endif; ?>
            <label class="check">
                <input type="checkbox" name="publish_reason" value="1"<?= $form['publish_reason'] === '1' ? ' checked' : '' ?>>
                Publicar o motivo de cada entrada no lugar do texto acima
            </label>
            <p class="muted small">Atenção: com esta opção, o motivo que escreve nas entradas fica visível para quem é rejeitado.</p>

            <h3 class="form-section">Regras e ficheiro</h3>
            <div class="field-row">
                <label class="field">
                    <span>Rede máxima permitida</span>
                    <input type="number" name="min_prefix" min="8" max="32" value="<?= h($form['min_prefix']) ?>" required>
                    <small>/16 = 65 536 endereços.</small>
                </label>
                <label class="field field-grow">
                    <span>Ficheiro da zona (rbldnsd)</span>
                    <input type="text" name="zone_file" class="mono" value="<?= h($form['zone_file']) ?>" required>
                    <small>Caminho absoluto, com permissão de escrita para o PHP.</small>
                </label>
            </div>

            <?php if (!$zonaLocal): ?>
            <h3 class="form-section">Exportação para os servidores DNS</h3>
            <label class="field">
                <span>IPs autorizados a descarregar a zona</span>
                <textarea name="export_allowed_ips" rows="2" class="mono" placeholder="Vazio = qualquer IP com o token"><?= h($form['export_allowed_ips']) ?></textarea>
                <small>Um IP ou rede por linha. Recomendado: só os servidores rbldnsd.</small>
            </label>
            <?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Guardar definições</button>
            </div>
        </div>
    </form>

    <div class="stack">
        <section class="card">
            <header class="card-head">
                <div>
                    <h2>Estado da zona</h2>
                    <p class="muted"><?= h(setting('zone')) ?></p>
                </div>
            </header>
            <div class="card-body">
                <dl class="stats">
                    <div><dt>Última geração</dt><dd><?= $zoneAt ? h(fmt_dt($zoneAt)) : '<span class="muted">nunca</span>' ?></dd></div>
                    <div><dt>Entradas publicadas</dt><dd><?= h(fmt_num(setting('last_generated_count', '0'))) ?></dd></div>
                    <div><dt>Ficheiro</dt><dd class="mono small"><?= h($zoneFile) ?></dd></div>
                    <div>
                        <dt>Tarefas automáticas</dt>
                        <dd>
                            <?php if ($cron['ok']): ?><span class="muted"><?= h(fmt_dt($cron['last'])) ?></span>
                            <?php elseif ($cron['last'] === ''): ?><span class="badge badge-warn">Nunca correu</span>
                            <?php else: ?><span class="badge badge-warn">Parada desde <?= h(fmt_dt($cron['last'])) ?></span><?php endif; ?>
                        </dd>
                    </div>
                </dl>
                <?php if ($zoneErr !== ''): ?>
                    <p class="note note-warn"><?= h($zoneErr) ?></p>
                <?php endif; ?>
                <form method="post" action="<?= h(url('definicoes')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="gerar">
                    <button class="btn btn-soft" type="submit"><?= icon('refresh') ?>Gerar zona agora</button>
                </form>
            </div>
        </section>

        <section class="card">
            <header class="card-head">
                <div>
                    <h2>Servidores DNS</h2>
                    <p class="muted"><?= $health['checked_at'] !== '' ? 'Verificado em ' . h(fmt_dt($health['checked_at'])) : 'Ainda não verificado' ?></p>
                </div>
                <form method="post" action="<?= h(url('definicoes')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="verificar">
                    <button class="btn btn-soft btn-sm" type="submit"><?= icon('refresh') ?>Verificar agora</button>
                </form>
            </header>
            <div class="card-body">
                <?php if (!$health['servers']): ?>
                    <p class="empty">Sem resultados. A verificação corre automaticamente com o cron, ou use «Verificar agora».</p>
                <?php else: ?>
                    <ul class="servers">
                        <?php foreach ($health['servers'] as $srv): ?>
                            <li>
                                <div class="server-head">
                                    <span class="mono"><?= h($srv['host']) ?></span>
                                    <?= dns_status_badge($srv['status']) ?>
                                </div>
                                <div class="muted small">
                                    <?= $srv['ip'] !== '' && count($srv['ips'] ?? []) <= 1 ? h($srv['ip']) . ' · ' : '' ?>
                                    <?= ($srv['status'] === 'ok' && $srv['version'] !== null) ? 'versão ' . (int)$srv['version'] . ' · ' : '' ?>
                                    <?= h($srv['detail']) ?>
                                </div>
                                <?php if (count($srv['ips'] ?? []) > 1): ?>
                                    <ul class="muted small lista-ips">
                                        <?php foreach ($srv['ips'] as $ipr): ?>
                                            <li><span class="mono"><?= h($ipr['ip']) ?></span> · <?= dns_status_badge($ipr['status']) ?><?= !empty($ipr['informativo']) ? ' <span class="muted">(IPv6, informativo)</span>' : '' ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="muted small">Versão atual da zona: <?= (int)setting('zone_built_seq', '0') ?>. A consulta é feita diretamente a cada servidor (UDP 53).</p>
                    <?php if (!empty($health['fora']['resultados'])): ?>
                        <p class="muted small">Vista de fora (resolvers públicos, como os servidores de correio a veem):
                            <?php foreach ($health['fora']['resultados'] as $fr): ?>
                                <br><span class="mono"><?= h($fr['resolver']) ?></span>: <?= $fr['ok'] === false ? '<span class="texto-aviso">' . h($fr['detalhe']) . '</span>' : h($fr['detalhe']) ?>
                            <?php endforeach; ?>
                        </p>
                    <?php endif; ?>
                    <?php if (!empty($health['delegacao']['aviso'])): ?>
                        <p class="note note-warn small"><?= h($health['delegacao']['aviso']) ?></p>
                    <?php elseif (!empty($health['delegacao']['ns'])): ?>
                        <p class="muted small">Delegação vista de fora: <?= h(implode(', ', $health['delegacao']['ns'])) ?> (coincide com as Definições).</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>

        <?php $exportAtivo = setting('export_ativo') === '1'; ?>
        <section class="card">
            <header class="card-head">
                <div>
                    <h2>Exportação da zona</h2>
                    <p class="muted">Para servidores rbldnsd noutras máquinas, que descarregam a zona com o script de sincronização</p>
                </div>
                <?= $exportAtivo ? '<span class="badge badge-ok">Ativa</span>' : '<span class="badge badge-neutral">Desligada</span>' ?>
            </header>
            <div class="card-body form-stack">
                <form method="post" action="<?= h(url('definicoes')) ?>" class="form-stack">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="exportacao">
                    <label class="check"><input type="checkbox" name="ativo" value="1"<?= $exportAtivo ? ' checked' : '' ?>> Permitir descarregar a zona (exportar.php)</label>
                    <?php if ($zonaLocal): ?><small class="muted">Não é precisa: a zona é escrita diretamente para o rbldnsd deste servidor.</small><?php endif; ?>
                    <div class="form-actions"><button class="btn btn-ghost btn-sm" type="submit">Guardar</button></div>
                </form>
                <?php if ($exportAtivo): ?>
                <label class="field"><span>Endereço (URL)</span></label>
                <div class="copy-field">
                    <input type="text" class="mono" value="<?= h($exportUrl) ?>" readonly id="export-url" aria-label="Endereço de exportação">
                    <button class="btn btn-soft btn-sm" type="button" data-copy="#export-url"><?= icon('copy') ?>Copiar</button>
                </div>
                <label class="field"><span>Token</span></label>
                <div class="copy-field">
                    <input type="text" class="mono" value="<?= h(setting('export_token')) ?>" readonly id="export-token" aria-label="Token de exportação">
                    <button class="btn btn-soft btn-sm" type="button" data-copy="#export-token"><?= icon('copy') ?>Copiar</button>
                </div>
                <p class="muted small">O token é enviado no cabeçalho <code>X-DNSBL-Token</code>, para não ficar nos registos do servidor web.</p>
                <form method="post" action="<?= h(url('definicoes')) ?>" data-confirm="Gerar um novo token? O endereço atual deixa de funcionar até o atualizar nos servidores DNS.">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="token">
                    <button class="btn btn-ghost btn-sm" type="submit"><?= icon('key') ?>Gerar novo token</button>
                </form>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
