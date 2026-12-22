#!/usr/bin/env php
<?php
/*
 * DNSBL — agente SSL v1.5
 * Instalado em /usr/local/lib/dnsbl/ssl-agente.php (root, 0700) pelo instalador do servidor.
 *
 * Executa, como root, as operações pedidas pelo backoffice:
 *   emitir (Let's Encrypt), renovar, carregar (certificado próprio), https, remover, estado
 * e gera a configuração do nginx do site.
 *
 * SEGURANÇA: este ficheiro nunca inclui código da pasta do site (que é gravável pelo
 * utilizador do PHP). Tudo o que vem de data/ssl/ é tratado como dados não confiáveis.
 * Tudo o que o agente faz dentro de data/ssl/ (criar, escrever, ler, apagar) corre com a
 * identidade do utilizador do PHP (v1.3): assim, uma ligação simbólica posta pelo utilizador
 * do PHP nunca leva o root a alterar, ler ou apagar ficheiros fora do alcance desse utilizador.
 *
 * Uso:
 *   ssl-agente.php            processa data/ssl/pedido.json (acionado pelo systemd)
 *   ssl-agente.php --estado   só atualiza data/ssl/estado.json
 *   ssl-agente.php --nginx    gera e aplica a configuração do nginx
 *   ssl-agente.php --renovado chamado pelo certbot depois de renovar
 */
declare(strict_types=1);

const VERSAO_AGENTE = '1.5';
const INSTALACAO    = '/etc/dnsbl-instalacao.conf';
const CONF_SSL      = '/etc/dnsbl/ssl.json';
const DIR_PROPRIO   = '/etc/dnsbl/ssl';
const DIR_ACME      = '/var/lib/dnsbl-acme';
const REG           = '/var/log/dnsbl-ssl.log';
const AGENTE        = '/usr/local/lib/dnsbl/ssl-agente.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$uid = function_exists('posix_geteuid') ? posix_geteuid() : (int)trim((string)shell_exec('id -u'));
if ($uid !== 0) {
    fwrite(STDERR, "O agente SSL tem de correr como root.\n");
    exit(1);
}
umask(022);

// ---------------------------------------------------------------- utilitários

function registo(string $msg): void
{
    @file_put_contents(REG, date('Y-m-d H:i:s') . ' ' . $msg . "\n", FILE_APPEND);
}

function ler_instalacao(): array
{
    $v = [];
    foreach (@file(INSTALACAO, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        if (preg_match('/^([A-Z_]+)="(.*)"$/', trim($l), $m)) {
            $v[$m[1]] = $m[2];
        }
    }
    $v += ['DIR_SITE' => '/var/www/dnsbl', 'PHP_USER' => 'www-data', 'NGINX_CONF' => '', 'PHP_SOCK' => ''];
    foreach (['DOMINIO', 'IP_PUBLICO', 'NGINX_CONF', 'PHP_SOCK'] as $k) {
        if (empty($v[$k])) {
            throw new RuntimeException("Configuração da instalação incompleta ({$k} em " . INSTALACAO . ').');
        }
    }
    if (!preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $v['DOMINIO'])) {
        throw new RuntimeException('Domínio inválido em ' . INSTALACAO . '.');
    }
    // DIR_SITE pode passar por uma ligação simbólica (ex.: /var/www → /srv/www): resolve-se aqui, uma vez,
    // a partir do ficheiro do root (as verificações da pasta de troca comparam caminhos reais)
    $real = realpath($v['DIR_SITE']);
    if ($real !== false) {
        $v['DIR_SITE'] = $real;
    }
    return $v;
}

function correr(string $cmd, ?string &$saida = null): int
{
    $out = [];
    exec($cmd . ' 2>&1', $out, $rc);
    $saida = implode("\n", $out);
    return $rc;
}

function conf_ssl(): array
{
    $c = is_file(CONF_SSL) ? json_decode((string)file_get_contents(CONF_SSL), true) : null;
    return is_array($c) ? $c + ['modo' => 'nenhum', 'forcar_https' => false, 'email' => ''] : ['modo' => 'nenhum', 'forcar_https' => false, 'email' => ''];
}

