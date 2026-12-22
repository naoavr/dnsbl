<?php
declare(strict_types=1);
defined('APP_ROOT') || exit;

/*
 * DNSBL v2.10 — tarefas automáticas
 * Correm sozinhas, no máximo uma vez por minuto, quando:
 *  - os servidores DNS descarregam a zona (exportar.php, de minuto a minuto);
 *  - alguém usa o backoffice;
 *  - a tarefa cron chama bin/dnsbl-cron.php (instalada pelo instalador em /etc/cron.d/dnsbl).
 * Nos pedidos web só correm como recurso, quando a tarefa cron não corre há mais de 3 minutos,
 * e só a parte rápida (expirações, zona, consultas, cópia diária). A verificação DNS, o GitHub,
 * as denúncias, os fornecedores, os dados de origem e os alertas por email só correm pela tarefa cron.
 */

function run_periodic_tasks(bool $force = false): array
{
    $out = ['ran' => false, 'messages' => []];

    $cli = PHP_SAPI === 'cli';
    if (!$force) {
        $cliEm = setting('cron_cli_em');
        if ($cliEm !== '' && strtotime($cliEm) > time() - 180) {
            return $out; // a tarefa cron está a correr: os pedidos web não fazem nada
        }
        $last = setting('cron_last_run');
        if ($last !== '' && strtotime($last) > time() - 55) {
            return $out;
        }
    }

    $lock = @fopen(APP_ROOT . '/data/.tarefas.lock', 'c');
    $obtido = false;
    if ($lock) {
        // A tarefa cron espera até 50 s pelo bloqueio (em vez de desistir logo e perder o minuto)
        $ate = microtime(true) + ($force && $cli ? 50 : 0);
        while (!($obtido = flock($lock, LOCK_EX | LOCK_NB)) && microtime(true) < $ate) {
            usleep(500000);
        }
        if (!$obtido) {
            fclose($lock);
        }
    }

    if ($obtido) {
    try {
        $db  = db();
        $now = now();
        setting_set('cron_last_run', $now);

        // Entradas que expiraram
        $st = $db->prepare('SELECT id, cidr, reason, expires_at FROM entries WHERE removed_at IS NULL AND expires_at IS NOT NULL AND expires_at <= ? AND expired_logged = 0');
        $st->execute([$now]);
        $expired = $st->fetchAll();
        if ($expired) {
            zone_mark_dirty();
        }
        $upd = $db->prepare('UPDATE entries SET expired_logged = 1 WHERE id = ?');
        foreach ($expired as $e) {
            log_history('entrada_expirada', $e['cidr'], $e['reason'] . ' (expirou em ' . fmt_dt($e['expires_at']) . ')', 'sistema');
            $upd->execute([$e['id']]);
        }

        // Geração da zona, se necessária
        $file = setting('zone_file');
        $gerar = $expired || zone_needs_build() || $file === '' || setting('last_generated_error') !== '';
        if (!$gerar && (!is_file($file) || !is_readable($file))) {
            $gerar = true;
            log_history('zona_erro', setting('zone'), "O ficheiro da zona {$file} não existe ou não se consegue ler: gerado de novo.", 'sistema');
        }
        if (!$gerar) {
            // Base de dados reposta de uma cópia: a versão do ficheiro não corresponde à última gerada.
            // As versões nunca andam para trás (os servidores secundários comparam-nas).
            $vf = zone_versao_ficheiro($file);
            if ($vf !== null && $vf !== (int)setting('zone_built_seq', '0')) {
                $db->exec("INSERT OR IGNORE INTO settings (key, value) VALUES ('zone_change_seq', '0')");
                $db->exec("UPDATE settings SET value = CAST(MAX(CAST(value AS INTEGER), {$vf}) + 1 AS TEXT) WHERE key = 'zone_change_seq'");
                settings_all(true);
                log_history('zona_erro', setting('zone'), "A versão do ficheiro da zona ({$vf}) não corresponde à da base de dados (base de dados reposta?): zona gerada de novo.", 'sistema');
                $gerar = true;
            }
        }
        if ($gerar) {
            $r = zone_write();
            $out['messages'][] = $r['ok']
                ? "Zona gerada: {$r['entries']} entradas, {$r['protected']} exclusões, {$r['skipped']} omitidas por proteção."
                : 'Erro ao gerar a zona: ' . $r['error'];
        }

        // Verificação dos servidores DNS (só na tarefa cron: pode demorar e não deve atrasar pedidos web)
        if ($cli) {
        try {
            $h = dns_health_run();
            foreach ($h['servers'] as $srv) {
                $out['messages'][] = "DNS {$srv['host']} ({$srv['ip']}): {$srv['status']} — {$srv['detail']}";
            }
        } catch (Throwable $e) {
            $out['messages'][] = 'Erro na verificação dos servidores DNS: ' . $e->getMessage();
        }
        }

        // Verificação de novas versões no GitHub (a cada 12 horas; uma falha não afeta o resto)
        if ($cli && gh_repo() !== '') {
            try {
                $g = gh_check(false, GH_AUTO_TTL);
                if (!empty($g['ok']) && ($v = gh_update_available())) {
                    $out['messages'][] = "Nova versão disponível no GitHub: v{$v}.";
                }
            } catch (Throwable $e) {
                $out['messages'][] = 'Erro na verificação do GitHub: ' . $e->getMessage();
            }
        }

        // Registo de consultas do servidor DNS (página Utilização)
        try {
            if (($n = utilizacao_processar()) > 0) {
                $out['messages'][] = "Utilização: {$n} consultas lidas.";
            }
            if (PHP_SAPI === 'cli') {
                utilizacao_ptr_fontes();
            }
        } catch (Throwable $e) {
            $out['messages'][] = 'Erro na leitura das consultas: ' . $e->getMessage();
        }

        // Dados de origem (país e rede) do iptoasn.com: semanal ou a pedido; só na linha de comandos
        try {
            if (PHP_SAPI === 'cli' && (origem_desatualizada() || setting('origem_pedido') === '1')) {
                origem_tarefa();
                $out['messages'][] = 'Origem: ' . (setting('origem_erro') !== '' ? 'erro — ' . setting('origem_erro') : 'dados atualizados.');
            }
        } catch (Throwable $e) {
            $out['messages'][] = 'Erro na atualização dos dados de origem: ' . $e->getMessage();
        }

        // Redes dos fornecedores de email (diária). Só na linha de comandos (cron),
        // porque as consultas DNS podem demorar e não devem atrasar o backoffice.
        if (PHP_SAPI === 'cli') {
            try {
                if ($res = fornecedores_atualizar()) {
                    $ok = count(array_filter($res, 'is_int'));
                    log_history('fornecedores_atualizados', 'fornecedores', "{$ok} de " . count($res) . ' atualizados', 'sistema');
                    $out['messages'][] = "Fornecedores: {$ok} de " . count($res) . ' atualizados.';
                    zone_write();
                }
            } catch (Throwable $e) {
                $out['messages'][] = 'Erro nos fornecedores: ' . $e->getMessage();
            }
        }

        // Caixa de denúncias por email (de 5 em 5 minutos, só pela tarefa cron)
        if (PHP_SAPI === 'cli') {
            try {
                den_ptr_preencher(); // nomes reversos (as páginas não fazem consultas DNS ao abrir)
                if ((int)date('i') === 7) {
                    den_emails_limpar(); // uma vez por hora: emails de denúncia com mais de 180 dias
                }
            } catch (Throwable $e) {
                $out['messages'][] = 'Erro nos nomes reversos ou na limpeza dos emails de denúncia: ' . $e->getMessage();
            }
            $d = den_processar();
            if ($d['lidas'] || $d['erro'] !== '') {
                $out['messages'][] = $d['erro'] !== '' ? 'Denúncias: ' . $d['erro'] : "Denúncias: {$d['lidas']} mensagens, {$d['denuncias']} denúncias.";
            }
        }

        // Cópia de segurança diária da base de dados
        if ($f = copia_diaria()) {
            $out['messages'][] = 'Cópia diária criada: ' . basename($f);
        }

        $out['ran'] = true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    }

    // Alertas por email: só na linha de comandos e fora do bloqueio das tarefas (com bloqueio próprio),
    // para que um servidor SMTP lento nunca atrase a geração da zona nem os pedidos web
    if (PHP_SAPI === 'cli') {
        try {
            alertas_correr();
        } catch (Throwable $e) {
            $out['messages'][] = 'Erro nos alertas: ' . $e->getMessage();
        }
        // Queixas ao abuse dos operadores (fila, com limites; bloqueio próprio)
        try {
            $q = queixas_processar();
            if (setting('queixas_ativas') === '1') {
                rdap_preencher(); // contactos de abuse, para mostrar nas Denúncias (fora do bloqueio: não atrasa a zona)
            }
            if ($q['enviadas']) {
                $out['messages'][] = "Queixas ao abuse enviadas: {$q['enviadas']}.";
            }
            $out['messages'] = array_merge($out['messages'], $q['mensagens']);
        } catch (Throwable $e) {
            $out['messages'][] = 'Erro nas queixas ao abuse: ' . $e->getMessage();
        }
    }
    return $out;
}
