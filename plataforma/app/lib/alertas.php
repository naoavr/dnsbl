<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.8 — alertas por email (SMTP)
 *
 * Verificados pela tarefa cron (bin/dnsbl-cron.php, de minuto a minuto), fora do bloqueio das
 * outras tarefas e nunca durante um pedido web: um servidor SMTP lento não atrasa nada.
 * Depois de uma falha de envio, os alertas ficam em pausa 15 minutos (só a primeira falha vai para
 * o Histórico). Cada situação gera um só email quando começa (e outro quando termina, se fizer sentido):
 *   - servidor DNS sem serviço / recuperado
 *   - certificado SSL a 14, 7, 3 e 1 dias do fim (e expirado)
 *   - erro na geração da zona / resolvido
 *   - nova versão no GitHub
 *   - cópia de segurança diária falhada
 *   - denúncias e pedidos de remoção novos (resumo, no máximo um email por hora)
 */

const SMTP_PRAZO        = 25;   // segundos, no total, para enviar um email
const ALERTAS_PAUSA     = 900;  // depois de uma falha, não tenta enviar durante 15 minutos

/** O servidor de email recusou o destinatário ou a mensagem (código = resposta SMTP); a ligação e a autenticação estão bem. */
class SmtpRecusado extends RuntimeException
{
}

function alertas_destinatarios(): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', setting('alertas_para')) as $e) {
        $e = trim($e);
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) {
            $out[] = $e;
        }
    }
    return array_values(array_unique($out));
}

function alertas_configurados(): bool
{
    return setting('smtp_host') !== '' && filter_var(setting('email_de'), FILTER_VALIDATE_EMAIL) && alertas_destinatarios();
}

/**
 * Envia uma mensagem de texto por SMTP. Lança exceção com a resposta do servidor em caso de erro.
 * $opc: 'anexos' => [['nome' => …, 'dados' => email completo]] (anexados como message/rfc822),
 *       'auto' => false para não marcar como Auto-Submitted (queixas ao abuse).
 */
