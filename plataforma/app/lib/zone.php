<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/** Texto seguro para TXT do rbldnsd: ASCII, uma linha, sem caracteres especiais. */
function zone_txt(string $s, bool $keepDollar = false): string
{
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($ascii === false) {
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $s);
    }
    $remove = ['#', ';', '"', '\\', '`'];
    if (!$keepDollar) {
        $remove[] = '$';
    }
    $ascii = str_replace($remove, '', $ascii);
    $ascii = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $ascii);
    $ascii = trim(preg_replace('/\s+/', ' ', $ascii));
    return substr($ascii, 0, 200);
}

/**
 * Texto final de um registo TXT: o texto (ASCII) e, se definido, o contacto
 * para pedidos de remoção. Mantém o total abaixo dos 255 caracteres de um TXT,
 * contando com a expansão de cada $ para um IP (até 15 caracteres).
 */
function zone_compose_txt(string $text, bool $keepDollar, ?string $contacto = null, ?string $zona = null, ?bool &$cortado = null): string
{
    $contact = zone_txt($contacto ?? setting('txt_contact'));
    $suffix  = $contact !== '' ? ' - contacto: ' . $contact : '';
    $text    = str_replace('{zona}', $zona ?? setting('zone'), $text);
    $body    = zone_txt($text, $keepDollar);
    $max     = max(20, 250 - strlen($suffix) - 14 * substr_count($body, '$'));
    $cortado = strlen($body) > $max;
    if ($cortado) {
        // Corta no fim da última palavra que cabe e assinala com «...»
        $body = substr($body, 0, $max - 3);
        $body = rtrim((string)preg_replace('/\s+\S*$/', '', $body)) . '...';
    }
    return $body . $suffix;
}

/** Entrada inteiramente dentro de algum intervalo protegido? */
function zone_inside_protected(array $entry, array $protected): bool
{
    foreach ($protected as $p) {
        if ((int)$p['ip_start'] <= (int)$entry['ip_start'] && (int)$p['ip_end'] >= (int)$entry['ip_end']) {
            return true;
        }
    }
    return false;
}

/** Constrói o conteúdo do ficheiro de dados ip4set do rbldnsd. */
function zone_build(PDO $db, int $version = 0): array
{
    $s    = settings_all();
    $ttl  = max(60, (int)$s['ttl']);
    $resp = $s['response_ip'];
    $ns   = array_values(array_filter(array_map('trim', preg_split('/\R/', $s['ns_hosts']))));

    $st = $db->prepare('SELECT cidr, reason, ip_start, ip_end FROM entries WHERE ' . sql_active() . ' ORDER BY ip_start, ip_end');
    $st->execute([':now' => now()]);
    $all  = $st->fetchAll();
    $prot = $db->query('SELECT cidr, ip_start, ip_end FROM protected ORDER BY ip_start')->fetchAll();

    // Redes de fornecedores de email partilhados (Google, Microsoft, …): tratadas como protegidas
    $forn = $db->query('SELECT pr.cidr, pr.ip_start, pr.ip_end FROM provider_ranges pr JOIN providers p ON p.id = pr.provider_id WHERE p.active = 1')->fetchAll();

    // Entradas totalmente dentro de um intervalo protegido não são publicadas.
    // Assim a proteção não depende da regra de precedência das exclusões do rbldnsd.
    $entries = [];
    $skipped = 0;
    foreach ($all as $e) {
        if (zone_inside_protected($e, $prot) || zone_inside_protected($e, $forn)) {
            $skipped++;
            continue;
        }
        $entries[] = $e;
    }
    // Redes de fornecedores dentro de redes bloqueadas: exclusões (só as necessárias)
    $exclForn = [];
    foreach ($entries as $e) {
        if ((int)$e['ip_end'] === (int)$e['ip_start']) {
            continue;
        }
        foreach ($forn as $f) {
            if ((int)$f['ip_start'] >= (int)$e['ip_start'] && (int)$f['ip_end'] <= (int)$e['ip_end']) {
                $exclForn[$f['cidr']] = true;
            }
        }
    }

    $out   = [];
    $out[] = '# Zona ' . $s['zone'] . ' (ip4set) gerada pela DNSBL v' . APP_VERSION . ' em ' . now();
    $out[] = '# Ficheiro gerado automaticamente - nao editar a mao';
    if ($ns) {
        $out[] = '$SOA ' . $ttl . ' ' . $ns[0] . ' ' . $s['soa_email'] . ' 0 600 300 86400 ' . $ttl;
        $out[] = '$NS ' . $ttl . ' ' . implode(' ', $ns);
    }
    $out[] = '$TTL ' . $ttl;
    $out[] = ':' . $resp . ':' . zone_compose_txt($s['default_txt'], true);
    $out[] = '# Entrada de teste RFC 5782: 2.0.0.127 listado, 1.0.0.127 nao listado';
    $out[] = '127.0.0.2 :127.0.0.2:Entrada de teste RFC 5782';
    $out[] = '# Versao da zona, usada pelo backoffice para verificar os servidores DNS';
    $out[] = '127.0.0.3 :127.0.0.3:versao ' . $version . ' ' . now();

    $publish = ($s['publish_reason'] ?? '0') === '1';
    foreach ($entries as $e) {
        $txt = ($publish && trim($e['reason']) !== '') ? zone_compose_txt($e['reason'], false) : '';
        $out[] = $txt !== '' ? $e['cidr'] . ' :' . $resp . ':' . $txt : $e['cidr'];
    }
    if ($prot) {
        $out[] = '# Intervalos protegidos dentro de redes bloqueadas (nunca publicados)';
        foreach ($prot as $p) {
            $out[] = '!' . $p['cidr'];
        }
    }
    if ($exclForn) {
        $out[] = '# Redes de fornecedores de email partilhados dentro de redes bloqueadas';
        foreach (array_keys($exclForn) as $c) {
            $out[] = '!' . $c;
        }
    }
    $out[] = '# fim: ' . count($entries) . ' entradas, ' . (count($prot) + count($exclForn)) . ' exclusoes, ' . $skipped . ' omitidas por protecao';

    return [
        'content'   => implode("\n", $out) . "\n",
        'entries'   => count($entries),
        'protected' => count($prot),
        'skipped'   => $skipped,
    ];
}

