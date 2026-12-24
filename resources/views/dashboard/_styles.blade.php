<style>
.ov { font-size:12px; line-height:1.45; color:var(--color-text-secondary); }
.ov a { cursor:pointer; }
.ov-c { background:var(--color-surface); border:1px solid var(--color-border-soft); border-radius:9px; padding:12px 14px; min-width:0; }
.ov-g { display:grid; gap:10px; margin-bottom:10px; }
.ov-k { grid-template-columns:repeat(auto-fit,minmax(135px,1fr)); }
.ov-2 { grid-template-columns:repeat(auto-fit,minmax(min(100%,330px),1fr)); }
.ov h3 { font-size:12px; font-weight:500; color:var(--color-text-primary); margin:0 0 8px; display:flex; flex-wrap:wrap; justify-content:space-between; gap:2px 10px; }
.ov h3 span, .ov-m { color:var(--color-text-muted); font-weight:400; }
.ov-n { font-size:20px; font-weight:500; color:var(--color-text-primary); font-variant-numeric:tabular-nums; line-height:1.35; white-space:nowrap; }
.ov b { font-weight:500; color:var(--color-text-primary); font-variant-numeric:tabular-nums; }
.ov .p, .ov b.p { color:var(--color-profit); } .ov .l, .ov b.l { color:var(--color-loss); } .ov .w, .ov b.w { color:var(--color-neutral); }
.ov-r { display:flex; justify-content:space-between; gap:12px; padding:5px 0; border-top:1px solid var(--color-border-soft); }
.ov-r:first-of-type { border-top:0; }
.ov-r > :last-child:not(:first-child) { text-align:right; }
.ov-t { display:inline-block; padding:2px 10px; border:1px solid var(--color-border-strong); border-radius:999px; margin:0 5px 8px 0; }
.ov-b { height:5px; border-radius:3px; background:var(--color-border-strong); position:relative; margin:6px 0 3px; }
.ov-b i { position:absolute; top:-3px; width:3px; height:11px; border-radius:2px; margin-left:-1px; }
.ov-cal { display:grid; grid-template-columns:repeat(7,minmax(0,1fr)); gap:4px; text-align:center; font-size:11px; font-variant-numeric:tabular-nums; }
.ov-cal > div { border-radius:5px; padding:4px 0; background:var(--color-surface-raised); min-height:38px; }
.ov-cal > div.up { background:#16331F; color:var(--color-profit); } .ov-cal > div.dn { background:#3A1A1C; color:var(--color-loss); }
.ov-cal > div.now { outline:1px solid var(--color-info); }
.ov-x button { border:1px solid var(--color-border-strong); background:transparent; color:inherit; border-radius:5px; padding:1px 7px; font-size:11px; cursor:pointer; }
.ov-x button[aria-pressed=true] { border-color:var(--color-info); color:var(--color-text-primary); }
</style>
