<?php
/**
 * auth.php — Ottawa Tamil Sangam · Auth Layer
 * Session-based authentication with role enforcement.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

const ROLES = ['non_member', 'member', 'coordinator', 'admin'];

function ots_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_name('OTS_SESSION');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }
}

/** Returns current user array or null */
function getCurrentUser(): ?array {
    ots_session();
    if (empty($_SESSION['user_id'])) return null;
    try {
        $db = getDB();
        $stmt = $db->prepare(
            "SELECT id, email, first_name, last_name, role, extra_roles, membership_number, membership_expiry, membership_status, phone, email_verified,
                    committee_title
             FROM users WHERE id = ? AND account_status = 'active' LIMIT 1"   // deactivated or deleted: signed out
        );
        $stmt->execute([$_SESSION['user_id']]);
        return $stmt->fetch() ?: null;
    } catch (Exception) {
        return null;
    }
}

/**
 * Returns all roles for a user as an array (primary role + any extra_roles).
 * Extra roles are stored as a JSON array in the extra_roles column.
 */
function getUserRoles(array $u): array {
    $primary = $u['role'] ?? 'non_member';
    $extra   = json_decode($u['extra_roles'] ?? '[]', true);
    $extra   = is_array($extra) ? $extra : [];
    return array_values(array_unique(array_filter(array_merge([$primary], $extra))));
}

/** Check whether a user has at least one of the given role(s) */
function userHasRole(array $u, array|string $roles): bool {
    return (bool) array_intersect(getUserRoles($u), (array)$roles);
}

/**
 * True while answering a request to api.php. The panels read every api.php answer as JSON, so a
 * refusal there must be JSON too: a web page (or a redirect to one) left them stuck, e.g. an image
 * upload that said "Uploading…" for ever.
 */
function isApiRequest(): bool {
    return basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) === 'api.php';
}

function apiRefuse(int $code, string $message): void {   // ends the request
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => $message]);
    exit;
}

/** The signed-in user, or: redirect to home with the sign-in prompt (a JSON refusal from api.php). */
function requireLogin(): array {
    $user = getCurrentUser();
    if (!$user) {
        if (isApiRequest()) apiRefuse(401, 'You have been signed out. Please sign in again.');
        header('Location: index.php?need_login=1');
        exit;
    }
    return $user;
}

/** Require one of the given roles (checks all roles, including extra_roles) */
function requireRole(array|string $roles): array {
    $user = requireLogin();
    if (!userHasRole($user, $roles)) {
        if (isApiRequest()) apiRefuse(403, 'Access Denied: you do not have permission to do that.');
        http_response_code(403);
        die('<h1>403: Access Denied</h1><p>You do not have permission to view this page.</p>');
    }
    return $user;
}

function isAdmin(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, 'admin');
}

function isCoordinator(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, ['coordinator', 'admin']);
}

/** Any specialist staff role (routes to coordinator panel) */
function isStaff(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, [
        'admin', 'coordinator',
        'social_media', 'membership_coordinator',
        'cultural_coordinator', 'sports_coordinator',
    ]);
}

function isSocialMedia(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, ['social_media', 'admin']);
}

function isMembershipCoordinator(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, ['membership_coordinator', 'admin']);
}

/** A usable email address: a valid format with a real-looking domain ("name@example.com", not "name@example"). */
function validEmail(string $email): bool {
    return (bool)filter_var($email, FILTER_VALIDATE_EMAIL) && (bool)preg_match('/@[^@\s]+\.[A-Za-z]{2,}$/', $email);
}

/** How long the emailed "delete my account" link works, in seconds. */
const ACCOUNT_DELETE_EXPIRES = 86400;

/** Longest message the contact form takes, in characters. */
const CONTACT_MESSAGE_MAX = 5000;

/** Who writes the website's posts: they can add, edit and delete any post. */
const POST_MANAGE_ROLES = ['admin', 'coordinator', 'social_media'];
/** The two kinds of post. */
const POST_TYPES = ['announcement' => 'Announcement', 'news' => 'News'];

/** Who works on events in the panels: edit them, add their pictures and photo galleries, manage agendas. */
const EVENT_MANAGE_ROLES = ['admin', 'coordinator', 'cultural_coordinator', 'sports_coordinator', 'social_media'];
/** Of those, who can also add events and change every detail (date, times, place, prices, ticket link,
 *  shown or hidden). The others change only an event's description and picture. Deleting is admin-only. */
