# DNSBL — Alterações

## v2.14

Correção dos erros encontrados na revisão da v2.13.

**Queixas ao abuse**
- Uma falha do servidor de email ou do RDAP volta a tentar ao fim de 5 minutos, 30 minutos, 2 horas, 6 horas e 24 horas (antes desistia ao fim de 5 minutos). As que não foram enviadas têm o botão «Tentar de novo».
- Um destinatário recusado pelo servidor de email já não para as queixas seguintes.
- Com as queixas desligadas, as que estão na fila ficam à espera. Um aviso no separador diz quando estão desligadas ou falta o servidor de email.
- Nos fornecedores protegidos, o estado e o botão são por conta, e não por IP. Sem remetente legível, contam por IP.
- RDAP: menos pedidos. Uma rede sem contacto é consultada uma vez por dia, e um IP que falhou espera 1 hora. As consultas já não atrasam a geração da zona.

**Denúncias e entradas**
- Uma denúncia de um IP entretanto bloqueado por outra entrada (por exemplo, a rede /24) passa a «Já estava bloqueado», e a queixa pode ser enviada.
- Um IP retirado a pedido de dentro de uma rede bloqueada volta a poder ser bloqueado: a exceção é retirada, como a página já dizia.
- «Ler a caixa» e a tarefa cron já não tratam as mensagens ao mesmo tempo.
- «Bloquear por domínio» mostra as redes que ficaram por bloquear.
- Editar o motivo de uma entrada expirada já não regista outra vez «Entrada expirada».

**Servidores DNS**
- Um servidor parado já não alterna entre «A propagar» e «Desatualizado», com emails de problema e recuperação a cada 11 minutos.
- Um servidor com problemas que deixa de responder já não é dado como recuperado.

**Certificado SSL** (agente 1.5, instalador 2.21)
- Uma operação interrompida a meio já não bloqueia as seguintes.

## v2.13

**Queixas ao abuse do operador.** Quando um IP é bloqueado a partir de uma denúncia, a plataforma envia uma queixa ao contacto de abuse do operador da rede, com o email da denúncia em anexo, tal como o cliente o enviou (é a prova).

- **Ativar:** em Alertas → «Queixas ao abuse do operador» (desligado por omissão). Usa o servidor de email já configurado em Alertas.
- **Contacto de abuse:** obtido do RDAP, os registos oficiais de IPs (RIPE, ARIN, APNIC, LACNIC, AFRINIC), e guardado por rede durante 30 dias. Aparece no cartão de cada denúncia pendente.
- **Nas Denúncias:**
  - ao bloquear, a caixa «Enviar queixa ao abuse» vem marcada;
  - para spam de fornecedores protegidos (Gmail, SendGrid…), que não podem ser bloqueados, há o botão «Enviar queixa ao abuse» em Tratadas; pode também ser automático (opção em Alertas). A queixa indica a conta responsável (o remetente e o domínio DKIM);
  - novo separador «Queixas ao abuse», com cada queixa, o destino e o estado.
- **Servidores próprios:** nunca geram queixas para fora. Uma denúncia de spam enviado por um servidor nosso gera um alerta para nós (no máximo um por hora).
- **Limites:**
  - uma queixa por IP (ou por conta, nos fornecedores) a cada 30 dias; as repetidas ficam registadas, mas não são reenviadas;
  - máximo de 50 por dia; as restantes ficam para o dia seguinte.
  
  As queixas são enviadas pela tarefa cron, e uma falha de envio volta a tentar mais tarde (até 5 vezes).
- **Emails das denúncias:** são guardados comprimidos em `data/denuncias/` durante 180 dias e depois apagados automaticamente. As denúncias recebidas antes desta versão não têm o email guardado e não podem gerar queixa.

## v2.12

Para ativar o limite de pedidos DNS, volte a correr o instalador (`install.sh`, v2.20) no servidor.

- **Limite de pedidos DNS (instalador v2.20):** uma tabela nftables própria (`inet dnsbl_limite`) limita os pedidos à porta 53 a 100 por segundo por IP de origem, com rajadas até 300. Sem isto, o servidor podia ser usado para amplificar ataques com IPs falsificados.
  - Não mexe nas outras regras da firewall.
  - Ficam de fora as redes locais e privadas, os IPs de `/etc/dnsbl/dns-confiaveis.txt` e os Protegidos manuais.
  - O limite muda-se com `DNS_LIMITE=200 bash install.sh` e fica guardado.
  - Corre como serviço `dnsbl-limite-dns`. Num container sem permissão para nftables, o instalador avisa e continua.
