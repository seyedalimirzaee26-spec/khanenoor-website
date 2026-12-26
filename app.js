/* نورالقرآن — اسکریپت‌های رابط کاربری (بدون وابستگی) */
(function () {
  'use strict';

  /* ── منوی موبایل ── */
  var menu = document.querySelector('[data-menu]');
  var openBtn = document.querySelector('[data-menu-open]');
  var closeBtn = document.querySelector('[data-menu-close]');
  function setMenu(open) {
    if (!menu) return;
    menu.classList.toggle('is-open', open);
    document.body.style.overflow = open ? 'hidden' : '';
    if (open && closeBtn) closeBtn.focus();
  }
  if (openBtn) openBtn.addEventListener('click', function () { setMenu(true); });
  if (closeBtn) closeBtn.addEventListener('click', function () { setMenu(false); });
  if (menu) {
    menu.addEventListener('click', function (e) {
      if (e.target.tagName === 'A') setMenu(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') setMenu(false);
    });
  }

  /* ── کشوی منوی کامل پنل (موبایل) ── */
  (function () {
    var drawer = document.querySelector('[data-panel-menu]');
    if (!drawer) return;
    var openers = document.querySelectorAll('[data-panel-menu-open]');
    var closers = drawer.querySelectorAll('[data-panel-menu-close]');
    var lastFocus = null;

    function setDrawer(open) {
      drawer.classList.toggle('is-open', open);
      document.body.style.overflow = open ? 'hidden' : '';
      openers.forEach(function (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); });
      if (open) {
        lastFocus = document.activeElement;
        var first = drawer.querySelector('a, button');
        if (first) first.focus();
      } else if (lastFocus) {
        lastFocus.focus();
      }
    }

    openers.forEach(function (btn) {
      btn.addEventListener('click', function () { setDrawer(true); });
    });
    closers.forEach(function (el) {
      el.addEventListener('click', function () { setDrawer(false); });
    });
    drawer.addEventListener('click', function (e) {
      if (e.target.tagName === 'A') setDrawer(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && drawer.classList.contains('is-open')) setDrawer(false);
    });
    window.addEventListener('resize', function () {
      if (window.innerWidth >= 860 && drawer.classList.contains('is-open')) setDrawer(false);
    });
  })();

  /* ── تأیید حذف ── */
  document.querySelectorAll('[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (!window.confirm(form.getAttribute('data-confirm') || 'مطمئن هستید؟')) {
        e.preventDefault();
      }
    });
  });

  /* ── نمایش/پنهان رمز ── */
  document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var input = document.getElementById(btn.getAttribute('data-toggle-password'));
      if (!input) return;
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.setAttribute('aria-label', show ? 'پنهان کردن رمز' : 'نمایش رمز');
      btn.classList.toggle('is-on', show);
    });
  });

  /* ── تاریخ شمسی برای ورودی‌های تاریخ ── */
  var faMonths = ['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];
  function toFa(n) { return String(n).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); }
  function g2j(gy, gm, gd) {
    var gdm = [0,31,59,90,120,151,181,212,243,273,304,334];
    var gy2 = gm > 2 ? gy + 1 : gy;
    var days = 355666 + 365 * gy + Math.floor((gy2 + 3) / 4) - Math.floor((gy2 + 99) / 100)
      + Math.floor((gy2 + 399) / 400) + gd + gdm[gm - 1];
    var jy = -1595 + 33 * Math.floor(days / 12053);
    days %= 12053;
    jy += 4 * Math.floor(days / 1461);
    days %= 1461;
    if (days > 365) { jy += Math.floor((days - 1) / 365); days = (days - 1) % 365; }
    var jm, jd;
    if (days < 186) { jm = 1 + Math.floor(days / 31); jd = 1 + (days % 31); }
    else { jm = 7 + Math.floor((days - 186) / 30); jd = 1 + ((days - 186) % 30); }
    return [jy, jm, jd];
  }
  function updateJalali(input) {
    var target = document.querySelector(input.getAttribute('data-jalali'));
    if (!target) return;
    var v = input.value;
    if (!v) { target.textContent = ''; return; }
    var d = new Date(v.length <= 10 ? v + 'T00:00:00' : v);
    if (isNaN(d.getTime())) { target.textContent = ''; return; }
    var j = g2j(d.getFullYear(), d.getMonth() + 1, d.getDate());
    var out = toFa(j[2]) + ' ' + faMonths[j[1] - 1] + ' ' + toFa(j[0]);
    if (v.length > 10) {
      var h = ('0' + d.getHours()).slice(-2), m = ('0' + d.getMinutes()).slice(-2);
      out += '، ساعت ' + toFa(h) + ':' + toFa(m);
    }
    target.textContent = out;
  }
  document.querySelectorAll('[data-jalali]').forEach(function (input) {
    updateJalali(input);
    input.addEventListener('input', function () { updateJalali(input); });
    input.addEventListener('change', function () { updateJalali(input); });
  });

  /* ── شمارش معکوس ارسال دوباره‌ی پیامک (کد تأیید) ──
     فقط یک شمارنده روی صفحه است (نوار زیر دکمه) تا دو عدد متفاوت دیده نشود. */
  (function () {
    var btn = document.querySelector('[data-otp-countdown]');
    if (!btn) return;
    var total = parseInt(btn.getAttribute('data-otp-countdown'), 10) || 0;
    var bar = document.querySelector('[data-otp-bar]');
    var seconds = bar ? bar.querySelector('[data-otp-seconds]') : null;
    var hint = document.querySelector('[data-otp-hint]');
    var announce = document.querySelector('[data-otp-announce]');
    var left = total;
    var deadline = Date.now() + total * 1000;
    var timer = null;

    function render() {
      if (left > 0) {
        btn.disabled = true;
        btn.classList.add('is-waiting');
        if (bar) bar.hidden = false;
        if (seconds) seconds.textContent = toFa(left);
        if (hint) hint.textContent = 'برای ارسال دوباره کمی صبر کنید';
      } else {
        btn.disabled = false;
        btn.classList.remove('is-waiting');
        if (bar) bar.hidden = true;
        if (hint) hint.textContent = 'کد را دریافت نکردید؟';
        if (announce) announce.textContent = 'اکنون می‌توانید کد را دوباره دریافت کنید.';
        if (timer) { clearInterval(timer); timer = null; }
      }
    }

    // بر اساس زمان واقعی حساب می‌شود تا در تب پس‌زمینه هم دقیق بماند
    function tick() {
      left = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
      render();
    }

    render();
    if (left > 0) timer = setInterval(tick, 1000);
  })();

  /* ── تقویم شمسی (انتخاب تاریخ بدون وابستگی) ── */
  function j2g(jy, jm, jd) {
    jy += 1595;
    var days = -355668 + 365 * jy + Math.floor(jy / 33) * 8 + Math.floor(((jy % 33) + 3) / 4) + jd
      + (jm < 7 ? (jm - 1) * 31 : (jm - 7) * 30 + 186);
    var gy = 400 * Math.floor(days / 146097);
    days %= 146097;
    if (days > 36524) { days -= 1; gy += 100 * Math.floor(days / 36524); days %= 36524; if (days >= 365) days += 1; }
    gy += 4 * Math.floor(days / 1461);
    days %= 1461;
    if (days > 365) { gy += Math.floor((days - 1) / 365); days = (days - 1) % 365; }
    var gd = days + 1;
    var leap = (gy % 4 === 0 && (gy % 100 !== 0 || gy % 400 === 0));
    var sal = [0, 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 30, 31, 30, 31];
    var gm = 0;
    while (gm < 13 && gd > sal[gm]) { gd -= sal[gm]; gm += 1; }
    return [gy, gm, gd];
  }
  function enDigits(str) {
    var fa = '۰۱۲۳۴۵۶۷۸۹', ar = '٠١٢٣٤٥٦٧٨٩';
    return String(str).replace(/[۰-۹٠-٩]/g, function (d) {
      var i = fa.indexOf(d);
      return String(i >= 0 ? i : ar.indexOf(d));
    });
  }
  function jLeap(jy) {
    var a = j2g(jy, 1, 1), b = j2g(jy + 1, 1, 1);
    return Math.round((new Date(b[0], b[1] - 1, b[2]) - new Date(a[0], a[1] - 1, a[2])) / 86400000) === 366;
  }
  function jMonthLen(jy, jm) {
    if (jm <= 6) return 31;
    if (jm <= 11) return 30;
    return jLeap(jy) ? 30 : 29;
  }
  function jToday() {
    var d = new Date();
    return g2j(d.getFullYear(), d.getMonth() + 1, d.getDate());
  }
  function jPad(n) { return (n < 10 ? '0' : '') + n; }

  var jcalPop = null;
  function jcalClose() {
    if (jcalPop) { jcalPop.remove(); jcalPop = null; }
  }
  function jcalOpen(input) {
    jcalClose();
    var m = /^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/.exec(enDigits(input.value).trim());
    var state = m ? [+m[1], +m[2], +m[3]] : jToday().slice(0, 3);
    state[3] = state[2];

    jcalPop = document.createElement('div');
    jcalPop.className = 'jcal';
    jcalPop.setAttribute('role', 'dialog');
    jcalPop.setAttribute('aria-label', 'تقویم شمسی');
    document.body.appendChild(jcalPop);

    function place() {
      var r = input.getBoundingClientRect();
      var w = Math.min(292, window.innerWidth - 16);
      jcalPop.style.width = w + 'px';
      var left = Math.min(Math.max(8, r.left), window.innerWidth - w - 8);
      jcalPop.style.left = left + 'px';
      var h = jcalPop.offsetHeight || 320;
      var top = r.bottom + 6;
      if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 6);
      jcalPop.style.top = top + 'px';
    }

    function draw() {
      var jy = state[0], jm = state[1], sel = state[3] || null;
      var first = j2g(jy, jm, 1);
      var dow = new Date(first[0], first[1] - 1, first[2]).getDay();
      var lead = (dow + 1) % 7; // شنبه = ۰
      var len = jMonthLen(jy, jm);
      var today = jToday();
      var monthOptions = '';
      for (var mi = 1; mi <= 12; mi++) {
        monthOptions += '<option value="' + mi + '"' + (mi === jm ? ' selected' : '') + '>' + faMonths[mi - 1] + '</option>';
      }
      var yearOptions = '';
      for (var yi = 1300; yi <= 1500; yi++) {
        yearOptions += '<option value="' + yi + '"' + (yi === jy ? ' selected' : '') + '>' + toFa(yi) + '</option>';
      }
      var html = '<div class="jcal__head">'
        + '<button type="button" class="jcal__nav" data-step="-1" aria-label="ماه قبل">›</button>'
        + '<div class="jcal__period" style="display:flex;align-items:center;justify-content:center;gap:6px;flex:1;min-width:0">'
        + '<select data-jcal-month aria-label="انتخاب ماه" style="max-width:145px;min-width:0;padding:5px 7px;border:1px solid #d1d5db;border-radius:8px;background:#fff;color:inherit;font:inherit">'
        + monthOptions + '</select>'
        + '<select data-jcal-year aria-label="انتخاب سال" style="width:86px;padding:5px 7px;border:1px solid #d1d5db;border-radius:8px;background:#fff;color:inherit;font:inherit">'
        + yearOptions + '</select>'
        + '</div>'
        + '<button type="button" class="jcal__nav" data-step="1" aria-label="ماه بعد">‹</button>'
        + '</div><div class="jcal__grid">';
      ['ش', 'ی', 'د', 'س', 'چ', 'پ', 'ج'].forEach(function (d) {
        html += '<span class="jcal__dow">' + d + '</span>';
      });
      for (var i = 0; i < lead; i++) html += '<span></span>';
      for (var d = 1; d <= len; d++) {
        var isSel = sel && d === sel;
        var isToday = today[0] === jy && today[1] === jm && today[2] === d;
        html += '<button type="button" class="jcal__day' + (isSel ? ' is-selected' : '') + (isToday ? ' is-today' : '')
          + '" data-day="' + d + '">' + toFa(d) + '</button>';
      }
      html += '</div><div class="jcal__foot">'
        + '<button type="button" class="jcal__btn" data-today>امروز</button>'
        + '<button type="button" class="jcal__btn" data-clear>پاک کردن</button>'
        + '</div>';
      jcalPop.innerHTML = html;
      place();
    }

    jcalPop.addEventListener('change', function (e) {
      var monthSelect = e.target.closest('[data-jcal-month]');
      var yearSelect = e.target.closest('[data-jcal-year]');
      if (monthSelect) {
        state[1] = parseInt(monthSelect.value, 10);
        state[3] = null;
        draw();
      } else if (yearSelect) {
        state[0] = parseInt(yearSelect.value, 10);
        state[3] = null;
        draw();
      }
    });

    jcalPop.addEventListener('click', function (e) {
      // جلوگیری از رسیدن کلیک به listener سند — چرخش ماه دکمه‌ها را از نو می‌سازد
      e.stopPropagation();
      var t = e.target.closest('button');
      if (!t) return;
      if (t.hasAttribute('data-step')) {
        var step = +t.getAttribute('data-step');
        state[1] += step;
        if (state[1] > 12) { state[1] = 1; state[0] += 1; }
        if (state[1] < 1) { state[1] = 12; state[0] -= 1; }
        state[3] = null;
        draw();
        return;
      }
      if (t.hasAttribute('data-today')) {
        state = jToday().slice(0, 3);
        state[3] = state[2];
        input.value = toFa(state[0]) + '/' + toFa(jPad(state[1])) + '/' + toFa(jPad(state[2]));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        jcalClose();
        return;
      }
      if (t.hasAttribute('data-clear')) {
        input.value = '';
        input.dispatchEvent(new Event('change', { bubbles: true }));
        jcalClose();
        return;
      }
      if (t.hasAttribute('data-day')) {
        var day = +t.getAttribute('data-day');
        input.value = toFa(state[0]) + '/' + toFa(jPad(state[1])) + '/' + toFa(jPad(day));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        jcalClose();
        input.focus();
      }
    });

    draw();
    window.addEventListener('resize', jcalClose, { once: true });
  }

  document.querySelectorAll('[data-jalali-picker]').forEach(function (input) {
    input.setAttribute('autocomplete', 'off');
    input.addEventListener('focus', function () { jcalOpen(input); });
    input.addEventListener('click', function () {
      if (!jcalPop || !jcalPop.contains(document.activeElement)) jcalOpen(input);
    });
  });
  document.addEventListener('click', function (e) {
    if (!jcalPop) return;
    if (jcalPop.contains(e.target)) return;
    if (e.target.closest && e.target.closest('[data-jalali-picker]')) return;
    jcalClose();
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') jcalClose();
  });

  /* ── حضور و غیاب: انتخاب گروهی ── */
  var attForm = document.querySelector('[data-att-form]');
  if (attForm) {
    /* امتیاز مثبت/منفی: برای «غایب» غیرفعال می‌شود؛ یادداشت فقط وقتی مقدار غیرصفر است دیده می‌شود */
    function syncDiscipline() {
      attForm.querySelectorAll('.att-student').forEach(function (box) {
        var radios = box.querySelectorAll('[data-disc] input[type="radio"]');
        if (!radios.length) return;
        var status = box.querySelector('.att-options input:checked');
        var absent = !!status && status.value === 'absent';
        var current = null;
        radios.forEach(function (r) {
          if (absent && r.value === '0') r.checked = true;
          r.disabled = absent;
          if (r.checked) current = r;
        });
        box.classList.toggle('is-absent', absent);
        var note = box.querySelector('[data-disc-note]');
        if (note) {
          var show = !absent && !!current && current.value !== '0';
          note.hidden = !show;
          note.disabled = !show;
        }
      });
    }
    attForm.addEventListener('change', syncDiscipline);
    syncDiscipline();

    attForm.querySelectorAll('[data-set-all]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var value = btn.getAttribute('data-set-all');
        attForm.querySelectorAll('.att-options input[type="radio"][value="' + value + '"]').forEach(function (r) { r.checked = true; });
        syncDiscipline();
        toast('همه‌ی قرآن‌آموزان «' + btn.textContent.trim() + '» شدند.');
      });
    });
    attForm.addEventListener('submit', function () {
      var btn = attForm.querySelector('[data-save]');
      if (btn) { btn.disabled = true; btn.textContent = 'در حال ذخیره…'; }
    });
  }

  /* ── توست ── */
  function toast(message) {
    var stack = document.querySelector('.toast-stack');
    if (!stack) {
      stack = document.createElement('div');
      stack.className = 'toast-stack';
      document.body.appendChild(stack);
    }
    var el = document.createElement('div');
    el.className = 'toast';
    el.textContent = message;
    stack.appendChild(el);
    setTimeout(function () { el.remove(); }, 2600);
  }

  /* ── بستن خودکار پیام‌های موفقیت ── */
  document.querySelectorAll('[data-autoclose]').forEach(function (el) {
    setTimeout(function () {
      el.style.transition = 'opacity .4s';
      el.style.opacity = '0';
      setTimeout(function () { el.remove(); }, 420);
    }, 6000);
  });
})();