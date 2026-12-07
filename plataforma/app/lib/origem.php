<?php
/*
 * DNSBL v2.9 — origem dos IPs: país e rede (ASN)
 *
 * Dados do iptoasn.com (gratuitos, sem registo): intervalos de IPv4 com o número da rede (ASN),
 * o país e o nome do operador. O ficheiro é descarregado para o servidor e carregado numa base
 * de dados própria (data/origem.sqlite), separada da principal: não entra nas cópias e pode ser
 * recriada a qualquer momento. As consultas são locais; nenhum IP é enviado a terceiros.
 * Atualização automática semanal pelas tarefas automáticas (linha de comandos).
 */
defined('APP_ROOT') || exit;

const ORIGEM_URL        = 'https://iptoasn.com/data/ip2asn-v4.tsv.gz';
const ORIGEM_DIAS       = 7;                    // atualizar a cada 7 dias
const ORIGEM_MAX_BYTES  = 64 * 1024 * 1024;     // limite do ficheiro descarregado

function origem_ficheiro(): string
{
    return APP_ROOT . '/data/origem.sqlite';
}

/** Ligação à base de dados da origem (só leitura), ou null se ainda não existir. */
function origem_db(): ?PDO
{
    static $pdo = false;
    if ($pdo !== false) {
        return $pdo;
    }
    $f = origem_ficheiro();
    if (!is_file($f)) {
        return $pdo = null;
    }
    try {
        $pdo = new PDO('sqlite:' . $f, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA query_only = ON');
    } catch (Throwable $e) {
        $pdo = null;
    }
    return $pdo;
}

/** Informação sobre os dados carregados: ['atualizado' => 'Y-m-d H:i:s', 'redes' => n] ou null. */
function origem_info(): ?array
{
    $o = origem_db();
    if (!$o) {
        return null;
    }
    try {
        $m = $o->query('SELECT chave, valor FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
        return ['atualizado' => (string)($m['atualizado'] ?? ''), 'redes' => (int)($m['redes'] ?? 0), 'operadores' => (int)($m['operadores'] ?? 0)];
    } catch (Throwable $e) {
        return null;
    }
}

/** Os dados precisam de ser (re)descarregados? */
function origem_desatualizada(): bool
{
    $i = origem_info();
    if (!$i || $i['atualizado'] === '') {
        return true;
    }
    return strtotime($i['atualizado']) < time() - ORIGEM_DIAS * 86400;
}

/**
 * Descarrega o ficheiro do iptoasn.com e recria data/origem.sqlite (troca atómica no fim).
 * Devolve ['ok' => bool, 'mensagem' => string]. Corre só na linha de comandos (demora alguns segundos).
 */
function origem_atualizar(): array
{
    @set_time_limit(600);
    $dir = APP_ROOT . '/data';
    $gz  = $dir . '/origem.tsv.gz.tmp';
    $nov = $dir . '/origem.sqlite.novo';
    @unlink($gz);
    @unlink($nov);
    try {
        // 1) Transferência (só HTTPS)
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Falta a extensão php-curl.');
        }
        $fh = fopen($gz, 'wb');
        $ch = curl_init(ORIGEM_URL);
        curl_setopt_array($ch, [
            CURLOPT_FILE            => $fh,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 3,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT  => 20,
            CURLOPT_TIMEOUT         => 300,
            CURLOPT_USERAGENT       => 'DNSBL/' . APP_VERSION,
            CURLOPT_FAILONERROR     => true,
            CURLOPT_MAXFILESIZE     => ORIGEM_MAX_BYTES,
        ]);
        $ok  = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fh);
        if (!$ok || filesize($gz) < 1024 * 1024) {
            throw new RuntimeException('Transferência falhada' . ($err !== '' ? ": {$err}" : '') . '.');
        }

        // 2) Base de dados nova
        $db = new PDO('sqlite:' . $nov, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF;');
        $db->exec('CREATE TABLE redes (inicio INTEGER PRIMARY KEY, fim INTEGER NOT NULL, asn INTEGER NOT NULL, pais TEXT NOT NULL)');
        $db->exec('CREATE TABLE operadores (asn INTEGER PRIMARY KEY, nome TEXT NOT NULL)');
        $db->exec('CREATE TABLE meta (chave TEXT PRIMARY KEY, valor TEXT NOT NULL)');
        $insR = $db->prepare('INSERT OR REPLACE INTO redes (inicio, fim, asn, pais) VALUES (?, ?, ?, ?)');
        $insO = $db->prepare('INSERT OR IGNORE INTO operadores (asn, nome) VALUES (?, ?)');
        $z = gzopen($gz, 'rb');
        if (!$z) {
            throw new RuntimeException('Ficheiro descarregado inválido.');
        }
        $redes = 0;
        $vistos = [];
        $db->beginTransaction();
        while (($linha = gzgets($z, 4096)) !== false) {
            $c = explode("\t", rtrim($linha, "\r\n"));
            if (count($c) < 5 || $c[2] === '0') {
                continue; // «Not routed»
            }
            $a = ip2long($c[0]);
            $b = ip2long($c[1]);
            if ($a === false || $b === false || $b < $a) {
                continue;
            }
            $asn  = (int)$c[2];
            $pais = preg_match('/^[A-Z]{2}$/', $c[3]) ? $c[3] : '';
            $insR->execute([$a, $b, $asn, $pais]);
            if (!isset($vistos[$asn])) {
                $insO->execute([$asn, mb_substr(trim($c[4]), 0, 120)]);
                $vistos[$asn] = true;
            }
            $redes++;
        }
        gzclose($z);
        if ($redes < 100000) {
            $db->rollBack();
            throw new RuntimeException("Ficheiro incompleto ({$redes} redes).");
        }
        $meta = $db->prepare('INSERT INTO meta (chave, valor) VALUES (?, ?)');
        $meta->execute(['atualizado', now()]);
        $meta->execute(['redes', (string)$redes]);
        $meta->execute(['operadores', (string)count($vistos)]);
        $db->commit();
        $db = null;
        @chmod($nov, 0640);

        // 3) Troca atómica
        if (!@rename($nov, origem_ficheiro())) {
            throw new RuntimeException('Não foi possível substituir data/origem.sqlite.');
        }
        setting_set('origem_erro', '');
        return ['ok' => true, 'mensagem' => 'Dados de origem atualizados: ' . fmt_num($redes) . ' redes, ' . fmt_num(count($vistos)) . ' operadores.'];
    } catch (Throwable $e) {
        setting_set('origem_erro', mb_substr($e->getMessage(), 0, 300));
        return ['ok' => false, 'mensagem' => $e->getMessage()];
    } finally {
        @unlink($gz);
        @unlink($nov);
    }
}

/** Tarefa automática: atualiza se estiver desatualizada ou se foi pedido no backoffice. Só na linha de comandos. */
function origem_tarefa(): void
{
    if (PHP_SAPI !== 'cli') {
        return;
    }
    $pedido = setting('origem_pedido') === '1';
    if (!$pedido && !origem_desatualizada()) {
        return;
    }
    // Depois de uma falha, só volta a tentar ao fim de 6 horas (exceto a pedido)
    if (!$pedido && setting('origem_erro') !== '' && (int)setting('origem_tentativa') > time() - 6 * 3600) {
        return;
    }
    setting_set('origem_pedido', '0');
    setting_set('origem_tentativa', (string)time());
    $r = origem_atualizar();
    log_history('origem_atualizada', 'iptoasn.com', $r['mensagem'], 'sistema');
}

/** País e rede de um IPv4: ['pais' => 'PT', 'asn' => 212073, 'operador' => 'NETUREZA'] ou null. */
function origem_ip(string $ip): ?array
{
    static $cache = [];
    if (array_key_exists($ip, $cache)) {
        return $cache[$ip];
    }
    $o = origem_db();
    $l = ip2long($ip);
    if (!$o || $l === false) {
        return $cache[$ip] = null;
    }
    static $st = null;
    if ($st === null) {
        $st = $o->prepare('SELECT r.fim, r.asn, r.pais, COALESCE(o.nome, \'\') AS operador
            FROM redes r LEFT JOIN operadores o ON o.asn = r.asn
            WHERE r.inicio <= ? ORDER BY r.inicio DESC LIMIT 1');
    }
    $st->execute([$l]);
    $r = $st->fetch();
    if (count($cache) > 20000) {
        $cache = [];
    }
    if (!$r || (int)$r['fim'] < $l) {
        return $cache[$ip] = null;
    }
    return $cache[$ip] = ['pais' => (string)$r['pais'], 'asn' => (int)$r['asn'], 'operador' => (string)$r['operador']];
}

/** Origem de uma entrada (IP ou rede): usa o primeiro endereço. */
function origem_cidr(string $cidr): ?array
{
    return origem_ip(explode('/', $cidr)[0]);
}

function pais_nome(string $codigo): string
{
    static $nomes = null;
    if ($nomes === null) {
        $nomes = require APP_ROOT . '/app/lib/paises.php';
    }
    return $codigo === '' ? 'Desconhecido' : ($nomes[$codigo] ?? $codigo);
}

/** Linha curta para mostrar junto a um IP: «PT · AS212073 NETUREZA». */
function origem_html(?array $o, bool $bloco = true): string
{
    if (!$o) {
        return '';
    }
    $txt = ($o['pais'] !== '' ? $o['pais'] . ' · ' : '') . 'AS' . $o['asn'] . ($o['operador'] !== '' ? ' ' . $o['operador'] : '');
    $tit = pais_nome($o['pais']) . ' — AS' . $o['asn'] . ($o['operador'] !== '' ? ' ' . $o['operador'] : '');
    return '<' . ($bloco ? 'div' : 'span') . ' class="origem" title="' . h($tit) . '">' . h($txt) . '</' . ($bloco ? 'div' : 'span') . '>';
}

// ------------------------------------------------------------------ estatísticas

const ORIGEM_FONTES = [
    'entradas'  => 'Entradas',
    'bloqueios' => 'Bloqueios efetivos',
    'denuncias' => 'Denúncias',
];
const ORIGEM_PERIODOS = [
    '7d'   => '7 dias',
    '30d'  => '30 dias',
    '12m'  => '12 meses',
    'tudo' => 'Tudo',
];

/**
 * Estatísticas de origem de uma fonte num período.
 * Devolve ['total', 'ips', 'paises' => [codigo => n], 'redes' => [asn => ['n', 'operador', 'pais']],
 *          'serie' => [rotulos, valores], 'desde' => data|null, 'sem_origem' => n]
 */
function origem_estatisticas(string $fonte, string $periodo): array
{
    $db = db();
    $desde = match ($periodo) {
        '7d'   => date('Y-m-d 00:00:00', strtotime('-6 days')),
        '30d'  => date('Y-m-d 00:00:00', strtotime('-29 days')),
        '12m'  => date('Y-m-01 00:00:00', strtotime('first day of -11 months')),
        default => null,
    };

    // Linhas: [data 'Y-m-d…', ip, peso]
    if ($fonte === 'bloqueios') {
        $sql = 'SELECT day AS d, ip, listed AS n FROM usage_ip WHERE listed > 0' . ($desde ? ' AND day >= :desde' : '');
    } elseif ($fonte === 'denuncias') {
        $sql = "SELECT received_at AS d, ip, 1 AS n FROM reports WHERE ip <> ''" . ($desde ? ' AND received_at >= :desde' : '');
    } else {
        $sql = 'SELECT created_at AS d, cidr AS ip, 1 AS n FROM entries WHERE 1 = 1' . ($desde ? ' AND created_at >= :desde' : '');
    }
    $st = $db->prepare($sql);
    $st->execute($desde ? [':desde' => $fonte === 'bloqueios' ? substr($desde, 0, 10) : $desde] : []);

    $mensal = in_array($periodo, ['12m', 'tudo'], true);
    $total = 0;
    $ips = [];
    $paises = [];
    $redes = [];
    $balde = [];
    $semOrigem = 0;
    $primeira = null;
    while ($r = $st->fetch()) {
        $n = (int)$r['n'];
        $ip = (string)$r['ip'];
        $total += $n;
        $ips[$ip] = true;
        $k = $mensal ? substr((string)$r['d'], 0, 7) : substr((string)$r['d'], 0, 10);
        $balde[$k] = ($balde[$k] ?? 0) + $n;
        $primeira = ($primeira === null || $k < $primeira) ? $k : $primeira;
        $o = origem_cidr($ip);
        if (!$o) {
            $semOrigem += $n;
            continue;
        }
        $paises[$o['pais']] = ($paises[$o['pais']] ?? 0) + $n;
        if (!isset($redes[$o['asn']])) {
            $redes[$o['asn']] = ['n' => 0, 'operador' => $o['operador'], 'pais' => $o['pais']];
        }
        $redes[$o['asn']]['n'] += $n;
    }
    arsort($paises);
    uasort($redes, fn ($a, $b) => $b['n'] <=> $a['n']);

    // Série temporal com todos os dias/meses do período (zeros incluídos)
    $rotulos = [];
    $valores = [];
    if ($mensal) {
        $ini = $desde ? substr($desde, 0, 7) : ($primeira ?? date('Y-m'));
        for ($t = strtotime($ini . '-01'), $fim = strtotime(date('Y-m-01')); $t <= $fim; $t = strtotime('+1 month', $t)) {
            $k = date('Y-m', $t);
            $rotulos[] = date('m/y', $t);
            $valores[] = $balde[$k] ?? 0;
        }
    } else {
        for ($t = strtotime(substr((string)$desde, 0, 10)), $fim = strtotime(date('Y-m-d')); $t <= $fim; $t = strtotime('+1 day', $t)) {
            $k = date('Y-m-d', $t);
            $rotulos[] = date('d/m', $t);
            $valores[] = $balde[$k] ?? 0;
        }
    }

    return [
        'total'      => $total,
        'ips'        => count($ips),
        'paises'     => $paises,
        'redes'      => $redes,
        'serie'      => [$rotulos, $valores],
        'desde'      => $desde,
        'sem_origem' => $semOrigem,
    ];
}
