<?php
defined('APP_ROOT') || exit;
$db  = db();
$now = now();

$st = $db->prepare('SELECT COUNT(*) AS c FROM entries WHERE ' . sql_active());
$st->execute([':now' => $now]);
$active = $st->fetch();
// IPs efetivamente bloqueados: sem redes sobrepostas, protegidos nem fornecedores
$active['n'] = zona_ips_bloqueados($db);

$st = $db->prepare('SELECT COUNT(*) FROM entries WHERE created_at >= ?');
$st->execute([date('Y-m-d 00:00:00')]);
$addedToday = (int)$st->fetchColumn();

$st = $db->prepare('SELECT COUNT(*) FROM entries WHERE created_at >= ?');
$st->execute([date('Y-m-d 00:00:00', strtotime('-29 days'))]);
$added30 = (int)$st->fetchColumn();

$st = $db->prepare('SELECT COUNT(*) FROM entries WHERE removed_at IS NULL AND expires_at IS NOT NULL AND expires_at > :now AND expires_at <= :lim');
$st->execute([':now' => $now, ':lim' => date('Y-m-d H:i:s', strtotime('+7 days'))]);
$expiring = (int)$st->fetchColumn();

$protCount = (int)$db->query('SELECT COUNT(*) FROM protected')->fetchColumn();

/* Séries diárias */
$series = function (int $days) use ($db): array {
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $st = $db->prepare('SELECT substr(created_at, 1, 10) AS d, COUNT(*) AS c FROM entries WHERE created_at >= ? GROUP BY d');
    $st->execute([$from . ' 00:00:00']);
    $by = [];
    foreach ($st as $r) {
        $by[$r['d']] = (int)$r['c'];
    }
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-{$i} days"));
        $out[$d] = $by[$d] ?? 0;
    }
    return $out;
};
$s14 = $series(14);
$s30 = $series(30);
$weekdays = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
$labels = array_map(fn ($d) => $weekdays[(int)date('w', strtotime($d))], array_keys($s14));

/* Motivos mais frequentes (entradas ativas) */
$st = $db->prepare("SELECT reason, COUNT(*) AS c FROM entries WHERE " . sql_active() . " AND reason <> '' GROUP BY reason ORDER BY c DESC, reason LIMIT 6");
$st->execute([':now' => $now]);
$reasons = $st->fetchAll();
$reasonMax = $reasons ? max(array_column($reasons, 'c')) : 1;

$recent = $db->query('SELECT * FROM history ORDER BY id DESC LIMIT 8')->fetchAll();

$zoneAt  = setting('last_generated_at');
$zoneErr = setting('last_generated_error');
$cron    = cron_status();
$dnsBad  = dns_health_problems();
$sslEst  = ssl_estado();
$sslCert = $sslEst['certificado'] ?? null;
?>
<?php if ($sslCert && (int)$sslCert['dias'] <= 14): $d = (int)$sslCert['dias']; ?>
<div class="alert <?= $d <= 3 ? 'alert-error' : 'alert-warn' ?>">
    <?= $d < 0 ? 'O certificado SSL expirou em ' . h(fmt_dt($sslCert['valido_ate'])) . '.'
               : 'O certificado SSL expira dentro de ' . $d . ' ' . ($d === 1 ? 'dia' : 'dias') . ' (' . h(fmt_dt($sslCert['valido_ate'])) . ').' ?>
    <?= ($sslEst['modo'] ?? '') === 'letsencrypt' ? 'A renovação automática devia já ter acontecido.' : '' ?>
    <a href="<?= h(url('ssl')) ?>">Ver certificado</a>
