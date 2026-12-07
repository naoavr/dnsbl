<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.8 — regras para acrescentar entradas (formulário e importação CSV)
 */

/**
 * Servidores próprios conhecidos dentro da rede $r e que ainda não estão em Protegidos.
 * Candidatos: os servidores que consultam a lista (página Utilização), que são os nossos nós.
 * Cada um é confirmado pelo nome reverso nos dois sentidos (ip_servidor_proprio).
 * Devolve [ip => nome reverso].
 */
function servidores_proprios_dentro(PDO $db, array $r): array
{
    if ((int)$r['end'] === (int)$r['start']) {
        return [];
    }
    $out = [];
    foreach ($db->query('SELECT ip FROM usage_sources')->fetchAll(PDO::FETCH_COLUMN) as $ip) {
        $l = ip2long((string)$ip);
        if ($l === false || $l < (int)$r['start'] || $l > (int)$r['end']) {
            continue;
        }
        if (find_protected_containing($db, ['start' => $l, 'end' => $l])) {
            continue; // já protegido: fica de fora do bloqueio
        }
        if ($nome = ip_servidor_proprio((string)$ip)) {
            $out[(string)$ip] = $nome;
        }
        if (count($out) >= 20) {
            break;
        }
    }
    return $out;
}

/** Acrescenta aos Protegidos os servidores próprios encontrados dentro de uma rede que vai ser bloqueada. */
function proteger_servidores_proprios(PDO $db, array $servidores, string $rede): void
{
    $ins = $db->prepare('INSERT OR IGNORE INTO protected (cidr, ip_start, ip_end, description, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($servidores as $ip => $nome) {
        $l = ip2long($ip);
        $ins->execute([$ip, $l, $l, mb_substr("Servidor próprio ({$nome}) — protegido ao bloquear {$rede}", 0, 120), now(), username()]);
        log_history('protegido_adicionado', $ip, "Servidor próprio ({$nome}) dentro de {$rede}");
    }
}

/**
 * Acrescenta entradas com todas as verificações.
 * $items: lista de ['token' => IP ou rede, 'motivo' => texto, 'expira' => data ou null]
 * Com $confirm, os avisos (redes grandes, fornecedores partilhados, protegidos incluídos)
 * não impedem o bloqueio.
 * Devolve ['added' => [], 'errors' => [], 'failed' => [], 'pending' => [], 'warnings' => []].
 */
