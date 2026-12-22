<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    global $CONFIG;
    $path = $CONFIG['db_path'];
    $dir  = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL'); // seguro em WAL (só se pode perder a última transação numa falha de energia)
    $pdo->exec('PRAGMA foreign_keys = ON');
    db_migrate($pdo);
    return $pdo;
}

/**
 * Versão do esquema da base de dados (PRAGMA user_version). Incrementar sempre que db_migrar_esquema()
 * mudar (tabelas, colunas, índices ou definições novas): as migrações só correm quando a base de dados
 * está numa versão anterior, e correm uma só vez, dentro de uma transação exclusiva.
 */
const DB_ESQUEMA = 4; // 2: v2.11 (providers.ptr_suffix, índices); 3: v2.13 (queixas ao abuse); 4: v2.14 (queixas.proxima_em)

function db_migrate(PDO $pdo): void
{
    if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < DB_ESQUEMA) {
        // BEGIN IMMEDIATE: dois pedidos em simultâneo não aplicam a mesma migração duas vezes
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ((int)$pdo->query('PRAGMA user_version')->fetchColumn() < DB_ESQUEMA) {
                db_migrar_esquema($pdo);
                db_migrate_1_5($pdo);
                $pdo->exec('PRAGMA user_version = ' . DB_ESQUEMA);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
    segredos_migrar($pdo); // v2.7: cifra os segredos ainda em texto simples (só escreve se houver algum)
}

function db_migrar_esquema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS settings (
            key   TEXT PRIMARY KEY,
            value TEXT NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS users (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            username      TEXT NOT NULL UNIQUE COLLATE NOCASE,
            password_hash TEXT NOT NULL,
            created_at    TEXT NOT NULL,
            last_login_at TEXT
        );
        CREATE TABLE IF NOT EXISTS entries (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            cidr           TEXT NOT NULL,
            ip_start       INTEGER NOT NULL,
            ip_end         INTEGER NOT NULL,
            reason         TEXT NOT NULL DEFAULT '',
            created_at     TEXT NOT NULL,
            created_by     TEXT,
            updated_at     TEXT,
            expires_at     TEXT,
            expired_logged INTEGER NOT NULL DEFAULT 0,
            removed_at     TEXT,
            removed_by     TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_entries_range   ON entries (ip_start, ip_end);
        CREATE INDEX IF NOT EXISTS idx_entries_created ON entries (created_at);
        CREATE TABLE IF NOT EXISTS protected (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            cidr        TEXT NOT NULL UNIQUE,
            ip_start    INTEGER NOT NULL,
            ip_end      INTEGER NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            created_at  TEXT NOT NULL,
            created_by  TEXT
        );
        CREATE TABLE IF NOT EXISTS history (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL,
            username   TEXT,
            action     TEXT NOT NULL,
            target     TEXT NOT NULL DEFAULT '',
            details    TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_history_created ON history (created_at);
        CREATE TABLE IF NOT EXISTS login_attempts (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            ip         TEXT NOT NULL,
            created_at TEXT NOT NULL
        );

        -- v1.9: fornecedores de email partilhados (nunca bloqueados)
        CREATE TABLE IF NOT EXISTS providers (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            name        TEXT NOT NULL,
            spf_domain  TEXT NOT NULL UNIQUE,
            active      INTEGER NOT NULL DEFAULT 1,
            builtin     INTEGER NOT NULL DEFAULT 0,
            updated_at  TEXT,
            error       TEXT NOT NULL DEFAULT '',
            range_count INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS provider_ranges (
            provider_id INTEGER NOT NULL REFERENCES providers(id) ON DELETE CASCADE,
            cidr        TEXT NOT NULL,
            ip_start    INTEGER NOT NULL,
            ip_end      INTEGER NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_provider_ranges ON provider_ranges (ip_start, ip_end);

        -- v1.9: utilização (consultas ao servidor DNS)
        CREATE TABLE IF NOT EXISTS usage_hour (
            hour    TEXT NOT NULL,
            source  TEXT NOT NULL,
            queries INTEGER NOT NULL DEFAULT 0,
            listed  INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (hour, source)
        );
        CREATE TABLE IF NOT EXISTS usage_ip (
            day     TEXT NOT NULL,
            ip      TEXT NOT NULL,
            queries INTEGER NOT NULL DEFAULT 0,
            listed  INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (day, ip)
        );
        CREATE TABLE IF NOT EXISTS usage_sources (
            ip         TEXT PRIMARY KEY,
            name       TEXT NOT NULL DEFAULT '',
            ptr        TEXT NOT NULL DEFAULT '',
            first_seen TEXT,
            last_seen  TEXT
        );

        -- v1.9: pedidos de remoção feitos na página pública
        CREATE TABLE IF NOT EXISTS removal_requests (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            ip          TEXT NOT NULL,
            entry_id    INTEGER,
            email       TEXT NOT NULL,
            name        TEXT NOT NULL DEFAULT '',
            message     TEXT NOT NULL DEFAULT '',
            client_ip   TEXT NOT NULL DEFAULT '',
            created_at  TEXT NOT NULL,
            status      TEXT NOT NULL DEFAULT 'pendente',
            decided_at  TEXT,
            decided_by  TEXT,
            decision    TEXT NOT NULL DEFAULT '',
            reply       TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_removal_status ON removal_requests (status, created_at);
        -- v2.0: denúncias recebidas por email
        CREATE TABLE IF NOT EXISTS reports (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            received_at  TEXT NOT NULL,
            reporter     TEXT NOT NULL DEFAULT '',
            ip           TEXT NOT NULL DEFAULT '',
            ptr          TEXT NOT NULL DEFAULT '',
            spam_from    TEXT NOT NULL DEFAULT '',
            spam_subject TEXT NOT NULL DEFAULT '',
            spam_date    TEXT NOT NULL DEFAULT '',
            status       TEXT NOT NULL DEFAULT 'pendente',
            detail       TEXT NOT NULL DEFAULT '',
            decided_at   TEXT,
            decided_by   TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_reports_status ON reports (status, ip);

        CREATE TABLE IF NOT EXISTS public_hits (
            ip         TEXT NOT NULL,
            kind       TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
    ");

    // Fornecedores incluídos (lidos a partir dos registos SPF publicados por cada um)
    $prov = $pdo->prepare('INSERT OR IGNORE INTO providers (name, spf_domain, builtin) VALUES (?, ?, 1)');
    foreach ([
        ['Google (Gmail, Workspace)', '_spf.google.com'],
        ['Microsoft (Outlook, Hotmail, 365)', 'spf.protection.outlook.com'],
        ['Yahoo / AOL', '_spf.mail.yahoo.com'],
        ['Apple iCloud', 'icloud.com'],
        ['Amazon SES', 'amazonses.com'],
        ['SendGrid', 'sendgrid.net'],
        ['Mailchimp', 'servers.mcsv.net'],
        ['Mailchimp Transactional (Mandrill)', 'spf.mandrillapp.com'],
        ['Mailgun', 'mailgun.org'],
        ['Brevo (Sendinblue)', 'spf.sendinblue.com'],
        ['Zoho Mail', 'zohomail.com'],
        ['Zoho Mail (UE)', 'zoho.eu'],
        ['Proton Mail', '_spf.protonmail.ch'],
        ['GMX / Web.de', 'gmx.net'],
        ['SAPO / MEO', 'sapo.pt'],
    ] as $p) {
        $prov->execute($p);
    }

    // v2.0: origem das entradas (ex.: dominio:exemplo.com, denuncia:12)
    $colsE = array_column($pdo->query('PRAGMA table_info(entries)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('origin', $colsE, true)) {
        $pdo->exec("ALTER TABLE entries ADD COLUMN origin TEXT NOT NULL DEFAULT ''");
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_entries_origin ON entries (origin)');

    // v2.3: resposta automática a denúncias que não puderam ser processadas
    $colsR = array_column($pdo->query('PRAGMA table_info(reports)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('replied', $colsR, true)) {
        $pdo->exec('ALTER TABLE reports ADD COLUMN replied INTEGER NOT NULL DEFAULT 0');
    }

    // v1.8: utilizadores podem ser desativados
    $cols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('active', $cols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN active INTEGER NOT NULL DEFAULT 1');
    }
    // v2.6: versão da sessão (muda quando a palavra-passe muda: termina as outras sessões)
    if (!in_array('session_ver', $cols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN session_ver INTEGER NOT NULL DEFAULT 0');
    }

    // v2.7: verificação em dois passos (TOTP); a chave fica cifrada (segredos.php)
    // (cada coluna verificada à parte: uma migração interrompida a meio não fica sem conserto)
    if (!in_array('totp_secret', $cols, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN totp_secret TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('totp_ativo', $cols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN totp_ativo INTEGER NOT NULL DEFAULT 0');
    }
    if (!in_array('totp_ultimo', $cols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN totp_ultimo INTEGER NOT NULL DEFAULT 0');
    }

    // v2.13: queixas ao abuse do operador, contactos de abuse (RDAP) e o email de cada denúncia
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS queixas (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at  TEXT NOT NULL,
            report_id   INTEGER NOT NULL DEFAULT 0,
            ip          TEXT NOT NULL DEFAULT '',
            chave       TEXT NOT NULL DEFAULT '',
            tipo        TEXT NOT NULL DEFAULT 'bloqueio',
            destino     TEXT NOT NULL DEFAULT '',
            estado      TEXT NOT NULL DEFAULT 'pendente',
            detalhe     TEXT NOT NULL DEFAULT '',
            tentativas  INTEGER NOT NULL DEFAULT 0,
            enviada_em  TEXT,
            pedida_por  TEXT NOT NULL DEFAULT ''
        )
    ");
    // v2.14: hora da tentativa seguinte, depois de uma falha
    $colsX = array_column($pdo->query('PRAGMA table_info(queixas)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('proxima_em', $colsX, true)) {
        $pdo->exec('ALTER TABLE queixas ADD COLUMN proxima_em TEXT');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_queixas_estado ON queixas (estado, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_queixas_chave ON queixas (chave, estado, enviada_em)');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rdap_cache (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_start    INTEGER NOT NULL,
            ip_end      INTEGER NOT NULL,
            abuse       TEXT NOT NULL DEFAULT '',
            rede        TEXT NOT NULL DEFAULT '',
            nome        TEXT NOT NULL DEFAULT '',
            fetched_at  TEXT NOT NULL
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_rdap ON rdap_cache (ip_start, ip_end)');
    $colsR2 = array_column($pdo->query('PRAGMA table_info(reports)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('eml', $colsR2, true)) {
        $pdo->exec("ALTER TABLE reports ADD COLUMN eml TEXT NOT NULL DEFAULT ''");
    }

    // v2.11: denúncias com o Message-ID e o domínio responsável; nome reverso dos pedidos de remoção
    $colsR = array_column($pdo->query('PRAGMA table_info(reports)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('msgid', $colsR, true)) {
        $pdo->exec("ALTER TABLE reports ADD COLUMN msgid TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('dominio', $colsR, true)) {
        $pdo->exec("ALTER TABLE reports ADD COLUMN dominio TEXT NOT NULL DEFAULT ''");
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_reports_msgid ON reports (msgid, ip)');
    $colsQ = array_column($pdo->query('PRAGMA table_info(removal_requests)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('ptr', $colsQ, true)) {
        $pdo->exec("ALTER TABLE removal_requests ADD COLUMN ptr TEXT NOT NULL DEFAULT ''");
    }

    // v2.11: sufixos do nome reverso de cada fornecedor (proteção por PTR confirmado nos dois sentidos)
    $colsF = array_column($pdo->query('PRAGMA table_info(providers)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('ptr_suffix', $colsF, true)) {
        $pdo->exec("ALTER TABLE providers ADD COLUMN ptr_suffix TEXT NOT NULL DEFAULT ''");
    }
    $sufixos = $pdo->prepare("UPDATE providers SET ptr_suffix = ? WHERE spf_domain = ? AND builtin = 1 AND ptr_suffix = ''");
    foreach ([
        '_spf.google.com' => 'google.com 1e100.net', 'spf.protection.outlook.com' => 'outlook.com hotmail.com microsoft.com',
        '_spf.mail.yahoo.com' => 'yahoo.com yahoo.net yahoodns.net', 'icloud.com' => 'apple.com icloud.com',
        'amazonses.com' => 'amazonses.com', 'sendgrid.net' => 'sendgrid.net', 'servers.mcsv.net' => 'mcsv.net mcdlv.net rsgsv.net',
        'spf.mandrillapp.com' => 'mandrillapp.com', 'mailgun.org' => 'mailgun.net mailgun.org', 'spf.sendinblue.com' => 'sendinblue.com brevo.com',
        'zohomail.com' => 'zoho.com', 'zoho.eu' => 'zoho.eu', '_spf.protonmail.ch' => 'protonmail.ch', 'gmx.net' => 'gmx.net web.de',
        'sapo.pt' => 'sapo.pt',
    ] as $dom => $suf) {
        $sufixos->execute([$suf, $dom]);
    }

    // v2.10: origem dos intervalos protegidos: «manual» ou «remocao» (exceção criada ao aprovar um pedido de remoção)
    $colsP = array_column($pdo->query('PRAGMA table_info(protected)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('origem', $colsP, true)) {
        $pdo->exec("ALTER TABLE protected ADD COLUMN origem TEXT NOT NULL DEFAULT 'manual'");
        $pdo->exec("UPDATE protected SET origem = 'remocao' WHERE description LIKE 'Remoção pedida por %'");
    }

    // v2.6: tentativas de início de sessão também por utilizador
    $colsL = array_column($pdo->query('PRAGMA table_info(login_attempts)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('username', $colsL, true)) {
        $pdo->exec("ALTER TABLE login_attempts ADD COLUMN username TEXT NOT NULL DEFAULT ''");
    }

    // v2.11: índices dos limites (login e página pública), que eram lidos por varrimento da tabela
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_public_hits ON public_hits (ip, kind, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_public_hits_created ON public_hits (created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_ip ON login_attempts (ip, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_login_user ON login_attempts (username, created_at)');

    $defaults = [
        'zone'                 => 'dnsbl.3rhost.pt',
        'response_ip'          => '127.0.0.2',
        'ttl'                  => '300',
        'ns_hosts'             => 'ns-bl1.3rhost.pt',
        'soa_email'            => 'hostmaster.3rhost.pt',
        'default_txt'          => 'Rejeitado: o IP $ esta listado em {zona}',
        'publish_reason'       => '0',
        'min_prefix'           => '16',
        'zone_file'            => APP_ROOT . '/data/zona/dnsbl.zone',
        'export_token'         => bin2hex(random_bytes(24)),
        'export_ativo'         => '0',   // v2.7: exportar.php desligado por omissão
        'totp_obrigatorio'     => '0',   // v2.7: verificação em dois passos obrigatória para todos
        'export_allowed_ips'   => '',
        'last_generated_at'    => '',
        'last_generated_count' => '0',
        'last_generated_error' => '',
        'zone_change_seq'      => '0',
        'zone_built_seq'       => '0',
        'cron_last_run'        => '',
        'cron_cli_em'          => '',
        'queixas_ativas'       => '0',   // v2.13: queixas ao abuse do operador
        'queixas_auto_fornecedores' => '0',
        'queixas_max_dia'      => '50',
        'queixas_repetir_dias' => '30',
        'txt_contact'          => '',
        'dns_health'           => '',
        'github_repo'          => 'naoavr/dnsbl',
        'github_token'         => '',
        'github_cache'         => '',
        'smtp_host'            => '',
        'smtp_port'            => '587',
        'smtp_seguranca'       => 'tls',
        'smtp_user'            => '',
        'smtp_pass'            => '',
        'email_de'             => '',
        'alertas_para'         => '',
        'alertas_ativos'       => '0',
        'alertas_estado'       => '',
        'url_site'             => '',
        'copia_diaria_em'      => '',
        'copia_erro'           => '',
        'fornecedores_em'      => '',
        'consultas_log'        => '',
        'consultas_offset'     => '0',
        'consultas_inode'      => '',
        'consultas_em'         => '',
        'remocao_ativa'        => '1',
        'den_ativa'            => '0',
        'den_host'             => '',
        'den_port'             => '995',
        'den_seguranca'        => 'ssl',
        'den_user'             => '',
        'den_pass'             => '',
        'den_apagar'           => '1',
        'den_servidores'       => '*.3rhost.pt',
        'den_remetentes'       => '',
        'den_em'               => '',
        'den_erro'             => '',
        'den_avisadas_ate'     => '0',
        'den_responder'        => '1',
    ];
    $st = $pdo->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)');
    foreach ($defaults as $k => $v) {
        $st->execute([$k, $v]);
    }
}

/**
 * v1.5 — a zona passa a ser dnsbl.3rhost.pt (o site do backoffice fica em bl.3rhost.pt).
 * Corre uma única vez. Só altera valores que ainda estejam com o valor por omissão antigo.
 */
function db_migrate_1_5(PDO $pdo): void
{
    $done = $pdo->query("SELECT value FROM settings WHERE key = 'migracao_1_5'")->fetchColumn();
    if ($done !== false) {
        return;
    }
    $get = function (string $k) use ($pdo): ?string {
        $st = $pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string)$v;
    };
    $set = $pdo->prepare('UPDATE settings SET value = ? WHERE key = ?');
    $changed = [];

    if ($get('zone') === 'bl.3rhost.pt') {
        $set->execute(['dnsbl.3rhost.pt', 'zone']);
        $changed[] = 'zona bl.3rhost.pt → dnsbl.3rhost.pt';
    }
    if ($get('ns_hosts') === "ns-bl1.3rhost.pt\nns-bl2.3rhost.pt") {
        $set->execute(['ns-bl1.3rhost.pt', 'ns_hosts']);
        $changed[] = 'servidores de nomes: só ns-bl1.3rhost.pt';
    }
    if ($get('default_txt') === 'Rejeitado: o IP $ esta listado em bl.3rhost.pt') {
        $set->execute(['Rejeitado: o IP $ esta listado em {zona}', 'default_txt']);
        $changed[] = 'texto de rejeição com {zona}';
    }

    if ($changed) {
        // A zona tem de ser gerada de novo
        $pdo->exec("UPDATE settings SET value = CAST(value AS INTEGER) + 1 WHERE key = 'zone_change_seq'");
        $pdo->prepare('INSERT INTO history (created_at, username, action, target, details) VALUES (?, ?, ?, ?, ?)')
            ->execute([date('Y-m-d H:i:s'), 'sistema', 'definicoes_alteradas', 'atualização v1.5', implode('; ', $changed)]);
    }
    $pdo->prepare("INSERT OR REPLACE INTO settings (key, value) VALUES ('migracao_1_5', ?)")->execute([date('Y-m-d H:i:s')]);
}

function settings_all(bool $reload = false): array
{
    static $cache = null;
    if ($cache === null || $reload) {
        $cache = [];
        foreach (db()->query('SELECT key, value FROM settings') as $row) {
            $cache[$row['key']] = $row['value'];
        }
    }
    return $cache;
}

function setting(string $key, string $default = ''): string
{
    $all = settings_all();
    if (!array_key_exists($key, $all)) {
        return $default;
    }
    return in_array($key, SEGREDOS_CHAVES, true) ? segredo_decifrar((string)$all[$key]) : (string)$all[$key];
}

function setting_set(string $key, string $value): void
{
    if (in_array($key, SEGREDOS_CHAVES, true)) {
        $value = segredo_cifrar($value); // segredos cifrados (v2.7)
    }
    db()->prepare('INSERT OR REPLACE INTO settings (key, value) VALUES (?, ?)')->execute([$key, $value]);
    settings_all(true);
}
