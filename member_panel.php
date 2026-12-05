<?php
require_once __DIR__ . '/auth.php';
$user = requireLogin();

$isMember = isActiveMember($user);
$summary  = membershipSummary(getDB(), $user);
$renewUrl = membershipRegisterUrl();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"/>
  <meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>My Dashboard | Ottawa Tamil Sangam</title>
  <link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png" />
  <link rel="icon" type="image/png" sizes="192x192" href="assets/favicon-192.png" />
  <link rel="apple-touch-icon" href="assets/apple-touch-icon.png" />
  <link rel="stylesheet" href="<?= asset('styles.css') ?>"/>
  <link rel="stylesheet" href="<?= asset('admin_styles.css') ?>"/>
  <script src="<?= asset('dates.js') ?>"></script>
  <script src="<?= asset('panel_mobile.js') ?>"></script>
  <script src="<?= asset('panel_confirm.js') ?>"></script>
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"/>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Cormorant+Garamond:wght@500;600;700&family=Baloo+Thambi+2:wght@400;500;600;700&family=Cinzel:wght@600;700&display=swap" rel="stylesheet"/>
</head>
<body class="panel-body">

<div class="panel-layout">

  <!-- ── Sidebar ─────────────────────────────────────────────────────────── -->
  <aside class="panel-sidebar">
    <div class="sidebar-brand">
      <a href="index.php" class="sidebar-home" title="Go to the website">
        <img src="assets/ots_logo_256.webp" alt="Ottawa Tamil Sangam website" onerror="this.style.display='none'" class="sidebar-logo"/>
        <span>OTS</span>
      </a>
      <button class="sidebar-collapse-btn" id="sidebarToggle" type="button" aria-label="Collapse or expand the menu" title="Collapse or expand the menu"><i class="bi bi-chevron-double-left"></i></button>
    </div>
    <nav class="sidebar-nav">
      <a href="#" class="sidebar-link active" data-tab="overview"><i class="bi bi-grid-1x2"></i> Overview</a>
      <a href="#" class="sidebar-link" data-tab="membership"><i class="bi bi-award"></i> My Membership</a>
      <a href="#" class="sidebar-link" data-tab="profile"><i class="bi bi-person-circle"></i> My Profile</a>
      <a href="#" class="sidebar-link" data-tab="tickets"><i class="bi bi-ticket-perforated"></i> My Tickets</a>
      <a href="#" class="sidebar-link" data-tab="events"><i class="bi bi-calendar-event"></i> Upcoming Events</a>
    </nav>
    <div class="sidebar-footer">
      <a href="index.php" class="sidebar-link"><i class="bi bi-house"></i> Back to Site</a>
      <a href="#" id="logoutBtn" class="sidebar-link logout"><i class="bi bi-box-arrow-right"></i> Log Out</a>
    </div>
  </aside>

  <!-- ── Main ────────────────────────────────────────────────────────────── -->
  <main class="panel-main">
    <header class="panel-topbar">
      <div>
        <h1 class="panel-title">My Dashboard</h1>
        <p class="panel-subtitle">Your membership and tickets</p>
      </div>
      <div class="topbar-user">
        <span class="user-avatar-lg"><?= e(strtoupper(mb_substr($user['first_name'], 0, 1))) ?></span>
        <div>
          <p class="topbar-name"><?= e($user['first_name'].' '.$user['last_name']) ?></p>
          <?php if ($isMember): ?>
          <span class="role-badge role-member"><i class="bi bi-award"></i> Member</span>
          <?php else: ?>
          <span class="role-badge role-non-member">Non-Member</span>
          <?php endif; ?>
          <?php if (!empty($user['membership_number'])): ?>
          <span class="member-id-chip" title="Your member ID">ID <?= e($user['membership_number']) ?></span>
          <?php endif; ?>
        </div>
      </div>
    </header>

    <!-- ── Overview Tab ──────────────────────────────────────────────────── -->
    <section class="tab-panel active" id="tab-overview">
      <?php if ($summary['state'] === 'ending'): ?>
      <div class="panel-alert alert-warn mem-notice">
        <i class="bi bi-exclamation-circle"></i>
        <span>Your membership ends <?= $summary['days_left'] === 0 ? 'today' : ($summary['days_left'] === 1 ? 'tomorrow' : 'in ' . (int)$summary['days_left'] . ' days') ?>, on <?= e(fmtDate($summary['expires'])) ?>.</span>
        <a href="<?= e($renewUrl) ?>" target="_blank" rel="noopener" class="btn-primary btn-sm">Renew Now</a>
      </div>
      <?php elseif ($summary['state'] === 'ended'): ?>
      <div class="panel-alert alert-warn mem-notice">
        <i class="bi bi-exclamation-circle"></i>
        <span>Your membership ended on <?= e(fmtDate($summary['expires'])) ?>.</span>
        <a href="<?= e($renewUrl) ?>" target="_blank" rel="noopener" class="btn-primary btn-sm">Renew Now</a>
      </div>
      <?php endif; ?>

      <div class="stats-row">
        <div class="stat-card-panel">
          <i class="bi bi-award stat-icon" aria-hidden="true"></i>
          <div>
            <p class="stat-num"><?= e($summary['plan'] ?: ($summary['state'] === 'none' ? 'None' : 'Member')) ?></p>
            <p class="stat-label">Membership Plan</p>
          </div>
        </div>
        <div class="stat-card-panel">
          <i class="bi bi-calendar2-check stat-icon" aria-hidden="true"></i>
          <div>
            <p class="stat-num"><?= e(fmtDate($summary['expires'], false, '-')) ?></p>
            <p class="stat-label"><?= $summary['state'] === 'ended' ? 'Ended' : 'Valid Until' ?></p>
          </div>
        </div>
        <div class="stat-card-panel">
          <i class="bi bi-person-vcard stat-icon" aria-hidden="true"></i>
          <div>
            <p class="stat-num"><?= e($user['membership_number'] ?: '-') ?></p>
            <p class="stat-label">Member ID</p>
          </div>
        </div>
      </div>

      <div class="panel-card">
        <h3>Recent Purchases</h3>
        <div id="recentTickets"><p class="loading-text">Loading…</p></div>
      </div>
    </section>

    <!-- ── Membership Tab ───────────────────────────────────────────────── -->
    <section class="tab-panel" id="tab-membership">
      <div class="panel-card" style="max-width:680px">
        <h3>My Membership</h3>
        <div id="membershipDetails"><p class="loading-text">Loading…</p></div>
      </div>
    </section>

    <!-- ── Profile Tab ───────────────────────────────────────────────────── -->
    <section class="tab-panel" id="tab-profile">
      <div class="panel-card" style="max-width:560px">
        <h3>Personal Information</h3>
        <div id="profileMsg" class="panel-alert" style="display:none"></div>
        <div class="form-row">
          <div class="form-group">
            <label for="pfFirstName">First Name</label>
            <input type="text" id="pfFirstName" value="<?= e($user['first_name']) ?>" disabled/>
          </div>
          <div class="form-group">
            <label for="pfLastName">Last Name</label>
            <input type="text" id="pfLastName" value="<?= e($user['last_name']) ?>" disabled/>
          </div>
        </div>
        <div class="form-group">
          <label for="pfEmail">Email</label>
          <input type="email" id="pfEmail" value="<?= e($user['email']) ?>" disabled/>
          <small class="field-note">To change your name or email, contact <a href="mailto:admin@ottawatamilsangam.com">admin@ottawatamilsangam.com</a>.</small>
        </div>
        <div class="form-group">
          <label for="pfPhone">Phone</label>
          <input type="tel" id="pfPhone" value="<?= e($user['phone'] ?? '') ?>" placeholder="613 555 0000" autocomplete="tel"/>
        </div>
        <hr style="margin:20px 0;border-color:var(--border)"/>
        <h4 style="margin-bottom:12px">Change Password</h4>
        <div class="form-group">
          <label for="pfPassword">New Password <small>(leave blank to keep your current one)</small></label>
          <input type="password" id="pfPassword" placeholder="At least 8 characters" autocomplete="new-password"/>
        </div>
        <button class="btn-primary" id="saveProfile">Save Changes</button>
      </div>
      <?php if (!isAdmin($user)): ?>
      <div class="panel-card danger-card" style="max-width:560px">
        <h3>Delete Account</h3>
        <p>Permanently deletes your account and its history. We'll email you a link to confirm.</p>
        <button class="btn-outline btn-outline-danger" id="deleteMyAccount" type="button"><i class="bi bi-person-x"></i> Delete My Account…</button>
      </div>
      <?php endif; ?>
    </section>

    <!-- ── Tickets Tab (Zeffy) ───────────────────────────────────────────── -->
    <section class="tab-panel" id="tab-tickets">
      <div class="panel-card">
        <div class="panel-card-header">
          <h3>My Tickets &amp; Purchases</h3>
          <button class="btn-primary btn-sm" id="syncZeffyBtn"><i class="bi bi-arrow-repeat"></i> Check for New Purchases</button>
        </div>
        <div id="zeffySyncInfo" style="display:none" class="zeffy-sync-info"></div>
        <div id="zeffySyncMsg" class="panel-alert" style="display:none;margin-bottom:12px"></div>
        <div id="allTickets"><p class="loading-text">Loading…</p></div>
        <div id="zeffyEmailNote" style="display:none" class="zeffy-email-note">
          <p><i class="bi bi-info-circle"></i> Bought with a different email?
            <input type="email" id="zeffyAltEmail" placeholder="that email address" aria-label="Email used on Zeffy" style="margin:0 8px;padding:5px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:.85rem"/>
            <button class="btn-sm btn-outline" id="saveZeffyEmail">Add It</button>
          </p>
          <p id="zeffyLinkStatus" style="font-size:.85rem;margin-top:6px;display:none"></p>
        </div>
      </div>
    </section>

    <!-- ── Events Tab ────────────────────────────────────────────────────── -->
    <section class="tab-panel" id="tab-events">
      <div class="panel-card">
        <h3>Upcoming Events</h3>
        <?php if (!$isMember): ?>
        <p class="section-hint"><a href="membership.php" style="color:var(--gold,#d4a73a);font-weight:600">Become a member</a> for member prices.</p>
        <?php endif; ?>
        <div id="eventsList" class="events-grid-panel">
          <p class="loading-text">Loading…</p>
        </div>
      </div>
    </section>

  </main>
