/* Winter ice theme: a snow layer over every page. Turn off by removing the two lines in the page head. */
(function () {
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var layer = document.createElement('div'); layer.className = 'snow-layer'; layer.setAttribute('aria-hidden', 'true');
  var chars = ['❄', '❅', '❆', '•'];
  for (var i = 0; i < 50; i++) {
    var f = document.createElement('i'); f.textContent = chars[i % 4];
    f.style.left = (Math.random() * 100) + 'vw'; f.style.fontSize = (8 + Math.random() * 16) + 'px';
    f.style.animationDuration = (7 + Math.random() * 12) + 's'; f.style.animationDelay = (-Math.random() * 18) + 's';
    layer.appendChild(f);
  }
  document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(layer); });
})();