function smtp_enviar(array $para, string $assunto, string $texto, array $opc = []): void
{
    $host = setting('smtp_host');
    $port = (int)setting('smtp_port', '587');
    $seg  = setting('smtp_seguranca', 'tls');
    $user = setting('smtp_user');
    $pass = setting('smtp_pass');
    $de   = setting('email_de');
    foreach (array_merge([$de], $para) as $e) {
        if (!filter_var($e, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $e)) {
            throw new RuntimeException("Endereço inválido: {$e}");
        }
    }

    if ($seg !== 'ssl' && $seg !== 'tls' && $user !== '' && !servidor_local($host)) {
        throw new RuntimeException('Autenticação SMTP sem TLS recusada: a palavra-passe passaria em claro pela rede. Escolha SSL/TLS ou STARTTLS.');
    }
    $limite = microtime(true) + SMTP_PRAZO; // prazo total: um servidor que responde aos bocadinhos não prende a tarefa
    $resta = function () use ($limite, $host): float {
        $r = $limite - microtime(true);
        if ($r <= 0) {
            throw new RuntimeException("O servidor SMTP {$host} não respondeu a tempo (mais de " . SMTP_PRAZO . ' segundos).');
        }
        return $r;
    };
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client(($seg === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        throw new RuntimeException("Sem ligação a {$host}:{$port} ({$errstr}).");
    }

    // Leitura com prazo real: um servidor que manda um byte de cada vez não consegue esticar o tempo
    $buf = '';
    $linha = function () use ($s, $resta, &$buf): ?string {
        // Sem bloqueio durante a leitura (com TLS, o stream_select não vê os dados já decifrados em memória)
        stream_set_blocking($s, false);
        try {
            while (($p = strpos($buf, "\n")) === false) {
                if (strlen($buf) > 65536) {
                    throw new RuntimeException('Resposta SMTP demasiado longa.');
                }
                $d = fread($s, 8192);
                if ($d !== false && $d !== '') {
                    $buf .= $d;
                    continue;
                }
                if (feof($s)) {
                    return $buf === '' ? null : $buf;
                }
                $t = $resta(); // lança a exceção quando o prazo acaba
                $r = [$s];
                $w = $e = null;
                @stream_select($r, $w, $e, 0, (int)(min($t, 1.0) * 1e6));
            }
        } finally {
            stream_set_blocking($s, true);
        }
        $l = substr($buf, 0, $p + 1);
        $buf = (string)substr($buf, $p + 1);
        return $l;
    };
    $ler = function () use ($linha): string {
        $r = '';
        while (($l = $linha()) !== null) {
            $r .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') {
                break;
            }
        }
        return $r;
    };
    $cmd = function (?string $c, array $ok, string $mostrar = '', bool $recusavel = false) use ($s, $ler, $resta): string {
        if ($c !== null) {
            $resta();
            fwrite($s, $c . "\r\n");
        }
        $r = $ler();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) {
            $erro = 'O servidor SMTP recusou ' . ($mostrar !== '' ? $mostrar : ($c ?? 'a ligação')) . ': ' . trim($r ?: 'sem resposta');
            $cod  = (int)substr($r, 0, 3);
            // 421: o servidor vai fechar a ligação (não é uma recusa deste destinatário)
            throw $recusavel && $cod >= 400 && $cod !== 421 ? new SmtpRecusado($erro, $cod) : new RuntimeException($erro);
        }
        return $r;
    };

    try {
        $cmd(null, [220]);
        $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string)gethostname()) ?: 'dnsbl');
        $cap = $cmd($ehlo, [250]);
        if ($seg === 'tls') {
            if (stripos($cap, 'STARTTLS') === false) {
                throw new RuntimeException('O servidor SMTP não oferece STARTTLS. Escolha outra segurança ou porta.');
            }
            $cmd('STARTTLS', [220]);
            $t = $resta();
            stream_set_timeout($s, (int)ceil($t));
            if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Falhou a negociação TLS (certificado do servidor SMTP inválido?).');
            }
            $cap = $cmd($ehlo, [250]);
        }
        if ($user !== '') {
            // AUTH LOGIN, ou AUTH PLAIN quando o servidor só anuncia esse
            $auth = preg_match('/^250[ -]AUTH[ =](.*)$/mi', $cap, $am) ? strtoupper($am[1]) : 'LOGIN';
            if (strpos($auth, 'LOGIN') === false && strpos($auth, 'PLAIN') !== false) {
                $cmd('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), [235], 'a autenticação');
            } else {
                $cmd('AUTH LOGIN', [334]);
                $cmd(base64_encode($user), [334], 'o utilizador');
                $cmd(base64_encode($pass), [235], 'a autenticação');
            }
        }
        $cmd('MAIL FROM:<' . $de . '>', [250]);
        foreach ($para as $p) {
            $cmd('RCPT TO:<' . $p . '>', [250, 251], '', true);
        }
        $cmd('DATA', [354], '', true);
        $dominio = substr(strrchr($de, '@'), 1);
        $cab = 'From: DNSBL <' . $de . ">\r\n"
             . 'To: ' . implode(', ', $para) . "\r\n"
             . 'Subject: ' . mb_encode_mimeheader($assunto, 'UTF-8', 'B', "\r\n") . "\r\n"
             . 'Date: ' . date('r') . "\r\n"
             . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dominio . ">\r\n"
             . "MIME-Version: 1.0\r\n"
             . (($opc['auto'] ?? true) ? "Auto-Submitted: auto-generated\r\n" : '');
        $textoParte = "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: base64\r\n\r\n"
             . chunk_split(base64_encode($texto), 76, "\r\n");
        if (empty($opc['anexos'])) {
            $msg = $cab . $textoParte;
        } else {
            $fronteira = '=_dnsbl_' . bin2hex(random_bytes(12));
            $msg = $cab . "Content-Type: multipart/mixed; boundary=\"{$fronteira}\"\r\n\r\n"
                 . "This is a multi-part message in MIME format.\r\n"
                 . "--{$fronteira}\r\n" . $textoParte;
            foreach ($opc['anexos'] as $an) {
                $nome  = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($an['nome'] ?? 'mensagem.eml'));
                $dados = preg_replace('/\r?\n/', "\r\n", (string)$an['dados']);
                $longa = (bool)preg_match('/[^\r\n]{999,}/', $dados);
                $msg .= "--{$fronteira}\r\n";
                if (!$longa) {
                    // message/rfc822 tal como recebido (os sistemas de abuse leem-no diretamente)
                    $msg .= "Content-Type: message/rfc822; name=\"{$nome}\"\r\n"
                          . "Content-Disposition: attachment; filename=\"{$nome}\"\r\n\r\n"
                          . rtrim($dados, "\r\n") . "\r\n";
                } else {
                    // Linhas acima do limite do SMTP (998): vai codificado, sem alterar o conteúdo
                    $msg .= "Content-Type: application/octet-stream; name=\"{$nome}\"\r\n"
                          . "Content-Transfer-Encoding: base64\r\n"
                          . "Content-Disposition: attachment; filename=\"{$nome}\"\r\n\r\n"
                          . chunk_split(base64_encode((string)$an['dados']), 76, "\r\n");
                }
            }
            $msg .= "--{$fronteira}--\r\n";
        }
        // «Dot-stuffing» (RFC 5321): uma linha que comece por «.» leva outro ponto
        $msg = preg_replace('/(^|\r\n)\./', '$1..', $msg);
        $resta();
        fwrite($s, $msg . ".\r\n");
        $cmd(null, [250], 'a mensagem', true);
        @fwrite($s, "QUIT\r\n");
    } finally {
        fclose($s);
    }
}

