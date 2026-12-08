<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function url(string $page, array $query = []): string
{
    return 'index.php?' . http_build_query(['p' => $page] + $query);
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function csrf_check(bool $aceitarUrl = false): void
{
    // A ficha no endereço (?t=) só é aceite onde for pedido explicitamente (link «Terminar sessão»)
    $sent = $_POST['csrf'] ?? ($aceitarUrl ? ($_GET['t'] ?? '') : '');
    $sent = is_string($sent) ? $sent : '';
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $sent)) {
        http_response_code(400);
        exit('Pedido inválido: a sessão expirou ou o formulário é antigo. Volte atrás e recarregue a página.');
    }
}

/** O IP pertence a algum dos IPs ou redes da lista? (IPv4 e IPv6, com ou sem /prefixo) */
function ip_in_list(string $ip, array $list): bool
{
    $bin = @inet_pton(trim($ip, '[] '));
    if ($bin === false) {
        return false;
    }
    foreach ($list as $cidr) {
        $cidr = trim((string)$cidr);
        [$rede, $pref] = array_pad(explode('/', $cidr, 2), 2, null);
        $rb = @inet_pton(trim((string)$rede, '[] '));
        if ($rb === false || strlen($rb) !== strlen($bin)) {
            continue;
        }
        $bits = strlen($rb) * 8;
        $pref = $pref === null ? $bits : (ctype_digit((string)$pref) ? (int)$pref : -1);
        if ($pref < 0 || $pref > $bits) {
            continue;
        }
        $bytes = intdiv($pref, 8);
        $resto = $pref % 8;
        if (substr($bin, 0, $bytes) !== substr($rb, 0, $bytes)) {
            continue;
        }
        if ($resto && ((ord($bin[$bytes]) ^ ord($rb[$bytes])) & (0xFF << (8 - $resto)) & 0xFF)) {
            continue;
        }
        return true;
    }
    return false;
}

/** O pedido chegou através de um proxy de confiança (config.php)? */
function request_from_trusted_proxy(): bool
{
    global $CONFIG;
    $proxies = (array)($CONFIG['trusted_proxies'] ?? []);
    return $proxies && ip_in_list((string)($_SERVER['REMOTE_ADDR'] ?? ''), $proxies);
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return request_from_trusted_proxy()
        && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** Servidor na própria máquina (ligações locais podem autenticar sem TLS: a palavra-passe não passa pela rede). */
function servidor_local(string $host): bool
{
    return in_array(strtolower(trim($host, '[] ')), ['127.0.0.1', 'localhost', '::1'], true);
}

/** IP real do cliente. Só confia em X-Forwarded-For vindo de um proxy de confiança. */
function client_ip(): string
{
    global $CONFIG;
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (!request_from_trusted_proxy()) {
        return $remote;
    }
    $chain = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        $ip = $chain[$i];
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            continue;
        }
        if (!ip_in_list($ip, (array)$CONFIG['trusted_proxies'])) {
            return $ip;
        }
    }
    return $remote;
}

/**
 * Chave do IP para limitar tentativas: o próprio IPv4, ou a rede /64 de um IPv6
 * (cada ligação IPv6 tem milhões de endereços, que permitiriam contornar o limite).
 */
function login_ip_chave(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        $bin = inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) {
            return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
        }
    }
    return $ip;
}

/** Classe CSS da largura de uma barra (0..1), em passos de 5 % (sem estilos inline, por causa da CSP). */
function barra_classe(float $fracao): string
{
    return 'w' . max(5, min(100, (int)(ceil(max(0.0, $fracao) * 20) * 5)));
}

/**
 * Estado da tarefa cron (bin/dnsbl-cron.php): parada se não correr há mais de 5 minutos.
 * Usa a hora escrita só pela linha de comandos (cron_cli_em): as tarefas que correm nos pedidos
 * web não escondem um cron parado. 'web' é a última execução por qualquer via.
 */
