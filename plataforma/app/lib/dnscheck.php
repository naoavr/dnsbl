<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v2.10 — verificação dos servidores DNS da zona.
 * Consulta cada servidor de nomes diretamente (UDP 53), sem passar por
 * resolvers, e compara a versão publicada com a última gerada.
 * Para não dar falsos alarmes: cada consulta tem 3 tentativas; se o nome do servidor não resolver,
 * usa o IP da verificação anterior; e uma falha só passa a «Sem serviço» (Histórico e alerta)
 * à 3.ª verificação seguida. Antes disso fica «Instável».
 */

const DNS_TENTATIVAS      = 3;    // tentativas por consulta
const DNS_TENTATIVA_PRAZO = 1.5;  // segundos por tentativa
const DNS_FALHAS_ALERTA   = 3;    // verificações seguidas com falha até contar como «Sem serviço»

const DNS_TYPE_A   = 1;
const DNS_TYPE_TXT = 16;
const DNS_TYPE_NS  = 2;
const DNS_RESOLVERS_PUBLICOS = ['1.1.1.1', '8.8.8.8', '9.9.9.9']; // só para a verificação informativa da delegação

/** Tempo (segundos) durante o qual uma versão antiga é considerada "a propagar". */
const DNS_PROPAGATION_GRACE = 300;

function dns_build_query(string $name, int $type, int $id, bool $recursao = false): string
{
    $q = '';
    foreach (explode('.', rtrim($name, '.')) as $label) {
        $q .= chr(strlen($label)) . $label;
    }
    // Sem recursão: queremos a resposta do próprio servidor autoritativo
    return pack('nnnnnn', $id, $recursao ? 0x0100 : 0x0000, 1, 0, 0, 0) . $q . "\0" . pack('nn', $type, 1);
}

function dns_read_name(string $msg, int &$offset): string
{
    $labels = [];
    $pos    = $offset;
    $jumped = false;
    $guard  = 0;
    while (true) {
        if ($pos >= strlen($msg) || ++$guard > 128) {
            throw new RuntimeException('resposta DNS malformada');
        }
        $len = ord($msg[$pos]);
        if ($len === 0) {
            $pos++;
            break;
        }
        if (($len & 0xC0) === 0xC0) {
            if (!$jumped) {
                $offset = $pos + 2;
            }
            $jumped = true;
            $pos = (($len & 0x3F) << 8) | ord($msg[$pos + 1] ?? "\0");
            continue;
        }
        $labels[] = substr($msg, $pos + 1, $len);
        $pos += $len + 1;
    }
    if (!$jumped) {
        $offset = $pos;
    }
    return implode('.', $labels);
}

/**
 * Faz uma consulta DNS por UDP a um servidor concreto.
 * Devolve ['ok' => bool, 'error' => string, 'rcode' => int, 'aa' => bool, 'a' => [], 'txt' => []].
 */
