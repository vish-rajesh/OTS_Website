<?php
/**
 * auto_accounts.php — Ottawa Tamil Sangam · Accounts created from Zeffy purchases
 *
 * Everyone who bought a membership or an event ticket on Zeffy gets a website
 * account without having to sign up:
 *   - Membership buyers get the member role until 1 year after their purchase,
 *     with their plan (Family of 4, Senior Citizen, ...) on the account.
 *   - Ticket-only buyers get a non-member account.
 *   - All their Zeffy tickets are attached to the account.
 *   - They're emailed their username, a temporary password and a link to choose
 *     their own password. If they haven't done that a week later, they get one
 *     reminder with a fresh temporary password.
 *
 * cron/auto_accounts.php runs autoAccountsRun() every hour. Nothing is created or
 * emailed until an admin turns the feature on (Admin → Memberships), and it
 * refuses to turn on while the site is still on its temporary IP address.
 *
 * Each email address is handled once, ever (table auto_accounts). People who
 * already have an account are never sent one; their purchases are just attached.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/zeffy.php';

const AUTO_ACCOUNT_MAX_ATTEMPTS = 3;    // give up on an address after this many failed sends
const AUTO_ACCOUNT_DEFAULT_BATCH = 20;  // emails per hourly run (Gmail allows ~500/day)

function autoAccountsEnabled(): bool {
    return getSetting('auto_accounts_enabled', '0') === '1';
}

function autoAccountsBatchSize(): int {
    $n = (int)getSetting('auto_accounts_batch', (string)AUTO_ACCOUNT_DEFAULT_BATCH);
    return max(1, min(100, $n ?: AUTO_ACCOUNT_DEFAULT_BATCH));
}

/**
 * Why the feature can't be switched on right now, or null if it can.
 * Emails link to SITE_URL, so it must be the real domain over https. When mail is
 * only being logged (testing), any address is allowed.
 */
function autoAccountsSiteUrlProblem(): ?string {
    if (MAIL_PROVIDER === 'log') return null;
    $p = siteAddressProblem();
    return $p === null ? null : $p . ' Switch the domain over first, so the links in the emails work.';
}

