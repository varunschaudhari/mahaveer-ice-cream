/*
 * Phones in Chrome's "Desktop site" mode (Chrome → Settings → Site settings → Desktop site) ignore
 * the page's viewport tag and lay every page out about 980 px wide, so everything looks tiny. The
 * owner app runs inside Chrome and follows that setting. Loaded in <head>, before the page is
 * drawn: zoom the page back to the phone's own width (the phone layout then applies as usual) and
 * mark it, so the menu shows a one-line note on how to switch the setting off (app-nav.css).
 * Plain JavaScript (the counter PC runs Chrome 109; its wide screen never matches).
 */
(function () {
  'use strict';

  var root = document.documentElement;
  var shortSide = Math.min(window.screen.width, window.screen.height);
  var layoutWidth = root.clientWidth;
  if (shortSide > 0 && shortSide < 600 && layoutWidth > window.screen.width * 1.5) {
    root.style.zoom = String(layoutWidth / window.screen.width);
    root.classList.add('is-desktop-mode');
  }
})();
