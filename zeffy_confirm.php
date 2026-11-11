<?php
/**
 * zeffy_confirm.php — Ottawa Tamil Sangam · Confirm a second (Zeffy) email
 *
 * Opened from the link emailed by zeffyRequestEmailLink(). Shows which account
 * asked to use this address and waits for an explicit click, so email scanners
 * that open links automatically can't confirm on someone's behalf.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/zeffy.php';

ots_session();

$token = trim($_GET['token'] ?? '');
$link  = zeffyFindEmailLink(getDB(), $token);

include_once 'header.php';
?>

<main>
  <section class="page-hero" style="background-image:linear-gradient(rgba(107,15,26,.72),rgba(107,15,26,.72)),url('assets/OTS_pics/494413252_1234216415380645_7752173219688425099_n.jpg')">
    <div class="container">
      <h1>Confirm Your Email</h1>
    </div>
  </section>

  <div class="container" style="max-width:560px;margin:60px auto;padding:0 20px">

    <?php if ($link && !$link['expired']): ?>
    <div class="reset-card" id="confirmCard">
      <div class="reset-icon"><i class="bi bi-envelope-check"></i></div>
      <h2>Link this email?</h2>
      <p>The account <strong><?= e($link['email']) ?></strong> asked to use
         <strong><?= e($link['zeffy_email_pending']) ?></strong> to find tickets and memberships bought on Zeffy.</p>
      <p style="color:#6b7280;font-size:.9rem">Only confirm if that account is yours. Its owner will see purchases made with this email.</p>

      <div id="confirmMsg" class="reset-alert" style="display:none;margin-top:16px"></div>

      <div id="confirmActions">
        <button id="confirmBtn" class="btn-reset-primary" style="margin-top:20px">Yes, link this email</button>
        <button id="cancelBtn" class="btn-reset-secondary" style="width:100%;background:none;cursor:pointer;font-family:inherit">No, this wasn't me</button>
      </div>
      <a href="index.php" id="doneLink" class="btn-reset-secondary" style="display:none">Return to Home</a>
    </div>

    <?php elseif ($link): ?>
    <div class="reset-card reset-error-card">
      <div class="reset-icon" style="color:var(--gold,#d4a73a)"><i class="bi bi-clock-history"></i></div>
      <h2>Link Expired</h2>
      <p>This confirmation link has expired. Links are valid for 24 hours.</p>
      <p>Log in and request a new one from your dashboard.</p>
      <a href="index.php" class="btn-reset-primary">Return to Home</a>
    </div>

    <?php else: ?>
    <div class="reset-card reset-error-card">
      <div class="reset-icon" style="color:#ef4444"><i class="bi bi-x-circle-fill"></i></div>
      <h2>Invalid Link</h2>
      <p>This confirmation link is invalid or has already been used.</p>
      <a href="index.php" class="btn-reset-secondary">Return to Home</a>
    </div>
    <?php endif; ?>

  </div>
</main>

<style>
.reset-card {
  background: #fff;
  border-radius: 16px;
  padding: 48px 40px;
  box-shadow: 0 8px 32px rgba(107,15,26,.10);
  border-top: 4px solid var(--maroon, #6b0f1a);
  text-align: center;
}
.reset-icon { font-size: 3rem; color: var(--maroon,#6b0f1a); margin-bottom: 16px; }
.reset-card h2 {
  color: var(--maroon, #6b0f1a);
  font-family: 'Cormorant Garamond', "Baloo Thambi 2", Georgia, serif;
  margin-bottom: 10px;
}
.reset-alert {
  padding: 12px 16px;
  border-radius: 8px;
  font-size: .9rem;
  font-weight: 600;
  text-align: left;
}
.reset-alert.success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
.reset-alert.error   { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
.btn-reset-primary {
  display: inline-block;
  width: 100%;
  background: var(--maroon, #6b0f1a);
  color: #fff;
  border: none;
  border-radius: 8px;
  padding: 14px 28px;
  font-size: 1rem;
  font-weight: 700;
  font-family: inherit;
  cursor: pointer;
  text-decoration: none;
  text-align: center;
  transition: background .2s;
}
.btn-reset-primary:hover { background: #8b1f2a; }
.btn-reset-secondary {
  display: inline-block;
  color: var(--maroon, #6b0f1a);
  border: 2px solid var(--maroon, #6b0f1a);
  border-radius: 8px;
  padding: 12px 28px;
  font-size: 1rem;
  font-weight: 600;
  text-decoration: none;
  margin-top: 12px;
  transition: background .2s;
}
.btn-reset-secondary:hover { background: rgba(107,15,26,.05); }
</style>

<?php if ($link && !$link['expired']): ?>
<script>
async function submitLink(action) {
  const msg = document.getElementById('confirmMsg');
  document.querySelectorAll('#confirmActions button').forEach(b => b.disabled = true);
  try {
    const r = await fetch('api.php?action=' + action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ token: <?= json_encode($token) ?> }),
    });
    const d = await r.json();
    msg.style.display = 'block';
    if (action === 'zeffy_cancel_email') {
      msg.className = 'reset-alert success';
      msg.textContent = 'Done. Nothing was linked.';
    } else if (d.success) {
      msg.className = 'reset-alert success';
      msg.textContent = d.message;
    } else {
      msg.className = 'reset-alert error';
      msg.textContent = d.error || 'Something went wrong. Please try again.';
    }
    document.getElementById('confirmActions').style.display = 'none';
    document.getElementById('doneLink').style.display = 'inline-block';
  } catch (e) {
    msg.style.display = 'block';
    msg.className = 'reset-alert error';
    msg.textContent = 'Network error. Please try again.';
    document.querySelectorAll('#confirmActions button').forEach(b => b.disabled = false);
  }
}
document.getElementById('confirmBtn').addEventListener('click', () => submitLink('zeffy_confirm_email'));
document.getElementById('cancelBtn').addEventListener('click', () => submitLink('zeffy_cancel_email'));
</script>
<?php endif; ?>

<?php include_once 'footer.php'; ?>