function guardar_conf_ssl(array $c): void
{
    @mkdir(dirname(CONF_SSL), 0700, true);
    $tmp = CONF_SSL . '.tmp';
    file_put_contents($tmp, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    chmod($tmp, 0600);
    rename($tmp, CONF_SSL);
}

/**
 * Corre $f com a identidade do utilizador do PHP (uid, gid e grupos suplementares), e volta a root no fim.
 * Dentro da pasta de troca nunca se usam operações por nome como root: se o utilizador do PHP trocar um
 * ficheiro por uma ligação simbólica, o núcleo aplica as permissões dele, não as do root.
 */
function como_php(array $I, callable $f)
{
    $pw = posix_getpwnam($I['PHP_USER']);
    if (!$pw || (int)$pw['uid'] === 0) {
        throw new RuntimeException("Utilizador {$I['PHP_USER']} não existe ou é o root.");
    }
    if (!posix_initgroups($pw['name'], $pw['gid']) || !posix_setegid($pw['gid']) || !posix_seteuid($pw['uid'])) {
        posix_seteuid(0);
        posix_setegid(0);
        posix_initgroups('root', 0);
        throw new RuntimeException("Não foi possível mudar para o utilizador {$I['PHP_USER']}.");
    }
    $umask = umask(027);
    try {
        return $f($pw);
    } finally {
        umask($umask);
        if (!posix_seteuid(0) || !posix_setegid(0) || !posix_initgroups('root', 0)) {
            registo('erro: não foi possível voltar a root depois de usar a pasta de troca');
            exit(1);
        }
    }
}

/** Pasta de troca com o backoffice: tem de existir, não ser ligação simbólica e pertencer ao utilizador do PHP. */
function dir_troca(array $I): string
{
    $dir = rtrim($I['DIR_SITE'], '/') . '/data/ssl';
    return como_php($I, function (array $pw) use ($dir): string {
        if (!is_dir($dir) && !is_link($dir) && !file_exists($dir)) {
            @mkdir($dir, 0750); // criada pelo próprio utilizador do PHP (a pasta data/ é dele)
        }
        clearstatcache();
        $st = @lstat($dir);
        if (!$st || ($st['mode'] & 0170000) !== 0040000 || realpath($dir) !== $dir || $st['uid'] !== $pw['uid']) {
            throw new RuntimeException("{$dir} não é de confiança (ligação simbólica, não é pasta ou dono errado).");
        }
        return $dir;
    });
}

/** Verifica um caminho relativo dentro da pasta de troca (sem «..», sem caminho absoluto, pastas intermédias reais). */
function caminho_troca(string $dir, string $rel): string
{
    if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/') || str_contains($rel, "\0")) {
        throw new RuntimeException("{$rel}: caminho inválido.");
    }
    $f = $dir . '/' . $rel;
    if (realpath(dirname($f)) !== dirname($f)) {
        throw new RuntimeException("{$rel}: pasta inválida (ligação simbólica).");
    }
    return $f;
}

/** Escreve um ficheiro na pasta de troca (como utilizador do PHP; nasce com 0640 pela umask). */
function escrever_troca(array $I, string $nome, string $conteudo): void
{
    $dir = dir_troca($I);
    como_php($I, function () use ($dir, $nome, $conteudo): void {
        $tmp = $dir . '/.agente-' . bin2hex(random_bytes(6)) . '.tmp';
        $f = @fopen($tmp, 'x');
        if (!$f) {
            throw new RuntimeException('Não foi possível escrever em ' . $dir);
        }
        fwrite($f, $conteudo);
        fclose($f);
        if (!@rename($tmp, caminho_troca($dir, $nome))) {
            @unlink($tmp);
            throw new RuntimeException('Não foi possível gravar ' . $nome . ' em ' . $dir);
        }
    });
}

/**
 * Lê um ficheiro da pasta de troca, como utilizador do PHP e sem seguir ligações simbólicas.
 * Antes de abrir, a entrada tem de ser um ficheiro normal (um FIFO bloquearia o agente); depois de abrir,
 * confirma-se sobre o ficheiro aberto que é o mesmo da entrada (dispositivo e inode) e do utilizador do PHP.
 */
