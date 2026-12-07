<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v2.9 — atualizações pelo backoffice
 *
 * Um pacote é o ZIP de uma versão da DNSBL (com ou sem pasta de topo).
 * Nunca são substituídos: config/config.php e o conteúdo de data/
 * (base de dados, zona, cópias), exceto data/.htaccess e data/acesso-teste.txt.
 * Antes de instalar é criada uma cópia do código atual e da base de dados.
 * Se a instalação falhar a meio, o código anterior é reposto automaticamente.
 */

const UPD_MAX_FILES     = 3000;
const UPD_MAX_BYTES     = 60 * 1024 * 1024;  // tamanho descomprimido
const UPD_MAX_UPLOAD    = 20 * 1024 * 1024;
const UPD_KEEP_BACKUPS  = 10;

function upd_dir(string $sub): string
{
    $d = APP_ROOT . '/data/' . $sub;
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    return $d;
}

function upd_pending_path(): string
{
    return upd_dir('atualizacoes') . '/pendente.zip';
}

function upd_requirements(): array
{
    $root = APP_ROOT;
    return [
        'zip'      => class_exists('ZipArchive'),
        'sqlite'   => extension_loaded('pdo_sqlite'),
        'writable' => is_writable($root) && is_writable($root . '/app') && is_writable($root . '/data'),
    ];
}

/** Ficheiros do pacote que nunca são instalados. */
function upd_skip(string $rel): bool
{
    if ($rel === 'config/config.php' || strpos($rel, 'config/segredos.key') === 0) {
        return true; // a chave dos segredos nunca vem num pacote nem é substituída
    }
    if (strpos($rel, 'data/') === 0) {
        return !in_array($rel, ['data/.htaccess', 'data/acesso-teste.txt'], true);
    }
    return false;
}

/** Caminho relativo seguro (sem «..», absolutos, unidades ou caracteres nulos). */
function upd_safe_rel(string $name): ?string
{
    $n = str_replace('\\', '/', $name);
    if ($n === '' || $n[0] === '/' || strpos($n, "\0") !== false || strpos($n, ':') !== false
        || preg_match('#(^|/)\.\.(/|$)#', $n)) {
        return null;
    }
    // Caminhos com «./» ou «//» são recusados: escapariam à lista de ficheiros protegidos (config.php, chave, dados)
    $norm = implode('/', array_filter(explode('/', $n), fn ($p) => $p !== '' && $p !== '.'));
    if ($norm !== $n) {
        return null;
    }
    return $n;
}

/** Analisa um pacote ZIP sem instalar nada. */
function upd_inspect(string $zipPath): array
{
    $res = [
        'ok' => false, 'error' => '', 'version' => '', 'files' => [], 'skipped' => 0,
        'size' => is_file($zipPath) ? (int)filesize($zipPath) : 0,
        'sha256' => is_file($zipPath) ? hash_file('sha256', $zipPath) : '',
    ];
    if (!class_exists('ZipArchive')) {
        $res['error'] = 'O PHP deste site não tem a extensão zip ativa. Ative-a no ISPmanager, na versão de PHP do site.';
        return $res;
    }
    $z = new ZipArchive();
    if ($z->open($zipPath) !== true) {
        $res['error'] = 'O ficheiro não é um ZIP válido.';
        return $res;
    }

    $names = [];
    $total = 0;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $st = $z->statIndex($i);
        $name = (string)$st['name'];
        if ($name === '' || substr($name, -1) === '/') {
            continue;
        }
        $rel = upd_safe_rel($name);
        if ($rel === null) {
            $z->close();
            $res['error'] = 'O pacote contém um caminho inválido: ' . $name;
            return $res;
        }
        $names[$rel] = $i;
        $total += (int)$st['size'];
    }
    if (count($names) > UPD_MAX_FILES || $total > UPD_MAX_BYTES) {
        $z->close();
        $res['error'] = 'O pacote é demasiado grande para ser uma versão da DNSBL.';
        return $res;
    }

    // Pacote com ou sem pasta de topo (ex.: dnsbl-v1.4/)
    $prefix = '';
    if (!isset($names['index.php'])) {
        foreach ($names as $rel => $i) {
            if (preg_match('#^([^/]+)/index\.php$#', $rel, $m) && isset($names[$m[1] . '/app/bootstrap.php'])) {
                $prefix = $m[1] . '/';
                break;
            }
        }
    }
    if (!isset($names[$prefix . 'index.php'], $names[$prefix . 'app/bootstrap.php'])) {
        $z->close();
        $res['error'] = 'O ZIP não é um pacote da DNSBL (faltam index.php ou app/bootstrap.php).';
        return $res;
    }
    $boot = (string)$z->getFromIndex($names[$prefix . 'app/bootstrap.php']);
    if (!preg_match("/define\\('APP_VERSION',\\s*'([0-9][0-9A-Za-z.\\-]*)'\\)/", $boot, $m)) {
        $z->close();
        $res['error'] = 'Não foi possível identificar a versão do pacote.';
        return $res;
    }
    $res['version'] = $m[1];

    foreach ($names as $rel => $i) {
        if ($prefix !== '' && strpos($rel, $prefix) !== 0) {
            continue;
        }
        $r = substr($rel, strlen($prefix));
        if ($r === '' || upd_skip($r)) {
            $res['skipped']++;
            continue;
        }
        $res['files'][$r] = $i;
    }
    $z->close();
    $res['ok'] = true;
    return $res;
}

