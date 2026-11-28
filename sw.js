/**
 * Smart Komposter - Progressive Web App Service Worker
 * (c) 2026 Smart Komposter IoT. All rights reserved.
 */

const CACHE_NAME = 'smart-komposter-v3.0';
const STATIC_ASSETS = [
  'assets/css/style.css',
  'assets/js/dashboard.js',
  'manifest.json',
  'assets/img/icon-192.png',
  'assets/img/icon-512.png',
  'assets/img/Gambar%20Alat.jpg'
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return cache.addAll(STATIC_ASSETS).catch((err) => {
        console.warn('[SW] Cache prefetch error:', err);
      });
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.filter((key) => key !== CACHE_NAME).map((key) => caches.delete(key))
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  // Hanya proses request GET
  if (event.request.method !== 'GET') return;

  const url = new URL(event.request.url);

  // Lewati request lintas origin (misalnya API hotspot lokal ESP32 di 192.168.4.1)
  if (url.origin !== self.location.origin) {
    return;
  }

  // JANGAN cache endpoint API dinamis atau dokumen navigasi/halaman PHP yang memuat session & CSRF token
  const isDynamic = url.pathname.includes('/api/') || 
                    url.pathname.endsWith('.php') || 
                    event.request.mode === 'navigate';

  if (isDynamic) {
    // Lewatkan langsung ke jaringan (Network-Only) untuk menjaga integritas sesi & token keamanan CSRF
    event.respondWith(
      fetch(event.request).catch(() => {
        return new Response('Offline: Sambungan ke server terputus. Pastikan perangkat Anda terhubung ke internet/jaringan lokal.', {
          status: 503,
          statusText: 'Service Unavailable',
          headers: new Headers({ 'Content-Type': 'text/plain; charset=utf-8' })
        });
      })
    );
    return;
  }

  // Untuk berkas aset statis (CSS, JS, manifest, gambar): Cache-First dengan background revalidate
  event.respondWith(
    caches.match(event.request).then((cachedResponse) => {
      if (cachedResponse) {
        // Update cache di latar belakang jika ada versi baru
        fetch(event.request).then((networkResponse) => {
          if (networkResponse && networkResponse.status === 200) {
            const clone = networkResponse.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put(event.request, clone));
          }
        }).catch(() => {});
        return cachedResponse;
      }
      return fetch(event.request).then((networkResponse) => {
        if (networkResponse && networkResponse.status === 200) {
          const clone = networkResponse.clone();
          caches.open(CACHE_NAME).then((cache) => cache.put(event.request, clone));
        }
        return networkResponse;
      });
    })
  );
});
