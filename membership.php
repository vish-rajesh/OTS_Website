<?php
include_once "header.php";
// $currentUser already set by header.php
$db = getDB();
// Cheapest first; plans at the same price keep the admins' order.
$pricingTiers  = $db->query("SELECT * FROM membership_tiers ORDER BY price ASC, display_order ASC, id ASC")->fetchAll();
$benefitPanels = $db->query("SELECT * FROM benefit_panels ORDER BY display_order ASC, id ASC")->fetchAll();
$registerUrl  = membershipRegisterUrl();
$summary      = $currentUser ? membershipSummary($db, $currentUser) : null;
$hasPlan      = $summary && in_array($summary['state'], ['active', 'ending'], true);
$upgrade      = isset($_GET['upgrade']);
// Senior plans: born this month 65 years ago or earlier (the age is reached during that month).
$seniorFrom   = (new DateTime('now', new DateTimeZone('America/Toronto')))->modify('-65 years')->format('F Y');
$family = [];
if ($hasPlan) {
  $st = $db->prepare("SELECT family_members FROM memberships WHERE id = " . currentMembershipSql('?'));
  $st->execute([$currentUser['id']]);
  $family = familyList($st->fetchColumn() ?: '[]');
}
?>

<main>
<?php if ($upgrade && !$hasPlan): ?>
<div class="container" style="padding-top:24px">
  <div class="panel-alert alert-info" style="display:flex;align-items:center;gap:12px;font-size:.95rem">
    <i class="bi bi-lock-fill" style="font-size:1.3rem"></i>
    <div>
      <strong>Member access required.</strong>
      Purchase a membership below to unlock your dashboard, member event pricing, and more.
    </div>
  </div>
</div>
<?php endif; ?>

<section class="page-hero" style="background-image:linear-gradient(rgba(107,15,26,.70),rgba(107,15,26,.70)),url('assets/OTS_pics/0X0A5467.jpg');background-position:center 30%">
  <div class="container">
    <h1>Become a Member!</h1>
    <div class="hero-subtitle"><?= getSiteContent('membership_hero_subtitle', '<p>Join our growing family and enjoy tons of benefits!</p>') ?></div>
  </div>
</section>

