/**
 * panel_mobile.js — Phone and tablet support for the admin, coordinator and member panels.
 *
 * 1. Menu: below 900px the sidebar is off-screen. This adds a ☰ button to the top
 *    bar that slides it in as a drawer (tap outside, ✕, Escape or a section closes it).
 * 2. Tables: on phones each table row is shown as a card (see admin_styles.css).
 *    Cards need each cell's column name, so this copies the header text onto every
 *    cell as data-label, again whenever a table is redrawn.
 */
(function () {
  'use strict';

  const MOBILE = window.matchMedia('(max-width: 900px)');

  // ── 1. Sidebar drawer ───────────────────────────────────────────────────
  function setupDrawer() {
    const sidebar = document.querySelector('.panel-sidebar');
    const topbar = document.querySelector('.panel-topbar');
    if (!sidebar || !topbar || document.getElementById('panelMenuBtn')) return;
    if (!sidebar.id) sidebar.id = 'panelSidebar';

    const btn = document.createElement('button');
    btn.id = 'panelMenuBtn';
    btn.type = 'button';
    btn.className = 'panel-menu-btn';
    btn.setAttribute('aria-label', 'Open menu');
    btn.setAttribute('aria-controls', sidebar.id);
    btn.setAttribute('aria-expanded', 'false');
    btn.innerHTML = '<i class="bi bi-list"></i>';
    topbar.insertBefore(btn, topbar.firstChild);

    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'sidebar-close-btn';
    close.setAttribute('aria-label', 'Close menu');
    close.innerHTML = '<i class="bi bi-x-lg"></i>';
    (sidebar.querySelector('.sidebar-brand') || sidebar).appendChild(close);

    const scrim = document.createElement('div');
    scrim.className = 'panel-scrim';
    document.body.appendChild(scrim);

    const set = open => {
      sidebar.classList.toggle('open', open);
      scrim.classList.toggle('show', open);
      document.body.classList.toggle('panel-drawer-open', open);
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) (sidebar.querySelector('.sidebar-link.active') || close).focus({ preventScroll: true });
    };
    btn.addEventListener('click', () => set(true));
    close.addEventListener('click', () => { set(false); btn.focus(); });
    scrim.addEventListener('click', () => set(false));
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && sidebar.classList.contains('open')) { set(false); btn.focus(); } });
    // Choosing a section closes the drawer so the section is visible.
    sidebar.addEventListener('click', e => { if (MOBILE.matches && e.target.closest('.sidebar-link[data-tab]')) set(false); });
    // Rotating or resizing to a wide screen: drop the drawer state.
    MOBILE.addEventListener?.('change', e => { if (!e.matches) set(false); });
  }

  // ── 2. Column names on table cells (for the phone card layout) ──────────
  function labelTable(table) {
    const heads = [...table.querySelectorAll('thead th')].map(th => th.textContent.trim());
    if (!heads.length) return;
    table.classList.add('cards-on-mobile');
    table.querySelectorAll('tbody tr').forEach(tr => {
      let col = 0;
      for (const td of tr.children) {
        const span = parseInt(td.getAttribute('colspan') || '1', 10) || 1;
        const label = span > 1 ? '' : (heads[col] || '');
        if (td.getAttribute('data-label') !== label) td.setAttribute('data-label', label);
        if (span > 1) td.classList.add('td-full');
        else if (/^actions?$/i.test(label) || td.classList.contains('action-btns')) td.classList.add('td-actions');
        col += span;
      }
    });
  }
  let queued = false;
  function labelAll() {
    if (queued) return;
    queued = true;
    requestAnimationFrame(() => { queued = false; document.querySelectorAll('table.data-table').forEach(labelTable); });
  }

  function start() {
    setupDrawer();
    labelAll();
    new MutationObserver(labelAll).observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
