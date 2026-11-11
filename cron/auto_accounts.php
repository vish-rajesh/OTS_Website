<?php
/**
 * Hourly job: create accounts for new Zeffy buyers, send welcome emails and
 * one-week reminders, and expire memberships whose year is up.
 *
 * cPanel cron (every hour):
 *   /usr/local/bin/php $HOME/public_html/cron/auto_accounts.php
 *
 * Does nothing but expire memberships until an admin turns automatic accounts on
 * (Admin → Memberships). Options:
 *   --dry-run   show who would get an account, change nothing
 *   --force     run even while switched off (testing only: ignored unless
 *               MAIL_PROVIDER is 'log', so it can never send real email)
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

$result = autoAccountsRun($db, in_array('--force', $argv, true));
echo date('Y-m-d H:i:s') . ' ' . json_encode($result) . "\n";
