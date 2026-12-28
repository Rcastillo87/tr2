{{-- p207: confirmación al encender o apagar el semáforo de Paper (en Real lo muestra el resumen del plan, p210); va dentro de un <script> --}}
// p186 (D-115): encender o apagar el semáforo pide confirmación; cambiar solo los números, no
function confirmSizeLight(e, f) {
    const cb = f.querySelector('input[type=checkbox][name=size_light_enabled]');
    if (!cb || f.dataset.ok === '1' || cb.checked === (cb.dataset.was === '1') || typeof Swal === 'undefined') {
        if (typeof showSaving === 'function') showSaving();
        return true;
    }
    e.preventDefault();
    Swal.fire({
        title: cb.checked ? '¿Encender el semáforo de tamaño?' : '¿Apagar el semáforo de tamaño?',
        html: cb.checked ? 'Desde la próxima orden, el riesgo sube o baja según cómo van las últimas operaciones.'
            : 'Desde la próxima orden, todas usan el riesgo normal.',
        icon: 'question', showCancelButton: true, confirmButtonText: cb.checked ? 'Sí, encender' : 'Sí, apagar',
        cancelButtonText: 'Cancelar', background: '#1f2937', color: '#f3f4f6',
    }).then(r => {
        if (!r.isConfirmed) return;
        f.dataset.ok = '1';
        if (typeof showSaving === 'function') showSaving();
        f.submit();
    });
    return false;
}
