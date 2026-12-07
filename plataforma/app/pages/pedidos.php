<?php
defined('APP_ROOT') || exit;

$db = db();
$estado = (string)($_GET['estado'] ?? 'pendente');
if (!in_array($estado, ['pendente', 'tratados'], true)) {
    $estado = 'pendente';
}
$smtpOk = setting('smtp_host') !== '' && filter_var(setting('email_de'), FILTER_VALIDATE_EMAIL);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');
    if ($acao === 'config') {
        setting_set('remocao_ativa', !empty($_POST['remocao_ativa']) ? '1' : '0');
        flash('success', 'Configuração guardada.');
        redirect(url('pedidos'));
    }

    $st = $db->prepare('SELECT * FROM removal_requests WHERE id = ?');
    $st->execute([(int)($_POST['id'] ?? 0)]);
    $pedido = $st->fetch();
    if (!$pedido || $pedido['status'] !== 'pendente') {
        flash('error', 'Pedido não encontrado ou já tratado.');
        redirect(url('pedidos'));
    }
    $resposta = trim((string)($_POST['resposta'] ?? ''));
    $avisar   = $smtpOk && !empty($_POST['avisar']);
    $ip       = (string)$pedido['ip'];
    $long     = ip2long($ip);

    // Entrada que bloqueia o IP neste momento
    $st = $db->prepare('SELECT * FROM entries WHERE ' . sql_active() . ' AND ip_start <= :ip AND ip_end >= :ip ORDER BY (ip_end - ip_start) LIMIT 1');
    $st->execute([':now' => now(), ':ip' => $long]);
    $entrada = $st->fetch();

    $decisao = '';
    if ($acao === 'remover') {
        if ($entrada) {
            zone_mark_dirty();
            $db->prepare('UPDATE entries SET removed_at = ?, removed_by = ?, updated_at = ? WHERE id = ?')
               ->execute([now(), username(), now(), $entrada['id']]);
            log_history('entrada_removida', $entrada['cidr'], 'Pedido de remoção de ' . $pedido['email']);
            $decisao = "Aprovado: removida a entrada {$entrada['cidr']}";
            // O IP pode estar também noutra entrada (ex.: a /32 e a rede /24): nesse caso fica protegido,
            // para que deixe mesmo de ser bloqueado, e a outra rede continua bloqueada
            $st = $db->prepare('SELECT * FROM entries WHERE ' . sql_active() . ' AND ip_start <= :ip AND ip_end >= :ip ORDER BY (ip_end - ip_start) LIMIT 1');
            $st->execute([':now' => now(), ':ip' => $long]);
            if ($outra = $st->fetch()) {
                $r = ip_parse($ip);
                $c = $db->prepare('SELECT COUNT(*) FROM protected WHERE cidr = ?');
                $c->execute([$r['cidr']]);
                if (!(int)$c->fetchColumn()) {
                    $db->prepare("INSERT INTO protected (cidr, ip_start, ip_end, description, created_at, created_by, origem) VALUES (?, ?, ?, ?, ?, ?, 'remocao')")
                       ->execute([$r['cidr'], $r['start'], $r['end'], mb_substr('Remoção pedida por ' . $pedido['email'], 0, 120), now(), username()]);
                    log_history('protegido_adicionado', $r['cidr'], 'Pedido de remoção de ' . $pedido['email'] . "; continuava na entrada {$outra['cidr']}");
                }
                $decisao .= "; o IP também estava na rede {$outra['cidr']}, que continua bloqueada, e ficou protegido";
            }
            zone_write_flash();
        } else {
            $decisao = 'Aprovado: o IP já não estava listado';
        }
        $novo = 'aprovado';
    } elseif ($acao === 'excluir') {
        // Rede bloqueada: o IP fica protegido e a rede continua bloqueada
        $r = ip_parse($ip);
        $c = $db->prepare('SELECT COUNT(*) FROM protected WHERE cidr = ?');
        $c->execute([$r['cidr']]);
        if (!(int)$c->fetchColumn()) {
            zone_mark_dirty();
            $db->prepare("INSERT INTO protected (cidr, ip_start, ip_end, description, created_at, created_by, origem) VALUES (?, ?, ?, ?, ?, ?, 'remocao')")
               ->execute([$r['cidr'], $r['start'], $r['end'], mb_substr('Remoção pedida por ' . $pedido['email'], 0, 120), now(), username()]);
            log_history('protegido_adicionado', $r['cidr'], 'Pedido de remoção de ' . $pedido['email']);
            zone_write_flash();
        }
        $decisao = 'Aprovado: só este IP deixou de ser bloqueado' . ($entrada ? " (a rede {$entrada['cidr']} continua bloqueada)" : '');
        $novo = 'aprovado';
    } elseif ($acao === 'recusar') {
        $decisao = 'Recusado';
        $novo = 'recusado';
    } else {
        flash('error', 'Ação desconhecida.');
        redirect(url('pedidos'));
    }

    // A decisão vale para todos os pedidos pendentes deste IP (podem vir de vários requerentes)
    $st = $db->prepare("SELECT * FROM removal_requests WHERE ip = ? AND status = 'pendente'");
    $st->execute([$ip]);
    $todos = $st->fetchAll();
    $db->prepare("UPDATE removal_requests SET status = ?, decided_at = ?, decided_by = ?, decision = ?, reply = ? WHERE ip = ? AND status = 'pendente'")
       ->execute([$novo, now(), username(), $decisao, $resposta, $ip]);
    log_history('remocao_decidida', $ip, $decisao . (count($todos) > 1 ? ' (' . count($todos) . ' pedidos)' : '') . ($resposta !== '' ? ' — ' . mb_substr($resposta, 0, 120) : ''));
    if (strpos($decisao, 'ficou protegido') !== false || $acao === 'excluir') {
        $decisao .= '. O IP ficou numa exceção (Protegidos → «Pedido de remoção»): um bloqueio futuro desse IP pede confirmação e retira a exceção';
    }

    $enviado = false;
    $avisados = 0;
    if ($avisar) {
        $txt = $novo === 'aprovado'
            ? "O pedido de remoção de {$ip} foi aprovado. O IP deixa de ser bloqueado dentro de alguns minutos.\n\nThe removal request for {$ip} was approved. It will be delisted within a few minutes."
            : "O pedido de remoção de {$ip} não foi aprovado.\n\nThe removal request for {$ip} was not approved.";
        if ($resposta !== '') {
            $txt .= "\n\n" . $resposta;
        }
        $emails = [];
        foreach ($todos as $pd) {
            $em = strtolower((string)$pd['email']);
            if (isset($emails[$em])) {
                continue;
            }
            $emails[$em] = true;
            if (pub_responder($pd, $novo === 'aprovado' ? "Remoção aprovada: {$ip}" : "Pedido de remoção: {$ip}", $txt)) {
                $avisados++;
            }
        }
        $enviado = $avisados === count($emails);
    }
    flash('success', $decisao . '.' . ($avisar ? ($enviado ? ($avisados > 1 ? " Os {$avisados} requerentes foram avisados por email." : ' O requerente foi avisado por email.') : ' Não foi possível enviar o email a todos os requerentes.') : ''));
    redirect(url('pedidos'));
}

