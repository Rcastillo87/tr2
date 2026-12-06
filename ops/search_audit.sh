#!/bin/bash
# p151 (D-87): auditoría de cobertura de la búsqueda (solo lectura: no escribe en la base). Compara la búsqueda de la
# pantalla con una completa de ≈ 9.300 configuraciones (+ filtros y cierre parcial de las 50 mejores) en UNA estrategia,
# moneda y temporalidad. Prioridad mínima. Informe en pantalla y JSON en /root/search_audits/.
# Uso (como root, mejor dentro de tmux):  bash ops/search_audit.sh "Reversión a la Media" 1000PEPEUSDT 240
set -euo pipefail
[ $# -eq 3 ] || { echo 'uso: bash ops/search_audit.sh "Reversión a la Media" 1000PEPEUSDT 240'; exit 2; }
R=$(cd "$(dirname "$0")/.." && pwd)
OUT=/root/search_audits
mkdir -p "$OUT"
F="$OUT/$(date +%Y%m%d-%H%M)-$(printf '%s-%s' "$2" "$3" | tr -c 'A-Za-z0-9-' '_').json"
cd "$R/python-engine"
nice -n 19 ionice -c3 venv/bin/python cli/search_audit.py --strategy "$1" --symbol "$2" --interval "$3" --json "$F"
