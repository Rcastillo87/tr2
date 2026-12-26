{{-- p161 (D-96): ajustes de las tarjetas del Historial (param-search._cards) para Trading › Cuentas: cinco columnas,
     estado de cada moneda y estado del botón «Agregar» del modal. Todo bajo .acc-* para no tocar las otras pantallas. --}}
<style>
    .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr) minmax(0, 1.5fr) minmax(0, 1.3fr) minmax(0, 1.7fr); }
    .acc-coin { display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap; padding: 5px 8px; margin-bottom: 4px;
                border: 1px solid var(--color-border-soft); border-left-width: 3px; border-radius: 0 6px 6px 0; background: var(--color-surface-raised); font-size: 11px; }
    .acc-coin.active { border-left-color: var(--color-profit); }
    .acc-coin.paused { border-left-color: #F59E0B; }
    .acc-coin.retiring { border-left-color: var(--color-text-muted); opacity: .8; }
    .acc-coin-actions { display: flex; gap: 4px; }
    .acc-st { font-size: 10px; font-weight: 600; padding: 2px 7px; border-radius: 999px; white-space: nowrap; }
    .acc-st.active { background: #16331F; color: var(--color-profit); }
    .acc-st.paused { background: #33221B; color: #F59E0B; }
    .acc-st.retiring { background: var(--color-surface); color: var(--color-text-muted); }
    .acc-mini { font-size: 11px; padding: 3px 8px; border-radius: 6px; border: 1px solid var(--color-border-strong); background: transparent;
                color: var(--color-text-primary); min-height: 28px; white-space: nowrap; }
    .acc-mini.del { border-color: #7F1D1D; color: #F87171; }
    .acc-mini[disabled] { opacity: .4; cursor: not-allowed; }   /* p162: 🗑️ con operación abierta */
    .acc-mini.acc-risk.own { border-color: #1E3A5F; color: var(--color-info); }   /* p178: riesgo propio en Real */
    .acc-risk-bar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 12px; font-size: 11px;
                    color: var(--color-text-secondary); padding: 6px 10px; margin-bottom: 8px; border: 1px solid var(--color-border-soft); border-radius: 6px; }
    .acc-paused-note { margin-bottom: 10px; font-size: 11px; }
    .acc-note { font-size: 10px; padding: 4px 8px; border-radius: 6px; background: #2A2410; color: #F5C518; margin-bottom: 4px; }
    .sb-tag.acc-risk { border-color: #4A3D1A; color: #E8C77A; background: #2A2213; }
    .acc-add { width: 100%; font-size: 12px; font-weight: 500; padding: 8px 12px; border-radius: 8px; border: 0; background: var(--color-info); color: #fff; min-height: 36px; }
    .acc-add[disabled] { cursor: default; opacity: .8; }
    .acc-add.done { background: #16331F; color: var(--color-profit); border: 1px solid #1E4A2E; opacity: 1; }
    .acc-add-hint { text-align: right; margin-top: 4px; }
    .hb-row.acc-added { opacity: .55; }
    .acc-foot { border-color: var(--color-border-soft) !important; }   /* p206: el pie de SweetAlert trae una línea blanca */
    .acc-spin { display: inline-block; width: 12px; height: 12px; border: 2px solid rgba(255, 255, 255, .35); border-top-color: #fff; border-radius: 50%;
                vertical-align: -2px; margin-right: 6px; animation: acc-spin .8s linear infinite; }
    @keyframes acc-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .acc-spin { animation: none; } }
    /* pantallas angostas: monedas / botón a todo el ancho; en celular, también métricas y tramos */
    @media (max-width: 1100px) { .hb-grid.acc-grid > :last-child { grid-column: 1 / -1; } }
    @media (max-width: 640px) { .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); }
                              .hb-grid.acc-grid > :nth-child(3), .hb-grid.acc-grid > :nth-child(4) { grid-column: 1 / -1; } }
    /* p163 (D-98): filtros (lista de todas las cuentas y modal), acordeón de cada cuenta y ★ prioridad */
    .acc-flt { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; padding: 10px 12px; margin-bottom: 12px; background: var(--color-surface-raised);
               border: 1px solid var(--color-border-soft); border-radius: 8px; }
    .acc-flt label { display: flex; flex-direction: column; gap: 3px; font-size: 10px; color: var(--color-text-muted); flex: 0 1 160px; }
    .acc-flt select { background: var(--color-surface); color: var(--color-text-primary); border: 1px solid var(--color-border-strong); border-radius: 6px;
                      padding: 6px 8px; font-size: 12px; min-height: 34px; width: 100%; }
    .acc-flt-labs { display: flex; flex-wrap: wrap; gap: 4px; flex-basis: 100%; }
    .acc-flt-labs .hb-lab { min-height: 28px; cursor: pointer; }
    .acc-flt-labs-t { flex-basis: 100%; font-size: 11px; color: var(--color-text-muted); }   /* p187 (D-116) */
    .acc-flt-foot { flex-basis: 100%; font-size: 11px; color: var(--color-text-muted); }
    .acc-flt-foot b { color: var(--color-text-primary); font-weight: 500; }
    .acc-flt-clear { background: none; border: 0; color: var(--color-info); font-size: 11px; padding: 4px 0; min-height: 28px; }
    .acc-hide { display: none !important; }
    .acc-empty { text-align: center; padding: 14px; font-size: 12px; color: var(--color-text-muted); border: 1px dashed var(--color-border-strong); border-radius: 8px; margin-bottom: 8px; }
    .acc-t { background: none; border: 0; color: inherit; padding: 4px 0; min-height: 36px; text-align: left; }
    .acc-chev { display: inline-block; width: 14px; color: var(--color-text-muted); transition: transform .15s; }
    .acc-t[aria-expanded="true"] .acc-chev { transform: rotate(90deg); }
    .acc-sum { font-size: 11px; color: var(--color-text-muted); }
    .acc-sum b { color: var(--color-text-primary); font-weight: 500; }
    .acc-pref { font-size: 10px; padding: 1px 6px; border-radius: 999px; background: #3A2E12; color: #F5C451; border: 1px solid #5A4A1E; white-space: nowrap; }
    @media (max-width: 640px) { .acc-flt label { flex: 1 1 140px; } }
</style>
