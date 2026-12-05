<?php
/**
 * sponsors.php — Ottawa Tamil Sangam · Our Sponsors
 *
 * Every sponsor shown in the strip at the bottom of the pages, grouped by tier, with the few lines and
 * website link the organisers entered in the panel (Sponsors tab). Each sponsor's card has the anchor
 * #sp-<id>, which the strip's logos link to.
 */
require_once __DIR__ . '/sponsors_lib.php';
include_once 'header.php';

$groups = [];
try {
    foreach (sponsorsShown(getDB()) as $sp) {
        $label = sponsorTierLabel($sp['tier'], $sp['custom_label'] ?? '');
        $key   = $sp['tier'] === 'custom' ? 'custom:' . mb_strtolower($label) : $sp['tier'];
        $groups[$key] ??= ['label' => $label, 'sticker' => sponsorStickerUrl($sp['tier']), 'items' => []];
        $groups[$key]['items'][] = $sp;
    }
} catch (Throwable $e) {
    error_log('Sponsors page: ' . $e->getMessage());
}
$plural = fn(string $l) => preg_match('/sponsor$/i', $l) ? $l . 's' : $l;
?>

<main>
  <section class="page-hero" style="background-image:linear-gradient(rgba(107,15,26,.72),rgba(107,15,26,.72)),url('assets/OTS_pics/0X0A5467.jpg');background-position:center 30%">
    <div class="container">
      <h1>Our Sponsors</h1>
      <div class="hero-subtitle"><p>Thank you to the businesses and partners who support Ottawa Tamil Sangam.</p></div>
    </div>
  </section>

  <div class="container sponsors-page">
    <?php if (!$groups): ?>
    <p class="sponsors-empty">Our sponsors will be listed here soon.</p>
    <?php endif; ?>

    <?php foreach ($groups as $g): ?>
    <section class="sp-group">
      <h2 class="sp-group-title">
        <?php if ($g['sticker']): ?><img src="<?= e($g['sticker']) ?>" alt="" width="44" height="44" /><?php endif; ?>
        <?= e($plural($g['label'])) ?>
      </h2>
      <div class="sp-grid">
        <?php foreach ($g['items'] as $sp): ?>
        <article class="sp-card" id="sp-<?= (int)$sp['id'] ?>">
          <div class="sp-card-logo">
            <img src="<?= e(sponsorLogoUrl($sp['logo_url'])) ?>" alt="<?= e($sp['name']) ?> logo" loading="lazy" />
          </div>
          <div class="sp-card-body">
            <h3><?= e($sp['name']) ?></h3>
            <?php if (trim($sp['about'] ?? '') !== ''): ?>
            <p><?= nl2br(e(trim($sp['about']))) ?></p>
            <?php endif; ?>
            <?php if ($sp['website_url'] !== ''): ?>
            <a class="sp-card-link" href="<?= e($sp['website_url']) ?>" target="_blank" rel="noopener sponsored">
              Visit website <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
            </a>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>

    <section class="sp-cta">
      <h2>Want to see your business here?</h2>
      <p>Sponsoring Ottawa Tamil Sangam puts your name in front of our community at every event and on every page of this website.</p>
      <a href="contact.php?topic=sponsor" class="btn-register"><i class="bi bi-envelope"></i> Contact Us</a>
    </section>

    <?php if (sponsorCanManage($currentUser)): ?>
    <div class="content-edit-bar">
      <i class="bi bi-pencil-square"></i>
      <span>Sponsors are added and edited in the panel.</span>
      <a href="<?= isAdmin($currentUser) ? 'admin_panel.php?tab=sponsors' : 'coordinator_panel.php?tab=sponsors' ?>" class="btn-edit-content">Edit Sponsors →</a>
    </div>
    <?php endif; ?>
  </div>
</main>

<style>
.sponsors-page { padding-bottom: 40px; }
.sponsors-empty { text-align: center; color: var(--text-muted, #6b7280); padding: 40px 0; }
.sp-group { margin: 44px 0 8px; }
.sp-group-title { display: flex; align-items: center; justify-content: center; gap: 12px; margin-bottom: 22px; text-align: center; }
.sp-group-title img { width: 44px; height: 44px; flex: none; }
.sp-grid { display: flex; flex-wrap: wrap; justify-content: center; gap: 22px; }
.sp-card { flex: 0 1 280px; display: flex; flex-direction: column; background: #fff; border: 1px solid rgba(107, 15, 26, .12);
  border-radius: 14px; overflow: hidden; box-shadow: 0 3px 12px rgba(107, 15, 26, .08); scroll-margin-top: 110px;
  transition: box-shadow .25s, border-color .25s; }
.sp-card:target { border-color: var(--gold, #d4a73a); box-shadow: 0 0 0 3px rgba(212, 167, 58, .45), 0 6px 20px rgba(107, 15, 26, .14); }
.sp-card-logo { display: flex; align-items: center; justify-content: center; height: 150px; padding: 22px 28px;
  background: #fff; border-bottom: 1px solid rgba(107, 15, 26, .08); }
.sp-card-logo img { max-width: 100%; max-height: 100%; object-fit: contain; }
.sp-card-body { padding: 16px 20px 20px; display: flex; flex-direction: column; gap: 8px; flex: 1; }
.sp-card-body h3 { margin: 0; font-size: 1.15rem; }
.sp-card-body p { margin: 0; color: #4b5563; font-size: .92rem; line-height: 1.55; }
.sp-card-link { margin-top: auto; align-self: flex-start; font-weight: 600; color: var(--maroon, #6b0f1a); }
.sp-card-link i { font-size: .8em; }
.sp-cta { margin: 56px auto 24px; max-width: 640px; text-align: center; padding: 32px 24px; border-radius: 16px;
  background: linear-gradient(135deg, #6b0f1a, #8b1f2a); color: #fff; }
.sp-cta h2 { color: var(--gold, #d4a73a); margin-bottom: 8px; }
.sp-cta p { color: rgba(255, 255, 255, .88); margin-bottom: 18px; }
@media (max-width: 480px) { .sp-card-logo { height: 120px; } .sp-group { margin-top: 36px; } }
</style>

<?php include_once 'footer.php'; ?>
<script src="<?= asset('main.js') ?>"></script>
</body>
</html>
