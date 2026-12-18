/*
 * Service worker of the admin app: shows the team's notifications (a chat that needs a person,
 * a payment receipt) and opens the right page when one is tapped. It caches nothing, so the
 * store and the panel always load fresh from the server.
 */

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    let aviso = {};
    try {
        aviso = event.data ? event.data.json() : {};
    } catch {
        aviso = { texto: event.data ? event.data.text() : '' };
    }

    event.waitUntil(
        self.registration.showNotification(aviso.titulo || 'Qué elegancia', {
            body: aviso.texto || '',
            icon: '/images/icono-192.png',
            badge: '/images/icono-96.png',
            tag: aviso.etiqueta || undefined,
            renotify: Boolean(aviso.etiqueta),
            data: { url: aviso.url || '/admin/whatsapp' },
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = new URL(event.notification.data?.url || '/admin/whatsapp', self.location.origin).href;

    event.waitUntil(
        (async () => {
            const ventanas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
            // Prefer a window already in the panel: it goes to the chat or order.
            const ventana = ventanas.find((v) => new URL(v.url).pathname.startsWith('/admin')) || ventanas[0];
            if (ventana) {
                await ventana.focus();
                return ventana.navigate ? ventana.navigate(url) : self.clients.openWindow(url);
            }
            return self.clients.openWindow(url);
        })(),
    );
});
