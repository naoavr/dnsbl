<?php
defined('APP_ROOT') || exit;
$db   = db();
$ipIn = trim((string)($_GET['ip'] ?? ''));
$zone = setting('zone');
$result = null;
$error  = '';

if ($ipIn !== '') {
    if (filter_var($ipIn, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        $error = "«{$ipIn}» não é um endereço IPv4 válido.";
    } else {
        $long = ip2long($ipIn);
        $st = $db->prepare('SELECT * FROM entries WHERE ip_start <= ? AND ip_end >= ? ORDER BY created_at DESC');
        $st->execute([$long, $long]);
        $entries = $st->fetchAll();

        $st = $db->prepare('SELECT * FROM protected WHERE ip_start <= ? AND ip_end >= ?');
        $st->execute([$long, $long]);
        $prot = $st->fetchAll();

        $activeEntries = array_values(array_filter($entries, fn ($e) => entry_status($e) === 'ativa'));
        $isTest = $ipIn === '127.0.0.2';
        $forn = fornecedor_de_ip($ipIn);
        $proprio = $isTest ? null : ip_servidor_proprio($ipIn);

        if ($proprio && !$activeEntries) {
            $verdict = ['ok', 'Servidor próprio', "Nome reverso {$proprio}: nunca pode ser bloqueado."];
        } elseif ($forn && !$isTest) {
            $verdict = ['ok', 'Fornecedor protegido', "Pertence a {$forn['name']} (rede {$forn['cidr']}) e nunca é publicado na zona."];
        } elseif ($prot && !$isTest) {
            $verdict = ['ok', 'Protegido', 'Este IP nunca é publicado na zona.'];
        } elseif ($activeEntries || $isTest) {
            $verdict = ['danger', 'Bloqueado', $isTest ? 'Entrada de teste RFC 5782, sempre listada.' : 'Os servidores de correio rejeitam ligações deste IP.'];
        } else {
            $verdict = ['neutral', 'Não listado', 'Este IP não está na lista.'];
        }

        $qname = ip_reversed($ipIn) . '.' . $zone;
        $a   = @dns_get_record($qname, DNS_A);
        $txt = @dns_get_record($qname, DNS_TXT);
        $result = [
            'entries' => $entries,
            'prot'    => $prot,
            'verdict' => $verdict,
            'qname'   => $qname,
            'dns_a'   => is_array($a) ? array_column($a, 'ip') : [],
            'dns_txt' => is_array($txt) ? array_map(fn ($t) => $t['txt'] ?? '', $txt) : [],
            'expected'=> ($verdict[1] === 'Bloqueado'),
        ];
    }
}
?>
<section class="card">
    <header class="card-head">
        <div>
            <h2>Testar um IP</h2>
            <p class="muted">Mostra o estado na lista e a resposta atual da zona <?= h($zone) ?></p>
        </div>
    </header>
    <form class="card-body test-form" method="get" action="index.php">
        <input type="hidden" name="p" value="testar">
        <label class="search search-lg">
            <?= icon('search') ?>
            <input type="text" name="ip" value="<?= h($ipIn) ?>" class="mono" placeholder="Ex.: 92.118.39.58" aria-label="Endereço IP" required>
        </label>
        <button class="btn btn-primary" type="submit">Testar</button>
        <a class="btn btn-ghost" href="<?= h(url('testar', ['ip' => '127.0.0.2'])) ?>">Testar entrada de teste</a>
    </form>
    <?php if ($error !== ''): ?>
        <div class="card-body"><div class="alert alert-error"><?= h($error) ?></div></div>
    <?php endif; ?>
</section>

<?php if ($result): [$tone, $label, $desc] = $result['verdict']; ?>
<div class="grid grid-main">
    <section class="card">
        <header class="card-head">
            <div>
                <h2 class="mono"><?= h($ipIn) ?></h2>
                <?php if ($og = origem_ip($ipIn)): ?><p class="origem-linha"><span class="cc"><?= h($og['pais'] !== '' ? $og['pais'] : '—') ?></span><?= h(pais_nome($og['pais'])) ?> · <span class="mono">AS<?= (int)$og['asn'] ?></span> <?= h($og['operador']) ?></p><?php endif; ?>
                <p class="muted"><?= h($desc) ?></p>
            </div>
            <span class="badge badge-<?= h($tone) ?> badge-lg"><?= h($label) ?></span>
        </header>
        <div class="table-wrap">
            <?php if (!$result['entries'] && !$result['prot']): ?>
                <p class="empty pad">Nenhuma entrada ou intervalo protegido inclui este IP.</p>
            <?php else: ?>
            <table class="table">
                <thead><tr><th>Intervalo</th><th>Tipo</th><th>Motivo ou descrição</th><th>Estado</th></tr></thead>
                <tbody>
                <?php foreach ($result['prot'] as $p): ?>
                    <tr><td class="mono"><?= h($p['cidr']) ?></td><td>Protegido</td><td class="cell-wrap"><?= h($p['description']) ?></td><td><span class="badge badge-ok">Protegido</span></td></tr>
                <?php endforeach; ?>
                <?php foreach ($result['entries'] as $e): ?>
                    <tr><td class="mono"><a href="<?= h(url('entrada', ['id' => $e['id']])) ?>"><?= h($e['cidr']) ?></a></td><td>Entrada</td><td class="cell-wrap"><?= h($e['reason']) ?></td><td><?= status_badge(entry_status($e)) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <header class="card-head"><div><h2>Resposta DNS</h2><p class="muted">Consulta feita agora pelo servidor do backoffice</p></div></header>
        <div class="card-body">
            <dl class="stats">
                <div><dt>Nome consultado</dt><dd class="mono small"><?= h($result['qname']) ?></dd></div>
                <div><dt>Registo A</dt><dd class="mono"><?= $result['dns_a'] ? h(implode(', ', $result['dns_a'])) : '<span class="muted">sem resposta</span>' ?></dd></div>
                <div><dt>Registo TXT</dt><dd class="cell-wrap small"><?= $result['dns_txt'] ? h(implode(' | ', $result['dns_txt'])) : '<span class="muted">sem resposta</span>' ?></dd></div>
            </dl>
            <?php $dnsListed = (bool)$result['dns_a']; ?>
            <?php if ($dnsListed === $result['expected']): ?>
                <p class="note note-ok">A resposta DNS coincide com o estado na lista.</p>
            <?php else: ?>
                <p class="note note-warn">A resposta DNS ainda não coincide com o estado na lista. Pode ser cache (TTL de <?= h(setting('ttl')) ?> s), a sincronização dos servidores DNS ou a delegação de <?= h($zone) ?> ainda não estar ativa.</p>
            <?php endif; ?>
            <p class="muted small">Para testar num nó: <code>dig +short <?= h($result['qname']) ?></code></p>
        </div>
    </section>
</div>
<?php endif; ?>
