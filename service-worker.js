// Gestionale25/service-worker.js
// Minimal service worker to keep PWA capabilities without caching

self.addEventListener('install', event => {
  // Activate worker immediately
  self.skipWaiting();
});

self.addEventListener('activate', event => {
  // Remove any existing caches from older versions
  event.waitUntil(
    caches.keys().then(keys => Promise.all(keys.map(k => caches.delete(k))))
  );
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  // Always go to the network, no caching
  event.respondWith(fetch(event.request));
});

self.addEventListener('push', event => {
  let data={};try{data=event.data?.json()||{};}catch(e){}
  event.waitUntil(self.registration.showNotification('Gestione Famiglia',{
    body:typeof data.body==='string'?data.body:'Nuovi avvisi di turni e copertura bambini',
    tag:'gf-bambini'
  }));
});
self.addEventListener('notificationclick', event => {
  event.notification.close();
  const url=new URL('organizzazione_bambini.php?avvisi=1',self.registration.scope).href;
  event.waitUntil(clients.matchAll({type:'window',includeUncontrolled:true}).then(async windows=>{
    for(const window of windows)if(window.url===url)return window.focus();
    return clients.openWindow(url);
  }));
});
