<?php
/**
 * Hourly job: pull new payments from the Zeffy API, then create accounts for new
 * Zeffy buyers, send welcome emails and one-week reminders, and expire
 * memberships whose year is up.
 *
 * cPanel cron (every hour):
 *   /usr/local/bin/php $HOME/public_html/cron/auto_accounts.php
 *
 * The Zeffy pull always runs (it never sends email). Accounts and emails wait until
 * an admin turns automatic accounts on (Admin → Memberships). Options:
 *   --dry-run   show who would get an account, change nothing
 *   --force     run even while switched off (testing only: ignored unless
 *               MAIL_PROVIDER is 'log', so it can never send real email)
 *   --zeffy-full re-read every Zeffy payment (normally the last 45 days, plus
 *               everything once a day)
 *   --no-zeffy  skip the Zeffy pull
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/auto_accounts.php';

$db = getDB();

if (in_array('--dry-run', $argv, true)) {
    $waiting = autoAccountCandidates($db);
    $members = count(array_filter($waiting, fn($p) => $p['kind'] === 'member'));
    echo "Enabled: " . (autoAccountsEnabled() ? 'yes' : 'no') . "\n";
    echo "Waiting for an account: " . count($waiting) . " ($members members, " . (count($waiting) - $members) . " ticket buyers)\n";
    if ($p = autoAccountsSiteUrlProblem()) echo "Can't switch on yet: $p\n";
    exit;
}

if (!in_array('--no-zeffy', $argv, true) && (getSetting('zeffy_api_key', '') !== '' || ZEFFY_API_KEY !== '')) {
    $sync = zeffyApiSync($db, in_array('--zeffy-full', $argv, true));
    echo date('Y-m-d H:i:s') . ' zeffy ' . json_encode($sync) . "\n";
}

$result = autoAccountsRun($db, in_array('--force', $argv, true));
echo date('Y-m-d H:i:s') . ' accounts ' . json_encode($result) . "\n";
