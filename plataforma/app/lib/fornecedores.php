<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.9 — fornecedores de email partilhados
 *
 * As redes de envio de cada fornecedor (Google, Microsoft, …) são lidas dos
 * registos SPF que eles próprios publicam, e atualizadas uma vez por dia.
 * Estes IPs nunca são publicados na zona:
 *   - uma entrada dentro de uma rede de fornecedor é recusada;
 *   - uma rede bloqueada que inclua redes de fornecedor deixa-as de fora.
 */

const FORNECEDORES_TTL     = 86400;  // atualização diária
const SPF_MAX_CONSULTAS    = 40;     // consultas DNS por fornecedor (inclui os «include»)

/** O comando dig está disponível? (mais rápido e fiável com respostas TXT grandes) */
function spf_dig(): ?string
{
    static $dig = false;
    if ($dig === false) {
        $dig = null;
        if (function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
            foreach (['/usr/bin/dig', '/bin/dig', '/usr/local/bin/dig'] as $c) {
                if (is_executable($c)) {
                    $dig = $c;
                    break;
                }
            }
        }
    }
    return $dig;
}

/** Lê os registos TXT de um nome. */
function spf_txt(string $nome): array
{
    if (($dig = spf_dig()) && preg_match('/^[A-Za-z0-9._-]+$/', $nome)) {
        $saida = (string)shell_exec(escapeshellarg($dig) . ' +short +time=3 +tries=2 TXT ' . escapeshellarg($nome) . ' 2>/dev/null');
        $out = [];
        foreach (preg_split('/\R/', trim($saida)) as $l) {
            if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $l, $m)) {
                $out[] = implode('', $m[1]);
            }
        }
        return $out;
    }
    $r = @dns_get_record($nome, DNS_TXT);
    if (!is_array($r)) {
        return [];
    }
    $out = [];
    foreach ($r as $x) {
        $t = isset($x['entries']) ? implode('', (array)$x['entries']) : (string)($x['txt'] ?? '');
        $out[] = $t;
    }
    return $out;
}

/** IPv4 de um nome (para os mecanismos «a» e «mx» do SPF). */
function spf_a(string $nome): array
{
    if (($dig = spf_dig()) && preg_match('/^[A-Za-z0-9._-]+$/', $nome)) {
        $saida = (string)shell_exec(escapeshellarg($dig) . ' +short +time=3 +tries=2 A ' . escapeshellarg($nome) . ' 2>/dev/null');
        return array_values(array_filter(preg_split('/\R/', trim($saida)), fn ($x) => filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));
    }
    $r = @dns_get_record($nome, DNS_A);
    return is_array($r) ? array_values(array_filter(array_column($r, 'ip'))) : [];
}

/**
 * Resolve um SPF recursivamente e devolve as redes IPv4 (CIDR).
 * $consultas conta as consultas DNS para não seguir cadeias sem fim.
 */
function spf_redes(string $dominio, int &$consultas, array &$vistos = []): array
{
    $dominio = strtolower(rtrim($dominio, '.'));
    if (isset($vistos[$dominio]) || $consultas >= SPF_MAX_CONSULTAS) {
        return [];
    }
    $vistos[$dominio] = true;
    $consultas++;

    $spf = null;
    foreach (spf_txt($dominio) as $t) {
        if (preg_match('/^v=spf1(\s|$)/i', trim($t))) {
            $spf = trim($t);
            break;
        }
    }
    if ($spf === null) {
        return [];
    }

    $redes = [];
    foreach (preg_split('/\s+/', $spf) as $termo) {
        $termo = ltrim($termo, '+'); // os qualificadores - ~ ? não autorizam: ignorados
        if ($termo === '' || in_array($termo[0], ['-', '~', '?'], true)) {
            continue;
        }
        if (preg_match('/^ip4:(.+)$/i', $termo, $m)) {
            $redes[] = $m[1];
        } elseif (preg_match('/^(include:|redirect=)(.+)$/i', $termo, $m)) {
            $redes = array_merge($redes, spf_redes($m[2], $consultas, $vistos));
        } elseif (preg_match('#^a(?::([^/]+))?(?:/(\d+))?$#i', $termo, $m)) {
            $consultas++;
            foreach (spf_a(($m[1] ?? '') !== '' ? $m[1] : $dominio) as $ip) {
                $redes[] = $ip . (isset($m[2]) && $m[2] !== '' ? '/' . $m[2] : '');
            }
        } elseif (preg_match('#^mx(?::([^/]+))?(?:/(\d+))?$#i', $termo, $m)) {
            $consultas++;
            $mx = @dns_get_record(($m[1] ?? '') !== '' ? $m[1] : $dominio, DNS_MX) ?: [];
            foreach (array_slice($mx, 0, 10) as $x) {
                $consultas++;
                foreach (spf_a((string)$x['target']) as $ip) {
                    $redes[] = $ip . (isset($m[2]) && $m[2] !== '' ? '/' . $m[2] : '');
                }
            }
        }
    }
    return $redes;
}

