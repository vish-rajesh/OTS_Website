<?php
/**
 * delete_account.php — Ottawa Tamil Sangam · Confirm deleting your own account
 *
 * Opened from the link emailed by api.php?action=request_account_deletion. Opening the page deletes
 * nothing: the person presses the button, which posts the code to confirm_account_deletion.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$code    = trim((string)($_GET['token'] ?? ''));
$account = $code !== '' ? accountForDeleteCode(getDB(), $code) : null;

include_once 'header.php';
?>

<main>
  <section class="page-hero" style="background-image:linear-gradient(rgba(107,15,26,.72),rgba(107,15,26,.72)),url('assets/OTS_pics/494413252_1234216415380645_7752173219688425099_n.jpg')">
    <div class="container"><h1>Delete Account</h1></div>
  </section>

  <div class="container" style="max-width:520px;margin:60px auto;padding:0 20px">
    <?php if ($account): ?>
    <div class="del-card" id="delCard">
      <div class="del-icon"><i class="bi bi-person-x"></i></div>
      <h2>Delete your account?</h2>
      <p><?= e($account['email']) ?></p>
      <ul class="del-points">
        <li>Your details, membership and ticket history are deleted.</li>
        <li>This can't be undone.</li>
        <li>It doesn't cancel or refund anything you bought on Zeffy.</li>
      </ul>
      <div id="delMsg" class="del-alert" style="display:none"></div>
      <button type="button" class="del-btn" id="delConfirm">Delete My Account</button>
      <a href="index.php" class="del-cancel">Keep my account</a>
    </div>
    <div class="del-card" id="delDone" style="display:none">
      <div class="del-icon" style="color:#16a34a"><i class="bi bi-check-circle"></i></div>
      <h2>Your account is deleted</h2>
      <p>Thank you for being part of Ottawa Tamil Sangam.</p>
      <a href="index.php" class="del-btn del-btn-plain">Go to the Home Page</a>
    </div>
    <?php else: ?>
    <div class="del-card">
      <div class="del-icon" style="color:var(--gold,#d4a73a)"><i class="bi bi-clock-history"></i></div>
      <h2>This link doesn't work</h2>
      <p>It has expired or was already used. To delete your account, sign in and go to My Profile.</p>
      <a href="index.php" class="del-btn del-btn-plain">Go to the Home Page</a>
    </div>
    <?php endif; ?>
  </div>
</main>

<style>
.del-card { background:#fff; border-radius:16px; padding:40px 32px; box-shadow:0 8px 32px rgba(107,15,26,.10);
  border-top:4px solid var(--maroon,#6b0f1a); text-align:center; }
.del-icon { font-size:3rem; color:#b91c1c; margin-bottom:12px; }
.del-card h2 { color:var(--maroon,#6b0f1a); margin-bottom:8px; }
.del-card > p { color:#4b5563; margin-bottom:16px; overflow-wrap:anywhere; }
.del-points { text-align:left; margin:0 auto 22px; padding-left:20px; color:#374151; line-height:1.6; max-width:380px; }
.del-btn { display:inline-block; width:100%; padding:13px 20px; border:none; border-radius:10px; background:#b91c1c; color:#fff;
  font:inherit; font-weight:700; cursor:pointer; text-decoration:none; }
.del-btn:hover { background:#991b1b; }
.del-btn:disabled { opacity:.6; cursor:wait; }
.del-btn-plain { background:var(--maroon,#6b0f1a); }
.del-btn-plain:hover { background:#8b1f2a; }
.del-cancel { display:inline-block; margin-top:14px; color:var(--maroon,#6b0f1a); font-weight:600; }
.del-alert { background:#fef2f2; border:1px solid #fecaca; color:#991b1b; border-radius:8px; padding:12px 14px; margin-bottom:14px; text-align:left; }
@media (max-width:480px) { .del-card { padding:32px 20px; } }
</style>
<?php if ($account): ?>
<script>
document.getElementById('delConfirm').addEventListener('click', async function () {
  const msg = document.getElementById('delMsg');
  this.disabled = true; this.textContent = 'Deleting…'; msg.style.display = 'none';
  let d;
  try {
    const r = await fetch('api.php?action=confirm_account_deletion', { method: 'POST',
      headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ token: <?= json_encode($code) ?> }) });
    d = await r.json();
  } catch { d = { success: false, error: "Couldn't reach the website. Check your connection and try again." }; }
  if (d.success) {
    document.getElementById('delCard').style.display = 'none';
    document.getElementById('delDone').style.display = '';
  } else {
    msg.textContent = d.error || 'Something went wrong. Please try again.'; msg.style.display = 'block';
    this.disabled = false; this.textContent = 'Delete My Account';
  }
});
</script>
<?php endif; ?>
<?php include_once 'footer.php'; ?>
<script src="<?= asset('main.js') ?>"></script>
</body>
</html>
