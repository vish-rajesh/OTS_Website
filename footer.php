<?php
/**
 * footer.php — Ottawa Tamil Sangam
 *
 * Starts with the sponsor strip: it sticks to the bottom of the screen while the
 * page scrolls (position: sticky) and comes to rest right above the footer.
 * Each logo opens that sponsor on the Sponsors page; the last tile invites new sponsors.
 */
require_once __DIR__ . '/sponsors_lib.php';
$footerSponsors = [];
try { $footerSponsors = sponsorsShown(getDB()); } catch (Throwable $e) { error_log('Sponsor strip: ' . $e->getMessage()); }
?>
<?php if ($footerSponsors): ?>
<aside class="sponsor-bar" id="sponsorBar" aria-label="Our sponsors">
  <div class="sponsor-bar-inner">
    <a class="sponsor-bar-label" href="sponsors.php">
      <span class="sponsor-bar-eyebrow">With thanks to</span>
      <span class="sponsor-bar-title">Our Sponsors</span>
    </a>
    <div class="sponsor-marquee" data-sponsor-marquee>
      <ul class="sponsor-track">
        <?php foreach ($footerSponsors as $sp):
          $tierLabel = sponsorTierLabel($sp['tier'], $sp['custom_label'] ?? '');
          $sticker   = sponsorStickerUrl($sp['tier']);   // '' for the custom type: show its label instead ?>
        <li class="sponsor-item">
          <a class="sponsor-card" href="sponsors.php#sp-<?= (int)$sp['id'] ?>" title="<?= e($sp['name'] . ' · ' . $tierLabel) ?>">
            <img class="sponsor-logo" src="<?= e(sponsorLogoUrl($sp['logo_url'])) ?>" alt="<?= e($sp['name']) ?>" decoding="async" />
            <?php if ($sticker): ?>
            <img class="sponsor-sticker" src="<?= e($sticker) ?>" alt="<?= e($tierLabel) ?>" width="56" height="56" />
            <?php else: ?>
            <span class="sponsor-tag"><?= e($tierLabel) ?></span>
            <?php endif; ?>
          </a>
        </li>
        <?php endforeach; ?>
        <li class="sponsor-item">
          <a class="sponsor-card sponsor-card-cta" href="contact.php?topic=sponsor">
            <span>Your logo here?</span><strong>Contact us</strong>
          </a>
        </li>
      </ul>
    </div>
  </div>
</aside>
<script src="<?= asset('sponsor_strip.js') ?>" defer></script>
<?php endif; ?>
<footer class="site-footer">
  <div class="footer-ornament-band" aria-hidden="true"></div>
  <div class="container footer-inner">
    <div class="footer-brand">
      <img src="assets/ots_logo_256.webp" alt="OTS Logo" class="footer-logo" onerror="this.style.display='none'" />
      <p class="footer-tagline">Celebrating Tamil culture &amp; heritage in Ottawa since 1996.</p>
    </div>

    <div class="footer-links">
      <div class="footer-col">
        <h4>Navigate</h4>
        <ul>
          <li><a href="index.php">Home</a></li>
          <li><a href="events.php">Events</a></li>
          <li><a href="membership.php">Membership</a></li>
          <li><a href="contact.php">Contact Us</a></li>
        </ul>
      </div>
      <div class="footer-col">
        <h4>About</h4>
        <ul>
          <li><a href="vision.php">Vision &amp; Values</a></li>
          <li><a href="committee.php">Committee</a></li>
          <li><a href="news.php">News</a></li>
          <li><a href="sponsors.php">Sponsors</a></li>
        </ul>
      </div>
      <div class="footer-col">
        <h4>Contact Us</h4>
        <div class="footer-social">
          <a href="https://www.facebook.com/TamilSangamofOttawa/" target="_blank" aria-label="Facebook"><i
              class="bi bi-facebook"></i></a>
          <a href="https://www.instagram.com/ottawatamilsangam/" target="_blank" aria-label="Instagram"><i
              class="bi bi-instagram"></i></a>
          <a href="https://www.youtube.com/@ottawa-tamil-sangam" target="_blank" aria-label="YouTube"><i
              class="bi bi-youtube"></i></a>
        </div>
        <p><a href="mailto:admin@ottawatamilsangam.com">admin@ottawatamilsangam.com</a></p>
      </div>
    </div>
  </div>
  <div class="footer-bottom">
    <p> Ottawa Tamil Sangam. All rights reserved.</p>
  </div>
</footer>