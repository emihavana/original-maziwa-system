self.addEventListener('install', (event) => {
  self.skipWaiting();
});

self.addEventListener('fetch', (event) => {
  // Pass everything straight through to the server for now
  event.respondWith(fetch(event.request));
});