$sql = $estado === 'pendente'
    ? "SELECT * FROM removal_requests WHERE status = 'pendente' ORDER BY created_at"
    : "SELECT * FROM removal_requests WHERE status <> 'pendente' ORDER BY decided_at DESC LIMIT 100";
$pedidos = $db->query($sql)->fetchAll();
$pendentes = pub_pedidos_pendentes();
$urlPublico = (setting('url_site') !== '' ? setting('url_site') : base_url()) . '/verificar';
?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head card-head-filters">
            <div>
                <h2>Pedidos de remoção</h2>
                <p class="muted">Feitos na página pública de consulta</p>
            </div>
            <nav class="tabs" aria-label="Estado">
                <a class="tab<?= $estado === 'pendente' ? ' is-active' : '' ?>" href="<?= h(url('pedidos')) ?>">Pendentes<?= $pendentes ? " ({$pendentes})" : '' ?></a>
                <a class="tab<?= $estado === 'tratados' ? ' is-active' : '' ?>" href="<?= h(url('pedidos', ['estado' => 'tratados'])) ?>">Tratados</a>
            </nav>
        </header>
        <?php if (!$pedidos): ?>
            <p class="empty pad"><?= $estado === 'pendente' ? 'Não há pedidos pendentes.' : 'Ainda não há pedidos tratados.' ?></p>
        <?php endif; ?>
        <?php foreach ($pedidos as $pd):
            $long = ip2long($pd['ip']);
            $st = $db->prepare('SELECT * FROM entries WHERE ' . sql_active() . ' AND ip_start <= :ip AND ip_end >= :ip ORDER BY (ip_end - ip_start) LIMIT 1');
            $st->execute([':now' => now(), ':ip' => $long]);
            $ent = $st->fetch();
        ?>
            <article class="pedido">
                <div class="pedido-cab">
                    <div>
                        <a class="mono pedido-ip" href="<?= h(url('testar', ['ip' => $pd['ip']])) ?>"><?= h($pd['ip']) ?></a>
                        <span class="muted small"> · <?= h(fmt_dt($pd['created_at'])) ?> · pedido feito a partir de <?= h($pd['client_ip']) ?></span>
                    </div>
                    <?php if ($pd['status'] === 'pendente'): ?>
                        <?= $ent ? '<span class="badge badge-danger">Bloqueado por ' . h($ent['cidr']) . '</span>' : '<span class="badge badge-neutral">Já não está listado</span>' ?>
                    <?php else: ?>
                        <span class="badge badge-<?= $pd['status'] === 'aprovado' ? 'ok' : 'neutral' ?>"><?= $pd['status'] === 'aprovado' ? 'Aprovado' : 'Recusado' ?></span>
                    <?php endif; ?>
                </div>
                <dl class="stats">
                    <div><dt>Requerente</dt><dd><?= h($pd['email']) ?><?= $pd['name'] !== '' ? ' · ' . h($pd['name']) : '' ?></dd></div>
                    <?php if ($ent): ?><div><dt>Motivo do bloqueio</dt><dd><?= h($ent['reason']) ?></dd></div><?php endif; ?>
                    <?php if ($ent && $pd['status'] === 'pendente'):
                        $stO = $db->prepare('SELECT cidr FROM entries WHERE ' . sql_active() . ' AND ip_start <= :ip AND ip_end >= :ip AND id <> :id ORDER BY (ip_end - ip_start)');
                        $stO->execute([':now' => now(), ':ip' => $long, ':id' => $ent['id']]);
                        $outras = $stO->fetchAll(PDO::FETCH_COLUMN);
                        if ($outras): ?>
                        <div><dt>Também bloqueado por</dt><dd class="mono small"><?= h(implode(', ', $outras)) ?></dd></div>
                    <?php endif; endif; ?>
                    <div><dt>Nome reverso do IP</dt><dd class="mono small"><?= h(($pd['ptr'] ?? '') === '' ? 'por verificar (tarefa cron)' : ($pd['ptr'] === '-' ? 'sem PTR' : $pd['ptr'])) ?></dd></div>
                    <?php if ($pd['status'] !== 'pendente'): ?>
                        <div><dt>Decisão</dt><dd><?= h($pd['decision']) ?> · <?= h($pd['decided_by']) ?>, <?= h(fmt_dt($pd['decided_at'])) ?></dd></div>
                    <?php endif; ?>
                </dl>
                <pre class="pedido-msg"><?= h($pd['message']) ?></pre>
                <?php if ($pd['status'] !== 'pendente' && $pd['reply'] !== ''): ?>
                    <p class="muted small">Resposta: <?= h($pd['reply']) ?></p>
                <?php endif; ?>

                <?php if ($pd['status'] === 'pendente'): ?>
                <form method="post" action="<?= h(url('pedidos')) ?>" class="form-stack">
                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$pd['id'] ?>">
                    <label class="field"><span>Resposta ao requerente (opcional)</span><textarea name="resposta" rows="2" maxlength="2000"></textarea></label>
                    <?php if ($smtpOk): ?>
                        <label class="check"><input type="checkbox" name="avisar" value="1" checked> Enviar a decisão por email para <?= h($pd['email']) ?></label>
                    <?php else: ?>
                        <p class="muted small">Configure o SMTP em Alertas por email para avisar o requerente.</p>
                    <?php endif; ?>
                    <div class="form-actions">
                        <?php if ($ent && $ent['cidr'] !== $pd['ip']): ?>
                            <button class="btn btn-primary" type="submit" name="acao" value="excluir">Desbloquear só <?= h($pd['ip']) ?></button>
                            <button class="btn btn-ghost" type="submit" name="acao" value="remover" data-confirm-click="Remover a rede inteira <?= h($ent['cidr']) ?>?">Remover a rede <?= h($ent['cidr']) ?></button>
                        <?php else: ?>
                            <button class="btn btn-primary" type="submit" name="acao" value="remover">Aprovar e remover</button>
                        <?php endif; ?>
                        <button class="btn btn-ghost" type="submit" name="acao" value="recusar">Recusar</button>
                    </div>
                </form>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>

    <div class="stack">
        <section class="card">
            <header class="card-head"><div><h2>Página pública</h2><p class="muted">Para quem foi rejeitado</p></div></header>
            <div class="card-body form-stack">
                <div class="copy-field">
                    <input type="text" class="mono" value="<?= h($urlPublico) ?>" readonly id="url-publico" aria-label="Endereço da página pública">
                    <button class="btn btn-soft btn-sm" type="button" data-copy="#url-publico"><?= icon('copy') ?>Copiar</button>
                </div>
                <p class="muted small">Sugestão: em Definições, use este endereço no «Contacto para pedidos de remoção», para aparecer na mensagem de rejeição.</p>
                <form method="post" action="<?= h(url('pedidos')) ?>" class="form-stack">
                    <?= csrf_field() ?><input type="hidden" name="acao" value="config">
                    <label class="check"><input type="checkbox" name="remocao_ativa" value="1"<?= setting('remocao_ativa', '1') === '1' ? ' checked' : '' ?>> Aceitar pedidos de remoção</label>
                    <div class="form-actions"><button class="btn btn-ghost btn-sm" type="submit">Guardar</button></div>
                </form>
            </div>
        </section>
        <section class="card">
            <header class="card-head"><div><h2>Proteções</h2></div></header>
            <div class="card-body">
                <dl class="stats">
                    <div><dt>Consultas por IP de origem</dt><dd><?= PUB_CONSULTAS_HORA ?> por hora</dd></div>
                    <div><dt>Pedidos por IP de origem</dt><dd><?= PUB_PEDIDOS_HORA ?> por hora</dd></div>
                    <div><dt>Pedidos por IP listado</dt><dd>1 pendente de cada vez</dd></div>
                    <div><dt>Contra robôs</dt><dd>prova de trabalho no browser (mais difícil quando há muitos pedidos) e campo escondido</dd></div>
                </dl>
                <p class="muted small">A página nunca mostra o motivo interno, a não ser que a publicação do motivo esteja ativa em Definições.</p>
            </div>
        </section>
    </div>
</div>
