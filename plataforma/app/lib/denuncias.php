<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v2.0 — denúncias por email
 *
 * Os clientes reencaminham o spam COMO ANEXO para uma caixa própria
 * (ex.: spam@3rhost.pt). A plataforma lê essa caixa por POP3 (de 5 em 5
 * minutos, pela tarefa cron do servidor), abre a mensagem anexada e encontra,
 * nos cabeçalhos «Received», o IP que a entregou aos nossos servidores.
 * Cada denúncia fica pendente até ser decidida no backoffice.
 */

const DEN_INTERVALO   = 300;            // segundos entre leituras automáticas
const DEN_MAX_MSGS    = 30;             // mensagens por leitura
const DEN_MAX_TAMANHO = 5 * 1024 * 1024;
const DEN_RESPOSTAS_DIA = 20;           // respostas automáticas no total, a cada 24 horas

// ------------------------------------------------------------------ POP3

/** Lê uma linha inteira (fgets devolve pedaços de linhas longas: junta-os até ao fim da linha). */
function pop3_linha($s)
{
    $l = fgets($s, 8192);
    if ($l === false) {
        return false;
    }
    while (substr($l, -1) !== "\n") {
        $mais = fgets($s, 8192);
        if ($mais === false) {
            break;
        }
        $l .= $mais;
        if (strlen($l) > DEN_MAX_TAMANHO + 65536) {
            throw new RuntimeException('Mensagem demasiado grande.');
        }
    }
    return $l;
}

function pop3_ler($s, bool $multi): string
{
    $l = pop3_linha($s);
    if ($l === false) {
        throw new RuntimeException('O servidor POP3 não respondeu.');
    }
    if (strncmp($l, '+OK', 3) !== 0) {
        throw new RuntimeException('POP3: ' . trim($l));
    }
    if (!$multi) {
        return $l;
    }
    $dados = '';
    while (($l = pop3_linha($s)) !== false) {
        if ($l === ".\r\n" || $l === ".\n") {
            return $dados;
        }
        if (isset($l[0]) && $l[0] === '.') {
            $l = substr($l, 1); // «dot-stuffing»
        }
        $dados .= $l;
        if (strlen($dados) > DEN_MAX_TAMANHO + 65536) {
            throw new RuntimeException('Mensagem demasiado grande.');
        }
    }
    throw new RuntimeException('A ligação POP3 terminou a meio de uma mensagem.');
}

function pop3_cmd($s, string $cmd, bool $multi = false): string
{
    fwrite($s, $cmd . "\r\n");
    return pop3_ler($s, $multi);
}

/** Liga e autentica. Devolve o recurso da ligação. */
function pop3_ligar()
{
    $host = setting('den_host');
    $port = (int)setting('den_port', '995');
    $seg  = setting('den_seguranca', 'ssl');
    if ($host === '' || setting('den_user') === '') {
        throw new RuntimeException('Configure o servidor e o utilizador da caixa de denúncias.');
    }
    if ($seg !== 'ssl' && $seg !== 'tls' && !servidor_local($host)) {
        throw new RuntimeException('Autenticação POP3 sem TLS recusada: a palavra-passe passaria em claro pela rede. Escolha SSL/TLS ou STARTTLS.');
    }
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client(($seg === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        throw new RuntimeException("Sem ligação a {$host}:{$port} ({$errstr}).");
    }
    stream_set_timeout($s, 30);
    pop3_ler($s, false);
    if ($seg === 'tls') {
        pop3_cmd($s, 'STLS');
        if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('Falhou a negociação TLS com o servidor POP3.');
        }
    }
    pop3_cmd($s, 'USER ' . setting('den_user'));
    try {
        pop3_cmd($s, 'PASS ' . setting('den_pass'));
    } catch (RuntimeException $e) {
        throw new RuntimeException('Autenticação POP3 recusada: verifique o utilizador e a palavra-passe.');
    }
    return $s;
}

// ------------------------------------------------------------------ MIME

/** Separa cabeçalhos (desdobrados, nomes em minúsculas, pela ordem) e corpo. */
function mime_partir(string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $pos = strpos($raw, "\n\n");
    $cab = $pos === false ? $raw : substr($raw, 0, $pos);
    $corpo = $pos === false ? '' : substr($raw, $pos + 2);
    $h = [];
    $ultimo = null;
    foreach (explode("\n", $cab) as $l) {
        if ($l !== '' && ($l[0] === ' ' || $l[0] === "\t") && $ultimo !== null) {
            $h[$ultimo[0]][$ultimo[1]] .= ' ' . trim($l);
            continue;
        }
        if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $l, $m)) {
            $n = strtolower($m[1]);
            $h[$n][] = $m[2];
            $ultimo = [$n, count($h[$n]) - 1];
        }
    }
    return [$h, $corpo];
}