- **Verificação dos servidores DNS:**
  - verifica todos os IPv4 de cada servidor de nomes (antes só o primeiro); o estado é o do pior;
  - os IPv6 também são verificados, mas só contam se o servidor não tiver IPv4;
  - nova linha «Vista de fora» em Definições, com a entrada de teste e a versão consultadas através de resolvers públicos (1.1.1.1, 8.8.8.8, 9.9.9.9), como os servidores de correio a veem. É só informativa e nunca gera alertas.

## v2.11

Segunda ronda de correções da revisão de 7 de dezembro (os achados de gravidade baixa e as melhorias). Para atualizar o agente SSL (v1.4), o rbldnsd e os serviços, volte a correr o instalador (`install.sh`, v2.19) no servidor.

**Zona e servidor DNS**
- A marca «zona por gerar» é feita também depois de cada alteração, e a zona é lida num só instantâneo da base de dados: uma geração a meio já não deixa uma entrada de fora.
- Depois de repor uma cópia da base de dados, a zona é gerada de novo (a versão do ficheiro não corresponde à da base de dados) e as versões nunca andam para trás.
- Um ficheiro da zona em falta ou ilegível é gerado de novo e fica registado.
- rbldnsd: deteta duas gerações no mesmo segundo com o mesmo tamanho (inode e nanossegundos). Se o ficheiro da zona não se conseguir abrir numa recarga, continua a servir os dados anteriores em vez de responder SERVFAIL a toda a zona. O tipo 256 (URI) já não é recusado.
- Verificação dos servidores DNS:
  - «A propagar» dura no máximo 10 minutos seguidos (um secundário parado já não fica escondido);
  - a resposta tem de corresponder à pergunta feita;
  - informação sobre a delegação vista de fora (NS da zona-mãe comparados com as Definições).
- Tarefas: nos pedidos web só correm como recurso, quando a tarefa cron está parada, e sem a verificação DNS nem a do GitHub. A tarefa cron espera pelo bloqueio em vez de perder o minuto, e os alertas correm sempre.

**Entradas, protegidos e fornecedores**
- «Confirmo» só vale para as linhas que tiveram aviso no envio anterior. As que ficaram por verificar por falta de tempo nunca entram sem verificação; isto inclui a verificação de servidores próprios depois de 30 segundos.
- Um IP com bits de máquina (ex.: 45.11.12.200/24) pede confirmação, nas Entradas e nos Protegidos.
- Duas entradas iguais em simultâneo já não são criadas (verificação e gravação atómicas).
- Paginação e pesquisa:
  - uma página fora do intervalo vai para a última;
  - a pesquisa trata `%` e `_` como texto.
- O texto de rejeição é cortado no fim de uma palavra («...»), e as Definições recusam um texto que não caiba com o contacto.
- CSV:
  - o cabeçalho não conta para o limite de 5000 linhas;
  - a proteção contra fórmulas cobre TAB e CR.
- Retirar um protegido diz quantas entradas voltam a ser publicadas (também na confirmação).
- Servidores próprios: padrões validados da mesma forma em Protegidos e nas Denúncias. Recusa `*`, `*.pt` e `*.com.pt`, e os padrões largos já gravados são ignorados.
- Fornecedores:
  - nos acrescentados, as redes maiores que /12 são ignoradas, e um aumento grande dos endereços fica suspenso até «Atualizar agora»;
  - a tabela mostra o total de endereços;
  - novo campo «Sufixo do nome reverso», que protege os servidores do fornecedor também fora do SPF;
  - nomes reversos novos: Fastmail, Postmark, Mailjet, Salesforce e SAPO.

**Início de sessão e segurança**
- Ações sensíveis (utilizadores, atualizações, servidores de email, certificado SSL, exportação da zona, chave dos segredos) pedem a palavra-passe e o código de novo, válidos 10 minutos.
- As sessões têm duração máxima de 12 horas (`session_max_hours` no config.php).
- O tempo de resposta do login já não revela se o utilizador existe.
- O bloqueio por utilizador não se aplica a browsers onde esse utilizador já entrou, através de um cookie de dispositivo conhecido. Quem tenta adivinhar já não consegue deixar um administrador de fora.
- Os nomes de utilizador já não distinguem maiúsculas na criação.
- A ficha CSRF muda no login, e a do endereço só é aceite no «Terminar sessão».
- Os proxies de confiança aceitam IPv6.
- Content-Security-Policy sem estilos inline (`style-src 'self'`), mais `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy` e `Permissions-Policy`. O logótipo configurado por URL https é permitido.
- `/verificar/` (com barra) redireciona para `/verificar`. Origem e Histórico já não dão erro com parâmetros inválidos.
- Base de dados:
  - índices nos limites de login e da página pública;
  - `synchronous = NORMAL`;
  - a página pública conta o IPv6 por /64;
  - ficheiros novos sem leitura para outros utilizadores (umask 0027; `data/` com 750 pelo instalador).

