// Păstrează interfața pe telefon ca aplicația să se deschidă și fără internet.
// Datele (API) nu se pun în cache. Schimbă VERSIUNE la fiecare modificare a fișierelor de mai jos.
const VERSIUNE = 'sarbatori-v2';
const FISIERE = ['./', 'index.html', 'assets/app.css', 'assets/app.js', 'assets/theme.css', 'assets/theme.js', 'assets/icon.svg', 'manifest.webmanifest'];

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
