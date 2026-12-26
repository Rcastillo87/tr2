@extends('layouts.app')

@section('title', 'Data Collector')
@section('header', 'Data Collector')

@section('content')

    @if (session('status'))
        <div class="rounded-lg border p-3 mb-4 text-sm" style="background:#16331F; border-color:#1E4A2E; color:var(--color-profit);">
            {{ session('status') }}
        </div>
    @endif

    @if ($errors->any())
        <div class="rounded-lg border p-3 mb-4 text-sm" style="background:#3F1D1D; border-color:#7F2D2D; color:#FCA5A5;">
            @foreach ($errors->all() as $err)<div>{{ $err }}</div>@endforeach
        </div>
    @endif

    {{-- p204: la pantalla abre enseguida; los datos llegan después (collector.data) --}}
    <div id="dcBody" aria-live="polite">
        <p class="text-xs" style="color:var(--color-text-muted); padding:24px 4px;"><span class="ui-busy">Cargando las series</span></p>
    </div>

@endsection

@push('scripts')
<script>
const CSRF = '{{ csrf_token() }}';
const BASE = '{{ url("/") }}';
const COLORS = { ok:'#3DD68C', atrasado:'#F59E0B', detenido:'#F2545B', vacio:'#6B7280' };
const ICONS = { ok:'✓', atrasado:'⚠', detenido:'❄', vacio:'—' };
const DATA_URL = @json(route('collector.data', $filters));
const VALIDATE_URL = @json(route('collector.validate'));
const VALIDATION_STATUS_URL = @json(route('collector.validation-status'));
const RELOAD_STATUS_URL = @json(route('collector.reload-status'));

// p204: datos de la pantalla (salud, series y tabla)
async function loadBody() {
    const box = document.getElementById('dcBody');
    try {
        const r = await fetch(DATA_URL, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        if (!r.ok || r.redirected) throw new Error('Error ' + r.status);
        box.innerHTML = await r.text();
        if (document.getElementById('dcValidate')?.disabled) pollValidation(null);   // validación en curso
    } catch (e) {
        box.innerHTML = '<div class="rounded-lg border p-3 text-sm" style="background:#3F1D1D; border-color:#7F2D2D; color:#FCA5A5;">No se pudieron cargar las series. <button type="button" onclick="loadBody()" style="text-decoration:underline">Reintentar</button></div>';
    }
}
loadBody();

function filterState(state) {
    document.querySelectorAll('.filter-btn').forEach(b => {
        b.style.background = b.dataset.filter === state ? 'var(--color-surface-raised)' : 'transparent';
    });
    document.querySelectorAll('.chip').forEach(chip => {
        const show = state === 'all' || (state === 'distinto' ? chip.dataset.distinto === '1' : chip.dataset.estado === state);
        chip.style.display = show ? '' : 'none';
    });
    document.querySelectorAll('.group-row').forEach(row => {
        const visible = row.querySelectorAll('.chip:not([style*="display: none"])');
        row.style.display = visible.length > 0 ? '' : 'none';
    });
}

function openActions(symbol, interval, broker, desde, hasta, estado, active, lag, validacion) {
    const color = COLORS[estado] || '#6B7280';
    const icon = ICONS[estado] || '—';
    const estadoLabel = { ok:'Al día', atrasado:'Atrasado', detenido:'Detenido', vacio:'Vacío' }[estado] || estado;
    const toggleLabel = active ? '⏸ Desactivar recolección' : '▶ Activar recolección';
    const toggleColor = active ? '#F59E0B' : '#3DD68C';
    const toggleBg = active ? '#3F2D1D' : '#16331F';
    const toggleBorder = active ? '#7F5D2D' : '#1E4A2E';

    Swal.fire({
        title: `${symbol} / ${interval}`,
        html: `
            <div style="text-align:left; font-size:12px;">
                <div style="margin-bottom:12px; padding:10px; border-radius:6px; background:${color}10; border:1px solid ${color}44;">
                    <div style="color:${color}; font-weight:600; margin-bottom:4px;">${icon} ${estadoLabel} ${active ? '' : '· ⏸ pausado'}</div>
                    <div style="color:#9CA3AF; font-size:11px; line-height:1.6;">
                        Broker: <b style="color:#E5E9F0;">${broker}</b><br>
                        Atraso de la última vela: <b style="color:#E5E9F0;">${lag}</b><br>
                        Última validación: <b style="color:#E5E9F0;">${validacion}</b><br>
                        Desde: ${desde} · Hasta: ${hasta}
                    </div>
                </div>
                <div style="display:flex; flex-direction:column; gap:6px;">
                    <button onclick="toggleChip('${symbol}','${interval}','${broker}',${!active})" class="swal2-styled" style="background:${toggleBg}; color:${toggleColor}; border:1px solid ${toggleBorder}; margin:0; width:100%;">
                        ${toggleLabel}
                    </button>
                    <button onclick="doBackfill('${symbol}','${interval}','${broker}')" class="swal2-styled" style="background:#16331F; color:#3DD68C; border:1px solid #1E4A2E; margin:0;">
                        📥 Backfill (rango)
                    </button>
                    <button onclick="doInvalidate('${symbol}','${interval}','${broker}')" class="swal2-styled" style="background:#3F1D1D; color:#FCA5A5; border:1px solid #7F2D2D; margin:0;">
                        🗑 Invalidar rango
                    </button>
                    <button onclick="doReload('${symbol}','${interval}','${broker}')" class="swal2-styled" style="background:#3F1D1D; color:#FCA5A5; border:1px solid #7F2D2D; margin:0;">
                        🔄 Recargar completo
                    </button>
                </div>
            </div>
        `,
        showConfirmButton: false, showCloseButton: true,
        background: '#11161F', color: '#E5E9F0', width: 380,
    });
}

function toggleChip(symbol, interval, broker, newActive) {
    Swal.fire({title:'Aplicando...', didOpen:()=>Swal.showLoading(), allowOutsideClick:false, background:'#11161F', color:'#E5E9F0'});
    fetch(`${BASE}/collector/toggle-one`, {
        method:'POST',
        headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},
        body: JSON.stringify({broker, symbol, interval, active: newActive})
    }).then(res=>res.json()).then(d=>{
        if (d.ok) location.reload();
        else Swal.fire({title:'Error', text:d.error||'Error', icon:'error', background:'#11161F', color:'#E5E9F0'});
    }).catch(e => Swal.fire({title:'Error', text:e.message, icon:'error', background:'#11161F', color:'#E5E9F0'}));
}

