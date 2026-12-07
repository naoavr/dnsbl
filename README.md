# DNSBL 3rhost

Lista negra DNS própria para os servidores de correio ISPmanager: um backoffice para gerir os IPs bloqueados e um servidor DNS (rbldnsd) que responde às consultas dos nós.

```
https://dnsbl.3rhost.pt               → site de gestão
58.39.118.92.dnsbl.3rhost.pt  (DNS)   → consulta da lista pelos nós ISPmanager
```

## Instalação (servidor dedicado: VM ou container Debian/Ubuntu/AlmaLinux)

```bash
curl -fsSL -o install.sh https://raw.githubusercontent.com/naoavr/dnsbl/main/install.sh
bash install.sh
```

Não use `curl … | bash`: o instalador traz a plataforma dentro do próprio ficheiro e faz perguntas.

Depois da instalação, na zona DNS do domínio principal:

```
dnsbl    IN NS  ns-bl1.3rhost.pt.
ns-bl1   IN A   IP_DO_SERVIDOR
```

e, no site: **Certificado SSL → Emitir certificado**, **Protegidos** (IPs dos nós) e, por fim, em cada nó ISPmanager: **Proteção anti-spam → DNSBL → `dnsbl.3rhost.pt`**.

Correr o `install.sh` de novo é seguro: mantém os dados e a configuração e atualiza a plataforma se a versão incluída for mais recente.

## Atualizações

- **Plataforma:** no backoffice, **Sistema → Atualizações**. As versões publicadas neste repositório aparecem sozinhas (verificação a cada 12 horas); também é possível carregar um ZIP à mão. Há sempre cópia de segurança e reposição.
- **Agente SSL, rbldnsd e serviços do servidor:** correr de novo o `install.sh`.

## Publicar uma versão nova

1. Alterar o código em `plataforma/` (e/ou `agente/`, `instalador/`).
2. Subir `APP_VERSION` em `plataforma/app/bootstrap.php` e registar as alterações em `plataforma/ALTERACOES.md`.
3. Construir e enviar:
   ```bash
   bash ferramentas/construir.sh          # gera install.sh e dist/dnsbl-vX.Y.zip
   git add -A && git commit -m "DNSBL vX.Y"
   git push
   ```

Ao chegar ao `main` uma `APP_VERSION` nova, o GitHub Actions (**Publicar versão**) verifica a sintaxe do PHP, constrói os ficheiros e publica sozinho a release `vX.Y`, com o `dnsbl-vX.Y.zip`, o `install.sh` e as notas da secção `## vX.Y` de `plataforma/ALTERACOES.md`. Se a release dessa versão já existir, não faz nada. Também se pode correr à mão em **Actions → Publicar versão → Run workflow**.

## Estrutura

| Pasta | Conteúdo |
|---|---|
| `plataforma/` | Backoffice (PHP 8 + SQLite). É o conteúdo do ZIP de cada versão. |
| `agente/` | Agente SSL (corre como root no servidor; gere certificados e nginx). |
| `instalador/` | Modelo do instalador; o `install.sh` final é gerado por `ferramentas/construir.sh`. |
| `instalador/rbldnsd/` | Código-fonte do rbldnsd e as correções da DNSBL: consultas CAA (sem ela, o Let's Encrypt não emite certificados para nomes da zona) e nomes intermédios (sem ela, a lista não funciona através de resolvers com minimização de consultas, como a Cloudflare e a Google). O instalador compila-o no servidor. |
| `ferramentas/` | Construção dos pacotes. |
| `install.sh` | Instalador pronto a usar (gerado). |

## Segurança

- O repositório não contém configuração local, base de dados, certificados nem tokens (ver `.gitignore`).
- Repositório público: as atualizações funcionam sem token. Repositório privado: indicar no backoffice um token só de leitura, limitado a este repositório.
- Nunca colocar tokens ou palavras-passe em ficheiros do repositório.