const EVENT_FULL_EDIT_ROLES = ['admin', 'social_media'];

function isEventCoordinator(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, EVENT_MANAGE_ROLES);
}

/** Can upload/manage slideshow and event galleries */
function canManageMedia(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, [
        'admin', 'coordinator',
        'social_media', 'cultural_coordinator', 'sports_coordinator',
    ]);
}

/** Can edit site content text sections */
function canEditContent(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    return $u && userHasRole($u, ['admin', 'coordinator', 'social_media']);
}

function isMember(?array $user = null): bool {
    $user ??= getCurrentUser();
    return $user !== null;
}

/** True for any staff role, member role, or users with active paid membership */
function isActiveMember(?array $user = null): bool {
    $u = $user ?? getCurrentUser();
    if (!$u) return false;
    if (userHasRole($u, ['admin', 'coordinator', 'member',
        'social_media', 'membership_coordinator', 'cultural_coordinator', 'sports_coordinator'])) return true;
    return ($u['membership_status'] ?? 'none') === 'active';
}

/** Human-readable label for a single role slug */
function roleLabel(string $role): string {
    return [
        'admin'                  => 'Admin',
        'coordinator'            => 'Coordinator',
        'social_media'           => 'Social Media',
        'membership_coordinator' => 'Membership Coord.',
        'cultural_coordinator'   => 'Cultural Coord.',
        'sports_coordinator'     => 'Sports Coord.',
        'member'                 => 'Member',
        'non_member'             => 'Non-Member',
    ][$role] ?? ucwords(str_replace('_', ' ', $role));
}

/** Human-readable labels for all roles a user holds, joined by ' / ' */
function roleLabels(array $user): string {
    return implode(' / ', array_map('roleLabel', getUserRoles($user)));
}

/** Executive committee titles always offered in User Management, with any others listed on the Committee page. */
const COMMITTEE_TITLES = ['President', 'Vice President', 'Secretary', 'Treasurer'];

/** Titles for the "Committee title" choice: the Committee page's roles in page order, then any standard ones it lacks. */
function committeeTitleOptions(PDO $db): array {
    $page = $db->query("SELECT role_english FROM committee_members WHERE trim(role_english) <> ''
                        ORDER BY display_order, id")->fetchAll(PDO::FETCH_COLUMN);
    $seen = [];
    foreach (array_merge($page, COMMITTEE_TITLES) as $t) {
        $t = trim($t);
        if ($t !== '' && !isset($seen[strtolower($t)])) $seen[strtolower($t)] = $t;
    }
    return array_values($seen);
}

/**
 * What a person is called next to their name on announcements: their committee title
 * ("Secretary") or else their coordinator job. Never Admin or Member: those are access levels.
 */
function publicTitle(array $u): string {
    $title = trim($u['committee_title'] ?? '');
    if ($title !== '') return $title;
    $jobs = [
        'cultural_coordinator'   => 'Cultural Coordinator',
        'sports_coordinator'     => 'Sports Coordinator',
        'membership_coordinator' => 'Membership Coordinator',
        'social_media'           => 'Social Media Coordinator',
        'coordinator'            => 'Coordinator',
    ];
    $roles = getUserRoles($u);
    foreach ($jobs as $role => $name) if (in_array($role, $roles, true)) return $name;
    return '';
}

/**
 * Posts selected with the author's role, extra_roles and committee_title (as author_role,
 * author_extra_roles, author_committee_title): adds author_title and drops those three,
 * so the public posts feed never shows anyone's access level.
 */
function withAuthorTitles(array $posts): array {
    foreach ($posts as &$p) {
        $p['author_title'] = isset($p['author_role']) ? publicTitle([
            'role'            => $p['author_role'],
            'extra_roles'     => $p['author_extra_roles'] ?? '[]',
            'committee_title' => $p['author_committee_title'] ?? '',
        ]) : '';
        unset($p['author_role'], $p['author_extra_roles'], $p['author_committee_title']);
        // A deleted account has no name left, so its posts show no author.
        $p['author_name'] = trim((string)($p['author_name'] ?? ''));
    }
    return $posts;
}

// ─── Memberships ────────────────────────────────────────────────────────────

/**
 * SQL for the id of a person's current membership: the one in force (active, or cancelled but
 * not yet ended), else the one that ends last. Not "the newest record": renewals imported from
 * Zeffy are often created in the same second as the year before, so creation order is a tie.
 */
function currentMembershipSql(string $userIdSql = 'u.id'): string {
    return "(SELECT cm.id FROM memberships cm WHERE cm.user_id = $userIdSql
             ORDER BY (cm.status IN ('active','cancelled')) DESC, cm.expires_at DESC, cm.id DESC LIMIT 1)";
}

