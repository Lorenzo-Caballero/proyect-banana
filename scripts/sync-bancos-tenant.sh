#!/usr/bin/env bash
# Corre una lectura de billetera en la sesión y API propios de un tenant.
set -euo pipefail

mode="${1:-}"
tenant="${2:-$mode}"
if [[ "$mode" != "--locked" ]]; then
  exec flock -w 120 /tmp/gp_panel.lock "$0" --locked "$tenant"
fi

case "$tenant" in
  nahuel)  container=altas-nahuel; log=/var/log/goldpaw-bancos-nahuel.log ;;
  oromaris) container=altas-leandro; log=/var/log/goldpaw-bancos-oromaris.log ;;
  *) echo "Tenant sin asignación de lector: $tenant" >&2; exit 2 ;;
esac

umask 077
exec >>"$log" 2>&1
echo "$(date -Is) tenant=$tenant inicio"
if ! docker ps --format '{{.Names}}' | grep -Fxq "$container"; then
  echo "$(date -Is) ERROR contenedor_no_activo"
  exit 1
fi

# Los contenedores pueden recrearse: copiar los dos archivos necesarios cada
# vez evita depender de una capa writable que Docker podría descartar.
docker exec "$container" mkdir -p /colector
docker cp /opt/goldpaw/colector/sync_bancos.py "$container:/colector/sync_bancos.py" >/dev/null
docker cp /opt/goldpaw/colector/panel_url.py "$container:/colector/panel_url.py" >/dev/null
docker exec "$container" python /colector/sync_bancos.py