/** Nome livre para uma cópia (evita colisões no mesmo segundo). */
function upd_unique(string $base, string $ext): string
{
    $file = $base . $ext;
    for ($n = 2; file_exists($file); $n++) {
        $file = $base . '-' . $n . $ext;
    }
    return $file;
}

/** Cópia do código atual (tudo exceto data/). Devolve o caminho do ZIP. */
function upd_backup_code(): string
{
    $file = upd_unique(upd_dir('copias') . '/codigo-v' . APP_VERSION . '-' . date('Ymd-His'), '.zip');
    $z = new ZipArchive();
    if ($z->open($file, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Não foi possível criar a cópia de segurança do código.');
    }
    $base = rtrim(str_replace('\\', '/', APP_ROOT), '/') . '/';
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) {
            continue;
        }
        $path = str_replace('\\', '/', $f->getPathname());
        $rel  = substr($path, strlen($base));
        if (strpos($rel, 'data/') === 0 || strpos($rel, 'config/segredos.key') === 0 || str_ends_with($rel, '.tmp')) {
            continue; // a chave dos segredos não sai do servidor nas cópias transferíveis
        }
        $z->addFile($f->getPathname(), $rel);
    }
    if (!$z->close()) {
        throw new RuntimeException('Não foi possível gravar a cópia de segurança do código.');
    }
    return $file;
}

/** Cópia da base de dados (consistente, com VACUUM INTO, mesmo com escritas em simultâneo). */
function upd_backup_db(): string
{
    $file = upd_unique(upd_dir('copias') . '/dnsbl-' . date('Ymd-His'), '.sqlite');
    try {
        copia_bd($file);
    } catch (Throwable $e) {
        throw new RuntimeException('Não foi possível criar a cópia de segurança da base de dados.');
    }
    return $file;
}

/** Marca de atualização em curso (modo de manutenção): index.php responde 503 e o cron não corre. */
function upd_marca(): string
{
    return APP_ROOT . '/data/.atualizacao-em-curso';
}

/** Há uma atualização a decorrer agora (marca presente e bloqueio ocupado)? */
function upd_em_curso(): bool
{
    if (!is_file(upd_marca())) {
        return false;
    }
    $l = @fopen(APP_ROOT . '/data/.atualizacao.lock', 'c');
    if (!$l) {
        return false;
    }
    $livre = flock($l, LOCK_EX | LOCK_NB);
    if ($livre) {
        flock($l, LOCK_UN);
    }
    fclose($l);
    return !$livre;
}

