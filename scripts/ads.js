/* fapa.cam — рекламный гейт каждые 10 свайпов.
 * Архитектура: на 10-м свайпе перезагружаем страницу с флагом; на загрузке
 * с флагом один раз запускаем MyBid SDK, затемняем контент, ждём реальный
 * баннер, отсчитываем 5 секунд и перезагружаемся обратно, восстановив
 * позицию в ленте. Так реклама каждый раз грузится заново, без «залипшего»
 * пуша и тяжёлого оверлея с карточкой. */
(function () {
  'use strict';
  var KEY_GATE = 'fapa_ad_gate';
  var KEY_INDEX = 'fapa_ad_index';
  var KEY_RESTORE = 'fapa_ad_restore';

  function get(k) { try { return sessionStorage.getItem(k); } catch (_) { return null; } }
  function set(k, v) { try { sessionStorage.setItem(k, String(v)); } catch (_) {} }
  function del(k) { try { sessionStorage.removeItem(k); } catch (_) {} }

  function adContainer() {
    var frames = document.querySelectorAll('iframe');
    for (var i = 0; i < frames.length; i++) {
      var f = frames[i];
      if ((f.src || '') !== '') continue;   // трекинговые пиксели
      var p = f.parentElement;
      if (!p) continue;
      var cs = window.getComputedStyle(p);
      if (cs.position === 'fixed' && (parseInt(cs.zIndex, 10) || 0) >= 100000) return p;
    }
    return null;
  }

  // Баннер считается загруженным только когда его содержимое отрисовано.
  function adReady() {
    var c = adContainer();
    if (!c) return null;
    var f = c.querySelector('iframe');
    if (!f || f.offsetWidth < 50 || f.offsetHeight < 50) return null;
    try {
      var d = f.contentDocument;
      if (!d || d.readyState !== 'complete' || !d.body || d.body.innerHTML.length < 200) return null;
    } catch (_) { return null; }
    return c;
  }

  function injectStyle() {
    if (document.getElementById('fapaAdGateStyle')) return;
    var s = document.createElement('style');
    s.id = 'fapaAdGateStyle';
    s.textContent =
      '.fapa-ad-scrim{position:fixed;inset:0;z-index:99999;background:rgba(3,4,9,.7);' +
      'backdrop-filter:blur(3px)}' +
      '.fapa-ad-count{position:fixed;top:14px;left:50%;transform:translateX(-50%);z-index:100001;' +
      'background:rgba(18,20,28,.94);border:1px solid #34394a;border-radius:999px;' +
      'padding:7px 16px;color:#fff;font:600 13px/1 system-ui,sans-serif}';
    (document.head || document.documentElement).appendChild(s);
  }

  function currentIndex() {
    var el = document.querySelector('.swiper');
    var sw = el && el.swiper;
    return sw ? (sw.activeIndex || 0) : 0;
  }

  function restorePosition() {
    var raw = get(KEY_RESTORE);
    if (raw === null) return;
    del(KEY_RESTORE);
    var idx = parseInt(raw, 10) || 0;
    var tries = 0;
    var t = setInterval(function () {
      var el = document.querySelector('.swiper');
      var sw = el && el.swiper;
      if (sw) {
        clearInterval(t);
        try { sw.slideTo(idx, 0, false); } catch (_) {}
      } else if (++tries > 80) clearInterval(t);
    }, 100);
  }

  function finishGate() {
    var idx = get(KEY_INDEX);
    del(KEY_GATE);
    del(KEY_INDEX);
    if (idx !== null) set(KEY_RESTORE, idx);
    var ad = adContainer();
    if (ad) { try { ad.style.display = 'none'; } catch (_) {} }
    location.reload();
  }

  function runGatePage() {
    injectStyle();
    var scrim = document.createElement('div');
    scrim.className = 'fapa-ad-scrim';
    var count = document.createElement('div');
    count.className = 'fapa-ad-count';
    count.textContent = 'Реклама · загрузка…';
    function mount() {
      if (!document.body) return false;
      document.body.appendChild(scrim);
      document.body.appendChild(count);
      return true;
    }
    if (!mount()) {
      var mo = new MutationObserver(function () { if (mount()) mo.disconnect(); });
      mo.observe(document.documentElement, { childList: true, subtree: true });
    }

    // Тег подключён с data-admman: реальные форматы запускаем только здесь.
    try {
      if (window.AdManager && typeof window.AdManager.init === 'function') window.AdManager.init();
    } catch (_) {}

    var started = false;
    function begin() {
      if (started) return;
      var ad = adReady();
      if (!ad) return;
      started = true;
      try { ad.style.display = ''; } catch (_) {}
      var left = 5;
      count.textContent = 'Реклама · ' + left + ' сек';
      var iv = setInterval(function () {
        left -= 1;
        count.textContent = 'Реклама · ' + Math.max(0, left) + ' сек';
        if (left <= 0) { clearInterval(iv); finishGate(); }
      }, 1000);
    }
    if (window.MutationObserver) {
      var obs = new MutationObserver(begin);
      obs.observe(document.documentElement, { childList: true, subtree: true });
    }
    var poll = setInterval(begin, 200);
    setTimeout(function () {
      if (!started) { started = true; clearInterval(poll); begin(); finishGate(); }
    }, 10000);
  }

  // Обычная страница: тихо до 10-го свайпа, потом уходим на «рекламную» загрузку.
  window.FAPA_ADS = {
    onSwipe: function (n) {
      if (n <= 0 || n % 10 !== 0) return;
      if (get(KEY_GATE) === '1') return;
      set(KEY_INDEX, currentIndex());
      set(KEY_GATE, '1');
      location.reload();
    }
  };

  if (get(KEY_GATE) === '1') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', runGatePage, { once: true });
    } else runGatePage();
  } else {
    restorePosition();
  }
})();
