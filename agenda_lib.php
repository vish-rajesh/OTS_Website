<?php
/**
 * agenda_lib.php — Ottawa Tamil Sangam · Event agendas and their QR codes
 *
 * Each event can have agenda images, shown at agenda.php?e=<event id>. The QR
 * code points at that page, never at an image, so images can be replaced at any
 * time without reprinting the code.
 *
 * agenda.php with no event is the "main agenda": one permanent QR code that
 * shows whichever event is current, so a sign can be printed once and reused:
 *   1. an event an organiser pinned, while that event hasn't passed;
 *   2. otherwise the next event (today or later) that has an agenda;
 *   3. otherwise the most recent past event that has an agenda.
 *
 * QR images come from goqr.me (api.qrserver.com) and are cached on our server.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

const AGENDA_MAX_IMAGES   = 20;
const AGENDA_MANAGE_ROLES = EVENT_MANAGE_ROLES; // the people who work on events (auth.php)

/** Public address of an event's agenda page, or the main agenda when $eventId is null. */
function agendaUrl(?int $eventId = null): string {
    return rtrim(SITE_URL, '/') . '/agenda.php' . ($eventId ? '?e=' . $eventId : '');
}

/** Today's date in Ottawa (the server clock runs on UTC). */
function agendaToday(): string {
    return (new DateTime('now', new DateTimeZone('America/Toronto')))->format('Y-m-d');
}

function agendaCanManage(?array $user): bool {
    return $user && userHasRole($user, AGENDA_MANAGE_ROLES);
}

/** Agenda images for an event, in display order. */
function agendaImages(PDO $db, int $eventId): array {
    $st = $db->prepare("SELECT id, image_url, public_id, display_order FROM event_agenda_images
                        WHERE event_id=? ORDER BY display_order ASC, id ASC");
    $st->execute([$eventId]);
    return $st->fetchAll();
}

/** Event row if it exists and this viewer may see it (unpublished events: organisers only). */
function agendaEvent(PDO $db, int $eventId, bool $staff): ?array {
    $st = $db->prepare("SELECT id, title, title_tamil, event_date, event_time, event_end_time, location, is_published
                        FROM events WHERE id=?");
    $st->execute([$eventId]);
    $ev = $st->fetch();
    if (!$ev || (!$ev['is_published'] && !$staff)) return null;
    return $ev;
}

/**
 * The event the main agenda QR shows right now.
 * Returns ['event' => row|null, 'reason' => 'pinned'|'next'|'latest'|'none'].
 */
function agendaMainEvent(PDO $db): array {
    $today  = agendaToday();
    $hasAgenda = "EXISTS (SELECT 1 FROM event_agenda_images a WHERE a.event_id=e.id)";
    $cols   = "e.id, e.title, e.title_tamil, e.event_date, e.event_time, e.event_end_time, e.location, e.is_published";

    $pinned = (int)getSetting('agenda_main_event', '0');
    if ($pinned) {
        $st = $db->prepare("SELECT $cols FROM events e WHERE e.id=? AND e.is_published=1
                            AND (e.event_date IS NULL OR e.event_date='' OR e.event_date>=?)");
        $st->execute([$pinned, $today]);
        if ($ev = $st->fetch()) return ['event' => $ev, 'reason' => 'pinned'];
    }
    $st = $db->prepare("SELECT $cols FROM events e WHERE e.is_published=1 AND $hasAgenda AND e.event_date>=?
                        ORDER BY e.event_date ASC, e.id ASC LIMIT 1");
    $st->execute([$today]);
    if ($ev = $st->fetch()) return ['event' => $ev, 'reason' => 'next'];

    $st = $db->prepare("SELECT $cols FROM events e WHERE e.is_published=1 AND $hasAgenda
                        ORDER BY (e.event_date IS NULL OR e.event_date=''), e.event_date DESC, e.id DESC LIMIT 1");
    $st->execute();
    if ($ev = $st->fetch()) return ['event' => $ev, 'reason' => 'latest'];

    return ['event' => null, 'reason' => 'none'];
}

/**
 * QR code image for $data from goqr.me, cached on disk.
 * Returns ['ok'=>true,'body'=>bytes,'type'=>mime] or ['ok'=>false,'error'=>msg].
 */
function agendaQrImage(string $data, string $format = 'png', int $size = 1000): array {
    $format = $format === 'svg' ? 'svg' : 'png';
    $size   = max(150, min(1000, $size));
    $dir    = dirname(DB_PATH) . '/qr_cache';
    $file   = $dir . '/' . sha1("$format|$size|$data") . '.' . $format;
    $type   = $format === 'svg' ? 'image/svg+xml' : 'image/png';
    if (is_file($file) && filesize($file) > 0) return ['ok' => true, 'body' => file_get_contents($file), 'type' => $type];

    $url = 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
        'data' => $data, 'size' => "{$size}x{$size}", 'format' => $format,
        'ecc' => 'M', 'qzone' => 4, 'margin' => 0, 'color' => '000000', 'bgcolor' => 'ffffff',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    if ($body === false || $code !== 200 || !str_contains($ctype, $format === 'svg' ? 'svg' : 'png')) {
        return ['ok' => false, 'error' => 'The QR code service (goqr.me) did not respond. Try again in a minute.'];
    }
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    @file_put_contents($file, $body);
    return ['ok' => true, 'body' => $body, 'type' => $type];
}

/** Smaller, auto-format copy of a Cloudinary image for phones; other URLs unchanged. */
function agendaDisplayUrl(string $url, int $width = 1600): string {
    if (str_contains($url, 'res.cloudinary.com') && str_contains($url, '/image/upload/')) {
        return str_replace('/image/upload/', "/image/upload/w_{$width},c_limit,q_auto,f_auto/", $url);
    }
    return $url;
}

/** "Saturday, November 1, 2026 · 5:00 PM – 10:00 PM" */
function agendaWhen(array $ev): string {
    $parts = [];
    if (!empty($ev['event_date']) && strtotime($ev['event_date'])) $parts[] = date('l', strtotime($ev['event_date'])) . ', ' . fmtDate($ev['event_date']);
    if (!empty($ev['event_time'])) $parts[] = $ev['event_time'] . (!empty($ev['event_end_time']) ? ' – ' . $ev['event_end_time'] : '');
    return implode(' · ', $parts);
}