/** Atualização interrompida (marca presente sem atualização a decorrer): devolve o nome da cópia do código, ou null. */
function upd_interrompida(): ?string
{
    if (!is_file(upd_marca()) || upd_em_curso()) {
        return null;
    }
    return trim((string)@file_get_contents(upd_marca())) ?: '?';
}

/**
 * Ficheiros de código (php, js, css) que não existem no pacote novo (em app/, assets/, bin/, public/ e os .php da raiz):
 * são apagados depois de instalar, para não ficarem pontos de entrada antigos esquecidos.
 * Nunca toca em config/ nem em data/.
 */
function upd_obsoletos(array $novos): array
{
    $out = [];
    $base = rtrim(str_replace('\\', '/', APP_ROOT), '/') . '/';
    foreach (['app', 'assets', 'bin', 'public'] as $dir) {
        if (!is_dir(APP_ROOT . '/' . $dir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(APP_ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) {
                continue;
            }
            $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($base));
            // Só código (php, js, css): imagens e ficheiros próprios (ex.: um logótipo em assets/) ficam
            if (!isset($novos[$rel]) && preg_match('/\.(php|js|css)$/', $rel)) {
                $out[] = $rel;
            }
        }
    }
    foreach (glob(APP_ROOT . '/*.php') ?: [] as $f) {
        $rel = basename($f);
        if (!isset($novos[$rel]) && !is_link($f)) {
            $out[] = $rel;
        }
    }
    return $out;
}

