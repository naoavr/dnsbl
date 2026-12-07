# DNSBL v2.9 — Instalação

O backoffice instala-se, usa-se e atualiza-se **sem linha de comandos nem acesso root**: basta o painel ISPmanager e o browser.

A plataforma tem três partes:

1. **Backoffice** (PHP + SQLite3): onde se gerem os IPs bloqueados e os intervalos protegidos. Gera o ficheiro da zona.
2. **Servidores rbldnsd** (2, para redundância): servem a zona por DNS e descarregam-na do backoffice de minuto a minuto.
3. **Nós ISPmanager**: consultam a zona através do campo DNSBL do painel.

Esta versão bloqueia apenas IPv4, por IP ou por rede (CIDR).

---

## 1. Backoffice (só ISPmanager e browser)

1. **Criar o site no ISPmanager**, com PHP **8.0 ou superior** e certificado SSL.
   Nomes usados neste guia: o site do backoffice em **`bl.3rhost.pt`** e a zona da lista em **`dnsbl.3rhost.pt`**. Os dois têm de ser diferentes, porque o nome da zona é delegado para o servidor DNS e deixaria de servir o site.
2. **Ativar as extensões PHP** na versão de PHP do site (no ISPmanager, nas definições de PHP): `pdo_sqlite`, `sqlite3` e `zip`.
3. **Carregar o ZIP** no gestor de ficheiros do ISPmanager, para a raiz do site, e extrair. O ZIP não tem pasta de topo: o `index.php` fica logo na raiz do site.
4. **Proteção das pastas internas.** As pastas `app/`, `bin/`, `config/`, `data/` e `rbldnsd/` não podem ser acessíveis pela web.
   - Em **Apache** (o caso habitual do ISPmanager com PHP em CGI/FastCGI), os `.htaccess` incluídos já tratam disso.
   - Em **nginx sem Apache**, acrescente na configuração nginx do site as regras de `rbldnsd/nginx-exemplo.conf`.
   - O backoffice confirma: se a pasta `data/` estiver exposta, aparece um aviso vermelho no topo de todas as páginas.
5. **Abrir o site no browser.** Aparece a página de instalação, que pede um código de instalação:
   - no gestor de ficheiros, abra `data/codigo-instalacao.txt` e copie o código;
   - escolha o utilizador e a palavra-passe do administrador.

   O código impede que outra pessoa crie o administrador antes de si. O ficheiro é apagado automaticamente.
6. **Definições:** confirmar o nome da zona, os servidores de nomes e o contacto SOA, e preencher o **contacto para pedidos de remoção** (por exemplo `abuse@3rhost.pt`; confirme que o endereço existe).
7. **Protegidos:** adicionar os IPs de todos os nós, dos servidores DNS e de outros servidores próprios.
8. **Definições → Exportação da zona:** copiar o endereço e o token, usados no passo 2.4.

### Tarefas automáticas (sem cron)

As expirações, a geração da zona e a verificação dos servidores DNS correm sozinhas, no máximo uma vez por minuto:
- quando os servidores rbldnsd descarregam a zona (o que fazem de minuto a minuto);
- quando alguém usa o backoffice.

Opcionalmente, para garantir a execução mesmo sem sincronização, pode criar uma tarefa no **Agendador (cron) do ISPmanager** do utilizador do site, sem root:

```
/opt/php81/bin/php /var/www/UTILIZADOR/data/www/SITE/bin/dnsbl-cron.php
```

(ajuste a versão de PHP e o caminho do site)

### Configuração avançada (opcional)

No gestor de ficheiros, `config/config.php` (criado automaticamente na primeira utilização, a partir de `config/config.exemplo.php`; as atualizações nunca o substituem):
- `brand`, `brand_sub`, `logo_url`: nome e logótipo;
- `force_https` (ativo): redireciona sempre para HTTPS;
- `session_idle_minutes` (120): a sessão termina ao fim deste tempo sem uso;
- `trusted_proxies`: só se o backoffice estiver atrás de um proxy próprio, por exemplo `['127.0.0.1']`.

---

## 2. Servidores rbldnsd