</div>
<?php elseif ($sslEst !== null && ($sslEst['modo'] ?? '') === 'letsencrypt' && empty($sslEst['renovacao_auto'])): ?>
<div class="alert alert-warn">A renovação automática do certificado SSL não está ativa. <a href="<?= h(url('ssl')) ?>">Ver certificado</a></div>
<?php endif; ?>
<?php if ($dnsBad): ?>
<div class="alert alert-error">
    <?= count($dnsBad) === 1 ? 'Um servidor DNS da zona tem problemas' : count($dnsBad) . ' servidores DNS da zona têm problemas' ?>:
    <?= h(implode('; ', array_map(fn ($x) => $x['host'] . ' — ' . rtrim($x['detail'], '.'), $dnsBad))) ?>.
    <a href="<?= h(url('definicoes')) ?>">Ver detalhes</a>
</div>
<?php endif; ?>
<?php if (!$cron['ok']): ?>
<div class="alert alert-warn">
    <?= $cron['last'] === ''
        ? 'A tarefa cron (<code>bin/dnsbl-cron.php</code>) ainda não correu.'
        : 'A tarefa cron (<code>bin/dnsbl-cron.php</code>) não corre desde ' . h(fmt_dt($cron['last'])) . '.' ?>
    Sem ela, as denúncias por email, a atualização dos fornecedores e os alertas por email ficam parados (a zona continua a ser gerada quando se usa o backoffice).
    Confirme <code>/etc/cron.d/dnsbl</code> e o serviço cron no servidor.
</div>
<?php endif; ?>
<?php if ($interrompida = upd_interrompida()): ?>
<div class="alert alert-error">Uma atualização foi interrompida a meio: pode haver ficheiros de versões diferentes. Em <a href="<?= h(url('atualizacoes')) ?>">Atualizações</a>, reponha a cópia <code><?= h($interrompida) ?></code> ou instale de novo a versão pretendida.</div>
<?php endif; ?>
<?php if (segredos_chave_em_falta()): ?>
<div class="alert alert-error">Falta o ficheiro <code>config/segredos.key</code>, mas a base de dados tem segredos cifrados com ele (palavras-passe SMTP e POP3, token do GitHub, chaves dos dois passos). Reponha o ficheiro original: enquanto faltar, esses segredos não se leem e não é possível guardar palavras-passe novas.</div>
<?php elseif (segredos_chave() === null): ?>
<div class="alert alert-error">Não foi possível criar ou ler a chave dos segredos (<code>config/segredos.key</code>): as palavras-passe SMTP e POP3 e o token do GitHub ficam sem cifra. Confirme que a pasta <code>config/</code> pertence ao utilizador do PHP.</div>
<?php elseif ($ilegiveis = segredos_ilegiveis()): ?>
<div class="alert alert-error">
    Há segredos guardados que não se conseguem decifrar (<?= h(implode(', ', array_map(fn ($k) => ['smtp_pass' => 'palavra-passe SMTP', 'den_pass' => 'palavra-passe POP3', 'github_token' => 'token do GitHub', 'totp' => 'chaves da verificação em dois passos'][$k] ?? $k, $ilegiveis))) ?>).
    Acontece quando a base de dados é reposta sem o ficheiro <code>config/segredos.key</code> de origem: copie-o, ou escreva de novo as palavras-passe em Alertas, Denúncias e Atualizações.
</div>
<?php endif; ?>
<?php if ($protCount === 0): ?>
<div class="alert alert-warn">Ainda não há intervalos protegidos. Adicione os IPs dos seus servidores em <a href="<?= h(url('protegidos')) ?>">Protegidos</a> para que nunca possam ser bloqueados por engano.</div>
<?php endif; ?>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Entradas adicionadas</h2>
                <p class="muted">Por dia, últimos 14 dias</p>
            </div>
            <a class="btn btn-soft btn-sm" href="<?= h(url('entradas')) ?>">Ver entradas</a>
        </header>
        <div class="card-body chart-wrap">
            <?= chart_line(array_values($s14), $labels, 'Entradas adicionadas por dia nos últimos 14 dias') ?>
        </div>
    </section>

    <section class="card card-feature">
        <div class="feature-body">
            <h2>IPs bloqueados</h2>
            <div class="feature-number"><?= h(fmt_num($active['n'])) ?></div>
            <p><?= h(fmt_num($active['c'])) ?> <?= (int)$active['c'] === 1 ? 'entrada ativa' : 'entradas ativas' ?> · <?= h(fmt_num($addedToday)) ?> hoje</p>
        </div>
        <?= chart_spark(array_values($s30)) ?>
    </section>
