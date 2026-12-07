<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.7 — atualizações a partir das releases do GitHub
 *
 * Lê a release mais recente do repositório (Definições → Atualizações),
 * descarrega o ZIP anexado (dnsbl-vX.Y.zip) e entrega-o ao sistema de
 * atualizações normal: verificação, cópia de segurança e instalação.
 * Repositórios privados precisam de um token só de leitura.
 */

const GH_API        = 'https://api.github.com';
const GH_CACHE_TTL  = 600;        // 10 minutos entre consultas manuais repetidas
const GH_AUTO_TTL   = 43200;      // verificação automática a cada 12 horas

function gh_repo(): string
{
    $r = trim(setting('github_repo'));
    return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $r) ? $r : '';
}

/** Pedido HTTP ao GitHub. Usa a extensão curl se existir; senão, os streams do PHP. */
function gh_http(string $url, string $accept, int $maxBytes = 2097152, ?string $saveTo = null): array
{
    $headers = [
        'User-Agent: DNSBL/' . APP_VERSION,
        'Accept: ' . $accept,
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    $token = trim(setting('github_token'));
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $out = ['ok' => false, 'status' => 0, 'body' => '', 'error' => ''];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $fh = $saveTo ? fopen($saveTo, 'wb') : null;
        $got = 0;
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION  => function ($c, $data) use (&$out, &$got, $fh, $maxBytes) {
                $got += strlen($data);
                if ($got > $maxBytes) {
                    return 0; // interrompe
                }
                if ($fh) {
                    fwrite($fh, $data);
                } else {
                    $out['body'] .= $data;
                }
                return strlen($data);
            },
        ]);
        $ok = curl_exec($ch);
        $out['status'] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($ok === false) {
            $out['error'] = $got > $maxBytes ? 'resposta demasiado grande' : curl_error($ch);
        }
        curl_close($ch);
        if ($fh) {
            fclose($fh);
        }
    } else {
        $ctx = stream_context_create(['http' => [
            'method'          => 'GET',
            'header'          => implode("\r\n", $headers),
            'timeout'         => 60,
            'follow_location' => 1,
            'max_redirects'   => 5,
            'ignore_errors'   => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $out['status'] = (int)$m[1]; // fica o último (depois dos redirecionamentos)
            }
        }
        if ($body === false) {
            $out['error'] = 'sem ligação ao GitHub';
        } elseif (strlen($body) > $maxBytes) {
            $out['error'] = 'resposta demasiado grande';
        } elseif ($saveTo) {
            file_put_contents($saveTo, $body);
        } else {
            $out['body'] = $body;
        }
    }
    $out['ok'] = $out['error'] === '' && $out['status'] >= 200 && $out['status'] < 300;
    return $out;
}

/** Última verificação guardada. */
function gh_cached(): array
{
    $c = json_decode(setting('github_cache'), true);
    return is_array($c) ? $c : [];
}

/**
 * Consulta a release mais recente.
 * Sem $force, usa o resultado guardado se tiver menos de $ttl segundos.
 */
