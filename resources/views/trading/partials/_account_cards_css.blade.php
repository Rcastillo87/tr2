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
    .acc-paused-note { margin-bottom: 10px; font-size: 11px; }
    .acc-note { font-size: 10px; padding: 4px 8px; border-radius: 6px; background: #2A2410; color: #F5C518; margin-bottom: 4px; }
    .sb-tag.acc-risk { border-color: #4A3D1A; color: #E8C77A; background: #2A2213; }
    .acc-add { width: 100%; font-size: 12px; font-weight: 500; padding: 8px 12px; border-radius: 8px; border: 0; background: var(--color-info); color: #fff; min-height: 36px; }
    .acc-add[disabled] { cursor: default; opacity: .8; }
    .acc-add.done { background: #16331F; color: var(--color-profit); border: 1px solid #1E4A2E; opacity: 1; }
    .acc-add-hint { text-align: right; margin-top: 4px; }
    .hb-row.acc-added { opacity: .55; }
    .acc-spin { display: inline-block; width: 12px; height: 12px; border: 2px solid rgba(255, 255, 255, .35); border-top-color: #fff; border-radius: 50%;
                vertical-align: -2px; margin-right: 6px; animation: acc-spin .8s linear infinite; }
    @keyframes acc-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .acc-spin { animation: none; } }
    /* pantallas angostas: monedas / botón a todo el ancho; en celular, también métricas y tramos */
    @media (max-width: 1100px) { .hb-grid.acc-grid > :last-child { grid-column: 1 / -1; } }
    @media (max-width: 640px) { .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); }
                              .hb-grid.acc-grid > :nth-child(3), .hb-grid.acc-grid > :nth-child(4) { grid-column: 1 / -1; } }
</style>
