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
const FORNECEDORES_REDUCAO = 0.70;
const FORNECEDOR_MAX_PREFIXO = 12;   // fornecedores acrescentados: redes maiores que /12 são ignoradas   // uma leitura com menos de 70 % dos endereços anteriores fica suspensa

/**
 * Modo estrito (atualização dos fornecedores): uma consulta DNS que falhe (tempo esgotado, SERVFAIL, …)
 * lança exceção em vez de ser tratada como «sem registo». Assim uma falha num «include» não deixa o
 * fornecedor só com parte das redes. Sem argumento devolve o modo atual.
 */
function spf_estrito(?bool $ativar = null): bool
{
    static $estrito = false;
    if ($ativar !== null) {
        $estrito = $ativar;
    }
    return $estrito;
}

/**
 * Consulta com o dig e devolve as linhas de resposta do tipo pedido (dados já sem nome/TTL/classe),
 * ou null se o dig não estiver disponível ou o nome tiver caracteres inválidos.
 * Em modo estrito, uma falha (código de saída ≠ 0, ou estado diferente de NOERROR/NXDOMAIN) lança exceção.
 */
function spf_dig_consulta(string $tipo, string $nome): ?array
{
    $dig = spf_dig();
    if (!$dig || !preg_match('/^[A-Za-z0-9._-]+$/', $nome)) {
        return null;
    }
    $saida = [];
    $rc = 0;
    exec(escapeshellarg($dig) . ' +noall +comments +answer +time=3 +tries=2 ' . $tipo . ' ' . escapeshellarg($nome) . ' 2>&1', $saida, $rc);
    $estado = '';
    foreach ($saida as $l) {
        if (preg_match('/status:\s*([A-Z]+)/', $l, $m)) {
            $estado = $m[1];
            break;
        }
    }
    if ($rc !== 0 || !in_array($estado, ['NOERROR', 'NXDOMAIN'], true)) {
        if (spf_estrito()) {
            throw new RuntimeException("Falha na consulta DNS {$tipo} de {$nome} (" . ($estado !== '' ? $estado : ($rc !== 0 ? "dig terminou com o código {$rc}" : 'sem resposta')) . ').');
        }
        return [];
    }
    $out = [];
    foreach ($saida as $l) {
        if ($l === '' || $l[0] === ';') {
            continue;
        }
        if (preg_match('/^\S+\s+\d+\s+IN\s+' . preg_quote($tipo, '/') . '\s+(.*)$/', $l, $m)) {
            $out[] = trim($m[1]);
        }
    }
    return $out;
}

/** dns_get_record() com o modo estrito: false (falha) lança exceção. */
function spf_dns_get(string $nome, int $tipo): array
{
    $r = @dns_get_record($nome, $tipo);
    if ($r === false) {
        if (spf_estrito()) {
            throw new RuntimeException("Falha na consulta DNS de {$nome}.");
        }
        return [];
    }
    return $r;
}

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
    $linhas = spf_dig_consulta('TXT', $nome);
    if ($linhas !== null) {
        $out = [];
        foreach ($linhas as $l) {
            if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $l, $m)) {
                $out[] = implode('', $m[1]);
            }
        }
        return $out;
    }
    $r = spf_dns_get($nome, DNS_TXT);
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
    $linhas = spf_dig_consulta('A', $nome);
    if ($linhas !== null) {
        return array_values(array_filter($linhas, fn ($x) => filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)));
    }
    return array_values(array_filter(array_column(spf_dns_get($nome, DNS_A), 'ip')));
}

/** Servidores MX de um nome (até 10). */
function spf_mx(string $nome): array
{
    $linhas = spf_dig_consulta('MX', $nome);
    if ($linhas !== null) {
        $out = [];
        foreach ($linhas as $l) {
            if (preg_match('/^\d+\s+(\S+)$/', $l, $m)) {
                $out[] = strtolower(rtrim($m[1], '.'));
            }
        }
        return array_slice($out, 0, 10);
    }
    return array_slice(array_map(fn ($x) => (string)$x['target'], spf_dns_get($nome, DNS_MX)), 0, 10);
}

/**
 * Resolve um SPF recursivamente e devolve as redes IPv4 (CIDR).
 * $consultas conta as consultas DNS para não seguir cadeias sem fim.
 */
