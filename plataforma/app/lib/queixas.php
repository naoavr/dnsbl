<?php
/*
 * DNSBL v2.14 — queixas ao abuse do operador
 *
 * Quando um IP é bloqueado a partir de uma denúncia (ou a denúncia é de um fornecedor protegido,
 * que não pode ser bloqueado), envia-se ao contacto de abuse do operador da rede uma queixa com
 * o email da denúncia em anexo, tal como o cliente o enviou (é a prova).
 *
 *  - O contacto de abuse vem do RDAP (registos oficiais de IPs: RIPE, ARIN, APNIC, LACNIC, AFRINIC),
 *    guardado por rede durante 30 dias.
 *  - As queixas ficam numa fila e são enviadas pela tarefa cron, com limites:
 *    uma por IP (ou por conta, nos fornecedores) a cada 30 dias e um máximo por dia.
 *  - Os servidores próprios nunca geram queixas para fora (geram um alerta para nós).
 */
declare(strict_types=1);

const RDAP_URL         = 'https://rdap.org/ip/';
const RDAP_CACHE_DIAS  = 30;
const QUEIXA_ESPERAS   = [300, 1800, 7200, 21600, 86400]; // segundos até à tentativa seguinte; depois da última, fica «Não enviada»
const RDAP_ESPERA      = 3600; // depois de uma falha do RDAP para um IP, só volta a perguntar ao fim de 1 hora
const QUEIXA_POR_EXEC  = 10;   // queixas enviadas no máximo por execução da tarefa cron

/* ---------------- RDAP ---------------- */

/** Contacto de abuse já guardado para um IPv4: ['abuse', 'rede', 'nome', 'fetched_at'], ou null. */
function rdap_em_cache(string $ip): ?array
{
    $n = ip2long($ip);
    if ($n === false) {
        return null;
    }
    // Uma consulta sem contacto só vale 1 dia (pode ter sido uma falha momentânea)
    $st = db()->prepare("SELECT * FROM rdap_cache WHERE ip_start <= ? AND ip_end >= ? AND fetched_at >= ? AND (abuse <> '' OR fetched_at >= ?)
        ORDER BY (ip_end - ip_start), fetched_at DESC LIMIT 1");
    $st->execute([$n, $n, date('Y-m-d H:i:s', strtotime('-' . RDAP_CACHE_DIAS . ' days')), date('Y-m-d H:i:s', strtotime('-1 day'))]);
    return $st->fetch() ?: null;
}

/** Procura recursivamente, nas entidades RDAP, o email da entidade com o papel «abuse». */
function rdap_email_abuse(array $obj): string
{
    foreach ((array)($obj['entities'] ?? []) as $e) {
        if (!is_array($e)) {
            continue;
        }
        if (in_array('abuse', (array)($e['roles'] ?? []), true)) {
            foreach ((array)($e['vcardArray'][1] ?? []) as $campo) {
                if (is_array($campo) && ($campo[0] ?? '') === 'email' && is_string($campo[3] ?? null)
                    && filter_var(trim($campo[3]), FILTER_VALIDATE_EMAIL)) {
                    return strtolower(trim($campo[3]));
                }
            }
        }
        $sub = rdap_email_abuse($e);
        if ($sub !== '') {
            return $sub;
        }
    }
    return '';
}

/** Nome da organização da rede (entidade «registrant»), ou o nome da rede. */
function rdap_nome(array $obj): string
{
    foreach ((array)($obj['entities'] ?? []) as $e) {
        if (is_array($e) && in_array('registrant', (array)($e['roles'] ?? []), true)) {
            foreach ((array)($e['vcardArray'][1] ?? []) as $campo) {
                if (is_array($campo) && ($campo[0] ?? '') === 'fn' && is_string($campo[3] ?? null)) {
                    return mb_substr(trim($campo[3]), 0, 120);
                }
            }
        }
    }
    return mb_substr((string)($obj['name'] ?? ''), 0, 120);
}

/** Pedido HTTPS com resposta JSON (segue redirecionamentos: rdap.org encaminha para o registo certo). */
function rdap_http(string $url): ?array
{
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER     => ['Accept: application/rdap+json, application/json', 'User-Agent: DNSBL/' . APP_VERSION],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code !== 200) {
            $body = false;
        }
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'follow_location' => 1, 'max_redirects' => 5,
            'header' => "Accept: application/rdap+json\r\nUser-Agent: DNSBL/" . APP_VERSION]]);
        $body = @file_get_contents($url, false, $ctx, 0, 2 * 1024 * 1024);
    }
    if (!is_string($body) || $body === '') {
        return null;
    }
    $j = json_decode($body, true);
    return is_array($j) ? $j : null;
}

