/**
 * member_details.js — A member's membership at a glance, for the admin and coordinator panels.
 *
 *   OTSMembers.nameCell(u)                       the name as a button, with "+3 family members" under it
 *   OTSMembers.bind(container, id => row, opts)  hover (or keyboard focus) on a name: a card with the
 *                                                primary member, plan, validity and family; click: details
 *   OTSMembers.open(id, { canEdit, onChange })   the details pop-up: every membership with its family,
 *                                                and (canEdit) correcting the family names
 *
 * A row is one account from get_users / get_members_list, with its current membership in the cur_*
 * fields. The account holder is the primary member; family members are the "Additional Family Member"
 * names from the Zeffy membership form (or as corrected by an organiser).
 */
(function () {
  'use strict';

  const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  const el = (tag, cls, text) => { const e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; };
  const fullName = u => ((u.first_name || '') + ' ' + (u.last_name || '')).trim();
  const parse = j => { try { const a = JSON.parse(j || '[]'); return Array.isArray(a) ? a.filter(n => String(n).trim()) : []; } catch (e) { return []; } };

  async function call(action, data) {
    const r = await fetch('api.php?action=' + action, data
      ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) }
      : { method: 'GET' });
    try { return await r.json(); } catch (e) { return { success: false, error: 'The server didn\'t answer properly. Please try again.' }; }
  }

  // ── What a list row says about its membership ─────────────────────────────
  function summary(u) {
    const status = u.membership_status || 'none';
    return {
      name: fullName(u),
      memberId: u.membership_number || '',
      status,
      plan: u.cur_plan || '',
      from: u.cur_started || '',
      until: (status === 'active' && u.membership_expiry) || u.cur_expires || u.membership_expiry || '',
      family: parse(u.cur_family),
    };
  }

  // "Valid 2026-09-12 to 2027-09-12" / "Expired on 2026-09-12" / "No membership"
  function validity(s) {
    if (s.status === 'active') return s.until ? (s.from ? `Valid ${s.from} to ${s.until}` : `Valid until ${s.until}`) : 'Active';
    if (s.status === 'expired') return s.until ? `Expired on ${s.until}` : 'Expired';
    return 'No membership';
  }

  function nameCell(u) {
    const f = summary(u).family;
    return `<button type="button" class="member-name-link" data-member-id="${+u.id}" aria-haspopup="dialog">${esc(fullName(u))}</button>`
      + (f.length ? `<span class="member-family-count"><i class="bi bi-people"></i> +${f.length} family member${f.length === 1 ? '' : 's'}</span>` : '');
  }

  // ── Hover card ────────────────────────────────────────────────────────────
  let card = null, showTimer = null, hideTimer = null;
  function cardFor(u) {
    const s = summary(u);
    const c = el('div', 'member-hovercard');
    c.setAttribute('role', 'tooltip');
    const head = el('div', 'mh-head');
    head.appendChild(el('span', 'mh-label', 'Primary member'));
    head.appendChild(el('strong', '', s.name));
    if (s.memberId) head.appendChild(el('span', 'mh-id', s.memberId));
    c.appendChild(head);
    const v = el('div', 'mh-validity mh-' + s.status);
    v.appendChild(el('i', 'bi bi-' + (s.status === 'active' ? 'patch-check' : 'calendar-x')));
    v.appendChild(document.createTextNode(' ' + validity(s) + (s.plan ? ' · ' + s.plan : '')));
    c.appendChild(v);
    if (s.family.length) {
      c.appendChild(el('span', 'mh-label', 'Family members'));
      const ol = el('ol', 'mh-family');
      s.family.forEach(n => ol.appendChild(el('li', '', n)));
      c.appendChild(ol);
    } else {
      c.appendChild(el('span', 'mh-none', s.status === 'none' ? '' : 'No family members listed'));
    }
    c.appendChild(el('span', 'mh-hint', 'Click the name for full details'));
    return c;
  }
  function showCard(target, u) {
    hideCard();
    card = cardFor(u);
    document.body.appendChild(card);
    const r = target.getBoundingClientRect(), w = card.offsetWidth, h = card.offsetHeight;
    let left = Math.min(Math.max(8, r.left), innerWidth - w - 8);
    let top = r.bottom + 8;
    if (top + h > innerHeight - 8) top = Math.max(8, r.top - h - 8);   // no room below: show above
    card.style.left = left + scrollX + 'px';
    card.style.top = top + scrollY + 'px';
  }
  function hideCard() { if (card) { card.remove(); card = null; } }

  function bind(container, lookup, opts = {}) {
    if (!container || container.dataset.membersBound) return;
    container.dataset.membersBound = '1';
    const target = e => e.target.closest && e.target.closest('.member-name-link');
    const enter = e => {
      const t = target(e); if (!t) return;
      clearTimeout(hideTimer); clearTimeout(showTimer);
      const u = lookup(+t.dataset.memberId);
      if (u) showTimer = setTimeout(() => showCard(t, u), e.type === 'focusin' ? 0 : 250);
    };
    const leave = e => { if (!target(e)) return; clearTimeout(showTimer); hideTimer = setTimeout(hideCard, 80); };
    container.addEventListener('mouseover', enter);
    container.addEventListener('mouseout', leave);
    container.addEventListener('focusin', enter);
    container.addEventListener('focusout', leave);
    container.addEventListener('click', e => {
      // The whole name cell opens the details: on a phone that's a card row, an easier target than the name.
      const t = target(e) || (e.target.closest && e.target.closest('td')?.querySelector('.member-name-link'));
      if (!t) return;
      clearTimeout(showTimer); hideCard();
      open(+t.dataset.memberId, opts);
    });
  }
  window.addEventListener('scroll', hideCard, true);

  // ── Details pop-up ────────────────────────────────────────────────────────
  async function open(id, opts = {}) {
    const d = await call('get_member_details&id=' + encodeURIComponent(id));
    if (!d.success) { alert(d.error || 'Could not load this member.'); return; }
    const m = d.member, list = d.memberships || [];
    let changed = false;

    const wrap = el('div', 'ots-dialog member-details');
    wrap.setAttribute('role', 'dialog');
    wrap.setAttribute('aria-modal', 'true');
    wrap.setAttribute('aria-label', 'Membership details for ' + fullName(m));
    wrap.appendChild(el('div', 'ots-dialog-backdrop'));
    const box = el('div', 'panel-modal-inner ots-dialog-box md-box');
    const x = el('button', 'modal-close');
    x.type = 'button'; x.setAttribute('aria-label', 'Close'); x.innerHTML = '<i class="bi bi-x-lg"></i>';
    box.appendChild(x);

    // Primary member
    const head = el('div', 'md-head');
    head.appendChild(el('span', 'mh-label', 'Primary member'));
    head.appendChild(el('h3', 'md-name', fullName(m)));
    const facts = el('div', 'md-facts');
    [['bi-person-badge', m.membership_number], ['bi-envelope', m.email], ['bi-telephone', m.phone]].forEach(([icon, v]) => {
      if (!v) return;
      const f = el('span', 'md-fact'); f.appendChild(el('i', 'bi ' + icon)); f.appendChild(document.createTextNode(' ' + v)); facts.appendChild(f);
    });
    head.appendChild(facts);
    box.appendChild(head);

    const cur = list[0];
    const s = { status: m.membership_status || 'none', from: cur?.started_at || '', plan: cur?.tier_name || '',
                until: (m.membership_status === 'active' && m.membership_expiry) || cur?.expires_at || m.membership_expiry || '' };
    const vb = el('div', 'md-validity mh-' + s.status);
    vb.appendChild(el('span', 'mem-status-pill mem-status-pill-' + s.status, s.status));
    vb.appendChild(el('strong', '', validity(s)));
    if (s.plan) vb.appendChild(el('span', 'md-plan', s.plan));
    box.appendChild(vb);

    // Current membership's family
    const famSec = el('div', 'md-section');
    box.appendChild(famSec);
    function renderFamily() {
      famSec.innerHTML = '';
      const top = el('div', 'md-section-head');
      top.appendChild(el('h4', '', 'Family members'));
      if (cur && opts.canEdit) {
        const eb = el('button', 'btn-sm btn-outline', null);
        eb.type = 'button'; eb.innerHTML = '<i class="bi bi-pencil"></i> Edit';
        eb.addEventListener('click', () => editFamily());
        top.appendChild(eb);
      }
      famSec.appendChild(top);
      if (!cur) { famSec.appendChild(el('p', 'md-muted', 'No membership on record, so no family members.')); return; }
      if (cur.family.length) {
        const ol = el('ol', 'md-family');
        cur.family.forEach(n => ol.appendChild(el('li', '', n)));
        famSec.appendChild(ol);
      } else famSec.appendChild(el('p', 'md-muted', 'No additional family members listed.'));
      famSec.appendChild(el('p', 'md-source', cur.family_source === 'staff'
        ? 'Entered or corrected by an organiser.'
        : cur.family_source === 'zeffy' ? 'As given on the Zeffy membership form.' : ''));
    }
    function editFamily() {
      famSec.innerHTML = '';
      famSec.appendChild(el('h4', '', 'Family members'));
      famSec.appendChild(el('p', 'md-muted', 'Not including ' + fullName(m) + ', the primary member. Leave a box empty to remove that name.'));
      const rows = el('div', 'md-edit-rows');
      const addRow = (v = '') => {
        const i = el('input'); i.type = 'text'; i.maxLength = 80; i.value = v; i.placeholder = 'Full name';
        i.setAttribute('aria-label', 'Family member ' + (rows.children.length + 1));
        rows.appendChild(i); return i;
      };
      (cur.family.length ? cur.family : ['']).forEach(n => addRow(n));
      famSec.appendChild(rows);
      const add = el('button', 'btn-sm btn-outline'); add.type = 'button'; add.innerHTML = '<i class="bi bi-plus-lg"></i> Add another';
      add.addEventListener('click', () => addRow().focus());
      famSec.appendChild(add);
      const err = el('div', 'panel-alert alert-error'); err.hidden = true; famSec.appendChild(err);
      const actions = el('div', 'ots-dialog-actions');
      if (cur.family_source === 'staff' && /zeffy/i.test(cur.notes || '')) {
        const reset = el('button', 'btn-link md-reset', 'Use the names from Zeffy instead');
        reset.type = 'button';
        reset.addEventListener('click', () => save({ membership_id: cur.id, reset: true }));
        actions.appendChild(reset);
      }
      const cancel = el('button', 'btn-secondary', 'Cancel'); cancel.type = 'button';
      cancel.addEventListener('click', renderFamily);
      const ok = el('button', 'btn-primary', 'Save family members'); ok.type = 'button';
      ok.addEventListener('click', () => save({ membership_id: cur.id, names: [...rows.querySelectorAll('input')].map(i => i.value) }));
      actions.append(cancel, ok);
      famSec.appendChild(actions);
      rows.querySelector('input')?.focus();
      async function save(payload) {
        ok.disabled = true; ok.textContent = 'Saving…';
        const r = await call('set_family_members', payload);
        ok.disabled = false; ok.textContent = 'Save family members';
        if (!r.success) { err.textContent = r.error || 'Could not save.'; err.hidden = false; return; }
        cur.family = r.family; cur.family_source = r.family_source; changed = true;
        renderFamily();
      }
    }
    renderFamily();

    // Earlier memberships
    if (list.length > 1) {
      const hist = el('div', 'md-section');
      hist.appendChild(el('h4', '', 'Earlier memberships'));
      list.slice(1).forEach(h => {
        const row = el('div', 'md-hist');
        const line = el('div', 'md-hist-line');
        line.appendChild(el('strong', '', h.tier_name || 'Membership'));
        line.appendChild(el('span', '', `${h.started_at || '?'} to ${h.expires_at || '?'}`));
        line.appendChild(el('span', 'mem-status-pill mem-status-pill-' + h.status, h.status));
        row.appendChild(line);
        if (h.family.length) row.appendChild(el('div', 'md-hist-family', 'Family: ' + h.family.join(', ')));
        hist.appendChild(row);
      });
      box.appendChild(hist);
    }

    wrap.appendChild(box);
    const prevOverflow = document.body.style.overflow;
    const close = () => {
      document.removeEventListener('keydown', onKey, true);
      wrap.remove();
      document.body.style.overflow = prevOverflow;
      if (changed && opts.onChange) opts.onChange();
    };
    const onKey = e => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
    x.addEventListener('click', close);
    wrap.querySelector('.ots-dialog-backdrop').addEventListener('click', close);
    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(wrap);
    document.body.style.overflow = 'hidden';
    x.focus();
  }

  window.OTSMembers = { summary, validity, familyOf: u => summary(u).family, nameCell, bind, open };
})();
