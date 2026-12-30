{{-- p161 (D-96): ajustes de las tarjetas del Historial (param-search._cards) para Trading › Cuentas: cinco columnas,
     estado de cada moneda y ventana del plan de riesgo (p210). Todo bajo .acc-* para no tocar las otras pantallas. --}}
<style>
    .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.8fr) minmax(0, 1fr) minmax(0, 1.5fr) minmax(0, 1.3fr) minmax(0, 1.7fr); }
    /* p219 (D-143): tarjeta del inversionista: moneda y botones · cómo va en su cuenta · el pasado con su riesgo · mes a mes */
    .inv-grid { display: grid; grid-template-columns: minmax(208px, 1.3fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 1.4fr); gap: 14px 20px; padding: 12px 14px; font-size: 12px; align-items: start; }
    .inv-grid.inv-three { grid-template-columns: minmax(208px, 1fr) minmax(0, 1.2fr) minmax(0, 1.2fr); }
    .inv-grid .acc-coin { display: block; padding: 0; margin: 0 0 6px; border: 0; background: none; }
    .inv-grid .acc-coin-name { font-size: 12px; } .inv-grid .acc-coin-name > b { font-size: 14px; color: var(--color-text-primary); }
    .inv-grid .acc-coin-actions { margin-top: 6px; }
    .inv-t { display: flex; justify-content: space-between; gap: 8px; margin-bottom: 3px; font-size: 11px; color: var(--color-text-muted); }
    .inv-t b { font-weight: 400; color: var(--color-text-primary); }
    .inv-now { padding-left: 14px; border-left: 3px solid var(--color-info); color: var(--color-text-secondary); line-height: 1.6; }
    .inv-big { font-size: 17px; font-weight: 700; } .inv-grid .hb-kv { margin-top: 5px; }
    .inv-bars { display: block; width: 100%; height: 46px; } .inv-bars line { stroke: var(--color-border-strong); }
    .inv-ends { display: flex; justify-content: space-between; margin-bottom: 5px; font-size: 10px; color: var(--color-text-muted); }
    .inv-foot { flex: 1; font-size: 11px; color: var(--color-text-muted); }
    .inv-more { font-size: 11px; color: var(--color-text-secondary); } .inv-more summary { cursor: pointer; color: var(--color-info); } .inv-more[open] summary { margin-bottom: 2px; }
    .acc-coin { display: flex; align-items: center; justify-content: space-between; gap: 6px; flex-wrap: wrap; padding: 5px 8px; margin-bottom: 4px;
                border: 1px solid var(--color-border-soft); border-left-width: 3px; border-radius: 0 6px 6px 0; background: var(--color-surface-raised); font-size: 11px; }
    .acc-coin.active { border-left-color: var(--color-profit); }
    .acc-coin.paused { border-left-color: #F59E0B; }
    .acc-coin.retiring { border-left-color: var(--color-text-muted); opacity: .8; }
    .acc-coin-actions { display: flex; flex-wrap: wrap; gap: 4px; }   /* p219: el 🗑️ se salía de la tarjeta */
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
    .acc-add-hint { text-align: right; margin-top: 4px; }
    .acc-spin { display: inline-block; width: 12px; height: 12px; border: 2px solid rgba(255, 255, 255, .35); border-top-color: #fff; border-radius: 50%;
                vertical-align: -2px; margin-right: 6px; animation: acc-spin .8s linear infinite; }
    @keyframes acc-spin { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .acc-spin { animation: none; } }
    /* pantallas angostas: monedas / botón a todo el ancho; en celular, también métricas y tramos */
    @media (max-width: 1100px) { .hb-grid.acc-grid > :last-child { grid-column: 1 / -1; } }
    @media (max-width: 640px) { .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); }
                              .hb-grid.acc-grid > :nth-child(3), .hb-grid.acc-grid > :nth-child(4) { grid-column: 1 / -1; } }
    @media (max-width: 1100px) { .inv-grid, .inv-grid.inv-three { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); } }
    @media (max-width: 640px) { .inv-grid, .inv-grid.inv-three { grid-template-columns: minmax(0, 1fr); } }
    /* p163 (D-98): filtros (lista de todas las cuentas y ventana del plan), acordeón de cada cuenta y ★ prioridad */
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
    /* p210 (D-137): plan de riesgo: panel de la cuenta y ventana de cuatro pasos */
    .plan-box, .plan-win { background: var(--color-surface); border: 1px solid var(--color-border-soft); border-radius: 8px; }
    .plan-box { margin-bottom: 16px; font-size: 11px; color: var(--color-text-secondary); }
    .plan-box-h { padding: 8px 14px; font-weight: 600; border-bottom: 1px solid var(--color-border-soft); }
    .plan-acc { padding: 12px 14px; }
    .plan-acc + .plan-acc { border-top: 1px solid var(--color-border-soft); }
    .plan-acc-h { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; }
    .plan-acc-h > b { font-size: 12px; color: var(--color-text-primary); }
    .plan-acc-h > button { margin-left: auto; }
    .plan-chip { padding: 1px 8px; border-radius: 999px; border: 1px solid var(--color-border-strong); }
    .plan-edit, .plan-go, .plan-back { font-size: 12px; padding: 7px 16px; border-radius: 7px; min-height: 34px; }
    .plan-edit { border: 1px solid #1E3A5F; background: #13233D; color: var(--color-info); }
    .plan-go { border: 0; background: var(--color-info); color: #fff; font-weight: 600; }
    .plan-back { border: 1px solid var(--color-border-strong); background: transparent; color: var(--color-text-secondary); }
    .plan-go[disabled] { opacity: .6; }
    .plan-two { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); gap: 12px 24px; margin-top: 10px; }
    .plan-line { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 2px 12px; font-size: 12px; margin-bottom: 6px; color: var(--color-text-secondary); }
    .plan-line .font-mono { color: var(--color-text-primary); }
    .plan-line .big { font-size: 17px; }
    #planBody .pos { color: var(--color-profit); } #planBody .neg { color: var(--color-loss); }
    .plan-bar { position: relative; display: flex; gap: 2px; height: 14px; border-radius: 5px; overflow: hidden; background: var(--color-surface-raised); }
    .plan-bar i { flex: none; min-width: 2px; }
    .plan-bar u { position: absolute; top: 0; bottom: 0; width: 3px; background: #fff; }
    .plan-leg { display: flex; flex-wrap: wrap; gap: 3px 14px; margin-top: 7px; font-size: 11px; color: var(--color-text-secondary); }
    .plan-leg i { display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin-right: 5px; }
    .plan-leg b { color: var(--color-text-primary); font-weight: 500; }
    .plan-bar .c0, .plan-leg .c0 { background: #4C8DF0; } .plan-bar .c1, .plan-leg .c1 { background: #8B7CF6; } .plan-bar .c2, .plan-leg .c2 { background: #2FB8A6; }
    .plan-bar .c3, .plan-leg .c3 { background: #D98BD0; } .plan-bar .c4, .plan-leg .c4 { background: #E0A24A; } .plan-bar .c5, .plan-leg .c5 { background: #7FA7C9; } .plan-bar .c6, .plan-leg .c6 { background: #C96F5A; }
    .plan-note { margin-top: 8px; font-size: 11px; color: var(--color-neutral); }
    .plan-win { max-width: 1024px; margin: 24px auto; }
    .plan-win-h { display: flex; align-items: center; justify-content: space-between; padding: 12px 16px; border-bottom: 1px solid var(--color-border-soft); }
    .plan-win-h h3 { font-size: 14px; font-weight: 500; color: var(--color-text-secondary); }
    .plan-win-h button { width: 36px; height: 36px; font-size: 16px; color: var(--color-text-muted); }
    .plan-load { padding: 40px 0; text-align: center; font-size: 13px; color: var(--color-text-secondary); }
    .plan-steps { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 8px; margin-bottom: 14px; }
    .plan-steps button { display: flex; align-items: center; gap: 8px; min-height: 40px; padding: 6px 10px; border-radius: 8px; border: 1px solid var(--color-border-soft); font-size: 12px; text-align: left; color: var(--color-text-secondary); }
    .plan-steps b { flex: none; width: 20px; height: 20px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 11px; background: var(--color-surface-raised); color: var(--color-text-muted); }
    .plan-steps .done b { background: #16331F; color: var(--color-profit); }
    .plan-steps .on { border-color: var(--color-info); background: #13233D; color: var(--color-text-primary); } .plan-steps .on b { background: var(--color-info); color: #fff; }
    .plan-steps button[disabled] { cursor: default; }
    .plan-err { margin-bottom: 12px; padding: 9px 12px; border-radius: 7px; font-size: 12px; background: #3A1A1C; border: 1px solid #5A2226; color: var(--color-loss); }
    #planForm [hidden] { display: none; }
    #planForm h4 { font-size: 15px; color: var(--color-text-primary); }
    .plan-sub { margin: 3px 0 12px; font-size: 12px; color: var(--color-text-muted); }
    .plan-caps { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 12px; }
    .plan-caps > * { padding: 11px 12px; border-radius: 8px; border: 1px solid var(--color-border-strong); font-size: 12px; text-align: left; color: var(--color-text-secondary); }
    .plan-caps b { font-size: 19px; color: var(--color-text-primary); }
    .plan-caps .on { border-color: var(--color-info); background: #13233D; }
    .plan-card { padding: 11px 14px; margin-bottom: 12px; border: 1px solid var(--color-border-strong); border-radius: 8px; font-size: 12px; line-height: 1.65; color: var(--color-text-secondary); background: var(--color-surface); }
    .plan-card.bad { border-color: #5A2226; }
    .plan-card b { color: var(--color-text-primary); } .plan-card ul { padding-left: 16px; list-style: disc; }
    .plan-sticky { position: sticky; top: -16px; z-index: 5; }
    .plan-risk { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 14px; margin-bottom: 10px; }
    .plan-risk input[type=range] { flex: 1; min-width: 140px; accent-color: var(--color-info); }
    #planForm input.bad { border-color: var(--color-loss) !important; }
    .plan-q { margin: 8px 0; font-size: 13px; color: var(--color-text-primary); }
    .plan-opts { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; margin-bottom: 12px; }
    .plan-opts button { padding: 10px 14px; border-radius: 8px; border: 1px solid var(--color-border-strong); font-size: 12px; line-height: 1.6; text-align: left; color: var(--color-text-secondary); }
    .plan-opts button:hover { border-color: var(--color-info); background: #13233D; } .plan-opts b { color: var(--color-text-primary); }
    .plan-tabs { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
    .plan-tabs button { padding: 5px 12px; min-height: 32px; border-radius: 999px; border: 1px solid var(--color-border-strong); font-size: 12px; color: var(--color-text-secondary); }
    .plan-tabs .on { border-color: #1E3A5F; background: #13233D; color: var(--color-info); }
    .plan-st { margin-bottom: 6px; font-size: 12px; font-weight: 600; }
    .plan-acts { display: flex; flex-wrap: wrap; gap: 6px; } .plan-acts.end { justify-content: flex-end; margin-top: 6px; }
    .plan-acts input { width: 42px; padding: 1px 4px; border-radius: 4px; border: 1px solid var(--color-border-strong); background: var(--color-surface); color: var(--color-text-primary); }
    .acc-add.no { background: var(--color-surface-raised); color: var(--color-text-muted); }
    .hb-row.plan-on { outline: 1px solid #1E4A2E; }
    .plan-more { margin-bottom: 12px; font-size: 12px; color: var(--color-text-secondary); } .plan-more summary { cursor: pointer; min-height: 28px; }
    .plan-more label { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 8px; }
    .plan-t { width: 100%; font-size: 12px; color: var(--color-text-secondary); } .plan-t td, .plan-t th { padding: 7px 4px; text-align: left; font-weight: 400; }
    .plan-t th { font-size: 11px; color: var(--color-text-muted); } .plan-t tr + tr { border-top: 1px solid var(--color-border-soft); }
    .plan-t td + td { color: var(--color-text-primary); } #planBody .plan-t .same { color: var(--color-text-muted); }
    .plan-foot { display: flex; align-items: center; gap: 10px; margin-top: 14px; } .plan-foot span { flex: 1; font-size: 11px; color: var(--color-text-muted); }
    @media (max-width: 640px) { .plan-two { grid-template-columns: minmax(0, 1fr); } .plan-steps button { justify-content: center; } .plan-steps button:not(.on) span { display: none; }
                              .plan-steps { grid-template-columns: 2.2fr 1fr 1fr 1fr; } .plan-steps button:not(.on) { padding: 6px 4px; } #planOverlay { padding: 0 0 72px; } .plan-win { margin: 0; border-radius: 0; } .plan-sticky { top: 0; } }
</style>
