<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/**
 * Interpreta um IPv4 ou uma rede CIDR.
 * Devolve ['cidr', 'start', 'end', 'prefix', 'adjusted'] ou null com $error preenchido.
 */
function ip_parse(string $input, ?string &$error = null): ?array
{
    $s = trim($input);
    if ($s === '') {
        $error = 'Valor vazio.';
        return null;
    }
    $prefix = 32;
    $ip = $s;
    if (strpos($s, '/') !== false) {
        [$ip, $p] = explode('/', $s, 2);
        if ($p === '' || !ctype_digit($p) || (int)$p > 32) {
            $error = "Prefixo inválido em «{$s}».";
            return null;
        }
        $prefix = (int)$p;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        $error = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? "«{$s}» é IPv6, que ainda não é suportado."
            : "«{$s}» não é um IP nem uma rede válida.";
        return null;
    }
    $long  = ip2long($ip);
    $mask  = $prefix === 0 ? 0 : ((0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF);
    $start = $long & $mask;
    $end   = $start | (~$mask & 0xFFFFFFFF);
    $cidr  = $prefix === 32 ? long2ip($start) : long2ip($start) . '/' . $prefix;
    return [
        'cidr'     => $cidr,
        'start'    => $start,
        'end'      => $end,
        'prefix'   => $prefix,
        'adjusted' => $start !== $long,
    ];
}

function ip_count(array $r): int
{
    return (int)$r['end'] - (int)$r['start'] + 1;
}

function ip_reversed(string $ip): string
{
    return implode('.', array_reverse(explode('.', $ip)));
}

/** Intervalos que nunca fazem sentido numa DNSBL pública. */
function ip_reserved_ranges(): array
{
    return [
        '0.0.0.0/8'       => 'rede «this network»',
        '10.0.0.0/8'      => 'rede privada',
        '100.64.0.0/10'   => 'rede CGNAT',
        '127.0.0.0/8'     => 'loopback',
        '169.254.0.0/16'  => 'link-local',
        '172.16.0.0/12'   => 'rede privada',
        '192.0.0.0/24'    => 'reservado IETF',
        '192.0.2.0/24'    => 'documentação',
        '192.168.0.0/16'  => 'rede privada',
        '198.18.0.0/15'   => 'testes de desempenho',
        '198.51.100.0/24' => 'documentação',
        '203.0.113.0/24'  => 'documentação',
        '224.0.0.0/4'     => 'multicast',
        '240.0.0.0/4'     => 'reservado',
    ];
}

function ip_reserved_match(array $r): ?string
{
    foreach (ip_reserved_ranges() as $cidr => $label) {
        $x = ip_parse($cidr);
        if ($x && $r['start'] <= $x['end'] && $x['start'] <= $r['end']) {
            return "{$label}, {$cidr}";
        }
    }
    return null;
}

/** Nome reverso (PTR) de um IP, ou null. */
function ip_ptr(string $ip): ?string
{
    static $cache = [];
    if (!array_key_exists($ip, $cache)) {
        $host = @gethostbyaddr($ip);
        $cache[$ip] = ($host && $host !== $ip) ? strtolower(rtrim($host, '.')) : null;
    }
    return $cache[$ip];
}

/** O nome corresponde aos padrões dos nossos servidores (Protegidos → Servidores próprios, ex.: *.3rhost.pt)? */
function nome_servidor_proprio(string $host): bool
{
    $host = strtolower(rtrim($host, '.'));
    // Padrões gravados antes da v2.11 sem validação: os demasiado largos («*», «*.pt») são ignorados
    $erro = null;
    $pads = servidores_padroes_validar(setting('den_servidores'), $erro);
    foreach ($pads === null ? array_filter(preg_split('/[\s,;]+/', strtolower(setting('den_servidores'))), fn ($x) => servidores_padroes_validar($x) !== null) : explode(' ', $pads) as $p) {
        if ($p !== '' && fnmatch($p, $host)) {
            return true;
        }
    }
    return false;
}

/**
 * Servidor próprio: o nome reverso corresponde aos padrões E esse nome aponta
 * de volta para o mesmo IP (confirmação nos dois sentidos). Sem a segunda
 * verificação, um spammer poderia pôr «mail.3rhost.pt» no nome reverso do seu
 * IP para nunca ser bloqueado. Devolve o nome, ou null.
 */
function ip_servidor_proprio(string $ip): ?string
{
    static $cache = [];
    if (array_key_exists($ip, $cache)) {
        return $cache[$ip];
    }
    $cache[$ip] = null;
    $ptr = ip_ptr($ip);
    if ($ptr && nome_servidor_proprio($ptr)) {
        $ips = @gethostbynamel($ptr) ?: [];
        if (in_array($ip, $ips, true)) {
            $cache[$ip] = $ptr;
        }
    }
    return $cache[$ip];
}

/** O nome reverso $ptr aponta de volta para $ip? (confirmação nos dois sentidos; um PTR pode ser escolhido por quem tem o IP) */
function ptr_confirmado(string $ip, string $ptr): bool
{
    if ($ptr === '') {
        return false;
    }
    return in_array($ip, @gethostbynamel($ptr) ?: [], true);
}

/** Fornecedores de envio partilhados, identificados pelo PTR. */
function ptr_provider(?string $ptr): ?string
{
    if (!$ptr) {
        return null;
    }
    $providers = [
        'google.com'            => 'Google',
        '1e100.net'             => 'Google',
        'outlook.com'           => 'Microsoft',
        'hotmail.com'           => 'Microsoft',
        'microsoft.com'         => 'Microsoft',
        'amazonses.com'         => 'Amazon SES',
        'sendgrid.net'          => 'SendGrid',
        'mcsv.net'              => 'Mailchimp',
        'mcdlv.net'             => 'Mailchimp',
        'rsgsv.net'             => 'Mailchimp',
        'mandrillapp.com'       => 'Mailchimp (Mandrill)',
        'mailgun.net'           => 'Mailgun',
        'mailgun.org'           => 'Mailgun',
        'sparkpostmail.com'     => 'SparkPost',
        'sendinblue.com'        => 'Brevo',
        'brevo.com'             => 'Brevo',
        'yahoo.com'             => 'Yahoo',
        'yahoo.net'             => 'Yahoo',
        'apple.com'             => 'Apple iCloud',
        'icloud.com'            => 'Apple iCloud',
        'zoho.com'              => 'Zoho',
        'zoho.eu'               => 'Zoho',
        'gmx.net'               => 'GMX',
        'web.de'                => 'Web.de',
        'mail.ru'               => 'Mail.ru',
        'yandex.net'            => 'Yandex',
        'protonmail.ch'         => 'Proton',
        'messagingengine.com'   => 'Fastmail',
        'mtasv.net'             => 'Postmark',
        'mailjet.com'           => 'Mailjet',
        'exacttarget.com'       => 'Salesforce Marketing Cloud',
        'sapo.pt'               => 'SAPO / MEO',
        'ovh.net'               => null, // genérico de alojamento: não assinalar
    ];
    // Sufixos guardados em cada fornecedor (Fornecedores → «Sufixo do nome reverso»)
    static $daTabela = null;
    if ($daTabela === null) {
        $daTabela = [];
        try {
            foreach (db()->query("SELECT name, ptr_suffix FROM providers WHERE active = 1 AND ptr_suffix <> ''") as $row) {
                foreach (preg_split('/\s+/', strtolower(trim($row['ptr_suffix']))) as $suf) {
                    if ($suf !== '') {
                        $daTabela[$suf] = $row['name'];
                    }
                }
            }
        } catch (Throwable $e) {
            $daTabela = [];
        }
    }
    $providers = $daTabela + $providers;
    $ptr = strtolower(rtrim($ptr, '.'));
    foreach ($providers as $suffix => $name) {
        if ($name === null) {
            continue;
        }
        if ($ptr === $suffix || substr($ptr, -strlen($suffix) - 1) === '.' . $suffix) {
            return $name;
        }
    }
    return null;
}

/** Primeiro intervalo protegido que se sobrepõe a $r. */
function find_protected(PDO $db, array $r): ?array
{
    $st = $db->prepare('SELECT * FROM protected WHERE ip_start <= :e AND ip_end >= :s ORDER BY ip_start LIMIT 1');
    $st->execute([':s' => $r['start'], ':e' => $r['end']]);
    return $st->fetch() ?: null;
}

/**
 * Valida e normaliza os padrões dos servidores próprios (den_servidores), usados em Protegidos e nas Denúncias.
 * Cada padrão é um nome ou «*.domínio», com pelo menos dois rótulos fixos (recusa «*», «*.pt», «*.com.pt»).
 * Devolve o texto normalizado (minúsculas, separado por espaços) ou null com $erro preenchido.
 */
function servidores_padroes_validar(string $texto, ?string &$erro = null): ?string
{
    $pads = array_values(array_filter(preg_split('/[\s,;]+/', strtolower(trim($texto)))));
    if (!$pads) {
        $erro = 'Indique um ou mais nomes, separados por espaços (ex.: *.3rhost.pt).';
        return null;
    }
    foreach ($pads as $p) {
        if (!preg_match('/^(\*\.)?([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $p)) {
            $erro = "«{$p}» não é válido: use um nome (mail.3rhost.pt) ou *.domínio (*.3rhost.pt).";
            return null;
        }
        $fixo = preg_replace('/^\*\./', '', $p);
        if ($fixo !== $p && (substr_count($fixo, '.') < 1 || preg_match('/^(com|org|net|gov|edu|co|ac|nome|publ)\.[a-z]{2}$/', $fixo))) {
            $erro = "«{$p}» é demasiado largo: abrangeria servidores de outras entidades.";
            return null;
        }
    }
    return implode(' ', array_unique($pads));
}

/**
 * Intervalo protegido que contém $r por inteiro (bloquear $r não teria efeito).
 * Com $soManuais, ignora as exceções criadas por pedidos de remoção (origem «remocao»).
 * Havendo vários, devolve primeiro um manual.
 */
function find_protected_containing(PDO $db, array $r, bool $soManuais = false): ?array
{
    $st = $db->prepare('SELECT * FROM protected WHERE ip_start <= :s AND ip_end >= :e'
        . ($soManuais ? " AND origem <> 'remocao'" : '') . " ORDER BY origem = 'remocao', ip_start LIMIT 1");
    $st->execute([':s' => $r['start'], ':e' => $r['end']]);
    return $st->fetch() ?: null;
}

/** Retira as exceções de pedidos de remoção que contêm $r (ao voltar a bloquear). Devolve os CIDR retirados. */
function excecoes_remocao_retirar(PDO $db, array $r, string $motivo): array
{
    $st = $db->prepare("SELECT * FROM protected WHERE origem = 'remocao' AND ip_start <= :s AND ip_end >= :e");
    $st->execute([':s' => $r['start'], ':e' => $r['end']]);
    $out = [];
    foreach ($st->fetchAll() as $p) {
        $db->prepare('DELETE FROM protected WHERE id = ?')->execute([$p['id']]);
        log_history('protegido_removido', $p['cidr'], $p['description'] . ' — ' . $motivo);
        $out[] = $p['cidr'];
    }
    return $out;
}

/** Intervalos protegidos dentro de $r (ficam de fora do bloqueio). */
function find_protected_inside(PDO $db, array $r): array
{
    $st = $db->prepare('SELECT * FROM protected WHERE ip_start >= :s AND ip_end <= :e ORDER BY ip_start');
    $st->execute([':s' => $r['start'], ':e' => $r['end']]);
    return $st->fetchAll();
}

/**
 * Entrada ativa que já cobre totalmente $r.
 * Com $expira (null = sem expiração, ou a data pretendida), só conta uma entrada que dure pelo menos
 * o mesmo tempo: um bloqueio permanente não é recusado por existir outro que expira amanhã.
 */
function find_covering_active(PDO $db, array $r, int $exceptId = 0, $expira = false): ?array
{
    $sql = 'SELECT * FROM entries WHERE ' . sql_active() . ' AND ip_start <= :s AND ip_end >= :e AND id <> :id';
    $par = [':now' => now(), ':s' => $r['start'], ':e' => $r['end'], ':id' => $exceptId];
    if ($expira === null) {
        $sql .= ' AND expires_at IS NULL';
    } elseif (is_string($expira) && $expira !== '') {
        $sql .= ' AND (expires_at IS NULL OR expires_at >= :ate)';
        $par[':ate'] = $expira;
    }
    $st = $db->prepare($sql . ' ORDER BY expires_at IS NULL DESC, expires_at DESC, ip_start LIMIT 1');
    $st->execute($par);
    return $st->fetch() ?: null;
}
