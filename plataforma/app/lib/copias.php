<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v1.8 — cópias de segurança da base de dados
 *   dnsbl-diaria-AAAAMMDD.sqlite         cópia automática diária (mantém 14)
 *   dnsbl-manual-AAAAMMDD-HHMMSS.sqlite  cópia pedida no backoffice (mantém 10)
 *   dnsbl-AAAAMMDD-HHMMSS.sqlite         cópia antes de cada atualização (mantém 10)
 */

const COPIAS_DIARIAS = 14;
const COPIAS_MANUAIS = 10;

/** Copia a base de dados de forma consistente para $destino. */
function copia_bd(string $destino): void
{
    global $CONFIG;
    $db = db();
    try {
        // VACUUM INTO (SQLite 3.27+) gera uma cópia consistente e compacta
        $db->exec('VACUUM INTO ' . $db->quote($destino));
    } catch (Throwable $e) {
        $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        if (!@copy($CONFIG['db_path'], $destino)) {
            throw new RuntimeException('Não foi possível copiar a base de dados para ' . basename($destino) . '.');
        }
    }
    @chmod($destino, 0640);
    // Verificação da cópia (v2.11): uma cópia incoerente não fica marcada como boa
    try {
        $v = new PDO('sqlite:' . $destino, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $r = (string)$v->query('PRAGMA quick_check')->fetchColumn();
        $v = null;
    } catch (Throwable $e) {
        $r = $e->getMessage();
    }
    if ($r !== 'ok') {
        @unlink($destino);
        throw new RuntimeException('A cópia da base de dados não passou na verificação (' . mb_substr($r, 0, 120) . ').');
    }
}

function copias_podar(string $padrao, int $manter): void
{
    $f = glob(upd_dir('copias') . '/' . $padrao) ?: [];
    rsort($f);
    foreach (array_slice($f, $manter) as $velho) {
        @unlink($velho);
    }
}

/** Cópia diária (chamada pelas tarefas automáticas; no máximo uma por dia). */
function copia_diaria(): ?string
{
    if (setting('copia_diaria_em') === date('Y-m-d')) {
        return null;
    }
    $f = upd_dir('copias') . '/dnsbl-diaria-' . date('Ymd') . '.sqlite';
    try {
        @unlink($f);
        copia_bd($f);
        copias_podar('dnsbl-diaria-*.sqlite', COPIAS_DIARIAS);
        setting_set('copia_diaria_em', date('Y-m-d'));
        setting_set('copia_erro', '');
        return $f;
    } catch (Throwable $e) {
        if (setting('copia_erro') !== $e->getMessage()) {
            log_history('copia_falhou', 'cópia diária', $e->getMessage(), 'sistema');
        }
        setting_set('copia_erro', $e->getMessage());
        return null;
    }
}

function copia_manual(): string
{
    $f = upd_unique(upd_dir('copias') . '/dnsbl-manual-' . date('Ymd-His'), '.sqlite');
    copia_bd($f);
    copias_podar('dnsbl-manual-*.sqlite', COPIAS_MANUAIS);
    return $f;
}

/** Lista das cópias da base de dados, da mais recente para a mais antiga. */
function copias_lista(): array
{
    $out = [];
    foreach (glob(upd_dir('copias') . '/dnsbl-*.sqlite') ?: [] as $f) {
        $n = basename($f);
        if (preg_match('/^dnsbl-diaria-(\d{8})\.sqlite$/', $n, $m)) {
            $tipo = 'Diária';
        } elseif (preg_match('/^dnsbl-manual-(\d{8})-\d{6}(-\d+)?\.sqlite$/', $n)) {
            $tipo = 'Manual';
        } elseif (preg_match('/^dnsbl-\d{8}-\d{6}(-\d+)?\.sqlite$/', $n)) {
            $tipo = 'Antes de atualização';
        } else {
            continue;
        }
        $out[] = ['file' => $n, 'tipo' => $tipo, 'date' => date('Y-m-d H:i:s', (int)filemtime($f)), 'size' => (int)filesize($f)];
    }
    usort($out, fn ($a, $b) => strcmp($b['date'], $a['date']));
    return $out;
}

/** Caminho de uma cópia pelo nome (só ficheiros de cópia conhecidos), ou null. */
function copia_caminho(string $nome): ?string
{
    $nome = basename($nome);
    $ok = preg_match('/^dnsbl-(diaria-\d{8}|manual-\d{8}-\d{6}(-\d+)?|\d{8}-\d{6}(-\d+)?)\.sqlite$/', $nome)
       || preg_match('/^codigo-v[0-9A-Za-z.\-]+-\d{8}-\d{6}(-\d+)?\.zip$/', $nome);
    $f = upd_dir('copias') . '/' . $nome;
    return ($ok && is_file($f) && !is_link($f)) ? $f : null;
}