</div>


<script>
const API = 'api.php';
const RENEW_URL = <?= json_encode($renewUrl) ?>;
const EVENT_DEFAULT_IMAGE = <?= json_encode(EVENT_DEFAULT_IMAGE) ?>;
let siteTicketsData = []; // registered with the site's own "Register" button

async function api(action, data = null) {
  const opts = data
    ? { method: 'POST', headers: {'Content-Type':'application/json'}, body: JSON.stringify(data) }
    : { method: 'GET' };
  const r = await fetch(`${API}?action=${action}`, opts);
  return r.json();
}

// ── Tab switching ─────────────────────────────────────────────────────────
document.querySelectorAll('.sidebar-link[data-tab]').forEach(link => {
  link.addEventListener('click', e => {
    e.preventDefault();
    const tab = link.dataset.tab;
    document.querySelectorAll('.sidebar-link').forEach(l => l.classList.remove('active'));
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    link.classList.add('active');
    document.getElementById('tab-' + tab)?.classList.add('active');
    if (tab === 'tickets')    loadTickets();
    if (tab === 'events')     loadEvents();
    if (tab === 'membership') loadMembership();
  });
});

const money = (n, cur) => (cur && cur !== 'CAD' ? cur + ' ' : '') + '$' + parseFloat(n || 0).toFixed(2);