function cron_status(): array
{
    $last = setting('cron_cli_em');
    $ok   = $last !== '' && strtotime($last) >= time() - 300;
    return ['ok' => $ok, 'last' => $last, 'web' => setting('cron_last_run')];
}

/**
 * Na linha de comandos, só permite correr com o dono da pasta data/.
 * Evita que o SQLite e a zona fiquem com o dono errado (ex.: root).
 */
function cli_require_data_owner(): void
{
    $dir = APP_ROOT . '/data';
    if (!is_dir($dir)) {
        return;
    }
    $owner = fileowner($dir);
    $me    = function_exists('posix_geteuid') ? posix_geteuid() : (int)trim((string)shell_exec('id -u'));
    if ($owner !== false && $me !== $owner) {
        $name = function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? (string)$owner) : (string)$owner;
        fwrite(STDERR, "Este comando tem de correr com o utilizador dono de {$dir} ({$name}).\n"
            . "Exemplo: sudo -u {$name} php " . implode(' ', $GLOBALS['argv'] ?? []) . "\n");
        exit(1);
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    static $user = null;
    if ($user === null) {
        $st = db()->prepare('SELECT id, username, last_login_at, active, session_ver, totp_ativo FROM users WHERE id = ?');
        $st->execute([(int)$_SESSION['uid']]);
        $user = $st->fetch() ?: null;
        if ($user !== null && (int)$user['active'] !== 1) {
            $user = null; // utilizador desativado: a sessão termina
        }
        if ($user !== null && (int)$user['session_ver'] !== (int)($_SESSION['sv'] ?? 0)) {
            $user = null; // a palavra-passe mudou depois de esta sessão começar: a sessão termina
        }
        if ($user === null) {
            unset($_SESSION['uid']);
        }
    }
    return $user;
}

function username(): string
{
    $u = current_user();
    return $u ? $u['username'] : 'sistema';
}

/* ---------- Dispositivo conhecido (v2.11): o bloqueio por utilizador não se aplica a browsers onde ele já entrou ---------- */

function dispositivo_chave(): string
{
    $k = setting('dispositivo_chave');
    if ($k === '') {
        $k = bin2hex(random_bytes(32));
        setting_set('dispositivo_chave', $k);
    }
    return $k;
}

function dispositivo_cookie_nome(): string
{
    return (is_https() ? '__Host-' : '') . 'dnsbl_disp';
}