function dns_query(string $server, string $name, int $type, float $timeout = 2.0, int $port = 53, bool $recursao = false): array
{
    $out = ['ok' => false, 'error' => '', 'rcode' => -1, 'aa' => false, 'a' => [], 'txt' => [], 'ns' => []];
    $id  = random_int(1, 65535);

    $sock = @stream_socket_client('udp://' . $server . ':' . $port, $errno, $errstr, $timeout);
    if (!$sock) {
        $out['error'] = 'sem ligação (' . $errstr . ')';
        return $out;
    }
    stream_set_timeout($sock, (int)$timeout, (int)(($timeout - floor($timeout)) * 1000000));
    @fwrite($sock, dns_build_query($name, $type, $id, $recursao));
    $resp = @fread($sock, 4096);
    $meta = stream_get_meta_data($sock);
    fclose($sock);

    if ($resp === false || $resp === '') {
        $out['error'] = !empty($meta['timed_out']) ? 'sem resposta (timeout)' : 'sem resposta';
        return $out;
    }

    try {
        if (strlen($resp) < 12) {
            throw new RuntimeException('resposta DNS demasiado curta');
        }
        $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($resp, 0, 12));
        if ($h['id'] !== $id) {
            throw new RuntimeException('resposta DNS com identificador errado');
        }
        $out['rcode'] = $h['flags'] & 0x0F;
        $out['aa']    = (bool)($h['flags'] & 0x0400);

        if (!($h['flags'] & 0x8000)) {
            throw new RuntimeException('o pacote recebido não é uma resposta DNS');
        }
        $off = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            $qn = dns_read_name($resp, $off);
            $qt = $off + 4 <= strlen($resp) ? unpack('ntype', substr($resp, $off, 2))['type'] : -1;
            $off += 4;
            // A pergunta devolvida tem de ser a que foi feita (um intercetor ou uma resposta trocada não conta)
            if ($i === 0 && (strtolower(rtrim($qn, '.')) !== strtolower(rtrim($name, '.')) || $qt !== $type)) {
                throw new RuntimeException('a resposta DNS não corresponde à pergunta feita');
            }
        }
        for ($i = 0; $i < $h['an']; $i++) {
            dns_read_name($resp, $off);
            if ($off + 10 > strlen($resp)) {
                throw new RuntimeException('resposta DNS truncada');
            }
            $rr = unpack('ntype/nclass/Nttl/nlen', substr($resp, $off, 10));
            $off += 10;
            $rd = substr($resp, $off, $rr['len']);
            $off += $rr['len'];
            if ($rr['type'] === DNS_TYPE_A && strlen($rd) === 4) {
                $out['a'][] = inet_ntop($rd);
            } elseif ($rr['type'] === DNS_TYPE_NS) {
                $po = $off - $rr['len'];
                $out['ns'][] = strtolower(rtrim(dns_read_name($resp, $po), '.'));
            } elseif ($rr['type'] === DNS_TYPE_TXT) {
                $txt = '';
                $p = 0;
                while ($p < strlen($rd)) {
                    $l = ord($rd[$p]);
                    $txt .= substr($rd, $p + 1, $l);
                    $p += $l + 1;
                }
                $out['txt'][] = $txt;
            }
        }
        $out['ok'] = true;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}

/** dns_query() com várias tentativas (um pacote UDP perdido não é uma falha do servidor). */
function dns_query_tentativas(string $server, string $name, int $type): array
{
    $r = [];
    for ($i = 0; $i < DNS_TENTATIVAS; $i++) {
        $r = dns_query($server, $name, $type, DNS_TENTATIVA_PRAZO);
        if ($r['ok']) {
            break;
        }
    }
    return $r;
}

