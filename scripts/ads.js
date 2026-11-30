/* fapa.cam — рекламная блокировка каждые 5 свайпов.
 * Таймер стартует только когда реальная реклама MyBid уже в DOM,
 * по окончании таймера баннер убирается. */
(function () {
  'use strict';
  var gateOpen = false;

  function adContainer() {
    var frames = document.querySelectorAll('iframe');
    for (var i = 0; i < frames.length; i++) {
      var f = frames[i];
      if ((f.src || '') !== '') continue;            // трекинговые пиксели
      var p = f.parentElement;
      if (!p) continue;
      var cs = window.getComputedStyle(p);
      if (cs.position === 'fixed' && (parseInt(cs.zIndex, 10) || 0) >= 100000) return p;
    }
    return null;
  }

  function overlay() {
    var el = document.getElementById('fapaAdGate');
    if (el) return el;
    el = document.createElement('div');
    el.id = 'fapaAdGate';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-modal', 'true');
    el.style.cssText = 'position:fixed;inset:0;z-index:100000;display:none;align-items:center;justify-content:center;background:rgba(4,5,10,.94);backdrop-filter:blur(6px);';
    el.innerHTML =
      '<div style="width:min(360px,88vw);border:1px solid #333;border-radius:14px;background:#151821;color:#fff;text-align:center;padding:26px;box-shadow:0 24px 70px #000a;font:15px/1.5 system-ui,sans-serif">' +
      '<div style="font-size:12px;letter-spacing:.12em;text-transform:uppercase;color:#a9b0c5">Реклама</div>' +
      '<div id="fapaAdStatus" style="font-size:20px;font-weight:700;margin:10px 0 4px">Загрузка рекламы…</div>' +
      '<div id="fapaAdNote" style="color:#9da4b8;font-size:13px">Пожалуйста, подождите</div>' +
      '<div style="height:5px;background:#2b3040;border-radius:4px;overflow:hidden;margin-top:14px"><div id="fapaAdBar" style="height:100%;width:0%;background:linear-gradient(90deg,#7c6cff,#ff6ba8);transition:width 1s linear"></div></div>' +
      '<div style="color:#6f768a;font-size:11px;margin-top:12px">Продолжим автоматически</div>' +
      '</div>';
    (document.body || document.documentElement).appendChild(el);
    return el;
  }

  function hideAd() {
    var el = window.__fapaAdEl || adContainer();
    if (el) {
      try { el.style.display = 'none'; } catch (_) {}
      window.__fapaAdEl = el;
    }
  }

  function closeGate() {
    var el = document.getElementById('fapaAdGate');
    if (el) el.style.display = 'none';
    hideAd();
    try { if (typeof unblockSwiper === 'function') unblockSwiper(); } catch (_) {}
    gateOpen = false;
  }

  function startTimer() {
    var status = document.getElementById('fapaAdStatus');
    var note = document.getElementById('fapaAdNote');
    var bar = document.getElementById('fapaAdBar');
    var left = 5;
    if (status) status.textContent = 'Короткая пауза';
    if (note) note.innerHTML = 'Просмотр рекламы — <span id="fapaAdTimer">5</span> сек.';
    if (bar) bar.style.width = '0%';
    var iv = setInterval(function () {
      left -= 1;
      var t = document.getElementById('fapaAdTimer');
      if (t) t.textContent = String(Math.max(0, left));
      if (bar) bar.style.width = Math.max(0, left) * 20 + '%';
      if (left <= 0) { clearInterval(iv); closeGate(); }
    }, 1000);
  }

  function showGate() {
    if (gateOpen) return;
    gateOpen = true;
    try { if (typeof blockSwiper === 'function') blockSwiper(); } catch (_) {}
    try {
      var v = typeof getCurrentVideo === 'function' ? getCurrentVideo() : null;
      if (v && typeof v.pause === 'function') v.pause();
    } catch (_) {}
    try {
      fetch('/scripts/track_funnel.php', { method: 'POST', body: new URLSearchParams({ event: 'ad_gate_5' }) });
    } catch (_) {}

    // Уже загруженную рекламу показываем сразу и сразу запускаем таймер.
    var existing = window.__fapaAdEl;
    if (existing && document.body.contains(existing)) {
      try { existing.style.display = ''; } catch (_) {}
      var e0 = overlay();
      e0.style.display = 'flex';
      startTimer();
      return;
    }

    var ov = overlay();
    ov.style.display = 'flex';

    // MyBid загружен с data-admman: реальные форматы запускаем именно сейчас.
    try {
      if (window.AdManager && typeof window.AdManager.init === 'function') window.AdManager.init();
    } catch (_) {}

    var started = false;
    var observer = null;
    function onAdLoaded() {
      if (started) return true;
      var ad = adContainer();
      if (!ad) return false;
      started = true;
      window.__fapaAdEl = ad;
      try { ad.style.display = ''; } catch (_) {}
      if (observer) observer.disconnect();
      if (failsafe) clearTimeout(failsafe);
      if (poll) clearInterval(poll);
      startTimer();
      return true;
    }
    if (window.MutationObserver) {
      observer = new MutationObserver(onAdLoaded);
      observer.observe(document.body || document.documentElement, { childList: true, subtree: true });
    }
    var poll = setInterval(function () { if (onAdLoaded()) clearInterval(poll); }, 250);
    var failsafe = setTimeout(function () {
      if (!started) { started = true; if (observer) observer.disconnect(); clearInterval(poll); startTimer(); }
    }, 10000);
  }

  window.FAPA_ADS = {
    onSwipe: function (n) {
      if (n > 0 && n % 5 === 0) showGate();
    }
  };
})();
