/* Winter ice theme: falling snow over every page, and a small ice burst where the user clicks. Turn off by removing the two lines in a page head. */
(function () {
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var chars = ['❄', '❅', '❆', '•'];
  var layer = document.createElement('div'); layer.className = 'snow-layer'; layer.setAttribute('aria-hidden', 'true');
  for (var i = 0; i < 50; i++) {
    var f = document.createElement('i'); f.textContent = chars[i % 4];
    f.style.left = (Math.random() * 100) + 'vw'; f.style.fontSize = (8 + Math.random() * 16) + 'px';
    f.style.animationDuration = (7 + Math.random() * 12) + 's'; f.style.animationDelay = (-Math.random() * 18) + 's';
    layer.appendChild(f);
  }
  document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(layer); });
  document.addEventListener('pointerdown', function (e) {
    var n = 7;
    for (var j = 0; j < n; j++) {
      var p = document.createElement('span'); p.className = 'ice-burst'; p.textContent = chars[j % 3];
      var a = (Math.PI * 2 * j) / n + Math.random() * 0.5, d = 28 + Math.random() * 22;
      p.style.left = e.clientX + 'px'; p.style.top = e.clientY + 'px';
      p.style.setProperty('--dx', (Math.cos(a) * d).toFixed(1) + 'px');
      p.style.setProperty('--dy', (Math.sin(a) * d).toFixed(1) + 'px');
      document.body.appendChild(p);
      setTimeout(function (el) { el.remove(); }.bind(null, p), 700);
    }
  }, { passive: true });
})();
