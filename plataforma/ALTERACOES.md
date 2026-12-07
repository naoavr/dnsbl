# DNSBL — Alterações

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