/** Verifica todos os servidores de nomes definidos e devolve o resultado ($prev: verificação anterior). */
function dns_health_check(?array $prev = null): array
{
    $ipAntes = [];
    $atrasadoAntes = [];
    foreach ($prev['servers'] ?? [] as $s) {
        if (!empty($s['ip'])) {
            $ipAntes[$s['host']] = $s['ip'];
        }
        if (!empty($s['atrasado_desde'])) {
            $atrasadoAntes[$s['host']] = (int)$s['atrasado_desde'];
        }
    }
    settings_all(true);
    $zone    = setting('zone');
    $built   = (int)setting('zone_built_seq', '0');
    $builtAt = setting('last_generated_at');
    $recent  = $builtAt !== '' && strtotime($builtAt) >= time() - DNS_PROPAGATION_GRACE;
    $hosts   = array_values(array_filter(array_map('trim', preg_split('/\R/', setting('ns_hosts')))));

    $servers = [];
    foreach ($hosts as $host) {
        $ips = @gethostbynamel($host) ?: [];
        if (!$ips) {
            usleep(500000);
            $ips = @gethostbynamel($host) ?: [];
        }
        $nota = '';
        if (!$ips && isset($ipAntes[$host])) {
            // O resolver deste servidor falhou agora: verifica o IP da última verificação
            $ips  = [$ipAntes[$host]];
            $nota = " (o nome não resolveu agora neste servidor; foi usado o IP anterior {$ipAntes[$host]})";
        }
        $srv = ['host' => $host, 'ip' => $ips[0] ?? '', 'status' => 'erro', 'version' => null, 'detail' => ''];

        if (!$ips) {
            $srv['detail'] = "O nome {$host} não resolve para nenhum IP, a partir do servidor da plataforma (pode ser uma falha do DNS local, ou o nome não existe).";
        } else {
            $a = dns_query_tentativas($srv['ip'], '2.0.0.127.' . $zone, DNS_TYPE_A);
            if (!$a['ok']) {
                $srv['detail'] = "Não responde em {$srv['ip']} (UDP 53, " . DNS_TENTATIVAS . ' tentativas): ' . $a['error'] . '.';
            } elseif ($a['rcode'] !== 0 || !in_array('127.0.0.2', $a['a'], true)) {
                $srv['detail'] = "Responde, mas não serve a zona {$zone} (a entrada de teste 127.0.0.2 não existe" . ($a['rcode'] > 0 ? ", código DNS {$a['rcode']}" : '') . ').';
            } else {
                $t = dns_query_tentativas($srv['ip'], '3.0.0.127.' . $zone, DNS_TYPE_TXT);
                $version = null;
                foreach ($t['txt'] as $txt) {
                    if (preg_match('/versao (\d+)/', $txt, $m)) {
                        $version = (int)$m[1];
                    }
                }
                $srv['version'] = $version;
                if ($version === null) {
                    $srv['status'] = 'sem_versao';
                    $srv['detail'] = 'Serve a zona, mas sem registo de versão (zona gerada antes da v1.2 ou sincronização parada).';
                } elseif ($version >= $built) {
                    $srv['status'] = 'ok';
                    $srv['detail'] = $version > $built
                        ? "Atualizado (tem a versão {$version}, superior à da base de dados, {$built}: base de dados reposta de uma cópia? A zona vai ser gerada de novo)."
                        : 'Atualizado.';
                } elseif ($recent && (time() - (int)($atrasadoAntes[$host] ?? time())) < DNS_PROPAGATION_GRACE * 2) {
                    // «A propagar» só durante 10 minutos seguidos: com a zona a ser gerada sem parar,
                    // um servidor parado deixava de passar a «Desatualizado»
                    $srv['status'] = 'propagar';
                    $srv['detail'] = 'Ainda com a versão ' . $version . '; a atualização foi gerada há menos de 5 minutos.';
                    $srv['atrasado_desde'] = (int)($atrasadoAntes[$host] ?? time());
                } else {
                    $srv['status'] = 'desatualizado';
                    $srv['detail'] = 'Continua com a versão ' . $version . ' (atual: ' . $built . '). Verifique a sincronização.';
                }
            }
        }
        $srv['detail'] .= $nota;
        $servers[] = $srv;
    }

    return ['checked_at' => now(), 'built' => $built, 'servers' => $servers];
}

/** Executa a verificação, guarda o resultado e regista mudanças de estado no histórico. */
function dns_health_run(): array
{
    $prev = dns_health_get();
    $prevStatus = [];
    $prevFalhas = [];
    foreach ($prev['servers'] ?? [] as $s) {
        $prevStatus[$s['host']] = $s['status'];
        $prevFalhas[$s['host']] = (int)($s['falhas'] ?? 0);
    }

    $res = dns_health_check($prev);
    foreach ($res['servers'] as &$s) {
        // Falha (sem resposta, nome que não resolve, …): só conta à 3.ª verificação seguida
        if ($s['status'] === 'erro') {
            $s['falhas'] = ($prevFalhas[$s['host']] ?? 0) + 1;
            if ($s['falhas'] < DNS_FALHAS_ALERTA && ($prevStatus[$s['host']] ?? '') !== 'erro') {
                $s['status'] = 'instavel';
                $s['detail'] = "Falhou {$s['falhas']} de " . DNS_FALHAS_ALERTA . ' verificações seguidas: ' . $s['detail'];
            }
        } else {
            $s['falhas'] = 0;
        }
    }
    unset($s);
    foreach ($res['servers'] as $s) {
        $was    = $prevStatus[$s['host']] ?? null;
        $isBad  = dns_status_is_problem($s['status']);
        $wasBad = $was !== null && dns_status_is_problem($was);
        if ($isBad && !$wasBad) {
            log_history('dns_problema', $s['host'], $s['detail'], 'sistema');
        } elseif (!$isBad && $wasBad) {
            log_history('dns_recuperado', $s['host'], $s['detail'], 'sistema');
        }
    }
    // Delegação na zona-mãe (informativa, de hora a hora): os NS que os resolvers usam devem ser os das Definições
    $res['delegacao'] = $prev['delegacao'] ?? null;
    if (empty($res['delegacao']['em']) || (int)$res['delegacao']['em'] < time() - 3600) {
        $res['delegacao'] = dns_delegacao_verificar();
    }
    setting_set('dns_health', json_encode($res, JSON_UNESCAPED_UNICODE));
    return $res;
}