function mime_cab(array $h, string $nome): string
{
    return (string)($h[$nome][0] ?? '');
}

function mime_param(string $valor, string $param): string
{
    if (preg_match('/' . preg_quote($param, '/') . '\*?=\s*"([^"]*)"/i', $valor, $m) || preg_match('/' . preg_quote($param, '/') . '\*?=\s*([^;\s]+)/i', $valor, $m)) {
        return $m[1];
    }
    return '';
}

function mime_decodificar(string $corpo, string $cte): string
{
    $cte = strtolower(trim($cte));
    if ($cte === 'base64') {
        return (string)base64_decode(preg_replace('/\s+/', '', $corpo));
    }
    if ($cte === 'quoted-printable') {
        return quoted_printable_decode($corpo);
    }
    return $corpo;
}

/** Texto de um cabeçalho codificado (=?UTF-8?B?...?=) para UTF-8. */
function mime_texto(string $v): string
{
    if (function_exists('iconv_mime_decode')) {
        $d = @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($d !== false) {
            return $d;
        }
    }
    return $v;
}

/** Mensagens anexadas (message/rfc822, .eml, text/rfc822-headers), procuradas recursivamente. */
function mime_mensagens_anexadas(string $raw, int $nivel = 0): array
{
    if ($nivel > 5) {
        return [];
    }
    [$h, $corpo] = mime_partir($raw);
    $ct = strtolower(mime_cab($h, 'content-type'));
    $limite = mime_param(mime_cab($h, 'content-type'), 'boundary');
    if (strpos($ct, 'multipart/') !== 0 || $limite === '') {
        return [];
    }
    $out = [];
    foreach (preg_split('/^--' . preg_quote($limite, '/') . '(?:--)?[ \t]*$/m', $corpo) as $parte) {
        $parte = ltrim($parte, "\n");
        if (trim($parte) === '') {
            continue;
        }
        [$ph, $pc] = mime_partir($parte);
        $pct  = strtolower(mime_cab($ph, 'content-type'));
        $nome = strtolower(mime_param(mime_cab($ph, 'content-disposition'), 'filename') ?: mime_param(mime_cab($ph, 'content-type'), 'name'));
        $dec  = mime_decodificar($pc, mime_cab($ph, 'content-transfer-encoding'));
        if (strpos($pct, 'message/rfc822') === 0 || strpos($pct, 'text/rfc822-headers') === 0
            || (substr($nome, -4) === '.eml' && stripos($dec, "\nreceived:") !== false)) {
            $out[] = $dec;
        } elseif (strpos($pct, 'multipart/') === 0) {
            $out = array_merge($out, mime_mensagens_anexadas($parte, $nivel + 1));
        }
    }
    return $out;
}

// ------------------------------------------------------------------ IP de origem

/** O nome corresponde a algum dos padrões dos nossos servidores (ex.: *.3rhost.pt)? */
function den_nosso_servidor(string $host): bool
{
    return nome_servidor_proprio($host);
}

/**
 * IP de quem ligou, num cabeçalho Received escrito por um servidor nosso.
 * Formatos: Postfix «from HELO (RDNS [IP])», Exim «from RDNS ([IP]:porta helo=HELO)» ou «from [IP] (helo=HELO)».
 * O HELO é escolhido por quem envia (pode trazer «[8.8.8.8]»): retira-se «helo=…» e usa-se o ÚLTIMO
 * endereço entre parênteses retos da parte «from», que é sempre o escrito pelo nosso servidor.
 * Devolve ['ip' => …, 'v6' => bool], ou null se não houver IP.
 */
function den_ip_do_received(string $rec): ?array
{
    $de = preg_split('/\bby\s/i', preg_replace('/\s+/', ' ', $rec), 2)[0];
    $de = preg_replace('/\bhelo=(\[[^\]]*\]|[^\s)]*)/i', '', $de);
    if (!preg_match_all('/\[(?:IPv6:)?([0-9A-Fa-f:.]+)\](?::\d+)?/', $de, $m)) {
        return null;
    }
    for ($i = count($m[1]) - 1; $i >= 0; $i--) {
        $ip = $m[1][$i];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return ['ip' => $ip, 'v6' => false];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            if (preg_match('/^::ffff:((?:\d{1,3}\.){3}\d{1,3})$/i', $ip, $x)) {
                return ['ip' => $x[1], 'v6' => false];
            }
            return ['ip' => strtolower($ip), 'v6' => true];
        }
    }
    return null;
}