// ── Overview: the latest purchases ────────────────────────────────────────
async function loadOverview() {
  const el = document.getElementById('recentTickets');
  const [zd, sd] = await Promise.all([api('zeffy_get_tickets'), api('get_my_tickets')]);
  const zeffy = zd.success ? (zd.purchases || []) : [];
  const site  = sd.success ? (sd.tickets || []) : [];
  if (zeffy.length) {
    el.innerHTML = purchasesTable(zeffy.slice(0, 5));
  } else if (site.length) {
    el.innerHTML = siteTicketsTable(site.slice(0, 5));
  } else {
    el.innerHTML = `<p class="empty-state">No purchases yet. <a href="events.php" style="color:var(--gold,#d4a73a);font-weight:600">See upcoming events</a></p>`;
  }
}

function purchasesTable(rows) {
  return `<table class="data-table"><thead><tr><th>Event</th><th>Ticket</th><th>Qty</th><th>Amount</th><th>Date</th></tr></thead>
    <tbody>${rows.map(t => `
      <tr>
        <td><strong>${esc(t.form_title)}</strong></td>
        <td>${esc(t.ticket_type || 'General')}</td>
        <td>${+t.quantity || 1}</td>
        <td>${money(t.amount, t.currency)}</td>
        <td>${esc(otsDate(t.bought_at))}</td>
      </tr>`).join('')}
    </tbody></table>`;
}