Esta é a única parte que exige acesso de administrador, mas nos **servidores DNS** (por exemplo 2 VMs pequenas no Proxmox), não no servidor do backoffice. Cada um precisa de um IP público com **a porta 53 livre**: não instalar nos nós ISPmanager que já servem DNS.

1. **Instalar o rbldnsd.** Em AlmaLinux/Rocky, verificar se o EPEL tem o pacote:
   ```bash
   dnf install -y epel-release && dnf search rbldnsd
   dnf install -y rbldnsd
   ```
   Se o pacote não existir, compilar a partir do código-fonte (`github.com/spamhaus/rbldnsd`).

2. **Preparar o utilizador e a pasta:**
   ```bash
   useradd -r -s /sbin/nologin rbldnsd 2>/dev/null || true
   mkdir -p /var/lib/rbldnsd && chmod 755 /var/lib/rbldnsd
   ```

3. **Serviço:** copiar `rbldnsd/rbldnsd-dnsbl.service` para `/etc/systemd/system/`, substituir `IP_DO_SERVIDOR` pelo IP público da máquina e confirmar o nome da zona. Se o pacote já trouxer um serviço `rbldnsd` próprio, desativá-lo para não ocupar a porta 53.

4. **Sincronização:**
   ```bash
   cp bin/sincronizar-zona.sh /usr/local/sbin/ && chmod 700 /usr/local/sbin/sincronizar-zona.sh
   ```
   Editar o ficheiro e colar em `URL=` o endereço e em `TOKEN=` o token copiados do backoffice. Testar uma vez à mão:
   ```bash
   /usr/local/sbin/sincronizar-zona.sh && tail -n 1 /var/lib/rbldnsd/dnsbl.zone
   ```
   Ativar o cron:
   ```
   * * * * * root /usr/local/sbin/sincronizar-zona.sh
   ```
   O script só substitui o ficheiro se o receber completo e se o conteúdo for diferente do atual. Se o backoffice estiver em baixo, a zona atual continua a ser servida.

5. **Arrancar:**
   ```bash
   systemctl daemon-reload && systemctl enable --now rbldnsd-dnsbl
   ```

6. **Firewall:** abrir UDP e TCP 53 a partir de qualquer origem.

---

## 3. Delegação DNS

Na zona `3rhost.pt` (no ISPmanager ou onde estiver o DNS do domínio), criar:

```
dnsbl    IN NS  ns-bl1.3rhost.pt.
ns-bl1   IN A   IP_DO_SERVIDOR
```

Se existir um registo A para `dnsbl.3rhost.pt`, apague-o: depois da delegação, esse nome é respondido pelo rbldnsd.
O nome do servidor tem de coincidir com «Servidores de nomes da zona» em Definições. Com um segundo servidor, acrescente outro NS (`ns-bl2`) e o respetivo registo A.

---

## 4. Testes

No backoffice:
- **Definições → Servidores DNS → Verificar agora:** cada servidor tem de aparecer como «Atualizado».
- **Testar IP → Testar entrada de teste:** a resposta DNS tem de coincidir com o estado na lista.

---

## 5. Ativar nos nós ISPmanager

Só depois de os testes passarem, em cada nó:

**Correio → Proteção anti-spam → DNSBL → Criar domínio** → `dnsbl.3rhost.pt`

Notas:
- O Exim do ISPmanager consulta as DNSBL **por IP** e rejeita qualquer resposta `127.x.x.x`.
- A lista branca do ISPmanager é verificada **antes** das DNSBL.
- Os clientes que enviam com autenticação SMTP são aceites antes da consulta à DNSBL, por isso um IP bloqueado não os impede de enviar.
- Remetentes que se liguem por IPv6 não são verificados.

### Mudar o nome da zona

O nome em Definições não muda nada sozinho. É preciso alterar também a linha `ExecStart` do rbldnsd em cada servidor DNS, os registos NS da delegação e o domínio em DNSBL em cada nó ISPmanager.

---

## Verificação automática dos servidores DNS

Uma vez por minuto, o backoffice consulta **diretamente** cada servidor de nomes (UDP 53):
- `2.0.0.127.<zona>` tem de devolver `127.0.0.2`, o que confirma que o servidor serve a zona;
- `3.0.0.127.<zona>` devolve, em TXT, a versão da zona que o servidor tem.

