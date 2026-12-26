/* Register persistent offline support for Noor Quran. */
(function () {
  'use strict';
  if (!('serviceWorker' in navigator)) return;

  var body = document.body;
  var userKey = body && body.getAttribute('data-offline-user') || 'guest';
  if (!/^student-[a-zA-Z0-9_-]+$/.test(userKey)) {
    userKey = userKey === 'disabled' ? 'disabled' : 'guest';
  }

  function postToWorker(message) {
    if (navigator.serviceWorker.controller) {
      navigator.serviceWorker.controller.postMessage(message);
      return Promise.resolve();
    }
    return navigator.serviceWorker.ready.then(function (registration) {
      var worker = registration.active;
      if (worker) worker.postMessage(message);
    }).catch(function () {});
  }

  window.addEventListener('load', function () {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).then(function () {
      return postToWorker({ type: 'SET_USER', key: userKey === 'disabled' ? 'guest' : userKey });
    }).catch(function () {});
  });

  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.getAttribute) return;
    var action = form.getAttribute('action') || location.pathname;
    var path;
    try { path = new URL(action, location.href).pathname; } catch (_) { return; }
    if (path === '/logout' || /\/logout\/?$/.test(path)) {
      postToWorker({ type: 'CLEAR_USER', key: userKey });
    }
  }, true);

  function showOfflineState() {
    var existing = document.getElementById('noor-offline-notice');
    if (!navigator.onLine) {
      if (existing) return;
      var notice = document.createElement('div');
      notice.id = 'noor-offline-notice';
      notice.setAttribute('role', 'status');
      notice.textContent = 'حالت آفلاین: ممکن است اطلاعات این صفحه آخرین نسخهٔ ذخیره‌شده باشد.';
      notice.style.cssText = 'position:fixed;z-index:2147483000;inset:auto 12px 12px 12px;padding:10px 14px;border-radius:12px;background:#253745;color:#fff;text-align:center;font:13px/1.8 Tahoma,sans-serif;box-shadow:0 4px 18px #0002';
      document.body.appendChild(notice);
    } else if (existing) {
      existing.remove();
    }
  }
  window.addEventListener('online', showOfflineState);
  window.addEventListener('offline', showOfflineState);
  showOfflineState();
})();