function siteTicketsTable(rows) {
  return `<table class="data-table"><thead><tr><th>Event</th><th>Type</th><th>Qty</th><th>Total</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>${rows.map(t => `
      <tr>
        <td><strong>${esc(t.title || 'Event')}</strong>${t.event_date ? `<br><small>${esc(otsDate(t.event_date))}</small>` : ''}</td>
        <td>${esc(t.ticket_type || 'Regular')}</td>
        <td>${+t.quantity || 1}</td>
        <td>${money(t.total_price)}</td>
        <td><span class="status-badge status-${esc((t.status || 'active').toLowerCase())}">${esc(t.status || 'active')}</span></td>
        <td>${esc(otsDate(otsUtc(t.purchase_date)))}</td>
      </tr>`).join('')}
    </tbody></table>`;
}

// ── My Tickets ────────────────────────────────────────────────────────────
let zeffyLinked = null; // confirmed second email, if any

async function loadTickets() {
  const [d, site] = await Promise.all([api('zeffy_get_tickets'), api('get_my_tickets')]);
  siteTicketsData = site.tickets || [];
  document.getElementById('zeffyEmailNote').style.display = 'block';
  if (!d.success) {
    document.getElementById('allTickets').innerHTML = '<p class="empty-state">Couldn\'t load your purchases. Try "Check for New Purchases".</p>';
    return;
  }
  showSynced(d.synced_at);
  zeffyLinked = d.zeffy_email || null;
  showZeffyLinkStatus(zeffyLinked, d.zeffy_email_pending);
  renderTickets(d.purchases || []);
}

function showSynced(when) {
  const el = document.getElementById('zeffySyncInfo');
  if (!when) { el.style.display = 'none'; return; }
  el.style.display = 'flex';
  el.innerHTML = `<i class="bi bi-clock"></i> Updated ${esc(otsDateTime(otsUtc(when)))}`;
}

function showZeffyLinkStatus(linked, pending) {
  const el = document.getElementById('zeffyLinkStatus');
  const parts = [];
  if (linked) parts.push(`<i class="bi bi-patch-check-fill" style="color:#16a34a"></i> Also showing purchases from <strong>${esc(linked)}</strong>`);
  if (pending) parts.push(`<i class="bi bi-hourglass-split" style="color:#d97706"></i> Check <strong>${esc(pending)}</strong> for a link to confirm it's yours.`);
  el.innerHTML = parts.join('<br>');
  el.style.display = parts.length ? 'block' : 'none';
}