**Denúncias e pedidos de remoção**
- O progresso da leitura POP3 é gravado mensagem a mensagem; uma mensagem que falhe 3 vezes fica marcada e deixa de bloquear as outras.
- A verificação «enviada com autenticação» só lê o protocolo no troço «by … with»: um envelope-from com aspas já não a engana.
- As páginas Denúncias e Pedidos já não fazem consultas DNS ao abrir; os nomes reversos são preenchidos pela tarefa cron.
- Denúncias repetidas (mesmo Message-ID) não contam outra vez.
- O separador Pendentes mostra o total real.
- Domínio responsável (DKIM ou From), com o número de denúncias em 30 dias.
- Pedidos de remoção:
  - vários pedidos para o mesmo IP, de emails diferentes (máximo 5), para que um pedido falso não impeça o verdadeiro responsável;
  - a decisão vale para todos e avisa todos os requerentes;
  - limites globais de 20 pedidos por hora e 50 pendentes;
  - o envio do pedido conta como consulta.
- Prova de trabalho:
  - funciona com várias abas;
  - corre num Web Worker;
  - fica mais difícil quando há muitos pedidos.

**Atualizações, cópias, segredos e alertas**
- Pacotes com `./` ou `//` nos caminhos são recusados (não podem substituir `config.php`, a chave ou a base de dados).
- Os ficheiros de código que deixam de existir numa versão nova são apagados (php, js e css em app/, assets/, bin/ e public/).
- Durante a atualização, o site responde «em manutenção» e a tarefa cron espera. Se uma atualização for interrompida, o Painel avisa.
- Antes de atualizar, o espaço livre é verificado. As cópias da base de dados são verificadas (`quick_check`).
- Não é possível repor cópias de código anteriores à v2.7.
- «Instalar» só instala o pacote que foi revisto (SHA-256), e um segundo envio já não substitui o pacote pendente.
- Cópias: instruções completas e o botão «Transferir a chave dos segredos».
- Se `config/segredos.key` desaparecer com segredos já cifrados, não é criada outra chave, e o Painel diz para repor a original. A chave nasce com 0600.
- Novo `bin/rodar-chave.php` para trocar a chave dos segredos.
- Alertas:
  - certificado «expira hoje» e «expirado»;
  - os alertas de recuperação são repetidos se o envio falhar;
  - AUTH PLAIN quando o servidor SMTP não oferece LOGIN;
  - assunto codificado conforme o RFC 2047;
  - a página explica todos os alertas.

**Agente SSL (v1.4) e instalador (v2.19)**
- Certificado próprio:
  - só é instalado depois de o `nginx -t` aceitar a configuração; se falhar, o anterior e o modo ficam como estavam;
  - a cadeia tem de corresponder ao certificado;
  - um certificado ainda não válido é recusado.
- Uma configuração do nginx inválida, sem configuração anterior, é retirada (o nginx continua a arrancar). Também passa a indicar quando o erro está noutro site.
- O backoffice mostra «A executar: …» enquanto o certbot trabalha. A chave privada carregada nunca fica esquecida na pasta do site.
- HSTS:
  - enviado pelo nginx só com o HTTPS obrigatório;
  - pela aplicação, só com `force_https`.
- Cabeçalhos de segurança também nos ficheiros estáticos.
- Uma renovação feita durante outra operação recarrega o nginx no fim; o certbot tem um tempo máximo.
- Instalador:
  - o rbldnsd só é reiniciado quando muda (sem corte no DNS);
  - proteções do systemd no rbldnsd e no agente;
  - rotação do registo do agente;
  - testes por HTTPS quando há certificado;
  - aviso quando o administrador indicado não existe;
  - `--remover` retira também o gancho do certbot e os restantes ficheiros.

## v2.10

Correções de funcionamento e de segurança (revisão de 7 de dezembro). Para atualizar o agente SSL e os serviços, volte a correr o instalador (`install.sh`, v2.18) no servidor.

