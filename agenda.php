<?php
/**
 * agenda.php — Ottawa Tamil Sangam · Event agenda (opened from a QR code)
 *
 *   agenda.php?e=12   the agenda of event 12
 *   agenda.php        the main agenda: whichever event is current (see agenda_lib.php)
 *
 * Built for phones at the venue: light, fast, and readable with one hand.
 */
require_once __DIR__ . '/agenda_lib.php';

$db     = getDB();
$user   = getCurrentUser();
$staff  = agendaCanManage($user);
$eid    = (int)($_GET['e'] ?? 0);
$isMain = $eid === 0;

$ev = $isMain ? agendaMainEvent($db)['event'] : agendaEvent($db, $eid, $staff);
$images = $ev ? agendaImages($db, (int)$ev['id']) : [];
if (!$isMain && !$ev) http_response_code(404);

// Organisers replace images at any time; never show a stale copy.
header('Cache-Control: no-cache, must-revalidate');

$panel = $user && userHasRole($user, 'admin') ? 'admin_panel.php?tab=events' : 'coordinator_panel.php?tab=events';
$title = $ev ? $ev['title'] : 'Event Agenda';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title><?= e($title) ?> · Agenda · Ottawa Tamil Sangam</title>
  <link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Inter:wght@400;500;600&family=Baloo+Thambi+2:wght@500;600&display=swap" rel="stylesheet" />
  <style>
    :root { --maroon:#6b0f1a; --gold:#d4a73a; --bg:#f9f3e4; --card:#fffdf8; --ink:#1f1a1a; --muted:#6b6262; --line:#eadfc8; }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--ink); font: 400 16px/1.55 "Inter", "Baloo Thambi 2", -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
    .bar { background: var(--maroon); padding: 10px max(16px, env(safe-area-inset-left)); }
    .bar a { display: inline-flex; align-items: center; gap: 10px; color: #fff; text-decoration: none; font-weight: 600; font-size: .95rem; }
    .bar img { width: 36px; height: 36px; object-fit: contain; }
    main { max-width: 860px; margin: 0 auto; padding: 22px max(16px, env(safe-area-inset-left)) 40px; }
    .eyebrow { font-size: .72rem; font-weight: 600; letter-spacing: .1em; text-transform: uppercase; color: #9a7417; margin: 0 0 6px; }
    h1 { font-family: "Cormorant Garamond", "Baloo Thambi 2", Georgia, serif; color: var(--maroon); font-size: clamp(1.8rem, 6vw, 2.5rem); line-height: 1.1; margin: 0; text-wrap: balance; }
    .tamil { font-family: "Baloo Thambi 2", sans-serif; color: var(--maroon); font-size: 1.15rem; margin: 4px 0 0; }
    .meta { color: var(--muted); font-size: .92rem; margin: 10px 0 0; display: grid; gap: 2px; }
    .pages { display: grid; gap: 18px; margin-top: 22px; }
    figure { margin: 0; background: var(--card); border: 1px solid var(--line); border-radius: 12px; overflow: hidden; }
    figure a { display: block; }
    figure img { display: block; width: 100%; height: auto; }
    figcaption { display: flex; justify-content: space-between; gap: 8px; padding: 8px 14px; font-size: .8rem; color: var(--muted); border-top: 1px solid var(--line); }
    figcaption a { color: var(--maroon); font-weight: 600; text-decoration: none; }
    .empty { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 28px 20px; text-align: center; margin-top: 22px; }
    .empty p { margin: 0 0 14px; color: var(--muted); }
    .btn { display: inline-block; background: var(--maroon); color: #fff; text-decoration: none; font-weight: 600; font-size: .9rem; padding: 10px 18px; border-radius: 8px; }
    .staff { margin-top: 18px; padding: 10px 14px; border-radius: 10px; background: #fff4d6; border: 1px solid #ecd391; font-size: .85rem; display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; justify-content: space-between; }
    .staff a { color: var(--maroon); font-weight: 600; }
    footer { text-align: center; color: var(--muted); font-size: .8rem; margin-top: 28px; }
    footer a { color: var(--maroon); }
  </style>
</head>
<body>
  <div class="bar"><a href="index.php"><img src="assets/ots_logo_256.webp" alt="" /> Ottawa Tamil Sangam</a></div>
  <main>
    <?php if ($ev): ?>
      <p class="eyebrow">Event agenda · நிகழ்ச்சி நிரல்</p>
      <h1><?= e($ev['title']) ?></h1>
      <?php if (!empty($ev['title_tamil'])): ?><p class="tamil"><?= e($ev['title_tamil']) ?></p><?php endif; ?>
      <div class="meta">
        <?php if ($when = agendaWhen($ev)): ?><span><?= e($when) ?></span><?php endif; ?>
        <?php if (!empty($ev['location'])): ?><span><?= e($ev['location']) ?></span><?php endif; ?>
      </div>

      <?php if ($staff): ?>
      <div class="staff">
        <span><?= !$ev['is_published'] ? 'This event is hidden, so only organisers can see this page.' : 'You\'re signed in as an organiser.' ?></span>
        <a href="<?= e($panel) ?>">Edit this agenda</a>
      </div>
      <?php endif; ?>

      <?php if ($images): ?>
      <div class="pages">
        <?php foreach ($images as $i => $img): ?>
        <figure>
          <a href="<?= e($img['image_url']) ?>" target="_blank" rel="noopener">
            <img src="<?= e(agendaDisplayUrl($img['image_url'])) ?>"
                 alt="Agenda<?= count($images) > 1 ? ', page ' . ($i + 1) : '' ?>"
                 <?= $i > 0 ? 'loading="lazy"' : '' ?> />
          </a>
          <figcaption>
            <span><?= count($images) > 1 ? 'Page ' . ($i + 1) . ' of ' . count($images) : 'Agenda' ?></span>
            <a href="<?= e($img['image_url']) ?>" target="_blank" rel="noopener">Open full size</a>
          </figcaption>
        </figure>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="empty">
        <p>The agenda for this event hasn't been posted yet. Please check back closer to the event.</p>
        <a class="btn" href="events.php?id=<?= (int)$ev['id'] ?>">Event details</a>
      </div>
      <?php endif; ?>

    <?php elseif ($isMain): ?>
      <p class="eyebrow">Event agenda · நிகழ்ச்சி நிரல்</p>
      <h1>No agenda right now</h1>
      <div class="empty">
        <p>There's no event agenda posted at the moment. See what's coming up next.</p>
        <a class="btn" href="events.php">Upcoming events</a>
      </div>
    <?php else: ?>
      <h1>Agenda not found</h1>
      <div class="empty">
        <p>This agenda link doesn't match an event. It may have been removed.</p>
        <a class="btn" href="events.php">All events</a>
      </div>
    <?php endif; ?>

    <footer><a href="index.php">ottawatamilsangam.com</a></footer>
  </main>
</body>
</html>