/** A membership's family_members column as a list of names. */
function familyList($json): array {
    $list = json_decode((string)$json, true);
    return is_array($list) ? array_values(array_filter(array_map('strval', $list), fn($n) => trim($n) !== '')) : [];
}

// ─── Deactivating accounts ──────────────────────────────────────────────────

// What sign-in says for an email with no usable account. A deactivated or deleted account gets
// exactly the same answer as an email that was never registered, so nothing hints that it exists.
const LOGIN_NOT_FOUND = 'We couldn\'t find an account with that email and password.';

/**
 * Deactivate ('inactive') or reactivate ('active') an account; $byId is who did it. Callers check
 * permission. Deactivating also cancels any link already emailed to them (password reset,
 * invitation, email or Zeffy-email confirmation), so none of those can be used to get back in.
 */
function accountSetStatus(PDO $db, int $id, string $status, int $byId): void {
    $cancelLinks = $status === 'inactive'
        ? ", reset_token=NULL, reset_expires=NULL, verification_token=NULL, verification_expires=NULL,
           zeffy_email_pending=NULL, zeffy_email_token=NULL, zeffy_email_expires=NULL"
        : "";
    $db->prepare("UPDATE users SET account_status=?, status_changed_at=CURRENT_TIMESTAMP, status_changed_by=?,
                         login_attempts=0, locked_until=NULL $cancelLinks
                  WHERE id=? AND account_status<>'deleted'")
       ->execute([$status, $byId, $id]);
}

// ─── Auth Actions ───────────────────────────────────────────────────────────

function authLogin(string $email, string $password): array {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
    $stmt->execute([strtolower(trim($email))]);
    $user = $stmt->fetch();

    // No account, or a deactivated or deleted one: the same answer either way, checked before the
    // password, attempt counter and lockout, which would otherwise show that the account exists.
    if (!$user || ($user['account_status'] ?? 'active') !== 'active') {
        return ['success' => false, 'error' => LOGIN_NOT_FOUND];
    }

    // Check lockout
    if (!empty($user['locked_until'])) {
        $lockedUntil = strtotime($user['locked_until']);
        if ($lockedUntil > time()) {
            $remaining = ceil(($lockedUntil - time()) / 60);
            return ['success' => false, 'error' => "Account locked due to too many failed attempts. Try again in {$remaining} minute(s)."];
        }
    }

    if (!password_verify($password, $user['password'])) {
        // Increment failed attempts
        $attempts = (int)($user['login_attempts'] ?? 0) + 1;
        if ($attempts >= MAX_LOGIN_ATTEMPTS) {
            $lockedUntil = date('Y-m-d H:i:s', time() + LOCKOUT_MINUTES * 60);
            $db->prepare("UPDATE users SET login_attempts=?, locked_until=? WHERE id=?")
               ->execute([$attempts, $lockedUntil, $user['id']]);
            return ['success' => false, 'error' => 'Too many failed attempts. Account locked for ' . LOCKOUT_MINUTES . ' minutes.'];
        }
        $db->prepare("UPDATE users SET login_attempts=? WHERE id=?")
           ->execute([$attempts, $user['id']]);
        $remaining = MAX_LOGIN_ATTEMPTS - $attempts;
        return ['success' => false, 'error' => "Invalid email or password. {$remaining} attempt(s) remaining."];
    }

    // Check email verification requirement
    if (EMAIL_VERIFY_REQUIRED && empty($user['email_verified'])) {
        return [
            'success'    => false,
            'error'      => 'Please verify your email first. Check your inbox.',
            'unverified' => true,
        ];
    }

    // Success: reset lockout fields
    $db->prepare("UPDATE users SET login_attempts=0, locked_until=NULL WHERE id=?")
       ->execute([$user['id']]);

    // Logged in with an emailed temporary password: choose a real one first.
    // No session yet, so the account can't be used until that's done.
    if (!empty($user['must_change_password'])) {
        $token = $user['reset_token'];
        if (!$token || !$user['reset_expires'] || strtotime($user['reset_expires']) <= time()) {
            $token = bin2hex(random_bytes(32));
            $db->prepare("UPDATE users SET reset_token=?, reset_expires=? WHERE id=?")
               ->execute([$token, date('Y-m-d H:i:s', time() + PASSWORD_RESET_EXPIRES), $user['id']]);
        }
        return [
            'success'              => true,
            'must_change_password' => true,
            'redirect'             => 'reset.php?token=' . urlencode($token),
        ];
    }

    ots_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $user['id'];

    return [
        'success' => true,
        'user' => [
            'id'    => $user['id'],
            'name'  => $user['first_name'] . ' ' . $user['last_name'],
            'role'  => $user['role'],
            'email' => $user['email'],
        ],
        'redirect' => '',   // stay on the page they signed in from (the home page from the menu)
    ];
}

function authRegister(array $data): array {
    $required = ['email','password','first_name','last_name'];
    foreach ($required as $f) {
        if (empty($data[$f])) return ['success' => false, 'error' => "Field '$f' is required."];
    }

    $email = strtolower(trim($data['email']));
    if (!validEmail($email)) {
        return ['success' => false, 'error' => 'Invalid email address.'];
    }
    if (strlen($data['password']) < 8) {
        return ['success' => false, 'error' => 'Password must be at least 8 characters.'];
    }

    $db = getDB();
    $exists = $db->prepare("SELECT account_status FROM users WHERE email=?");
    $exists->execute([$email]);
    $existing = $exists->fetch();
    // A deactivated account still owns its email (an admin may reactivate it). Sign-in says it
    // isn't found, so don't say "already registered" here: point them to someone who can help.
    if ($existing && $existing['account_status'] !== 'active') {
        return ['success' => false, 'error' => 'That email can\'t be used to create an account. Please email admin@ottawatamilsangam.com for help.'];
    }
    if ($existing) return ['success' => false, 'error' => 'That email is already registered.'];

    $hash    = password_hash($data['password'], PASSWORD_DEFAULT);
    $memNum  = null;   // the database assigns the member ID (see _memberIds in db.php)

    // Generate verification token
    $verifyToken   = bin2hex(random_bytes(32));
    $verifyExpires = date('Y-m-d H:i:s', time() + EMAIL_VERIFY_EXPIRES);

    $ins = $db->prepare(
        "INSERT INTO users (email, password, first_name, last_name, role, membership_number, membership_status, phone,
                            email_verified, verification_token, verification_expires)
         VALUES (?,?,?,?,'non_member',?,'none',?,?,?,?)"
    );
    $ins->execute([
        $email,
        $hash,
        trim($data['first_name']),
        trim($data['last_name']),
        $memNum,
        trim($data['phone'] ?? ''),
        0,             // email_verified = false by default
        $verifyToken,
        $verifyExpires,
    ]);

    $userId = $db->lastInsertId();

    // Try to send verification email
    if (function_exists('mailVerification')) {
        @mailVerification($email, trim($data['first_name']), $verifyToken);
    }

    if (EMAIL_VERIFY_REQUIRED) {
        return [
            'success' => true,
            'verify'  => true,
            'message' => 'Account created! Check your email to verify your account before logging in.',
        ];
    }

    // Auto-login
    ots_session();
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;

    return ['success' => true, 'redirect' => ''];
}