function renderTickets(purchases) {
  const el = document.getElementById('allTickets');
  const site = siteTicketsData.length ? `<h4 style="margin:24px 0 10px">Registered on this website</h4>${siteTicketsTable(siteTicketsData)}` : '';
  if (!purchases.length) {
    el.innerHTML = (siteTicketsData.length ? '' : '<p class="empty-state">No purchases found for your email yet.</p>') + site;
    return;
  }
  el.innerHTML = `<table class="data-table">
    <thead><tr><th>Event</th><th>Ticket</th><th>Qty</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>${purchases.map(p => `
      <tr>
        <td><strong>${esc(p.form_title)}</strong></td>
        <td>${esc(p.ticket_type || 'General')}</td>
        <td>${+p.quantity || 1}</td>
        <td>${money(p.amount, p.currency)}</td>
        <td><span class="status-badge status-${esc((p.status || '').toLowerCase())}">${esc(p.status || 'completed')}</span></td>
        <td>${esc(otsDate(p.bought_at))}</td>
      </tr>`).join('')}
    </tbody></table>
    <p class="table-footer">${purchases.length} purchase${purchases.length !== 1 ? 's' : ''}</p>` + site;
}

document.getElementById('syncZeffyBtn')?.addEventListener('click', async () => {
  const btn = document.getElementById('syncZeffyBtn');
  const msg = document.getElementById('zeffySyncMsg');
  btn.disabled = true;
  btn.innerHTML = '<i class="bi bi-arrow-repeat spin"></i> Checking…';
  let d;
  try { d = await api('zeffy_sync_tickets', {}); } catch { d = { success: false }; }
  msg.style.display = 'block';
  if (d.success) {
    msg.className = 'panel-alert alert-success';
    msg.textContent = d.count ? `Up to date: ${d.count} purchase${d.count !== 1 ? 's' : ''}.` : 'Up to date. No purchases found yet.';
    renderTickets(d.purchases || []);
    showSynced(d.synced_at);
  } else {
    msg.className = 'panel-alert alert-error';
    msg.textContent = d.error || 'Couldn\'t check right now. Please try again later.';
  }
  btn.disabled = false;
  btn.innerHTML = '<i class="bi bi-arrow-repeat"></i> Check for New Purchases';
  setTimeout(() => { msg.style.display = 'none'; }, 6000);
});

document.getElementById('saveZeffyEmail')?.addEventListener('click', async () => {
  const email = document.getElementById('zeffyAltEmail')?.value?.trim();
  if (!email) return;
  const d = await api('zeffy_update_user_email', { zeffy_email: email });
  const msg = document.getElementById('zeffySyncMsg');
  msg.className = d.success ? 'panel-alert alert-success' : 'panel-alert alert-error';
  msg.textContent = d.success ? d.message : (d.error || 'Couldn\'t send the confirmation link.');
  msg.style.display = 'block';
  if (d.confirm_sent) {
    document.getElementById('zeffyAltEmail').value = '';
    showZeffyLinkStatus(zeffyLinked, d.pending);
  }
});