/**
 * Contacto de abuse de um IPv4 (com cache). Devolve ['abuse', 'rede', 'nome'] — 'abuse' vazio se o
 * registo não tiver contacto — ou null se o RDAP não respondeu.
 */
function rdap_abuse(string $ip): ?array
{
    if ($c = rdap_em_cache($ip)) {
        return $c;
    }
    $j = rdap_http(RDAP_URL . rawurlencode($ip));
    if ($j === null) {
        return null;
    }
    $ini = ip2long((string)($j['startAddress'] ?? ''));
    $fim = ip2long((string)($j['endAddress'] ?? ''));
    $n = (int)ip2long($ip);
    if ($ini === false || $fim === false || $ini > $n || $fim < $n) {
        $ini = $fim = $n; // sem intervalo legível: guarda só este IP
    }
    $r = [
        'abuse' => rdap_email_abuse($j),
        'rede'  => long2ip($ini) . ' – ' . long2ip($fim),
        'nome'  => rdap_nome($j),
    ];
    // Substitui a linha antiga da mesma rede e apaga as que já passaram do prazo
    db()->prepare('DELETE FROM rdap_cache WHERE (ip_start = ? AND ip_end = ?) OR fetched_at < ?')
        ->execute([$ini, $fim, date('Y-m-d H:i:s', strtotime('-' . RDAP_CACHE_DIAS . ' days'))]);
    db()->prepare('INSERT INTO rdap_cache (ip_start, ip_end, abuse, rede, nome, fetched_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$ini, $fim, $r['abuse'], $r['rede'], $r['nome'], now()]);
    return $r;
}

/**
 * Preenche o contacto de abuse dos IPs das denúncias pendentes e dos fornecedores (tarefa cron).
 * Um IP cuja consulta falhou espera RDAP_ESPERA; três falhas seguidas terminam a execução (RDAP em baixo ou a limitar).
 */
function rdap_preencher(int $max = 10): int
{
    $n = 0;
    $falhas = 0;
    $limite = microtime(true) + 30;
    $espera = array_filter((array)(json_decode(setting('rdap_espera'), true) ?: []), fn ($t) => (int)$t > time());
    $antes  = $espera;
    $ips = db()->query("SELECT DISTINCT ip FROM reports WHERE status IN ('pendente', 'fornecedor') AND ip <> '' ORDER BY id DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ips as $ip) {
        if ($n >= $max || $falhas >= 3 || microtime(true) > $limite) {
            break;
        }
        if (isset($espera[$ip]) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || rdap_em_cache((string)$ip)) {
            continue;
        }
        $n++;
        if (rdap_abuse((string)$ip) === null) {
            $espera[$ip] = time() + RDAP_ESPERA;
            $falhas++;
        } else {
            $falhas = 0;
        }
    }
    if ($espera !== $antes) {
        setting_set('rdap_espera', json_encode($espera));
    }
    return $n;
}

/* ---------------- Fila de queixas ---------------- */

/** Conta (email do remetente) de uma denúncia, para os fornecedores protegidos. */
function queixa_conta(array $rep): string
{
    if (preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', (string)$rep['spam_from'], $m)) {
        return strtolower($m[0]);
    }
    return (string)($rep['dominio'] ?? '');
}

/** Chave que limita as repetições: o IP, ou a conta nos fornecedores (sem remetente legível, conta por IP). */
function queixa_chave(array $rep, string $tipo): string
{
    if ($tipo !== 'fornecedor') {
        return 'ip:' . $rep['ip'];
    }
    $conta = queixa_conta($rep);
    return 'conta:' . ($conta !== '' ? $conta : "sem remetente, {$rep['ip']}");
}

/**
 * Põe uma queixa na fila. $tipo: 'bloqueio' (IP bloqueado) ou 'fornecedor' (fornecedor protegido).
 * Devolve uma mensagem para mostrar, ou '' se ficou na fila.
 */
function queixa_pedir(array $rep, string $tipo, string $quem): string
{
    if ((string)$rep['eml'] === '') {
        return 'a denúncia não tem o email guardado (recebida antes da v2.13 ou já apagado).';
    }
    if ($rep['status'] === 'proprio' || ip_servidor_proprio((string)$rep['ip'])) {
        return 'é um servidor próprio: nunca se envia queixa para fora.';
    }
    $chave = queixa_chave($rep, $tipo);
    $db = db();
    $st = $db->prepare("SELECT COUNT(*) FROM queixas WHERE chave = ? AND estado = 'pendente'");
    $st->execute([$chave]);
    if ((int)$st->fetchColumn() > 0) {
        return 'já há uma queixa na fila para ' . substr($chave, strpos($chave, ':') + 1) . '.';
    }
    $db->prepare('INSERT INTO queixas (created_at, report_id, ip, chave, tipo, pedida_por) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([now(), (int)$rep['id'], (string)$rep['ip'], $chave, $tipo, $quem]);
    return '';
}

/** Volta a pôr na fila uma queixa que não foi enviada (botão «Tentar de novo»). Devolve '' ou o motivo da recusa. */
function queixa_repetir(int $id): string
{
    $db = db();
    $st = $db->prepare("SELECT q.*, r.eml FROM queixas q LEFT JOIN reports r ON r.id = q.report_id WHERE q.id = ? AND q.estado = 'erro'");
    $st->execute([$id]);
    $q = $st->fetch();
    if (!$q) {
        return 'a queixa não existe ou já não está por enviar.';
    }
    if (den_ler_email((string)$q['eml']) === null) {
        return 'o email da denúncia já não existe.';
    }
    $st = $db->prepare("SELECT COUNT(*) FROM queixas WHERE chave = ? AND estado = 'pendente'");
    $st->execute([$q['chave']]);
    if ((int)$st->fetchColumn() > 0) {
        return 'já há uma queixa na fila para ' . substr($q['chave'], strpos($q['chave'], ':') + 1) . '.';
    }
    $db->prepare("UPDATE queixas SET estado = 'pendente', tentativas = 0, proxima_em = NULL, detalhe = '' WHERE id = ?")->execute([$id]);
    return '';
}

/** O SMTP está configurado para enviar queixas (usa o mesmo de Alertas)? */
function queixas_smtp_ok(): bool
{
    return setting('smtp_host') !== '' && (bool)filter_var(setting('email_de'), FILTER_VALIDATE_EMAIL);
}

/** Texto da queixa (em inglês: vai para operadores de todo o mundo). */
function queixa_texto(array $q, array $rep, array $rdap): array
{
    $zona = setting('zone');
    $url  = rtrim(setting('url_site'), '/');
    $ptr  = ($rep['ptr'] !== '' && $rep['ptr'] !== '-') ? " ({$rep['ptr']})" : '';
    $rede = $rdap['nome'] !== '' ? " ({$rdap['nome']}, {$rdap['rede']})" : " ({$rdap['rede']})";
    $msg  = "  Date:    " . ($rep['spam_date'] !== '' ? $rep['spam_date'] : '-') . "\n"
          . "  From:    " . ($rep['spam_from'] !== '' ? $rep['spam_from'] : '-') . "\n"
          . "  Subject: " . ($rep['spam_subject'] !== '' ? $rep['spam_subject'] : '-') . "\n";
    if ($q['tipo'] === 'fornecedor') {
        $conta = queixa_conta($rep);
        $assunto = "Abuse report: spam sent through your service" . ($conta !== '' ? " ({$conta})" : '');
        $corpo = "Hello,\n\n"
            . "One of our customers received unsolicited bulk email (spam) sent through your service, from {$rep['ip']}{$ptr}{$rede}.\n\n"
            . "Reported message:\n{$msg}\n"
            . ($conta !== '' ? "The sender account appears to be: {$conta}" . ($rep['dominio'] !== '' ? " (DKIM/From domain: {$rep['dominio']})" : '') . "\n\n" : '')
            . "Your IP addresses are shared by many senders, so we did not list them. Please act on the account responsible.\n\n";
    } else {
        $assunto = "Abuse report: spam from {$rep['ip']}";
        $corpo = "Hello,\n\n"
            . "One of our customers received unsolicited bulk email (spam) sent from {$rep['ip']}{$ptr}, in your network{$rede}.\n\n"
            . "Reported message:\n{$msg}\n"
            . "This IP address has been listed in our DNSBL {$zona}." . ($url !== '' ? " Removal requests: {$url}/verificar?ip={$rep['ip']}" : '') . "\n\n"
            . "Please investigate and take appropriate action.\n\n";
    }
    $corpo .= "The complaint we received from our customer is attached in full, exactly as received, including the original message with all its headers.\n\n"
        . "--\n{$zona} abuse desk\n"
        . "This report was generated automatically. Replies go to " . setting('email_de') . ".\n";
    return [$assunto, $corpo];
}

/**
 * Envia as queixas da fila (tarefa cron, bloqueio próprio). Regras:
 *  - no máximo queixas_max_dia por dia (as restantes ficam para o dia seguinte);
 *  - uma por IP (ou conta) a cada queixas_repetir_dias dias: as repetidas ficam «ignoradas»;
 *  - uma falha (RDAP ou servidor de email) volta a tentar ao fim de 5 min, 30 min, 2 h, 6 h e 24 h;
 *  - um destinatário ou mensagem recusados pelo servidor de email não param as queixas seguintes;
 *  - com as queixas desligadas, as que estão na fila ficam à espera.
 */
function queixas_processar(): array
{
    $out = ['enviadas' => 0, 'mensagens' => []];
    if (PHP_SAPI !== 'cli' || setting('queixas_ativas') !== '1' || !queixas_smtp_ok()) {
        return $out;
    }
    $lock = @fopen(APP_ROOT . '/data/.queixas.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return $out;
    }
    try {
        $db = db();
        $st = $db->prepare("SELECT * FROM queixas WHERE estado = 'pendente' AND (proxima_em IS NULL OR proxima_em <= ?) ORDER BY id LIMIT 50");
        $st->execute([now()]);
        $fila = $st->fetchAll();
        if (!$fila) {
            return $out;
        }
        $maxDia = max(1, (int)setting('queixas_max_dia', '50'));
        $dias   = max(1, (int)setting('queixas_repetir_dias', '30'));
        $marcar = $db->prepare('UPDATE queixas SET estado = ?, detalhe = ?, destino = ?, tentativas = ?, enviada_em = ? WHERE id = ?');
        // Falha que pode passar: marca a tentativa seguinte, ou desiste depois da última espera
        $adiar = function (array $q, string $motivo, string $destino) use ($db): void {
            $t = (int)$q['tentativas'] + 1;
            $espera = QUEIXA_ESPERAS[$t - 1] ?? null;
            $prox = $espera !== null ? date('Y-m-d H:i:s', time() + $espera) : null;
            $db->prepare('UPDATE queixas SET estado = ?, detalhe = ?, destino = ?, tentativas = ?, proxima_em = ? WHERE id = ?')
               ->execute([$prox !== null ? 'pendente' : 'erro', "{$motivo} (tentativa {$t})." . ($prox !== null ? ' Nova tentativa depois de ' . fmt_dt($prox) . '.' : ''),
                   $destino, $t, $prox, $q['id']]);
        };
        $rdapFalhas = 0;
        $envios = 0;
        foreach ($fila as $q) {
            $st = $db->prepare("SELECT COUNT(*) FROM queixas WHERE estado = 'enviada' AND enviada_em >= ?");
            $st->execute([date('Y-m-d 00:00:00')]);
            if ((int)$st->fetchColumn() >= $maxDia || $envios >= QUEIXA_POR_EXEC || $rdapFalhas >= 3) {
                break; // limite do dia (ou desta execução): as restantes ficam na fila
            }
            // Repetida: já foi enviada uma queixa para o mesmo IP (ou conta) há menos de N dias
            $st = $db->prepare("SELECT enviada_em, destino FROM queixas WHERE chave = ? AND estado = 'enviada' AND enviada_em >= ? ORDER BY id DESC LIMIT 1");
            $st->execute([$q['chave'], date('Y-m-d H:i:s', strtotime("-{$dias} days"))]);
            if ($ant = $st->fetch()) {
                $marcar->execute(['ignorada', 'Já foi enviada uma queixa para ' . $ant['destino'] . ' em ' . fmt_dt($ant['enviada_em']) . " (uma a cada {$dias} dias).", $ant['destino'], $q['tentativas'], null, $q['id']]);
                continue;
            }
            $st = $db->prepare('SELECT * FROM reports WHERE id = ?');
            $st->execute([$q['report_id']]);
            $rep = $st->fetch();
            $raw = $rep ? den_ler_email((string)$rep['eml']) : null;
            if ($raw === null) {
                $marcar->execute(['erro', 'O email da denúncia já não existe.', '', $q['tentativas'], null, $q['id']]);
                continue;
            }
            $rdap = rdap_abuse((string)$q['ip']);
            if ($rdap === null) {
                $adiar($q, 'O RDAP não respondeu', '');
                $rdapFalhas++;
                continue;
            }
            if ($rdap['abuse'] === '') {
                $marcar->execute(['erro', 'O registo do IP (RDAP) não tem contacto de abuse' . ($rdap['nome'] !== '' ? " ({$rdap['nome']})" : '') . '.', '', $q['tentativas'], null, $q['id']]);
                continue;
            }
            [$assunto, $corpo] = queixa_texto($q, $rep, $rdap);
            $envios++;
            try {
                smtp_enviar([$rdap['abuse']], $assunto, $corpo, [
                    'anexos' => [['nome' => 'complaint-' . $q['id'] . '.eml', 'dados' => $raw]],
                    'auto'   => false, // é uma queixa para pessoas e sistemas de abuse, não um alerta automático interno
                ]);
                $marcar->execute(['enviada', 'Enviada para ' . $rdap['abuse'] . '.', $rdap['abuse'], (int)$q['tentativas'] + 1, now(), $q['id']]);
                log_history('queixa_enviada', (string)$q['ip'], $rdap['abuse'] . ($q['tipo'] === 'fornecedor' ? ' (fornecedor: ' . substr($q['chave'], 6) . ')' : ''), 'sistema');
                $out['enviadas']++;
            } catch (SmtpRecusado $e) {
                // Só este destinatário ou esta mensagem: as queixas seguintes continuam
                $motivo = mb_substr($e->getMessage(), 0, 200);
                if ($e->getCode() >= 500) {
                    $marcar->execute(['erro', $motivo, $rdap['abuse'], (int)$q['tentativas'] + 1, null, $q['id']]);
                } else {
                    $adiar($q, $motivo, $rdap['abuse']);
                }
                $out['mensagens'][] = 'Queixas: ' . $e->getMessage();
            } catch (Throwable $e) {
                $adiar($q, 'Falha no envio: ' . mb_substr($e->getMessage(), 0, 200), $rdap['abuse']);
                $out['mensagens'][] = 'Queixas: ' . $e->getMessage();
                break; // o servidor de email falhou: as restantes esperam pela execução seguinte
            }
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $out;
}

/** Última queixa de cada chave (ver queixa_chave), para mostrar nas Denúncias. */
function queixas_por_chave(array $chaves): array
{
    $chaves = array_values(array_unique($chaves));
    if (!$chaves) {
        return [];
    }
    $out = [];
    $st = db()->prepare('SELECT * FROM queixas WHERE chave IN (' . implode(',', array_fill(0, count($chaves), '?')) . ') ORDER BY id');
    $st->execute($chaves);
    foreach ($st as $q) {
        $out[$q['chave']] = $q;
    }
    return $out;
}

/** Pode pedir-se outra queixa? Não há nenhuma, a última falhou, ou já passou o intervalo entre repetições. */
function queixa_pode_pedir(?array $q): bool
{
    if ($q === null || $q['estado'] === 'erro') {
        return true;
    }
    $dias = max(1, (int)setting('queixas_repetir_dias', '30'));
    return $q['estado'] !== 'pendente' && strtotime($q['enviada_em'] ?: $q['created_at']) < time() - $dias * 86400;
}
