/**
 * agenda_admin.js — Event agenda manager, shared by the admin and coordinator panels.
 *
 *   OTSAgenda.open(eventId)        opens the agenda manager for one event
 *   OTSAgenda.mountMainCard(el)    shows the "Main agenda QR" card inside el
 *
 * Organisers upload agenda images; guests scan a QR code that opens
 * agenda.php?e=<id>. The code points at the page, not the images, so images can
 * be replaced any time without reprinting it. See agenda_lib.php.
 */
(function () {
  'use strict';

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const $ = id => document.getElementById(id);

  async function call(action, data, query = '') {
    try {
      const opts = data instanceof FormData ? { method: 'POST', body: data }
        : data ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) }
        : { method: 'GET' };
      const r = await fetch('api.php?action=' + action + query, opts);
      const text = await r.text();
      try { return JSON.parse(text); }
      catch { return { success: false, error: r.status === 403 ? 'You don\'t have permission to manage agendas.' : 'The server sent an unexpected reply. Refresh the page and try again.' }; }
    } catch {
      return { success: false, error: 'Couldn\'t reach the server. Check your connection and try again.' };
    }
  }

  const qrSrc = (eventId, opts = '') => 'api.php?action=agenda_qr' + (eventId ? '&e=' + eventId : '') + opts;
  const signHref = eventId => 'agenda_sign.php' + (eventId ? '?e=' + eventId : '');

  function qrButtons(eventId) {
    return `
      <a class="btn-sm btn-outline" href="${qrSrc(eventId, '&format=png&download=1')}"><i class="bi bi-download"></i> PNG</a>
      <a class="btn-sm btn-outline" href="${qrSrc(eventId, '&format=svg&download=1')}" title="Sharp at any size, best for printing"><i class="bi bi-download"></i> SVG (print)</a>
      <a class="btn-sm btn-outline" href="${signHref(eventId)}" target="_blank" rel="noopener"><i class="bi bi-printer"></i> Print a sign</a>`;
  }

  function warnHtml(problem) {
    return problem
      ? `<div class="panel-alert alert-error agenda-warn"><strong>Don't print this code yet.</strong> ${esc(problem)}
         It will change when the site moves to ottawatamilsangam.com. This page shows the new code automatically after the move.</div>`
      : '';
  }

  // Shrink only very large images; agenda text needs to stay sharp.
  function compressImage(file, maxBytes = 9 * 1024 * 1024, maxDim = 3840) {
    return new Promise(resolve => {
      if (file.size <= maxBytes) { resolve(file); return; }
      const img = new Image();
      const url = URL.createObjectURL(file);
      img.onload = () => {
        URL.revokeObjectURL(url);
        let { width, height } = img;
        if (width > maxDim || height > maxDim) {
          const k = maxDim / Math.max(width, height);
          width = Math.round(width * k); height = Math.round(height * k);
        }
        const canvas = document.createElement('canvas');
        canvas.width = width; canvas.height = height;
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, width, height);   // PNG transparency → white, not black
        ctx.drawImage(img, 0, 0, width, height);
        let q = 0.92;
        const enc = () => canvas.toBlob(b => {
          if (!b) { resolve(file); return; }
          if (b.size <= maxBytes || q <= 0.5) resolve(new File([b], file.name.replace(/\.[^.]+$/, '.jpg'), { type: 'image/jpeg' }));
          else { q -= 0.1; enc(); }
        }, 'image/jpeg', q);
        enc();
      };
      img.onerror = () => { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }

  // ── Agenda manager (one event) ──────────────────────────────────────────
  let current = null;   // last get_event_agenda reply
  let replaceId = 0;
  let busy = false;

  function ensureModal() {
    if ($('agendaModal')) return;
    const m = document.createElement('div');
    m.id = 'agendaModal';
    m.className = 'panel-modal wide-modal agenda-modal';
    m.innerHTML = `
      <div class="panel-modal-inner">
        <button class="modal-close" type="button" data-agenda-close aria-label="Close"><i class="bi bi-x-lg"></i></button>
        <h3>Agenda: <span id="agTitle"></span></h3>
        <p class="section-hint">Upload the agenda as one or more images. Guests scan the QR code to see it on their phone.
          You can replace the images any time. The QR code stays the same.</p>
        <div id="agMsg" class="panel-alert" style="display:none"></div>
        <div class="agenda-grid">
          <div class="agenda-pages-col">
            <div class="multi-upload-zone" id="agDrop" tabindex="0" role="button" aria-label="Add agenda images">
              <i class="bi bi-cloud-upload"></i>
              <p>Drag &amp; drop agenda images or click to choose</p>
              <small>JPEG, PNG or WebP &middot; up to 20 pages &middot; shown in this order</small>
            </div>
            <input type="file" id="agFile" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" multiple hidden />
            <input type="file" id="agReplaceFile" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" hidden />
            <p id="agProgress" class="agenda-progress" hidden></p>
            <ol id="agPages" class="agenda-pages"></ol>
            <button type="button" class="btn-danger" id="agClear" hidden><i class="bi bi-trash"></i> Remove all pages</button>
          </div>
          <aside class="agenda-qr-col">
            <div id="agWarn"></div>
            <img id="agQr" class="agenda-qr" alt="QR code for this event's agenda" />
            <div class="agenda-link">
              <input type="text" id="agUrl" readonly aria-label="Agenda link" />
              <button type="button" class="btn-sm btn-outline" id="agCopy"><i class="bi bi-clipboard"></i> Copy</button>
            </div>
            <div class="agenda-actions" id="agActions"></div>
            <a class="agenda-open" id="agOpen" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open the agenda page</a>
            <div class="agenda-main-box" id="agMainBox"></div>
          </aside>
        </div>
        <div class="agenda-footer"><button type="button" class="btn-secondary" data-agenda-close>Done</button></div>
      </div>`;
    document.body.appendChild(m);

    m.querySelectorAll('[data-agenda-close]').forEach(b => b.addEventListener('click', close));
    const drop = $('agDrop'), file = $('agFile');
    drop.addEventListener('click', () => file.click());
    drop.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); file.click(); } });
    drop.addEventListener('dragover', e => { e.preventDefault(); drop.classList.add('drag-over'); });
    drop.addEventListener('dragleave', () => drop.classList.remove('drag-over'));
    drop.addEventListener('drop', e => {
      e.preventDefault(); drop.classList.remove('drag-over');
      if (e.dataTransfer.files.length) upload(Array.from(e.dataTransfer.files));
    });
    file.addEventListener('change', () => { if (file.files.length) upload(Array.from(file.files)); file.value = ''; });
    $('agReplaceFile').addEventListener('change', e => {
      const f = e.target.files[0]; e.target.value = '';
      if (f && replaceId) upload([f], replaceId);
    });
    $('agCopy').addEventListener('click', async () => {
      const input = $('agUrl');
      try { await navigator.clipboard.writeText(input.value); flash('Link copied.', true); }
      catch { input.select(); flash('Press Ctrl+C (or Cmd+C) to copy the selected link.', true); }
    });
    $('agClear').addEventListener('click', async () => {
      if (!current || busy) return;
      if (!confirm('Remove every page of this agenda? The QR code keeps working and will show "not posted yet" until you upload new pages.')) return;
      const d = await call('clear_agenda', { event_id: current.event.id });
      if (d.success) { current.images = []; renderPages(); refreshMain(); flash('All pages removed.', true); }
      else flash(d.error);
    });
    $('agPages').addEventListener('click', onPageAction);
  }

  function flash(text, ok = false) {
    const el = $('agMsg');
    el.className = 'panel-alert ' + (ok ? 'alert-success' : 'alert-error');
    el.textContent = text;
    el.style.display = 'block';
    clearTimeout(flash.t);
    if (ok) flash.t = setTimeout(() => { el.style.display = 'none'; }, 4000);
  }

  async function open(eventId) {
    ensureModal();
    $('agMsg').style.display = 'none';
    $('agTitle').textContent = 'Loading…';
    $('agPages').innerHTML = '';
    $('agendaModal').classList.add('active');
    $('modalBackdrop')?.classList.add('active');
    document.body.style.overflow = 'hidden';
    const d = await call('get_event_agenda', null, '&event_id=' + encodeURIComponent(eventId));
    if (!d.success) { $('agTitle').textContent = ''; flash(d.error || 'Couldn\'t load the agenda.'); return; }
    current = d;
    $('agTitle').textContent = d.event.title;
    $('agUrl').value = d.url;
    $('agOpen').href = d.url;
    $('agQr').src = qrSrc(d.event.id, '&format=png&size=500');
    $('agActions').innerHTML = qrButtons(d.event.id);
    $('agWarn').innerHTML = warnHtml(d.site_problem);
    renderPages();
    renderMainBox();
  }

  function close() {
    $('agendaModal')?.classList.remove('active');
    if (!document.querySelector('.panel-modal.active')) {
      $('modalBackdrop')?.classList.remove('active');
      document.body.style.overflow = '';
    }
  }

  function renderPages() {
    const list = $('agPages');
    const imgs = current?.images || [];
    $('agClear').hidden = imgs.length === 0;
    $('agDrop').classList.toggle('is-full', imgs.length >= (current?.max || 20));
    if (!imgs.length) {
      list.innerHTML = '<li class="agenda-empty">No pages yet. Guests who scan the code will see "The agenda hasn\'t been posted yet".</li>';
      return;
    }
    list.innerHTML = imgs.map((img, i) => `
      <li class="agenda-page" data-id="${img.id}">
        <a href="${esc(img.image_url)}" target="_blank" rel="noopener" class="agenda-thumb"><img src="${esc(img.image_url)}" alt="Agenda page ${i + 1}" loading="lazy" /></a>
        <span class="agenda-page-label">Page ${i + 1}</span>
        <span class="agenda-page-tools">
          <button type="button" class="btn-sm btn-outline" data-act="up" ${i === 0 ? 'disabled' : ''} title="Move up" aria-label="Move page ${i + 1} up"><i class="bi bi-arrow-up"></i></button>
          <button type="button" class="btn-sm btn-outline" data-act="down" ${i === imgs.length - 1 ? 'disabled' : ''} title="Move down" aria-label="Move page ${i + 1} down"><i class="bi bi-arrow-down"></i></button>
          <button type="button" class="btn-sm btn-outline" data-act="replace" title="Swap in a new image for this page"><i class="bi bi-arrow-repeat"></i> Replace</button>
          <button type="button" class="btn-sm btn-danger" data-act="delete" aria-label="Remove page ${i + 1}"><i class="bi bi-trash"></i></button>
        </span>
      </li>`).join('');
  }

  async function onPageAction(e) {
    const btn = e.target.closest('button[data-act]');
    if (!btn || busy) return;
    const id = +btn.closest('.agenda-page').dataset.id;
    const act = btn.dataset.act;
    if (act === 'replace') { replaceId = id; $('agReplaceFile').click(); return; }
    if (act === 'delete' && !confirm('Remove this page from the agenda?')) return;
    busy = true;
    const d = act === 'delete' ? await call('delete_agenda_image', { id })
      : await call('move_agenda_image', { id, direction: act === 'up' ? -1 : 1 });
    busy = false;
    if (d.success) { current.images = d.images; renderPages(); if (act === 'delete') refreshMain(); }
    else flash(d.error);
  }

  async function upload(files, replace = 0) {
    if (!current || busy) return;
    const ok = files.filter(f => /^image\/(jpeg|png|webp)$/.test(f.type) || /\.(jpe?g|png|webp)$/i.test(f.name));
    if (ok.length < files.length) flash('Only JPEG, PNG and WebP images can be used. Other files were skipped.');
    if (!ok.length) return;
    const room = (current.max || 20) - current.images.length;
    if (!replace && ok.length > room) {
      flash(room > 0 ? `Only ${room} more page${room === 1 ? '' : 's'} fit (20 at most). Choose fewer images.` : 'This agenda already has 20 pages. Remove one first.');
      return;
    }
    busy = true;
    const prog = $('agProgress');
    prog.hidden = false;
    let done = 0, failed = 0;
    for (const f of ok) {
      prog.textContent = replace ? 'Replacing the page…' : `Uploading ${done + 1} of ${ok.length}…`;
      const fd = new FormData();
      fd.append('event_id', current.event.id);
      if (replace) fd.append('replace_id', replace);
      fd.append('photo', await compressImage(f));
      const d = await call('upload_agenda_image', fd);
      if (d.success) { current.images = d.images; renderPages(); done++; }
      else { failed++; flash(`${f.name}: ${d.error || 'Upload failed.'}`); }
    }
    prog.hidden = true;
    busy = false;
    replaceId = 0;
    if (done && !failed) flash(replace ? 'Page replaced. Guests see the new image right away.' : `${done} page${done === 1 ? '' : 's'} added.`, true);
    refreshMain();
  }

  function renderMainBox() {
    const box = $('agMainBox');
    if (!current) { box.innerHTML = ''; return; }
    const ev = current.event;
    const passed = ev.event_date && ev.event_date < new Date().toLocaleDateString('en-CA', { timeZone: 'America/Toronto' });
    let html = '<h4><i class="bi bi-qr-code"></i> Main agenda QR</h4>';
    if (current.is_main) {
      html += `<p class="agenda-main-yes"><i class="bi bi-check-circle-fill"></i> The main code (the one you can reuse at every event) is showing this event${current.pinned ? ' because it\'s pinned' : ''}.</p>`;
      if (current.pinned) html += '<button type="button" class="btn-sm btn-outline" data-main="0">Unpin (pick automatically)</button>';
    } else if (!ev.is_published) {
      html += '<p>This event is hidden, so the main code can\'t show it. Publish the event first.</p>';
    } else if (passed) {
      html += '<p>This event has already happened, so the main code shows a newer one.</p>';
    } else {
      html += '<p>The main code is showing a different event right now.</p>' +
        `<button type="button" class="btn-sm btn-primary" data-main="${ev.id}">Show this event on the main code</button>`;
    }
    box.innerHTML = html;
    box.querySelector('[data-main]')?.addEventListener('click', async e => {
      const d = await call('agenda_set_main', { event_id: +e.currentTarget.dataset.main });
      if (!d.success) { flash(d.error); return; }
      const fresh = await call('get_event_agenda', null, '&event_id=' + ev.id);
      if (fresh.success) { current = fresh; renderMainBox(); }
      refreshMain();
      flash('Main agenda code updated.', true);
    });
  }

  // ── "Main agenda QR" card on the Events tab ─────────────────────────────
  const mounts = new Set();

  async function mountMainCard(el) {
    if (!el) return;
    mounts.add(el);
    const d = await call('agenda_main_status');
    if (!d.success) { el.innerHTML = ''; return; }
    const ev = d.event;
    const date = ev?.event_date ? ` (${esc(ev.event_date)})` : '';
    const now = {
      pinned: `Now showing: <strong>${esc(ev?.title)}</strong>${date}, pinned by an organiser.`,
      next: `Now showing: <strong>${esc(ev?.title)}</strong>${date}, the next event with an agenda.`,
      latest: `Now showing: <strong>${esc(ev?.title)}</strong>${date}. No upcoming event has an agenda yet, so it shows the most recent one.`,
      none: 'No event has an agenda yet. Use the <strong>Agenda</strong> button on an event to add one.',
    }[d.reason] || '';
    el.innerHTML = `
      <div class="panel-card agenda-main-card">
        <img class="agenda-main-qr" src="${qrSrc(0, '&format=png&size=400')}" alt="Main agenda QR code" />
        <div class="agenda-main-text">
          <h3><i class="bi bi-qr-code"></i> Main agenda QR</h3>
          <p>One code for every event: print it once and reuse it. It always opens the agenda of the next event.</p>
          <p class="agenda-main-now">${now}</p>
          ${warnHtml(d.site_problem)}
          <div class="agenda-actions">${qrButtons(0)}
            <a class="btn-sm btn-outline" href="${esc(d.url)}" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open</a>
          </div>
        </div>
      </div>`;
  }

  // After pages change, the main code may now (or no longer) show this event:
  // update the Events tab card and, if the manager is open, its main-code section.
  async function refreshMain() {
    mounts.forEach(el => mountMainCard(el));
    if (current && $('agendaModal')?.classList.contains('active')) {
      const d = await call('get_event_agenda', null, '&event_id=' + current.event.id);
      if (d.success) { current.is_main = d.is_main; current.pinned = d.pinned; renderMainBox(); }
    }
  }

  window.OTSAgenda = { open, close, mountMainCard, refreshMain };

  const mountAll = () => document.querySelectorAll('[data-agenda-main]').forEach(mountMainCard);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountAll);
  else mountAll();
})();