/** Compara os NS da zona vistos por um resolver público com os de Definições. Nunca gera alertas. */
function dns_delegacao_verificar(): array
{
    $zona = setting('zone');
    $def  = array_values(array_filter(array_map(fn ($x) => strtolower(trim($x)), preg_split('/\R/', setting('ns_hosts')))));
    $out  = ['em' => time(), 'ns' => [], 'aviso' => ''];
    foreach (DNS_RESOLVERS_PUBLICOS as $r) {
        $q = dns_query($r, $zona, DNS_TYPE_NS, 2.0, 53, true);
        if ($q['ok'] && $q['rcode'] === 0 && $q['ns']) {
            $out['ns'] = array_values(array_unique($q['ns']));
            sort($out['ns']);
            $d = $def;
            sort($d);
            if ($out['ns'] !== $d) {
                $out['aviso'] = 'A delegação vista de fora (' . $r . ') tem ' . implode(', ', $out['ns'])
                    . ', e as Definições têm ' . (implode(', ', $def) ?: 'nenhum') . '. Os resolvers usam a delegação: confirme os NS na zona-mãe.';
            }
            return $out;
        }
        if ($q['ok'] && $q['rcode'] === 3) {
            $out['aviso'] = "Vista de fora ({$r}), a zona {$zona} não existe (NXDOMAIN): falta a delegação na zona-mãe.";
            return $out;
        }
    }
    $out['aviso'] = ''; // sem acesso a resolvers públicos: nada a dizer
    return $out;
}

/** Último resultado guardado (ou estrutura vazia). */
function dns_health_get(): array
{
    $raw = setting('dns_health');
    $res = $raw !== '' ? json_decode($raw, true) : null;
    return is_array($res) ? $res : ['checked_at' => '', 'built' => 0, 'servers' => []];
}

/** O resultado guardado é recente (menos de 10 minutos)? */
function dns_health_fresh(array $res): bool
{
    return !empty($res['checked_at']) && strtotime($res['checked_at']) >= time() - 600;
}

function dns_status_is_problem(string $status): bool
{
    return in_array($status, ['erro', 'desatualizado', 'sem_versao'], true);
}

function dns_status_badge(string $status): string
{
    $map = [
        'ok'            => ['ok', 'Atualizado'],
        'propagar'      => ['neutral', 'A propagar'],
        'instavel'      => ['warn', 'Instável'],
        'desatualizado' => ['warn', 'Desatualizado'],
        'sem_versao'    => ['warn', 'Sem versão'],
        'erro'          => ['danger', 'Sem serviço'],
    ];
    [$tone, $label] = $map[$status] ?? ['neutral', $status];
    return '<span class="badge badge-' . $tone . '">' . h($label) . '</span>';
}

/** Servidores com problemas no último resultado recente. */
function dns_health_problems(): array
{
    $res = dns_health_get();
    if (!dns_health_fresh($res)) {
        return [];
    }
    return array_values(array_filter($res['servers'], fn ($s) => dns_status_is_problem($s['status'])));
}