// ── Upcoming events ───────────────────────────────────────────────────────
async function loadEvents() {
  const d = await api('get_events&upcoming=1');
  const events = d.events || [];
  const el = document.getElementById('eventsList');
  if (!events.length) { el.innerHTML = '<p class="empty-state">No upcoming events right now.</p>'; return; }
  el.innerHTML = events.map(ev => `
    <div class="event-card-panel">
      <img src="${esc(ev.image_path || EVENT_DEFAULT_IMAGE)}" class="event-card-img" alt="${esc(ev.title)}" onerror="this.onerror=null;this.src=EVENT_DEFAULT_IMAGE"/>
      <div class="event-card-body">
        <h4><a href="events.php?id=${+ev.id}">${esc(ev.title)}</a></h4>
        ${ev.title_tamil ? `<p class="event-tamil">${esc(ev.title_tamil)}</p>` : ''}
        <p class="event-meta"><i class="bi bi-calendar3"></i> ${esc(otsDate(ev.event_date, 'Date to be announced'))}${ev.event_time ? ' · ' + esc(ev.event_time) : ''}</p>
        ${ev.location ? `<p class="event-meta"><i class="bi bi-geo-alt"></i> ${esc(ev.location)}</p>` : ''}
        ${+ev.member_price ? `<div class="event-prices"><span class="price-member"><i class="bi bi-award"></i> Member: $${parseFloat(ev.member_price).toFixed(2)}</span></div>` : ''}
        ${ev.ticket_url ? `<div style="margin-top:12px"><a href="${esc(ev.ticket_url)}" target="_blank" rel="noopener" class="btn-primary btn-sm"><i class="bi bi-ticket-perforated"></i> Get Tickets</a></div>` : ''}
      </div>
    </div>`).join('');
}

// ── My Membership ─────────────────────────────────────────────────────────
async function loadMembership() {
  const el = document.getElementById('membershipDetails');
  const d = await api('get_my_membership');
  const m = d.membership, s = d.summary || {};

  if (!m) {
    el.innerHTML = `
      <p style="color:#4b5563">You don't have a membership.</p>
      <div style="margin-top:16px;display:flex;gap:12px;flex-wrap:wrap">
        <a href="membership.php" class="btn-primary" style="text-decoration:none"><i class="bi bi-award"></i> Become a Member</a>
        <a href="membership.php#zeffyVerifyBox" class="btn-outline" style="text-decoration:none">Already Paid?</a>
      </div>`;
    return;
  }

  const ended = s.state === 'ended';
  el.innerHTML = `
    <div class="mem-status-row">
      ${ended
        ? `<span class="mem-status-badge" style="background:#fef2f2;color:#991b1b;border:1.5px solid #fecaca"><i class="bi bi-calendar-x"></i> Ended</span>`
        : `<span class="mem-status-badge active"><i class="bi bi-award"></i> Active</span>`}
    </div>
    <div class="mem-detail-grid">
      <div class="mem-detail-item"><label>Member ID</label><strong>${esc(s.member_id || '-')}</strong></div>
      <div class="mem-detail-item"><label>Plan</label><strong>${esc(m.tier_name || 'Membership')}</strong></div>
      <div class="mem-detail-item"><label>Paid</label><strong>$${parseFloat(m.price_paid || 0).toFixed(2)}</strong></div>
      <div class="mem-detail-item"><label>Started</label><strong>${esc(otsDate(m.started_at))}</strong></div>
      <div class="mem-detail-item"><label>${ended ? 'Ended' : 'Valid Until'}</label><strong>${esc(otsDate(m.expires_at))}</strong></div>
    </div>
    <div class="mem-family">
      <h4 style="margin:22px 0 4px">Who's Covered</h4>
      ${familyListHtml(d.primary, m.family)}
    </div>
    ${(d.history || []).length ? `<div class="mem-history"><h4>Earlier Memberships</h4>
      <table class="data-table"><thead><tr><th>Plan</th><th>Started</th><th>Ended</th><th>Family</th></tr></thead>
      <tbody>${d.history.map(h => `<tr><td>${esc(h.tier_name || 'Membership')}</td><td>${esc(otsDate(h.started_at))}</td><td>${esc(otsDate(h.expires_at))}</td>
        <td>${h.family.length ? h.family.map(esc).join(', ') : '-'}</td></tr>`).join('')}</tbody></table></div>` : ''}
    <p style="font-size:.9rem;color:#4b5563;margin-top:18px"><i class="bi bi-arrow-repeat"></i>
      To renew, <a href="${esc(RENEW_URL)}" target="_blank" rel="noopener" style="color:var(--maroon,#6b0f1a);font-weight:600">buy your membership on Zeffy</a>.
      Questions? <a href="mailto:admin@ottawatamilsangam.com" style="color:var(--maroon,#6b0f1a)">admin@ottawatamilsangam.com</a></p>`;
}