- **Agente SSL (v1.3):** as operações na pasta de troca `data/ssl` passam a ser feitas com a identidade do utilizador do PHP, e não como root. Uma ligação simbólica posta nessa pasta já não consegue levar o agente a escrever ou apagar ficheiros do sistema. Um FIFO ou uma pasta no lugar de `pedido.json` são recusados sem prender o agente.
- **Instalador (v2.18):** a cópia do código e da configuração é feita como o utilizador do PHP, e as ligações simbólicas na pasta da zona são retiradas, sem as seguir. A zona fica em `zona/dnsbl.zone`. O instalador mantém os servidores de nomes e o email SOA de Definições ao reinstalar, e confirma que a atualização do código ficou completa.
- **Início de sessão:** o passo do código TOTP é cancelado com 10 falhas do mesmo utilizador (de qualquer IP), ou se a palavra-passe ou a verificação em dois passos mudarem entretanto. Desativar ou ativar um utilizador termina as sessões abertas.
- **Base de dados:** as migrações correm uma só vez por versão do esquema (`PRAGMA user_version`), dentro de uma transação exclusiva. Dois pedidos em simultâneo já não dão o erro «duplicate column».
- **«Já bloqueado» considera a expiração:** um bloqueio permanente (ou mais longo) já não é recusado por existir outro que expira antes.
- **Fornecedores:** se alguma consulta do SPF falhar (tempo esgotado, SERVFAIL) ou se for atingido o limite de consultas, a atualização é cancelada e as redes anteriores mantêm-se. Antes, o fornecedor podia ficar só com parte das redes. Uma leitura automática que reduza os endereços protegidos para menos de 70 % fica suspensa até «Atualizar agora». «Acrescentar fornecedor» só diz «já existe» quando já existe.
- **Por domínio:** as redes de serviços de envio de terceiros (vindas de um `include:` para outro domínio), as redes maiores que /24 e os servidores só MX vêm desmarcadas, com aviso.
- **Nome reverso de fornecedor:** um IP cujo nome reverso é de um fornecedor partilhado e aponta de volta para o mesmo IP (por exemplo, servidores da Apple fora do SPF do iCloud) não é bloqueado, nem com confirmação. Nas Denúncias aparece um aviso, e o Bloquear só ignora os avisos com «Bloquear mesmo assim».
- **Denúncias:**
  - O IP é lido do cabeçalho Received do nosso servidor sem confundir o HELO (que quem envia escolhe) com o IP real, nos formatos do Exim (também com a porta) e do Postfix.
  - IPv6 fica registado como tal.
  - Um Received nosso sem IP reconhecível dá «Não processada», em vez de seguir para cabeçalhos que podem ser forjados.
  - As linhas longas do POP3 já não dessincronizam a leitura.
  - Uma expiração inválida é recusada.
- **Exceções por pedido de remoção:** passam a estar marcadas em Protegidos («Pedido de remoção») e são retiradas, depois de confirmar, quando o IP volta a ser bloqueado. Deixam de contar como servidores internos nas Denúncias.
- **Alertas por email:**
  - Só a tarefa cron envia alertas, fora do bloqueio das outras tarefas: um servidor SMTP lento já não atrasa a zona nem os pedidos web.
  - Cada envio tem um prazo total de 25 segundos. Depois de uma falha, os alertas ficam 15 minutos em pausa, e só a primeira falha vai para o Histórico.
  - Os pedidos de remoção chegam num resumo, no máximo uma vez por hora.
- **Palavras-passe SMTP e POP3:** mudar o servidor, a porta, a segurança ou o utilizador apaga a palavra-passe guardada (salvo se escrever uma nova), para não ser enviada a outro servidor. As Denúncias ganham «Remover a palavra-passe guardada».
- **Verificação dos servidores DNS:**
  - Cada consulta tem 3 tentativas.
  - Se o nome do servidor não resolver, é usado o IP da verificação anterior.
  - Uma falha só conta como «Sem serviço» (Histórico e alerta) à 3.ª verificação seguida; até lá o estado é «Instável».
  - As mensagens dizem o que falhou.
- **Tarefa cron:** o Painel avisa quando `bin/dnsbl-cron.php` deixa de correr. Antes, as tarefas que correm ao usar o backoffice escondiam um cron parado, e as denúncias, os fornecedores e os alertas ficavam parados sem aviso.

## v2.9

- **Sistema no canto superior direito:** Definições, Utilizadores, Alertas, Certificado SSL, Cópias e Atualizações saem da barra lateral e passam para o menu «Definições» no topo, ao lado do utilizador (no telemóvel, o ícone da roda dentada). A página atual fica destacada no menu.

## v2.8

- **Origem do spam: país e rede (ASN).** Nova página **Origem** (Ferramentas), com seletor de dados (Entradas, Bloqueios efetivos, Denúncias) e de período (7 dias, 30 dias, 12 meses, tudo):
  - evolução por dia ou por mês, total, IPs, países e redes;
  - os 12 países e as 12 redes (operadores, com o número ASN) com mais ocorrências.
