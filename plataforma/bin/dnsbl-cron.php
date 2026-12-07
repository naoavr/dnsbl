<?php
/*
 * DNSBL v2.9 — tarefas automáticas pela linha de comandos (OPCIONAL)
 *
 * Desde a v1.4 as tarefas correm sozinhas quando os servidores DNS
 * sincronizam e quando se usa o backoffice. Este script só é útil se
 * quiser garantir a execução de minuto a minuto mesmo sem sincronização.
 * No ISPmanager: Agendador (cron) do utilizador do site, sem root:
 *   /opt/php81/bin/php /caminho/do/site/bin/dnsbl-cron.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Só pode ser executado na linha de comandos.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';
cli_require_data_owner();

$r = run_periodic_tasks(true);
if (in_array('-v', $argv, true)) {
    foreach ($r['messages'] as $m) {
        echo $m, "\n";
    }
}
exit(0);
