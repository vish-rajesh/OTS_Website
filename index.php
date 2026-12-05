<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db.php';
ots_session();
$currentUser = getCurrentUser();

// Load the 2 soonest upcoming events for the "Featured Events" section
$db = getDB();
$featuredEvents = $db->query(
    "SELECT * FROM events WHERE is_published=1 AND is_upcoming=1 ORDER BY event_date ASC LIMIT 2"
)->fetchAll();
// Total published events — used to decide whether to show the "see all" link
$totalEvents = (int)$db->query("SELECT COUNT(*) FROM events WHERE is_published=1")->fetchColumn();

// Load recent published posts
$recentPosts = withAuthorTitles($db->query(
    "SELECT p.*, u.first_name||' '||u.last_name AS author_name,
            u.role AS author_role, u.extra_roles AS author_extra_roles, u.committee_title AS author_committee_title
     FROM posts p LEFT JOIN users u ON p.created_by=u.id
     WHERE p.is_published=1 ORDER BY p.created_at DESC LIMIT 3"
)->fetchAll());

// Dynamic site content
$welcomeTamil   = getSiteContent('home_welcome_tamil');
$welcomeEnglish = getSiteContent('home_welcome_english');
$sectionHeading = getSiteContent('home_section_heading', '<h2>வரவேற்கிறோம்</h2>');

include_once "header.php";
?>

<main>
  <!-- ── Hero Slideshow ───────────────────────────────────────────────── -->
  <section class="hero" id="hero" aria-label="Photos from our events">
    <div class="slide active" data-slide></div>
    <div class="slide" data-slide></div>
    <div class="hero-text">
      <div class="container">
        <h1>Welcome to Ottawa Tamil Sangam</h1>
        <p class="hero-subtitle">Celebrating Tamil culture and heritage in Ottawa</p>
      </div>
    </div>
    <button type="button" class="hero-arrow hero-arrow-prev" id="heroPrev" aria-label="Previous photo" hidden><i class="bi bi-chevron-left"></i></button>
    <button type="button" class="hero-arrow hero-arrow-next" id="heroNext" aria-label="Next photo" hidden><i class="bi bi-chevron-right"></i></button>
  </section>

  <div class="container">

    <?php if ($currentUser):
      $ms = membershipSummary($db, $currentUser);
      $panel = isAdmin($currentUser) ? 'admin_panel.php' : (isStaff($currentUser) ? 'coordinator_panel.php' : 'member_panel.php');
      $panelLabel = isAdmin($currentUser) ? 'Admin Panel' : (isStaff($currentUser) ? 'Organiser Panel' : 'My Dashboard'); ?>
    <!-- ── Signed in: who you are and your membership ─────────────────── -->
    <section class="welcome-strip<?= in_array($ms['state'], ['ending', 'ended'], true) ? ' welcome-strip-warn' : '' ?>">
      <div class="ws-main">
        <p class="ws-hello">Welcome, <?= e($currentUser['first_name']) ?></p>
        <p class="ws-meta">
          <?php if (in_array($ms['state'], ['active', 'ending'], true)): ?>
            <?= e($ms['plan'] ?: 'Member') ?><?php if ($ms['expires']): ?> · Valid until <?= e(fmtDate($ms['expires'])) ?><?php endif; ?>
          <?php elseif ($ms['state'] === 'ended'): ?>
            <?= e($ms['plan'] ?: 'Membership') ?> · Ended <?= e(fmtDate($ms['expires'])) ?>
          <?php elseif (!isStaff($currentUser)): ?>
            Not a member yet
          <?php else: ?>
            <?= e(roleLabels($currentUser)) ?>
          <?php endif; ?>
          <?php if ($ms['member_id']): ?> · ID <?= e($ms['member_id']) ?><?php endif; ?>
        </p>
        <?php if ($ms['state'] === 'ending'): ?>
        <p class="ws-warn"><i class="bi bi-exclamation-circle"></i>
          Your membership ends <?= $ms['days_left'] === 0 ? 'today' : ($ms['days_left'] === 1 ? 'tomorrow' : 'in ' . (int)$ms['days_left'] . ' days') ?>.
          <a href="<?= e($ms['renew_url']) ?>" target="_blank" rel="noopener">Renew now</a></p>
        <?php elseif ($ms['state'] === 'ended'): ?>
        <p class="ws-warn"><i class="bi bi-exclamation-circle"></i> Your membership has ended.
          <a href="<?= e($ms['renew_url']) ?>" target="_blank" rel="noopener">Renew now</a></p>
        <?php endif; ?>
      </div>
      <div class="ws-actions">
        <?php if ($ms['state'] === 'none' && !isStaff($currentUser)): ?>
        <a href="membership.php" class="ws-btn ws-btn-gold">Become a Member</a>
        <?php endif; ?>
        <a href="<?= $panel ?>" class="ws-btn"><?= $panelLabel ?> <i class="bi bi-arrow-right"></i></a>
      </div>
    </section>
    <?php endif; ?>

    <!-- ── Welcome Section (dynamic content) ──────────────────────────── -->
    <section class="about fade-in" id="homeWelcomeSection">
      <?= $sectionHeading ?>
      <div id="welcomeTamil"><?= $welcomeTamil ?></div>
      <h2>Welcome</h2>
      <div id="welcomeEnglish"><?= $welcomeEnglish ?></div>

      <?php if (canEditContent($currentUser)): ?>
      <div class="content-edit-bar">
        <i class="bi bi-pencil-square"></i>
        <span>This content is editable.</span>
        <a href="<?= isAdmin($currentUser) ? 'admin_panel.php' : 'coordinator_panel.php' ?>" class="btn-edit-content">
          Edit Welcome Text →
        </a>
      </div>
      <?php endif; ?>
    </section>