function entries_add(PDO $db, array $items, bool $confirm): array
{
    $out = ['added' => [], 'errors' => [], 'failed' => [], 'pending' => [], 'warnings' => []];
    $min = (int)setting('min_prefix', '16');

    @set_time_limit(300);
    $ptrChecks = 0;
    $ptrStart  = microtime(true);
    $ptrBudget = 10.0; // segundos, no total, para pesquisas de PTR
    $dirty     = false;
    $seen      = [];
    $ins = $db->prepare('INSERT INTO entries (cidr, ip_start, ip_end, reason, created_at, created_by, expires_at, origin) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

    foreach ($items as $it) {
        $tok     = (string)$it['token'];
        $motivo  = (string)$it['motivo'];
        $expires = $it['expira'] ?? null;

        $err = null;
        $r = ip_parse($tok, $err);
        if (!$r) { $out['errors'][] = $err; $out['failed'][] = $tok; continue; }
        if (isset($seen[$r['cidr']])) { continue; }
        $seen[$r['cidr']] = true;

        if ($r['prefix'] < $min) {
            $out['errors'][] = "«{$r['cidr']}» é demasiado grande: o limite atual é /{$min} (Definições).";
            $out['failed'][] = $tok;
            continue;
        }
        if ($why = ip_reserved_match($r)) {
            $out['errors'][] = "«{$r['cidr']}» está num intervalo reservado ({$why}).";
            $out['failed'][] = $tok;
            continue;
        }
        if ($p = find_protected_containing($db, $r)) {
            $out['errors'][] = "«{$r['cidr']}» está dentro do intervalo protegido {$p['cidr']}" . ($p['description'] !== '' ? " ({$p['description']})" : '') . ', por isso nunca seria bloqueado.';
            $out['failed'][] = $tok;
            continue;
        }
        if ($r['prefix'] === 32 && microtime(true) - $ptrStart < 30 && ($proprio = ip_servidor_proprio($r['cidr']))) {
            $out['errors'][] = "«{$r['cidr']}» é um servidor próprio ({$proprio}) e nunca é bloqueado. Acrescente-o em Protegidos.";
            $out['failed'][] = $tok;
            continue;
        }
        if ($pv = fornecedor_que_contem($db, $r)) {
            $out['errors'][] = "«{$r['cidr']}» pertence a {$pv['name']} (rede {$pv['cidr']}). Os fornecedores de email partilhados nunca são bloqueados: isso bloquearia todos os seus clientes.";
            $out['failed'][] = $tok;
            continue;
        }
        $inside = find_protected_inside($db, $r);
        $pvDentro = fornecedores_dentro($db, $r);
        if ($c = find_covering_active($db, $r)) {
            $out['errors'][] = "«{$r['cidr']}» já está bloqueado pela entrada {$c['cidr']}.";
            continue;
        }
        // Rede que inclui servidores próprios (nós que consultam a lista): ao confirmar, ficam protegidos
        $proprios = microtime(true) - $ptrStart < 30 ? servidores_proprios_dentro($db, $r) : [];
        if (!$confirm && $proprios) {
            $lista = implode(', ', array_map(fn ($ip, $n) => "{$ip} ({$n})", array_keys($proprios), $proprios));
            $out['warnings'][] = "«{$r['cidr']}» inclui servidores próprios: {$lista}. Ao confirmar, ficam em Protegidos e de fora do bloqueio.";
            $out['pending'][] = $r['cidr'];
            continue;
        }
        if (!$confirm) {
            if ($inside) {
                $names = implode(', ', array_map(fn ($p) => $p['cidr'] . ($p['description'] !== '' ? " ({$p['description']})" : ''), $inside));
                $out['warnings'][] = "«{$r['cidr']}» inclui intervalos protegidos que ficam de fora do bloqueio: {$names}.";
                $out['pending'][] = $r['cidr'];
                continue;
            }
            if ($pvDentro) {
                $nomes = array_values(array_unique(array_column($pvDentro, 'name')));
                $out['warnings'][] = "«{$r['cidr']}» inclui " . count($pvDentro) . ' ' . (count($pvDentro) === 1 ? 'rede' : 'redes') . ' de ' . implode(', ', $nomes) . (count($pvDentro) === 1 ? ', que fica' : ', que ficam') . ' de fora do bloqueio.';
                $out['pending'][] = $r['cidr'];
                continue;
            }
            if ($r['prefix'] < 24) {
                $out['warnings'][] = "«{$r['cidr']}» é uma rede com " . fmt_num(ip_count($r)) . ' endereços.';
                $out['pending'][] = $r['cidr'];
                continue;
            }
            if ($r['prefix'] === 32) {
                if ($ptrChecks >= 25 || microtime(true) - $ptrStart > $ptrBudget) {
                    $out['warnings'][] = "«{$r['cidr']}»: não houve tempo para verificar a que fornecedor pertence.";
                    $out['pending'][] = $r['cidr'];
                    continue;
                }
                $ptrChecks++;
                $ptr = ip_ptr($r['cidr']);
                if ($prov = ptr_provider($ptr)) {
                    $out['warnings'][] = "«{$r['cidr']}» pertence a {$prov} ({$ptr}). Bloqueá-lo afeta todos os remetentes desse fornecedor.";
                    $out['pending'][] = $r['cidr'];
                    continue;
                }
            }
        }
        if (!$dirty) {
            zone_mark_dirty();
            $dirty = true;
        }
        if ($proprios) {
            proteger_servidores_proprios($db, $proprios, $r['cidr']);
            if (PHP_SAPI !== 'cli') {
                flash('warn', "«{$r['cidr']}»: " . count($proprios) . ' ' . (count($proprios) === 1 ? 'servidor próprio ficou' : 'servidores próprios ficaram')
                    . ' em Protegidos e de fora do bloqueio: ' . implode(', ', array_map(fn ($ip, $n) => "{$ip} ({$n})", array_keys($proprios), $proprios)) . '.');
            }
        }
        $ins->execute([$r['cidr'], $r['start'], $r['end'], $motivo, now(), username(), $expires, (string)($it['origem'] ?? '')]);
        log_history('entrada_adicionada', $r['cidr'], $motivo . ($expires ? ' (expira em ' . fmt_dt($expires) . ')' : ''));
        $out['added'][] = $r['cidr'];
    }
    return $out;
}

/** Lê um CSV (separador ; ou ,) e devolve as linhas como arrays de células. */
function csv_read(string $text, int $maxLines = 5000): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $lines = preg_split('/\R/', $text);
    $first = '';
    foreach ($lines as $l) {
        if (trim($l) !== '') { $first = $l; break; }
    }
    $sep = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
    $rows = [];
    foreach ($lines as $l) {
        if (trim($l) === '' || preg_match('/^\s*#/', $l)) {
            continue;
        }
        $rows[] = array_map('trim', str_getcsv($l, $sep, '"', ''));
        if (count($rows) > $maxLines) {
            break;
        }
    }
    return $rows;
}

/** Data de expiração vinda de um CSV (AAAA-MM-DD ou DD/MM/AAAA). Devolve null, uma data, ou false se inválida. */
function csv_expiry(string $v)
{
    $v = trim($v);
    if ($v === '' || in_array(mb_strtolower($v), ['nunca', 'não expira', 'nao expira', '-'], true)) {
        return null;
    }
    foreach (['Y-m-d', 'd/m/Y', 'Y-m-d H:i:s', 'Y-m-d H:i', 'd/m/Y H:i'] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $v);
        if ($d && $d->format($f) === $v) {
            $s = strlen($f) <= 5 ? $d->format('Y-m-d') . ' 23:59:59' : $d->format('Y-m-d H:i:s');
            return $s > now() ? $s : false;
        }
    }
    return false;
}

/** Célula segura para abrir em folhas de cálculo (evita fórmulas). */
function csv_cell(string $v): string
{
    return ($v !== '' && strpbrk($v[0], '=+-@') !== false) ? "'" . $v : $v;
}
