<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.9 — utilização da lista
 *
 * O rbldnsd regista cada consulta (instalador v2.6 ou superior):
 *   1790956047 91.209.16.91 58.39.118.92.dnsbl.3rhost.pt A IN: NXDOMAIN/0/100
 * As tarefas automáticas leem as linhas novas e somam-nas por hora e fonte
 * (quem pergunta) e por dia e IP consultado. Só contam as consultas A
 * (o Exim pergunta A; o TXT só aparece depois de um bloqueio).
 */

const UTIL_HORAS_GUARDADAS = 90;   // dias de detalhe por hora e fonte
const UTIL_IPS_GUARDADOS   = 30;   // dias de detalhe por IP consultado
const UTIL_MAX_BYTES       = 20 * 1024 * 1024; // por execução

function consultas_log(): string
{
    $f = setting('consultas_log');
    if ($f === '') {
        $f = dirname(setting('zone_file')) . '/consultas.log';
    }
    return $f;
}

/** O registo de consultas existe e é legível? */
function consultas_disponivel(): bool
{
    $f = consultas_log();
    return is_file($f) && is_readable($f);
}

/** Lê as linhas novas do registo e soma-as. Devolve o número de consultas lidas. */
function utilizacao_processar(): int
{
    $f = consultas_log();
    if (!is_file($f) || !is_readable($f)) {
        return 0;
    }
    clearstatcache(true, $f);
    $inode  = (string)fileinode($f);
    $tam    = (int)filesize($f);
    $offset = (int)setting('consultas_offset', '0');
    if ($inode !== setting('consultas_inode') || $offset > $tam) {
        $offset = 0; // ficheiro novo ou truncado pela rotação
    }
    if ($offset === $tam) {
        return 0;
    }

    $h = fopen($f, 'rb');
    if (!$h) {
        return 0;
    }
    fseek($h, $offset);
    $zona   = '.' . strtolower(setting('zone'));
    $lz     = strlen($zona);
    $porHora = [];
    $porIp   = [];
    $fontes  = [];
    $lidas   = 0;
    $limite  = $offset + UTIL_MAX_BYTES;

    while (ftell($h) < $limite && ($l = fgets($h, 2048)) !== false) {
        if (substr($l, -1) !== "\n") {
            // linha ainda a ser escrita: fica para a próxima vez
            fseek($h, -strlen($l), SEEK_CUR);
            break;
        }
        // tempo  fonte  nome  tipo  classe: rcode/respostas/tamanho
        if (!preg_match('#^(\d+) (\S+) (\S+) (\S+) \S+: (\w+)/(\d+)/#', $l, $m) || $m[4] !== 'A') {
            continue;
        }
        $nome = strtolower($m[3]);
        if (substr($nome, -$lz) !== $zona) {
            continue;
        }
        $rel = substr($nome, 0, -$lz);
        if (!preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/', $rel, $o) || $o[4] === '127') {
            continue; // nome do site, entradas de teste e de versão
        }
        $ip    = "{$o[4]}.{$o[3]}.{$o[2]}.{$o[1]}";
        $hora  = date('Y-m-d H:00', (int)$m[1]);
        $dia   = substr($hora, 0, 10);
        $lista = ($m[5] === 'NOERROR' && (int)$m[6] > 0) ? 1 : 0;
        $fonte = $m[2];

        $k = $hora . '|' . $fonte;
        $porHora[$k][0] = ($porHora[$k][0] ?? 0) + 1;
        $porHora[$k][1] = ($porHora[$k][1] ?? 0) + $lista;
        $k = $dia . '|' . $ip;
        $porIp[$k][0] = ($porIp[$k][0] ?? 0) + 1;
        $porIp[$k][1] = ($porIp[$k][1] ?? 0) + $lista;
        $fontes[$fonte] = date('Y-m-d H:i:s', (int)$m[1]);
        $lidas++;
    }
    $novoOffset = ftell($h);
    fclose($h);

    $db = db();
    $db->beginTransaction();
    try {
        $st = $db->prepare('INSERT INTO usage_hour (hour, source, queries, listed) VALUES (?, ?, ?, ?)
            ON CONFLICT(hour, source) DO UPDATE SET queries = queries + excluded.queries, listed = listed + excluded.listed');
        foreach ($porHora as $k => [$q, $b]) {
            [$hora, $fonte] = explode('|', $k, 2);
            $st->execute([$hora, $fonte, $q, $b]);
        }
        $st = $db->prepare('INSERT INTO usage_ip (day, ip, queries, listed) VALUES (?, ?, ?, ?)
            ON CONFLICT(day, ip) DO UPDATE SET queries = queries + excluded.queries, listed = listed + excluded.listed');
        foreach ($porIp as $k => [$q, $b]) {
            [$dia, $ip] = explode('|', $k, 2);
            $st->execute([$dia, $ip, $q, $b]);
        }
        $st = $db->prepare('INSERT INTO usage_sources (ip, first_seen, last_seen) VALUES (?, ?, ?)
            ON CONFLICT(ip) DO UPDATE SET last_seen = excluded.last_seen');
        foreach ($fontes as $ip => $quando) {
            $st->execute([$ip, $quando, $quando]);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    setting_set('consultas_offset', (string)$novoOffset);
    setting_set('consultas_inode', $inode);
    setting_set('consultas_em', now());

    // Limpeza do detalhe antigo (uma vez por dia chega, mas é barato)
    $db->prepare('DELETE FROM usage_hour WHERE hour < ?')->execute([date('Y-m-d 00:00', strtotime('-' . UTIL_HORAS_GUARDADAS . ' days'))]);
    $db->prepare('DELETE FROM usage_ip WHERE day < ?')->execute([date('Y-m-d', strtotime('-' . UTIL_IPS_GUARDADOS . ' days'))]);
    return $lidas;
}

/** Nome reverso das fontes ainda sem PTR (poucas de cada vez). */
function utilizacao_ptr_fontes(int $max = 5): void
{
    $st = db()->query("SELECT ip FROM usage_sources WHERE ptr = '' LIMIT " . (int)$max);
    $up = db()->prepare('UPDATE usage_sources SET ptr = ? WHERE ip = ?');
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ip) {
        $up->execute([ip_ptr((string)$ip) ?? '—', $ip]);
    }
}