function spf_redes(string $dominio, int &$consultas, array &$vistos = []): array
{
    $dominio = strtolower(rtrim($dominio, '.'));
    if (isset($vistos[$dominio])) {
        return [];
    }
    if ($consultas >= SPF_MAX_CONSULTAS) {
        if (spf_estrito()) {
            throw new RuntimeException('O SPF precisa de mais de ' . SPF_MAX_CONSULTAS . " consultas DNS (parou em {$dominio}): leitura incompleta, atualização cancelada.");
        }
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
            foreach (spf_mx(($m[1] ?? '') !== '' ? $m[1] : $dominio) as $alvo) {
                $consultas++;
                foreach (spf_a($alvo) as $ip) {
                    $redes[] = $ip . (isset($m[2]) && $m[2] !== '' ? '/' . $m[2] : '');
                }
            }
        }
    }
    return $redes;
}

/**
 * Atualiza as redes de um fornecedor. Devolve o número de redes ou lança exceção (as redes anteriores mantêm-se).
 * A leitura é estrita: qualquer consulta que falhe, ou o limite de consultas, cancela a atualização.
 * Uma leitura que reduza os endereços protegidos para menos de 70 % fica suspensa, salvo com $aceitarReducao
 * («Atualizar agora» na página Fornecedores).
 */
function fornecedor_atualizar(array $p, bool $aceitarReducao = false): int
{
    $db = db();
    $consultas = 0;
    $vistos = [];
    $redes = [];
    spf_estrito(true);
    try {
        $lidas = spf_redes((string)$p['spf_domain'], $consultas, $vistos);
    } finally {
        spf_estrito(false);
    }
    $grandes = [];
    $acrescentado = empty($p['builtin']);
    foreach ($lidas as $c) {
        $r = ip_parse((string)$c);
        if (!$r || $r['prefix'] < 8 || ip_reserved_match($r)) {
            continue;
        }
        // Fornecedores acrescentados: quem controla o SPF não pode tornar uma rede enorme impossível de bloquear
        if ($acrescentado && $r['prefix'] < FORNECEDOR_MAX_PREFIXO) {
            $grandes[] = $r['cidr'];
            continue;
        }
        $redes[$r['cidr']] = $r;
    }
    $avisoGrandes = $grandes ? 'Redes maiores que /' . FORNECEDOR_MAX_PREFIXO . ' ignoradas: ' . implode(', ', array_slice($grandes, 0, 5)) . (count($grandes) > 5 ? ', …' : '') . '.' : '';
    if (!$redes) {
        throw new RuntimeException("Não foi possível ler redes IPv4 do SPF de {$p['spf_domain']}.");
    }
    if (!$aceitarReducao) {
        $st = $db->prepare('SELECT COALESCE(SUM(ip_end - ip_start + 1), 0) FROM provider_ranges WHERE provider_id = ?');
        $st->execute([$p['id']]);
        $antes = (int)$st->fetchColumn();
        $depois = array_sum(array_map(fn ($r) => $r['end'] - $r['start'] + 1, $redes));
        if ($antes > 0 && $depois < $antes * FORNECEDORES_REDUCAO) {
            throw new RuntimeException('A leitura do SPF reduziria os endereços protegidos para ' . (int)round($depois * 100 / $antes)
                . ' % dos anteriores: atualização suspensa (as redes anteriores mantêm-se). Se a mudança for real, use «Atualizar agora».');
        }
        if ($acrescentado && $antes > 0 && $depois > $antes * 4 && $depois - $antes > 65536) {
            throw new RuntimeException('A leitura do SPF aumentaria os endereços protegidos de ' . fmt_num($antes) . ' para ' . fmt_num($depois)
                . ': atualização suspensa (as redes anteriores mantêm-se). Se a mudança for real, use «Atualizar agora».');
        }
    }
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM provider_ranges WHERE provider_id = ?')->execute([$p['id']]);
        $ins = $db->prepare('INSERT INTO provider_ranges (provider_id, cidr, ip_start, ip_end) VALUES (?, ?, ?, ?)');
        foreach ($redes as $r) {
            $ins->execute([$p['id'], $r['cidr'], $r['start'], $r['end']]);
        }
        $db->prepare('UPDATE providers SET updated_at = ?, error = ?, range_count = ? WHERE id = ?')
           ->execute([now(), $avisoGrandes, count($redes), $p['id']]);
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
            $res[$p['name']] = fornecedor_atualizar($p, $forcar);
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
