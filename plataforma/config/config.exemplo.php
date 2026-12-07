<?php
/*
 * DNSBL v2.9 — configuração base (exemplo)
 * Na primeira utilização este ficheiro é copiado para config/config.php.
 * Faça as suas alterações em config/config.php: as atualizações nunca o substituem.
 * As restantes definições (zona, TTL, servidores DNS, textos) são geridas
 * no backoffice, em Definições.
 */
return [
    // Nome mostrado no backoffice
    'brand'        => '3rhost',
    'brand_sub'    => 'Lista negra DNS',

    // Opcional: caminho/URL de um logótipo (PNG/SVG claro, para fundo escuro).
    // Se ficar vazio, é usada a marca em texto.
    'logo_url'     => '',

    // Base de dados SQLite. A pasta data/ tem de estar protegida contra acesso web (ver INSTALAR.md)
    'db_path'      => __DIR__ . '/../data/dnsbl.sqlite',

    'timezone'     => 'Europe/Lisbon',
    'session_name' => 'dnsbl_sessao',

    // Termina a sessão ao fim de X minutos sem atividade
    'session_idle_minutes' => 120,
    'session_max_hours'    => 12,     // duração máxima de uma sessão, mesmo sempre usada (v2.11)

    // Redireciona sempre para HTTPS (exceto localhost). Desative só para testes.
    'force_https'  => true,

    // IPs ou redes dos proxies de confiança (ex.: nginx à frente do Apache).
    // Só destes é aceite X-Forwarded-For / X-Forwarded-Proto.
    // Exemplo: ['127.0.0.1', '10.0.0.0/8']
    'trusted_proxies' => [],
];