<!-- ── Live Announcements / Posts ─────────────────────────────────── -->
    <?php if (!empty($recentPosts)): ?>
    <section class="posts-section fade-in">
      <h2>Latest Announcements</h2>
      <div class="posts-grid">
        <?php foreach ($recentPosts as $post): ?>
        <article class="post-card">
          <?php if ($post['image_path']):
            // The picture shows whole (a tall poster isn't cropped), over a blurred copy of itself.
            $bg = preg_match('#^[A-Za-z0-9_\-./:~%]+$#', $post['image_path']) ? $post['image_path'] : ''; ?>
          <div class="post-img-frame"<?php if ($bg): ?> style="--post-img:url('<?= e($bg) ?>')"<?php endif; ?>>
            <img src="<?= e($post['image_path']) ?>" alt="<?= e($post['title']) ?>" class="post-img" loading="lazy" onerror="this.parentNode.remove()" />
          </div>
          <?php endif; ?>
          <div class="post-body">
            <span class="post-type-badge post-type-<?= e($post['post_type']) ?>"><?= e($post['post_type']) ?></span>
            <h3><?= e($post['title']) ?></h3>
            <div class="post-content"><?= $post['content'] ?></div>
            <p class="post-meta">
              <i class="bi bi-clock"></i>
              <?= e(fmtDate($post['created_at'], true)) ?>
            </p>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>

<!-- ── Section divider ─────────────────────────────────────────────── -->
    <div class="section-divider-otsb2" aria-hidden="true"></div>

<!-- ── Featured Events (dynamic from DB) ──────────────────────────── -->
    <section class="events fade-in">
      <div
        style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;flex-wrap:wrap;gap:12px">
        <h2>Featured Events</h2>
        <?php if (isEventCoordinator($currentUser)): ?>
        <a href="<?= isAdmin($currentUser) ? 'admin_panel.php' : 'coordinator_panel.php' ?>" class="btn-edit-content">
          <i class="bi bi-calendar-plus"></i> Manage Events
        </a>
        <?php endif; ?>
      </div>

      <?php if (empty($featuredEvents)): ?>
      <p class="no-events">No upcoming events scheduled. Check back soon!</p>
      <?php else: ?>
      <div class="events-row">
      <div class="event-grid">
        <?php foreach ($featuredEvents as $ev): ?>
        <?php
              $slug = 'events.php?id=' . $ev['id'];
              $img  = $ev['image_path'] ?: EVENT_DEFAULT_IMAGE;
            ?>
        <a href="<?= e($slug) ?>" class="event-card">
          <div>
            <img src="<?= e($img) ?>" alt="<?= e($ev['title']) ?>" onerror="this.onerror=null;this.src='<?= EVENT_DEFAULT_IMAGE ?>'" />
            <div class="content">
              <h3><?= e($ev['title']) ?></h3>
              <?php if ($ev['title_tamil']): ?>
              <p class="event-tamil-inline"><?= e($ev['title_tamil']) ?></p>
              <?php endif; ?>
              <p>
                <span class="ev-status-dot <?= $ev['is_upcoming'] ? 'upcoming' : 'past' ?>">
                  <?= $ev['is_upcoming'] ? 'UPCOMING' : 'PAST' ?>
                </span>
                <?php if ($ev['event_date']): ?>
                · <?= e(fmtDate($ev['event_date'])) ?>
                <?php endif; ?>
              </p>
              <p>View event</p>
            </div>
          </div>
        </a>
        <?php endforeach; ?>
      </div>
      <?php if ($totalEvents > count($featuredEvents)): ?>
      <a href="events.php" class="see-all-link">
        <span>See all events</span>
        <i class="bi bi-arrow-right"></i>
      </a>
      <?php endif; ?>
      </div><!-- /events-row -->
      <?php endif; ?>
    </section>

  </div><!-- /container -->
