<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v2.11 — comunicação com o agente SSL
 *
 * O backoffice corre sem privilégios. As operações sobre certificados e
 * nginx são feitas pelo agente /usr/local/lib/dnsbl/ssl-agente.php (root),
 * instalado pelo instalador do servidor (v2.2 ou superior).
 *
 *   data/ssl/pedido.json   pedido do backoffice (o agente apaga-o ao ler)
 *   data/ssl/em_curso.json operação que o agente está a executar (v2.11; apagado no fim)
 *   data/ssl/estado.json   estado e resultado da última operação (escrito pelo agente)
 *   data/ssl/upload/       certificado próprio a instalar (apagado pelo agente)
 */

/** Uma operação em curso há mais tempo do que isto morreu (o systemd termina o agente ao fim de 15 minutos). */
const SSL_CURSO_MAX = 1200;

function ssl_dir(string $sub = ''): string
{
    $d = APP_ROOT . '/data/ssl' . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    return $d;
}

/** Estado publicado pelo agente, ou null se o agente nunca correu. */
function ssl_estado(): ?array
{
    $f = ssl_dir() . '/estado.json';
    if (!is_file($f)) {
        return null;
    }
    $e = json_decode((string)file_get_contents($f), true);
    return is_array($e) ? $e : null;
}

/** Há um pedido à espera do agente ou a ser executado? Devolve a idade em segundos, ou null. */
function ssl_pedido_pendente(): ?int
{
    foreach (['pedido.json', 'em_curso.json'] as $n) {
        $f = ssl_dir() . '/' . $n;
        if (is_file($f)) {
            if ($n === 'em_curso.json' && filemtime($f) < time() - SSL_CURSO_MAX) {
                @unlink($f); // o agente foi interrompido a meio e não o apagou: não bloqueia as operações seguintes
                continue;
            }
            return max(0, time() - (int)filemtime($f));
        }
    }
    return null;
}

/** Operação em execução pelo agente (['acao', 'desde']), ou null. */
function ssl_em_curso(): ?array
{
    $f = ssl_dir() . '/em_curso.json';
    if (!is_file($f)) {
        return null;
    }
    $e = json_decode((string)file_get_contents($f), true);
    return is_array($e) ? $e : ['acao' => '', 'desde' => date('Y-m-d H:i:s', (int)filemtime($f))];
}

/** Cria um pedido para o agente. Devolve o identificador ou lança exceção. */
function ssl_pedir(array $pedido): string
{
    if (ssl_pedido_pendente() !== null) {
        throw new RuntimeException('Já há uma operação em curso. Aguarde que termine.');
    }
    $pedido['id']         = bin2hex(random_bytes(8));
    $pedido['quando']     = now();
    $pedido['utilizador'] = username();
    $dir = ssl_dir();
    $tmp = $dir . '/.pedido-' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($pedido, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false
        || !@rename($tmp, $dir . '/pedido.json')) {
        @unlink($tmp);
        throw new RuntimeException('Não foi possível registar o pedido em data/ssl/.');
    }
    return $pedido['id'];
}

function ssl_acao_label(string $a): string
{
    return [
        'emitir'   => "Emitir certificado Let's Encrypt",
        'renovar'  => 'Renovar certificado',
        'carregar' => 'Instalar certificado próprio',
        'https'    => 'Alterar HTTPS obrigatório',
        'remover'  => 'Remover certificado',
        'estado'   => 'Atualizar estado',
    ][$a] ?? $a;
}