/** Verifica se todos os ficheiros podem ser escritos, antes de mexer em qualquer um. */
function upd_preflight(array $files): array
{
    $problems = [];
    foreach (array_keys($files) as $rel) {
        $target = APP_ROOT . '/' . $rel;
        if (file_exists($target)) {
            if (!is_writable($target)) {
                $problems[] = $rel;
            }
            continue;
        }
        $dir = dirname($target);
        while (!is_dir($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        if (!is_writable($dir)) {
            $problems[] = $rel;
        }
    }
    return $problems;
}

/**
 * Instala os ficheiros de um pacote já analisado.
 * Com $backup = true cria antes cópias do código e da base de dados e,
 * se algo falhar, repõe automaticamente o código anterior.
 */
function upd_apply(string $zipPath, array $info, bool $backup = true): array
{
    $out = ['ok' => false, 'error' => '', 'count' => 0, 'code_backup' => '', 'db_backup' => ''];
    $created = []; // ficheiros novos (não existiam antes): apagados se a instalação falhar

    $lock = @fopen(APP_ROOT . '/data/.atualizacao.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        $out['error'] = 'Já está a decorrer outra atualização.';
        return $out;
    }

    try {
        $problems = upd_preflight($info['files']);
        if ($problems) {
            $out['error'] = 'Sem permissão de escrita em: ' . implode(', ', array_slice($problems, 0, 5))
                . (count($problems) > 5 ? ' e mais ' . (count($problems) - 5) : '') . '. Nada foi alterado.';
            return $out;
        }

        if ($backup) {
            // Espaço livre: as cópias e o pacote precisam de pelo menos o dobro do tamanho da base de dados
            global $CONFIG;
            $precisa = 2 * (int)@filesize((string)($CONFIG['db_path'] ?? '')) + 3 * (int)@filesize($zipPath) + 20 * 1024 * 1024;
            $livre = @disk_free_space(APP_ROOT);
            if ($livre !== false && $livre < $precisa) {
                $out['error'] = 'Pouco espaço livre no disco (' . fmt_bytes((int)$livre) . '; são precisos cerca de ' . fmt_bytes($precisa) . '). Nada foi alterado.';
                return $out;
            }
            $out['code_backup'] = upd_backup_code();
            $out['db_backup']   = upd_backup_db();
            @file_put_contents(upd_marca(), basename($out['code_backup']));
        }

        $z = new ZipArchive();
        if ($z->open($zipPath) !== true) {
            throw new RuntimeException('Não foi possível abrir o pacote.');
        }
        try {
            foreach ($info['files'] as $rel => $index) {
                $data = $z->getFromIndex($index);
                if ($data === false) {
                    throw new RuntimeException("Não foi possível ler {$rel} do pacote.");
                }
                $target = APP_ROOT . '/' . $rel;
                $dir = dirname($target);
                if (!is_dir($dir)) {
                    $antes = umask(0022); // pastas do código legíveis pelo servidor web
                    $okDir = @mkdir($dir, 0755, true);
                    umask($antes);
                    if (!$okDir) {
                        throw new RuntimeException("Não foi possível criar a pasta de {$rel}.");
                    }
                }
                $isNew = !file_exists($target);
                $tmp = $target . '.atualizacao.tmp';
                if (@file_put_contents($tmp, $data) === false) {
                    throw new RuntimeException("Não foi possível escrever {$rel}.");
                }
                @chmod($tmp, 0644);
                if (!@rename($tmp, $target)) {
                    @unlink($tmp);
                    throw new RuntimeException("Não foi possível substituir {$rel}.");
                }
                if ($isNew) {
                    $created[] = $target;
                }
                $out['count']++;
            }
        } finally {
            $z->close();
        }

        // Ficheiros que deixaram de existir na versão nova (a cópia do código feita antes permite repor)
        if ($backup) {
            foreach (upd_obsoletos($info['files']) as $rel) {
                @unlink(APP_ROOT . '/' . $rel);
                $d = dirname(APP_ROOT . '/' . $rel);
                while ($d !== APP_ROOT && strpos($d, APP_ROOT . '/') === 0 && @rmdir($d)) {
                    $d = dirname($d);
                }
            }
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        upd_prune();
        $out['ok'] = true;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
        // Remove os ficheiros que a instalação falhada acrescentou (e as pastas que ficarem vazias)
        foreach (array_reverse($created) as $f) {
            @unlink($f);
            $d = dirname($f);
            while ($d !== APP_ROOT && strpos($d, APP_ROOT . '/') === 0 && @rmdir($d)) {
                $d = dirname($d);
            }
        }
        if ($out['code_backup'] !== '') {
            $prev = upd_inspect($out['code_backup']);
            if ($prev['ok']) {
                flock($lock, LOCK_UN);
                $rb = upd_apply($out['code_backup'], $prev, false);
                $out['error'] .= $rb['ok']
                    ? ' A versão anterior foi reposta automaticamente.'
                    : ' Atenção: a reposição automática também falhou (' . $rb['error'] . '). Reponha a cópia em Atualizações.';
            }
        }
    } finally {
        if ($backup) {
            @unlink(upd_marca());
        }
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
    return $out;
}

/** Cópias de segurança do código, da mais recente para a mais antiga. */
function upd_backups(): array
{
    $list = [];
    foreach (glob(upd_dir('copias') . '/codigo-v*.zip') ?: [] as $f) {
        preg_match('/codigo-v(.+?)-(\d{8})-(\d{6})(?:-\d+)?\.zip$/', basename($f), $m);
        $list[] = [
            'file'    => basename($f),
            'version' => $m[1] ?? '?',
            'date'    => isset($m[2]) ? DateTime::createFromFormat('Ymd His', $m[2] . ' ' . $m[3])->format('Y-m-d H:i:s') : '',
            'size'    => (int)filesize($f),
        ];
    }
    usort($list, fn ($a, $b) => strcmp($b['date'], $a['date']));
    return $list;
}

/** Mantém só as cópias mais recentes. */
function upd_prune(): void
{
    foreach (['codigo-v*.zip', 'dnsbl-[0-9]*.sqlite'] as $pattern) {
        $files = glob(upd_dir('copias') . '/' . $pattern) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, UPD_KEEP_BACKUPS) as $old) {
            @unlink($old);
        }
    }
}

function fmt_bytes(int $b): string
{
    if ($b >= 1048576) {
        return number_format($b / 1048576, 1, ',', ' ') . ' MB';
    }
    return number_format(max(1, $b / 1024), 0, ',', ' ') . ' KB';
}
