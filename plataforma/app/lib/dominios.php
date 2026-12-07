<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v2.0 — bloquear por domínio ou email
 *
 * A DNSBL só bloqueia IPs. Um domínio é convertido nas redes de onde envia
 * correio (SPF, com os «include», e servidores MX). A proposta é sempre
 * revista antes de bloquear: redes de fornecedores protegidos, intervalos
 * protegidos e redes demasiado grandes nunca podem ser escolhidas.
 */

/** Domínios de email públicos: bloquear os seus IPs bloquearia toda a gente. */
function dominios_publicos(): array
{
    return [
        'gmail.com', 'googlemail.com', 'outlook.com', 'outlook.pt', 'hotmail.com', 'hotmail.pt', 'live.com', 'live.com.pt', 'msn.com',
        'yahoo.com', 'yahoo.pt', 'ymail.com', 'aol.com', 'icloud.com', 'me.com', 'mac.com', 'proton.me', 'protonmail.com',
        'gmx.com', 'gmx.net', 'gmx.de', 'web.de', 'zoho.com', 'zohomail.com', 'mail.com', 'yandex.com', 'yandex.ru', 'mail.ru',
        'sapo.pt', 'netcabo.pt', 'clix.pt', 'iol.pt', 'meo.pt', 'vodafone.pt', 'nos.pt', 'portugalmail.pt', 'aeiou.pt',
    ];
}

/** Normaliza o alvo: devolve [domínio, email ou ''] ou lança exceção. */
function dominio_alvo(string $alvo): array
{
    $alvo = strtolower(trim($alvo));
    $email = '';
    if (strpos($alvo, '@') !== false) {
        if (!filter_var($alvo, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException("«{$alvo}» não é um email válido.");
        }
        $email = $alvo;
        $alvo = substr(strrchr($alvo, '@'), 1);
    }
    $alvo = rtrim(preg_replace('#^https?://#', '', $alvo), '/.');
    if (!preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $alvo)) {
        throw new RuntimeException("«{$alvo}» não é um domínio válido.");
    }
    if (in_array($alvo, dominios_publicos(), true)) {
        throw new RuntimeException("{$alvo} é um serviço de email público, usado por milhões de pessoas. Bloquear os seus IPs bloquearia toda a gente que o usa.");
    }
    return [$alvo, $email];
}

/**
 * Domínio registável (aproximado) de um nome: os dois últimos rótulos, ou três quando o penúltimo
 * é um segundo nível habitual (com.pt, co.uk, com.br, …). Serve para distinguir o próprio domínio
 * dos serviços de terceiros incluídos no SPF.
 */
function dominio_registavel(string $nome): string
{
    $l = explode('.', strtolower(rtrim($nome, '.')));
    $n = count($l);
    if ($n <= 2) {
        return implode('.', $l);
    }
    $segundos = ['com', 'org', 'net', 'gov', 'edu', 'co', 'ac', 'nome', 'publ', 'int', 'ltd', 'plc', 'me', 'or', 'ne', 'go'];
    return in_array($l[$n - 2], $segundos, true) && strlen($l[$n - 1]) === 2
        ? implode('.', array_slice($l, -3))
        : implode('.', array_slice($l, -2));
}

/**
 * SPF com a origem de cada rede (para mostrar de onde veio).
 * Cada rede leva 'terceiro' => true quando vem de um registo SPF de outro domínio registável
 * (include:/redirect= para um serviço de envio de terceiros).
 */
