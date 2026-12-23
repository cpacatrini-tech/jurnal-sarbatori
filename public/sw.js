// Păstrează interfața pe telefon ca aplicația să se deschidă și fără internet.
// Datele (API) nu se pun în cache. Schimbă VERSIUNE la fiecare modificare a fișierelor de mai jos.
const VERSIUNE = 'sarbatori-v21';
const FISIERE = ['./', 'index.html', 'assets/app.css', 'assets/app.js', 'assets/theme.css', 'assets/theme.js', 'assets/icon-masa-192.png', 'manifest.webmanifest'];

self.addEventListener('install', (e) => {
  e.waitUntil(caches.open(VERSIUNE).then((c) => c.addAll(FISIERE)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (e) => {
  e.waitUntil(caches.keys()
    .then((keys) => Promise.all(keys.filter((k) => k !== VERSIUNE).map((k) => caches.delete(k))))
    .then(() => self.clients.claim()));
});

self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin) return;
  if (url.pathname.includes('/api/') || url.pathname.includes('/admin/')) return;
  // Întâi rețeaua (ca să vină versiunea nouă), cache-ul doar fără internet.
  e.respondWith(
    fetch(e.request)
      .then((res) => {
        const copy = res.clone();
        caches.open(VERSIUNE).then((c) => c.put(e.request, copy));
        return res;
      })
      .catch(() => caches.match(e.request).then((r) => r || caches.match('index.html'))),
  );
});

// Notificările push vin fără conținut: textul mementoului se ia din configurația aplicației.
self.addEventListener('push', (e) => {
  e.waitUntil((async () => {
    let title = 'Jurnalul de azi', body = 'Un minut pentru jurnalul de azi?';
    try {
      const r = await fetch('api/index.php?r=config', { cache: 'no-store' });
      const c = await r.json();
      if (c.reminder) {
        title = c.reminder.title || title; body = c.reminder.text || body;
        // Mai multe notificări pe zi: textul celei a cărei oră a trecut cel mai recent.
        const slots = (c.reminder.slots || []).filter((x) => x.text);
        if (slots.length) {
          const now = new Date(); const min = now.getHours() * 60 + now.getMinutes();
          const toMin = (t) => { const [h, m] = String(t || '0:0').split(':').map(Number); return h * 60 + (m || 0); };
          const past = slots.filter((x) => toMin(x.time) <= min + 5).sort((a, b) => toMin(a.time) - toMin(b.time));
          const sl = past.length ? past[past.length - 1] : slots[0];
          body = sl.text; if (sl.title) title = sl.title;
        }
      }
      if (c.app && c.app.badge && self.navigator.setAppBadge) self.navigator.setAppBadge().catch(() => {});
    } catch (err) { /* fără internet: textul de rezervă */ }
    await self.registration.showNotification(title, { body, icon: 'assets/icon-masa-192.png', badge: 'assets/icon-masa-192.png', tag: 'memento', renotify: false });
  })());
});

self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const w of wins) { if ('focus' in w) return w.focus(); }
    return self.clients.openWindow('./');
  })());
});
