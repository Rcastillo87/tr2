{{-- p173 (D-104): abre la ventana «Configuración usada al abrir» (solo admin). Se incluye dentro de un <script>
     de paper-trading/index y de trading/index. Las rutas existen siempre; el botón ⚙ solo se dibuja con @can. --}}
const TRADE_CONFIG_URL = {
    paper: @json(route('paper-trading.trade-config', ['trade' => '__ID__'])),
    real: @json(route('trading.trade-config', ['trade' => '__ID__'])),
};
async function showTradeConfig(id, module) {
    const base = { background: '#11161F', color: '#E5E9F0' };
    try {
        const res = await fetch(TRADE_CONFIG_URL[module].replace('__ID__', encodeURIComponent(id)),
            { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!res.ok) throw new Error(res.status === 403 ? 'Solo administración' : 'HTTP ' + res.status);
        const data = await res.json();
        Swal.fire(Object.assign({}, base, {
            html: data.html, showConfirmButton: false, showCloseButton: true,
            width: 'min(820px, 95vw)', padding: '0.75rem',
            customClass: { popup: 'rounded-xl', htmlContainer: 'text-left' },
        }));
    } catch (e) {
        Swal.fire(Object.assign({}, base, { icon: 'error', title: 'No se pudo cargar', text: e.message }));
    }
}
