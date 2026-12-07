#!/usr/bin/env bash
# =============================================================================
# sincronizar-zona.sh v2.9 — DNSBL
# Corre nos servidores rbldnsd. Descarrega a zona do backoffice e substitui
# o ficheiro (de forma atómica) só quando o conteúdo é diferente.
# O rbldnsd deteta a alteração e recarrega sozinho.
#
# Cron (root), de minuto a minuto:
#   * * * * * root /usr/local/sbin/sincronizar-zona.sh
# =============================================================================
set -u

# Endereço e token: copiar de Definições → Exportação da zona
URL="${DNSBL_URL:-https://dnsbl.exemplo.pt/exportar.php}"
TOKEN="${DNSBL_TOKEN:-COLAR_O_TOKEN}"
# Ficheiro lido pelo rbldnsd
DEST="${DNSBL_DEST:-/var/lib/rbldnsd/dnsbl.zone}"

DIR="$(dirname "$DEST")"
mkdir -p "$DIR"
TMP="$(mktemp "$DIR/.dnsbl.XXXXXX")" || exit 1
trap 'rm -f "$TMP"' EXIT

# O token vai num cabeçalho (não fica nos registos do servidor web).
# Descarrega sempre: a comparação é feita pelo conteúdo, não pela data,
# para nunca perder uma atualização feita no mesmo segundo.
if ! CODE="$(curl -sS --max-time 30 -H "X-DNSBL-Token: $TOKEN" -o "$TMP" -w '%{http_code}' "$URL")"; then
    logger -t dnsbl-sync "falha na ligação ao backoffice"
    exit 1
fi

if [ "$CODE" != "200" ]; then
    logger -t dnsbl-sync "resposta HTTP $CODE do backoffice"
    exit 1
fi

# Só aceita um ficheiro completo e válido
if ! grep -q '^\$TTL ' "$TMP" || ! tail -n 1 "$TMP" | grep -q '^# fim:'; then
    logger -t dnsbl-sync "ficheiro recebido incompleto ou inválido; zona mantida"
    exit 1
fi

# Sem alterações: nada a fazer
if [ -f "$DEST" ] && cmp -s "$TMP" "$DEST"; then
    exit 0
fi

chmod 644 "$TMP"
mv -f "$TMP" "$DEST"
trap - EXIT
logger -t dnsbl-sync "zona atualizada: $(tail -n 1 "$DEST" | sed 's/^# //')"
