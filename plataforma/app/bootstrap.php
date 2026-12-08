<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '2.13');

// config/config.php é criado a partir do exemplo na primeira utilização e nunca é
// substituído por atualizações (os pacotes só trazem config.exemplo.php).
$cfgFile = APP_ROOT . '/config/config.php';
if (!is_file($cfgFile)) {
    @copy(APP_ROOT . '/config/config.exemplo.php', $cfgFile);
}
$CONFIG = require (is_file($cfgFile) ? $cfgFile : APP_ROOT . '/config/config.exemplo.php');
date_default_timezone_set($CONFIG['timezone'] ?? 'Europe/Lisbon');
// Ficheiros novos (base de dados, cópias, dados) sem leitura para outros utilizadores (v2.11).
// A zona tem chmod 0644 explícito em zone_write(), porque o rbldnsd tem de a ler.
umask(0027);
mb_internal_encoding('UTF-8');

require APP_ROOT . '/app/lib/db.php';
require APP_ROOT . '/app/lib/segredos.php';
require APP_ROOT . '/app/lib/totp.php';
require APP_ROOT . '/app/lib/origem.php';
require APP_ROOT . '/app/lib/helpers.php';
require APP_ROOT . '/app/lib/ip.php';
require APP_ROOT . '/app/lib/zone.php';
require APP_ROOT . '/app/lib/chart.php';
require APP_ROOT . '/app/lib/icons.php';
require APP_ROOT . '/app/lib/dnscheck.php';
require APP_ROOT . '/app/lib/tasks.php';
require APP_ROOT . '/app/lib/updater.php';
require APP_ROOT . '/app/lib/ssl.php';
require APP_ROOT . '/app/lib/github.php';
require APP_ROOT . '/app/lib/entradas.php';
require APP_ROOT . '/app/lib/copias.php';
require APP_ROOT . '/app/lib/alertas.php';
require APP_ROOT . '/app/lib/fornecedores.php';
require APP_ROOT . '/app/lib/utilizacao.php';
require APP_ROOT . '/app/lib/remocoes.php';
require APP_ROOT . '/app/lib/dominios.php';
require APP_ROOT . '/app/lib/denuncias.php';
require APP_ROOT . '/app/lib/queixas.php';

// Erros fatais: página simples com a causa provável, em vez de um «HTTP 500» sem explicação.
if (PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $e): void {
        error_log('DNSBL: ' . get_class($e) . ': ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
        $msg  = $e->getMessage();
        $hint = 'Ocorreu um erro inesperado. A mensagem completa ficou no registo de erros do site.';
        if (stripos($msg, 'could not find driver') !== false) {
            $hint = 'O PHP deste site não tem a extensão pdo_sqlite ativa. No ISPmanager, ative as extensões pdo_sqlite e sqlite3 na versão de PHP do site.';
        } elseif (stripos($msg, 'unable to open database') !== false || stripos($msg, 'readonly database') !== false) {
            $hint = 'O PHP não consegue escrever na pasta data/. Confirme no gestor de ficheiros que a pasta data/ pertence ao utilizador do site e tem permissão de escrita.';
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!doctype html><html lang="pt-PT"><head><meta charset="utf-8"><title>Erro · DNSBL</title></head>'
            . '<body>'
            . '<h1>A DNSBL não conseguiu arrancar</h1><p>' . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
    });
}

if (PHP_SAPI !== 'cli') {
    // HTTPS obrigatório (exceto em localhost, para testes)
    $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if (!empty($CONFIG['force_https']) && !is_https() && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
        header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
    // HSTS só com o HTTPS obrigatório (config.php): sem ele, remover o certificado deixava o site
    // inacessível por HTTP durante um ano. Nas instalações do instalador é o nginx que o envia (agente SSL).
    if (is_https() && !empty($CONFIG['force_https'])) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

if (PHP_SAPI !== 'cli' && !defined('DNSBL_NO_SESSION')) {
    // Em HTTPS, o prefixo __Host- impede que outros sites em *.3rhost.pt ponham este cookie
    // (só é aceite com Secure, Path=/ e sem Domain). Modo estrito: IDs de sessão desconhecidos são recusados.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $nomeSessao = (string)($CONFIG['session_name'] ?? 'dnsbl_sessao');
    session_name(is_https() ? '__Host-' . $nomeSessao : $nomeSessao);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Fim de sessão por inatividade
    if (!empty($_SESSION['uid'])) {
        $idle = max(5, (int)($CONFIG['session_idle_minutes'] ?? 120)) * 60;
        $maxima = max(1, (int)($CONFIG['session_max_hours'] ?? 12)) * 3600;
        if (isset($_SESSION['last_activity']) && time() - (int)$_SESSION['last_activity'] > $idle) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['flash'][] = ['warn', 'A sessão terminou por inatividade. Inicie sessão novamente.'];
        } elseif (isset($_SESSION['inicio']) && time() - (int)$_SESSION['inicio'] > $maxima) {
            // Duração máxima (v2.11): uma sessão sempre usada também acaba
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['flash'][] = ['warn', 'A sessão atingiu a duração máxima. Inicie sessão novamente.'];
        } else {
            $_SESSION['last_activity'] = time();
        }
    }

    // Só código, estilos e imagens do próprio site; nada de scripts inline nem de terceiros (v2.7).
    // Desde a v2.11 também sem estilos inline (style-src 'self'): uma injeção de HTML não pode usar CSS.
    // O logótipo configurado por URL (https) é acrescentado ao img-src.
    $img = "'self' data:";
    if (preg_match('#^https://[a-z0-9.-]+(:\d+)?#i', (string)($GLOBALS['CONFIG']['logo_url'] ?? ''), $mLogo)) {
        $img .= ' ' . $mLogo[0];
    }
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; "
        . "img-src {$img}; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; "
        . "form-action 'self'; frame-ancestors 'none'");
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}
