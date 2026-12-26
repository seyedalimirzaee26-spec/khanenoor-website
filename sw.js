/* Noor Quran offline cache v1.
 * Only safe GET navigations and same-origin static assets are cached.
 * Student pages are isolated by the authenticated student ID.
 */
'use strict';

const VERSION = 'noor-offline-v1';
const PUBLIC_CACHE = VERSION + '-public';
const META_CACHE = VERSION + '-meta';
const PRIVATE_PREFIX = VERSION + '-student-';
const ACTIVE_USER_KEY = new Request(new URL('/__noor_meta__/active-user', self.location.origin).href);
const OFFLINE_URL = '/offline.html';
const MAX_PAGE_ENTRIES = 80;

self.addEventListener('install', event => {
  event.waitUntil((async () => {
    const cache = await caches.open(PUBLIC_CACHE);
    await cache.addAll([OFFLINE_URL]);
    await self.skipWaiting();
  })());
});

self.addEventListener('activate', event => {
  event.waitUntil((async () => {
    const keep = new Set([PUBLIC_CACHE, META_CACHE]);
    const keys = await caches.keys();
    await Promise.all(keys.filter(k => k.startsWith('noor-offline-') && !keep.has(k) && !k.startsWith(PRIVATE_PREFIX)).map(k => caches.delete(k)));
    await self.clients.claim();
  })());
});

async function setActiveUser(key) {
  const cache = await caches.open(META_CACHE);
  await cache.put(ACTIVE_USER_KEY, new Response(key, { headers: { 'Content-Type': 'text/plain' } }));
}
async function getActiveUser() {
  const cache = await caches.open(META_CACHE);
  const response = await cache.match(ACTIVE_USER_KEY);
  return response ? response.text() : 'guest';
}
async function trimCache(cache, maxEntries) {
  const keys = await cache.keys();
  if (keys.length > maxEntries) {
    await Promise.all(keys.slice(0, keys.length - maxEntries).map(key => cache.delete(key)));
  }
}
function privateStudentPath(path) {
  return path === '/panel' ||
    /^\/panel\/(courses|schedule|exams|notifications)$/.test(path) ||
    /^\/panel\/courses\/\d+\/attendance$/.test(path);
}
function blockedPath(path) {
  return /^\/(admin|teacher|author|payment|login|register|forgot-password|logout|api)(\/|$)/.test(path) ||
    /\/(profile|password|export|download)(\/|$)/.test(path);
}
function safePublicPath(path) {
  return !blockedPath(path) && !path.startsWith('/panel') && !path.startsWith('/install');
}
function safeHtmlResponse(response) {
  if (!response || !response.ok || response.status !== 200 || response.redirected) return false;
  const type = response.headers.get('content-type') || '';
  const control = (response.headers.get('cache-control') || '').toLowerCase();
  return type.includes('text/html') &&
    !control.includes('no-store') &&
    !response.headers.has('set-cookie');
}
async function offlineDocument() {
  const cache = await caches.open(PUBLIC_CACHE);
  return (await cache.match(OFFLINE_URL)) || new Response('در حال حاضر اینترنت در دسترس نیست.', {
    status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' }
  });
}
async function navigationRequest(request, url) {
  const path = url.pathname;
  const isPrivate = privateStudentPath(path);
  if (blockedPath(path) || (!isPrivate && !safePublicPath(path))) {
    return fetch(request);
  }

  const user = await getActiveUser();
  if (user === 'disabled' || (isPrivate && !/^student-[a-zA-Z0-9_-]+$/.test(user))) {
    try { return await fetch(request); } catch (_) { return offlineDocument(); }
  }

  const cacheName = user === 'guest' ? PUBLIC_CACHE : PRIVATE_PREFIX + user;
  const cache = await caches.open(cacheName);
  try {
    const response = await fetch(request);
    if (safeHtmlResponse(response)) {
      await cache.put(request, response.clone());
      await trimCache(cache, MAX_PAGE_ENTRIES);
    }
    return response;
  } catch (_) {
    const saved = await cache.match(request, { ignoreSearch: false });
    return saved || offlineDocument();
  }
}
async function staticAssetRequest(request) {
  const url = new URL(request.url);
  if (!url.pathname.startsWith('/assets/')) return fetch(request);
  const cache = await caches.open(PUBLIC_CACHE);
  const saved = await cache.match(request);
  const network = fetch(request).then(response => {
    if (response.ok && response.type === 'basic') cache.put(request, response.clone());
    return response;
  }).catch(() => null);
  return saved || (await network) || new Response('', { status: 504 });
}

self.addEventListener('message', event => {
  const data = event.data || {};
  if (data.type === 'SET_USER') {
    const key = typeof data.key === 'string' ? data.key : '';
    if (key === 'guest' || key === 'disabled' || /^student-[a-zA-Z0-9_-]+$/.test(key)) {
      event.waitUntil(setActiveUser(key));
    }
  } else if (data.type === 'CLEAR_USER') {
    const key = typeof data.key === 'string' ? data.key : '';
    event.waitUntil((async () => {
      if (/^student-[a-zA-Z0-9_-]+$/.test(key)) await caches.delete(PRIVATE_PREFIX + key);
      await setActiveUser('guest');
    })());
  }
});

self.addEventListener('fetch', event => {
  const request = event.request;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  // Purge the current student's cached pages after a successful server-side logout.
  if (request.method === 'POST' && url.pathname === '/logout') {
    event.respondWith((async () => {
      const user = await getActiveUser();
      const response = await fetch(request);
      if (response.ok || response.redirected) {
        if (/^student-[a-zA-Z0-9_-]+$/.test(user)) {
          await caches.delete(PRIVATE_PREFIX + user);
        }
        await setActiveUser('guest');
      }
      return response;
    })());
    return;
  }

  if (request.method !== 'GET') return;
  if (request.mode === 'navigate') {
    event.respondWith(navigationRequest(request, url));
    return;
  }
  if (url.pathname.startsWith('/assets/')) {
    event.respondWith(staticAssetRequest(request));
  }
});
