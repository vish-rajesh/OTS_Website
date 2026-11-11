<?php
// Server-only secrets: config.local.php is NOT in Git (see config.local.example.php)
$OTS_SECRETS = [];
$local = __DIR__ . '/config.local.php';
if (is_file($local)) require $local;

/**
 * URL for a local CSS/JS file with its last-changed time attached
 * ("styles.css?v=1794431780"). The server lets browsers keep these files for a
 * week; a new ?v= after every update makes them fetch the new version at once.
 */
function asset(string $path): string {
    $file = __DIR__ . '/' . ltrim($path, '/');
    return $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}

function env_secret(string $key, string $default = ''): string {
    $v = getenv($key);
    if ($v !== false && $v !== '') return $v;
    return $GLOBALS['OTS_SECRETS'][$key] ?? $default;
}
/**
 * config.php — Ottawa Tamil Sangam · Site Configuration
 *
 * SETUP INSTRUCTIONS:
 * All secrets go in config.local.php (copy config.local.example.php) or env vars — never in this file.
 *
 * 1. Cloudinary (free photo hosting, 25GB): cloudinary.com
 *    Dashboard → API Keys → copy Cloud Name, API Key, API Secret
 * 2. Gmail SMTP (recommended — no signup needed):
 *    a. Enable 2-Step Verification on your Google account
 *    b. Google Account → Security → App Passwords → create one for "Mail"
 *    c. Set GMAIL_USER to your Gmail address and GMAIL_APP_PASSWORD to the 16-char app password
 *    d. Set MAIL_PROVIDER to 'gmail'
 * 3. Set SITE_URL to your actual domain (no trailing slash)
 */

// Site
// Base site URL — NO trailing slash and NO page path (mail.php appends /verify.php etc.)
define('SITE_URL',  env_secret('SITE_URL', 'http://localhost:8000'));
define('SITE_NAME', 'Ottawa Tamil Sangam');

/**
 * Why SITE_URL isn't the site's permanent public address yet, or null when it is.
 * Links that leave the site (emails, printed QR codes) must wait until this is null.
 */
function siteAddressProblem(): ?string {
    $url  = SITE_URL;
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (!str_starts_with($url, 'https://')) return 'The site address doesn\'t start with https:// yet (' . $url . ').';
    if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
        return 'The site is still on its temporary address (' . $url . ').';
    }
    if (str_contains($url, '/~')) return 'The site address still points at the temporary hosting folder (' . $url . ').';
    return null;
}

// Cloudinary — leave empty to use local file storage instead
define('CLOUDINARY_CLOUD_NAME', env_secret('CLOUDINARY_CLOUD_NAME'));
define('CLOUDINARY_API_KEY',    env_secret('CLOUDINARY_API_KEY'));
define('CLOUDINARY_API_SECRET', env_secret('CLOUDINARY_API_SECRET'));
define('CLOUDINARY_FOLDER',  'ots-events');

// Email — MAIL_PROVIDER: 'gmail' | 'resend' | 'php' | 'log'
// 'log' writes emails to database/mail_log/ (dev mode, no sending)
define('MAIL_PROVIDER',      env_secret('MAIL_PROVIDER', 'gmail'));
define('GMAIL_USER',         env_secret('GMAIL_USER'));
define('GMAIL_APP_PASSWORD', env_secret('GMAIL_APP_PASSWORD'));
define('RESEND_API_KEY',     env_secret('RESEND_API_KEY'));
define('MAIL_FROM_EMAIL',    GMAIL_USER);   // must match GMAIL_USER when using gmail provider
define('MAIL_FROM_NAME',     SITE_NAME);

// Set to true once email is configured
define('EMAIL_VERIFY_REQUIRED', true);
define('EMAIL_VERIFY_EXPIRES',   86400); // 24h
define('PASSWORD_RESET_EXPIRES', 3600);  // 1h
define('INVITE_EXPIRES',         604800); // 7 days — admin-sent account invitations
define('ZEFFY_LINK_EXPIRES',     86400);  // 24h — confirm a second email used on Zeffy
define('AUTO_ACCOUNT_LINK_EXPIRES', 2592000); // 30 days: set-password link in an automatic account email
define('AUTO_ACCOUNT_REMINDER_AFTER', 604800); // 7 days: remind people who haven't set up their account

// Security
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_MINUTES',    15);

// Zeffy integration — set ZEFFY_API_KEY in config.local.php or an env var.
// Get your key: Zeffy Dashboard → Settings → Organization → Integrations
// API docs:      https://www.zeffy.com/api/docs  (must be logged in)
define('ZEFFY_API_KEY',              env_secret('ZEFFY_API_KEY'));
define('ZEFFY_MEMBERSHIP_FORM_SLUG', 'ottawa-tamil-sangams-annual-membership');