function spf_detalhe(string $dominio, int &$consultas, array &$vistos, string $via, string $raiz = ''): array
{
    $dominio = strtolower(rtrim($dominio, '.'));
    if ($raiz === '') {
        $raiz = dominio_registavel($dominio);
    }
    $terceiro = dominio_registavel($dominio) !== $raiz;
    if (isset($vistos[$dominio]) || $consultas >= SPF_MAX_CONSULTAS) {
        return [];
    }
    $vistos[$dominio] = true;
    $consultas++;
    $spf = null;
    foreach (spf_txt($dominio) as $t) {
        if (preg_match('/^v=spf1(\s|$)/i', trim($t))) {
            $spf = trim($t);
            break;
        }
    }
    if ($spf === null) {
        return [];
    }
    $out = [];
    foreach (preg_split('/\s+/', $spf) as $termo) {
        $termo = ltrim($termo, '+');
        if ($termo === '' || in_array($termo[0], ['-', '~', '?'], true)) {
            continue;
        }
        if (preg_match('/^ip4:(.+)$/i', $termo, $m)) {
            $out[] = ['rede' => $m[1], 'via' => $via, 'terceiro' => $terceiro];
        } elseif (preg_match('/^(include:|redirect=)(.+)$/i', $termo, $m)) {
            $out = array_merge($out, spf_detalhe($m[2], $consultas, $vistos, 'SPF via ' . strtolower($m[2]), $raiz));
        } elseif (preg_match('#^a(?::([^/]+))?(?:/(\d+))?$#i', $termo, $m)) {
            $consultas++;
            $nome = ($m[1] ?? '') !== '' ? $m[1] : $dominio;
            foreach (spf_a($nome) as $ip) {
                $out[] = ['rede' => $ip . (isset($m[2]) && $m[2] !== '' ? '/' . $m[2] : ''), 'via' => "SPF a:{$nome}", 'terceiro' => $terceiro];
            }
        } elseif (preg_match('#^mx(?::([^/]+))?(?:/(\d+))?$#i', $termo, $m)) {
            $consultas++;
            $nome = ($m[1] ?? '') !== '' ? $m[1] : $dominio;
            foreach (array_slice(@dns_get_record($nome, DNS_MX) ?: [], 0, 10) as $x) {
                foreach (spf_a((string)$x['target']) as $ip) {
                    $out[] = ['rede' => $ip . (isset($m[2]) && $m[2] !== '' ? '/' . $m[2] : ''), 'via' => "SPF mx ({$x['target']})", 'terceiro' => $terceiro];
                }
            }
        }
    }
    return $out;
}

/**
 * Proposta de bloqueio para um domínio.
 * Devolve ['dominio', 'email', 'tem_spf', 'mx' => [], 'linhas' => [...]]; cada linha:
 *   cidr, via, ptr, estado (ok|aviso|fornecedor|protegido|bloqueado|grande|reservado|invalido), detalhe, escolher (bool)
 */
