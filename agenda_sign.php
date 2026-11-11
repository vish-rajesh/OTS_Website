<?php
/**
 * agenda_sign.php — Printable sign with an agenda QR code (organisers only).
 *
 *   agenda_sign.php?e=12   sign for event 12's agenda
 *   agenda_sign.php        sign for the main agenda QR (reusable at every event)
 */
require_once __DIR__ . '/agenda_lib.php';

requireRole(AGENDA_MANAGE_ROLES);
$db  = getDB();
$eid = (int)($_GET['e'] ?? 0);
$ev  = $eid ? agendaEvent($db, $eid, true) : null;
if ($eid && !$ev) { http_response_code(404); exit('Event not found.'); }

$problem = siteAddressProblem();
$url     = agendaUrl($eid ?: null);
$qrSrc   = 'api.php?action=agenda_qr&format=svg' . ($eid ? '&e=' . $eid : '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Agenda QR sign<?= $ev ? ' · ' . e($ev['title']) : '' ?></title>
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Inter:wght@400;600&family=Baloo+Thambi+2:wght@600&display=swap" rel="stylesheet" />
  <style>
    @page { size: letter portrait; margin: 0.5in; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #f3efe6; font-family: "Inter", "Baloo Thambi 2", Arial, sans-serif; color: #1f1a1a; }
    .tools { max-width: 8.5in; margin: 16px auto 0; padding: 0 16px; display: grid; gap: 10px; }
    .tools .row { display: flex; gap: 10px; flex-wrap: wrap; }
    .tools button, .tools a { font: 600 .9rem Inter, sans-serif; padding: 9px 16px; border-radius: 8px; border: 1px solid #6b0f1a; cursor: pointer; text-decoration: none; }
    .tools button { background: #6b0f1a; color: #fff; }
    .tools a { background: #fff; color: #6b0f1a; }
    .warn { background: #fde8e8; border: 1px solid #f5b5b5; color: #8a1c1c; border-radius: 8px; padding: 10px 14px; font-size: .9rem; }
    .sheet { width: 7.5in; min-height: 10in; margin: 16px auto 32px; background: #fff; padding: 0.6in 0.5in; text-align: center;
             display: flex; flex-direction: column; align-items: center; gap: 14px; border-top: 10px solid #6b0f1a; box-shadow: 0 6px 24px rgba(0,0,0,.08); }
    .brand { display: flex; align-items: center; gap: 12px; font-weight: 600; color: #6b0f1a; font-size: 1.05rem; }
    .brand img { width: 64px; height: 64px; object-fit: contain; }
    h1 { font-family: "Cormorant Garamond", "Baloo Thambi 2", Georgia, serif; color: #6b0f1a; font-size: 2.6rem; line-height: 1.1; margin: 10px 0 0; }
    .tamil { font-family: "Baloo Thambi 2", sans-serif; color: #6b0f1a; font-size: 1.6rem; margin: 0; }
    .when { color: #555; margin: 0; }
    .qr { width: 4.6in; height: 4.6in; margin: 10px 0; }
    .scan { font-size: 1.3rem; font-weight: 600; margin: 0; }
    .scan-ta { font-family: "Baloo Thambi 2", sans-serif; font-size: 1.1rem; color: #444; margin: 0; }
    .url { font-size: .85rem; color: #777; word-break: break-all; margin-top: auto; }
    @media print {
      body { background: #fff; }
      .tools { display: none; }
      .sheet { box-shadow: none; margin: 0 auto; }
    }
  </style>
</head>
<body>
  <div class="tools">
    <?php if ($problem): ?>
    <div class="warn"><strong>Don't print this yet.</strong> <?= e($problem) ?> This code will stop working when the site
      moves to ottawatamilsangam.com. It updates itself after the move, so print it then.</div>
    <?php endif; ?>
    <div class="row">
      <button type="button" onclick="window.print()">Print</button>
      <a href="<?= e($url) ?>" target="_blank" rel="noopener">Open the agenda page</a>
    </div>
  </div>

  <div class="sheet">
    <div class="brand"><img src="assets/ots_logo.png" alt="" /> Ottawa Tamil Sangam</div>
    <?php if ($ev): ?>
      <h1><?= e($ev['title']) ?></h1>
      <?php if (!empty($ev['title_tamil'])): ?><p class="tamil"><?= e($ev['title_tamil']) ?></p><?php endif; ?>
      <?php if ($when = agendaWhen($ev)): ?><p class="when"><?= e($when) ?></p><?php endif; ?>
    <?php else: ?>
      <h1>Event Agenda</h1>
      <p class="tamil">நிகழ்ச்சி நிரல்</p>
    <?php endif; ?>
    <img class="qr" src="<?= e($qrSrc) ?>" alt="QR code for <?= e($url) ?>" />
    <p class="scan">Scan with your phone camera to see the agenda</p>
    <p class="scan-ta">நிகழ்ச்சி நிரலைப் பார்க்க ஸ்கேன் செய்யவும்</p>
    <p class="url"><?= e($url) ?></p>
  </div>
</body>
</html>