<div class="container">
  <?php if ($summary && $summary['state'] !== 'none'): ?>
  <!-- Signed in with a membership: where it stands -->
  <section class="my-mem-box<?= $summary['state'] === 'active' ? '' : ' my-mem-warn' ?>">
    <div>
      <p class="my-mem-title">
        <?php if ($summary['state'] === 'ended'): ?>Your membership has ended
        <?php else: ?>You're a member<?php endif; ?>
      </p>
      <p class="my-mem-meta">
        <?= e($summary['plan'] ?: 'Membership') ?>
        <?php if ($summary['expires']): ?> · <?= $summary['state'] === 'ended' ? 'Ended' : 'Valid until' ?> <?= e(fmtDate($summary['expires'])) ?><?php endif; ?>
        <?php if ($summary['member_id']): ?> · ID <?= e($summary['member_id']) ?><?php endif; ?>
      </p>
      <?php if ($family): ?><p class="my-mem-meta">Also covers: <?= e(implode(', ', $family)) ?></p><?php endif; ?>
      <?php if ($summary['state'] === 'ending'): ?>
      <p class="my-mem-warn-text"><i class="bi bi-exclamation-circle"></i> Ends <?= $summary['days_left'] === 0 ? 'today' : ($summary['days_left'] === 1 ? 'tomorrow' : 'in ' . (int)$summary['days_left'] . ' days') ?>.</p>
      <?php endif; ?>
    </div>
    <div class="my-mem-actions">
      <?php if ($summary['state'] !== 'active'): ?>
      <a href="<?= e($registerUrl) ?>" class="ws-btn ws-btn-gold" target="_blank" rel="noopener">Renew Now</a>
      <?php endif; ?>
      <a href="member_panel.php" class="ws-btn">My Dashboard <i class="bi bi-arrow-right"></i></a>
    </div>
  </section>
  <?php endif; ?>
  <section class="membership-benefits fade-in">
    <h2>Benefits</h2>
    <div class="membership-benefits-intro"><?= getSiteContent('membership_benefits_intro') ?></div>

    <div class="benefits-grid">
      <?php foreach ($benefitPanels as $bp): ?>
      <div class="benefit-card">
        <div class="benefit-icon"><i class="bi <?= e($bp['icon']) ?>"></i></div>
        <h3><?= e($bp['title']) ?></h3>
        <?= $bp['content'] ?>
      </div>
      <?php endforeach; ?>
      <?php if (empty($benefitPanels)): ?>
      <p style="color:#6b7280;text-align:center;grid-column:1/-1;padding:24px 0">No benefit panels added yet.</p>
      <?php endif; ?>
    </div>

    <div class="membership-note">
      <i class="bi bi-info-circle"></i>
      <div><?= getSiteContent('membership_note') ?></div>
    </div>

    <?php if (isAdmin($currentUser)): ?>
    <div class="content-edit-bar">
      <i class="bi bi-pencil-square"></i>
      <span>Benefit panels are manageable by admins.</span>
      <a href="admin_panel.php?tab=pricing" class="btn-edit-content">Manage Benefits →</a>
    </div>
    <?php endif; ?>

    <div class="section-divider-otsb5" aria-hidden="true"></div>

    <section class="membership-pricing fade-in">
      <h2>Membership Fees</h2>
      <div class="membership-pricing-intro"><?= getSiteContent('membership_pricing_intro') ?></div>

      <div class="pricing-grid">
        <?php foreach ($pricingTiers as $tier): ?>
        <div class="pricing-card <?= $tier['is_featured'] ? 'featured' : '' ?>">
          <div class="pricing-header">
            <?php if ($tier['is_featured']): ?><div class="featured-badge">Most Popular</div><?php endif; ?>
            <i class="bi <?= e($tier['icon']) ?>"></i>
            <h3><?= e($tier['name']) ?></h3>
          </div>
          <div class="pricing-amount">
            <span class="currency"><?= e($tier['currency']) ?></span>
            <span class="price"><?= e($tier['price'] == floor($tier['price']) ? (int)$tier['price'] : $tier['price']) ?></span>
            <span class="period">/year</span>
          </div>
          <p class="pricing-description"><?= e($tier['description']) ?></p>
          <?php if (stripos($tier['name'], 'senior') !== false): ?>
          <p class="pricing-note">Individuals born in <?= e($seniorFrom) ?> or earlier are eligible.</p>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="registration-cta">
        <?php if ($hasPlan): ?>
        <p class="cta-text">Renew or change your plan on Zeffy.</p>
        <a href="<?= e($registerUrl) ?>" class="btn-register" target="_blank" rel="noopener">
          <i class="bi bi-arrow-right-circle"></i> Renew Membership
        </a>
        <?php else: ?>
        <p class="cta-text">Ready to join our community? Purchase your annual membership today!</p>
        <a href="<?= e($registerUrl) ?>" class="btn-register" target="_blank" rel="noopener">
          <i class="bi bi-arrow-right-circle"></i> Click Here to Register
        </a>
        <?php endif; ?>
        <div class="cta-note"><?= getSiteContent('membership_cta_note') ?></div>
        <?php if (!$currentUser): ?>
        <p style="margin-top:12px;font-size:.9rem;color:rgba(255,255,255,0.85)">
          Already paid? <a href="#" id="loginToActivate" style="color:var(--gold,#d4a73a);font-weight:600">Log in</a> with the same email to see your membership.
        </p>
        <?php elseif (!$hasPlan && !isAdmin($currentUser) && !isCoordinator($currentUser)): ?>
        <!-- Zeffy verification for logged-in non-members -->
        <div class="zeffy-verify-box" id="zeffyVerifyBox">
          <div class="zeffy-verify-header">
            <i class="bi bi-check2-circle"></i>
            <strong>Already purchased on Zeffy?</strong>
          </div>
          <p>Paid but not showing as a member yet? Check now. If you used a different email on Zeffy, enter it here.</p>
          <div id="zeffyVerifyMsg" class="panel-alert" style="display:none;margin-bottom:12px"></div>
          <div class="zeffy-email-row">
            <div>
              <label style="font-size:.82rem;color:#6b7280;display:block;margin-bottom:4px">Email used on Zeffy (if different)</label>
              <input type="email" id="zeffyEmailInput" placeholder="Leave blank to use <?= e($currentUser['email']) ?>"
                     style="width:100%;max-width:320px;padding:9px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:.9rem"/>
            </div>
            <button class="btn-verify-zeffy" id="verifyZeffyBtn">
              <i class="bi bi-patch-check"></i> Verify Purchase
            </button>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <?php if (isAdmin($currentUser)): ?>
      <div class="content-edit-bar" style="margin-top:20px">
        <i class="bi bi-pencil-square"></i>
        <span>Pricing tiers &amp; registration link are editable by admins.</span>
        <a href="admin_panel.php?tab=pricing" class="btn-edit-content">Edit Pricing →</a>
      </div>
      <?php elseif (canEditContent($currentUser)): ?>
      <div class="content-edit-bar" style="margin-top:20px">
        <i class="bi bi-pencil-square"></i>
        <span>Pricing intro &amp; notes are editable.</span>
        <a href="coordinator_panel.php?tab=sitecontent" class="btn-edit-content">Edit Content →</a>
      </div>
      <?php endif; ?>
    </section>
  </section>
</div>

<script>
document.getElementById('loginToActivate')?.addEventListener('click', e => {
  e.preventDefault();
  document.getElementById('loginBtn')?.click();
});

