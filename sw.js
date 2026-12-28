/* Noor Quran offline cache v2.
 * Cache only safe GET HTML pages and same-origin assets.
 * Student HTML is isolated by authenticated student ID.
 */
'use strict';

const VERSION = 'noor-offline-v2';
const PUBLIC_CACHE = VERSION + '-public';
const META_CACHE = VERSION + '-meta';
const PRIVATE_PREFIX = VERSION + '-student-';
const ACTIVE_USER_KEY = new Request(new URL('/__noor_meta__/active-user', self.location.origin).href);
const OFFLINE_URL = '/offline.html';
const MAX_PAGE_ENTRIES = 80;
const MAX_ASSET_ENTRIES = 300;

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
function hasSensitiveQuery(url) {
  return /(?:^|[&?])(?:token|access_token|code|secret|password|csrf|session|auth)=/i.test(url.search);
}
function safeHtmlResponse(response) {
  if (!response || !response.ok || response.status !== 200 || response.redirected) return false;
  const type = response.headers.get('content-type') || '';
  const control = (response.headers.get('cache-control') || '').toLowerCase();
  return type.includes('text/html') && !control.includes('no-store');
}
async function offlineDocument() {
  const cache = await caches.open(PUBLIC_CACHE);
  return (await cache.match(OFFLINE_URL)) || new Response('در حال حاضر اینترنت در دسترس نیست.', {
    status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' }
  });
}
function cacheNameFor(user) {
  return user === 'guest' ? PUBLIC_CACHE : PRIVATE_PREFIX + user;
}
function isAllowedPage(url, user) {
  const path = url.pathname;
  const isPrivate = privateStudentPath(path);
  if (blockedPath(path) || hasSensitiveQuery(url)) return false;
  if (isPrivate) return /^student-[a-zA-Z0-9_-]+$/.test(user);
  return user !== 'disabled' && safePublicPath(path);
}
async function cacheAsset(assetUrl, cache, depth) {
  if (depth > 1 || assetUrl.origin !== self.location.origin || !assetUrl.pathname.startsWith('/assets/')) return;
  let response;
  try {
    response = await fetch(new Request(assetUrl.href, { method: 'GET', credentials: 'same-origin', cache: 'no-store' }));
  } catch (_) { return; }
  if (!response.ok || response.type !== 'basic') return;
  await cache.put(new Request(assetUrl.href), response.clone());
  if (depth === 0 && (response.headers.get('content-type') || '').includes('text/css')) {
    const css = await response.clone().text();
    const urls = css.matchAll(/url\(\s*(['"]?)([^'")]+)\1\s*\)/gi);
    for (const match of urls) {
      try {
        const nested = new URL(match[2], assetUrl.href);
        await cacheAsset(nested, cache, 1);
      } catch (_) {}
    }
  }
}
async function cacheDocumentAssets(html, pageUrl) {
  const cache = await caches.open(PUBLIC_CACHE);
  const found = new Set();
  const attrs = html.matchAll(/(?:src|href)\s*=\s*["']([^"']+)["']/gi);
  for (const match of attrs) {
    try {
      const asset = new URL(match[1], pageUrl.href);
      if (asset.origin === self.location.origin && asset.pathname.startsWith('/assets/')) found.add(asset.href);
    } catch (_) {}
    if (found.size >= MAX_ASSET_ENTRIES) break;
  }
  for (const href of found) {
    try { await cacheAsset(new URL(href), cache, 0); } catch (_) {}
  }
  await trimCache(cache, MAX_ASSET_ENTRIES);
}
async function cacheCurrentPage(rawUrl, user) {
  let pageUrl;
  try { pageUrl = new URL(rawUrl, self.location.origin); } catch (_) { return; }
  if (pageUrl.origin !== self.location.origin || !isAllowedPage(pageUrl, user)) return;
  const isPrivate = privateStudentPath(pageUrl.pathname);
  if (user === 'disabled' || (isPrivate && !/^student-[a-zA-Z0-9_-]+$/.test(user))) return;
  try {
    const request = new Request(pageUrl.href, { method: 'GET', credentials: 'include', cache: 'no-store' });
    const response = await fetch(request);
    if (!safeHtmlResponse(response)) return;
    const cache = await caches.open(cacheNameFor(user));
    await cache.put(new Request(pageUrl.href), response.clone());
    await trimCache(cache, MAX_PAGE_ENTRIES);
    await cacheDocumentAssets(await response.clone().text(), pageUrl);
  } catch (_) {}
}
async function navigationRequest(request, url) {
  const path = url.pathname;
  const isPrivate = privateStudentPath(path);
  if (blockedPath(path) || hasSensitiveQuery(url) || (!isPrivate && !safePublicPath(path))) {
    return fetch(request);
  }

  const user = await getActiveUser();
  if (user === 'disabled' || (isPrivate && !/^student-[a-zA-Z0-9_-]+$/.test(user))) {
    try { return await fetch(request); } catch (_) { return offlineDocument(); }
  }

  const cache = await caches.open(cacheNameFor(user));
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
      event.waitUntil((async () => {
        await setActiveUser(key);
        if (typeof data.url === 'string') await cacheCurrentPage(data.url, key);
      })());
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

  if (request.method === 'POST' && url.pathname === '/logout') {
    event.respondWith((async () => {
      const user = await getActiveUser();
      const response = await fetch(request);
      if (response.ok || response.redirected) {
        if (/^student-[a-zA-Z0-9_-]+$/.test(user)) await caches.delete(PRIVATE_PREFIX + user);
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
  if (url.pathname.startsWith('/assets/')) event.respondWith(staticAssetRequest(request));
});