function doBackfill(symbol, interval, broker) {
    Swal.fire({
        title: 'Backfill',
        html: `<div style="text-align:left; font-size:12px;">
            <p style="margin-bottom:8px; color:#9CA3AF;">${symbol} / ${interval} / ${broker}</p>
            <label style="display:block; margin-bottom:4px; font-size:11px;">Desde:</label>
            <input id="bf-start" type="date" class="swal2-input" style="width:100%; margin:0 0 8px 0; font-size:12px;" value="2024-06-01">
            <label style="display:block; margin-bottom:4px; font-size:11px;">Hasta (opcional):</label>
            <input id="bf-end" type="date" class="swal2-input" style="width:100%; margin:0; font-size:12px;">
        </div>`,
        showCancelButton: true, confirmButtonText: 'Descargar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0', width: 380,
        confirmButtonColor: '#3DD68C', cancelButtonColor: '#232B38',
        preConfirm: () => ({ symbol, interval, broker,
            start_date: document.getElementById('bf-start').value,
            end_date: document.getElementById('bf-end').value || null })
    }).then(r => {
        if (!r.isConfirmed) return;
        Swal.fire({title:'Descargando...', didOpen:()=>Swal.showLoading(), allowOutsideClick:false, background:'#11161F', color:'#E5E9F0'});
        fetch(`${BASE}/collector/backfill`, {
            method:'POST',
            headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},
            body: JSON.stringify(r.value)
        }).then(res=>res.json()).then(d=>{
            if(d.ok) Swal.fire({title:'✅ Backfill completo', html:`<b>${(d.velas_insertadas||0).toLocaleString()}</b> velas`, icon:'success', background:'#11161F', color:'#E5E9F0'}).then(()=>location.reload());
            else Swal.fire({title:'Error', text:d.error||d.detail||'Error', icon:'error', background:'#11161F', color:'#E5E9F0'});
        });
    });
}

