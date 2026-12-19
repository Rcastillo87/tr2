{{-- p168 (D-101): ajustes de la tarjeta del resultado del backtest (bajo .bt-res-* / .bt-cmp para no tocar otras pantallas) --}}
<style>
    .bt-res-card { padding: 12px 16px 4px; border-bottom: 1px solid var(--color-border-soft); }
    .hb-grid.bt-res-grid, .bt-res-row .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr) minmax(0, 1.4fr) minmax(0, 1.3fr) minmax(0, 2fr); }
    .bt-res-row { border-left-color: var(--color-info); }
    .bt-cmp { display: grid; grid-template-columns: auto auto auto auto; gap: 1px 10px; font-size: 11px; }
    .bt-cmp span { font-family: ui-monospace, monospace; text-align: right; white-space: nowrap; }
    .bt-cmp span.l { font-family: inherit; text-align: left; color: var(--color-text-muted); }
    .bt-cmp span.h { font-family: inherit; font-size: 10px; color: var(--color-text-muted); }
    .sb-tag.bt-tight { border-color: #7C4A0E; color: #FBBF24; background: #2A1E0B; }   /* trailing de 1 % o menos */
    @media (max-width: 1100px) { .bt-res-row .hb-grid.acc-grid { grid-template-columns: minmax(0, 1.7fr) minmax(0, 1fr); }
                                 .bt-res-row .hb-grid.acc-grid > :nth-child(n+3) { grid-column: 1 / -1; } }
</style>
