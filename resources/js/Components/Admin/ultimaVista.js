/**
 * Where the team was on each WhatsApp page (open chat, tab, search), so coming back from another page
 * lands in the same place. Kept per browser tab, while it stays open.
 */
const CLAVE = 'wa-ultima-vista:';

export function recordarVista(pagina, url) {
    try {
        const [ruta, consulta = ''] = url.split('?');
        const params = new URLSearchParams(consulta);
        params.delete('m'); // a message found by a search: not worth jumping to it again
        params.delete('page');
        const resto = params.toString();
        sessionStorage.setItem(CLAVE + pagina, ruta + (resto ? `?${resto}` : ''));
    } catch {
        // Storage blocked: the links go to the page as usual.
    }
}

export function vistaRecordada(pagina, porDefecto) {
    try {
        const url = sessionStorage.getItem(CLAVE + pagina);
        return url && url.startsWith(porDefecto) ? url : porDefecto;
    } catch {
        return porDefecto;
    }
}