function doInvalidate(symbol, interval, broker) {
    Swal.fire({
        title: '⚠️ Invalidar rango',
        html: `<div style="text-align:left; font-size:12px;">
            <p style="margin-bottom:8px; color:#FCA5A5;"><b>Vas a borrar:</b> ${symbol} / ${interval} / ${broker}</p>
            <label style="display:block; margin-bottom:4px; font-size:11px;">Desde (opcional):</label>
            <input id="inv-start" type="date" class="swal2-input" style="width:100%; margin:0 0 8px 0; font-size:12px;">
            <label style="display:block; margin-bottom:4px; font-size:11px;">Hasta (opcional):</label>
            <input id="inv-end" type="date" class="swal2-input" style="width:100%; margin:0 0 8px 0; font-size:12px;">
            <p style="margin-top:8px; margin-bottom:4px; font-size:11px;">Escribe <b style="color:#FCA5A5;">CONFIRMAR</b>:</p>
            <input id="inv-confirm" type="text" class="swal2-input" style="width:100%; margin:0; font-size:12px;">
        </div>`,
        showCancelButton: true, confirmButtonText: 'Borrar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0', width: 380,
        confirmButtonColor: '#F2545B', cancelButtonColor: '#232B38',
        preConfirm: () => {
            const c = document.getElementById('inv-confirm').value;
            if (c !== 'CONFIRMAR') { Swal.showValidationMessage('Escribe CONFIRMAR'); return false; }
            return {symbol, interval, broker,
                start_date: document.getElementById('inv-start').value || null,
                end_date: document.getElementById('inv-end').value || null, confirm: c};
        }
    }).then(r => {
        if (!r.isConfirmed) return;
        Swal.fire({title:'Borrando...', didOpen:()=>Swal.showLoading(), background:'#11161F', color:'#E5E9F0'});
        fetch(`${BASE}/collector/invalidate`, {
            method:'POST',
            headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},
            body: JSON.stringify(r.value)
        }).then(res=>res.json()).then(d=>{
            if(d.ok) Swal.fire({title:'✅ Borrado', html:`<b>${(d.velas_borradas||0).toLocaleString()}</b> velas`, icon:'success', background:'#11161F', color:'#E5E9F0'}).then(()=>location.reload());
            else Swal.fire({title:'Error', text:d.error||d.detail||'Error', icon:'error', background:'#11161F', color:'#E5E9F0'});
        });
    });
}

function doReload(symbol, interval, broker) {
    Swal.fire({
        title: '🔄 Recargar completo',
        html: `<div style="text-align:left; font-size:12px;">
            <p style="margin-bottom:8px;"><b>${symbol} / ${interval} / ${broker}</b></p>
            <p style="margin-bottom:8px;">Re-verificar todo el histórico contra Bybit y corregir diferencias.</p>
            <p style="margin-bottom:8px; color:#9CA3AF;">La serie no se borra; solo se eliminan velas que Bybit no tiene, y solo si la verificación termina completa.</p>
            <label style="display:block; margin-bottom:4px; font-size:11px;">Escribe <b style="color:#FCA5A5;">CONFIRMAR</b>:</label>
            <input id="rl-confirm" type="text" class="swal2-input" style="width:100%; margin:0; font-size:12px;">
        </div>`,
        showCancelButton: true, confirmButtonText: 'Re-verificar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0', width: 400,
        confirmButtonColor: '#F2545B', cancelButtonColor: '#232B38',
        preConfirm: () => {
            const c = document.getElementById('rl-confirm').value;
            if (c !== 'CONFIRMAR') { Swal.showValidationMessage('Escribe CONFIRMAR'); return false; }
            return {symbol, interval, broker, confirm: c};
        }
    }).then(r => {
        if (!r.isConfirmed) return;
        fetch(`${BASE}/collector/reload`, {
            method:'POST',
            headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},
            body: JSON.stringify(r.value)
        }).then(res=>res.json()).then(d=>{
            if (d.ok) return showReloadProgress(d);
            Swal.fire({title:'No se pudo iniciar', text:d.error||d.detail||d.message||'Error', icon:'error', background:'#11161F', color:'#E5E9F0'});
        });
    });
}

function reloadProgressHtml(d) {
    const p = d.progress || {};
    const n = v => (v||0).toLocaleString();
    return `<div style="font-size:12px;"><b>${d.symbol} / ${d.interval}</b><br>
        Ventana ${n(p.windows)} de ${n(p.total_windows)} · ${n(p.compared)} velas comparadas · ${n(p.repaired)} corregidas</div>`;
}

function showReloadProgress(d) {
    Swal.fire({title:'Re-verificando contra Bybit…', html: reloadProgressHtml(d), didOpen:()=>Swal.showLoading(),
               allowOutsideClick:false, showConfirmButton:false, background:'#11161F', color:'#E5E9F0'});
    pollReload();
}

function pollReload() {
    fetch(RELOAD_STATUS_URL, { headers:{'Accept':'application/json'} }).then(r => r.json()).then(d => {
        if (!d.ok) return setTimeout(pollReload, 10000);
        if (d.running) {
            const box = Swal.getHtmlContainer();
            if (box) box.innerHTML = reloadProgressHtml(d);
            return setTimeout(pollReload, 5000);
        }
        showReloadResult(d);
    }).catch(() => setTimeout(pollReload, 10000));
}