document.getElementById('verifyZeffyBtn')?.addEventListener('click', async () => {
  const btn = document.getElementById('verifyZeffyBtn');
  const msg = document.getElementById('zeffyVerifyMsg');
  btn.disabled = true;
  btn.innerHTML = '<i class="bi bi-arrow-repeat spin"></i> Checking Zeffy…';

  const emailInput = document.getElementById('zeffyEmailInput').value.trim();
  const body = emailInput ? { zeffy_email: emailInput } : {};

  const r = await fetch('api.php?action=zeffy_verify_membership', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  const d = await r.json();

  msg.style.display = 'block';
  if (d.confirm_sent) {
    // A different Zeffy email must be confirmed from its inbox before it counts
    msg.className = 'panel-alert alert-success';
    msg.textContent = d.message;
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-patch-check"></i> Verify Purchase';
  } else if (d.success) {
    msg.className = 'panel-alert alert-success';
    msg.innerHTML = `<i class="bi bi-check-circle-fill"></i> <strong>${d.message}</strong>`;
    // Reload after 2 seconds to show manage view
    setTimeout(() => location.reload(), 2000);
  } else {
    msg.className = 'panel-alert alert-error';
    msg.textContent = d.error || 'Verification failed. Please try again.';
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-patch-check"></i> Verify Purchase';
  }
});
</script>
</main>

<?php include_once "footer.php"; ?>
<script src="<?= asset('main.js') ?>"></script>
<style>
.membership-manage-card {
  background: var(--card, #f4ecd8);
  border: 1px solid #e5e7eb;
  border-radius: 12px;
  padding: 32px;
  margin-bottom: 24px;
}
.mem-status-row { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 20px; }
.mem-status-badge {
  display: inline-flex; align-items: center; gap: 6px;
  padding: 6px 14px; border-radius: 999px; font-size: .85rem; font-weight: 600;
}
.mem-status-badge.active  { background: #ecfdf5; color: #065f46; }
.mem-status-badge.cancelled { background: #fef2f2; color: #991b1b; }
.mem-detail-grid {
  display: grid; grid-template-columns: repeat(auto-fill, minmax(140px,1fr));
  gap: 16px; margin: 8px 0;
}
.mem-detail-item label { display: block; font-size: .78rem; color: #9ca3af; text-transform: uppercase; letter-spacing: .04em; margin-bottom: 4px; }
.mem-detail-item strong { font-size: 1rem; color: #1f2937; }
.membership-perks-reminder {
  background: linear-gradient(135deg,#6b0f1a,#8b1f2a);
  color: #fff; border-radius: 12px; padding: 28px 32px;
}
.membership-perks-reminder h3 { color: #d4a73a; margin-bottom: 16px; }
.membership-perks-reminder ul { list-style: none; padding: 0; margin: 0 0 8px; }
.membership-perks-reminder li { padding: 6px 0; display: flex; align-items: center; gap: 10px; }
.membership-perks-reminder .bi-check-circle-fill { color: #d4a73a; }
.btn-dashboard {
  display: inline-flex; align-items: center; gap: 9px;
  margin-top: 20px; padding: 13px 28px;
  background: #d4a73a; color: #5c0d17;
  font-weight: 700; font-size: .98rem; letter-spacing: .01em;
  border-radius: 10px; text-decoration: none;
  box-shadow: 0 6px 18px rgba(0,0,0,.22);
  transition: transform .16s ease, box-shadow .16s ease, background .16s ease;
}
.btn-dashboard:hover {
  background: #e3bd5e;
  transform: translateY(-2px);
  box-shadow: 0 9px 22px rgba(0,0,0,.3);
}
.btn-dashboard .bi-arrow-right { font-size: .9rem; transition: transform .16s ease; }
.btn-dashboard:hover .bi-arrow-right { transform: translateX(4px); }
.panel-alert.alert-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; border-radius: 10px; padding: 14px 18px; }

.zeffy-verify-box {
  margin-top: 24px;
  border: 2px dashed #d4a73a;
  border-radius: 12px;
  padding: 20px 24px;
  background: #fffdf5;
  text-align: left;
}
.zeffy-verify-header {
  display: flex; align-items: center; gap: 10px;
  font-size: 1rem; color: #1f2937; margin-bottom: 8px;
}
.zeffy-verify-header i { color: #d4a73a; font-size: 1.3rem; }
.zeffy-verify-box p { color: #6b7280; font-size: .88rem; margin-bottom: 14px; }
.zeffy-email-row { display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap; }
.btn-verify-zeffy {
  display: inline-flex; align-items: center; gap: 8px;
  padding: 10px 22px; background: #6b0f1a; color: #fff;
  border: none; border-radius: 8px; font-size: .9rem; font-weight: 700;
  cursor: pointer; white-space: nowrap; transition: background .2s;
}
.btn-verify-zeffy:hover  { background: #8b1f2a; }
.btn-verify-zeffy:disabled { opacity: .6; cursor: not-allowed; }
@keyframes spin { to { transform: rotate(360deg); } }
.spin { display: inline-block; animation: spin .8s linear infinite; }
</style>
<script>
const obs = new IntersectionObserver(entries => {
  entries.forEach(e => { if (e.isIntersecting) { e.target.classList.add('visible'); obs.unobserve(e.target); } });
}, { threshold: 0.1 });
document.querySelectorAll('.fade-in').forEach(el => obs.observe(el));
</script>
</body>
</html>