- País e rede junto a cada IP em **Entradas**, **Denúncias** e **Testar IP**.
- Dados do **iptoasn.com** (gratuitos, sem registo), guardados em `data/origem.sqlite`, separada da base de dados principal (não entra nas cópias). Atualização automática a cada 7 dias pelas tarefas automáticas, ou a pedido na página Origem. As consultas são locais: nenhum IP é enviado a terceiros.
- Os bloqueios efetivos por IP vêm do registo de consultas, guardado 30 dias: nos períodos «12 meses» e «Tudo» só aparecem esses 30 dias.

## v2.7

Segunda revisão de segurança.

- **Verificação em dois passos (TOTP):** código de 6 dígitos de uma aplicação de autenticação (Google Authenticator, Microsoft Authenticator, Aegis, 1Password, Bitwarden…), além da palavra-passe.
  - Cada utilizador ativa-a em «Palavra-passe e verificação» (código QR ou chave) e desativa-a com a palavra-passe e o código.
  - Em Utilizadores: opção «Obrigatória para todos» (quem não a tiver só abre a página da conta até a ativar) e «Desativar dois passos» de outro utilizador (telemóvel perdido). No servidor: `php bin/desativar-2fa.php <utilizador>`.
  - O mesmo código nunca é aceite duas vezes; as falhas contam para o limite de tentativas; ativar termina as outras sessões.
- **Pedidos de remoção:** a pergunta «Quanto é a + b?» foi substituída por uma prova de trabalho feita pelo browser (em média um milhão de cálculos SHA-256, cerca de 1 segundo), sem serviços de terceiros. Cada desafio serve uma vez. É preciso JavaScript.
- **Segredos cifrados:** palavras-passe SMTP e POP3, token do GitHub e chaves TOTP ficam cifrados na base de dados, com a chave em `config/segredos.key` (criada automaticamente). A chave não sai nas cópias nem nos pacotes; para repor uma cópia da base de dados noutro servidor, copie também esse ficheiro. O Painel avisa se houver segredos ilegíveis.
- **Cookie de sessão** com o prefixo `__Host-` em HTTPS e modo estrito (IDs de sessão desconhecidos são recusados). Depois de atualizar, todos voltam a iniciar sessão uma vez.
- **Content-Security-Policy:** só código, estilos e imagens do próprio site; nada de scripts inline.
- **SMTP e POP3:** autenticação sem TLS recusada (exceto num servidor local, 127.0.0.1).
- **exportar.php** desligado por omissão; ativa-se em Definições → Exportação da zona.
- **criar-admin.php** e o instalador terminam as sessões abertas ao redefinir a palavra-passe.
- Agente SSL 1.2 (instalador v2.15): leitura dos ficheiros do backoffice sem seguir ligações simbólicas; nginx sem versão (`server_tokens off`) e sem `X-Powered-By`; PHP com `expose_php = Off`.

## v2.6

Correções de segurança e de funcionamento (revisão da plataforma).

- **Denúncias — resposta automática:** o texto passa a ser sempre fixo (já não inclui o assunto da denúncia), com o limite de uma resposta por remetente e 20 no total a cada 24 horas. O «From» de uma mensagem pode ser falsificado, e a resposta podia ser usada para enviar texto escolhido por terceiros a qualquer endereço.
- **Denúncias — leitura da caixa:** com «Apagar as mensagens depois de lidas» desligado, uma caixa com 30 ou mais mensagens antigas deixava de ler as novas. Agora as já lidas não contam para o limite de 30 por leitura, e só são guardados os identificadores das mensagens que ainda estão na caixa.
- **Denúncias — remetentes autorizados:** com a lista preenchida, a denúncia tem também de ter sido enviada com autenticação pelos nossos servidores (cabeçalhos Received «with esmtpa/esmtpsa/local»), porque o «From» pode ser falsificado.
- **Pedidos de remoção:** se o IP estiver em mais do que uma entrada (ex.: o próprio IP e uma rede), «Aprovar e remover» remove a entrada do IP e deixa-o protegido, para que deixe mesmo de ser bloqueado; a rede continua bloqueada. O pedido mostra as outras entradas que bloqueiam o IP.
- **Servidores próprios dentro de redes:** ao bloquear uma rede (formulário, importação ou por domínio) que inclua um servidor próprio — um servidor que consulta a lista (página Utilização) e cujo nome reverso corresponde aos padrões de Servidores próprios, confirmado nos dois sentidos — o bloqueio pede confirmação e, ao confirmar, esse servidor fica em Protegidos e de fora do bloqueio.
- **Início de sessão:** além das 5 falhas por IP, há um limite de 10 falhas por utilizador em 15 minutos (vindas de qualquer IP). Os IPv6 contam por rede /64.
- **Sessões:** alterar ou redefinir a palavra-passe termina as outras sessões abertas desse utilizador.
- **Bloquear por domínio:** um nome reverso que indique um fornecedor (ex.: …google.com) só conta se apontar de volta para o mesmo IP.
- **Reativar:** verifica também o limite de tamanho de rede, os intervalos reservados e os servidores próprios.
- **Atualizações:** a cópia da base de dados antes de instalar é feita com VACUUM INTO (consistente); o Histórico regista corretamente a origem do pacote (GitHub ou ficheiro).
- **Página pública:** as consultas feitas por POST também contam para o limite de 30 por hora.