/**
 * Envia um alerta e regista o resultado no Histórico.
 * Depois de uma falha, não tenta durante ALERTAS_PAUSA segundos (devolve false sem ligar); só a primeira
 * falha de cada série fica no Histórico. Com $forcar (email de teste) ignora a pausa e regista sempre.
 */
function alerta_enviar(string $assunto, string $texto, bool $forcar = false): bool
{
    if (!$forcar && (int)setting('alertas_pausa_ate', '0') > time()) {
        return false;
    }
    $zona = setting('zone');
    $url  = setting('url_site');
    $corpo = $texto . "\n\n--\nDNSBL {$zona}" . ($url !== '' ? "\n{$url}" : '') . "\nMensagem automática enviada em " . fmt_dt(now()) . '.';
    try {
        smtp_enviar(alertas_destinatarios(), "[DNSBL {$zona}] {$assunto}", $corpo);
        log_history('alerta_enviado', $assunto, implode(', ', alertas_destinatarios()), 'sistema');
        if (setting('alertas_falha') !== '' || setting('alertas_pausa_ate', '0') !== '0') {
            setting_set('alertas_falha', '');
            setting_set('alertas_pausa_ate', '0');
        }
        return true;
    } catch (Throwable $e) {
        if ($forcar || setting('alertas_falha') === '') {
            log_history('alerta_falhou', $assunto, $e->getMessage() . ($forcar ? '' : ' (os alertas ficam em pausa 15 minutos; novas falhas não são registadas até um envio correr bem)'), 'sistema');
        }
        if (!$forcar) {
            setting_set('alertas_falha', now() . ' — ' . mb_substr($e->getMessage(), 0, 300));
            setting_set('alertas_pausa_ate', (string)(time() + ALERTAS_PAUSA));
        }
        return false;
    }
}

/** Corre a verificação dos alertas com um bloqueio próprio (só na linha de comandos). */
function alertas_correr(): void
{
    if (PHP_SAPI !== 'cli') {
        return;
    }
    $lock = @fopen(APP_ROOT . '/data/.alertas.lock', 'c');
    if (!$lock) {
        return;
    }
    if (flock($lock, LOCK_EX | LOCK_NB)) {
        try {
            alertas_verificar();
        } finally {
            flock($lock, LOCK_UN);
        }
    }
    fclose($lock);
}

