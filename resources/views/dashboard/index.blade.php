@extends('layouts.app')

@section('title', 'Vista general')
@section('header', 'Vista general')

{{-- p199 (D-126): una versión por perfil. $o viene de App\Services\Overview, que ya recorta por rol: aquí no se decide quién ve qué. --}}
@section('content')
@php $S = \App\Support\OverviewStats::class; @endphp
@include('dashboard._styles')
<div class="ov">
    @if (count($o['accounts'] ?? []) > 1)
        <form method="GET" action="{{ route('dashboard') }}" style="margin-bottom:10px;">
            <label>Cuenta
                <select name="account" onchange="this.form.submit()" style="margin-left:6px; padding:5px 10px; border-radius:7px; background:var(--color-surface-raised); border:1px solid var(--color-border-strong); color:var(--color-text-primary);">
                    @foreach ($o['accounts'] as $a)
                        <option value="{{ $a['id'] }}" @selected($a['id'] === $o['account_id'])>{{ $a['label'] }}</option>
                    @endforeach
                </select>
            </label>
        </form>
    @endif
    @include('dashboard._' . $o['role'])
</div>
{{-- Data Collector: el detalle (estado, validación, historial) vive en /collector --}}
@can('manageUsers')
    <div class="rounded-lg border p-4" style="background:var(--color-surface); border-color:var(--color-border-soft);">
        <h3 class="text-xs font-medium mb-2" style="color:var(--color-text-secondary);">Data collector</h3>
        <a href="{{ route('collector.unified') }}" class="text-xs" style="color:var(--color-info);">Ver estado de los datos y configurar →</a>
    </div>
@endcan
@endsection

@push('scripts')
<script>
@include('dashboard._js')
</script>
@endpush