## v2.5

- **Backoffice no telemóvel:**
  - Tabelas passam a cartões (uma linha = um cartão, com o nome de cada coluna); a primeira coluna serve de título. Sem JavaScript, as tabelas continuam com deslocamento horizontal. Em tablet (701–900 px) a tabela mantém-se, mais compacta.
  - Barra de topo fixa e compacta; menu lateral com botão de fechar, altura real do ecrã, fecha ao escolher uma página e não desloca a página por baixo.
  - Separadores com deslocamento horizontal (o ativo fica visível); «Lista de entradas / Bloquear, importar e exportar» ocupam a largura toda.
  - Filtros e pesquisa em coluna, campos a 16 px (sem zoom automático no iPhone), botões e ícones maiores ao toque, botões de formulário a toda a largura.
  - Gráfico por hora com menos rótulos no eixo (sem sobreposição); caminhos longos nos avisos já não saem do ecrã; login e página pública mais compactos.
- Ecrã largo sem alterações.

## v2.4

- **Entradas em dois separadores:** «Lista de entradas» (por omissão, com o número de entradas ativas) e «Bloquear, importar e exportar» (formulário de bloqueio, importação e exportação CSV). Erros no formulário, o relatório de importação e o atalho «Bloquear…» da página Utilização abrem diretamente o segundo separador.


## v2.3

- **Resposta automática nas denúncias não processadas:** quando o spam é reencaminhado sem ser como anexo, o cliente recebe um email com as instruções para «Reencaminhar como anexo» (Outlook, novo Outlook, Gmail, Roundcube, Thunderbird). Quando a mensagem não foi recebida pelos nossos servidores, recebe uma explicação. Usa o SMTP dos Alertas; pode ser desligada em Denúncias.
- Proteções contra respostas em cadeia: não responde a mensagens automáticas, listas, avisos de entrega, endereços «no-reply» nem à própria caixa; no máximo uma resposta por remetente a cada 24 horas.


## v2.2

- **Proteção automática dos servidores próprios:** um IP cujo nome reverso corresponda aos nomes dos nossos servidores (Protegidos → Servidores próprios, ex.: `*.3rhost.pt`) nunca é bloqueado — no formulário, na importação CSV, no bloqueio por domínio e nas denúncias — mesmo que ainda não esteja em Protegidos. O nome reverso é confirmado nos dois sentidos (o nome tem de apontar de volta para o mesmo IP), para que um spammer não se possa proteger pondo um nome nosso no seu IP.
- **Bloquear por domínio:** o estado «A bloquear» passa a «Pode ser bloqueado».
- **Testar IP:** indica «Servidor próprio».


## v2.1

- **Contagem real de IPs bloqueados no Painel:** as redes sobrepostas contam uma só vez e os intervalos protegidos e as redes de fornecedores deixam de ser contados.
- **Página «não encontrada»** para endereços inexistentes, em vez de mostrar o Painel (com o código HTTP 404).
- **Fontes alojadas no próprio servidor** (Figtree e Outfit, licença SIL OFL): nenhuma página, incluindo a pública, contacta o Google Fonts, por isso o IP de quem visita deixa de ser enviado à Google.


## v2.0

- **Bloquear por domínio ou email:** conversão do domínio nas redes de onde envia correio (SPF com «include», «a», «mx», e servidores MX), com proposta revista antes de bloquear. Fornecedores protegidos (pelas redes SPF e pelo nome reverso), intervalos protegidos e redes demasiado grandes nunca podem ser escolhidos, mesmo que o pedido seja forjado. Domínios de email públicos recusados. Entradas ligadas ao domínio, com «Resolver de novo» e remoção em conjunto.
- **Denúncias por email:** leitura POP3 de uma caixa própria, mensagens anexadas (message/rfc822 e .eml), IP de origem a partir do cabeçalho Received escrito pelos nossos servidores (saltos internos e cabeçalhos forjados ignorados), denúncias agrupadas por IP para bloquear ou ignorar, restrição opcional de quem pode denunciar, alerta por email.
- As entradas guardam a origem (domínio ou denúncia), visível e pesquisável na lista.


## v1.9