</main>

<?php include_once "footer.php"; ?>

<!-- Scripts -->
<script src="<?= asset('main.js') ?>"></script>
<script>
// ── Photo slideshow ─────────────────────────────────────────────────────
// Moves only when the arrows are pressed (or the photo is swiped); each change fades across.
(function () {
  const hero = document.getElementById('hero');
  const layers = [...hero.querySelectorAll('[data-slide]')];
  const prev = document.getElementById('heroPrev'), next = document.getElementById('heroNext');
  let photos = [], index = 0, front = 0, busy = false;

  const url = p => /^(https?:)?\/\//.test(p) || p.startsWith('uploads/') || p.startsWith('assets/') ? p : 'assets/' + p;
  function paint(layer, p) {
    layer.style.backgroundImage = `url("${url(p).replace(/"/g, '%22')}")`;
  }
  function show(i) {
    if (busy || photos.length < 2) return;
    busy = true;
    index = (i + photos.length) % photos.length;
    const img = new Image();
    const swap = () => {
      const back = layers[1 - front];
      paint(back, photos[index]);
      back.classList.add('active');
      layers[front].classList.remove('active');
      front = 1 - front;
      setTimeout(() => { busy = false; }, 250);
    };
    img.onload = swap; img.onerror = swap;
    img.src = url(photos[index]);
  }
  prev.addEventListener('click', () => show(index - 1));
  next.addEventListener('click', () => show(index + 1));
  let x0 = null;
  hero.addEventListener('touchstart', e => { x0 = e.touches[0].clientX; }, { passive: true });
  hero.addEventListener('touchend', e => {
    if (x0 === null) return;
    const dx = e.changedTouches[0].clientX - x0; x0 = null;
    if (Math.abs(dx) > 45) show(index + (dx < 0 ? 1 : -1));
  });

  fetch('api.php?action=get_slideshow_photos').then(r => r.json()).catch(() => ({}))
    .then(d => {
      const active = (d.photos || []).filter(p => p.is_active == 1).map(p => p.photo_path);
      photos = active.length ? active : ['hero1.jpg', 'hero2.jpg'];
      for (let i = photos.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [photos[i], photos[j]] = [photos[j], photos[i]]; }
      paint(layers[0], photos[0]);
      prev.hidden = next.hidden = photos.length < 2;
      if (photos[1]) new Image().src = url(photos[1]);        // the next one is ready when asked for
    });
})();

// ── Fade-in on scroll ───────────────────────────────────────────────────
const obs = new IntersectionObserver(entries => {
  entries.forEach(e => {
    if (e.isIntersecting) {
      e.target.classList.add('visible');
      obs.unobserve(e.target);
    }
  });
}, {
  threshold: 0.1
});
document.querySelectorAll('.fade-in').forEach(el => obs.observe(el));
</script>

<style>
/* Index-page extras */

/* Tamil welcome heading + paragraph use a traditional Tamil typeface */
#homeWelcomeSection > h2:first-child,
#welcomeTamil,
#welcomeTamil * {
  font-family: "Baloo Thambi 2", Georgia, sans-serif;
}
#welcomeTamil {
  line-height: 1.95;
}