/** Verifica todas as situações e envia os alertas que ainda não foram enviados. */
function alertas_verificar(): void
{
    if (setting('alertas_ativos') !== '1' || !alertas_configurados() || (int)setting('alertas_pausa_ate', '0') > time()) {
        return;
    }
    $estado = json_decode(setting('alertas_estado'), true) ?: [];
    $antes  = $estado;

    // Servidores DNS
    $saude = dns_health_get();
    if (dns_health_fresh($saude)) {
        $dnsAntes = $estado['dns'] ?? [];
        $dnsAgora = [];
        foreach ($saude['servers'] as $srv) {
            $mau = dns_status_is_problem($srv['status']);
            $dnsAgora[$srv['host']] = $mau;
            if ($mau && empty($dnsAntes[$srv['host']])) {
                if (!alerta_enviar("Servidor DNS {$srv['host']} com problemas",
                    "O servidor DNS {$srv['host']} ({$srv['ip']}) tem problemas:\n{$srv['detail']}\n\nEnquanto não for resolvido, a lista pode não estar a ser consultada pelos servidores de correio.")) {
                    $dnsAgora[$srv['host']] = false; // tenta de novo na próxima verificação
                }
            } elseif (!$mau && !empty($dnsAntes[$srv['host']])) {
                if (!alerta_enviar("Servidor DNS {$srv['host']} recuperado", "O servidor DNS {$srv['host']} voltou a responder normalmente.\n{$srv['detail']}")) {
                    $dnsAgora[$srv['host']] = true; // a recuperação é enviada na próxima verificação
                }
            }
        }
        $estado['dns'] = $dnsAgora;
    }

    // Certificado SSL
    $ssl  = ssl_estado();
    $cert = $ssl['certificado'] ?? null;
    if ($cert) {
        $chave = (string)$cert['valido_ate'];
        if (($estado['cert']['ate'] ?? '') !== $chave) {
            $estado['cert'] = ['ate' => $chave, 'aviso' => 999]; // certificado novo: recomeça
        }
        $dias = (int)$cert['dias'];
        foreach ([-1, 0, 1, 3, 7, 14] as $limite) {
            if ($dias <= $limite && (int)$estado['cert']['aviso'] > $limite) {
                $txt = $dias < 0
                    ? "O certificado SSL de {$ssl['dominio']} expirou em " . fmt_dt($cert['valido_ate']) . '.'
                    : ($dias === 0
                        ? "O certificado SSL de {$ssl['dominio']} expira hoje (" . fmt_dt($cert['valido_ate']) . ').'
                        : "O certificado SSL de {$ssl['dominio']} expira dentro de {$dias} " . ($dias === 1 ? 'dia' : 'dias') . ' (' . fmt_dt($cert['valido_ate']) . ').');
                $txt .= ($ssl['modo'] ?? '') === 'letsencrypt'
                    ? "\n\nA renovação automática devia ter acontecido. Veja Sistema → Certificado SSL e use «Renovar agora»."
                    : "\n\nÉ um certificado próprio: instale o novo em Sistema → Certificado SSL.";
                if (alerta_enviar($dias < 0 ? 'Certificado SSL expirado' : ($dias === 0 ? 'Certificado SSL expira hoje' : "Certificado SSL expira em {$dias} " . ($dias === 1 ? 'dia' : 'dias')), $txt)) {
                    $estado['cert']['aviso'] = $limite;
                }
                break;
            }
        }
    }

    // Geração da zona
    $erroZona = setting('last_generated_error');
    if ($erroZona !== '' && ($estado['zona'] ?? '') !== $erroZona) {
        if (alerta_enviar('Erro ao gerar a zona', "A zona " . setting('zone') . " não está a ser gerada:\n{$erroZona}\n\nAs alterações à lista não chegam aos servidores de correio enquanto isto não for resolvido.")) {
            $estado['zona'] = $erroZona;
        }
    } elseif ($erroZona === '' && !empty($estado['zona'])) {
        if (alerta_enviar('Geração da zona resolvida', 'A zona voltou a ser gerada sem erros.')) {
            $estado['zona'] = ''; // se o envio falhar, tenta de novo na próxima verificação
        }
    }

    // Nova versão
    if (($v = gh_update_available()) && ($estado['versao'] ?? '') !== $v) {
        if (alerta_enviar("Nova versão disponível: v{$v}", "Está disponível a versão {$v} da plataforma (instalada: " . APP_VERSION . ").\n\nInstale em Sistema → Atualizações.")) {
            $estado['versao'] = $v;
        }
    }

    // Cópia diária
    $erroCopia = setting('copia_erro');
    if ($erroCopia !== '' && ($estado['copia'] ?? '') !== $erroCopia) {
        if (alerta_enviar('Cópia de segurança falhada', "A cópia de segurança diária da base de dados falhou:\n{$erroCopia}")) {
            $estado['copia'] = $erroCopia;
        }
    } elseif ($erroCopia === '') {
        $estado['copia'] = '';
    }

    // Denúncias novas (no máximo um email por hora, com o resumo)
    $ultimaDen = (int)db()->query("SELECT COALESCE(MAX(id), 0) FROM reports WHERE status = 'pendente'")->fetchColumn();
    if ($ultimaDen > (int)($estado['denuncias'] ?? 0) && (int)($estado['denuncias_em'] ?? 0) < time() - 3600) {
        $st = db()->prepare("SELECT ip, COUNT(*) n FROM reports WHERE status = 'pendente' AND id > ? GROUP BY ip ORDER BY n DESC LIMIT 20");
        $st->execute([(int)($estado['denuncias'] ?? 0)]);
        $linhas = array_map(fn ($r) => "  {$r['ip']} ({$r['n']})", $st->fetchAll());
        if ($linhas && alerta_enviar('Novas denúncias de spam', "Há denúncias novas por decidir:\n" . implode("\n", $linhas) . "\n\nDecida em Lista negra → Denúncias.")) {
            $estado['denuncias'] = $ultimaDen;
            $estado['denuncias_em'] = time();
        }
    }

    // Spam enviado por um servidor próprio (um cliente nosso ou uma conta comprometida): alerta logo,
    // em vez de queixa para fora. No máximo um email por hora, com todos os casos novos.
    $ultimoProprio = (int)db()->query("SELECT COALESCE(MAX(id), 0) FROM reports WHERE status = 'proprio'")->fetchColumn();
    if (!isset($estado['proprio'])) {
        $estado['proprio'] = $ultimoProprio;
    } elseif ($ultimoProprio > (int)$estado['proprio'] && (int)($estado['proprio_em'] ?? 0) < time() - 3600) {
        $st = db()->prepare("SELECT ip, ptr, reporter, spam_from, spam_subject FROM reports WHERE status = 'proprio' AND id > ? ORDER BY id LIMIT 20");
        $st->execute([(int)$estado['proprio']]);
        $linhas = array_map(fn ($r) => "  {$r['ip']}" . ($r['ptr'] !== '' && $r['ptr'] !== '-' ? " ({$r['ptr']})" : '') . " — de {$r['spam_from']}: «{$r['spam_subject']}» (denunciado por {$r['reporter']})", $st->fetchAll());
        if ($linhas && alerta_enviar('Spam enviado por um servidor próprio', "Foram denunciadas mensagens de spam enviadas por servidores nossos (pode ser um cliente a enviar spam ou uma conta comprometida):\n"
            . implode("\n", $linhas) . "\n\nVeja em Lista negra → Denúncias → Tratadas. Não foi enviada nenhuma queixa para fora.")) {
            $estado['proprio'] = $ultimoProprio;
            $estado['proprio_em'] = time();
        }
    }

    // Pedidos de remoção novos (resumo, no máximo um email por hora; antes era um email por pedido, no pedido web)
    $ultimoPed = (int)db()->query("SELECT COALESCE(MAX(id), 0) FROM removal_requests WHERE status = 'pendente'")->fetchColumn();
    if (!isset($estado['pedidos'])) {
        $estado['pedidos'] = $ultimoPed; // primeira vez: só avisa dos pedidos que chegarem a partir de agora
    } elseif ($ultimoPed > (int)$estado['pedidos'] && (int)($estado['pedidos_em'] ?? 0) < time() - 3600) {
        $st = db()->prepare("SELECT ip, email FROM removal_requests WHERE status = 'pendente' AND id > ? ORDER BY id LIMIT 20");
        $st->execute([(int)$estado['pedidos']]);
        $linhas = array_map(fn ($r) => "  {$r['ip']} — {$r['email']}", $st->fetchAll());
        if ($linhas && alerta_enviar('Novos pedidos de remoção', "Há pedidos de remoção novos por decidir:\n" . implode("\n", $linhas) . "\n\nDecida em Lista negra → Pedidos de remoção.")) {
            $estado['pedidos'] = $ultimoPed;
            $estado['pedidos_em'] = time();
        }
    }

    if ($estado !== $antes) {
        setting_set('alertas_estado', json_encode($estado, JSON_UNESCAPED_UNICODE));
    }
}