- **Fornecedores de email protegidos:** as redes de envio dos grandes fornecedores (Google, Microsoft, Yahoo, Apple, Amazon SES, SendGrid, Mailchimp, Mailgun, Brevo, Zoho, Proton, GMX, SAPO) são lidas dos seus registos SPF e atualizadas diariamente. Nunca são publicadas na zona: uma entrada dentro delas é recusada e uma rede bloqueada que as inclua deixa-as de fora. Fornecedores extra podem ser acrescentados.
- **Página Utilização:** consultas por hora e por dia, quem consulta (com nomes), bloqueios efetivos, e IPs não listados mais consultados com atalho para os bloquear. Lê o registo de consultas do rbldnsd (instalador v2.6).
- **Página pública de consulta e remoção** (`/verificar`, em português e inglês): consulta de um IP e pedido de remoção, com limites por hora, pergunta anti-robô, campo escondido e um pedido pendente por IP. Alerta por email aos administradores.
- **Pedidos de remoção no backoffice:** aprovar removendo a entrada, desbloquear só o IP de uma rede (fica protegido), ou recusar, com resposta por email ao requerente. Contador no menu.
- Menu lateral mais compacto.


## v1.8

- **Gestão de utilizadores** no backoffice: criar, desativar, reativar, eliminar e redefinir palavras-passe. Um utilizador desativado perde a sessão de imediato.
- **Alertas por email (SMTP):** servidor DNS sem serviço e recuperado, certificado SSL a 14/7/3/1 dias do fim, erro na geração da zona, nova versão no GitHub e cópia diária falhada. Cada situação gera um só email; email de teste e registo dos últimos alertas.
- **Cópias de segurança da base de dados:** diária automática (14 dias), manuais, e transferência pelo backoffice (também das cópias do código).
- **Importar e exportar a lista em CSV**, com as mesmas regras do formulário de bloqueio e proteção contra fórmulas ao abrir no Excel.
- **Aviso do certificado SSL no Painel** a partir de 14 dias do fim, e dias restantes no Resumo.
- **Definições:** o cartão «Exportação da zona» só aparece em instalações com servidores DNS separados.
- As cópias antes de atualizações deixam de poder apagar as cópias diárias e manuais.


## v1.7

- **Atualizações pelo GitHub** (Sistema → Atualizações): consulta a versão mais recente publicada no repositório, mostra as notas, descarrega o ZIP, confirma o SHA-256 publicado e a versão do pacote, e entrega-o ao sistema de atualizações (com cópia de segurança e confirmação).
- Verificação automática a cada 12 horas, com aviso «Nova versão» no topo das páginas.
- Suporte para repositórios privados com token só de leitura.


## v1.6

- **Gestão de certificados SSL no backoffice** (Sistema → Certificado SSL): emitir e renovar certificados Let's Encrypt, instalar certificados próprios (incluindo curingas), ativar ou desativar o HTTPS obrigatório e remover o certificado.
- As operações são executadas por um **agente SSL** (root, fora da pasta do site), instalado pelo instalador do servidor v2.2. Tudo o que vem do backoffice é tratado como não confiável: validação de cada pedido, recusa de ligações simbólicas, chave privada guardada só com acesso do root.
- A configuração do nginx passa a ser gerada pelo agente, validada com `nginx -t` antes de cada alteração e reposta automaticamente se for inválida.
- Resultado de cada operação na página (com o registo do certbot) e no Histórico.


## v1.5

- **Zona por omissão `dnsbl.3rhost.pt`:** o site do backoffice fica em `bl.3rhost.pt` e a lista em `dnsbl.3rhost.pt`, sem conflito entre os dois.
- **Um servidor de nomes por omissão** (`ns-bl1.3rhost.pt`), para a instalação com uma só VM.
- **`{zona}` no texto de rejeição:** é substituído pelo nome da zona, para o texto não ficar desatualizado se a zona mudar.
- **Ajuste automático das definições** de instalações anteriores que ainda tinham os valores por omissão antigos (uma só vez, registado no Histórico).


## v1.4

Funcionamento sem linha de comandos nem acesso root no servidor do backoffice.