Se algum servidor não responder ou continuar com uma versão antiga mais de 5 minutos depois de uma alteração, o Painel e o topo de todas as páginas mostram um aviso. O servidor do backoffice tem de conseguir enviar consultas UDP para a porta 53 dos servidores rbldnsd.

Os endereços `127.0.0.2` e `127.0.0.3` são reservados (loopback), por isso estas entradas nunca bloqueiam ninguém.

---

## Atualizações

Em **Sistema → Atualizações**:
1. Carregar o ZIP da nova versão. O pacote é verificado (versão, ficheiros, SHA-256) sem instalar nada.
2. Confirmar «Instalar». Antes de instalar, o backoffice guarda uma cópia do código e da base de dados em `data/copias/`.
3. Se a instalação falhar a meio, o código anterior é reposto automaticamente.
4. Para voltar a uma versão anterior, use «Repor» na lista de cópias de segurança.

Nunca são substituídos o `config/config.php` nem os dados (`data/`).

### Pelo GitHub

O cartão **Atualizações pelo GitHub** consulta a versão mais recente publicada no repositório (por omissão `naoavr/dnsbl`). A verificação corre sozinha a cada 12 horas e, quando há versão nova, aparece um aviso no topo das páginas.

«Descarregar» obtém o ZIP anexado à versão, confirma o SHA-256 publicado pelo GitHub e a versão do pacote, e deixa-o pronto no cartão «Instalar atualização», onde se confirma a instalação como num ZIP carregado à mão (com cópia de segurança).

Repositórios privados precisam de um token só de leitura, indicado no cartão **Repositório**. Com um repositório público, não é preciso token.

As atualizações pelo backoffice atualizam a plataforma. O agente SSL e os serviços do servidor atualizam-se voltando a correr o `install.sh`.

### Atualizar a partir da v1.3 (só desta vez)

A v1.3 ainda não tem o sistema de atualizações, por isso esta atualização faz-se no gestor de ficheiros:
1. Carregar o ZIP da v1.4 para a raiz do site e extrair por cima, aceitando substituir. O ZIP não traz `config/config.php` nem a base de dados, por isso a configuração e os dados mantêm-se.
2. Se ainda existir a pasta `public/` de versões antigas, pode apagá-la.
3. Abrir o backoffice. A partir daqui, as próximas versões instalam-se em Atualizações.

---

## Tempo até um bloqueio ou remoção ter efeito

| Passo | Tempo máximo |
|---|---|
| Sincronização dos servidores rbldnsd | 1 minuto |
| Recarregamento do rbldnsd | 60 segundos |
| Cache dos resolvers dos nós (TTL) | 300 segundos, por omissão |

Na prática, até cerca de 7 minutos.

### Atualizar a partir da v1.4

Em Atualizações, carregar o ZIP da v1.5 e instalar. Na primeira utilização, as definições que ainda tinham os valores por omissão antigos são ajustadas automaticamente (fica registado no Histórico):
- zona `bl.3rhost.pt` → `dnsbl.3rhost.pt`;
- servidores de nomes: só `ns-bl1.3rhost.pt`;
- texto de rejeição passa a usar `{zona}`.

Valores que tenha alterado à mão não são tocados.

---

## Certificado SSL (Sistema → Certificado SSL)

Disponível nas instalações feitas com o instalador do servidor (v2.2 ou superior), que instala o **agente SSL**: um programa que corre como root, fora da pasta do site, e executa só as operações pedidas no backoffice.

- **Let's Encrypt:** indique o email e «Emitir certificado». O servidor confirma primeiro que o domínio aponta para ele na internet. A renovação é automática; «Renovar agora» pede a renovação manualmente.
- **Certificado próprio:** carregue o certificado, a chave privada e, se houver, a cadeia intermédia. O servidor confirma que a chave corresponde, que o certificado cobre o domínio (aceita curingas como `*.3rhost.pt`) e que não expirou.
- **HTTPS obrigatório:** redireciona todos os acessos por HTTP para HTTPS.
- **Remover:** o site volta a funcionar só por HTTP.

