// Tema „Sărbători de iarnă”: o ninsoare scurtă după fiecare salvare.
// Nu se atinge de date; ascultă doar evenimentul app:saved trimis de app.js.
'use strict';
(function () {
  const calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const FULGI = ['❄', '❅', '❆', '✦'];
  function ninge() {
    if (calm) return;
    for (let i = 0; i < 26; i++) {
      const f = document.createElement('span');
      f.className = 'fulg';
      f.textContent = FULGI[i % FULGI.length];
      f.setAttribute('aria-hidden', 'true');
      f.style.left = Math.random() * 100 + 'vw';
      f.style.fontSize = 14 + Math.random() * 18 + 'px';
      f.style.animationDuration = 1.6 + Math.random() * 1.6 + 's';
      f.style.animationDelay = Math.random() * 0.5 + 's';
      f.style.setProperty('--dx', (Math.random() * 80 - 40) + 'px');
      if (i % 4 === 3) f.style.color = '#d9a441';
      document.body.appendChild(f);
      setTimeout(() => f.remove(), 4000);
    }
  }
  document.addEventListener('app:saved', ninge);
})();