- **Instalação pelo browser:** se ainda não houver utilizadores, o site abre a página de instalação. O administrador é criado com um código guardado em `data/codigo-instalacao.txt`, que se lê no gestor de ficheiros do ISPmanager. O ficheiro é apagado no fim.
- **Tarefas automáticas sem cron:** expirações, geração da zona e verificação dos servidores DNS correm sozinhas, no máximo uma vez por minuto, quando os servidores DNS sincronizam e quando se usa o backoffice. O cron passa a ser opcional.
- **Atualizações pelo backoffice** (Sistema → Atualizações): carregar o ZIP, verificar a versão e o SHA-256, e instalar. Cópia automática do código e da base de dados antes de cada atualização, reposição automática se a instalação falhar a meio (incluindo a remoção dos ficheiros novos) e «Repor» para voltar a qualquer cópia. Proteção contra pacotes inválidos, antigos ou com caminhos maliciosos.
- **Página de erro com a causa provável** (por exemplo, extensão `pdo_sqlite` em falta ou pasta `data/` sem permissão), em vez de um «HTTP 500» sem explicação.
- **`config/config.php` nunca é substituído:** os pacotes trazem `config/config.exemplo.php`, copiado para `config.php` só se ele não existir.
- **ZIP sem pasta de topo:** extrai-se diretamente na raiz do site.


## v1.3

- **`index.php` na raiz:** deixa de existir a pasta `public/`. `index.php`, `exportar.php` e `assets/` ficam na raiz do projeto.
- **Proteção das pastas internas:** `.htaccess` em todas as pastas internas e na raiz (compatíveis com Apache 2.2 e 2.4) e regras para nginx em `rbldnsd/nginx-exemplo.conf`.
- **Os ficheiros PHP internos recusam execução direta** pela web.
- **Aviso se `data/` estiver exposta:** o backoffice verifica, a partir do browser, se a pasta de dados está acessível e mostra um aviso no topo de todas as páginas.


## v1.2

Correções resultantes da revisão de todo o funcionamento (backoffice → zona → servidores DNS → Exim).

- **Proteção garantida:** confirmado num rbldnsd real que, numa zona com `1.2.3.4` e `!1.2.3.0/24`, o IP continua bloqueado (a regra mais específica prevalece). O gerador passou a não publicar entradas que estejam inteiramente dentro de um intervalo protegido; as exclusões ficam só para IPs protegidos dentro de redes bloqueadas, onde funcionam.
- **Bloquear redes que incluem IPs protegidos:** antes era recusado; agora é possível, com confirmação, e os IPs protegidos ficam de fora. Continua a ser recusado bloquear algo que está todo dentro de um intervalo protegido.
- **Estado dos servidores DNS:** a zona tem um registo de versão (`3.0.0.127`). O cron consulta cada servidor de nomes diretamente e o backoffice mostra se responde e se está atualizado; avisos no Painel e no topo das páginas; mudanças de estado registadas no Histórico.
- **Contacto nas mensagens de rejeição:** novo campo em Definições, acrescentado a todos os textos de rejeição.
- **Mudança do nome da zona:** pede confirmação e explica o que tem de ser alterado nos servidores DNS, na delegação e nos nós.
- **Atualização automática do formato:** ao mudar o formato do ficheiro da zona, o cron gera-a de novo sem intervenção.


## v1.1

Correções resultantes da revisão da v1.0.

- **Editar entradas inativas:** numa entrada expirada ou removida só o motivo pode ser alterado. Antes, mudar a expiração reativava-a sem as verificações de «Reativar».
- **Alterações nunca ficam por publicar:** cada alteração é registada antes de ser gravada; se um pedido falhar a meio, o cron gera a zona no minuto seguinte.
- **Geração da zona com bloqueio exclusivo:** o backoffice e o cron já não podem publicar uma versão antiga ao gerarem a zona em simultâneo.
- **Verificação de PTR com limite de tempo:** no máximo 10 segundos no total; os IPs que ficarem por verificar passam para confirmação, em vez de serem bloqueados sem verificação.
- **Aviso quando o cron não corre:** Painel e Definições mostram a última execução e avisam se passaram mais de 5 minutos.
- **Scripts de linha de comandos só com o dono de `data/`:** evita que o SQLite e a zona fiquem a pertencer ao root.
- **Sincronização por conteúdo:** o script dos servidores rbldnsd compara o conteúdo em vez da data, para não perder atualizações feitas no mesmo segundo.
- **Token de exportação em cabeçalho HTTP** (`X-DNSBL-Token`), para não ficar nos registos do servidor web. `?token=` continua aceite por compatibilidade.
- **Fim de sessão por inatividade** (120 minutos, configurável).
- **HTTPS obrigatório** (configurável; localhost fica de fora para testes) e cabeçalho HSTS.
- **Proxies de confiança:** com `trusted_proxies`, o IP real do cliente é lido de `X-Forwarded-For`, para o limite de tentativas de login e a lista de IPs autorizados funcionarem atrás de um proxy.

## v1.0

Primeira versão: bloqueio de IPv4 por IP ou rede, intervalos protegidos, histórico, teste de IPs, geração da zona para o rbldnsd e exportação para os servidores DNS.