function ler_troca(array $I, string $rel, int $max = 102400): ?string
{
    $dir = dir_troca($I);
    return como_php($I, function (array $pw) use ($dir, $rel, $max): ?string {
        $f = caminho_troca($dir, $rel);
        clearstatcache();
        $entrada = @lstat($f);
        if (!$entrada) {
            return null;
        }
        if (($entrada['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException("{$rel}: ficheiro inválido.");
        }
        $fh = @fopen($f, 'rb');
        if ($fh === false) {
            throw new RuntimeException("{$rel}: não foi possível abrir.");
        }
        try {
            $aberto = fstat($fh);
            $entrada = @lstat($f);
            if (!$aberto || !$entrada
                || ($entrada['mode'] & 0170000) !== 0100000
                || ($aberto['mode'] & 0170000) !== 0100000
                || $aberto['ino'] !== $entrada['ino'] || $aberto['dev'] !== $entrada['dev']
                || $aberto['uid'] !== $pw['uid']) {
                throw new RuntimeException("{$rel}: ficheiro inválido.");
            }
            if ($aberto['size'] > $max) {
                throw new RuntimeException("{$rel}: ficheiro demasiado grande.");
            }
            $dados = (string)stream_get_contents($fh, $max + 1);
            if (strlen($dados) > $max) {
                throw new RuntimeException("{$rel}: ficheiro demasiado grande.");
            }
            return $dados;
        } finally {
            fclose($fh);
        }
    });
}

/** Apaga uma entrada da pasta de troca (como utilizador do PHP). Uma pasta no lugar de um ficheiro é posta de lado. */
function apagar_troca(array $I, string $rel): void
{
    try {
        $dir = dir_troca($I);
        como_php($I, function () use ($dir, $rel): void {
            $f = caminho_troca($dir, $rel);
            clearstatcache();
            $st = @lstat($f);
            if (!$st) {
                return;
            }
            if (($st['mode'] & 0170000) === 0040000) {
                if (!@rmdir($f)) {
                    @rename($f, $f . '.recusado-' . bin2hex(random_bytes(4)));
                }
                return;
            }
            @unlink($f); // ficheiro, ligação simbólica, FIFO…
        });
    } catch (Throwable $e) {
        registo('aviso: não foi possível apagar ' . $rel . ': ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------- certificados

function caminhos_cert(array $I, array $c): ?array
{
    if (!empty($c['_cert'])) {
        return $c['_cert']; // certificado a validar antes de ser instalado (op_carregar)
    }
    if ($c['modo'] === 'letsencrypt') {
        $b = '/etc/letsencrypt/live/' . $I['DOMINIO'];
        return ['cert' => $b . '/fullchain.pem', 'chave' => $b . '/privkey.pem'];
    }
    if ($c['modo'] === 'proprio') {
        return ['cert' => DIR_PROPRIO . '/fullchain.pem', 'chave' => DIR_PROPRIO . '/privkey.pem'];
    }
    return null;
}

/** Nomes cobertos por um certificado (CN e SAN). */
function nomes_cert(array $x): array
{
    $n = [];
    if (!empty($x['subject']['CN'])) {
        $n[] = strtolower((string)$x['subject']['CN']);
    }
    foreach (explode(',', (string)($x['extensions']['subjectAltName'] ?? '')) as $s) {
        $s = trim($s);
        if (stripos($s, 'DNS:') === 0) {
            $n[] = strtolower(substr($s, 4));
        }
    }
    return array_values(array_unique($n));
}

function cobre(array $nomes, string $dominio): bool
{
    foreach ($nomes as $n) {
        if ($n === $dominio) {
            return true;
        }
        if (strpos($n, '*.') === 0 && substr_count($dominio, '.') >= 2 && substr($dominio, strpos($dominio, '.')) === substr($n, 1)) {
            return true;
        }
    }
    return false;
}

function info_cert(?array $p): ?array
{
    if (!$p || !is_file($p['cert'])) {
        return null;
    }
    $x = @openssl_x509_parse((string)file_get_contents($p['cert']));
    if (!$x) {
        return null;
    }
    $ate = (int)$x['validTo_time_t'];
    $emissor = (string)($x['issuer']['O'] ?? $x['issuer']['CN'] ?? 'desconhecido');
    if (!empty($x['issuer']['CN']) && !empty($x['issuer']['O']) && $x['issuer']['CN'] !== $x['issuer']['O']) {
        $emissor .= ' (' . $x['issuer']['CN'] . ')';
    }
    return [
        'emissor'    => $emissor,
        'dominios'   => nomes_cert($x),
        'valido_ate' => date('Y-m-d H:i:s', $ate),
        'dias'       => (int)floor(($ate - time()) / 86400),
    ];
}

// ---------------------------------------------------------------- nginx

function nginx_config(array $I, array $c): string
{
    $d    = $I['DOMINIO'];
    $root = rtrim($I['DIR_SITE'], '/');
    $p    = caminhos_cert($I, $c);
    $temCert = $p && is_file($p['cert']) && is_file($p['chave']);

    $hsts = ($temCert && $c['forcar_https']) ? "    add_header Strict-Transport-Security \"max-age=31536000\" always;\n" : '';
    $acme = "    # Validação do Let's Encrypt\n"
          . "    location ^~ /.well-known/acme-challenge/ {\n"
          . "        root " . DIR_ACME . ";\n"
          . "        default_type text/plain;\n"
          . "    }\n";

    $app = "    root {$root};\n"
         . "    index index.php;\n"
         . "    client_max_body_size 25m;\n\n"
         . "    # Pastas internas e ficheiros de dados: nunca servir\n"
         . "    location ~ ^/(app|bin|config|data|rbldnsd)(/|\$) { return 404; }\n"
         . "    location ~ \\.(md|sqlite|sqlite-wal|sqlite-shm|zone|lock|sh|service|conf|tmp|key)\$ { return 404; }\n"
         . "    location ~ /\\.(?!well-known/) { return 404; }\n\n"
         . "    # Ficheiros estáticos: os mesmos cabeçalhos de segurança que as páginas\n"
         . "    location ^~ /assets/ {\n"
         . "        add_header X-Content-Type-Options nosniff always;\n"
         . "        add_header X-Frame-Options DENY always;\n"
         . "        add_header Content-Security-Policy \"default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self' data:\" always;\n"
         . "        add_header Cross-Origin-Resource-Policy same-origin always;\n"
         . "%HSTS_ASSETS%"
         . "        try_files \$uri =404;\n"
         . "    }\n\n"
         . "    location / {\n"
         . "        try_files \$uri \$uri/ /index.php?\$query_string;\n"
         . "    }\n\n"
         . "    location ~ \\.php\$ {\n"
         . "        try_files \$uri =404;\n"
         . "        include fastcgi_params;\n"
         . "        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n"
         . "        fastcgi_param PHP_VALUE \"upload_max_filesize=20M\npost_max_size=21M\";\n"
         . "        fastcgi_hide_header X-Powered-By;\n"
         . "        fastcgi_pass unix:{$I['PHP_SOCK']};\n"
         . "    }\n";

    $cfg = "# Gerado pelo agente SSL da DNSBL v" . VERSAO_AGENTE . " — não editar à mão (é reescrito)\n";
    $cfg .= "server {\n    listen 80;\n    server_name {$d};\n    server_tokens off;\n\n{$acme}\n";
    if ($temCert && $c['forcar_https']) {
        $cfg .= "    location / {\n        return 301 https://\$host\$request_uri;\n    }\n}\n";
    } else {
        $cfg .= str_replace('%HSTS_ASSETS%', '', $app) . "}\n";
    }
    if ($temCert) {
        $cfg .= "\nserver {\n    listen 443 ssl http2;\n    server_name {$d};\n    server_tokens off;\n\n"
              . "    ssl_certificate {$p['cert']};\n"
              . "    ssl_certificate_key {$p['chave']};\n"
              . "    ssl_protocols TLSv1.2 TLSv1.3;\n"
              . "    ssl_prefer_server_ciphers off;\n"
              . "    ssl_session_cache shared:DNSBL:10m;\n"
              . "    ssl_session_timeout 1d;\n"
              . $hsts . "\n"
              . $acme . "\n" . str_replace('%HSTS_ASSETS%', $hsts !== '' ? '    ' . $hsts : '', $app) . "}\n";
    }
    return $cfg;
}

function recarregar_nginx(): void
{
    if (is_dir('/run/systemd/system')) {
        correr('systemctl reload nginx');
    } else {
        correr('nginx -s reload');
    }
}

/** Grava a configuração, valida com «nginx -t» e só então recarrega; se falhar, repõe a anterior. */
function aplicar_nginx(array $I, array $c): void
{
    @mkdir(DIR_ACME . '/.well-known/acme-challenge', 0755, true);
    $f = $I['NGINX_CONF'];
    $anterior = is_file($f) ? (string)file_get_contents($f) : null;
    file_put_contents($f, nginx_config($I, $c));
    if (is_dir('/etc/nginx/sites-enabled') && strpos($f, '/etc/nginx/sites-available/') === 0) {
        $l = '/etc/nginx/sites-enabled/' . basename($f);
        if (!file_exists($l)) {
            @symlink($f, $l);
        }
    }
    if (correr('nginx -t', $out) !== 0) {
        if ($anterior !== null) {
            file_put_contents($f, $anterior);
        } else {
            // Não havia configuração: apaga a inválida e a ligação criada, para o nginx continuar a arrancar
            @unlink($f);
            if (isset($l) && is_link($l)) {
                @unlink($l);
            }
        }
        // O erro pode estar noutro site do nginx (o «nginx -t» valida tudo)
        $outro = '';
        if (preg_match('#in (/[^\s:]+):\d+#', $out, $mf) && realpath($mf[1]) !== realpath($f)) {
            $outro = " O erro está em {$mf[1]}, não na configuração da DNSBL.";
        }
        throw new RuntimeException('A nova configuração do nginx é inválida; ' . ($anterior !== null ? 'foi reposta a anterior.' : 'não foi aplicada.') . $outro . "\n" . $out);
    }
    recarregar_nginx();
}

// ---------------------------------------------------------------- estado

function publicar_estado(array $I, ?array $ultimo = null): void
{
    $c = conf_ssl();
    $anterior = null;
    try {
        $txt = ler_troca($I, 'estado.json', 1024 * 1024);
        $anterior = $txt !== null ? json_decode($txt, true) : null;
    } catch (Throwable $e) {
    }
    $renov = false;
    foreach (['certbot.timer', 'certbot-renew.timer', 'snap.certbot.renew.timer'] as $t) {
        if (correr('systemctl is-active ' . escapeshellarg($t)) === 0) {
            $renov = true;
        }
    }
    if (!$renov && (is_file('/etc/cron.d/certbot'))) {
        $renov = true;
    }
    $e = [
        'agente'         => VERSAO_AGENTE,
        'quando'         => date('Y-m-d H:i:s'),
        'dominio'        => $I['DOMINIO'],
        'ip_publico'     => $I['IP_PUBLICO'],
        'modo'           => $c['modo'],
        'forcar_https'   => (bool)$c['forcar_https'],
        'email'          => (string)$c['email'],
        'certificado'    => info_cert(caminhos_cert($I, $c)),
        'renovacao_auto' => $renov,
        'ultimo'         => $ultimo ?? ($anterior['ultimo'] ?? null),
    ];
    escrever_troca($I, 'estado.json', json_encode($e, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// ---------------------------------------------------------------- operações

function op_emitir(array $I, array $pedido, string &$log): string
{
    $email = (string)($pedido['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\s\'"`$\\\\]/', $email)) {
        throw new RuntimeException('Email inválido.');
    }
    if (!is_executable('/usr/bin/certbot') && trim((string)shell_exec('command -v certbot')) === '') {
        throw new RuntimeException('O certbot não está instalado. Volte a correr o instalador do servidor (v2.2 ou superior).');
    }

    // O domínio tem de apontar para este servidor na internet
    correr('dig +short +time=3 +tries=2 @1.1.1.1 ' . escapeshellarg($I['DOMINIO']) . ' A', $r);
    $ips = array_values(array_filter(array_map('trim', explode("\n", $r)), fn ($x) => filter_var($x, FILTER_VALIDATE_IP)));
    if (!in_array($I['IP_PUBLICO'], $ips, true)) {
        throw new RuntimeException("{$I['DOMINIO']} ainda não aponta para {$I['IP_PUBLICO']} na internet (resposta: "
            . ($ips ? implode(', ', $ips) : 'nenhuma') . '). Crie a delegação na zona DNS e tente de novo daqui a alguns minutos.');
    }

    // O nginx tem de servir a pasta de validação antes de pedir o certificado
    aplicar_nginx($I, conf_ssl());

    $cmd = 'certbot certonly --webroot -w ' . escapeshellarg(DIR_ACME)
         . ' -d ' . escapeshellarg($I['DOMINIO'])
         . ' --cert-name ' . escapeshellarg($I['DOMINIO'])
         . ' -m ' . escapeshellarg($email)
         . ' --agree-tos --non-interactive --keep-until-expiring'
         . ' --deploy-hook ' . escapeshellarg(AGENTE . ' --renovado');
    $rc = correr('timeout 600 ' . $cmd, $log);
    if ($rc !== 0) {
        throw new RuntimeException("O Let's Encrypt não emitiu o certificado. Veja o registo abaixo (causas habituais: porta 80 fechada na firewall/NAT, ou limite de pedidos atingido).");
    }
    $c = conf_ssl();
    $c['modo'] = 'letsencrypt';
    $c['email'] = $email;
    guardar_conf_ssl($c);
    aplicar_nginx($I, $c);
    return "Certificado Let's Encrypt emitido e instalado. Pode agora ativar o HTTPS obrigatório.";
}

function op_renovar(array $I, array $pedido, string &$log): string
{
    $c = conf_ssl();
    if ($c['modo'] !== 'letsencrypt') {
        throw new RuntimeException("Só os certificados Let's Encrypt são renovados aqui. Um certificado próprio substitui-se instalando o novo.");
    }
    $forcar = !empty($pedido['forcar']);
    $cmd = 'certbot renew --cert-name ' . escapeshellarg($I['DOMINIO']) . ' --non-interactive'
         . ($forcar ? ' --force-renewal' : '')
         . ' --deploy-hook ' . escapeshellarg(AGENTE . ' --renovado');
    $rc = correr('timeout 600 ' . $cmd, $log);
    if ($rc !== 0) {
        throw new RuntimeException('A renovação falhou. Veja o registo abaixo.');
    }
    if (stripos($log, 'not due for renewal') !== false || stripos($log, 'No renewals were attempted') !== false) {
        return 'O certificado ainda não precisa de renovação: renova sozinho quando faltarem menos de 30 dias.';
    }
    aplicar_nginx($I, $c);
    return 'Certificado renovado.';
}

function op_carregar(array $I, string &$log): string
{
    try {
        $cert   = ler_troca($I, 'upload/certificado.pem');
        $chave  = ler_troca($I, 'upload/chave.pem');
        $cadeia = ler_troca($I, 'upload/cadeia.pem');
    } finally {
        foreach (['certificado', 'chave', 'cadeia'] as $n) {
            apagar_troca($I, "upload/{$n}.pem");
        }
    }
    if ($cert === null || $chave === null) {
        throw new RuntimeException('Faltam o certificado ou a chave privada.');
    }
    $x509 = @openssl_x509_read($cert);
    if (!$x509) {
        throw new RuntimeException('O ficheiro do certificado não é um certificado X.509 válido.');
    }
    $pk = @openssl_pkey_get_private($chave);
    if (!$pk) {
        throw new RuntimeException('A chave privada não é válida ou está protegida por palavra-passe.');
    }
    if (!openssl_x509_check_private_key($x509, $pk)) {
        throw new RuntimeException('A chave privada não corresponde ao certificado.');
    }
    $x = openssl_x509_parse($x509);
    if ((int)$x['validTo_time_t'] < time()) {
        throw new RuntimeException('O certificado já expirou em ' . date('d/m/Y', (int)$x['validTo_time_t']) . '.');
    }
    if ((int)$x['validFrom_time_t'] > time() + 300) {
        throw new RuntimeException('O certificado só é válido a partir de ' . date('d/m/Y H:i', (int)$x['validFrom_time_t']) . '.');
    }
    $nomes = nomes_cert($x);
    if (!cobre($nomes, $I['DOMINIO'])) {
        throw new RuntimeException("O certificado não cobre {$I['DOMINIO']} (cobre: " . implode(', ', $nomes) . ').');
    }
    $fullchain = trim($cert) . "\n";
    if ($cadeia !== null && trim($cadeia) !== '') {
        if (!preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $cadeia, $mm)) {
            throw new RuntimeException('O ficheiro da cadeia não contém certificados.');
        }
        // Cada certificado da cadeia tem de ter emitido o anterior (ordem certa, intermediário do emissor certo)
        $anterior = $x509;
        foreach ($mm[0] as $pem) {
            $c509 = @openssl_x509_read($pem);
            if (!$c509) {
                throw new RuntimeException('A cadeia contém um certificado inválido.');
            }
            $pa = openssl_x509_parse($anterior);
            $pc = openssl_x509_parse($c509);
            $pub = openssl_pkey_get_public($c509);
            if ($pa['issuer'] != $pc['subject'] || !$pub || openssl_x509_verify($anterior, $pub) !== 1) {
                throw new RuntimeException('A cadeia não corresponde ao certificado: «' . ($pc['subject']['CN'] ?? '?') . '» não emitiu «'
                    . ($pa['subject']['CN'] ?? '?') . '» (ordem errada, ou intermediário de outro emissor).');
            }
            $fullchain .= $pem . "\n";
            $anterior = $c509;
        }
    }
    openssl_pkey_export($pk, $chaveLimpa);

    @mkdir(DIR_PROPRIO, 0700, true);
    chmod(DIR_PROPRIO, 0700);
    // Primeiro com outros nomes: só depois de o nginx aceitar a configuração se trocam os ficheiros
    // e o modo. Se falhar, o certificado anterior e o ssl.json ficam como estavam.
    $novos = ['fullchain.pem' => DIR_PROPRIO . '/fullchain.novo.pem', 'privkey.pem' => DIR_PROPRIO . '/privkey.novo.pem'];
    foreach (['fullchain.pem' => [$fullchain, 0644], 'privkey.pem' => [$chaveLimpa, 0600]] as $nome => [$conteudo, $modo]) {
        $tmp = DIR_PROPRIO . '/.' . $nome . '.tmp';
        file_put_contents($tmp, $conteudo);
        chmod($tmp, $modo);
        rename($tmp, $novos[$nome]);
    }
    $c = conf_ssl();
    $c['modo'] = 'proprio';
    try {
        aplicar_nginx($I, $c + ['_cert' => ['cert' => $novos['fullchain.pem'], 'chave' => $novos['privkey.pem']]]);
    } catch (Throwable $e) {
        @unlink($novos['fullchain.pem']);
        @unlink($novos['privkey.pem']);
        throw $e;
    }
    rename($novos['fullchain.pem'], DIR_PROPRIO . '/fullchain.pem');
    rename($novos['privkey.pem'], DIR_PROPRIO . '/privkey.pem');
    guardar_conf_ssl($c);
    aplicar_nginx($I, $c);
    $log = 'Certificado de ' . ($x['issuer']['O'] ?? $x['issuer']['CN'] ?? '?') . ' para ' . implode(', ', $nomes)
         . ', válido até ' . date('d/m/Y', (int)$x['validTo_time_t']) . '.';
    return 'Certificado próprio instalado.';
}

function op_https(array $I, array $pedido): string
{
    $c = conf_ssl();
    $on = !empty($pedido['forcar_https']);
    if ($on && !caminhos_cert($I, $c)) {
        throw new RuntimeException('Instale primeiro um certificado.');
    }
    $c['forcar_https'] = $on;
    guardar_conf_ssl($c);
    aplicar_nginx($I, $c);
    return $on ? 'HTTPS obrigatório ativo: os acessos por HTTP são redirecionados para HTTPS.' : 'HTTPS obrigatório desativado.';
}

function op_remover(array $I): string
{
    $c = conf_ssl();
    $c['modo'] = 'nenhum';
    $c['forcar_https'] = false;
    guardar_conf_ssl($c);
    aplicar_nginx($I, $c);
    return "Certificado removido do site; o site funciona só por HTTP. (Os ficheiros do Let's Encrypt são mantidos e podem voltar a ser usados.)";
}

// ---------------------------------------------------------------- principal

$arg  = $argv[1] ?? '';
$lock = fopen('/run/dnsbl-ssl.lock', 'c');
if (!$lock) {
    exit(1);
}
const MARCA_RECARREGAR = '/run/dnsbl-ssl.recarregar';
if ($arg === '--renovado') {
    // Chamado pelo certbot. Se o próprio agente está a correr (foi ele que chamou o
    // certbot), não esperar pelo bloqueio: esperar aqui bloqueava os dois para sempre.
    // Deixa uma marca: o agente recarrega o nginx antes de libertar o bloqueio
    // (a renovação automática pode coincidir com outra operação, ex.: --estado).
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        @touch(MARCA_RECARREGAR);
        exit(0);
    }
} elseif (!flock($lock, LOCK_EX)) {
    exit(1);
}
register_shutdown_function(function () {
    if (is_file(MARCA_RECARREGAR)) {
        @unlink(MARCA_RECARREGAR);
        recarregar_nginx();
        registo('nginx recarregado depois de uma renovação feita durante outra operação');
    }
});

try {
    $I = ler_instalacao();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

// Com o bloqueio obtido, nenhuma operação está a decorrer: um em_curso.json que exista ficou de um agente
// interrompido a meio (limite de tempo, reinício) e impediria o backoffice de fazer novos pedidos
apagar_troca($I, 'em_curso.json');

// Primeira utilização: aproveitar um certificado Let's Encrypt já existente
if (!is_file(CONF_SSL)) {
    $le = '/etc/letsencrypt/live/' . $I['DOMINIO'] . '/fullchain.pem';
    guardar_conf_ssl(is_file($le)
        ? ['modo' => 'letsencrypt', 'forcar_https' => true, 'email' => '']
        : ['modo' => 'nenhum', 'forcar_https' => false, 'email' => '']);
}

try {
    if ($arg === '--nginx') {
        aplicar_nginx($I, conf_ssl());
        publicar_estado($I);
        exit(0);
    }
    if ($arg === '--estado') {
        publicar_estado($I);
        exit(0);
    }
    if ($arg === '--renovado') {
        recarregar_nginx();
        registo('certificado renovado pelo certbot');
        publicar_estado($I);
        exit(0);
    }
} catch (Throwable $e) {
    registo('erro: ' . $e->getMessage());
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

// Processar o pedido do backoffice
try {
    $txt = ler_troca($I, 'pedido.json', 65536);
} catch (Throwable $e) {
    apagar_troca($I, 'pedido.json');
    registo('pedido rejeitado: ' . $e->getMessage());
    exit(1);
}
if ($txt === null) {
    exit(0);
}
// Operação em curso (v2.11): o backoffice continua a mostrar «A executar…» enquanto o certbot trabalha
$pedidoTmp = json_decode($txt, true);
try {
    escrever_troca($I, 'em_curso.json', json_encode(['acao' => is_array($pedidoTmp) ? (string)($pedidoTmp['acao'] ?? '') : '', 'desde' => date('Y-m-d H:i:s')]));
} catch (Throwable $e) {
    registo('aviso: não foi possível gravar em_curso.json: ' . $e->getMessage());
}
register_shutdown_function(function () use ($I) {
    try {
        apagar_troca($I, 'em_curso.json');
    } catch (Throwable $e) {
    }
});
apagar_troca($I, 'pedido.json');

$pedido = json_decode($txt, true);
$id   = is_array($pedido) && preg_match('/^[a-f0-9]{16}$/', (string)($pedido['id'] ?? '')) ? (string)$pedido['id'] : '';
$acao = is_array($pedido) ? (string)($pedido['acao'] ?? '') : '';
$log  = '';
registo("pedido {$id}: {$acao}");

try {
    if ($id === '') {
        throw new RuntimeException('Pedido inválido.');
    }
    switch ($acao) {
        case 'emitir':   $msg = op_emitir($I, $pedido, $log); break;
        case 'renovar':  $msg = op_renovar($I, $pedido, $log); break;
        case 'carregar': $msg = op_carregar($I, $log); break;
        case 'https':    $msg = op_https($I, $pedido); break;
        case 'remover':  $msg = op_remover($I); break;
        case 'estado':   $msg = 'Estado atualizado.'; break;
        default: throw new RuntimeException('Ação desconhecida.');
    }
    $res = 'ok';
} catch (Throwable $e) {
    $msg = $e->getMessage();
    $res = 'erro';
    // A mensagem do nginx -t vai para o registo, não para o texto principal
    if (strpos($msg, "\n") !== false) {
        [$msg, $extra] = explode("\n", $msg, 2);
        $log = trim($log . "\n" . $extra);
    }
}
registo("pedido {$id}: {$res} — {$msg}");

$ultimo = [
    'id'        => $id !== '' ? $id : bin2hex(random_bytes(8)),
    'acao'      => $acao,
    'resultado' => $res,
    'mensagem'  => $msg,
    'log'       => implode("\n", array_slice(explode("\n", trim($log)), -25)),
    'quando'    => date('Y-m-d H:i:s'),
];
try {
    publicar_estado($I, $ultimo);
} catch (Throwable $e) {
    registo('erro ao publicar o estado: ' . $e->getMessage());
}
exit($res === 'ok' ? 0 : 1);