function authLogout(): void {
    ots_session();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

// ─── Password Reset ──────────────────────────────────────────────────────────

function authForgotPassword(string $email): array {
    $db    = getDB();
    $email = strtolower(trim($email));
    // Deactivated accounts get nothing, the same as unknown emails.
    $stmt  = $db->prepare("SELECT id, first_name FROM users WHERE email=? AND account_status='active' LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    // Always return the same message for security (don't leak whether email exists)
    $generic = ['success' => true, 'message' => 'If that email is registered, we sent a password reset link.'];

    if (!$user) return $generic;

    $token   = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + PASSWORD_RESET_EXPIRES);

    $db->prepare("UPDATE users SET reset_token=?, reset_expires=? WHERE id=?")
       ->execute([$token, $expires, $user['id']]);

    if (function_exists('mailPasswordReset')) {
        @mailPasswordReset($email, $user['first_name'], $token);
    }

    return $generic;
}

function authResetPassword(string $token, string $password): array {
    if (strlen($password) < 8) {
        return ['success' => false, 'error' => 'Password must be at least 8 characters.'];
    }

    $db   = getDB();
    $stmt = $db->prepare("SELECT id FROM users WHERE reset_token=? AND reset_expires > CURRENT_TIMESTAMP AND account_status='active' LIMIT 1");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['success' => false, 'error' => 'This reset link has expired or is invalid. Please request a new one.'];
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    // Also completes an admin invitation: the invite link is a reset link with a longer expiry
    $db->prepare("UPDATE users SET password=?, reset_token=NULL, reset_expires=NULL, login_attempts=0, locked_until=NULL,
                      invite_pending=0, email_verified=1, must_change_password=0 WHERE id=?")
       ->execute([$hash, $user['id']]);
    // An automatically created account is now set up: no reminder email.
    $db->prepare("UPDATE auto_accounts SET activated_at=COALESCE(activated_at, CURRENT_TIMESTAMP) WHERE user_id=?")
       ->execute([$user['id']]);

    return ['success' => true, 'message' => 'Password updated successfully. You can now log in.'];
}

// ─── Email Verification ──────────────────────────────────────────────────────

function authVerifyEmail(string $token): array {
    $db   = getDB();
    $stmt = $db->prepare("SELECT id FROM users WHERE verification_token=? LIMIT 1");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['success' => false, 'error' => 'invalid', 'message' => 'This verification link is invalid or has already been used.'];
    }

    // Check expiry
    $exp = $db->prepare("SELECT verification_expires FROM users WHERE id=?");
    $exp->execute([$user['id']]);
    $row = $exp->fetch();
    if ($row && $row['verification_expires'] && strtotime($row['verification_expires']) < time()) {
        return ['success' => false, 'error' => 'expired', 'message' => 'This verification link has expired. Please request a new one.'];
    }

    $db->prepare("UPDATE users SET email_verified=1, verification_token=NULL, verification_expires=NULL WHERE id=?")
       ->execute([$user['id']]);

    return ['success' => true, 'message' => 'Your email has been verified! You can now log in.'];
}

function authResendVerification(int $userId): array {
    $db   = getDB();
    $stmt = $db->prepare("SELECT email, first_name, email_verified FROM users WHERE id=? LIMIT 1");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        return ['success' => false, 'error' => 'User not found.'];
    }
    if ($user['email_verified']) {
        return ['success' => false, 'error' => 'Email is already verified.'];
    }

    $token   = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + EMAIL_VERIFY_EXPIRES);

    $db->prepare("UPDATE users SET verification_token=?, verification_expires=? WHERE id=?")
       ->execute([$token, $expires, $userId]);

    if (function_exists('mailVerification')) {
        @mailVerification($user['email'], $user['first_name'], $token);
    }

    return ['success' => true, 'message' => 'Verification email sent! Check your inbox.'];
}

