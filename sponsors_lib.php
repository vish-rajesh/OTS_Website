<?php
/**
 * sponsors_lib.php — Ottawa Tamil Sangam · Sponsors
 *
 * Sponsor logos scroll in a strip along the bottom of every public page
 * (rendered in footer.php); each opens its place on the Sponsors page
 * (sponsors.php). Organisers add them in the admin / coordinator panel:
 * logo, name, tier (sticker), optional website link, a few lines about them,
 * and an optional "show until" date.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

/** Who may add, edit and remove sponsors (the same people who manage photos and galleries). */
const SPONSOR_MANAGE_ROLES = ['admin', 'coordinator', 'social_media', 'cultural_coordinator', 'sports_coordinator'];

/**
 * Tiers, highest first. The order here is the order sponsors appear in the strip.
 * Stickers live in assets/sponsor-stickers/.
 */
const SPONSOR_TIERS = [
    'title'          => ['label' => 'Title Sponsor',          'sticker' => 'title-sponsor.png'],
    'annual_diamond' => ['label' => 'Annual Diamond Sponsor', 'sticker' => 'annual-diamond-sponsor.png'],
    'diamond'        => ['label' => 'Diamond Sponsor',        'sticker' => 'diamond-sponsor.png'],
    'annual_gold'    => ['label' => 'Annual Gold Sponsor',    'sticker' => 'annual-gold-sponsor.png'],
    'gold'           => ['label' => 'Gold Sponsor',           'sticker' => 'gold-sponsor.png'],
    'annual_silver'  => ['label' => 'Annual Silver Sponsor',  'sticker' => 'annual-silver-sponsor.png'],
    'silver'         => ['label' => 'Silver Sponsor',         'sticker' => 'silver-sponsor.png'],
    'annual_bronze'  => ['label' => 'Annual Bronze Sponsor',  'sticker' => 'annual-bronze-sponsor.png'],
    'bronze'         => ['label' => 'Bronze Sponsor',         'sticker' => 'bronze-sponsor.png'],
    // Last: no sticker; the organiser types the label shown on the logo (e.g. "Media Partner").
    'custom'         => ['label' => 'Custom',                 'sticker' => null],
];
const SPONSOR_CUSTOM_LABEL_MAX = 30;
const SPONSOR_ABOUT_MAX = 400;

function sponsorEnsureTable(PDO $db): void {
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS sponsors (
        id            INTEGER PRIMARY KEY AUTOINCREMENT,
        name          TEXT    NOT NULL,
        tier          TEXT    NOT NULL DEFAULT 'gold',
        logo_url      TEXT    NOT NULL DEFAULT '',
        public_id     TEXT    NOT NULL DEFAULT '',
        website_url   TEXT    NOT NULL DEFAULT '',
        show_until    DATE,
        display_order INTEGER NOT NULL DEFAULT 0,
        is_active     INTEGER NOT NULL DEFAULT 1,
        created_by    INTEGER,
        created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP
    )");
    // Label for the "custom" type, shown on the logo instead of a sticker.
    try { $db->exec("ALTER TABLE sponsors ADD COLUMN custom_label TEXT NOT NULL DEFAULT ''"); } catch (PDOException) { /* already there */ }
    // A few lines about the sponsor, shown on the Sponsors page.
    try { $db->exec("ALTER TABLE sponsors ADD COLUMN about TEXT NOT NULL DEFAULT ''"); } catch (PDOException) { /* already there */ }
    $done = true;
}

function sponsorCanManage(?array $user): bool {
    return $user && userHasRole($user, SPONSOR_MANAGE_ROLES);
}

function sponsorTierRank(string $tier): int {
    $i = array_search($tier, array_keys(SPONSOR_TIERS), true);
    return $i === false ? 99 : $i;
}

/** Sticker image for a tier, or '' for the custom type (which shows its text label instead). */
function sponsorStickerUrl(string $tier): string {
    if (!isset(SPONSOR_TIERS[$tier])) return 'assets/sponsor-stickers/gold-sponsor.png';
    $file = SPONSOR_TIERS[$tier]['sticker'];
    return $file ? 'assets/sponsor-stickers/' . $file : '';
}

/** "Gold Sponsor", or the custom label for the custom type. */
function sponsorTierLabel(string $tier, string $customLabel = ''): string {
    if ($tier === 'custom') return trim($customLabel) !== '' ? trim($customLabel) : 'Sponsor';
    return SPONSOR_TIERS[$tier]['label'] ?? 'Sponsor';
}

/** Small, fast copy of a Cloudinary logo for the strip; other URLs unchanged. */
function sponsorLogoUrl(string $url): string {
    if (str_contains($url, 'res.cloudinary.com') && str_contains($url, '/image/upload/')) {
        return str_replace('/image/upload/', '/image/upload/h_220,c_limit,q_auto,f_auto/', $url);
    }
    return $url;
}

/** Today in Ottawa (the server clock runs on UTC). */
function sponsorToday(): string {
    return (new DateTime('now', new DateTimeZone('America/Toronto')))->format('Y-m-d');
}

/** Sort: tier (highest first), then the organisers' order, then oldest first. */
function sponsorSort(array $rows): array {
    usort($rows, fn($a, $b) => [sponsorTierRank($a['tier']), (int)$a['display_order'], (int)$a['id']]
                           <=> [sponsorTierRank($b['tier']), (int)$b['display_order'], (int)$b['id']]);
    return $rows;
}

/** Every sponsor, for the panel. */
function sponsorsAll(PDO $db): array {
    sponsorEnsureTable($db);
    return sponsorSort($db->query("SELECT * FROM sponsors")->fetchAll());
}

/** Sponsors shown on the website now: switched on, with a logo, and not past their "show until" date. */
function sponsorsShown(PDO $db): array {
    sponsorEnsureTable($db);
    $st = $db->prepare("SELECT * FROM sponsors WHERE is_active=1 AND logo_url<>''
                        AND (show_until IS NULL OR show_until='' OR show_until>=?)");
    $st->execute([sponsorToday()]);
    return sponsorSort($st->fetchAll());
}

/** "example.com" → "https://example.com"; anything that isn't a web address → ''. */
function sponsorCleanWebsite(string $url): string {
    $url = trim($url);
    if ($url === '') return '';
    if (!preg_match('#^https?://#i', $url)) $url = 'https://' . $url;
    return filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://[^/\s]+\.[^/\s]+#i', $url) ? $url : '';
}
