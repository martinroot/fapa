/* fapa.cam — рекламная блокировка каждые 5 свайпов (5 секунд, без пропуска). */
(function () {
  'use strict';
  var gateOpen = false;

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
      '<div style="font-size:20px;font-weight:700;margin:10px 0 4px">Короткая пауза</div>' +
      '<div style="color:#9da4b8;font-size:13px">Просмотр рекламы — <span id="fapaAdTimer">5</span> сек.</div>' +
      '<div style="height:5px;background:#2b3040;border-radius:4px;overflow:hidden"><div id="fapaAdBar" style="height:100%;width:100%;background:linear-gradient(90deg,#7c6cff,#ff6ba8);transition:width 1s linear"></div></div>' +
      '<div style="color:#6f768a;font-size:11px;margin-top:12px">Продолжим автоматически</div>' +
      '</div>';
    (document.body || document.documentElement).appendChild(el);
    return el;
  }

  function closeGate() {
    var el = document.getElementById('fapaAdGate');
    if (el) el.style.display = 'none';
    try { if (typeof unblockSwiper === 'function') unblockSwiper(); } catch (_) {}
    gateOpen = false;
  }

  function showGate() {
    if (gateOpen) return;
    gateOpen = true;
    try { if (typeof blockSwiper === 'function') blockSwiper(); } catch (_) {}
    try {
      var v = typeof getCurrentVideo === 'function' ? getCurrentVideo() : null;
      if (v && typeof v.pause === 'function') v.pause();
    } catch (_) {}
    var el = overlay();
    el.style.display = 'flex';
    var timer = document.getElementById('fapaAdTimer');
    var bar = document.getElementById('fapaAdBar');
    var left = 5;
    if (timer) timer.textContent = String(left);
    if (bar) bar.style.width = '100%';
    try {
      fetch('/scripts/track_funnel.php', { method: 'POST', body: new URLSearchParams({ event: 'ad_gate_5' }) });
    } catch (_) {}
    var iv = setInterval(function () {
      left -= 1;
      if (timer) timer.textContent = String(Math.max(0, left));
      if (bar) bar.style.width = Math.max(0, left) * 20 + '%';
      if (left <= 0) { clearInterval(iv); closeGate(); }
    }, 1000);
  }

  window.FAPA_ADS = {
    onSwipe: function (n) {
      if (n <= 0 || n % 5 !== 0) return;
      // MyBid SDK was loaded with data-admman (no autostart): start its real
      // push/inpage formats exactly at the gate, not on the first swipe.
      try {
        if (window.AdManager && typeof window.AdManager.init === 'function' && !window.__fapaAdInited) {
          window.__fapaAdInited = true;
          window.AdManager.init();
        }
      } catch (_) {}
      showGate();
    }
  };
})();