/**
 * Delete an account: the person and their records go, but the row stays with its member ID (shown as
 * "Deleted account"), so the number is never given to anyone else. Used by admins and by members
 * deleting their own account.
 */
function accountErase(PDO $db, int $uid, int $byId): void {
    require_once __DIR__ . '/zeffy.php';
    $db->beginTransaction();
    try {
        // Zeffy sales are Zeffy's records (the hourly pull would bring them back anyway): they
        // stay in Zeffy Sales under the buyer's email, and attach again if that email signs up.
        zeffyReleasePurchases($db, $uid);
        foreach (['zeffy_purchases', 'memberships', 'tickets', 'event_form_submissions'] as $t) {
            $db->prepare("DELETE FROM $t WHERE user_id=?")->execute([$uid]);   // form answers go with their submission
        }
        // Announcements, events and pages they wrote as an organiser stay (without their name).
        // auto_accounts keeps its row so an account is never created for this email again.
        $db->prepare(
            // The email column must stay unique and filled: "deleted#89" isn't an email address, so
            // no sign-up or invite (which all check the format) can ever claim it first.
            "UPDATE users SET email='deleted#'||id, password='', first_name='', last_name='',
                    role='non_member', extra_roles='[]', committee_title='', phone=NULL,
                    membership_expiry=NULL, membership_status='none', email_verified=0,
                    verification_token=NULL, verification_expires=NULL, reset_token=NULL, reset_expires=NULL,
                    delete_token=NULL, delete_expires=NULL, seen_news_at=NULL, seen_events_at=NULL,
                    login_attempts=0, locked_until=NULL, must_change_password=0, invite_pending=0, invited_at=NULL,
                    zeffy_email=NULL, zeffy_synced_at=NULL, zeffy_verified=0,
                    zeffy_email_pending=NULL, zeffy_email_token=NULL, zeffy_email_expires=NULL,
                    account_status='deleted', status_changed_at=CURRENT_TIMESTAMP, status_changed_by=?
             WHERE id=?"
        )->execute([$byId, $uid]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** The active account an emailed "delete my account" code belongs to, if the code is still good. */
function accountForDeleteCode(PDO $db, string $code): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $code)) return null;
    $st = $db->prepare("SELECT id, email, first_name, last_name, membership_number FROM users
                        WHERE delete_token=? AND delete_expires>? AND account_status='active'");
    $st->execute([hash('sha256', $code), date('Y-m-d H:i:s')]);
    return $st->fetch() ?: null;
}

/** A membership ending within this many days gets a reminder to renew. */
const MEMBERSHIP_WARN_DAYS = 10;

/** Where people buy or renew a membership (Zeffy). Admins can change it with the pricing. */
function membershipRegisterUrl(): string {
    $url = trim(strip_tags(getSiteContent('membership_register_url', '')));
    return preg_match('#^https?://#i', $url) ? $url
         : 'https://www.zeffy.com/en-CA/ticketing/ottawa-tamil-sangams-annual-membership';
}

/**
 * The person's membership at a glance (home page welcome, dashboard):
 * state 'active' | 'ending' (within MEMBERSHIP_WARN_DAYS) | 'ended' | 'none', plus plan, dates and member ID.
 * Organisers without a membership of their own count as 'none' here: this is about what they've paid for.
 */
function membershipSummary(PDO $db, array $user): array {
    $st = $db->prepare("SELECT tier_name, started_at, expires_at, status FROM memberships WHERE user_id=?
                        ORDER BY (status IN ('active','cancelled')) DESC, expires_at DESC, id DESC LIMIT 1");
    $st->execute([$user['id']]);
    $m = $st->fetch() ?: null;
    $expires = $m['expires_at'] ?? ($user['membership_expiry'] ?? null);
    $paying  = ($user['membership_status'] ?? '') === 'active' || userHasRole($user, ['member'])
               || ($m && in_array($m['status'], ['active', 'cancelled'], true));
    $today   = (new DateTime('now', new DateTimeZone('America/Toronto')))->format('Y-m-d');
    $days    = $expires ? (int)round((strtotime($expires) - strtotime($today)) / 86400) : null;
    if ($expires && $days < 0 && ($paying || $m)) $state = 'ended';
    elseif ($paying)                               $state = ($days !== null && $days <= MEMBERSHIP_WARN_DAYS) ? 'ending' : 'active';
    elseif ($m)                                    $state = 'ended';
    else                                           $state = 'none';
    return [
        'state'      => $state,
        'plan'       => $m['tier_name'] ?? '',
        'started'    => $m['started_at'] ?? null,
        'expires'    => $expires,
        'days_left'  => $days,
        'member_id'  => $user['membership_number'] ?? '',
        'renew_url'  => membershipRegisterUrl(),
    ];
}

/**
 * One date style everywhere on the site: 2026-Dec-04 (the browser side is dates.js).
 * Plain dates (event dates, membership dates) are shown as they are. Timestamps the database records
 * itself (created_at and the like) are UTC, so pass $utc = true to show the Ottawa date.
 * The parts are joined with a non-breaking hyphen (looks the same), so a date never splits across two lines.
 */
const DATE_HYPHEN = "\u{2011}";
function fmtDate(?string $v, bool $utc = false, string $fallback = ''): string {
    $v = trim((string)$v);
    if ($v === '') return $fallback;
    try {
        if ($utc) $d = (new DateTime($v, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Toronto'));
        elseif (preg_match('/^\d{4}-\d{2}-\d{2}/', $v, $m)) $d = new DateTime($m[0]);
        else return $v;
        return str_replace('-', DATE_HYPHEN, $d->format('Y-M-d'));
    } catch (Exception) {
        return $v;
    }
}

/** A UTC timestamp as Ottawa date and time: 2026-Dec-04 6:30 PM. */
function fmtDateTime(?string $v, string $fallback = ''): string {
    $v = trim((string)$v);
    if ($v === '') return $fallback;
    try {
        return str_replace('-', DATE_HYPHEN, (new DateTime($v, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Toronto'))->format('Y-M-d g:i A'));
    } catch (Exception) {
        return $v;
    }
}

/** Picture shown for an event that doesn't have its own yet. */
const EVENT_DEFAULT_IMAGE = 'assets/event-default.svg';