function showReloadResult(d) {
    const r = d.result, n = v => (v||0).toLocaleString();
    if (!r) {
        return Swal.fire({title:'Recarga no terminada', text: d.error || 'No hay resultado (el motor se reinició). No se eliminó nada.',
                          icon:'warning', background:'#11161F', color:'#E5E9F0'}).then(()=>location.reload());
    }
    const ok = r.complete && !r.stopped;
    let html = `<b>${r.symbol} / ${r.interval}</b><br>${n(r.compared)} velas comparadas · ${n(r.repaired)} corregidas · ${n(r.extra_deleted)} sobrantes eliminadas`;
    if (r.extra_kept) html += `<br><span style="color:#F59E0B;">${n(r.extra_kept)} sobrantes sin eliminar (no confirmadas por Bybit)</span>`;
    if (r.stopped) html += `<br><span style="color:#F59E0B;">Se detuvo: ${r.stopped}. Lo corregido hasta ese punto quedó guardado; no se eliminó nada.</span>`;
    Swal.fire({title: ok ? '✅ Re-verificación completa' : '⚠️ Re-verificación incompleta', html, icon: ok ? 'success' : 'warning',
               background:'#11161F', color:'#E5E9F0'}).then(()=>location.reload());
}

function validateNow() {
    const btn = document.getElementById('dcValidate');
    btn.disabled = true; btn.textContent = '⏳ Validando…';
    fetch(VALIDATE_URL, { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'} })
        .then(res => res.json()).then(d => {
            if (!d.ok) { btn.disabled = false; btn.textContent = '🔍 Validar ahora';
                return Swal.fire({title:'No se pudo validar', text:d.error||'Error', icon:'error', background:'#11161F', color:'#E5E9F0'}); }
            pollValidation(d.since);
        }).catch(e => { btn.disabled = false; btn.textContent = '🔍 Validar ahora'; });
}

function pollValidation(since) {
    fetch(VALIDATION_STATUS_URL, { headers:{'Accept':'application/json'} }).then(r => r.json()).then(d => {
        if (d.running) return setTimeout(() => pollValidation(since), 5000);
        location.reload();   // terminó: la página muestra el resultado nuevo
    }).catch(() => setTimeout(() => pollValidation(since), 10000));
}
// Si hay una recarga en curso (se abrió la página después de iniciarla), mostrar su avance
document.addEventListener('DOMContentLoaded', () => {
    fetch(RELOAD_STATUS_URL, { headers:{'Accept':'application/json'} }).then(r => r.json())
        .then(d => { if (d.ok && d.running) showReloadProgress(d); }).catch(() => {});
});

function openAddSymbol() {
    Swal.fire({
        title: 'Agregar símbolo',
        html: `<div style="text-align:left; font-size:12px;">
            <label style="display:block; margin-bottom:4px; font-size:11px;">Símbolo:</label>
            <input id="as-symbol" type="text" class="swal2-input" placeholder="MATICUSDT" style="width:100%; margin:0 0 8px 0; font-size:12px;">
            <label style="display:block; margin-bottom:4px; font-size:11px;">Broker:</label>
            <select id="as-broker" class="swal2-input" style="width:100%; margin:0 0 8px 0; font-size:12px;">
                <option value="bybit">Bybit</option>
            </select>
            <label style="display:block; margin-bottom:4px; font-size:11px;">Intervals (coma):</label>
            <input id="as-intervals" type="text" class="swal2-input" value="1,5,15,60,120,240" style="width:100%; margin:0; font-size:12px;">
        </div>`,
        showCancelButton: true, confirmButtonText: 'Agregar', cancelButtonText: 'Cancelar',
        background: '#11161F', color: '#E5E9F0', width: 380,
        confirmButtonColor: '#3DD68C', cancelButtonColor: '#232B38',
        preConfirm: () => {
            const sym = document.getElementById('as-symbol').value.trim().toUpperCase();
            const broker = document.getElementById('as-broker').value;
            const intervals = document.getElementById('as-intervals').value.split(',').map(s=>s.trim()).filter(s=>s);
            if (!sym || intervals.length===0) { Swal.showValidationMessage('Símbolo e intervals requeridos'); return false; }
            return {symbol: sym, broker, intervals, active: true};
        }
    }).then(r => {
        if (!r.isConfirmed) return;
        fetch(`${BASE}/collector/add-symbol`, {
            method:'POST',
            headers:{'Content-Type':'application/json','X-CSRF-TOKEN':CSRF,'Accept':'application/json'},
            body: JSON.stringify(r.value)
        }).then(res => res.json()).then(d => {
            if (d.inserted > 0) {
                Swal.fire({title:'✅ Agregado', html:`<b>${d.inserted}</b> intervalo(s)`, icon:'success', background:'#11161F', color:'#E5E9F0'}).then(()=>location.reload());
            } else {
                Swal.fire({title:'Sin cambios', text:'El símbolo ya existía', icon:'info', background:'#11161F', color:'#E5E9F0'});
            }
        });
    });
}
</script>
@endpush
