#!/usr/bin/env bash
# =============================================================================
# install.sh — instalador do servidor DNSBL (v2.20)
# Instala TUDO numa só VM/container: o site de gestão (backoffice) e o
# servidor DNS da lista (rbldnsd), ambos no mesmo nome, ex.: dnsbl.3rhost.pt
#
#   https://dnsbl.3rhost.pt              → site de gestão
#   58.39.118.92.dnsbl.3rhost.pt (DNS)   → consulta da lista pelos nós ISPmanager
#
# O que faz:
#   1. instala nginx, PHP-FPM (com SQLite e zip), rbldnsd e ferramentas
#   2. instala a plataforma DNSBL (a versão incluída neste script)
#   3. cria o administrador e configura a zona
#   4. o backoffice escreve a zona diretamente para o rbldnsd (sem sincronização)
#   5. configura o rbldnsd para responder à lista E ao endereço do site
#   6. cron das tarefas automáticas, firewall local e testes
#   7. agente SSL: os certificados gerem-se no backoffice (Sistema → Certificado SSL)
#
# Sistemas: Debian 11+, Ubuntu 20.04+, AlmaLinux/Rocky/RHEL 8 e 9
#
# Uso (como root):
#   bash install.sh              instalação (pergunta os dados)
#   bash install.sh --remover    remove serviços e configuração
#
# Pode ser executado várias vezes. Os dados e a configuração são sempre mantidos;
# se a plataforma incluída for mais recente do que a instalada, o código é atualizado
# (com cópia de segurança da versão anterior).
# =============================================================================
set -u

VERSAO="2.20"
DOMINIO=""
NS_NOME=""
IP_PUBLICO=""
IP_ESCUTA=""
ADMIN=""
DNS_LIMITE_ENV="${DNS_LIMITE:-}"   # ex.: DNS_LIMITE=200 bash install.sh
DNS_LIMITE=""          # pedidos DNS por segundo e por IP de origem (v2.20); vazio = 100
MODO="instalar"

DIR_SITE="/var/www/dnsbl"
DIR_DNS="/var/lib/rbldnsd"
SERVICO_DNS="rbldnsd-dnsbl"
UNIT_DNS="/etc/systemd/system/${SERVICO_DNS}.service"
CRON="/etc/cron.d/dnsbl"
ESTADO="/etc/dnsbl-instalacao.conf"
AGENTE="/usr/local/lib/dnsbl/ssl-agente.php"
DIR_ACME="/var/lib/dnsbl-acme"

# ---------- saída ----------
if [ -t 1 ]; then
    C_OK=$'\e[32m'; C_ERR=$'\e[31m'; C_AV=$'\e[33m'; C_T=$'\e[1m'; C_0=$'\e[0m'
else
    C_OK=""; C_ERR=""; C_AV=""; C_T=""; C_0=""
fi
passo() { echo; echo "${C_T}==> $*${C_0}"; }
ok()    { echo "    ${C_OK}✔${C_0} $*"; }
aviso() { echo "    ${C_AV}!${C_0} $*"; }
erro()  { echo; echo "${C_ERR}✘ ERRO:${C_0} $*" >&2; exit 1; }

while [ $# -gt 0 ]; do
    case "$1" in
        --ssl)     echo "Os certificados SSL gerem-se agora no site: Sistema → Certificado SSL."; exit 0 ;;
        --remover) MODO="remover"; shift ;;
        -h|--help) sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) erro "Opção desconhecida: $1 (use --help)" ;;
    esac
done

[ "$(id -u)" -eq 0 ] || erro "Este script tem de ser executado como root."
command -v systemctl >/dev/null 2>&1 || erro "É necessário systemd."
[ -r /etc/os-release ] || erro "Não foi possível identificar o sistema operativo."
. /etc/os-release
case "${ID:-} ${ID_LIKE:-}" in
    *rhel*|*centos*|*fedora*|*almalinux*|*rocky*) FAMILIA="rhel" ;;
    *debian*|*ubuntu*)                             FAMILIA="debian" ;;
    *) erro "Sistema não suportado: ${PRETTY_NAME:-desconhecido}" ;;
esac

instalar_pacotes() {
    if [ "$FAMILIA" = "rhel" ]; then
        dnf -y -q install "$@" >/dev/null 2>&1
    else
        DEBIAN_FRONTEND=noninteractive apt-get -y -q install "$@" >/dev/null 2>&1
    fi
}

# Utilizador do PHP-FPM e serviço
detetar_php() {
    if [ "$FAMILIA" = "debian" ]; then
        PHP_FPM="$(systemctl list-unit-files 'php*-fpm.service' --no-legend 2>/dev/null | awk '{print $1}' | sort -V | tail -n 1)"
        PHP_FPM="${PHP_FPM%.service}"
        PHP_USER="www-data"
        PHP_VER="${PHP_FPM#php}"; PHP_VER="${PHP_VER%-fpm}"
        PHP_SOCK="/run/php/php${PHP_VER}-fpm.sock"
        NGINX_CONF="/etc/nginx/sites-available/dnsbl.conf"
    else
        PHP_FPM="php-fpm"
        PHP_USER="$(awk -F= '/^[[:space:]]*user[[:space:]]*=/{gsub(/[[:space:]]/,"",$2); print $2; exit}' /etc/php-fpm.d/www.conf 2>/dev/null)"
        PHP_USER="${PHP_USER:-apache}"
        PHP_SOCK="/run/php-fpm/www.sock"
        NGINX_CONF="/etc/nginx/conf.d/dnsbl.conf"
    fi
}