/** Temporary password for a new automatic account, e.g. "Kp7mQ4xa". */
function autoAccountTempPassword(): string {
    // 8 characters with at least one capital, one small letter and one digit, e.g. "Kp7mQ4xa".
    // Look-alike characters (O/o/0, I/l/1) are left out so it's easy to copy from the email.
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789'];
    $all  = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) $chars[] = $set[random_int(0, strlen($set) - 1)];
    while (count($chars) < 8) $chars[] = $all[random_int(0, strlen($all) - 1)];
    for ($i = count($chars) - 1; $i > 0; $i--) {      // shuffle so the required ones aren't always first
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

/** Verified account (login email or confirmed Zeffy email) for an address, if any. */
function autoAccountExistingUser(PDO $db, string $email): ?array {
    return zeffyFindUserByEmail($db, $email);
}

/**
 * People waiting for an account: Zeffy buyers with no account yet who haven't
 * been handled before. Members first, then the most recent buyers.
 * Each item: email, first_name, last_name, kind, plan, expires, tickets, last_bought.
 */
function autoAccountCandidates(PDO $db, int $limit = 0): array {
    $rows = $db->query("SELECT p.* FROM zeffy_pending_payments p
                        WHERE NOT EXISTS (SELECT 1 FROM auto_accounts a WHERE a.email = lower(p.email))
                        ORDER BY p.bought_at IS NULL, p.bought_at ASC, p.id ASC")->fetchAll();
    $today  = date('Y-m-d');
    $people = [];
    foreach ($rows as $r) {
        $email = strtolower(trim($r['email']));
        if ($email === '') continue;
        $p = $people[$email] ?? [
            'email' => $email, 'first_name' => '', 'last_name' => '', 'kind' => 'non_member',
            'plan' => null, 'expires' => null, 'tickets' => 0, 'last_bought' => null,
        ];
        $raw = json_decode($r['raw_data'] ?: '{}', true) ?: [];
        $f = trim((string)($raw['First Name'] ?? $raw['first_name'] ?? ''));
        $l = trim((string)($raw['Last Name'] ?? $raw['last_name'] ?? ''));
        if ($f !== '') { $p['first_name'] = $f; $p['last_name'] = $l; }   // latest name wins
        if ($r['bought_at']) $p['last_bought'] = $r['bought_at'];

        if ((int)$r['is_membership'] === 1) {
            $bought  = $r['bought_at'] ? date('Y-m-d', strtotime($r['bought_at'])) : $today;
            $expires = date('Y-m-d', strtotime($bought . ' +1 year'));
            if ($expires >= $today && ($p['expires'] === null || $expires > $p['expires'])) {
                $tier = zeffyResolveTier($db, ['ticket_type' => $r['ticket_type'], 'amount' => $r['amount'], '_raw' => $raw]);
                $p['kind'] = 'member';
                $p['plan'] = $tier['name'];
                $p['expires'] = $expires;
            }
        } else {
            $p['tickets']++;
        }
        $people[$email] = $p;
    }

    // Drop anyone who already has a verified account: they get no email, their
    // purchases are attached by autoAccountsLinkExisting().
    $people = array_filter($people, fn($p) => !autoAccountExistingUser($db, $p['email']));

    usort($people, function ($a, $b) {
        if ($a['kind'] !== $b['kind']) return $a['kind'] === 'member' ? -1 : 1;
        return strcmp((string)$b['last_bought'], (string)$a['last_bought']);
    });
    return $limit > 0 ? array_slice($people, 0, $limit) : array_values($people);
}

/**
 * Create the account for one candidate and attach all their Zeffy purchases.
 * An unverified sign-up with the same email (never confirmed, so possibly not
 * the real owner) is taken over: the emailed owner gets it.
 * Returns the user id, or null for an unusable address.
 */
function autoAccountCreate(PDO $db, array $c): ?int {
    $email = $c['email'];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $db->prepare("INSERT OR IGNORE INTO auto_accounts (email, kind, last_error) VALUES (?,?,?)")
           ->execute([$email, $c['kind'], 'Invalid email address']);
        return null;
    }

    $db->beginTransaction();
    try {
        // Not a valid hash, so no password can match it. Replaced when the email goes out.
        $unusable = '!pending-' . bin2hex(random_bytes(16));
        $existing = $db->prepare("SELECT id FROM users WHERE lower(email)=? LIMIT 1");
        $existing->execute([$email]);
        $uid = $existing->fetchColumn();

        if ($uid) {
            $db->prepare("UPDATE users SET password=?, email_verified=1, verification_token=NULL, verification_expires=NULL,
                              invite_pending=1, invited_at=CURRENT_TIMESTAMP, must_change_password=1,
                              first_name=CASE WHEN ?<>'' THEN ? ELSE first_name END,
                              last_name=CASE WHEN ?<>'' THEN ? ELSE last_name END
                          WHERE id=?")
               ->execute([$unusable, $c['first_name'], $c['first_name'], $c['first_name'], $c['last_name'], $uid]);
        } else {
            $db->prepare("INSERT INTO users (email, password, first_name, last_name, role, email_verified,
                              invite_pending, invited_at, must_change_password, membership_status)
                          VALUES (?,?,?,?,'non_member',1,1,CURRENT_TIMESTAMP,1,'none')")
               ->execute([$email, $unusable, $c['first_name'], $c['last_name']]);
            $uid = $db->lastInsertId();
        }
        $uid = (int)$uid;

        $db->prepare("INSERT INTO auto_accounts (email, user_id, kind) VALUES (?,?,?)")
           ->execute([$email, $uid, $c['kind']]);

        // Attaches tickets, and for members sets role/plan/expiry (1 year from purchase).
        zeffyReconcilePending($db, $uid);
        $db->commit();
        return $uid;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** Membership plan/expiry and Zeffy tickets on an account, for the email. */
function autoAccountSummary(PDO $db, int $userId): array {
    $u = $db->prepare("SELECT membership_status, membership_expiry FROM users WHERE id=?");
    $u->execute([$userId]);
    $user = $u->fetch() ?: [];

    $plan = null; $expires = null;
    if (($user['membership_status'] ?? '') === 'active') {
        $m = $db->prepare("SELECT tier_name, expires_at FROM memberships WHERE user_id=? AND status='active' ORDER BY id DESC LIMIT 1");
        $m->execute([$userId]);
        $row = $m->fetch();
        $plan    = $row['tier_name'] ?? 'Member';
        $expires = $row['expires_at'] ?? $user['membership_expiry'];
    }

    $tickets = [];
    $t = $db->prepare("SELECT * FROM zeffy_purchases WHERE user_id=? ORDER BY bought_at DESC, id DESC");
    $t->execute([$userId]);
    foreach ($t->fetchAll() as $row) {
        if (zeffyIsMembershipPayment($row)) continue;
        $tickets[] = ['title' => $row['form_title'], 'details' => zeffyPurchaseDisplay($row)['details']];
    }
    return ['plan' => $plan, 'expires' => $expires, 'tickets' => $tickets];
}

/**
 * Email an account its username + a fresh temporary password + set-password link.
 * Used for the welcome email, retries, and the one-week reminder.
 */
function autoAccountSend(PDO $db, int $userId, bool $isReminder = false): bool {
    $s = $db->prepare("SELECT u.id, u.email, u.first_name, a.kind
                       FROM users u JOIN auto_accounts a ON a.user_id = u.id
                       WHERE u.id=? AND u.account_status='active'");   // never email a deactivated or deleted account
    $s->execute([$userId]);
    $u = $s->fetch();
    if (!$u) return false;

    $temp  = autoAccountTempPassword();
    $token = bin2hex(random_bytes(32));
    $db->prepare("UPDATE users SET password=?, must_change_password=1, invite_pending=1,
                      reset_token=?, reset_expires=?, login_attempts=0, locked_until=NULL WHERE id=?")
       ->execute([password_hash($temp, PASSWORD_DEFAULT), $token,
                  date('Y-m-d H:i:s', time() + AUTO_ACCOUNT_LINK_EXPIRES), $userId]);

    $kind = $u['kind'];
    $summary = autoAccountSummary($db, $userId);
    if ($summary['plan']) $kind = 'member';   // e.g. bought a membership after the account was made

    $ok = false; $err = null;
    try {
        $ok = mailAutoAccount($u['email'], $u['first_name'], $kind, $temp, $token, $summary, $isReminder);
        if (!$ok) $err = 'The email could not be sent';
    } catch (Throwable $e) {
        $err = substr($e->getMessage(), 0, 200);
    }

    if ($ok) {
        $col = $isReminder ? 'reminder_sent_at' : 'welcome_sent_at';
        $db->prepare("UPDATE auto_accounts SET $col=CURRENT_TIMESTAMP, last_error=NULL WHERE user_id=?")->execute([$userId]);
    } else {
        $db->prepare("UPDATE auto_accounts SET attempts=attempts+1, last_error=? WHERE user_id=?")->execute([$err, $userId]);
    }
    return $ok;
}

/** Called when the person chooses their own password: no more reminders. */
function autoAccountMarkActivated(PDO $db, int $userId): void {
    $db->prepare("UPDATE auto_accounts SET activated_at=COALESCE(activated_at, CURRENT_TIMESTAMP) WHERE user_id=?")
       ->execute([$userId]);
}

/**
 * Members whose year is up go back to non-member. Staff keep their staff role.
 * Runs every hour whether or not automatic accounts are switched on.
 */
function autoAccountsExpireMemberships(PDO $db): int {
    $today = date('Y-m-d');
    $s = $db->prepare("SELECT id FROM users WHERE membership_status='active'
                       AND membership_expiry IS NOT NULL AND membership_expiry <> '' AND membership_expiry < ?");
    $s->execute([$today]);
    $ids = $s->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $db->prepare("UPDATE memberships SET status='expired' WHERE user_id=? AND status='active'")->execute([$id]);
        $db->prepare("UPDATE users SET membership_status='expired',
                          role=CASE WHEN role='member' THEN 'non_member' ELSE role END WHERE id=?")->execute([$id]);
    }
    return count($ids);
}

/** Attach waiting purchases to people who already have a verified account (no email). */
function autoAccountsLinkExisting(PDO $db): int {
    $linked = 0;
    $emails = $db->query("SELECT DISTINCT lower(email) FROM zeffy_pending_payments")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($emails as $email) {
        $user = autoAccountExistingUser($db, $email);
        if ($user) $linked += zeffyReconcilePending($db, (int)$user['id']);
    }
    return $linked;
}

/**
 * One run of the hourly job. $force runs it even when switched off (used only by
 * tests and the CLI with --force). Returns counts of what happened.
 */
function autoAccountsRun(PDO $db, bool $force = false): array {
    // Forcing is for testing only: it never applies when real emails would go out.
    if (MAIL_PROVIDER !== 'log') $force = false;

    $stats = ['expired_memberships' => 0, 'linked_purchases' => 0, 'created' => 0, 'welcome_sent' => 0,
              'reminders_sent' => 0, 'failed' => 0, 'invalid' => 0, 'enabled' => autoAccountsEnabled(), 'skipped' => null];

    // Never let two runs (cron + "Run now") overlap.
    $lock = fopen(dirname(DB_PATH) . '/auto_accounts.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        $stats['skipped'] = 'Another run is already in progress.';
        return $stats;
    }

    try {
        $stats['expired_memberships'] = autoAccountsExpireMemberships($db);

        if (!$stats['enabled'] && !$force) {
            $stats['skipped'] = 'Automatic accounts are switched off.';
            return autoAccountsFinishRun($stats);
        }
        if (!$force && ($problem = autoAccountsSiteUrlProblem())) {
            $stats['skipped'] = $problem;
            return autoAccountsFinishRun($stats);
        }

        $stats['linked_purchases'] = autoAccountsLinkExisting($db);
        $budget = autoAccountsBatchSize();

        // 1. Retry welcome emails that failed last time.
        $retry = $db->prepare("SELECT a.user_id FROM auto_accounts a JOIN users u ON u.id=a.user_id
                               WHERE a.welcome_sent_at IS NULL AND a.attempts < ? AND u.account_status='active'
                               ORDER BY a.created_at LIMIT ?");
        $retry->execute([AUTO_ACCOUNT_MAX_ATTEMPTS, $budget]);
        foreach ($retry->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $budget--;
            autoAccountSend($db, (int)$uid) ? $stats['welcome_sent']++ : $stats['failed']++;
        }

        // 2. New accounts.
        if ($budget > 0) {
            foreach (autoAccountCandidates($db, $budget) as $c) {
                $uid = autoAccountCreate($db, $c);
                if (!$uid) { $stats['invalid']++; continue; }
                $stats['created']++;
                $budget--;
                autoAccountSend($db, $uid) ? $stats['welcome_sent']++ : $stats['failed']++;
            }
        }

        // 3. One reminder, a week after the welcome email, if they still haven't set a password.
        if ($budget > 0) {
            $rem = $db->prepare("SELECT a.user_id FROM auto_accounts a JOIN users u ON u.id=a.user_id
                                 WHERE a.welcome_sent_at IS NOT NULL AND a.welcome_sent_at <= ?
                                   AND a.reminder_sent_at IS NULL AND a.activated_at IS NULL
                                   AND u.must_change_password=1 AND a.attempts < ? AND u.account_status='active'
                                 ORDER BY a.welcome_sent_at LIMIT ?");
            $rem->execute([date('Y-m-d H:i:s', time() - AUTO_ACCOUNT_REMINDER_AFTER), AUTO_ACCOUNT_MAX_ATTEMPTS, $budget]);
            foreach ($rem->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                autoAccountSend($db, (int)$uid, true) ? $stats['reminders_sent']++ : $stats['failed']++;
            }
        }
        return autoAccountsFinishRun($stats);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function autoAccountsFinishRun(array $stats): array {
    putSetting('auto_accounts_last_run', date('Y-m-d H:i:s'));
    putSetting('auto_accounts_last_result', json_encode($stats));
    return $stats;
}

/** Numbers and lists for the admin panel. */
function autoAccountsStatus(PDO $db): array {
    $waiting = autoAccountCandidates($db);
    $counts = $db->query("SELECT
            SUM(welcome_sent_at IS NOT NULL) AS sent,
            SUM(reminder_sent_at IS NOT NULL) AS reminded,
            SUM(activated_at IS NOT NULL) AS activated,
            SUM(welcome_sent_at IS NULL AND user_id IS NOT NULL) AS unsent,
            SUM(user_id IS NULL) AS invalid
        FROM auto_accounts")->fetch() ?: [];
    $recent = $db->query("SELECT a.email, a.kind, a.welcome_sent_at, a.reminder_sent_at, a.activated_at, a.last_error,
                                 u.first_name, u.last_name
                          FROM auto_accounts a LEFT JOIN users u ON u.id=a.user_id
                          ORDER BY COALESCE(a.welcome_sent_at, a.created_at) DESC LIMIT 100")->fetchAll();
    return [
        'enabled'         => autoAccountsEnabled(),
        'batch'           => autoAccountsBatchSize(),
        'site_problem'    => autoAccountsSiteUrlProblem(),
        'site_url'        => SITE_URL,
        'waiting_members' => count(array_filter($waiting, fn($p) => $p['kind'] === 'member')),
        'waiting_tickets' => count(array_filter($waiting, fn($p) => $p['kind'] !== 'member')),
        'waiting'         => array_slice($waiting, 0, 500),
        'sent'            => (int)($counts['sent'] ?? 0),
        'reminded'        => (int)($counts['reminded'] ?? 0),
        'activated'       => (int)($counts['activated'] ?? 0),
        'unsent'          => (int)($counts['unsent'] ?? 0),
        'invalid'         => (int)($counts['invalid'] ?? 0),
        'recent'          => $recent,
        'last_run'        => getSetting('auto_accounts_last_run', ''),
        'last_result'     => json_decode(getSetting('auto_accounts_last_result', '') ?: 'null', true),
    ];
}