/**
 * Regista que os dados mudaram e a zona tem de ser gerada.
 * Chamar ANTES de alterar entradas, protegidos ou definições (se o pedido falhar a meio,
 * o cron deteta a diferença) e DEPOIS também: zone_write_flash() e entries_add() voltam a
 * marcar, para que uma geração feita entre a marca e a alteração não deixe a alteração de fora.
 */
function zone_mark_dirty(): void
{
    $db = db();
    $db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('zone_change_seq', '0')");
    $db->exec("UPDATE settings SET value = CAST(value AS INTEGER) + 1 WHERE key = 'zone_change_seq'");
    settings_all(true);
}

/** Versão do formato do ficheiro; ao mudar, a zona é gerada de novo automaticamente. */
const ZONE_FORMAT = '2';

/** Há alterações que ainda não chegaram ao ficheiro da zona? */
function zone_needs_build(): bool
{
    settings_all(true);
    return (int)setting('zone_change_seq', '0') > (int)setting('zone_built_seq', '0')
        || setting('zone_format') !== ZONE_FORMAT;
}

/**
 * Gera e grava a zona de forma atómica (ficheiro temporário + rename).
 * Um bloqueio exclusivo impede que duas gerações em simultâneo
 * (backoffice e cron) publiquem uma versão antiga.
 */
function zone_write(): array
{
    $db = db();
    try {
        $lock = @fopen(APP_ROOT . '/data/.zona.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('Não foi possível criar o bloqueio em data/.zona.lock.');
        }
        flock($lock, LOCK_EX);
        try {
            // Leitura coerente: a versão e os dados lidos no mesmo instantâneo da base de dados
            $trans = !$db->inTransaction();
            if ($trans) {
                $db->beginTransaction();
            }
            try {
                settings_all(true);
                $seq = (int)$db->query("SELECT value FROM settings WHERE key = 'zone_change_seq'")->fetchColumn();
                $z   = zone_build($db, $seq);
            } finally {
                if ($trans) {
                    $db->commit();
                }
            }
            $file = setting('zone_file');
            if ($file === '') {
                throw new RuntimeException('O caminho do ficheiro da zona não está definido.');
            }
            $dir = dirname($file);
            if (!is_dir($dir)) {
                if (!@mkdir($dir, 0755, true)) {
                    throw new RuntimeException("Não foi possível criar a pasta {$dir}.");
                }
                @chmod($dir, 0755); // o rbldnsd tem de entrar na pasta (a umask do PHP é 0027)
            }
            $tmp = $dir . '/.' . basename($file) . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, $z['content'], LOCK_EX) === false) {
                throw new RuntimeException("Sem permissão de escrita em {$dir}.");
            }
            @chmod($tmp, 0644);
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException("Não foi possível substituir {$file}.");
            }
            setting_set('zone_built_seq', (string)$seq);
            setting_set('zone_format', ZONE_FORMAT);
            setting_set('last_generated_at', now());
            setting_set('last_generated_count', (string)$z['entries']);
            setting_set('last_generated_error', '');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return ['ok' => true, 'entries' => $z['entries'], 'protected' => $z['protected'], 'skipped' => $z['skipped']];
    } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (setting('last_generated_error') !== $msg) {
            log_history('zona_erro', setting('zone'), $msg);
        }
        setting_set('last_generated_error', $msg);
        return ['ok' => false, 'error' => $msg];
    }
}