# ---------- remoção ----------
if [ "$MODO" = "remover" ]; then
    passo "A remover a DNSBL"
    systemctl disable --now "$SERVICO_DNS" >/dev/null 2>&1
    systemctl disable --now dnsbl-ssl.path dnsbl-ssl-estado.timer >/dev/null 2>&1
    rm -f "$UNIT_DNS" "$CRON" /etc/nginx/sites-enabled/dnsbl.conf /etc/nginx/sites-available/dnsbl.conf /etc/nginx/conf.d/dnsbl.conf \
          /etc/systemd/system/dnsbl-ssl.path /etc/systemd/system/dnsbl-ssl.service \
          /etc/systemd/system/dnsbl-ssl-estado.service /etc/systemd/system/dnsbl-ssl-estado.timer "$AGENTE" \
          /etc/logrotate.d/dnsbl /usr/local/sbin/rbldnsd-dnsbl /etc/php/*/fpm/conf.d/99-dnsbl.ini /etc/php.d/99-dnsbl.ini \
          /etc/systemd/system/dnsbl-limite-dns.service /etc/dnsbl/limite-dns.nft
    systemctl disable --now dnsbl-limite-dns.service >/dev/null 2>&1
    command -v nft >/dev/null 2>&1 && nft delete table inet dnsbl_limite >/dev/null 2>&1
    # O certbot guardou o gancho de renovação a apontar para o agente: sem isto, cada renovação terminava com erro
    for F in /etc/letsencrypt/renewal/*.conf; do
        [ -f "$F" ] && grep -q 'ssl-agente.php' "$F" && sed -i '/ssl-agente\.php/d' "$F"
    done
    systemctl daemon-reload >/dev/null 2>&1
    systemctl reload nginx >/dev/null 2>&1
    ok "Serviço DNS, cron, configuração do nginx, agente SSL e gancho do certbot removidos"
    aviso "Mantidos: $DIR_SITE (código e base de dados), $DIR_DNS, /etc/dnsbl e /etc/letsencrypt (certificados), /etc/dnsbl-instalacao.conf, /var/lib/dnsbl-acme, /var/log/dnsbl-ssl.log e os pacotes."
    exit 0
fi

echo "${C_T}Instalação da DNSBL (site de gestão + servidor DNS) — v${VERSAO}${C_0}"

# ---------- dados ----------
perguntar() {
    local var="$1" texto="$2" pred="${3:-}" valor
    while [ -z "${!var}" ]; do
        if [ -n "$pred" ]; then
            read -r -p "    $texto [$pred]: " valor
            valor="${valor:-$pred}"
        else
            read -r -p "    $texto: " valor
        fi
        printf -v "$var" '%s' "$valor"
    done
}

[ -r "$ESTADO" ] && . "$ESTADO"
[ -n "$DNS_LIMITE_ENV" ] && DNS_LIMITE="$DNS_LIMITE_ENV"
passo "Configuração"
IP_DETETADO="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") {print $(i+1); exit}}')"
SUG_DOMINIO="${DOMINIO:-dnsbl.3rhost.pt}"; DOMINIO=""
perguntar DOMINIO "Endereço do site e nome da lista" "$SUG_DOMINIO"
DOMINIO="${DOMINIO,,}"
[[ "$DOMINIO" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$ ]] || erro "Nome inválido: $DOMINIO"
PAI="${DOMINIO#*.}"
SUG_NS="${NS_NOME:-ns-bl1.${PAI}}"; NS_NOME=""
perguntar NS_NOME "Nome do servidor de nomes (criado na zona ${PAI})" "$SUG_NS"
NS_NOME="${NS_NOME,,}"
[[ "$NS_NOME" =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$ ]] || erro "Nome inválido: $NS_NOME"
SUG_ESC="${IP_ESCUTA:-$IP_DETETADO}"; IP_ESCUTA=""
perguntar IP_ESCUTA "IP local onde o DNS vai escutar" "$SUG_ESC"
SUG_PUB="${IP_PUBLICO:-$IP_ESCUTA}"; IP_PUBLICO=""
perguntar IP_PUBLICO "IP público deste servidor (se houver NAT, o IP de fora)" "$SUG_PUB"
for ip in "$IP_ESCUTA" "$IP_PUBLICO"; do
    [[ "$ip" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || erro "IP inválido: $ip"
done
ip -4 addr show | grep -q "inet ${IP_ESCUTA}/" || erro "O IP $IP_ESCUTA não está configurado nesta máquina."

SUG_ADMIN="${ADMIN:-admin}"; ADMIN=""
perguntar ADMIN "Utilizador administrador do site" "$SUG_ADMIN"
[[ "$ADMIN" =~ ^[a-zA-Z0-9._-]{3,32}$ ]] || erro "Utilizador inválido (3 a 32 caracteres: letras, números, ponto, hífen ou _)."
SENHA=""
while [ -z "$SENHA" ]; do
    read -r -s -p "    Palavra-passe (mínimo 10 caracteres; Enter mantém a atual numa reinstalação): " S1; echo
    if [ -z "$S1" ] && [ -f "$DIR_SITE/data/dnsbl.sqlite" ]; then SENHA="-"; break; fi
    [ "${#S1}" -ge 10 ] || { aviso "Tem de ter pelo menos 10 caracteres."; continue; }
    read -r -s -p "    Repetir palavra-passe: " S2; echo
    [ "$S1" = "$S2" ] || { aviso "As palavras-passe não coincidem."; continue; }
    SENHA="$S1"
done
ok "Site e lista em $DOMINIO; DNS em ${IP_ESCUTA}:53 (público ${IP_PUBLICO})"

# ---------- portas ----------
passo "A verificar as portas"
porta53_ocupada() {
    # Coluna 4 do «ss -H -lnu»: endereço local (ex.: 91.209.16.23:53, 0.0.0.0:53, *:53)
    ss -H -lnu 2>/dev/null | awk '{print $4}' | grep -Eq "^(${IP_ESCUTA//./\\.}|0\.0\.0\.0|\*|\[::\]):53$"
}
mostrar_porta53() {
    echo "      O que está a usar a porta 53:"
    ss -H -lnup 2>/dev/null | awk '$4 ~ /:53$/' | sed 's/^/        /'
}
if porta53_ocupada && ! systemctl is-active --quiet "$SERVICO_DNS"; then
    mostrar_porta53
    erro "A porta 53 em $IP_ESCUTA já está ocupada por outro serviço (ver acima). Desative-o e volte a correr o script."
fi
if ss -H -lntp 2>/dev/null | awk '{print $4}' | grep -Eq ':(80)$'; then
    ss -H -lntp | grep -q nginx || { ss -H -lntp | grep -E ':80 ' | sed 's/^/      /'; erro "A porta 80 está ocupada por outro servidor web (ver acima)."; }
fi
ok "Portas 53 e 80 disponíveis"

# ---------- pacotes ----------
passo "A instalar pacotes (pode demorar alguns minutos)"
if [ "$FAMILIA" = "rhel" ]; then
    instalar_pacotes epel-release
    if dnf -q module list php >/dev/null 2>&1; then
        dnf -y -q module reset php >/dev/null 2>&1
        dnf -y -q module enable php:8.2 >/dev/null 2>&1 || dnf -y -q module enable php:8.1 >/dev/null 2>&1
    fi
    instalar_pacotes nginx php-fpm php-cli php-pdo php-mbstring php-process curl cronie bind-utils iproute unzip tar \
        || erro "Falhou a instalação do nginx/PHP."
    instalar_pacotes certbot || aviso "certbot indisponível: os certificados Let's Encrypt não vão funcionar."
    systemctl enable --now certbot-renew.timer >/dev/null 2>&1
    instalar_pacotes php-pecl-zip || instalar_pacotes php-zip || aviso "Extensão PHP zip indisponível: as atualizações pelo backoffice não vão funcionar."
    systemctl enable --now crond >/dev/null 2>&1
else
    apt-get -q update >/dev/null 2>&1
    instalar_pacotes nginx php-fpm php-cli php-sqlite3 php-mbstring php-zip php-curl curl cron dnsutils iproute2 unzip tar \
        || erro "Falhou a instalação do nginx/PHP."
    instalar_pacotes certbot || aviso "certbot indisponível: os certificados Let's Encrypt não vão funcionar."
    systemctl enable --now cron >/dev/null 2>&1
fi
detetar_php
[ -n "$PHP_FPM" ] || erro "PHP-FPM não encontrado depois da instalação."
php -r 'exit(version_compare(PHP_VERSION, "8.0.0", ">=") ? 0 : 1);' || erro "É necessário PHP 8.0 ou superior (instalado: $(php -r 'echo PHP_VERSION;'))."
php -m | grep -qi '^pdo_sqlite$' || erro "O PHP não tem a extensão pdo_sqlite."
php -m | grep -qi '^posix$' || erro "O PHP não tem a extensão posix (necessária ao agente SSL)."
php -m | grep -qi '^openssl$' || erro "O PHP não tem a extensão openssl (necessária ao agente SSL)."
ok "nginx, PHP $(php -r 'echo PHP_VERSION;') (utilizador ${PHP_USER})"

# Não revelar a versão do PHP nas respostas (cabeçalho X-Powered-By) — v2.15
if [ "$FAMILIA" = "debian" ]; then
    PHP_INI_DNSBL="/etc/php/${PHP_VER}/fpm/conf.d/99-dnsbl.ini"
else
    PHP_INI_DNSBL="/etc/php.d/99-dnsbl.ini"
fi
if [ -d "$(dirname "$PHP_INI_DNSBL")" ]; then
    printf '; Gerado pelo instalador da DNSBL\nexpose_php = Off\n' > "$PHP_INI_DNSBL"
fi

passo "A compilar o rbldnsd (com as correções da DNSBL)"
# Correções incluídas no rbldnsd deste instalador:
#  1. consultas CAA: o original responde «não implementado», o que impede o
#     Let's Encrypt de emitir certificados para nomes da zona;
#  2. nomes intermédios (ex.: 127.dnsbl.3rhost.pt): o original responde «não existe»,
#     e os resolvers com minimização de consultas (Cloudflare, Google, unbound…)
#     concluem que nenhum IP abaixo existe — a lista deixava de funcionar através deles;
#  3. recarga: deteta também a troca do ficheiro (inode e nanossegundos), para não perder
#     duas gerações da zona no mesmo segundo com o mesmo tamanho;
#  4. se o ficheiro da zona não se conseguir abrir numa recarga, continua a servir os dados
#     anteriores em vez de responder SERVFAIL a toda a zona;
#  5. o tipo 256 (URI, RFC 7553) já não é recusado como ZXFR.
# Origem: github.com/spamhaus/rbldnsd (master 6a5daee, 20/01/2021) + instalador/rbldnsd/rbldnsd-dnsbl.patch.
if [ "$FAMILIA" = "rhel" ]; then
    instalar_pacotes gcc make zlib-devel tar || erro "Falhou a instalação do compilador."
else
    instalar_pacotes gcc make zlib1g-dev tar || erro "Falhou a instalação do compilador."
fi
TMPB="$(mktemp -d)"
sed -n '/^__RBLDNSD_INICIO__$/,/^__RBLDNSD_FIM__$/p' "$0" | sed '1d;$d' | base64 -d | tar -xz -C "$TMPB" \
    || erro "O código-fonte do rbldnsd incluído no instalador está danificado."
SRC="$(find "$TMPB" -maxdepth 1 -type d -name 'rbldnsd*' | head -n 1)"
( cd "$SRC" && ./configure >/dev/null 2>&1 && make >/dev/null 2>&1 ) || erro "A compilação do rbldnsd falhou (ver $SRC)."
# Só se reinicia o rbldnsd se o binário ou o serviço mudarem (cada reinício são ~3 s sem respostas)
RBL_MUDOU=0
cmp -s "$SRC/rbldnsd" /usr/local/sbin/rbldnsd-dnsbl || RBL_MUDOU=1
install -m 755 "$SRC/rbldnsd" /usr/local/sbin/rbldnsd-dnsbl
rm -rf "$TMPB"
RBLDNSD="/usr/local/sbin/rbldnsd-dnsbl"
if systemctl list-unit-files 2>/dev/null | grep -q '^rbldnsd\.service'; then
    systemctl disable --now rbldnsd >/dev/null 2>&1
fi
id rbldnsd >/dev/null 2>&1 || useradd -r -M -s /sbin/nologin rbldnsd 2>/dev/null || useradd -r -M -s /usr/sbin/nologin rbldnsd
ok "rbldnsd em $RBLDNSD"

# ---------- plataforma ----------
passo "A instalar a plataforma DNSBL"
mkdir -p "$DIR_SITE"
chown -h "$PHP_USER":"$PHP_USER" "$DIR_SITE"
# O código e data/ pertencem ao utilizador do PHP: tudo o que se escreve lá dentro é feito com esse
# utilizador, para que uma ligação simbólica posta lá nunca leve o root a escrever noutro sítio (v2.18).
como_php() { runuser -u "$PHP_USER" -- "$@"; }
TMPZ="$(mktemp)"; TMPD="$(mktemp -d)"
sed -n '/^__PACOTE_DNSBL__$/,$p' "$0" | tail -n +2 | base64 -d > "$TMPZ" 2>/dev/null
unzip -q -o "$TMPZ" -d "$TMPD" || erro "O pacote incluído no script está danificado."
versao_de() { grep -o "define('APP_VERSION', '[^']*')" "$1/app/bootstrap.php" 2>/dev/null | sed "s/.*, '\(.*\)')/\1/"; }
V_NOVA="$(versao_de "$TMPD")"
chown -R "$PHP_USER":"$PHP_USER" "$TMPD"; chmod 755 "$TMPD"
if [ ! -f "$DIR_SITE/index.php" ]; then
    como_php cp -a --remove-destination "$TMPD"/. "$DIR_SITE"/ || erro "Não foi possível copiar a plataforma para $DIR_SITE."
    ok "Plataforma v${V_NOVA} instalada em $DIR_SITE"
else
    V_ATUAL="$(versao_de "$DIR_SITE")"
    if php -r 'exit(version_compare($argv[1], $argv[2], ">") ? 0 : 1);' "$V_NOVA" "${V_ATUAL:-0}"; then
        # Cópia da versão atual (aparece em Atualizações → Cópias de segurança)
        COPIA="$(runuser -u "$PHP_USER" -- php -r 'require $argv[1] . "/app/bootstrap.php"; echo basename(upd_backup_code());' "$DIR_SITE" 2>/dev/null)"
        # Nunca substituir a configuração nem os dados
        rm -f "$TMPD/config/config.php"
        find "$TMPD/data" -mindepth 1 ! -name '.htaccess' ! -name 'acesso-teste.txt' -exec rm -rf {} + 2>/dev/null
        como_php cp -a --remove-destination "$TMPD"/. "$DIR_SITE"/ || erro "A cópia da plataforma nova falhou (disco cheio?). A cópia de segurança do código está em Atualizações: ${COPIA:-não criada}."
        [ "$(versao_de "$DIR_SITE")" = "$V_NOVA" ] || erro "A atualização do código ficou incompleta (a versão instalada não é a v${V_NOVA})."
        ok "Plataforma atualizada de v${V_ATUAL} para v${V_NOVA} (cópia: ${COPIA:-não criada}); dados e configuração mantidos"
    else
        ok "Plataforma v${V_ATUAL} já instalada — código e dados mantidos"
    fi
fi
rm -rf "$TMPZ" "$TMPD"
if [ ! -e "$DIR_SITE/config/config.php" ] && [ ! -L "$DIR_SITE/config/config.php" ]; then
    como_php cp "$DIR_SITE/config/config.exemplo.php" "$DIR_SITE/config/config.php"
    # O HTTPS é gerido pelo nginx (agente SSL), não pela aplicação
    como_php sed -i "s/'force_https'  => true,/'force_https'  => false,/" "$DIR_SITE/config/config.php"
fi
[ -L "$DIR_SITE/config/config.php" ] && aviso "config/config.php é uma ligação simbólica (não foi alterada): confirme se é intencional."
como_php mkdir -p "$DIR_SITE/data"
chown -R -h "$PHP_USER":"$PHP_USER" "$DIR_SITE"
# Base de dados e cópias só legíveis pelo utilizador do PHP (v2.19); o nginx nunca serve data/
como_php chmod 750 "$DIR_SITE/data"
como_php find "$DIR_SITE/data" -maxdepth 2 -type f \( -name '*.sqlite*' -o -name '*.zip' \) -exec chmod 640 {} +
# Pasta do DNS (v2.18): é do root; só a subpasta zona/ (onde a plataforma escreve a lista) é do
# utilizador do PHP. O endereço do site (geral.zone) e o registo de consultas ficam fora do alcance dele.
mkdir -p "$DIR_DNS"
chown -h root:root "$DIR_DNS"
chmod 755 "$DIR_DNS"
for f in geral.zone consultas.log dnsbl.zone zona; do
    # Restos de versões anteriores (a pasta era do utilizador do PHP): ligações simbólicas são apagadas,
    # nunca seguidas; o dnsbl.zone antigo passa para zona/
    [ -L "$DIR_DNS/$f" ] && rm -f "$DIR_DNS/$f"
done
mkdir -p "$DIR_DNS/zona"
chown -h "$PHP_USER":"$PHP_USER" "$DIR_DNS/zona"
chmod 755 "$DIR_DNS/zona"
if [ -f "$DIR_DNS/dnsbl.zone" ] && [ ! -e "$DIR_DNS/zona/dnsbl.zone" ]; then
    como_php cp "$DIR_DNS/dnsbl.zone" "$DIR_DNS/zona/dnsbl.zone" 2>/dev/null
fi
rm -f "$DIR_DNS/dnsbl.zone"

# Estado da instalação (lido pelo agente SSL e pelas reinstalações)
cat > "$ESTADO" << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh
DOMINIO="${DOMINIO}"
NS_NOME="${NS_NOME}"
IP_ESCUTA="${IP_ESCUTA}"
IP_PUBLICO="${IP_PUBLICO}"
ADMIN="${ADMIN}"
DIR_SITE="${DIR_SITE}"
PHP_USER="${PHP_USER}"
NGINX_CONF="${NGINX_CONF}"
PHP_SOCK="${PHP_SOCK}"
DNS_LIMITE="${DNS_LIMITE}"
EOF
chmod 600 "$ESTADO"

# Registo do endereço do site, servido pelo rbldnsd na mesma zona
cat > "$DIR_DNS/geral.zone" << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh — endereço do site de gestão
@ 300 A ${IP_PUBLICO}
EOF
chmod 644 "$DIR_DNS/geral.zone"

# ---------- configuração inicial da plataforma ----------
passo "A configurar a plataforma"
SAIDA="$(printf '%s' "$SENHA" | runuser -u "$PHP_USER" -- env \
    DNSBL_DOMINIO="$DOMINIO" DNSBL_NS="$NS_NOME" DNSBL_SOA="hostmaster.${PAI}" \
    DNSBL_FICHEIRO="${DIR_DNS}/zona/dnsbl.zone" DNSBL_CONSULTAS="${DIR_DNS}/consultas.log" \
    DNSBL_ADMIN="$ADMIN" DNSBL_PROTEGER="$IP_PUBLICO" DNSBL_SITE="$DIR_SITE" \
    php -r '
require getenv("DNSBL_SITE") . "/app/bootstrap.php";
$db = db();
// Geridos pelo instalador: nome da zona, ficheiro da zona e registo de consultas
$set = ["zone" => getenv("DNSBL_DOMINIO"), "zone_file" => getenv("DNSBL_FICHEIRO"), "consultas_log" => getenv("DNSBL_CONSULTAS")];
foreach ($set as $k => $v) { if (setting($k) !== $v) { setting_set($k, $v); } }
// Servidores de nomes e email do SOA (v2.18): uma reinstalação mantém os das Definições;
// o servidor de nomes do instalador só é acrescentado se ainda não estiver na lista
$novo = getenv("DNSBL_NS");
$ns = array_values(array_filter(array_map("trim", preg_split("/\\R/", setting("ns_hosts")))));
if (!in_array($novo, $ns, true)) { array_unshift($ns, $novo); setting_set("ns_hosts", implode("\n", $ns)); }
if (setting("soa_email") === "") { setting_set("soa_email", getenv("DNSBL_SOA")); }
$pass = stream_get_contents(STDIN);
$user = getenv("DNSBL_ADMIN");
if ($pass !== "-" && $pass !== "") {
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    $st->execute([$user]);
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    if ($id = $st->fetchColumn()) {
        // Termina também as sessões abertas deste utilizador (v2.17)
        $db->prepare("UPDATE users SET password_hash = ?, session_ver = session_ver + 1 WHERE id = ?")->execute([$hash, $id]);
        log_history("palavra_passe_alterada", $user, "Instalador do servidor; sessões abertas terminadas", "sistema");
    } else {
        $db->prepare("INSERT INTO users (username, password_hash, created_at) VALUES (?, ?, ?)")->execute([$user, $hash, now()]);
        log_history("utilizador_criado", $user, "Instalador do servidor", "sistema");
    }
} else {
    $st = $db->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
    $st->execute([$user]);
    if (!(int)$st->fetchColumn()) {
        echo "AVISO: o utilizador {$user} não existe e não foi criado (sem palavra-passe). Use os utilizadores existentes, ou volte a correr o instalador com uma palavra-passe.\n";
    }
}
@unlink(APP_ROOT . "/data/codigo-instalacao.txt");
// O próprio servidor nunca pode ser bloqueado
$r = ip_parse(getenv("DNSBL_PROTEGER"));
$st = $db->prepare("SELECT COUNT(*) FROM protected WHERE cidr = ?");
$st->execute([$r["cidr"]]);
if (!$st->fetchColumn()) {
    $db->prepare("INSERT INTO protected (cidr, ip_start, ip_end, description, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)")
       ->execute([$r["cidr"], $r["start"], $r["end"], "Servidor da DNSBL", now(), "sistema"]);
}
zone_mark_dirty();
$z = zone_write();
echo $z["ok"] ? "OK" : "ERRO: " . $z["error"];
' 2>&1)"
[ "${SAIDA##*$'\n'}" = "OK" ] || { echo "$SAIDA" | sed 's/^/      /'; erro "A configuração da plataforma falhou."; }
if echo "$SAIDA" | grep -q '^AVISO: '; then
    aviso "$(echo "$SAIDA" | grep '^AVISO: ' | sed 's/^AVISO: //')"
    ok "Zona $DOMINIO, servidor de nomes $NS_NOME"
else
    ok "Zona $DOMINIO, servidor de nomes $NS_NOME, administrador $ADMIN"
fi
ok "O IP $IP_PUBLICO ficou em Protegidos (nunca é bloqueado)"

# ---------- agente SSL ----------
passo "A instalar o agente SSL"
mkdir -p "$(dirname "$AGENTE")" "$DIR_ACME/.well-known/acme-challenge"
chmod 755 "$DIR_ACME"
cat > "$AGENTE" << 'AGENTE_EOF'
__AGENTE_SSL__
AGENTE_EOF
chown root:root "$AGENTE"
chmod 700 "$AGENTE"
PHP_BIN="$(command -v php)"
cat > /etc/systemd/system/dnsbl-ssl.path << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh — aciona o agente quando o backoffice faz um pedido
[Unit]
Description=DNSBL - pedidos SSL do backoffice

[Path]
PathExists=${DIR_SITE}/data/ssl/pedido.json
Unit=dnsbl-ssl.service

[Install]
WantedBy=multi-user.target
EOF
cat > /etc/systemd/system/dnsbl-ssl.service << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh
[Unit]
Description=DNSBL - agente SSL (processa um pedido do backoffice)

[Service]
Type=oneshot
TimeoutStartSec=15min
PrivateTmp=yes
ExecStart=${PHP_BIN} ${AGENTE}
EOF
cat > /etc/systemd/system/dnsbl-ssl-estado.service << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh
[Unit]
Description=DNSBL - atualiza o estado do certificado SSL

[Service]
Type=oneshot
TimeoutStartSec=2min
PrivateTmp=yes
ExecStart=${PHP_BIN} ${AGENTE} --estado
EOF
cat > /etc/systemd/system/dnsbl-ssl-estado.timer << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh
[Unit]
Description=DNSBL - estado do certificado SSL (periódico)

[Timer]
OnBootSec=2min
OnUnitActiveSec=6h

[Install]
WantedBy=timers.target
EOF
[ -L "$DIR_SITE/data/ssl" ] && rm -f "$DIR_SITE/data/ssl"
como_php mkdir -p "$DIR_SITE/data/ssl"
como_php chmod 750 "$DIR_SITE/data/ssl"
systemctl daemon-reload
systemctl enable --now dnsbl-ssl.path dnsbl-ssl-estado.timer >/dev/null 2>&1 || erro "Não foi possível ativar o agente SSL."
ok "Agente em $AGENTE, acionado pelos pedidos do backoffice"

# ---------- nginx ----------
passo "A configurar o nginx"
if [ "$FAMILIA" = "debian" ]; then
    # Servidor dedicado: o site de exemplo do nginx não é necessário
    # (a ligação em sites-enabled para o site da DNSBL é criada pelo agente)
    rm -f /etc/nginx/sites-enabled/default
fi
# Sem IPv6 no servidor/container, as linhas «listen [::]» impedem o nginx de arrancar
if ! nginx -t >/dev/null 2>&1 && nginx -t 2>&1 | grep -q 'Address family not supported'; then
    sed -i -E 's/^([[:space:]]*listen[[:space:]]+\[::\].*)$/# \1  # desativado: sem IPv6/' /etc/nginx/nginx.conf
    aviso "Sem IPv6: desativadas as linhas «listen [::]» do nginx.conf"
fi
systemctl enable "$PHP_FPM" >/dev/null 2>&1
systemctl restart "$PHP_FPM" >/dev/null 2>&1 || erro "O PHP-FPM não arrancou."
systemctl enable --now nginx >/dev/null 2>&1
# A configuração do site é gerada pelo agente (mantém o certificado, se já existir)
NGX_LOG="$(mktemp)"
"$PHP_BIN" "$AGENTE" --nginx >"$NGX_LOG" 2>&1 || { sed 's/^/      /' "$NGX_LOG"; rm -f "$NGX_LOG"; erro "Não foi possível configurar o nginx (ver acima)."; }
rm -f "$NGX_LOG"
systemctl restart nginx || erro "O nginx não arrancou."
ok "Site em http://${DOMINIO} (raiz ${DIR_SITE})"

if command -v getenforce >/dev/null 2>&1 && [ "$(getenforce)" = "Enforcing" ]; then
    instalar_pacotes policycoreutils-python-utils
    semanage fcontext -a -t httpd_sys_rw_content_t "${DIR_SITE}(/.*)?" 2>/dev/null || semanage fcontext -m -t httpd_sys_rw_content_t "${DIR_SITE}(/.*)?"
    semanage fcontext -a -t httpd_sys_rw_content_t "${DIR_DNS}(/.*)?" 2>/dev/null || semanage fcontext -m -t httpd_sys_rw_content_t "${DIR_DNS}(/.*)?"
    semanage fcontext -a -t httpd_sys_content_t "${DIR_ACME}(/.*)?" 2>/dev/null || true
    restorecon -R "$DIR_SITE" "$DIR_DNS" "$DIR_ACME"
    setsebool -P httpd_can_network_connect 1
    ok "SELinux: permissões de escrita e de rede para o PHP"
fi

# ---------- DNS ----------
passo "A configurar o servidor DNS"
UNIT_TMP="$(mktemp)"
PROT_HOME="ProtectHome=yes"
case "$DIR_DNS" in /home/*) PROT_HOME="" ;; esac
cat > "$UNIT_TMP" << EOF
# Gerado pelo instalador da DNSBL
[Unit]
Description=rbldnsd - DNSBL ${DOMINIO}
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=${RBLDNSD} -n -r ${DIR_DNS} -u rbldnsd -b ${IP_ESCUTA}/53 -c 60 -t 300 -l +consultas.log ${DOMINIO}:ip4set:zona/dnsbl.zone ${DOMINIO}:generic:geral.zone
Restart=on-failure
RestartSec=5
# Proteções (v2.19): o rbldnsd só precisa de ler a zona e escrever o registo de consultas
NoNewPrivileges=yes
ProtectSystem=strict
ReadWritePaths=${DIR_DNS}
PrivateTmp=yes
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
CapabilityBoundingSet=CAP_NET_BIND_SERVICE CAP_SYS_CHROOT CAP_SETUID CAP_SETGID
${PROT_HOME}

[Install]
WantedBy=multi-user.target
EOF
cmp -s "$UNIT_TMP" "$UNIT_DNS" || RBL_MUDOU=1
mv -f "$UNIT_TMP" "$UNIT_DNS"
chmod 644 "$UNIT_DNS"
# Registo de consultas (lido pelo backoffice para a página Utilização)
[ -L "$DIR_DNS/consultas.log" ] && rm -f "$DIR_DNS/consultas.log"
touch "$DIR_DNS/consultas.log"
chown -h rbldnsd: "$DIR_DNS/consultas.log"
chmod 644 "$DIR_DNS/consultas.log"
cat > /etc/logrotate.d/dnsbl << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh — o backoffice lê o registo de minuto a minuto
${DIR_DNS}/consultas.log {
    daily
    rotate 3
    compress
    missingok
    notifempty
    copytruncate
}
# Registo do agente SSL
/var/log/dnsbl-ssl.log {
    monthly
    rotate 12
    compress
    missingok
    notifempty
}
EOF
systemctl daemon-reload
systemctl enable "$SERVICO_DNS" >/dev/null 2>&1
if [ "$RBL_MUDOU" = "1" ] || ! systemctl is-active --quiet "$SERVICO_DNS"; then
    systemctl stop "$SERVICO_DNS" >/dev/null 2>&1
    sleep 1
    if porta53_ocupada; then
        mostrar_porta53
        erro "A porta 53 em $IP_ESCUTA foi ocupada por outro serviço (ver acima). Desative-o (systemctl disable --now NOME) e volte a correr o script."
    fi
    systemctl restart "$SERVICO_DNS"
    sleep 2
else
    ok "rbldnsd sem alterações: não foi reiniciado (sem corte no DNS)"
fi
systemctl is-active --quiet "$SERVICO_DNS" || { journalctl -u "$SERVICO_DNS" -n 15 --no-pager | sed 's/^/      /'; erro "O rbldnsd não arrancou."; }
ok "rbldnsd ativo em ${IP_ESCUTA}:53, com registo de consultas"

# ---------- cron ----------
cat > "$CRON" << EOF
# Gerado por instalar-dnsbl-v${VERSAO}.sh — tarefas automáticas da DNSBL
* * * * * ${PHP_USER} php ${DIR_SITE}/bin/dnsbl-cron.php >/dev/null 2>&1
EOF
chmod 644 "$CRON"
ok "Tarefas automáticas de minuto a minuto"

# ---------- firewall ----------
passo "Firewall local"
if systemctl is-active --quiet firewalld; then
    firewall-cmd -q --permanent --add-service=dns --add-service=http --add-service=https && firewall-cmd -q --reload
    ok "firewalld: portas 53, 80 e 443 abertas"
elif command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "Status: active"; then
    ufw allow 53 >/dev/null; ufw allow 80/tcp >/dev/null; ufw allow 443/tcp >/dev/null
    ok "ufw: portas 53, 80 e 443 abertas"
else
    ok "Sem firewall local ativa"
fi
aviso "Na firewall do Proxmox/datacenter (ou no NAT), abra 53 (UDP e TCP), 80 e 443 para este servidor."

# ---------- limite de pedidos DNS (v2.20) ----------
# O rbldnsd responde a qualquer pedido, sem limite: um atacante podia usá-lo para amplificar tráfego
# (pedido de ~50 bytes, resposta até ~360) com o IP da vítima falsificado. Uma tabela nftables própria
# (inet dnsbl_limite, não mexe nas outras regras) limita os pedidos por IP de origem na porta 53.
# Ficam de fora: redes locais e privadas, e os IPs de /etc/dnsbl/dns-confiaveis.txt e dos Protegidos (manuais).
passo "Limite de pedidos DNS (nftables)"
LIMITE="${DNS_LIMITE:-100}"
[[ "$LIMITE" =~ ^[0-9]{1,6}$ ]] && [ "$LIMITE" -ge 10 ] || { aviso "DNS_LIMITE inválido («${LIMITE}»): usado 100."; LIMITE=100; }
command -v nft >/dev/null 2>&1 || instalar_pacotes nftables
mkdir -p /etc/dnsbl
if [ ! -f /etc/dnsbl/dns-confiaveis.txt ]; then
    cat > /etc/dnsbl/dns-confiaveis.txt << EOF
# IPs ou redes (IPv4) que nunca são limitados ao consultar a DNSBL, um por linha.
# Ponha aqui os IPs dos nós ISPmanager (ou dos resolvers que eles usam). Depois de alterar:
#   systemctl restart dnsbl-limite-dns
EOF
fi
CONF_IPS="$( { grep -Ev '^[[:space:]]*(#|$)' /etc/dnsbl/dns-confiaveis.txt; \
    runuser -u "$PHP_USER" -- env DNSBL_SITE="$DIR_SITE" php -r 'require getenv("DNSBL_SITE") . "/app/bootstrap.php";
        foreach (db()->query("SELECT cidr FROM protected WHERE origem = '"'"'manual'"'"' AND (ip_end - ip_start) < 65536") as $r) { echo $r["cidr"], "\n"; }' 2>/dev/null; } \
    | tr -d ' \r' | grep -E '^([0-9]{1,3}\.){3}[0-9]{1,3}(/[0-9]{1,2})?$' | sort -u | paste -sd, -)"
cat > /etc/dnsbl/limite-dns.nft << EOF
# Gerado pelo instalador da DNSBL v${VERSAO} — não editar à mão (é reescrito em cada instalação)
table inet dnsbl_limite {}
delete table inet dnsbl_limite
table inet dnsbl_limite {
    set confiaveis4 {
        type ipv4_addr; flags interval; auto-merge
        elements = { 127.0.0.0/8, 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 100.64.0.0/10${CONF_IPS:+, ${CONF_IPS}} }
    }
    set pedidos4 { type ipv4_addr; size 65535; flags dynamic,timeout; timeout 1m; }
    set pedidos6 { type ipv6_addr; size 65535; flags dynamic,timeout; timeout 1m; }
    chain entrada {
        type filter hook input priority -10; policy accept;
        meta l4proto { udp, tcp } th dport 53 ip saddr @confiaveis4 accept
        meta l4proto { udp, tcp } th dport 53 ip6 saddr { ::1, fc00::/7, fe80::/10 } accept
        meta l4proto udp th dport 53 update @pedidos4 { ip saddr limit rate over ${LIMITE}/second burst $((LIMITE * 3)) packets } counter drop
        meta l4proto udp th dport 53 update @pedidos6 { ip6 saddr limit rate over ${LIMITE}/second burst $((LIMITE * 3)) packets } counter drop
    }
}
EOF
chmod 644 /etc/dnsbl/limite-dns.nft
cat > /etc/systemd/system/dnsbl-limite-dns.service << EOF
# Gerado pelo instalador da DNSBL
[Unit]
Description=DNSBL - limite de pedidos DNS por IP (nftables)
Before=${SERVICO_DNS}.service
After=network-pre.target

[Service]
Type=oneshot
RemainAfterExit=yes
ExecStart=$(command -v nft || echo /usr/sbin/nft) -f /etc/dnsbl/limite-dns.nft
ExecStop=$(command -v nft || echo /usr/sbin/nft) delete table inet dnsbl_limite

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
if nft -c -f /etc/dnsbl/limite-dns.nft >/dev/null 2>&1 && systemctl enable dnsbl-limite-dns.service >/dev/null 2>&1 && systemctl restart dnsbl-limite-dns.service >/dev/null 2>&1; then
    ok "Pedidos DNS limitados a ${LIMITE}/s por IP (rajadas até $((LIMITE * 3))); de fora: redes privadas e $(echo "${CONF_IPS:-}" | tr ',' '\n' | grep -c . ) IP(s) confiáveis"
    aviso "Acrescente os IPs dos nós ISPmanager em /etc/dnsbl/dns-confiaveis.txt (ou em Protegidos) e volte a correr o instalador."
else
    systemctl disable dnsbl-limite-dns.service >/dev/null 2>&1
    aviso "Não foi possível aplicar o limite com nftables (container sem permissão?). Alternativa: na firewall do Proxmox, limite o UDP 53 por IP de origem."
fi

# ---------- testes ----------
passo "Testes"
FALHOU=0
R="$(dig +short +time=2 +tries=1 @"$IP_ESCUTA" "2.0.0.127.${DOMINIO}" A 2>/dev/null)"
if [ "$R" = "127.0.0.2" ]; then ok "Lista: entrada de teste 2.0.0.127 → 127.0.0.2"; else aviso "Lista: resposta inesperada '${R}'"; FALHOU=1; fi
R="$(dig +short +time=2 +tries=1 @"$IP_ESCUTA" "1.0.0.127.${DOMINIO}" A 2>/dev/null)"
if [ -z "$R" ]; then ok "Lista: 1.0.0.127 não listado (correto)"; else aviso "Lista: 1.0.0.127 devia não estar listado"; FALHOU=1; fi
R="$(dig +short +time=2 +tries=1 @"$IP_ESCUTA" "${DOMINIO}" A 2>/dev/null)"
if [ "$R" = "$IP_PUBLICO" ]; then ok "Site: ${DOMINIO} → ${IP_PUBLICO}"; else aviso "Site: ${DOMINIO} responde '${R}'"; FALHOU=1; fi
# Com certificado (e HTTPS obrigatório), a porta 80 redireciona tudo: os testes usam HTTPS
if [ -f "/etc/letsencrypt/live/${DOMINIO}/fullchain.pem" ] || [ -f /etc/dnsbl/ssl/fullchain.pem ]; then
    URL_TESTE="https://${DOMINIO}"; CURL_OPC=(-sk --resolve "${DOMINIO}:443:127.0.0.1")
else
    URL_TESTE="http://${DOMINIO}"; CURL_OPC=(-s --resolve "${DOMINIO}:80:127.0.0.1")
fi
CODE="$(curl "${CURL_OPC[@]}" -o /dev/null -w '%{http_code}' "${URL_TESTE}/index.php?p=login")"
if [ "$CODE" = "200" ]; then ok "Site: página de entrada responde (HTTP 200)"; else aviso "Site: HTTP ${CODE} em ${URL_TESTE}"; FALHOU=1; fi
if [ -f "$DIR_SITE/data/ssl/estado.json" ]; then ok "Agente SSL: estado publicado para o backoffice"; else aviso "Agente SSL: estado não publicado"; FALHOU=1; fi
CODE="$(curl "${CURL_OPC[@]}" -o /dev/null -w '%{http_code}' "${URL_TESTE}/data/acesso-teste.txt")"
if [ "$CODE" = "200" ]; then aviso "Site: pasta data/ acessível (HTTP 200)!"; FALHOU=1; else ok "Site: pasta data/ protegida (HTTP ${CODE})"; fi

# ---------- resumo ----------
echo
echo "${C_T}Instalação concluída.${C_0}"
[ "$FALHOU" -eq 1 ] && echo "${C_AV}Alguns testes falharam — veja os avisos acima.${C_0}"
cat << EOF

Próximos passos:

 1. Na zona DNS de ${PAI} (ISPmanager), criar a delegação:

      ${DOMINIO%%.*}    IN NS  ${NS_NOME}.
      ${NS_NOME%%.*}   IN A   ${IP_PUBLICO}

    e APAGAR qualquer registo A ou CNAME que exista para ${DOMINIO}
    (a partir de agora é este servidor que responde por esse nome).

 2. Quando a delegação estiver ativa (pode demorar alguns minutos), no site:
    Sistema → Certificado SSL → Emitir certificado (ou instalar um certificado próprio).

 3. Abrir o site, entrar com o utilizador ${ADMIN}, e em Definições:
    preencher o contacto para pedidos de remoção e «Verificar agora» nos servidores DNS.
    Em Protegidos, acrescentar os IPs dos nós ISPmanager.

 4. Só no fim, em cada nó ISPmanager: Proteção anti-spam → DNSBL → ${DOMINIO}

Comandos úteis:
  systemctl status ${SERVICO_DNS} nginx ${PHP_FPM} dnsbl-ssl.path
  tail /var/log/dnsbl-ssl.log            registo do agente SSL
  bash $(basename "$0") --remover
EOF
exit 0

__RBLDNSD_INICIO__
__RBLDNSD_SRC__
__RBLDNSD_FIM__
__PACOTE_DNSBL__
