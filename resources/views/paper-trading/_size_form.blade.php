{{-- p207 (D-135): riesgo de Paper y su semáforo, con los mismos campos de Real (partials._size_light_fields). Solo administración. --}}
@if ($size)
@php $inputStyle = 'padding:5px 8px; border-radius:6px; border:1px solid var(--color-border-strong); background:var(--color-surface-raised); color:var(--color-text-primary); font-size:12px;'; @endphp
<form id="paperSizeForm" method="POST" action="{{ route('paper-control.size') }}" onsubmit="return confirmSizeLight(event, this)"
      style="display:{{ $errors->any() ? 'flex' : 'none' }}; flex-wrap:wrap; gap:10px 14px; align-items:flex-end; padding:12px 14px; margin-bottom:12px; border-radius:8px; border:1px solid var(--color-border-soft); background:var(--color-surface);">
    @csrf @method('PATCH')
    <label style="display:flex; flex-direction:column; gap:3px; font-size:10px; color:var(--color-text-muted);">
        Riesgo por operación de Paper ({{ str_replace('.', ',', \App\Support\RealRisk::MIN) }}–{{ \App\Support\RealRisk::MAX + 0 }} %)
        <span><input type="number" name="risk_pct" value="{{ $size['risk'] + 0 }}" min="{{ \App\Support\RealRisk::MIN }}" max="{{ \App\Support\RealRisk::MAX }}" step="0.01" required class="font-mono" style="width:80px; {{ $inputStyle }}"> % · para todas las configuraciones</span>
    </label>
    @include('partials._size_light_fields', ['lc' => $size['cfg'], 'who' => 'Paper', 'inputStyle' => $inputStyle, 'base' => $size['risk'],
        'autoText' => \App\Services\PaperSize::autoText($size['pace']), 'window' => $size['window']])
    <button type="submit" style="font-size:11px; font-weight:600; padding:6px 14px; border-radius:6px; border:none; background:var(--color-info); color:#fff;">Guardar</button>
    <button type="button" onclick="togglePaperSize()" style="font-size:11px; padding:6px 12px; border-radius:6px; border:1px solid var(--color-border-strong); background:transparent; color:var(--color-text-secondary);">Cancelar</button>
    <div style="flex-basis:100%; font-size:10px; color:var(--color-text-muted);">Vale para las operaciones nuevas de Paper; las abiertas no cambian. Backtests y Real siguen igual.</div>
</form>
<script>
@include('partials._size_light_js')
function togglePaperSize() {
    const f = document.getElementById('paperSizeForm');
    f.style.display = f.style.display === 'none' ? 'flex' : 'none';
}
</script>
@endif