/**
 * IP que entregou a mensagem aos nossos servidores: o «from» do primeiro
 * cabeçalho Received (de cima para baixo) acrescentado por um servidor nosso,
 * ignorando saltos internos (IPs reservados ou protegidos).
 * Um Received nosso com «from» mas sem IP reconhecível termina a procura (devolve 'erro'):
 * descer mais na cadeia seria confiar em cabeçalhos escritos por quem enviou o spam.
 * Devolve ['ip', 'v6', 'por', 'linha'], ['erro' => texto] ou null (nenhum Received nosso).
 */
function den_ip_origem(array $h): ?array
{
    $db = db();
    foreach ((array)($h['received'] ?? []) as $rec) {
        if (!preg_match('/\bby\s+([A-Za-z0-9._-]+)/i', $rec, $by) || !den_nosso_servidor($by[1])) {
            continue;
        }
        $x = den_ip_do_received($rec);
        if ($x === null) {
            // Entrega local (LMTP, pipe, …) ou sem «from»: não diz de onde veio, passa ao seguinte
            if (!preg_match('/^\s*from\s/i', $rec) || preg_match('/\bwith\s+(LMTPS?A?|local|pipe|smtp-local)\b/i', $rec)) {
                continue;
            }
            return ['erro' => 'O cabeçalho Received do nosso servidor ' . strtolower($by[1]) . ' não tem um IP reconhecível: '
                . mb_substr(trim(preg_replace('/\s+/', ' ', $rec)), 0, 200)];
        }
        if (!$x['v6']) {
            $r = ip_parse($x['ip']);
            if (!$r || ip_reserved_match($r) || find_protected_containing($db, $r, true)) {
                continue; // salto interno: continua no cabeçalho seguinte
            }
        } elseif (preg_match('/^(::1$|fe80:|fc|fd)/i', $x['ip'])) {
            continue; // IPv6 local ou privado: salto interno
        }
        return ['ip' => $x['ip'], 'v6' => $x['v6'], 'por' => strtolower($by[1]), 'linha' => mb_substr(trim($rec), 0, 300)];
    }
    return null;
}

/**
 * A denúncia foi enviada com autenticação (ou localmente) através dos nossos servidores?
 * O «From» de uma mensagem pode ser falsificado; os cabeçalhos Received acrescentados
 * pelos nossos servidores (os de cima) não. Percorre-os de cima para baixo:
 *   - «with esmtpa / esmtpsa / asmtp / local» num servidor nosso → enviada por um cliente autenticado;
 *   - salto vindo de um IP nosso (reservado, protegido ou servidor próprio) → continua;
 *   - salto vindo de outro IP → veio de fora, sem autenticação nos nossos servidores.
 */
function den_remetente_autenticado(array $h): bool
{
    $db = db();
    $vistoNosso = false;
    foreach ((array)($h['received'] ?? []) as $rec) {
        $nosso = preg_match('/\bby\s+([A-Za-z0-9._-]+)/i', $rec, $by) && den_nosso_servidor($by[1]);
        if (!$nosso) {
            if ($vistoNosso) {
                return false; // a cadeia dos nossos servidores terminou sem autenticação
            }
            continue; // cabeçalhos locais acima (ex.: entrega na caixa)
        }
        $vistoNosso = true;
        // O protocolo só conta no troço «by <servidor> [(…)] with <protocolo>»: sem os comentários entre
        // parênteses nem os endereços <…>, um envelope-from «"with local"@…» não engana a verificação
        $semComent = preg_replace(['/<[^>]*>/', '/"[^"]*"/'], ' ', $rec);
        if (preg_match('/\bby\s+\S+\s+(?:\([^)]*\)\s*)*with\s+(\S+)/i', $semComent, $pm)
            && preg_match('/^(?:e?smtps?a|utf8smtps?a|asmtp|local)$/i', rtrim($pm[1], ';'))) {
            return true;
        }
        $x = den_ip_do_received($rec);
        if ($x === null) {
            continue; // sem IP (ex.: entrega local por LMTP)
        }
        if ($x['v6']) {
            if (preg_match('/^(::1$|fe80:|fc|fd)/i', $x['ip'])) {
                continue;
            }
            return false;
        }
        $r = ip_parse($x['ip']);
        if ($r && (ip_reserved_match($r) || find_protected_containing($db, $r, true) || ip_servidor_proprio($x['ip']))) {
            continue; // salto interno entre os nossos servidores
        }
        return false;
    }
    return false;
}

