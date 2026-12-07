<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$routes = [
    'painel'     => ['file' => 'painel',     'title' => 'Painel',              'group' => 'Geral'],
    'entradas'   => ['file' => 'entradas',   'title' => 'Entradas',            'group' => 'Lista negra'],
    'entrada'    => ['file' => 'entrada',    'title' => 'Editar entrada',      'group' => 'Lista negra', 'nav' => 'entradas'],
    'protegidos' => ['file' => 'protegidos', 'title' => 'Protegidos',          'group' => 'Lista negra'],
    'testar'     => ['file' => 'testar',     'title' => 'Testar IP',           'group' => 'Ferramentas'],
    'historico'  => ['file' => 'historico',  'title' => 'Histórico',           'group' => 'Ferramentas'],
    'definicoes' => ['file' => 'definicoes', 'title' => 'Definições',          'group' => 'Sistema'],
    'conta'      => ['file' => 'conta',      'title' => 'A minha conta', 'group' => 'Conta', 'nav' => ''],
    'reautenticar' => ['file' => 'reautenticar', 'title' => 'Confirmar identidade', 'group' => 'Conta', 'nav' => ''],
    'atualizacoes' => ['file' => 'atualizacoes', 'title' => 'Atualizações',      'group' => 'Sistema'],
    'ssl'          => ['file' => 'ssl',          'title' => 'Certificado SSL',   'group' => 'Sistema'],
    'utilizacao'   => ['file' => 'utilizacao',   'title' => 'Utilização',        'group' => 'Ferramentas'],
    'origem'       => ['file' => 'origem',       'title' => 'Origem',            'group' => 'Ferramentas'],
    'dominios'     => ['file' => 'dominios',     'title' => 'Bloquear por domínio', 'group' => 'Lista negra'],
    'denuncias'    => ['file' => 'denuncias',    'title' => 'Denúncias',         'group' => 'Lista negra'],
    'pedidos'      => ['file' => 'pedidos',      'title' => 'Pedidos de remoção', 'group' => 'Lista negra'],
    'fornecedores' => ['file' => 'fornecedores', 'title' => 'Fornecedores protegidos', 'group' => 'Lista negra'],
    'utilizadores' => ['file' => 'utilizadores', 'title' => 'Utilizadores',      'group' => 'Sistema'],
    'alertas'      => ['file' => 'alertas',      'title' => 'Alertas por email', 'group' => 'Sistema'],
    'copias'       => ['file' => 'copias',       'title' => 'Cópias de segurança', 'group' => 'Sistema'],
];

$p = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'painel';

// Atualização a decorrer: durante a troca dos ficheiros o site responde «em manutenção»
if (upd_em_curso()) {
    http_response_code(503);
    header('Retry-After: 30');
    exit('<!doctype html><html lang="pt-PT"><head><meta charset="utf-8"><title>Em atualização</title><meta http-equiv="refresh" content="15"></head><body><h1>A DNSBL está a ser atualizada</h1><p>Volte a tentar dentro de alguns segundos.</p></body></html>');
}

// Endereço curto da página pública: https://site/verificar
$caminho = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$baseVerificar = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/verificar';
if ($caminho === $baseVerificar . '/') {
    // Com a barra no fim, os caminhos relativos (estilos, prova de trabalho, formulário) deixariam de funcionar
    $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $baseVerificar . ($qs !== '' ? '?' . $qs : ''), true, 301);
    exit;
}
if ($caminho === $baseVerificar) {
    $p = 'verificar';
}

// Página pública (sem sessão de utilizador)
if ($p === 'verificar') {
    require APP_ROOT . '/app/pages/verificar.php';
    exit;
}

if ($p === 'login') {
    require APP_ROOT . '/app/pages/login.php';
    exit;
}

if ($p === 'instalar') {
    require APP_ROOT . '/app/pages/instalar.php';
    exit;
}

if ($p === 'logout') {
    csrf_check(true); // só aqui se aceita a ficha no endereço (?t=), usada pelo link «Terminar sessão»
    $_SESSION = [];
    session_regenerate_id(true);
    session_destroy();
    redirect(url('login'));
}

require_login();

// Verificação em dois passos obrigatória: sem ela ativa, só a página da conta (para a ativar)
if (totp_obrigatorio() && (int)(current_user()['totp_ativo'] ?? 0) !== 1 && $p !== 'conta') {
    flash('warn', 'A verificação em dois passos é obrigatória. Ative-a para continuar.');
    redirect(url('conta'));
}

// Endereço do site, usado nos alertas por email (que são enviados pelas tarefas automáticas)
if (setting('url_site') !== base_url()) {
    setting_set('url_site', base_url());
}

// Transferências (fora do layout)
if ($p === 'exportar_lista') {
    require APP_ROOT . '/app/pages/exportar_lista.php';
    exit;
}
if ($p === 'transferir') {
    require APP_ROOT . '/app/pages/transferir.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
} else {
    // Tarefas automáticas (no máximo uma vez por minuto); nunca impedem a página de abrir
    try {
        run_periodic_tasks();
    } catch (Throwable $e) {
        error_log('DNSBL tarefas: ' . $e->getMessage());
    }
}

if (!isset($routes[$p])) {
    http_response_code(404);
    $PAGE = ['file' => 'nao_encontrada', 'title' => 'Página não encontrada', 'group' => 'Erro', 'nav' => '', 'route' => ''];
} else {
    $PAGE = $routes[$p] + ['nav' => $p, 'route' => $p];
}

ob_start();
require APP_ROOT . '/app/pages/' . $PAGE['file'] . '.php';
$CONTENT = ob_get_clean();

require APP_ROOT . '/app/views/layout.php';