</div>

<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2>Motivos mais frequentes</h2>
                <p class="muted">Entradas ativas</p>
            </div>
        </header>
        <div class="card-body">
            <?php if (!$reasons): ?>
                <p class="empty">Ainda não há entradas ativas. <a href="<?= h(url('entradas')) ?>">Adicione o primeiro IP</a>.</p>
            <?php else: ?>
                <ul class="bars">
                    <?php foreach ($reasons as $r): ?>
                        <li>
                            <span class="bar-label" title="<?= h($r['reason']) ?>"><?= h($r['reason']) ?></span>
                            <span class="bar-track"><span class="bar-fill <?= barra_classe($r['c'] / $reasonMax) ?>"></span></span>
                            <span class="bar-value"><?= h(fmt_num($r['c'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head">
            <div>
                <h2>Resumo</h2>
                <p class="muted">Estado atual da lista</p>
            </div>
        </header>
        <div class="card-body">
            <dl class="stats">
                <div><dt>Entradas ativas</dt><dd><?= h(fmt_num($active['c'])) ?></dd></div>
                <div><dt>Adicionadas nos últimos 30 dias</dt><dd><?= h(fmt_num($added30)) ?></dd></div>
                <div><dt>A expirar nos próximos 7 dias</dt><dd><?= h(fmt_num($expiring)) ?></dd></div>
                <div><dt>Intervalos protegidos</dt><dd><a href="<?= h(url('protegidos')) ?>"><?= h(fmt_num($protCount)) ?></a></dd></div>
                <?php if ($sslCert): ?>
                <div><dt>Certificado SSL</dt><dd><a href="<?= h(url('ssl')) ?>"><?= (int)$sslCert['dias'] < 0 ? 'expirado' : (int)$sslCert['dias'] . ' dias' ?></a></dd></div>
                <?php endif; ?>
                <div>
                    <dt>Zona <?= h(setting('zone')) ?></dt>
                    <dd>
                        <?php if ($zoneErr !== ''): ?><span class="badge badge-warn">Erro</span>
                        <?php elseif ($zoneAt === ''): ?><span class="badge badge-neutral">Por gerar</span>
                        <?php else: ?><span class="muted"><?= h(fmt_dt($zoneAt)) ?></span><?php endif; ?>
                    </dd>
                </div>
            </dl>
        </div>
    </section>
</div>

<section class="card">
    <header class="card-head">
        <div>
            <h2>Atividade recente</h2>
            <p class="muted">Últimas ações no backoffice e no sistema</p>
        </div>
        <a class="btn btn-soft btn-sm" href="<?= h(url('historico')) ?>">Ver histórico</a>
    </header>
    <div class="table-wrap">
        <?php if (!$recent): ?>
            <p class="empty pad">Sem atividade registada.</p>
        <?php else: ?>
        <table class="table">
            <thead><tr><th>Data</th><th>Ação</th><th>Alvo</th><th>Detalhes</th><th>Utilizador</th></tr></thead>
            <tbody>
            <?php foreach ($recent as $r): ?>
                <tr>
                    <td class="nowrap"><?= h(fmt_dt($r['created_at'])) ?></td>
                    <td><span class="badge badge-<?= h(history_tone($r['action'])) ?>"><?= h(history_label($r['action'])) ?></span></td>
                    <td class="mono"><?= h($r['target']) ?></td>
                    <td class="cell-wrap"><?= h($r['details']) ?></td>
                    <td><?= h($r['username']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</section>
