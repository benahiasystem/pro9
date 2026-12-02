/* Migrate installed clients from the former BenahiaPOS scope. */
self.addEventListener('install', event => event.waitUntil(self.skipWaiting()));
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', event => {
  const { request } = event;
  if (request.mode !== 'navigate') return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || !url.pathname.startsWith('/vendeya/')) return;
  url.pathname = '/benahiapos/' + url.pathname.slice('/vendeya/'.length);
  event.respondWith(Response.redirect(url.href, 302));
});