function dominio_proposta(string $alvo): array
{
    [$dominio, $email] = dominio_alvo($alvo);
    @set_time_limit(180);
    $db  = db();
    $min = (int)setting('min_prefix', '16');

    $consultas = 0;
    $vistos = [];
    $brutas = spf_detalhe($dominio, $consultas, $vistos, 'SPF');
    $temSpf = isset($vistos[$dominio]) && $brutas !== [];

    $mx = [];
    foreach (array_slice(@dns_get_record($dominio, DNS_MX) ?: [], 0, 10) as $x) {
        $mx[] = (string)$x['target'];
        foreach (spf_a((string)$x['target']) as $ip) {
            $brutas[] = ['rede' => $ip, 'via' => "MX {$x['target']}", 'terceiro' => false, 'so_mx' => true];
        }
    }

    $linhas = [];
    $ptrInicio = microtime(true);
    foreach ($brutas as $b) {
        $r = ip_parse((string)$b['rede']);
        if (!$r) {
            continue;
        }
        if (isset($linhas[$r['cidr']])) {
            if (strpos($linhas[$r['cidr']]['via'], $b['via']) === false) {
                $linhas[$r['cidr']]['via'] .= '; ' . $b['via'];
            }
            continue;
        }
        // Todas as origens desta rede (pode aparecer no SPF próprio, num serviço de terceiros e no MX)
        $origens   = array_values(array_filter($brutas, fn ($x) => ($rx = ip_parse((string)$x['rede'])) && $rx['cidr'] === $r['cidr']));
        $deTerceiro = !array_filter($origens, fn ($x) => empty($x['terceiro']));
        $soMx       = !array_filter($origens, fn ($x) => empty($x['so_mx']));
        $l = ['cidr' => $r['cidr'], 'via' => $b['via'], 'ptr' => '', 'estado' => 'ok', 'detalhe' => '', 'escolher' => true, 'ips' => ip_count($r)];

        if ($why = ip_reserved_match($r)) {
            [$l['estado'], $l['detalhe']] = ['reservado', "Intervalo reservado ({$why})."];
        } elseif ($pv = fornecedor_que_contem($db, $r)) {
            [$l['estado'], $l['detalhe']] = ['fornecedor', "Pertence a {$pv['name']}: fornecedor de email partilhado, nunca bloqueado."];
        } elseif ($r['prefix'] < $min) {
            [$l['estado'], $l['detalhe']] = ['grande', "Rede demasiado grande (o limite é /{$min}, em Definições)."];
        } elseif (($p = find_protected_containing($db, $r)) && $p['origem'] !== 'remocao') {
            [$l['estado'], $l['detalhe']] = ['protegido', "Dentro do intervalo protegido {$p['cidr']}."];
        } elseif ($c = find_covering_active($db, $r)) {
            [$l['estado'], $l['detalhe']] = ['bloqueado', "Já bloqueado pela entrada {$c['cidr']}."];
        } else {
            $avisos = [];
            if ($p) {
                $avisos[] = "Tem uma exceção por pedido de remoção ({$p['cidr']}): ao bloquear, a exceção é retirada.";
                $l['escolher'] = false;
            }
            if ($pd = fornecedores_dentro($db, $r)) {
                $avisos[] = 'Inclui ' . count($pd) . ' ' . (count($pd) === 1 ? 'rede' : 'redes') . ' de ' . implode(', ', array_unique(array_column($pd, 'name'))) . ' (ficam de fora).';
            }
            if ($pi = find_protected_inside($db, $r)) {
                $avisos[] = 'Inclui intervalos protegidos (ficam de fora).';
            }
            $proprios = $r['prefix'] < 32 ? servidores_proprios_dentro($db, $r) : [];
            if ($proprios) {
                $avisos[] = 'Inclui servidores próprios (' . implode(', ', array_map(fn ($ip, $n) => "{$ip} {$n}", array_keys($proprios), $proprios)) . '), que ficam em Protegidos ao bloquear.';
                $l['escolher'] = false;
            }
            if ($r['prefix'] < 24) {
                $avisos[] = 'Rede com ' . fmt_num(ip_count($r)) . ' endereços.';
                $l['escolher'] = false;
            }
            if ($deTerceiro) {
                $servicos = implode(', ', array_unique(array_map(fn ($x) => preg_replace('/^SPF (via |a:|mx \()|\)$/', '', $x['via']), $origens)));
                $avisos[] = "Rede de um serviço de envio de terceiros ({$servicos}): pode ser partilhada por muitos clientes. Se for um serviço legítimo, acrescente-o em Fornecedores.";
                $l['escolher'] = false;
            }
            if ($soMx) {
                $avisos[] = 'Servidor de receção (MX), não está no SPF: só bloqueie se também enviar o spam.';
                $l['escolher'] = false;
            }
            $prov = null;
            if ($r['prefix'] === 32 && microtime(true) - $ptrInicio < 12) {
                $l['ptr'] = (string)(ip_ptr($r['cidr']) ?? '');
                $prov = ptr_provider($l['ptr']);
                // O PTR pode ser escolhido por quem tem o IP: só conta se apontar de volta para o mesmo IP
                if ($prov && !ptr_confirmado($r['cidr'], $l['ptr'])) {
                    $avisos[] = "O nome reverso diz {$prov}, mas não aponta de volta para este IP (pode ser falso).";
                    $prov = null;
                }
            } elseif ($r['prefix'] === 32) {
                $avisos[] = 'Não houve tempo para verificar o nome reverso.';
                $l['escolher'] = false;
            }
            if ($r['prefix'] === 32 && $l['ptr'] !== '' && ($proprio = ip_servidor_proprio($r['cidr']))) {
                [$l['estado'], $l['detalhe']] = ['protegido', "Servidor próprio ({$proprio}): nunca bloqueado. Acrescente-o em Protegidos."];
            } elseif ($prov) {
                // Servidores de um fornecedor fora das redes do SPF (ex.: MX do Google): nunca bloqueados
                [$l['estado'], $l['detalhe']] = ['fornecedor', "O nome reverso indica {$prov}: servidor de um fornecedor partilhado, nunca bloqueado."];
            } elseif ($avisos) {
                [$l['estado'], $l['detalhe']] = ['aviso', implode(' ', $avisos)];
            }
        }
        if (!in_array($l['estado'], ['ok', 'aviso'], true)) {
            $l['escolher'] = false;
        }
        $linhas[$r['cidr']] = $l;
    }
    uasort($linhas, fn ($a, $b) => ip2long(explode('/', $a['cidr'])[0]) <=> ip2long(explode('/', $b['cidr'])[0]));

    return ['dominio' => $dominio, 'email' => $email, 'tem_spf' => $temSpf, 'mx' => $mx, 'linhas' => array_values($linhas)];
}

/** Domínios com entradas, com contagens. */
function dominios_bloqueados(): array
{
    $st = db()->prepare("SELECT substr(origin, 9) AS dominio,
            SUM(CASE WHEN " . sql_active() . " THEN 1 ELSE 0 END) AS ativas, COUNT(*) AS total, MAX(created_at) AS ultima
        FROM entries WHERE origin LIKE 'dominio:%' GROUP BY origin ORDER BY ultima DESC");
    $st->execute([':now' => now()]);
    return $st->fetchAll();
}