Cada alteração do nginx é validada (`nginx -t`) antes de ser aplicada; se for inválida, a configuração anterior é reposta. O resultado de cada operação aparece na página e no Histórico.

### Atualizar a partir da v1.5

Volte a correr o instalador (`install.sh`, v2.2 ou superior) no servidor e carregue Enter em todas as perguntas. Atualiza a plataforma para a v1.6, instala o certbot e o agente SSL, e mantém os dados.

---

## Utilizadores, alertas, cópias e CSV (v1.8)

- **Sistema → Utilizadores:** criar utilizadores, desativar (a sessão termina de imediato), reativar, eliminar (só depois de desativado) e redefinir palavras-passe. Fica sempre pelo menos um utilizador ativo e ninguém se pode desativar a si próprio.
- **Sistema → Alertas por email:** servidor SMTP, remetente e destinatários. Recomendado: uma caixa de correio própria no ISPmanager (por exemplo dnsbl@3rhost.pt). «Enviar email de teste» confirma a configuração. Cada situação gera um só email.
- **Sistema → Cópias de segurança:** cópia diária automática da base de dados (14 dias), cópias manuais (10) e transferência de qualquer cópia. Transfira regularmente uma cópia para fora do servidor.
- **Lista negra → Entradas:** importar CSV (IP ou rede; motivo e expiração opcionais) com as mesmas regras do formulário, e exportar CSV para Excel.

---

## Fornecedores protegidos, utilização e pedidos de remoção (v1.9)

- **Lista negra → Fornecedores:** as redes de envio de Google, Microsoft, Yahoo, Apple, Amazon SES, SendGrid, Mailchimp, Mailgun, Brevo, Zoho, Proton, GMX e SAPO são lidas dos registos SPF que cada um publica e atualizadas uma vez por dia (pela tarefa cron do servidor). Estes IPs nunca são bloqueados. É possível acrescentar outros fornecedores ou desativar um deles.
- **Ferramentas → Utilização:** exige o registo de consultas do rbldnsd, ativado pelo instalador v2.6 ou superior. Mostra quem consulta (dê nomes às fontes, por exemplo «gaia»), o volume por hora e por dia, os IPs bloqueados que tentaram enviar e os IPs não listados mais consultados.
- **Página pública:** `https://<site>/verificar`. Quem é rejeitado consulta o IP e pede a remoção (com limites por hora, pergunta anti-robô e um só pedido pendente por IP). Os pedidos aparecem em **Lista negra → Pedidos de remoção**, onde se aprova (remover a entrada, ou desbloquear só esse IP de uma rede) ou recusa, com resposta por email ao requerente. Sugestão: use este endereço no «Contacto para pedidos de remoção» das Definições.

---

## Bloquear por domínio e denúncias por email (v2.0)

- **Lista negra → Por domínio:** escreva um domínio ou email. A plataforma mostra as redes e IPs de onde o domínio envia correio (SPF, incluindo «include», e servidores MX), com a origem, o nome reverso e o estado de cada um. Nada é bloqueado sem escolher. Nunca podem ser escolhidos: redes de fornecedores protegidos, servidores cujo nome reverso indica um fornecedor (ex.: MX do Google), intervalos protegidos, redes demasiado grandes. Domínios de email públicos (gmail.com, outlook.com, sapo.pt…) são recusados. As entradas ficam ligadas ao domínio: «Resolver de novo» e «Remover tudo deste domínio».
- **Lista negra → Denúncias:** crie uma caixa de correio (ex.: spam@3rhost.pt) e configure-a na página (POP3). A caixa é lida de 5 em 5 minutos pela tarefa cron do servidor. Os clientes reencaminham o spam **como anexo**. O IP é o que entregou a mensagem aos servidores indicados em «Os meus servidores de correio» (ex.: `*.3rhost.pt`); os cabeçalhos mais abaixo, que podem ser forjados, são ignorados. As denúncias ficam pendentes, agrupadas por IP, para bloquear ou ignorar; IPs de fornecedores protegidos são ignorados automaticamente. Alerta por email com o resumo, no máximo uma vez por hora.