// ------------------------------------------------------------------ resposta automática

/**
 * Responde ao cliente quando a denúncia não pôde ser processada, a explicar como
 * reencaminhar como anexo. Para evitar respostas em cadeia ou a robôs:
 *   - não responde a mensagens automáticas, listas, avisos de entrega ou ao próprio remetente da plataforma;
 *   - no máximo uma resposta por remetente e DEN_RESPOSTAS_DIA no total, a cada 24 horas;
 *   - o texto é sempre fixo (não inclui o assunto nem nada escrito por quem enviou),
 *     para que a resposta não possa ser usada para enviar conteúdo a terceiros
 *     (o remetente «From» pode ser falsificado).
 * Devolve true se respondeu.
 */
function den_responder(string $reporter, string $assunto, array $h, string $tipo): bool
{
    if (setting('den_responder', '1') !== '1' || setting('smtp_host') === '' || !filter_var(setting('email_de'), FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    if (!filter_var($reporter, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $auto = strtolower(mime_cab($h, 'auto-submitted'));
    $prec = strtolower(mime_cab($h, 'precedence'));
    $local = strtolower(strstr($reporter, '@', true));
    if (($auto !== '' && $auto !== 'no') || in_array($prec, ['bulk', 'junk', 'list'], true)
        || mime_cab($h, 'list-id') !== '' || mime_cab($h, 'x-autoreply') !== '' || mime_cab($h, 'x-autorespond') !== ''
        || preg_match('/^(mailer-daemon|postmaster|no-?reply|do-?not-?reply|bounce[s]?)$/', $local)
        || in_array($reporter, [strtolower(setting('email_de')), strtolower(setting('den_user'))], true)) {
        return false;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM reports WHERE reporter = ? AND replied = 1 AND received_at >= ?');
    $st->execute([$reporter, date('Y-m-d H:i:s', strtotime('-1 day'))]);
    if ((int)$st->fetchColumn() > 0) {
        return false;
    }
    $st = db()->prepare('SELECT COUNT(*) FROM reports WHERE replied = 1 AND received_at >= ?');
    $st->execute([date('Y-m-d H:i:s', strtotime('-1 day'))]);
    if ((int)$st->fetchColumn() >= DEN_RESPOSTAS_DIA) {
        return false; // limite global atingido
    }

    $caixa = setting('den_user');
    if ($tipo === 'sem_anexo') {
        $texto = "Olá,\n\n"
            . "Recebemos uma denúncia enviada deste endereço, mas não a conseguimos processar: a mensagem foi reencaminhada da forma normal, "
            . "e assim perdem-se os cabeçalhos técnicos que indicam de onde veio o spam.\n\n"
            . "Por favor, volte a enviá-la para {$caixa} usando «Reencaminhar como anexo»:\n\n"
            . "  - Outlook clássico: selecionar a mensagem → Base → Mais → Reencaminhar como Anexo (ou Ctrl+Alt+F)\n"
            . "  - Novo Outlook / Outlook na web: abrir a mensagem → … → Reencaminhar → Reencaminhar como anexo\n"
            . "  - Gmail: selecionar a mensagem na lista → ⋮ → Reencaminhar como anexo\n"
            . "  - Roundcube (webmail): abrir a mensagem → Mais → Reencaminhar como anexo\n"
            . "  - Thunderbird: Mensagem → Reencaminhar como → Anexo\n\n"
            . "Obrigado pela ajuda a combater o spam.\n\n"
            . "Se não enviou nenhuma denúncia, ignore esta mensagem.\n\n"
            . "---\n"
            . "We could not process your report because the message was forwarded inline. "
            . "Please forward the spam to {$caixa} as an attachment (\"Forward as attachment\").";
        $titulo = 'Denúncia não processada: reencaminhe como anexo';
    } else {
        $texto = "Olá,\n\n"
            . "Recebemos uma denúncia enviada deste endereço, mas a mensagem anexada não foi recebida pelos nossos servidores de correio, "
            . "por isso não conseguimos identificar de onde veio.\n\n"
            . "Só é possível tratar spam que tenha chegado a uma caixa de correio alojada connosco. "
            . "Se a mensagem chegou a uma dessas caixas, reencaminhe-a como anexo a partir dessa caixa.\n\n"
            . "Obrigado.\n\n"
            . "Se não enviou nenhuma denúncia, ignore esta mensagem.\n\n"
            . "---\n"
            . "The attached message was not received by our mail servers, so we cannot identify its source.";
        $titulo = 'Denúncia não processada: mensagem não recebida pelos nossos servidores';
    }
    try {
        smtp_enviar([$reporter], $titulo, $texto . "\n\n--\n" . ($GLOBALS['CONFIG']['brand'] ?? 'DNSBL') . ' · ' . setting('zone') . "\nMensagem automática.");
        log_history('denuncia_respondida', $reporter, $titulo, 'sistema');
        return true;
    } catch (Throwable $e) {
        log_history('alerta_falhou', 'Resposta a denúncia', $e->getMessage(), 'sistema');
        return false;
    }
}

// ------------------------------------------------------------------ processamento

/** Analisa uma mensagem de denúncia e grava as denúncias encontradas. Devolve quantas. */
function den_tratar_mensagem(string $raw): int
{
    $db = db();
    [$h] = mime_partir($raw);
    $de = mime_texto(mime_cab($h, 'from'));
    $reporter = preg_match('/<([^>]+)>/', $de, $m) ? strtolower($m[1]) : strtolower(trim($de));
    $ins = $db->prepare('INSERT INTO reports (received_at, reporter, ip, ptr, spam_from, spam_subject, spam_date, status, detail, replied) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)');
    $marcar = $db->prepare('UPDATE reports SET replied = 1, detail = detail || ? WHERE id = ?');
    $assuntoDen = mb_substr(mime_texto(mime_cab($h, 'subject')), 0, 200);

    $permitidos = array_filter(preg_split('/[\s,;]+/', strtolower(setting('den_remetentes'))));
    if ($permitidos) {
        $dom = substr(strrchr($reporter, '@') ?: '', 1);
        $ok = false;
        foreach ($permitidos as $p) {
            if ($reporter === $p || $dom === ltrim($p, '@') || fnmatch(ltrim($p, '@'), $dom)) {
                $ok = true;
            }
        }
        if (!$ok) {
            $ins->execute([now(), $reporter, '', '', '', mb_substr(mime_texto(mime_cab($h, 'subject')), 0, 200), '', 'erro', 'Remetente não autorizado a denunciar.']);
            return 0;
        }
        // O «From» pode ser falsificado: exige que a denúncia tenha sido enviada com autenticação pelos nossos servidores
        if (!den_remetente_autenticado($h)) {
            $ins->execute([now(), $reporter, '', '', '', mb_substr(mime_texto(mime_cab($h, 'subject')), 0, 200), '', 'erro',
                'Remetente da lista de autorizados, mas a denúncia não foi enviada com autenticação pelos nossos servidores (o remetente pode ser falsificado).']);
            return 0;
        }
    }

    $anexadas = mime_mensagens_anexadas($raw);
    if (!$anexadas) {
        $ins->execute([now(), $reporter, '', '', '', $assuntoDen, '', 'erro',
            'Sem mensagem anexada: o spam tem de ser reencaminhado como anexo (os cabeçalhos perdem-se no reencaminhamento normal).']);
        $id = (int)$db->lastInsertId();
        if (den_responder($reporter, $assuntoDen, $h, 'sem_anexo')) {
            $marcar->execute([' Foi enviada ao cliente uma resposta com as instruções.', $id]);
        }
        return 0;
    }

    $n = 0;
    $comEmail = []; // denúncias que guardam o email recebido (prova para as queixas ao abuse)
    foreach (array_slice($anexadas, 0, 10) as $sub) {
        [$sh] = mime_partir($sub);
        $assunto = mb_substr(mime_texto(mime_cab($sh, 'subject')), 0, 200);
        $remet   = mb_substr(mime_texto(mime_cab($sh, 'from')), 0, 200);
        $data    = mb_substr(mime_cab($sh, 'date'), 0, 60);
        $orig    = den_ip_origem($sh);
        if ($orig && isset($orig['erro'])) {
            $ins->execute([now(), $reporter, '', '', $remet, $assunto, $data, 'erro', $orig['erro'] . ' A denúncia não foi processada.']);
            continue;
        }
        if ($orig && $orig['v6']) {
            $ins->execute([now(), $reporter, $orig['ip'], '', $remet, $assunto, $data, 'erro',
                "Entregue por IPv6 ({$orig['ip']}), recebido por {$orig['por']}: a lista só bloqueia IPv4."]);
            continue;
        }
        if (!$orig) {
            $ins->execute([now(), $reporter, '', '', $remet, $assunto, $data, 'erro',
                'Não foi encontrado nenhum cabeçalho Received dos nossos servidores (' . setting('den_servidores') . ').']);
            $id = (int)$db->lastInsertId();
            if (den_responder($reporter, $assuntoDen, $h, 'outro_servidor')) {
                $marcar->execute([' Foi enviada ao cliente uma resposta a explicar.', $id]);
            }
            continue;
        }
        $ip = $orig['ip'];
        $r  = ip_parse($ip);
        $ptr = PHP_SAPI === 'cli' ? (string)(ip_ptr($ip) ?? '') : '';
        $msgid = mb_substr(trim(mime_cab($sh, 'message-id'), " <>\t"), 0, 250);
        $dominio = den_dominio_responsavel($sh);
        if ($msgid !== '') {
            // A mesma mensagem já denunciada (reencaminhada duas vezes): não conta outra vez
            $st = $db->prepare('SELECT 1 FROM reports WHERE msgid = ? AND ip = ? LIMIT 1');
            $st->execute([$msgid, $ip]);
            if ($st->fetchColumn()) {
                $ins->execute([now(), $reporter, $ip, $ptr, $remet, $assunto, $data, 'repetida', 'A mesma mensagem (Message-ID) já tinha sido denunciada.']);
                $comEmail[] = (int)$db->lastInsertId();
                $db->prepare('UPDATE reports SET msgid = ?, dominio = ? WHERE id = ?')->execute([$msgid, $dominio, end($comEmail)]);
                continue;
            }
        }
        if ($proprio = ip_servidor_proprio($ip)) {
            [$estado, $det] = ['proprio', "Servidor próprio ({$proprio}): nunca bloqueado. Recebido por {$orig['por']}."];
        } elseif ($pv = fornecedor_que_contem($db, $r)) {
            [$estado, $det] = ['fornecedor', "Enviado por {$pv['name']} (fornecedor protegido): não pode ser bloqueado por IP. Recebido por {$orig['por']}."];
        } elseif ($c = find_covering_active($db, $r)) {
            [$estado, $det] = ['ja_bloqueado', "Já bloqueado pela entrada {$c['cidr']}. Recebido por {$orig['por']}."];
        } else {
            [$estado, $det] = ['pendente', "Recebido por {$orig['por']}."];
        }
        if ($estado === 'pendente' && $ptr !== '' && ($pv = ptr_provider($ptr)) && ptr_confirmado($ip, $ptr)) {
            $det .= " Nome reverso de {$pv} confirmado ({$ptr}): provável serviço legítimo abusado.";
        }
        $ins->execute([now(), $reporter, $ip, $ptr, $remet, $assunto, $data, $estado, $det]);
        $comEmail[] = (int)$db->lastInsertId();
        $db->prepare('UPDATE reports SET msgid = ?, dominio = ? WHERE id = ?')->execute([$msgid, $dominio, end($comEmail)]);
        $n++;
    }
    if ($comEmail && ($f = den_guardar_email($raw)) !== '') {
        $up = $db->prepare('UPDATE reports SET eml = ? WHERE id = ?');
        foreach ($comEmail as $rid) {
            $up->execute([$f, $rid]);
        }
        // Fornecedores protegidos: queixa automática, se estiver ligada
        if (setting('queixas_ativas') === '1' && setting('queixas_auto_fornecedores') === '1') {
            foreach ($comEmail as $rid) {
                $st = $db->prepare("SELECT * FROM reports WHERE id = ? AND status = 'fornecedor'");
                $st->execute([$rid]);
                if ($rep = $st->fetch()) {
                    queixa_pedir($rep, 'fornecedor', 'sistema');
                }
            }
        }
    }
    return $n;
}

/** Pasta dos emails de denúncia guardados (data/denuncias/AAAA-MM). */
const DEN_EMAILS_DIAS = 180; // os emails guardados são apagados ao fim de 180 dias

/** Guarda o email da denúncia tal como chegou (comprimido). Devolve o caminho relativo a data/, ou ''. */
function den_guardar_email(string $raw): string
{
    $rel = 'denuncias/' . date('Y-m') . '/' . sha1($raw) . '.eml.gz';
    $f = APP_ROOT . '/data/' . $rel;
    if (!is_file($f)) {
        if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0750, true)) {
            return '';
        }
        if (@file_put_contents($f . '.tmp', gzencode($raw, 6)) === false || !@rename($f . '.tmp', $f)) {
            @unlink($f . '.tmp');
            return '';
        }
    }
    return $rel;
}

/** Lê um email de denúncia guardado, ou null se já não existir. */
function den_ler_email(string $rel): ?string
{
    if ($rel === '' || !preg_match('#^denuncias/\d{4}-\d{2}/[0-9a-f]{40}\.eml\.gz$#', $rel)) {
        return null;
    }
    $f = APP_ROOT . '/data/' . $rel;
    $c = is_file($f) ? @file_get_contents($f) : false;
    $d = $c !== false ? @gzdecode($c) : false;
    return $d === false ? null : $d;
}

/** Apaga os emails de denúncia com mais de DEN_EMAILS_DIAS dias (tarefa cron). */
function den_emails_limpar(): int
{
    $n = 0;
    $limite = time() - DEN_EMAILS_DIAS * 86400;
    foreach (glob(APP_ROOT . '/data/denuncias/*/*.eml.gz') ?: [] as $f) {
        if (filemtime($f) < $limite && @unlink($f)) {
            $n++;
        }
    }
    foreach (glob(APP_ROOT . '/data/denuncias/*', GLOB_ONLYDIR) ?: [] as $d) {
        @rmdir($d);
    }
    if ($n) {
        db()->prepare("UPDATE reports SET eml = '' WHERE eml <> '' AND received_at < ?")->execute([date('Y-m-d H:i:s', $limite)]);
    }
    return $n;
}

/**
 * Lê a caixa de denúncias. Sem $forcar, respeita o intervalo de 5 minutos.
 * Um bloqueio próprio impede que «Ler a caixa» e a tarefa cron tratem as mesmas mensagens ao mesmo tempo.
 */
function den_processar(bool $forcar = false): array
{
    if (setting('den_ativa') !== '1') {
        return ['lidas' => 0, 'denuncias' => 0, 'erro' => ''];
    }
    $lock = @fopen(APP_ROOT . '/data/.denuncias.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['lidas' => 0, 'denuncias' => 0, 'erro' => $forcar ? 'A caixa já está a ser lida. Aguarde um minuto e recarregue a página.' : ''];
    }
    try {
        settings_all(true); // a leitura anterior pode ter acabado agora: usa os identificadores que ela gravou
        return den_processar_caixa($forcar);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function den_processar_caixa(bool $forcar): array
{
    $res = ['lidas' => 0, 'denuncias' => 0, 'erro' => ''];
    if (setting('den_ativa') !== '1') {
        return $res;
    }
    if (!$forcar && setting('den_em') !== '' && strtotime(setting('den_em')) > time() - DEN_INTERVALO) {
        return $res;
    }
    setting_set('den_em', now());
    $vistos = json_decode(setting('den_uidls'), true) ?: [];
    $falhas = json_decode(setting('den_falhas'), true) ?: []; // tentativas por mensagem que não chegaram ao fim
    $gravar = function () use (&$vistos, &$falhas): void {
        setting_set('den_uidls', json_encode(array_values(array_slice($vistos, -5000))));
        setting_set('den_falhas', json_encode($falhas));
    };
    try {
        $s = pop3_ligar();
        try {
            $uid = [];
            foreach (explode("\n", trim(pop3_cmd($s, 'UIDL', true))) as $l) {
                if (preg_match('/^(\d+)\s+(\S+)/', trim($l), $m)) {
                    $uid[(int)$m[1]] = $m[2];
                }
            }
            $tam = [];
            foreach (explode("\n", trim(pop3_cmd($s, 'LIST', true))) as $l) {
                if (preg_match('/^(\d+)\s+(\d+)/', trim($l), $m)) {
                    $tam[(int)$m[1]] = (int)$m[2];
                }
            }
            $novas = 0;
            foreach ($tam as $num => $bytes) {
                $u = $uid[$num] ?? '';
                if ($u !== '' && in_array($u, $vistos, true)) {
                    if (setting('den_apagar') === '1') {
                        pop3_cmd($s, 'DELE ' . $num);
                    }
                    continue; // já lida: não conta para o limite por leitura
                }
                if (++$novas > DEN_MAX_MSGS) {
                    break; // as restantes ficam para a próxima leitura
                }
                if ($u !== '' && (int)($falhas[$u] ?? 0) >= 3) {
                    // Esta mensagem falhou 3 vezes seguidas: fica marcada como vista para não bloquear as outras
                    db()->prepare("INSERT INTO reports (received_at, status, detail) VALUES (?, 'erro', ?)")
                        ->execute([now(), 'Mensagem ignorada depois de 3 tentativas falhadas de leitura (identificador ' . mb_substr($u, 0, 60) . ').']);
                    $vistos[] = $u;
                    unset($falhas[$u]);
                    $gravar();
                    continue;
                }
                if ($u !== '') {
                    $falhas[$u] = (int)($falhas[$u] ?? 0) + 1;
                    $gravar();
                }
                if ($bytes > DEN_MAX_TAMANHO) {
                    db()->prepare("INSERT INTO reports (received_at, status, detail) VALUES (?, 'erro', ?)")
                        ->execute([now(), 'Mensagem com ' . fmt_bytes($bytes) . ' ignorada (máximo ' . fmt_bytes(DEN_MAX_TAMANHO) . ').']);
                } else {
                    $res['denuncias'] += den_tratar_mensagem(pop3_cmd($s, 'RETR ' . $num, true));
                }
                $res['lidas']++;
                if ($u !== '') {
                    // Gravado logo a seguir a cada mensagem: uma falha mais à frente não a volta a tratar
                    $vistos[] = $u;
                    unset($falhas[$u]);
                    $gravar();
                }
                if (setting('den_apagar') === '1') {
                    pop3_cmd($s, 'DELE ' . $num);
                }
            }
            pop3_cmd($s, 'QUIT');
        } finally {
            fclose($s);
        }
        // Guarda só os identificadores das mensagens que ainda estão na caixa
        // (com «Apagar» desligado, uma caixa grande nunca volta a ser lida em duplicado)
        $naCaixa = array_flip(array_values($uid));
        $vistos  = $uid ? array_values(array_filter($vistos, fn ($x) => isset($naCaixa[$x]))) : array_slice($vistos, -1000);
        $falhas  = array_filter($falhas, fn ($k) => isset($naCaixa[$k]), ARRAY_FILTER_USE_KEY);
        $gravar();
        setting_set('den_erro', '');
    } catch (Throwable $e) {
        $res['erro'] = $e->getMessage();
        if (setting('den_erro') !== $e->getMessage()) {
            log_history('denuncias_erro', 'caixa de denúncias', $e->getMessage(), 'sistema');
        }
        setting_set('den_erro', $e->getMessage());
    }
    if ($res['lidas']) {
        log_history('denuncias_lidas', 'caixa de denúncias', "{$res['lidas']} mensagens, {$res['denuncias']} denúncias", 'sistema');
    }
    return $res;
}

/**
 * Domínio responsável pela mensagem de spam: o d= da assinatura DKIM (se houver), senão o domínio do From.
 * Serve para contar abusos repetidos da mesma conta ou domínio, mesmo quando o IP é de um fornecedor protegido.
 */
function den_dominio_responsavel(array $h): string
{
    $dkim = mime_cab($h, 'dkim-signature');
    if ($dkim !== '' && preg_match('/(?:^|;)\s*d=([A-Za-z0-9.-]+)/', $dkim, $m)) {
        return strtolower($m[1]);
    }
    $de = mime_texto(mime_cab($h, 'from'));
    if (preg_match('/@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/', $de, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

/** Preenche o nome reverso das denúncias pendentes e dos pedidos de remoção que ainda não o têm (tarefa cron). */
function den_ptr_preencher(int $max = 20): int
{
    $db = db();
    $n = 0;
    $limite = microtime(true) + 20;
    foreach ($db->query("SELECT DISTINCT ip FROM reports WHERE status = 'pendente' AND ptr = '' AND ip <> '' LIMIT {$max}")->fetchAll(PDO::FETCH_COLUMN) as $ip) {
        if (microtime(true) > $limite) {
            break;
        }
        $ptr = (string)(ip_ptr((string)$ip) ?? '');
        $db->prepare("UPDATE reports SET ptr = ? WHERE ip = ? AND status = 'pendente' AND ptr = ''")->execute([$ptr !== '' ? $ptr : '-', $ip]);
        $n++;
    }
    foreach ($db->query("SELECT DISTINCT ip FROM removal_requests WHERE ptr = '' LIMIT {$max}")->fetchAll(PDO::FETCH_COLUMN) as $ip) {
        if (microtime(true) > $limite) {
            break;
        }
        $ptr = (string)(ip_ptr((string)$ip) ?? '');
        $db->prepare("UPDATE removal_requests SET ptr = ? WHERE ip = ? AND ptr = ''")->execute([$ptr !== '' ? $ptr : '-', $ip]);
        $n++;
    }
    return $n;
}

function den_pendentes(): int
{
    return (int)db()->query("SELECT COUNT(DISTINCT ip) FROM reports WHERE status = 'pendente'")->fetchColumn();
}
