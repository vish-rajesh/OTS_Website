/**
 * sponsor_strip.js — The sponsor strip at the bottom of every page (markup in footer.php).
 *
 * - More logos than fit: the row is doubled and slides left forever (pauses on hover / keyboard focus),
 *   at a steady speed whatever the number of sponsors.
 * - All logos fit: they sit still, centred.
 * - "Reduce motion" turned on in the device settings: no sliding; the row can be swiped instead.
 * - The ✕ button tucks the strip into a slim bar for the rest of the visit, and opens it again.
 * - Long custom labels shrink a little to fit their ribbon (same helper in sponsors_admin.js for the preview).
 */
(function () {
  'use strict';
  const bar = document.getElementById('sponsorBar');
  if (!bar) return;
  const box = bar.querySelector('[data-sponsor-marquee]');
  const track = box.querySelector('.sponsor-track');
  const toggle = document.getElementById('sponsorBarToggle');
  const originals = [...track.children];
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const SPEED = 40;   // pixels per second
  const KEY = 'ots_sponsors_hidden';

  // A custom label longer than its ribbon: shrink it, down to 80% of the normal size, then "…".
  function fitTags() {
    track.querySelectorAll('.sponsor-tag').forEach(t => {
      t.style.fontSize = '';
      const base = parseFloat(getComputedStyle(t).fontSize);
      for (let size = base; t.scrollWidth > t.clientWidth && size > base * 0.8;) {
        size -= 0.25;
        t.style.fontSize = size + 'px';
      }
    });
  }

  function layout() {
    track.querySelectorAll('[data-copy]').forEach(n => n.remove());
    fitTags();                                     // before copying, so the copies match
    box.classList.remove('is-scrolling', 'is-static', 'is-manual');
    if (reduceMotion.matches) { box.classList.add('is-manual'); return; }
    const setWidth = track.scrollWidth;           // one set of logos, spacing included
    if (setWidth <= box.clientWidth) { box.classList.add('is-static'); return; }
    // A second identical set right after the first: sliding by exactly one set (-50%) loops seamlessly.
    const copy = document.createDocumentFragment();
    for (const li of originals) {
      const c = li.cloneNode(true);
      c.setAttribute('data-copy', '');
      c.setAttribute('aria-hidden', 'true');          // screen readers hear each sponsor once
      c.querySelectorAll('a').forEach(a => a.setAttribute('tabindex', '-1'));
      copy.appendChild(c);
    }
    track.appendChild(copy);
    track.style.setProperty('--sponsor-duration', Math.max(18, setWidth / SPEED).toFixed(1) + 's');
    box.classList.add('is-scrolling');
  }

  function setHidden(hidden) {
    bar.classList.toggle('is-collapsed', hidden);
    toggle.setAttribute('aria-expanded', hidden ? 'false' : 'true');
    toggle.setAttribute('aria-label', hidden ? 'Show sponsors' : 'Hide sponsors');
    toggle.title = hidden ? 'Show sponsors' : 'Hide sponsors';
    toggle.innerHTML = hidden ? '<i class="bi bi-chevron-up"></i>' : '<i class="bi bi-x-lg"></i>';
    try { hidden ? sessionStorage.setItem(KEY, '1') : sessionStorage.removeItem(KEY); } catch (e) { /* private mode */ }
    if (!hidden) layout();
  }

  toggle.addEventListener('click', () => setHidden(!bar.classList.contains('is-collapsed')));
  let hiddenBefore = false;
  try { hiddenBefore = sessionStorage.getItem(KEY) === '1'; } catch (e) { /* private mode */ }
  if (hiddenBefore) setHidden(true); else layout();
  document.fonts?.ready.then(fitTags);             // measured again once the ribbon's font has loaded

  let t;
  window.addEventListener('resize', () => { clearTimeout(t); t = setTimeout(() => { if (!bar.classList.contains('is-collapsed')) layout(); }, 150); });
  reduceMotion.addEventListener?.('change', layout);
})();
