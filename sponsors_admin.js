/**
 * sponsors_admin.js — Sponsor manager, shared by the admin and coordinator panels.
 * Mounts into any element with [data-sponsors-admin]. Server side: api.php
 * (get_sponsors_admin, save_sponsor, toggle_sponsor, move_sponsor, delete_sponsor).
 */
(function () {
  'use strict';

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const $ = id => document.getElementById(id);

  async function call(action, data) {
    try {
      const opts = data instanceof FormData ? { method: 'POST', body: data }
        : data ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) } : { method: 'GET' };
      const r = await fetch('api.php?action=' + action, opts);
      const text = await r.text();
      try { return JSON.parse(text); }
      catch { return { success: false, error: r.status === 403 ? 'You don\'t have permission to manage sponsors.' : 'The server sent an unexpected reply. Refresh the page and try again.' }; }
    } catch {
      return { success: false, error: 'Couldn\'t reach the server. Check your connection and try again.' };
    }
  }

  let root = null, state = { sponsors: [], tiers: [], today: '' }, editing = null, busy = false;
  const CUSTOM_MAX = 30;
  // Custom type: no sticker. Icon in the panel, the organiser's own label on the website.
  const tierIcon = (sticker, size) => sticker
    ? `<img src="${esc(sticker)}" alt="" width="${size}" height="${size}">`
    : `<span class="sp-custom-icon" style="width:${size}px;height:${size}px"><i class="bi bi-tag-fill"></i></span>`;
  const badgeHtml = s => s.sticker
    ? `<img class="sponsor-sticker" src="${esc(s.sticker)}" alt="${esc(s.tier_label)}" width="56" height="56">`
    : `<span class="sponsor-tag">${esc(s.tier_label)}</span>`;

  function msg(text, ok = false) {
    const el = root.querySelector('[data-sp-msg]');
    el.className = 'panel-alert ' + (ok ? 'alert-success' : 'alert-error');
    el.textContent = text;
    el.hidden = false;
    clearTimeout(msg.t);
    if (ok) msg.t = setTimeout(() => { el.hidden = true; }, 4000);
  }

  function mount(el) {
    root = el;
    el.innerHTML = `
      <div class="panel-card">
        <div class="panel-card-header">
          <h3><i class="bi bi-award"></i> Sponsors</h3>
          <button type="button" class="btn-primary" data-sp-add><i class="bi bi-plus-lg"></i> Add Sponsor</button>
        </div>
        <p class="section-hint">Shown along the bottom of every page and on the Sponsors page, highest tier first.</p>
        <div class="panel-alert" data-sp-msg hidden></div>
        <div data-sp-list><p class="loading-text">Loading…</p></div>
      </div>
      <div class="panel-card">
        <h3><i class="bi bi-eye"></i> Preview</h3>
        <p class="section-hint">How the strip looks on the website.</p>
        <div class="sp-preview" data-sp-preview></div>
      </div>`;
    el.querySelector('[data-sp-add]').addEventListener('click', () => openForm(null));
    el.querySelector('[data-sp-list]').addEventListener('click', onListClick);
    load();
  }

  async function load() {
    const d = await call('get_sponsors_admin');
    if (!d.success) { root.querySelector('[data-sp-list]').innerHTML = ''; msg(d.error || 'Couldn\'t load sponsors.'); return; }
    state = d;
    render();
  }

  function statusOf(s) {
    if (!+s.is_active) return ['Hidden', 'sp-pill-off'];
    if (s.ended) return ['Ended ' + s.show_until, 'sp-pill-ended'];
    return ['Shown', 'sp-pill-on'];
  }

  function render() {
    const list = root.querySelector('[data-sp-list]');
    if (!state.sponsors.length) {
      list.innerHTML = '<div class="sp-empty"><i class="bi bi-award"></i><p>No sponsors yet.</p></div>';
    } else {
      list.innerHTML = state.tiers.map(t => {
        const rows = state.sponsors.filter(s => s.tier === t.slug);
        if (!rows.length) return '';
        return `<div class="sp-tier">
          <h4 class="sp-tier-head">${tierIcon(t.sticker, 30)} ${esc(t.slug === 'custom' ? 'Custom (your own label)' : t.label)} <span class="sp-count">${rows.length}</span></h4>
          ${rows.map((s, i) => {
            const [label, cls] = statusOf(s);
            return `<div class="sp-row" data-id="${s.id}">
              <div class="sp-logo"><img src="${esc(s.logo_small)}" alt="${esc(s.name)} logo" loading="lazy"></div>
              <div class="sp-info">
                <strong>${esc(s.name)}</strong>${s.tier === 'custom' ? ` <span class="sp-custom-label">${esc(s.tier_label)}</span>` : ''}
                <span class="sp-meta">${s.website_url ? `<a href="${esc(s.website_url)}" target="_blank" rel="noopener">${esc(s.website_url.replace(/^https?:\/\//, ''))}</a>` : 'No website link'}${s.show_until ? ' · until ' + esc(s.show_until) : ''}</span>
              </div>
              <span class="sp-pill ${cls}">${esc(label)}</span>
              <div class="sp-actions">
                <button type="button" class="btn-sm btn-outline" data-act="up" ${i === 0 ? 'disabled' : ''} aria-label="Move ${esc(s.name)} up" title="Move up"><i class="bi bi-arrow-up"></i></button>
                <button type="button" class="btn-sm btn-outline" data-act="down" ${i === rows.length - 1 ? 'disabled' : ''} aria-label="Move ${esc(s.name)} down" title="Move down"><i class="bi bi-arrow-down"></i></button>
                <button type="button" class="btn-sm btn-outline" data-act="edit"><i class="bi bi-pencil"></i> Edit</button>
                <button type="button" class="btn-sm btn-outline" data-act="toggle">${+s.is_active ? '<i class="bi bi-eye-slash"></i> Hide' : '<i class="bi bi-eye"></i> Show'}</button>
                <button type="button" class="btn-sm btn-danger" data-act="delete" aria-label="Delete ${esc(s.name)}"><i class="bi bi-trash"></i></button>
              </div>
            </div>`;
          }).join('')}
        </div>`;
      }).join('');
    }
    renderPreview();
  }

  function renderPreview() {
    const shown = state.sponsors.filter(s => +s.is_active && !s.ended);
    const box = root.querySelector('[data-sp-preview]');
    if (!shown.length) { box.innerHTML = '<p class="sp-preview-empty">Nothing is shown on the website right now, so the strip is hidden.</p>'; return; }
    box.innerHTML = `<div class="sponsor-bar sponsor-bar-preview"><div class="sponsor-bar-inner">
      <p class="sponsor-bar-label"><span class="sponsor-bar-eyebrow">With thanks to</span><span class="sponsor-bar-title">Our Sponsors</span></p>
      <div class="sponsor-marquee is-static is-manual"><ul class="sponsor-track">
        ${shown.map(s => `<li class="sponsor-item"><span class="sponsor-card" title="${esc(s.name)} · ${esc(s.tier_label)}">
          <img class="sponsor-logo" src="${esc(s.logo_small)}" alt="${esc(s.name)}">
          ${badgeHtml(s)}</span></li>`).join('')}
      </ul></div></div></div>`;
    fitTags(box);
    document.fonts?.ready.then(() => fitTags(box));
  }

  // Same as in sponsor_strip.js: a long custom label shrinks to fit its ribbon (to 80%), then "…".
  function fitTags(scope) {
    scope.querySelectorAll('.sponsor-tag').forEach(t => {
      t.style.fontSize = '';
      const base = parseFloat(getComputedStyle(t).fontSize);
      for (let size = base; t.scrollWidth > t.clientWidth && size > base * 0.8;) {
        size -= 0.25;
        t.style.fontSize = size + 'px';
      }
    });
  }

  async function onListClick(e) {
    const btn = e.target.closest('button[data-act]');
    if (!btn || busy) return;
    const id = +btn.closest('.sp-row').dataset.id;
    const s = state.sponsors.find(x => +x.id === id);
    const act = btn.dataset.act;
    if (act === 'edit') { openForm(s); return; }
    if (act === 'delete' && !confirm(`Delete ${s.name}? Their logo is removed from the website and from photo storage.`)) return;
    busy = true;
    const d = act === 'delete' ? await call('delete_sponsor', { id })
      : act === 'toggle' ? await call('toggle_sponsor', { id, is_active: +s.is_active ? 0 : 1 })
      : await call('move_sponsor', { id, direction: act === 'up' ? -1 : 1 });
    busy = false;
    if (!d.success) { msg(d.error || 'That didn\'t work. Try again.'); return; }
    if (act === 'delete') msg(`${s.name} deleted.`, true);
    if (act === 'toggle') msg(+s.is_active ? `${s.name} is hidden from the website.` : `${s.name} is shown on the website.`, true);
    load();
  }

  // ── Add / edit form ─────────────────────────────────────────────────────
  function ensureModal() {
    if ($('sponsorModal')) return;
    const m = document.createElement('div');
    m.id = 'sponsorModal';
    m.className = 'panel-modal wide-modal';
    m.innerHTML = `
      <div class="panel-modal-inner">
        <button class="modal-close" type="button" data-sp-close aria-label="Close"><i class="bi bi-x-lg"></i></button>
        <h3 id="spFormTitle">Add Sponsor</h3>
        <div id="spFormMsg" class="panel-alert" style="display:none"></div>
        <form id="spForm" novalidate>
          <div class="form-group">
            <label for="spName">Sponsor name</label>
            <input type="text" id="spName" maxlength="120" required placeholder="e.g. TD Bank" />
          </div>
          <fieldset class="sp-tier-pick">
            <legend>Sponsor type</legend>
            <div class="sp-tier-grid" id="spTierGrid"></div>
          </fieldset>
          <div class="form-group" id="spCustomWrap" hidden>
            <label for="spCustom">Text shown on the logo</label>
            <input type="text" id="spCustom" maxlength="30" placeholder="e.g. Media Partner" />
            <small>Shown on the logo. Keep it short (30 characters at most).</small>
          </div>
          <div class="form-group">
            <label for="spLogo">Logo</label>
            <div class="sp-logo-pick">
              <div class="sp-logo-preview" id="spLogoPreview"><span>No logo yet</span></div>
              <div>
                <input type="file" id="spLogo" accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp" />
                <small>PNG with a transparent background looks best. JPEG, PNG or WebP, up to 10 MB.</small>
              </div>
            </div>
          </div>
          <div class="form-group">
            <label for="spAbout">About <small>(optional)</small></label>
            <textarea id="spAbout" rows="3" maxlength="400" placeholder="A line or two about the sponsor, shown on the Sponsors page"></textarea>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label for="spWebsite">Website link <small>(optional)</small></label>
              <input type="text" id="spWebsite" inputmode="url" placeholder="example.com" />
            </div>
            <div class="form-group">
              <label for="spUntil">Show until <small>(optional)</small></label>
              <input type="date" id="spUntil" />
            </div>
          </div>
          <label class="sp-check"><input type="checkbox" id="spActive" checked /> Show on the website</label>
          <div class="sp-form-foot">
            <button type="button" class="btn-secondary" data-sp-close>Cancel</button>
            <button type="submit" class="btn-primary" id="spSave"><i class="bi bi-check-lg"></i> Save</button>
          </div>
        </form>
      </div>`;
    document.body.appendChild(m);
    m.querySelectorAll('[data-sp-close]').forEach(b => b.addEventListener('click', closeForm));
    $('spLogo').addEventListener('change', () => {
      const f = $('spLogo').files[0];
      if (f) $('spLogoPreview').innerHTML = `<img src="${URL.createObjectURL(f)}" alt="New logo">`;
    });
    $('spForm').addEventListener('submit', save);
    $('spTierGrid').addEventListener('change', () => showCustom(true));
  }

  /** Show the label box only for the custom type. */
  function showCustom(focus) {
    const on = document.querySelector('input[name="spTier"]:checked')?.value === 'custom';
    $('spCustomWrap').hidden = !on;
    if (on && focus) $('spCustom').focus();
  }

  function formMsg(text) {
    const el = $('spFormMsg');
    el.className = 'panel-alert alert-error';
    el.textContent = text;
    el.style.display = text ? 'block' : 'none';
  }

  function openForm(s) {
    ensureModal();
    editing = s;
    formMsg('');
    $('spFormTitle').textContent = s ? 'Edit ' + s.name : 'Add Sponsor';
    $('spName').value = s?.name || '';
    $('spWebsite').value = s?.website_url || '';
    $('spAbout').value = s?.about || '';
    $('spUntil').value = s?.show_until || '';
    $('spActive').checked = s ? !!+s.is_active : true;
    $('spLogo').value = '';
    $('spLogoPreview').innerHTML = s ? `<img src="${esc(s.logo_small)}" alt="Current logo">` : '<span>No logo yet</span>';
    const current = s?.tier || 'gold';
    $('spTierGrid').innerHTML = state.tiers.map(t => `
      <label class="sp-tier-opt">
        <input type="radio" name="spTier" value="${esc(t.slug)}" ${t.slug === current ? 'checked' : ''}>
        ${tierIcon(t.sticker, 56)}
        <span>${esc(t.label.replace(/ Sponsor$/, ''))}</span>
      </label>`).join('');
    $('spCustom').value = s?.tier === 'custom' ? (s.custom_label || '') : '';
    showCustom(false);
    $('sponsorModal').classList.add('active');
    $('modalBackdrop')?.classList.add('active');
    document.body.style.overflow = 'hidden';
    setTimeout(() => $('spName').focus(), 50);
  }

  function closeForm() {
    $('sponsorModal')?.classList.remove('active');
    if (!document.querySelector('.panel-modal.active')) {
      $('modalBackdrop')?.classList.remove('active');
      document.body.style.overflow = '';
    }
  }

  async function save(e) {
    e.preventDefault();
    if (busy) return;
    const name = $('spName').value.trim();
    const tier = document.querySelector('input[name="spTier"]:checked')?.value;
    const file = $('spLogo').files[0];
    if (!name) { formMsg('Enter the sponsor\'s name.'); $('spName').focus(); return; }
    if (!tier) { formMsg('Choose a sponsor type.'); return; }
    const custom = $('spCustom').value.trim();
    if (tier === 'custom' && !custom) { formMsg('Enter the text to show on the logo, for example Media Partner.'); $('spCustom').focus(); return; }
    if (custom.length > CUSTOM_MAX) { formMsg(`Keep the label to ${CUSTOM_MAX} characters.`); $('spCustom').focus(); return; }
    if (!editing && !file) { formMsg('Add the sponsor\'s logo.'); $('spLogo').focus(); return; }
    if (file && file.size > 10 * 1024 * 1024) { formMsg('That logo is over 10 MB. Use a smaller image.'); return; }
    const fd = new FormData();
    if (editing) fd.append('id', editing.id);
    fd.append('name', name);
    fd.append('tier', tier);
    fd.append('custom_label', tier === 'custom' ? custom : '');
    fd.append('website_url', $('spWebsite').value.trim());
    fd.append('about', $('spAbout').value.trim());
    fd.append('show_until', $('spUntil').value);
    fd.append('is_active', $('spActive').checked ? '1' : '0');
    if (file) fd.append('logo', file);
    busy = true;
    const btn = $('spSave');
    btn.disabled = true;
    btn.innerHTML = file ? 'Uploading logo…' : 'Saving…';
    const d = await call('save_sponsor', fd);
    busy = false;
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-check-lg"></i> Save';
    if (!d.success) { formMsg(d.error || 'Couldn\'t save. Try again.'); return; }
    closeForm();
    msg(editing ? `${name} updated.` : `${name} added.${$('spActive').checked ? ' It\'s now on the website.' : ''}`, true);
    load();
  }

  const mountAll = () => document.querySelectorAll('[data-sponsors-admin]').forEach(mount);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountAll);
  else mountAll();
})();
