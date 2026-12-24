{{-- p198 (D-124): nota de ayuda plegable. Parámetros: $title y $items (HTML escrito en la vista, nunca datos). --}}
<details class="mb-4" style="border-left:3px solid var(--color-info); background:var(--color-surface); padding:8px 12px; font-size:12px; line-height:1.55; color:var(--color-text-secondary);">
    <summary style="cursor:pointer; color:var(--color-info);">{{ $title }}</summary>
    <ul style="margin:5px 0 0; padding-left:18px; list-style:disc;">
        @foreach ($items as $item)
            <li>{!! $item !!}</li>
        @endforeach
    </ul>
</details>
