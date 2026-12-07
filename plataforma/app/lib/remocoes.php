<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.9 — página pública de consulta e pedidos de remoção
 */

const PUB_CONSULTAS_HORA = 30;   // consultas por IP de origem e hora
const PUB_PEDIDOS_HORA   = 3;    // pedidos de remoção por IP de origem e hora

/** Regista um acesso público e diz se ainda está dentro do limite. */
function pub_limite(string $tipo, int $max): bool
{
    $db = db();
    $ip = client_ip();
    $db->prepare('DELETE FROM public_hits WHERE created_at < ?')->execute([date('Y-m-d H:i:s', strtotime('-1 day'))]);
    $st = $db->prepare('SELECT COUNT(*) FROM public_hits WHERE ip = ? AND kind = ? AND created_at >= ?');
    $st->execute([$ip, $tipo, date('Y-m-d H:i:s', strtotime('-1 hour'))]);
    if ((int)$st->fetchColumn() >= $max) {
        return false;
    }
    $db->prepare('INSERT INTO public_hits (ip, kind, created_at) VALUES (?, ?, ?)')->execute([$ip, $tipo, now()]);
    return true;
}

/** Estado público de um IP: entrada ativa que o bloqueia (ou null). */
function pub_estado_ip(string $ip): ?array
{
    $long = ip2long($ip);
    if ($long === false) {
        return null;
    }
    if (fornecedor_de_ip($ip)) {
        return null;
    }
    $db = db();
    $st = $db->prepare('SELECT * FROM protected WHERE ip_start <= ? AND ip_end >= ? LIMIT 1');
    $st->execute([$long, $long]);
    if ($st->fetch()) {
        return null;
    }
    $st = $db->prepare('SELECT * FROM entries WHERE ' . sql_active() . ' AND ip_start <= :ip AND ip_end >= :ip ORDER BY (ip_end - ip_start) LIMIT 1');
    $st->execute([':now' => now(), ':ip' => $long]);
    return $st->fetch() ?: null;
}

/**
 * Desafio de prova de trabalho contra robôs (v2.7, substitui a pergunta «Quanto é a + b?»).
 * O browser procura «n» tal que SHA-256(desafio + ":" + n) comece por PUB_POW_BITS bits a zero
 * (assets/pow.js; em média um milhão de cálculos, 1 a 4 segundos). O servidor confirma com um só cálculo.
 * O desafio fica na sessão, serve uma única vez e expira ao fim de 30 minutos.
 */
const PUB_POW_BITS = 20;

function pub_desafio(): string
{
    $d = bin2hex(random_bytes(16));
    $_SESSION['pub_desafio'] = $d;
    $_SESSION['pub_desde']   = time();
    return $d;
}

/** Confirma a solução e gasta o desafio (sucesso ou não). */
function pub_desafio_ok(string $n): bool
{
    $d     = (string)($_SESSION['pub_desafio'] ?? '');
    $desde = (int)($_SESSION['pub_desde'] ?? 0);
    unset($_SESSION['pub_desafio'], $_SESSION['pub_desde']);
    if ($d === '' || !preg_match('/^\d{1,12}$/', $n) || time() - $desde > 1800 || time() - $desde < 2) {
        return false;
    }
    $h = hash('sha256', $d . ':' . $n, true);
    $cheios = intdiv(PUB_POW_BITS, 8);
    for ($i = 0; $i < $cheios; $i++) {
        if ($h[$i] !== "\0") {
            return false;
        }
    }
    $resto = PUB_POW_BITS % 8;
    return $resto === 0 || (ord($h[$cheios]) >> (8 - $resto)) === 0;
}

function pub_pedidos_pendentes(): int
{
    return (int)db()->query("SELECT COUNT(*) FROM removal_requests WHERE status = 'pendente'")->fetchColumn();
}

/** Envia (se o SMTP estiver configurado) uma resposta ao requerente. */
function pub_responder(array $pedido, string $assunto, string $texto): bool
{
    if (setting('smtp_host') === '' || !filter_var(setting('email_de'), FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $zona = setting('zone');
    try {
        smtp_enviar([$pedido['email']], "[{$zona}] {$assunto}", $texto . "\n\n--\nLista negra {$zona}\nMensagem automática.");
        return true;
    } catch (Throwable $e) {
        log_history('alerta_falhou', 'Resposta a pedido de remoção', $e->getMessage(), 'sistema');
        return false;
    }
}
