{{-- Tarjetas de dos líneas (p155, D-91): arriba los números, abajo la configuración y las etiquetas.
     Las comparten el Historial de backtests y, desde p159, «Resultados de búsqueda» (un solo diseño, un solo lugar). --}}
<style>
    button, a[href] { cursor: pointer; }
    .hb-row { background: var(--color-surface); border: 1px solid var(--color-border-soft); border-left-width: 3px; border-radius: 0 10px 10px 0;
              margin-bottom: 8px; overflow: hidden; scroll-margin-top: 80px; }
    .hb-row:target { border-color: var(--color-info) !important; box-shadow: 0 0 0 3px rgba(77, 143, 232, .18); }
    .hb-row.fresh { border-left-color: var(--color-profit); } .hb-row.aging { border-left-color: #F59E0B; } .hb-row.stale { border-left-color: var(--color-loss); }
    .hb-grid { display: grid; grid-template-columns: minmax(0, 2.1fr) minmax(0, 1fr) minmax(0, 1.6fr) minmax(0, 1.3fr) minmax(0, 1.4fr) minmax(0, 1.2fr);
               gap: 12px; padding: 10px 14px; align-items: start; }
    .hb-head { padding: 0 14px 6px 17px; font-size: 11px; color: var(--color-text-muted); }
    .hb-bot { display: flex; flex-wrap: wrap; gap: 4px 6px; align-items: center; padding: 7px 14px; background: var(--color-base);
              border-top: 1px solid var(--color-border-soft); }
    .hb-kv { display: grid; grid-template-columns: auto auto; gap: 1px 10px; font-size: 11px; }
    .hb-kv span:nth-child(odd) { color: var(--color-text-muted); } .hb-kv span:nth-child(even) { text-align: right; font-family: ui-monospace, monospace; }
    .hb-bar { display: grid; grid-template-columns: 64px 1fr 52px; align-items: center; gap: 6px; font-size: 11px; }
    .hb-bar i { display: block; height: 6px; border-radius: 3px; min-width: 2px; }
    .hb-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 4px; }
    .hb-lab { font-size: 11px; border: 1px solid var(--color-border-strong); border-radius: 999px; padding: 2px 8px; color: var(--color-text-secondary);
              background: var(--color-surface); white-space: nowrap; text-decoration: none; }
    .hb-lab.on { border-color: var(--color-info); background: rgba(77, 143, 232, .15); color: #BFD6F6; }
    .hb-lab.warn { color: #F87171; border-color: #7F1D1D; }
    .hb-btn { font-size: 11px; padding: 4px 9px; border-radius: 6px; border: 1px solid; white-space: nowrap; display: inline-block; }
    /* p159: tarjeta elegida (la bandera de color de la izquierda se conserva) y casilla junto al nombre */
    .hb-row.sel { border-top-color: #8B5CF6; border-right-color: #8B5CF6; border-bottom-color: #8B5CF6; background: #141626; }
    .hb-pick { display: flex; gap: 8px; align-items: flex-start; cursor: pointer; }
    .hb-pick input { margin-top: 2px; flex: none; }
    /* p158 (D-94): color del Edge por operación (alto ≥ 0,70 · medio 0,30–0,69 · bajo < 0,30) */
    .hb-edge.high { color: var(--color-profit); } .hb-edge.mid { color: #F59E0B; } .hb-edge.low { color: var(--color-loss); }
    .hb-edge-note { color: var(--color-text-secondary); font-size: 10px; font-weight: 400; }   /* p180 (D-111): Edge por 1 % de riesgo */
    @media (max-width: 1100px) { .hb-grid { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } .hb-head { display: none !important; } }
</style>
