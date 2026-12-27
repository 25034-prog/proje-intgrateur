/* SupNum GPIS — service worker (application installable)
 * - Les pages (données personnelles, notes…) viennent TOUJOURS du serveur : rien n'est gardé en mémoire.
 * - Les fichiers de présentation (styles, polices, icônes, logo) sont gardés pour un affichage rapide.
 * - Sans connexion internet : une page « Vous êtes hors ligne » s'affiche.
 */
const VERSION = 'supnum-gpis-v1';
const A_GARDER = ['offline.html', 'logo.png', 'assets/theme.css', 'assets/responsive.css', 'assets/responsive.js', 'assets/pwa.js',
  'assets/icons/icon-192.png', 'assets/fonts/plus-jakarta-sans-latin-400-normal.woff2', 'assets/fonts/plus-jakarta-sans-latin-700-normal.woff2'];

self.addEventListener('install', e => {
  e.waitUntil(caches.open(VERSION).then(c => c.addAll(A_GARDER)).then(() => self.skipWaiting()));
});
self.addEventListener('activate', e => {
  e.waitUntil(caches.keys().then(cles => Promise.all(cles.filter(k => k !== VERSION).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
self.addEventListener('fetch', e => {
  const req = e.request;
  if (req.method !== 'GET') return;                       // formulaires : directement au serveur
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;             // CDN (icônes Font Awesome…) : navigateur normal
  if (req.mode === 'navigate') {                          // une page : serveur, sinon page hors ligne
    e.respondWith(fetch(req).catch(() => caches.match('offline.html')));
    return;
  }
  if (/\/(assets\/|logo\.png)/.test(url.pathname)) {      // styles, polices, icônes : mémoire puis serveur
    e.respondWith(caches.match(req).then(r => r || fetch(req).then(rep => {
      if (rep.ok) { const copie = rep.clone(); caches.open(VERSION).then(c => c.put(req, copie)); }
      return rep;
    })));
  }
});
