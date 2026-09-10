// NextDo - Service Worker untuk Push Notifications
const CACHE_NAME = 'nextdo-v1';

// Install event
self.addEventListener('install', event => {
    self.skipWaiting();
});

// Activate event
self.addEventListener('activate', event => {
    event.waitUntil(self.clients.claim());
});

// Tangani push notification yang datang dari server
self.addEventListener('push', event => {
    if (!event.data) return;

    const data = event.data.json();
    const title = data.title || 'NextDo';
    const options = {
        body: data.body || 'Kamu punya pesan baru!',
        icon: data.icon || '/assets/images/nexticon.png',
        badge: data.badge || '/assets/images/nexticon.png',
        tag: data.tag || 'nextdo-msg',
        renotify: true,
        vibrate: [200, 100, 200],
        data: {
            url: data.url || '/pesan.php'
        }
    };

    event.waitUntil(
        self.registration.showNotification(title, options)
    );
});

// Klik notifikasi → buka tab pesan
self.addEventListener('notificationclick', event => {
    event.notification.close();
    const targetUrl = event.notification.data?.url || '/pesan.php';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(clients => {
            // Cari tab yang sudah terbuka
            for (const client of clients) {
                if (client.url.includes('pesan.php') && 'focus' in client) {
                    return client.focus();
                }
            }
            // Tidak ada → buka tab baru
            if (self.clients.openWindow) {
                return self.clients.openWindow(targetUrl);
            }
        })
    );
});

// Background sync: kirim pesan yang pending saat offline
self.addEventListener('sync', event => {
    if (event.tag === 'sync-messages') {
        console.log('[SW] Background sync triggered');
    }
});
