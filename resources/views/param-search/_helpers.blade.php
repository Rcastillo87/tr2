{{-- Utilidades JS compartidas del módulo "Buscar configuración" --}}
<script>
window.SB = window.SB || (function () {
    const LABEL = { '15': '15m', '60': '1h', '120': '2h', '240': '4h', 'D': '1D' };
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    // Mismos umbrales que App\Helpers\RatingHelper::getColor
    const starColor = r => r >= 4 ? '#F5C518' : (r >= 3 ? '#EF9F27' : (r >= 2 ? '#E8832A' : '#E24B4A'));
    const stars = r => { const n = Math.max(0, Math.min(5, Math.round(r))); return '★'.repeat(n) + '☆'.repeat(5 - n); };
    const num = (v, d = 2) => (v === null || v === undefined || isNaN(v)) ? '—' : Number(v).toFixed(d);
    const pct = (v, d = 1) => (v === null || v === undefined || isNaN(v)) ? '—' : (v > 0 ? '+' : '') + Number(v).toFixed(d) + '%';
    const cls = v => v > 0 ? 'sb-pos' : (v < 0 ? 'sb-neg' : '');
    const pfCls = v => v >= 1 ? 'sb-pos' : 'sb-neg';
    function cfgTags(c) {
        const t = [];
        if (c.sl_level_mode === 'atr' || (c.tp_level_mode && c.tp_level_mode !== 'fixed')) {   // D-45: SL/TP automáticos (azul)
            t.push([c.sl_level_mode === 'atr' ? 'SL ATR ×' + c.sl_atr_mult + ' (' + c.sl_min_pct + '–' + c.sl_max_pct + '%)' : 'SL ' + c.sl_pct + '%', c.sl_level_mode === 'atr' ? 2 : 0]);
            t.push([c.tp_level_mode === 'r' ? 'TP ' + c.tp_r_mult + ' × SL' : (c.tp_level_mode === 'atr' ? 'TP ATR ×' + c.tp_atr_mult : 'TP ' + c.tp_pct + '%'), c.tp_level_mode !== 'fixed' ? 2 : 0]);
            t.push([c.sl_level_mode === 'atr' ? (Number(c.be_r_mult) >= 20 ? 'Sin BE' : 'BE ' + c.be_r_mult + ' × SL') : (Number(c.be_pct) >= 99 ? 'Sin BE' : 'BE ' + c.be_pct + '%'), c.sl_level_mode === 'atr' ? 2 : 0]);
        } else {
            t.push(['SL ' + c.sl_pct + '%'], ['TP ' + c.tp_pct + '%']);
            t.push([Number(c.be_pct) >= 99 ? 'Sin BE' : 'BE ' + c.be_pct + '%']);
        }
        if (c.trailing_mode === 'fixed') t.push(['Trailing fijo ' + c.trailing_distance_pct + '% · act. ' + c.trailing_activation_buffer_pct + '%']);
        else if (c.trailing_mode === 'atr') t.push(['Trailing ATR ×' + c.trailing_atr_mult + ' · act. ' + c.trailing_activation_buffer_pct + '%']);
        else t.push(['Sin trailing']);
        if (Number(c.tp1_close_pct) > 0 && Number(c.tp1_close_pct) < 100) t.push(['Cierre en el TP ' + c.tp1_close_pct + '%'
            + (c.trailing_after_tp1 ? ' · trailing solo para el resto' : ''), 2]);   // D-73; p140: trailing solo para el resto
        if (c.regime_filter) {   // p140: ajustes del régimen (ADX, ambiguo, regímenes permitidos) si no son los de siempre
            const RG = { TRENDING: 'tendencia', RANGING: 'lateral', VOLATILE: 'volátil' };
            const d = [];
            if (Number(c.regime_adx_trending) !== 25) d.push('ADX ' + c.regime_adx_trending);
            if (String(c.regime_ambiguous_as).toUpperCase() === 'TRENDING') d.push('ambiguo = tendencia');
            if (Array.isArray(c.allowed_regimes)) d.push('solo ' + c.allowed_regimes.map(r => RG[r] || r).join(' + '));
            t.push(['Régimen' + (d.length ? ' · ' + d.join(' · ') : ''), 1]);
        }
        if (c.macro_trend_filter) t.push(['Macro H4', 1]);
        if (c.btc_trend_filter) t.push(['Tendencia BTC', 1]);
        if (c.volume_filter) t.push(['Volumen ' + c.volume_filter_period + ' ×' + c.volume_filter_mult, 1]);
        if (c.close_on_opposite) t.push(['Señal opuesta', 1]);
        t.push([Number(c.max_duration) > 0 ? 'Máx ' + c.max_duration + ' velas' + (c.max_duration_profit ? ' (cierra solo en ganancia)' : '') : 'Sin límite de duración']);
        return '<div class="sb-cfg">' + t.map(([s, y]) => '<span class="sb-tag' + (y === 2 ? ' b' : (y ? ' y' : '')) + '">' + esc(s) + '</span>').join('') + '</div>';
    }
    // p132: etapa de la búsqueda, zona de SL/TP (vecinos que ganan) y filtro que se probó
    function metaTags(r) {
        const m = r && r.meta; if (!m) return '';
        const t = [];
        if (m.zona) t.push('Zona SL/TP: ' + m.zona.ganan + ' de ' + m.zona.vecinos + ' vecinos ganan');
        // p150: de dónde salió (historial, sorteo o refinamiento) en vez de «filtro» / «etapa»
        const ORIGEN = { historial: 'Del historial', sorteo: 'Sorteo (configuración completa al azar)', refinamiento: 'Refinamiento (vecina de una de las mejores)' };
        if (ORIGEN[m.stage]) t.push(m.stage === 'historial' && m.filtro ? 'Del ' + String(m.filtro) : ORIGEN[m.stage]);
        else {
            if (m.filtro) t.push('Filtro probado: ' + String(m.filtro).replaceAll('_filter', '').replaceAll('+', ' + '));
            if (m.stage) t.push('Etapa ' + m.stage);
        }
        return t.length ? '<div class="sb-cfg">' + t.map(s => '<span class="sb-tag b">' + esc(s) + '</span>').join('') + '</div>' : '';
    }
    function ago(iso) {
        if (!iso) return '';
        const m = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
        if (m < 1) return 'ahora'; if (m < 60) return 'hace ' + m + ' min';
        const h = Math.round(m / 60); return h < 48 ? 'hace ' + h + ' h' : 'hace ' + Math.round(h / 24) + ' d';
    }
    async function api(url, opts = {}) {
        const r = await fetch(url, { headers: { 'Accept': 'application/json', 'Content-Type': 'application/json',
            'X-CSRF-TOKEN': '{{ csrf_token() }}', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', ...opts });
        let body = {}; try { body = await r.json(); } catch (e) { /* respuesta no JSON */ }
        if (!r.ok) throw new Error(body.error || body.message || ('Error ' + r.status));
        return body;
    }
    const SWAL = { background: '#1f2937', color: '#f3f4f6', confirmButtonColor: '#8B5CF6', cancelButtonColor: '#374151' };
    // p189 (D-116): puntaje con los órdenes marcados; la misma cuenta que App\Support\SearchLabels::scores: nota 0–100 por
    // puesto (la mejor 100, la peor 0; iguales, la misma; sin dato, 0) y promedio donde cada orden pesa 0,8 del anterior
    function scores(values, labels, decay = {{ \App\Support\SearchLabels::SCORE_DECAY }}) {
        const n = values.length, out = values.map(() => ({ score: 0, notes: {} }));
        let total = 0, w = 1;
        labels.forEach((k, i) => {
            if (i) w *= decay;
            total += w;
            const better = new Map();   // valor => cuántas lo superan
            values.map(v => v?.[k] ?? null).filter(v => v !== null).sort((a, b) => b - a).forEach((v, p) => { if (!better.has(v)) better.set(v, p); });
            values.forEach((row, j) => {
                const v = row?.[k] ?? null, note = v === null ? 0 : (n > 1 ? (n - 1 - better.get(v)) / (n - 1) * 100 : 100);
                out[j].notes[k] = note; out[j].score += note * w;
            });
        });
        out.forEach(o => { o.score = total ? Math.round(o.score / total * 1e6) / 1e6 : 0; });
        return out;
    }
    // p190 (D-116): la Prueba final cuenta siempre, de última (SearchLabels::withFinal) y se ve en su botón (sortButton)
    const withFinal = labs => !labs.length || labs.includes('robust') ? labs : [...labs, 'robust'];
    function sortButton(k, labs, defs) {
        const [icon, name, dir] = defs[k], all = withFinal(labs), pos = (all.length ? all : ['robust']).indexOf(k);
        const auto = k === 'robust' && !labs.includes(k);
        return (pos >= 0 ? '①②③④⑤⑥⑦'[pos] + ' ' : '') + `${icon} ${name} (${auto ? (labs.length ? 'siempre al final' : 'por defecto') : dir})`;
    }
    // «Puntaje 75 · 💰 75 · ⚡ 75»: con dos o más órdenes marcados (igual que SearchLabels::scoreText)
    const scoreText = (s, defs) => { const k = Object.keys(s?.notes || {});
        return k.length < 2 ? '' : 'Puntaje ' + Math.round(s.score) + ' · ' + k.map(x => defs[x][0] + ' ' + Math.round(s.notes[x])).join(' · '); };
    return { LABEL, esc, starColor, stars, num, pct, cls, pfCls, cfgTags, metaTags, ago, api, SWAL, scores, scoreText, withFinal, sortButton };
})();
</script>