function familyListHtml(primary, family) {
  const initial = n => esc((String(n).trim()[0] || '?').toUpperCase());
  return `<ul class="family-list">
      <li><span class="fam-avatar">${initial(primary)}</span><strong>${esc(primary)}</strong><small>You</small></li>
      ${(family || []).map(n => `<li><span class="fam-avatar">${initial(n)}</span>${esc(n)}<small>Family member</small></li>`).join('')}
    </ul>
    <p class="family-note">Name missing or wrong? Email <a href="mailto:admin@ottawatamilsangam.com" style="color:var(--maroon,#6b0f1a)">admin@ottawatamilsangam.com</a>.</p>`;
}

// ── Profile: phone and password ───────────────────────────────────────────
document.getElementById('saveProfile')?.addEventListener('click', async () => {
  const btn = document.getElementById('saveProfile');
  btn.disabled = true; btn.textContent = 'Saving…';
  const d = await api('update_profile', {
    phone:        document.getElementById('pfPhone').value,
    new_password: document.getElementById('pfPassword').value,
  });
  const msg = document.getElementById('profileMsg');
  msg.className = d.success ? 'panel-alert alert-success' : 'panel-alert alert-error';
  msg.textContent = d.success ? 'Saved.' : (d.error || 'Couldn\'t save. Please try again.');
  msg.style.display = 'block';
  btn.disabled = false; btn.textContent = 'Save Changes';
  if (d.success) document.getElementById('pfPassword').value = '';
});

// ── Delete my account: password here, then confirm from the emailed link ─
document.getElementById('deleteMyAccount')?.addEventListener('click', async () => {
  let sentTo = '';
  const done = await OTSConfirm.open({
    title: 'Delete your account?',
    danger: true,
    points: [
      'Your details, membership and ticket history will be deleted.',
      'This can\'t be undone.',
      'It doesn\'t cancel or refund anything you bought on Zeffy.',
    ],
    password: 'Enter your password',
    confirmLabel: 'Email Me the Link',
    onConfirm: async ({ password }) => {
      const d = await api('request_account_deletion', { password });
      if (d.success) { sentTo = d.email; return null; }
      return d.error || 'That didn\'t work. Please try again.';
    },
  });
  if (!done) return;
  await OTSConfirm.open({
    title: 'Check your email',
    intro: `We sent a link to ${sentTo}. Open it within 24 hours to finish deleting your account.`,
    okOnly: true,
    confirmLabel: 'OK',
  });
});

// ── Log out ───────────────────────────────────────────────────────────────
document.getElementById('logoutBtn')?.addEventListener('click', async e => {
  e.preventDefault();
  const d = await (await fetch('api.php?action=logout', {method:'POST'})).json();
  if (d.success) window.location.href = d.redirect || 'index.php';
});

function esc(s) {
  const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML;
}

loadOverview();

// ── Collapsible sidebar ──────────────────────────────────────────────────
(function () {
  var KEY = 'otsSidebarCollapsed';
  var layout = document.querySelector('.panel-layout');
  var btn = document.getElementById('sidebarToggle');
  if (!layout || !btn) return;
  try { if (localStorage.getItem(KEY) === '1') layout.classList.add('collapsed'); } catch (e) {}
  btn.addEventListener('click', function () {
    layout.classList.toggle('collapsed');
    try { localStorage.setItem(KEY, layout.classList.contains('collapsed') ? '1' : '0'); } catch (e) {}
  });
})();
</script>
</body>
</html>
