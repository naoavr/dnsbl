<?php
/*
 * DNSBL v2.10 — tarefas automáticas pela linha de comandos (de minuto a minuto)
 *
 * O instalador cria esta tarefa em /etc/cron.d/dnsbl. A zona e a verificação DNS também
 * correm quando se usa o backoffice, mas as denúncias por email, a atualização dos
 * fornecedores, os dados de origem e os alertas por email só correm por aqui.
 * Sem o instalador (ex.: ISPmanager), crie no Agendador (cron) do utilizador do site:
 *   * * * * * /opt/php81/bin/php /caminho/do/site/bin/dnsbl-cron.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Só pode ser executado na linha de comandos.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';
cli_require_data_owner();

if (upd_em_curso()) {
    exit(0); // atualização a decorrer: as tarefas correm no minuto seguinte
}
setting_set('cron_cli_em', now()); // o Painel avisa se a tarefa cron deixar de correr
$r = run_periodic_tasks(true);
if (in_array('-v', $argv, true)) {
    foreach ($r['messages'] as $m) {
        echo $m, "\n";
    }
}
exit(0);