/** Versão gravada no ficheiro da zona (linha «127.0.0.3 … versao N»), ou null se não se conseguir ler. */
function zone_versao_ficheiro(string $file): ?int
{
    $f = @fopen($file, 'rb');
    if (!$f) {
        return null;
    }
    $v = null;
    for ($i = 0; $i < 40 && ($l = fgets($f, 1024)) !== false; $i++) {
        if (preg_match('/^127\.0\.0\.3 :127\.0\.0\.3:versao (\d+)/', $l, $m)) {
            $v = (int)$m[1];
            break;
        }
    }
    fclose($f);
    return $v;
}

/** Gera a zona e acrescenta uma mensagem flash em caso de erro. */
function zone_write_flash(): void
{
    zone_mark_dirty();
    $r = zone_write();
    if (!$r['ok']) {
        flash('error', 'As alterações foram guardadas, mas a zona não foi gerada: ' . $r['error']);
    }
}

/** Junta intervalos [início, fim] sobrepostos ou contíguos. */
function intervalos_unir(array $iv): array
{
    usort($iv, fn ($a, $b) => $a[0] <=> $b[0]);
    $out = [];
    foreach ($iv as [$a, $b]) {
        $n = count($out);
        if ($n && $a <= $out[$n - 1][1] + 1) {
            $out[$n - 1][1] = max($out[$n - 1][1], $b);
        } else {
            $out[] = [$a, $b];
        }
    }
    return $out;
}

/** Retira de $a (unidos) os intervalos de $b (unidos). */
function intervalos_subtrair(array $a, array $b): array
{
    $out = [];
    $j = 0;
    foreach ($a as [$ini, $fim]) {
        while ($j < count($b) && $b[$j][1] < $ini) {
            $j++;
        }
        $k = $j;
        $cur = $ini;
        while ($k < count($b) && $b[$k][0] <= $fim) {
            if ($b[$k][0] > $cur) {
                $out[] = [$cur, $b[$k][0] - 1];
            }
            $cur = max($cur, $b[$k][1] + 1);
            $k++;
        }
        if ($cur <= $fim) {
            $out[] = [$cur, $fim];
        }
    }
    return $out;
}

/**
 * Número de IPs efetivamente bloqueados: entradas ativas sem contar duas vezes
 * as redes sobrepostas, e sem os intervalos protegidos e as redes de fornecedores.
 */
function zona_ips_bloqueados(PDO $db): int
{
    $st = $db->prepare('SELECT ip_start, ip_end FROM entries WHERE ' . sql_active());
    $st->execute([':now' => now()]);
    $bloq = intervalos_unir(array_map(fn ($r) => [(int)$r['ip_start'], (int)$r['ip_end']], $st->fetchAll()));
    if (!$bloq) {
        return 0;
    }
    $prot = [];
    foreach ($db->query('SELECT ip_start, ip_end FROM protected') as $r) {
        $prot[] = [(int)$r['ip_start'], (int)$r['ip_end']];
    }
    foreach ($db->query('SELECT pr.ip_start, pr.ip_end FROM provider_ranges pr JOIN providers p ON p.id = pr.provider_id WHERE p.active = 1') as $r) {
        $prot[] = [(int)$r['ip_start'], (int)$r['ip_end']];
    }
    $total = 0;
    foreach (intervalos_subtrair($bloq, intervalos_unir($prot)) as [$a, $b]) {
        $total += $b - $a + 1;
    }
    return $total;
}
