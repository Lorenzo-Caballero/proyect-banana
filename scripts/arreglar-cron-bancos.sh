#!/usr/bin/env bash
# Instala el espejo de billeteras en los contenedores activos de cada tenant.
# Ejecutar en el VPS como root después de copiar este repo a /opt/goldpaw.
set -euo pipefail

BASE=/opt/goldpaw
SCRIPT="$BASE/colector/sync_bancos.py"
HELPER="$BASE/scripts/sync-bancos-tenant.sh"
LOCK=/tmp/gp_panel.lock

# Los contenedores son por tenant. No reutilizar una sesión ni una API key
# para escribir datos en el CRM de otro cliente.
declare -A TENANTS=( [nahuel]=altas-nahuel [oromaris]=altas-leandro )

for tenant in nahuel oromaris; do
  container="${TENANTS[$tenant]}"
  if ! docker ps --format '{{.Names}}' | grep -Fxq "$container"; then
    echo "ERROR: $container no está corriendo; no instalo el cron de $tenant." >&2
    exit 1
  fi
  docker exec "$container" mkdir -p /colector
  docker cp "$SCRIPT" "$container:/colector/sync_bancos.py" >/dev/null
  docker cp "$BASE/colector/panel_url.py" "$container:/colector/panel_url.py" >/dev/null

  # --ver autentica y lee el panel, pero no escribe en el CRM. La salida (que
  # contiene alias/CVU) queda en un temporal privado y se borra al terminar.
  out="$(mktemp /tmp/gp-bancos-ver.XXXXXX)"
  chmod 600 "$out"
  if ! flock -w 120 "$LOCK" docker exec "$container" python /colector/sync_bancos.py --ver >"$out" 2>&1; then
    rm -f "$out"
    echo "ERROR: la lectura de $tenant falló; cron sin cambios." >&2
    exit 1
  fi
  count="$(grep -Eo 'Leidos [0-9]+ datos bancarios del panel' "$out" | tail -1 || true)"
  rm -f "$out"
  if [[ "$count" != *"Leidos "* ]]; then
    echo "ERROR: $tenant no confirmó una lectura; cron sin cambios." >&2
    exit 1
  fi
  echo "$tenant: lectura de solo consulta OK ($count)"
done

chmod 700 "$HELPER"
backup="/root/crontab.bak.bancos.$(date +%Y%m%d%H%M%S)"
crontab -l >"$backup" 2>/dev/null || true
tmp="$(mktemp /tmp/gp-cron-bancos.XXXXXX)"
crontab -l 2>/dev/null | grep -vE 'sync_bancos\.py|sync-bancos-tenant\.sh' >"$tmp" || true
{
  echo '7 * * * * /opt/goldpaw/scripts/sync-bancos-tenant.sh nahuel'
  echo '17 * * * * /opt/goldpaw/scripts/sync-bancos-tenant.sh oromaris'
} >>"$tmp"
crontab "$tmp"
rm -f "$tmp"
echo "Crons instalados. Backup: $backup"
crontab -l | grep 'sync-bancos-tenant.sh'
