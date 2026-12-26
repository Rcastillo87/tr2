/**
 * p204 (D-132): aviso de carga y bloqueo de clics repetidos en enlaces y formularios, y consultas periódicas que se detienen
 * con la pestaña oculta.
 */
(() => {
    'use strict';
    const RELEASE_MS = 15000;   // si la página no llega a cambiar (descarga, red caída), se puede volver a hacer clic
    const css = document.createElement('style');
    css.textContent = `
        #ui-bar{position:fixed;top:0;left:0;height:3px;width:0;z-index:99999;pointer-events:none;background:var(--color-info,#4D8FE8);transition:width 8s cubic-bezier(.1,.7,.1,1)}
        .ui-busy{opacity:.75;cursor:progress}
        .ui-busy::after{content:"";display:inline-block;width:12px;height:12px;margin-left:8px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:ui-spin .7s linear infinite;vertical-align:-2px;flex:none}
        nav.fixed .ui-busy::after{margin-left:0}
        @keyframes ui-spin{to{transform:rotate(360deg)}}`;
    document.head.append(css);

    let busy = false, marked = null, timer = 0;

    function start(el) {
        busy = true;
        if (el) { marked = el; el.classList.add('ui-busy'); }
        if (!document.getElementById('ui-bar') && document.body) {
            const bar = document.createElement('div');
            bar.id = 'ui-bar';
            document.body.append(bar);
            bar.getBoundingClientRect();   // sin esto arranca ya en el ancho final
            bar.style.width = '85%';
        }
        clearTimeout(timer);
        timer = setTimeout(stop, RELEASE_MS);
    }
    function stop() {
        busy = false;
        clearTimeout(timer);
        marked?.classList.remove('ui-busy');
        marked = null;
        document.getElementById('ui-bar')?.remove();
    }

    // Enlaces que cambian de página. Al final de la propagación: si la pantalla ya atendió el clic, no se toca.
    document.addEventListener('click', e => {
        const a = e.target.closest?.('a[href]');
        if (!a || e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey
            || (a.target && a.target !== '_self') || a.hasAttribute('download') || !/^https?:$/.test(a.protocol)
            || a.origin !== location.origin
            || (a.hash && a.pathname === location.pathname && a.search === location.search)) return;
        if (busy) return e.preventDefault();
        start(a);
    });

    // Formularios: el segundo envío no sale. El botón no se deshabilita: su valor viaja con el formulario.
    document.addEventListener('submit', e => {
        const f = e.target, target = e.submitter?.getAttribute('formtarget') || f.target;
        if (e.defaultPrevented || (target && target !== '_self') || f.method === 'dialog') return;
        if (busy) return e.preventDefault();
        start(e.submitter);
    });

    // Cambios de página hechos por la pantalla (filtros, envíos tras confirmar): solo el aviso.
    window.addEventListener('beforeunload', () => { if (!busy) start(null); });
    // «Atrás» del navegador restaura la página como quedó: sin esto volvería bloqueada
    window.addEventListener('pageshow', e => { if (e.persisted) stop(); });

    /** Llama fn ya y cada ms, solo con la pestaña a la vista; al volver, enseguida si ya tocaba. */
    window.uiEvery = (fn, ms) => {
        let last = 0;
        const run = () => { last = Date.now(); fn(); };
        run();
        setInterval(() => { if (!document.hidden && Date.now() - last >= ms * 0.9) run(); }, ms);
        document.addEventListener('visibilitychange', () => { if (!document.hidden && Date.now() - last >= ms) run(); });
    };
})();