/** Grava (ou renova) o cookie de dispositivo conhecido do utilizador, válido 180 dias. */
function dispositivo_conhecido_marcar(array $u): void
{
    $ate = time() + 180 * 86400;
    $dados = mb_strtolower((string)$u['username']) . '|' . $ate;
    $valor = base64_encode($dados) . '.' . hash_hmac('sha256', $dados, dispositivo_chave());
    setcookie(dispositivo_cookie_nome(), $valor, ['expires' => $ate, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict']);
}

/** Este browser tem um cookie válido de dispositivo conhecido para o utilizador? */
function dispositivo_conhecido(string $utilizador): bool
{
    $c = (string)($_COOKIE[dispositivo_cookie_nome()] ?? '');
    if (!preg_match('/^([A-Za-z0-9+\/=]+)\.([0-9a-f]{64})$/', $c, $m)) {
        return false;
    }
    $dados = (string)base64_decode($m[1], true);
    if (!hash_equals(hash_hmac('sha256', $dados, dispositivo_chave()), $m[2])) {
        return false;
    }
    [$nome, $ate] = array_pad(explode('|', $dados, 2), 2, '0');
    return $nome === mb_strtolower($utilizador) && (int)$ate > time();
}

/* ---------- Reautenticação antes de ações sensíveis (v2.11) ---------- */

const REAUTH_SEGUNDOS = 600;

/** A palavra-passe foi confirmada há menos de 10 minutos nesta sessão? */
function reauth_ok(): bool
{
    return time() - (int)($_SESSION['reauth_t'] ?? 0) <= REAUTH_SEGUNDOS;
}

/**
 * Exige a palavra-passe (e o código, com dois passos) antes de uma ação sensível.
 * Sem confirmação recente, guarda a página de volta e encaminha para «Confirmar identidade».
 */
function reauth_exigir(string $volta, string $acao = ''): void
{
    if (reauth_ok()) {
        return;
    }
    $_SESSION['reauth_volta'] = $volta;
    flash('warn', 'Por segurança, confirme a sua palavra-passe' . ($acao !== '' ? " para {$acao}" : '') . ' e repita a operação.');
    redirect(url('reautenticar'));
}

function require_login(): void
{
    if (!current_user()) {
        redirect(url('login'));
    }
}

function log_history(string $action, string $target = '', string $details = '', ?string $user = null): void
{
    db()->prepare('INSERT INTO history (created_at, username, action, target, details) VALUES (?, ?, ?, ?, ?)')
        ->execute([now(), $user ?? (PHP_SAPI === 'cli' ? 'sistema' : username()), $action, $target, $details]);
}

function history_labels(): array
{
    return [
        'entrada_adicionada'     => 'Entrada adicionada',
        'entrada_editada'        => 'Entrada editada',
        'entrada_removida'       => 'Entrada removida',
        'entrada_reativada'      => 'Entrada reativada',
        'entrada_expirada'       => 'Entrada expirada',
        'protegido_adicionado'   => 'Protegido adicionado',
        'protegido_removido'     => 'Protegido removido',
        'zona_gerada'            => 'Zona gerada',
        'zona_erro'              => 'Erro na zona',
        'definicoes_alteradas'   => 'Definições alteradas',
        'token_renovado'         => 'Token renovado',
        'sessao_iniciada'        => 'Sessão iniciada',
        'sessao_falhada'         => 'Início de sessão falhado',
        'palavra_passe_alterada' => 'Palavra-passe alterada',
        'utilizador_criado'      => 'Utilizador criado',
        'dns_problema'           => 'Servidor DNS com problema',
        'dns_recuperado'         => 'Servidor DNS recuperado',
        'atualizacao'            => 'Atualização instalada',
        'atualizacao_falhada'    => 'Atualização falhada',
        'ssl_pedido'             => 'Pedido SSL',
        'ssl_concluido'          => 'Operação SSL concluída',
        'ssl_falhou'             => 'Operação SSL falhada',
        'lista_importada'        => 'Lista importada',
        'lista_exportada'        => 'Lista exportada',
        'utilizador_desativado'  => 'Utilizador desativado',
        'utilizador_ativado'     => 'Utilizador ativado',
        'utilizador_eliminado'   => 'Utilizador eliminado',
        'alerta_enviado'         => 'Alerta enviado',
        'queixa_enviada'         => 'Queixa ao abuse enviada',
        'alerta_falhou'          => 'Alerta não enviado',
        'copia_criada'           => 'Cópia de segurança criada',
        'copia_falhou'           => 'Cópia de segurança falhada',
        'copia_transferida'      => 'Cópia de segurança transferida',
        'remocao_pedida'         => 'Pedido de remoção',
        'remocao_decidida'       => 'Pedido de remoção decidido',
        'fornecedores_atualizados' => 'Fornecedores protegidos',
        'dominio_bloqueado'      => 'Domínio bloqueado',
        'denuncias_lidas'        => 'Denúncias lidas',
        'denuncias_erro'         => 'Erro na caixa de denúncias',
        'denuncia_decidida'      => 'Denúncia decidida',
        'denuncia_respondida'    => 'Resposta a denúncia',
        'totp_ativado'           => 'Verificação em dois passos ativada',
        'totp_desativado'        => 'Verificação em dois passos desativada',
        'origem_atualizada'      => 'Dados de origem atualizados',
    ];
}

function history_label(string $action): string
{
    return history_labels()[$action] ?? $action;
}

function history_tone(string $action): string
{
    if (in_array($action, ['entrada_adicionada', 'entrada_reativada'], true)) return 'danger';
    if (in_array($action, ['entrada_removida', 'entrada_expirada', 'protegido_adicionado', 'dns_recuperado'], true)) return 'ok';
    if (in_array($action, ['zona_erro', 'sessao_falhada', 'dns_problema', 'atualizacao_falhada', 'ssl_falhou', 'alerta_falhou', 'copia_falhou', 'utilizador_desativado'], true)) return 'warn';
    return 'neutral';
}

function fmt_dt(?string $dt, bool $withTime = true): string
{
    if (!$dt) {
        return '—';
    }
    $t = strtotime($dt);
    return $t ? date($withTime ? 'd/m/Y H:i' : 'd/m/Y', $t) : '—';
}

function fmt_num($n): string
{
    return number_format((float)$n, 0, ',', ' ');
}

/** Condição SQL de entrada ativa (usa o parâmetro :now). */
function sql_active(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "({$a}removed_at IS NULL AND ({$a}expires_at IS NULL OR {$a}expires_at > :now))";
}

function entry_status(array $e): string
{
    if (!empty($e['removed_at'])) {
        return 'removida';
    }
    if (!empty($e['expires_at']) && $e['expires_at'] <= now()) {
        return 'expirada';
    }
    return 'ativa';
}

function status_badge(string $status): string
{
    $map = ['ativa' => 'danger', 'expirada' => 'neutral', 'removida' => 'neutral'];
    $label = ['ativa' => 'Bloqueada', 'expirada' => 'Expirada', 'removida' => 'Removida'];
    return '<span class="badge badge-' . ($map[$status] ?? 'neutral') . '">' . h($label[$status] ?? $status) . '</span>';
}

/** Converte a opção de expiração do formulário numa data, null para "nunca" ou false em erro. */
function parse_expiry(string $option, string $date, ?string &$error = null)
{
    $days = ['1d' => 1, '7d' => 7, '30d' => 30, '90d' => 90, '365d' => 365];
    if ($option === 'nunca' || $option === '') {
        return null;
    }
    if (isset($days[$option])) {
        return date('Y-m-d H:i:s', strtotime('+' . $days[$option] . ' days'));
    }
    if ($option === 'data') {
        $d = DateTime::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            $error = 'Indique uma data de expiração válida.';
            return false;
        }
        $value = $date . ' 23:59:59';
        if ($value <= now()) {
            $error = 'A data de expiração tem de ser no futuro.';
            return false;
        }
        return $value;
    }
    $error = 'Opção de expiração inválida.';
    return false;
}

function expiry_options(): array
{
    return [
        'nunca' => 'Não expira',
        '1d'    => '1 dia',
        '7d'    => '7 dias',
        '30d'   => '30 dias',
        '90d'   => '90 dias',
        '365d'  => '1 ano',
        'data'  => 'Até uma data…',
    ];
}

function base_url(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return (is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

function pagination(int $total, int $page, int $perPage, string $route, array $query): string
{
    $pages = (int)max(1, ceil($total / $perPage));
    if ($pages <= 1) {
        return '';
    }
    $html = '<nav class="pager" aria-label="Paginação">';
    if ($page > 1) {
        $html .= '<a class="btn btn-ghost btn-sm" href="' . h(url($route, $query + ['pg' => $page - 1])) . '">Anterior</a>';
    }
    $html .= '<span class="pager-info">Página ' . $page . ' de ' . $pages . '</span>';
    if ($page < $pages) {
        $html .= '<a class="btn btn-ghost btn-sm" href="' . h(url($route, $query + ['pg' => $page + 1])) . '">Seguinte</a>';
    }
    return $html . '</nav>';
}
