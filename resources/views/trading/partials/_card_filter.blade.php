{{-- p163 (D-98): datos de la tarjeta para los filtros de la página: moneda, temporalidad, etiquetas, orden, cuenta y, solo en administración, estrategia --}}
@isset($filter) data-f-coins="{{ json_encode(array_values($filter['coins'])) }}" data-f-iv="{{ $filter['iv'] }}"
     data-f-labels="{{ json_encode(array_values($filter['labels'])) }}" data-f-sort="{{ json_encode((object) ($filter['sort'] ?? [])) }}"@isset($filter['acc']) data-f-acc="{{ $filter['acc'] }}"@endisset
     @if(($filter['sid'] ?? null) !== null) data-f-sid="{{ $filter['sid'] }}"@endif @endisset