/** Atualiza as redes de um fornecedor. Devolve o número de redes ou lança exceção. */
function fornecedor_atualizar(array $p): int
{
    $db = db();
    $consultas = 0;
    $vistos = [];
    $redes = [];
    foreach (spf_redes((string)$p['spf_domain'], $consultas, $vistos) as $c) {
        $r = ip_parse((string)$c);
        if (!$r || $r['prefix'] < 8 || ip_reserved_match($r)) {
            continue;
        }
        $redes[$r['cidr']] = $r;
    }
    if (!$redes) {
        throw new RuntimeException("Não foi possível ler redes IPv4 do SPF de {$p['spf_domain']}.");
    }
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM provider_ranges WHERE provider_id = ?')->execute([$p['id']]);
        $ins = $db->prepare('INSERT INTO provider_ranges (provider_id, cidr, ip_start, ip_end) VALUES (?, ?, ?, ?)');
        foreach ($redes as $r) {
            $ins->execute([$p['id'], $r['cidr'], $r['start'], $r['end']]);
        }
        $db->prepare("UPDATE providers SET updated_at = ?, error = '', range_count = ? WHERE id = ?")
           ->execute([now(), count($redes), $p['id']]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return count($redes);
}

/**
 * Atualiza todos os fornecedores ativos (uma vez por dia, ou já com $forcar).
 * Em caso de erro mantém as redes anteriores. Marca a zona para ser gerada.
 */
function fornecedores_atualizar(bool $forcar = false): array
{
    if (!$forcar && setting('fornecedores_em') !== '' && strtotime(setting('fornecedores_em')) > time() - FORNECEDORES_TTL) {
        return [];
    }
    setting_set('fornecedores_em', now());
    $res = [];
    foreach (db()->query('SELECT * FROM providers WHERE active = 1 ORDER BY id')->fetchAll() as $p) {
        try {
            $res[$p['name']] = fornecedor_atualizar($p);
        } catch (Throwable $e) {
            db()->prepare('UPDATE providers SET error = ? WHERE id = ?')->execute([$e->getMessage(), $p['id']]);
            $res[$p['name']] = $e->getMessage();
        }
    }
    zone_mark_dirty();
    return $res;
}

/** Rede de fornecedor (ativo) que contém $r por inteiro. */
function fornecedor_que_contem(PDO $db, array $r): ?array
{
    $st = $db->prepare('SELECT pr.cidr, p.name FROM provider_ranges pr JOIN providers p ON p.id = pr.provider_id
        WHERE p.active = 1 AND pr.ip_start <= :s AND pr.ip_end >= :e LIMIT 1');
    $st->execute([':s' => $r['start'], ':e' => $r['end']]);
    return $st->fetch() ?: null;
}

/** Redes de fornecedores (ativos) dentro de $r. */
function fornecedores_dentro(PDO $db, array $r): array
{
    $st = $db->prepare('SELECT pr.cidr, p.name FROM provider_ranges pr JOIN providers p ON p.id = pr.provider_id
        WHERE p.active = 1 AND pr.ip_start >= :s AND pr.ip_end <= :e ORDER BY pr.ip_start');
    $st->execute([':s' => $r['start'], ':e' => $r['end']]);
    return $st->fetchAll();
}

/** Fornecedor de um IP, para mostrar (ou null). */
function fornecedor_de_ip(string $ip): ?array
{
    $l = ip2long($ip);
    if ($l === false) {
        return null;
    }
    return fornecedor_que_contem(db(), ['start' => $l, 'end' => $l]);
}