function gh_check(bool $force = false, int $ttl = GH_CACHE_TTL): array
{
    $cache = gh_cached();
    if (!$force && !empty($cache['checked_at']) && strtotime($cache['checked_at']) > time() - $ttl) {
        return $cache;
    }
    $repo = gh_repo();
    $res = ['ok' => false, 'error' => '', 'repo' => $repo, 'checked_at' => now()];
    if ($repo === '') {
        $res['error'] = 'Indique o repositório no formato dono/nome.';
        setting_set('github_cache', json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $res;
    }

    $r = gh_http(GH_API . '/repos/' . $repo . '/releases/latest', 'application/vnd.github+json');
    if (!$r['ok']) {
        if ($r['status'] === 404) {
            $res['error'] = 'O repositório não existe, é privado sem token, ou ainda não tem nenhuma versão publicada (release).';
        } elseif ($r['status'] === 401) {
            $res['error'] = 'O token não é válido.';
        } elseif ($r['status'] === 403 || $r['status'] === 429) {
            $res['error'] = 'O GitHub limitou temporariamente os pedidos. Tente daqui a uma hora (ou use um token).';
        } else {
            $res['error'] = 'Não foi possível contactar o GitHub' . ($r['error'] !== '' ? ': ' . $r['error'] : " (HTTP {$r['status']})") . '.';
        }
    } else {
        $j = json_decode($r['body'], true);
        $tag = (string)($j['tag_name'] ?? '');
        $version = ltrim($tag, 'vV');
        $asset = null;
        foreach ((array)($j['assets'] ?? []) as $a) {
            if (preg_match('/^dnsbl-v[0-9][0-9A-Za-z.\-]*\.zip$/', (string)($a['name'] ?? ''))) {
                $asset = [
                    'name'   => (string)$a['name'],
                    'url'    => (string)$a['url'],
                    'size'   => (int)($a['size'] ?? 0),
                    'digest' => (string)($a['digest'] ?? ''),
                ];
                break;
            }
        }
        if (!preg_match('/^[0-9][0-9A-Za-z.\-]*$/', $version)) {
            $res['error'] = "A release mais recente tem uma etiqueta inválida ({$tag}). Use etiquetas como v1.8.";
        } else {
            $res += [
                'version'   => $version,
                'tag'       => $tag,
                'name'      => (string)($j['name'] ?? $tag),
                'notes'     => mb_substr((string)($j['body'] ?? ''), 0, 5000),
                'published' => isset($j['published_at']) ? date('Y-m-d H:i:s', strtotime((string)$j['published_at'])) : '',
                'html_url'  => (string)($j['html_url'] ?? ''),
                'asset'     => $asset,
            ];
            $res['ok'] = true;
            if (!$asset) {
                $res['error'] = "A release {$tag} não tem o ficheiro dnsbl-v{$version}.zip anexado.";
            }
        }
    }
    setting_set('github_cache', json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $res;
}

/** Há uma versão mais recente no GitHub (segundo a última verificação)? */
function gh_update_available(): ?string
{
    $c = gh_cached();
    if (!empty($c['ok']) && !empty($c['asset']) && !empty($c['version'])
        && version_compare((string)$c['version'], APP_VERSION, '>')) {
        return (string)$c['version'];
    }
    return null;
}

/**
 * Descarrega o ZIP da release para «pendente» (data/atualizacoes/pendente.zip).
 * A instalação continua a ser confirmada na página Atualizações.
 */
function gh_download_pending(): array
{
    $rel = gh_check(true);
    if (empty($rel['ok']) || empty($rel['asset'])) {
        throw new RuntimeException($rel['error'] ?: 'Não há nenhum pacote para descarregar.');
    }
    $a = $rel['asset'];
    if ($a['size'] > UPD_MAX_UPLOAD) {
        throw new RuntimeException('O pacote da release é demasiado grande.');
    }
    $pending = upd_pending_path();
    $tmp = $pending . '.descarga';
    @unlink($tmp);
    $r = gh_http($a['url'], 'application/octet-stream', UPD_MAX_UPLOAD, $tmp);
    if (!$r['ok'] || !is_file($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        throw new RuntimeException('Não foi possível descarregar o pacote' . ($r['error'] !== '' ? ': ' . $r['error'] : " (HTTP {$r['status']})") . '.');
    }
    if (preg_match('/^sha256:([a-f0-9]{64})$/', $a['digest'], $m) && !hash_equals($m[1], hash_file('sha256', $tmp))) {
        @unlink($tmp);
        throw new RuntimeException('O pacote descarregado não corresponde ao publicado no GitHub (SHA-256 diferente). Nada foi instalado.');
    }
    $info = upd_inspect($tmp);
    if (!$info['ok']) {
        @unlink($tmp);
        throw new RuntimeException($info['error']);
    }
    if ($info['version'] !== $rel['version']) {
        @unlink($tmp);
        throw new RuntimeException("O pacote diz ser a versão {$info['version']}, mas a release é a {$rel['version']}. Nada foi instalado.");
    }
    rename($tmp, $pending);
    file_put_contents($pending . '.json', json_encode([
        'name'   => $a['name'],
        'at'     => now(),
        'origem' => 'GitHub ' . $rel['repo'] . ' (' . $rel['tag'] . ')',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $rel;
}
