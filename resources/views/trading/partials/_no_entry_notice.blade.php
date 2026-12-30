{{-- p214 (D-140): por qué una cuenta del inversionista no está abriendo (App\Support\NoEntryNotice); nada si opera normal. --}}
@foreach ($noEntry ?? [] as [$label, $icon, $text])
<div role="status" class="rounded-lg border px-4 py-3 mb-4 text-xs" style="background:var(--color-surface); border-color:var(--color-neutral); color:var(--color-text-secondary); line-height:1.6;">
    <b class="font-medium" style="color:var(--color-text-primary);">{{ $icon }} {{ $label }} no está abriendo operaciones nuevas.</b> {{ $text }}
</div>
@endforeach