.post-card {
  background: var(--card, #f4ecd8);
  border-radius: 10px;
  border: 1px solid #e2e5ed;
  overflow: hidden;
  transition: box-shadow .15s, transform .15s;
}


.post-img-frame {
  position: relative;
  height: 230px;
  overflow: hidden;
  background: #efe5cf;
}
.post-img-frame::before {            /* the same picture, blurred, fills the space around a poster */
  content: "";
  position: absolute;
  inset: -24px;
  background: var(--post-img, none) center / cover no-repeat;
  filter: blur(18px) saturate(1.15);
  opacity: .6;
}
.post-img {
  position: relative;
  display: block;
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.post-body {
  padding: 16px 18px;
}

.post-body h3 {
  font-size: 1rem;
  font-weight: 700;
  margin: 8px 0 6px;
}

.post-content {
  font-size: .84rem;
  color: #5a6479;
  line-height: 1.5;
  margin-bottom: 8px;
  max-height: 80px;
  overflow: hidden;
}

.post-meta {
  font-size: .75rem;
  color: #9ca3af;
  display: flex;
  align-items: center;
  gap: 5px;
}

.post-type-badge {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 20px;
  font-size: .7rem;
  font-weight: 600;
  text-transform: capitalize;
}

.post-type-announcement {
  background: #dbeafe;
  color: #1d4ed8;
}

.post-type-news {
  background: #dcfce7;
  color: #166534;
}

.post-type-event {
  background: #fef3c7;
  color: #92400e;
}

.posts-section h2 {
  margin-bottom: 16px;
}

.posts-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 20px;
  margin-bottom: 32px;
}

.event-tamil-inline {
  font-size: .8rem;
  color: rgba(255, 255, 255, .75);
  margin: 2px 0;
}

.ev-status-dot {
  font-size: .68rem;
  font-weight: 700;
  letter-spacing: .06em;
}

.ev-status-dot.upcoming {
  color: #34d399;
}

.ev-status-dot.past {
  color: #d97706;
}

.no-events {
  color: #6b7280;
  text-align: center;
  padding: 24px 0;
}

.content-edit-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 16px;
  padding: 10px 14px;
  background: #fffbeb;
  border: 1px dashed #f59e0b;
  border-radius: 8px;
  font-size: .82rem;
  color: #92400e;
}

.btn-edit-content {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  background: #f59e0b;
  color: #fff;
  border-radius: 6px;
  font-size: .78rem;
  font-weight: 600;
  text-decoration: none;
  transition: background .15s;
}

.btn-edit-content:hover {
  background: #d97706;
}

.events-row {
  display: flex;
  align-items: stretch;
  justify-content: flex-start;
  flex-wrap: wrap;
  gap: 20px;
}
.events-row .event-grid {
  flex: 0 1 auto;
  min-width: 0;
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-start;
  gap: 20px;
}
.events-row .event-card {
  width: 340px;
  max-width: 100%;
}
.see-all-link {
  flex: 0 0 auto;
  align-self: stretch;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  min-width: 180px;
  padding: 28px 24px;
  color: var(--maroon, #6b0f1a);
  font-family: "Cormorant Garamond", "Baloo Thambi 2", Georgia, serif;
  font-size: 1.5rem;
  font-weight: 700;
  line-height: 1.25;
  text-align: center;
  text-decoration: none;
  border: 1.5px solid rgba(107,15,26,.22);
  border-radius: 14px;
  background: linear-gradient(135deg, #fffdf8 0%, #fbf3e4 100%);
  transition: color .18s ease, background .18s ease, border-color .18s ease, box-shadow .18s ease, transform .18s ease;
}
.see-all-link .bi-arrow-right {
  font-size: 1.15rem;
  transition: transform .18s ease;
}
.see-all-link:hover {
  color: #fff;
  background: linear-gradient(135deg, #6b0f1a 0%, #8b1f2a 100%);
  border-color: #6b0f1a;
  box-shadow: 0 10px 24px rgba(107,15,26,.25);
  transform: translateY(-2px);
}
.see-all-link:hover .bi-arrow-right {
  transform: translateX(6px);
}
@media (max-width: 760px) {
  .events-row {
    flex-direction: column;
    gap: 20px;
  }
  .see-all-link {
    flex-direction: row;
    align-self: stretch;
    padding: 18px 24px;
    font-size: 1.3rem;
  }
}
</style>
</body>

</html>