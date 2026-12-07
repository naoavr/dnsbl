<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.8 — alertas por email (SMTP)
 *
 * Verificados pelas tarefas automáticas (de minuto a minuto). Cada situação
 * gera um só email quando começa (e outro quando termina, se fizer sentido):
 *   - servidor DNS sem serviço / recuperado
 *   - certificado SSL a 14, 7, 3 e 1 dias do fim (e expirado)
 *   - erro na geração da zona / resolvido
 *   - nova versão no GitHub
 *   - cópia de segurança diária falhada
 */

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

/** Envia uma mensagem de texto por SMTP. Lança exceção com a resposta do servidor em caso de erro. */
function smtp_enviar(array $para, string $assunto, string $texto): void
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
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client(($seg === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) {
        throw new RuntimeException("Sem ligação a {$host}:{$port} ({$errstr}).");
    }
    stream_set_timeout($s, 30);

    $ler = function () use ($s): string {
        $r = '';
        while (($l = fgets($s, 1024)) !== false) {
            $r .= $l;
            if (strlen($l) < 4 || $l[3] === ' ') {
                break;
            }
        }
        return $r;
    };
    $cmd = function (?string $c, array $ok, string $mostrar = '') use ($s, $ler): string {
        if ($c !== null) {
            fwrite($s, $c . "\r\n");
        }
        $r = $ler();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) {
            throw new RuntimeException('O servidor SMTP recusou ' . ($mostrar !== '' ? $mostrar : ($c ?? 'a ligação')) . ': ' . trim($r ?: 'sem resposta'));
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
            if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Falhou a negociação TLS (certificado do servidor SMTP inválido?).');
            }
            $cmd($ehlo, [250]);
        }
        if ($user !== '') {
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode($user), [334], 'o utilizador');
            $cmd(base64_encode($pass), [235], 'a autenticação');
        }
        $cmd('MAIL FROM:<' . $de . '>', [250]);
        foreach ($para as $p) {
            $cmd('RCPT TO:<' . $p . '>', [250, 251]);
        }
        $cmd('DATA', [354]);
        $dominio = substr(strrchr($de, '@'), 1);
        $msg = 'From: DNSBL <' . $de . ">\r\n"
             . 'To: ' . implode(', ', $para) . "\r\n"
             . 'Subject: =?UTF-8?B?' . base64_encode($assunto) . "?=\r\n"
             . 'Date: ' . date('r') . "\r\n"
             . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $dominio . ">\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: base64\r\n"
             . "Auto-Submitted: auto-generated\r\n\r\n"
             . chunk_split(base64_encode($texto), 76, "\r\n");
        fwrite($s, $msg . ".\r\n");
        $cmd(null, [250], 'a mensagem');
        @fwrite($s, "QUIT\r\n");
    } finally {
        fclose($s);
    }
}

/** Envia um alerta e regista o resultado no Histórico. */
function alerta_enviar(string $assunto, string $texto): bool
{
    $zona = setting('zone');
    $url  = setting('url_site');
    $corpo = $texto . "\n\n--\nDNSBL {$zona}" . ($url !== '' ? "\n{$url}" : '') . "\nMensagem automática enviada em " . fmt_dt(now()) . '.';
    try {
        smtp_enviar(alertas_destinatarios(), "[DNSBL {$zona}] {$assunto}", $corpo);
        log_history('alerta_enviado', $assunto, implode(', ', alertas_destinatarios()), 'sistema');
        return true;
    } catch (Throwable $e) {
        log_history('alerta_falhou', $assunto, $e->getMessage(), 'sistema');
        return false;
    }
}

/** Verifica todas as situações e envia os alertas que ainda não foram enviados. */
function alertas_verificar(): void
{
    if (setting('alertas_ativos') !== '1' || !alertas_configurados()) {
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
                alerta_enviar("Servidor DNS {$srv['host']} recuperado", "O servidor DNS {$srv['host']} voltou a responder normalmente.\n{$srv['detail']}");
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
        foreach ([0, 1, 3, 7, 14] as $limite) {
            if ($dias <= $limite && (int)$estado['cert']['aviso'] > $limite) {
                $txt = $dias < 0
                    ? "O certificado SSL de {$ssl['dominio']} expirou em " . fmt_dt($cert['valido_ate']) . '.'
                    : "O certificado SSL de {$ssl['dominio']} expira dentro de {$dias} " . ($dias === 1 ? 'dia' : 'dias') . ' (' . fmt_dt($cert['valido_ate']) . ').';
                $txt .= ($ssl['modo'] ?? '') === 'letsencrypt'
                    ? "\n\nA renovação automática devia ter acontecido. Veja Sistema → Certificado SSL e use «Renovar agora»."
                    : "\n\nÉ um certificado próprio: instale o novo em Sistema → Certificado SSL.";
                if (alerta_enviar($dias < 0 ? 'Certificado SSL expirado' : "Certificado SSL expira em {$dias} " . ($dias === 1 ? 'dia' : 'dias'), $txt)) {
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
        alerta_enviar('Geração da zona resolvida', 'A zona voltou a ser gerada sem erros.');
        $estado['zona'] = '';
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

    if ($estado !== $antes) {
        setting_set('alertas_estado', json_encode($estado, JSON_UNESCAPED_UNICODE));
    }
}
