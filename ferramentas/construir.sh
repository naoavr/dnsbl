#!/usr/bin/env bash
# =============================================================================
# ferramentas/construir.sh — constrói os ficheiros de uma versão da DNSBL
#
#   dist/dnsbl-vX.Y.zip   pacote da plataforma (atualizações pelo backoffice/GitHub)
#   install.sh            instalador do servidor, com a plataforma e o agente SSL incluídos
#
# A versão vem de plataforma/app/bootstrap.php (APP_VERSION).
# Uso: bash ferramentas/construir.sh
# =============================================================================
set -euo pipefail

RAIZ="$(cd "$(dirname "$0")/.." && pwd)"
cd "$RAIZ"

V="$(grep -o "define('APP_VERSION', '[^']*')" plataforma/app/bootstrap.php | sed "s/.*, '\(.*\)')/\1/")"
[ -n "$V" ] || { echo "APP_VERSION não encontrada em plataforma/app/bootstrap.php" >&2; exit 1; }

command -v zip >/dev/null || { echo "Falta o comando zip" >&2; exit 1; }
for f in $(find plataforma agente -name '*.php'); do
    php -l "$f" >/dev/null || { echo "Erro de sintaxe em $f" >&2; exit 1; }
done

mkdir -p dist
ZIP="$RAIZ/dist/dnsbl-v${V}.zip"
rm -f "$ZIP"
# Pacote sem pasta de topo; nunca inclui configuração local nem dados
( cd plataforma && zip -qr "$ZIP" . \
    -x 'config/config.php' 'data/*.sqlite*' 'data/zona/*' 'data/copias/*' 'data/atualizacoes/*' \
       'data/ssl/*' 'data/.*.lock' 'data/codigo-instalacao.txt' '*.tmp' )

# rbldnsd: código-fonte original + correção CAA, compilado no servidor pelo instalador
command -v patch >/dev/null || { echo "Falta o comando patch" >&2; exit 1; }
RB="$(mktemp -d)"
tar -xzf instalador/rbldnsd/rbldnsd-master.tar.gz -C "$RB"
RBSRC="$(find "$RB" -maxdepth 1 -type d -name 'rbldnsd*' | head -n 1)"
( cd "$RBSRC" && patch -s -p1 < "$RAIZ/instalador/rbldnsd/rbldnsd-dnsbl.patch" ) || { echo "A correção do rbldnsd não aplicou" >&2; exit 1; }
RBTGZ="$RB/rbldnsd-dnsbl.tar.gz"
tar -czf "$RBTGZ" -C "$RB" "$(basename "$RBSRC")"
base64 -w 76 "$RBTGZ" > "$RB/src.b64"

# Instalador: modelo + agente SSL + rbldnsd + plataforma (base64)
TMP="$(mktemp)"
awk -v f="$RAIZ/agente/ssl-agente.php" -v r="$RB/src.b64" '
    $0 == "__AGENTE_SSL__"  { while ((getline l < f) > 0) print l; next }
    $0 == "__RBLDNSD_SRC__" { while ((getline l < r) > 0) print l; next }
    { print }' instalador/instalar.base.sh > "$TMP"
rm -rf "$RB"
grep -q 'AGENTE_EOF' agente/ssl-agente.php && { echo "O agente não pode conter AGENTE_EOF" >&2; exit 1; }
base64 -w 76 "$ZIP" >> "$TMP"
bash -n "$TMP" || { echo "O instalador gerado tem erros de sintaxe" >&2; exit 1; }
mv "$TMP" install.sh
chmod 755 install.sh

echo "Versão ${V}:"
echo "  dist/dnsbl-v${V}.zip  ($(du -k "$ZIP" | cut -f1) KB)"
echo "  install.sh            ($(du -k install.sh | cut -f1) KB)"
