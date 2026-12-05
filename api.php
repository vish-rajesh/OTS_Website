<?php
/**
 * api.php — Ottawa Tamil Sangam · REST API
 * All panel actions are routed through here via fetch().
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/zeffy.php';
require_once __DIR__ . '/auto_accounts.php';
require_once __DIR__ . '/agenda_lib.php';
require_once __DIR__ . '/sponsors_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'];

// Read JSON body if applicable
$body = [];
$rawInput = file_get_contents('php://input');
if ($rawInput && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
    $body = json_decode($rawInput, true) ?? [];
}
$input = array_merge($_POST, $body);

// Action may come from the query string, a form field, or the JSON body.
$action = $_GET['action'] ?? $_POST['action'] ?? $body['action'] ?? '';

try {
    switch ($action) {

        // ── PUBLIC ──────────────────────────────────────────────────────────
        case 'login':
            requireMethod('POST');
            $loginResult = authLogin($input['email'] ?? '', $input['password'] ?? '');
            // Apply any Zeffy purchases that arrived before this account existed.
            if (!empty($loginResult['success']) && !empty($_SESSION['user_id'])) {
                try { zeffyReconcilePending(getDB(), (int)$_SESSION['user_id']); } catch (Exception) {}
            }
            echo json_encode($loginResult);
            break;

        case 'register':
            requireMethod('POST');
            $regResult = authRegister($input);
            // If the new account was auto-logged-in, reconcile pending Zeffy payments now.
            if (!empty($regResult['success']) && !empty($_SESSION['user_id'])) {
                try { zeffyReconcilePending(getDB(), (int)$_SESSION['user_id']); } catch (Exception) {}
            }
            echo json_encode($regResult);
            break;

        case 'logout':
            authLogout();
            echo json_encode(['success' => true, 'redirect' => 'index.php']);
            break;

        case 'forgot_password':
            requireMethod('POST');
            $email = trim($input['email'] ?? '');
            if (!$email) { echo json_encode(['success'=>false,'error'=>'Email is required.']); break; }
            echo json_encode(authForgotPassword($email));
            break;

        case 'reset_password':
            requireMethod('POST');
            $token    = trim($input['token']    ?? '');
            $password = trim($input['password'] ?? '');
            if (!$token || !$password) { echo json_encode(['success'=>false,'error'=>'Token and password are required.']); break; }
            echo json_encode(authResetPassword($token, $password));
            break;

        case 'verify_email':
            requireMethod('POST');
            $token = trim($input['token'] ?? '');
            if (!$token) { echo json_encode(['success'=>false,'error'=>'Token is required.']); break; }
            echo json_encode(authVerifyEmail($token));
            break;

        case 'resend_verification':
            requireMethod('POST');
            $user = requireLogin();
            echo json_encode(authResendVerification((int)$user['id']));
            break;

        case 'zeffy_webhook':
            // Public endpoint hit by Zapier ("New Zeffy payment → POST here").
            // Authenticated by a shared secret token, NOT a user session.
            requireMethod('POST');
            $db = getDB();

            $token = $_GET['token']
                ?? ($_SERVER['HTTP_X_ZEFFY_TOKEN'] ?? null)
                ?? ($input['token'] ?? '');
            if (!hash_equals(zeffyWebhookSecret(), (string)$token)) {
                http_response_code(401);
                echo json_encode(['success' => false, 'error' => 'Invalid or missing webhook token.']);
                break;
            }

            // Capture the raw payload so an admin can verify field mapping after
            // the first real event (Zeffy's inner field names aren't documented).
            putSetting('zeffy_webhook_last_at', date('Y-m-d H:i:s'));
            putSetting('zeffy_webhook_count', (string)(((int)getSetting('zeffy_webhook_count', '0')) + 1));
            putSetting('zeffy_webhook_last_payload', substr(json_encode($input, JSON_PRETTY_PRINT), 0, 4000));

            // Zeffy native webhook wraps the payment as {eventType, timestamp, payment:{…}};
            // Zapier/other relays may use different keys. Accept any common shape.
            $payload = $input;
            foreach (['payment', 'data', 'payload', 'object', 'order', 'donation'] as $k) {
                if (isset($input[$k]) && is_array($input[$k])) { $payload = $input[$k]; break; }
            }

            // Ignore refund/cancellation/dispute events — only completed purchases activate.
            $eventType = strtolower((string)($input['eventType'] ?? $input['event'] ?? $input['type'] ?? ''));
            $norm  = ZeffyAPI::normalizePayment($payload);
            if (($eventType && preg_match('/refund|cancel|dispute|fail|void/', $eventType)) || zeffyIsRefunded($norm)) {
                $removed = zeffyRemoveRefunded($db, $norm);
                echo json_encode(['success' => true, 'ignored' => true, 'removed' => $removed,
                                  'message' => 'Refunded or cancelled payment: not counted.']);
                break;
            }
            $email = strtolower(trim($norm['buyer_email'] ?? ''));
            if ($email === '' || !validEmail($email)) {
                // Respond 2xx so Zeffy doesn't retry a payload we simply can't map.
                echo json_encode(['success' => false, 'error' => 'No valid buyer email found in payload. Check the "last received payload" in Admin → Memberships to adjust field mapping.']);
                break;
            }

            $matched = zeffyFindUserByEmail($db, $email);
            if ($matched) {
                $activated = zeffyApplyPaymentToUser($db, (int)$matched['id'], $norm);
                echo json_encode([
                    'success'   => true,
                    'matched'   => true,
                    'activated' => $activated,
                    'message'   => $activated ? 'Membership activated.' : 'Purchase recorded.',
                ]);
            } else {
                // No account with this email yet — hold it until they register.
                zeffyStorePending($db, $email, $norm);
                echo json_encode([
                    'success' => true,
                    'matched' => false,
                    'message' => 'No account for this email yet. The payment is stored and will apply automatically when they sign up.',
                ]);
            }
            break;

        case 'get_events':
            $db = getDB();
            // Auto-mark events with a past date as non-upcoming (strict past = before today)
            $db->exec("UPDATE events SET is_upcoming=0 WHERE is_upcoming=1 AND event_date IS NOT NULL AND event_date < date('now')");
            // Also restore any that have a future date but were incorrectly marked past
            $db->exec("UPDATE events SET is_upcoming=1 WHERE is_upcoming=0 AND event_date IS NOT NULL AND event_date >= date('now')");
            // Hidden events too for the people who work on events, so they can finish and publish them.
            $where = [];
            if (!(isset($_GET['all']) && isEventCoordinator())) $where[] = 'is_published=1';
            if (isset($_GET['upcoming']))                        $where[] = 'is_upcoming=1';
            $where = $where ? 'WHERE ' . implode(' AND ', $where) : '';
            $rows = $db->query("SELECT * FROM events $where ORDER BY event_date ASC")->fetchAll();
            echo json_encode(['success' => true, 'events' => $rows]);
            break;

        case 'get_posts':
            $db = getDB();
            // Drafts too for the people who write posts (same roles as create/update_post), so they can finish them.
            $viewer    = getCurrentUser();
            $published = isset($_GET['all']) && $viewer && userHasRole($viewer, POST_MANAGE_ROLES)
                       ? '' : 'WHERE is_published=1';
            $rows = $db->query("SELECT p.*, u.first_name||' '||u.last_name AS author_name,
                                       u.role AS author_role, u.extra_roles AS author_extra_roles, u.committee_title AS author_committee_title
                                FROM posts p LEFT JOIN users u ON p.created_by=u.id
                                $published ORDER BY p.created_at DESC")->fetchAll();
            $rows = withAuthorTitles($rows);
            // Announcements don't say who posted them; only the panels' post lists show the author.
            if (!($viewer && isStaff($viewer))) {
                foreach ($rows as &$r) unset($r['author_name'], $r['author_title'], $r['created_by']);
                unset($r);
            }
            echo json_encode(['success' => true, 'posts' => $rows]);
            break;

        case 'get_site_content':
            $db = getDB();
            $rows = $db->query("SELECT * FROM site_content ORDER BY section_key")->fetchAll();
            $map = [];
            foreach ($rows as $r) $map[$r['section_key']] = $r;
            echo json_encode(['success' => true, 'content' => $map]);
            break;

        case 'get_committee_members':
            $db = getDB();
            $rows = $db->query("SELECT * FROM committee_members ORDER BY display_order ASC, id ASC")->fetchAll();
            echo json_encode(['success' => true, 'members' => $rows]);
            break;

        case 'get_membership_tiers':
            $db = getDB();
            $rows = $db->query("SELECT * FROM membership_tiers ORDER BY display_order ASC, id ASC")->fetchAll();
            echo json_encode(['success' => true, 'tiers' => $rows]);
            break;

        case 'get_slideshow_photos':
            $db = getDB();
            $rows = $db->query("SELECT * FROM slideshow_photos ORDER BY display_order ASC, id ASC")->fetchAll();
            echo json_encode(['success' => true, 'photos' => $rows]);
            break;

        // ── EVENT PHOTOS (public read) ───────────────────────────────────────
        case 'get_event_photos':
            $eventId = (int)($_GET['event_id'] ?? 0);
            if (!$eventId) { echo json_encode(['success'=>false,'error'=>'event_id required']); break; }
            $db   = getDB();
            $stmt = $db->prepare("SELECT * FROM event_photos WHERE event_id=? ORDER BY display_order ASC, created_at ASC");
            $stmt->execute([$eventId]);
            echo json_encode(['success' => true, 'photos' => $stmt->fetchAll()]);
            break;

        // ── EVENT FORMS ──────────────────────────────────────────────────────
        case 'get_event_forms':
            $eventId = (int)($_GET['event_id'] ?? $input['event_id'] ?? 0);
            if (!$eventId) { echo json_encode(['success'=>false,'error'=>'event_id required']); break; }
            $db   = getDB();
            $rows = $db->prepare("SELECT id,form_type,title,description,is_active,deadline,max_submissions
                FROM event_forms WHERE event_id=? ORDER BY form_type ASC");
            $rows->execute([$eventId]);
            $forms = $rows->fetchAll();
            // Attach submission count to each form
            foreach ($forms as &$f) {
                $cnt = $db->prepare("SELECT COUNT(*) FROM event_form_submissions WHERE form_id=?");
                $cnt->execute([$f['id']]);
                $f['submission_count'] = (int)$cnt->fetchColumn();
            }
            unset($f);
            echo json_encode(['success'=>true,'forms'=>$forms]);
            break;

        case 'get_event_form_detail':
            $db     = getDB();
            $formId = (int)($_GET['form_id'] ?? $input['form_id'] ?? 0);
            if (!$formId) {
                // Allow lookup by event_id + form_type (public form flow)
                $evId  = (int)($_GET['event_id'] ?? 0);
                $fType = in_array($_GET['form_type'] ?? '', ['volunteer','performer']) ? $_GET['form_type'] : '';
                if ($evId && $fType) {
                    $row = $db->prepare("SELECT id FROM event_forms WHERE event_id=? AND form_type=? AND is_active=1");
                    $row->execute([$evId, $fType]);
                    $formId = (int)($row->fetchColumn() ?: 0);
                }
            }
            if (!$formId) { echo json_encode(['success'=>false,'error'=>'Form not found']); break; }
            $stmt = $db->prepare("SELECT ef.*,e.title AS event_title FROM event_forms ef
                JOIN events e ON e.id=ef.event_id WHERE ef.id=?");
            $stmt->execute([$formId]);
            $form = $stmt->fetch();
            if (!$form) { echo json_encode(['success'=>false,'error'=>'Form not found']); break; }
            $qStmt = $db->prepare("SELECT * FROM event_form_questions WHERE form_id=? ORDER BY display_order ASC, id ASC");
            $qStmt->execute([$formId]);
            $questions = $qStmt->fetchAll();
            foreach ($questions as &$q) {
                $q['options'] = json_decode($q['options_json'] ?: '[]', true) ?: [];
            }
            unset($q);
            // Check if current user already submitted; include their answers
            $userSubmission = null;
            $u = getCurrentUser();
            if ($u) {
                $subStmt = $db->prepare("SELECT id,status,submitted_at FROM event_form_submissions WHERE form_id=? AND user_id=?");
                $subStmt->execute([$formId, $u['id']]);
                $userSubmission = $subStmt->fetch() ?: null;
                if ($userSubmission) {
                    $aStmt = $db->prepare(
                        "SELECT a.answer_text, q.question_text
                         FROM event_form_answers a
                         JOIN event_form_questions q ON q.id=a.question_id
                         WHERE a.submission_id=? ORDER BY q.display_order ASC, q.id ASC");
                    $aStmt->execute([$userSubmission['id']]);
                    $userSubmission['answers'] = $aStmt->fetchAll();
                }
            }
            echo json_encode(['success'=>true,'form'=>$form,'questions'=>$questions,'user_submission'=>$userSubmission]);
            break;

        case 'save_event_form':
            requireMethod('POST');
            requireRole(['admin','cultural_coordinator','coordinator']);
            $db      = getDB();
            $eventId = (int)($input['event_id'] ?? 0);
            $type    = in_array($input['form_type'] ?? '', ['volunteer','performer']) ? $input['form_type'] : null;
            if (!$eventId || !$type) { echo json_encode(['success'=>false,'error'=>'event_id and form_type required']); break; }
            $user    = getCurrentUser();
            $title   = trim($input['title'] ?? '') ?: ($type === 'volunteer' ? 'Volunteer Sign-Up' : 'Performer Application');
            $desc    = trim($input['description'] ?? '');
            $active  = (int)($input['is_active'] ?? 1);
            $deadline= trim($input['deadline'] ?? '') ?: null;
            $maxSubs = (int)($input['max_submissions'] ?? 0);
            $db->prepare(
                "INSERT INTO event_forms (event_id,form_type,title,description,is_active,deadline,max_submissions,created_by)
                 VALUES (?,?,?,?,?,?,?,?)
                 ON CONFLICT(event_id,form_type) DO UPDATE SET
                   title=excluded.title, description=excluded.description,
                   is_active=excluded.is_active, deadline=excluded.deadline,
                   max_submissions=excluded.max_submissions"
            )->execute([$eventId, $type, $title, $desc, $active, $deadline, $maxSubs, $user['id']]);
            $formId = $db->query("SELECT id FROM event_forms WHERE event_id=$eventId AND form_type='$type'")->fetchColumn();
            echo json_encode(['success'=>true,'form_id'=>(int)$formId]);
            break;

        case 'delete_event_form':
            requireMethod('POST');
            requireRole(['admin','cultural_coordinator','coordinator']);
            $db = getDB();
            $db->prepare("DELETE FROM event_forms WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'save_form_question':
            requireMethod('POST');
            requireRole(['admin','cultural_coordinator','coordinator']);
            $db     = getDB();
            $formId = (int)($input['form_id'] ?? 0);
            $id     = (int)($input['id'] ?? 0);
            $text   = trim($input['question_text'] ?? '');
            $type   = in_array($input['input_type'] ?? '', ['text','textarea','radio','select','checkbox'])
                      ? $input['input_type'] : 'text';
            if (!$formId || !$text) { echo json_encode(['success'=>false,'error'=>'form_id and question_text required']); break; }
            $opts  = json_encode(array_values(array_filter(array_map('trim',
                     is_array($input['options'] ?? null) ? $input['options'] : explode("\n", $input['options'] ?? '')))));
            $wl    = (int)($input['word_limit'] ?? 0);
            $cl    = (int)($input['char_limit'] ?? 0);
            $req   = (int)($input['is_required'] ?? 1);
            $order = (int)($input['display_order'] ?? 0);
            if ($id) {
                $db->prepare("UPDATE event_form_questions SET question_text=?,input_type=?,options_json=?,word_limit=?,char_limit=?,is_required=?,display_order=? WHERE id=?")
                   ->execute([$text, $type, $opts, $wl, $cl, $req, $order, $id]);
                echo json_encode(['success'=>true,'id'=>$id]);
            } else {
                $maxOrder = $db->prepare("SELECT COALESCE(MAX(display_order),0)+1 FROM event_form_questions WHERE form_id=?");
                $maxOrder->execute([$formId]);
                $db->prepare("INSERT INTO event_form_questions (form_id,question_text,input_type,options_json,word_limit,char_limit,is_required,display_order) VALUES (?,?,?,?,?,?,?,?)")
                   ->execute([$formId, $text, $type, $opts, $wl, $cl, $req, $maxOrder->fetchColumn()]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            }
            break;

        case 'delete_form_question':
            requireMethod('POST');
            requireRole(['admin','cultural_coordinator','coordinator']);
            $db = getDB();
            $db->prepare("DELETE FROM event_form_questions WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'reorder_form_questions':
            requireMethod('POST');
            requireRole(['admin','cultural_coordinator','coordinator']);
            $db   = getDB();
            $upd  = $db->prepare("UPDATE event_form_questions SET display_order=? WHERE id=?");
            foreach (($input['items'] ?? []) as $item) {
                if (isset($item['id'], $item['order'])) $upd->execute([(int)$item['order'], (int)$item['id']]);
            }
            echo json_encode(['success'=>true]);
            break;

        case 'submit_event_form':
            requireMethod('POST');
            $u = requireLogin();
            $db     = getDB();
            $formId = (int)($input['form_id'] ?? 0);
            if (!$formId) { echo json_encode(['success'=>false,'error'=>'form_id required']); break; }
            // Load form
            $form = $db->prepare("SELECT * FROM event_forms WHERE id=? AND is_active=1")->execute([$formId])
                    ? $db->prepare("SELECT * FROM event_forms WHERE id=? AND is_active=1") : null;
            $fStmt = $db->prepare("SELECT * FROM event_forms WHERE id=? AND is_active=1");
            $fStmt->execute([$formId]);
            $form = $fStmt->fetch();
            if (!$form) { echo json_encode(['success'=>false,'error'=>'Form not found or not active']); break; }
            // Check deadline
            if ($form['deadline'] && strtotime($form['deadline']) < time()) {
                echo json_encode(['success'=>false,'error'=>'This form is no longer accepting submissions']); break;
            }
            // Check max submissions
            if ($form['max_submissions'] > 0) {
                $cnt = $db->prepare("SELECT COUNT(*) FROM event_form_submissions WHERE form_id=?");
                $cnt->execute([$formId]);
                if ($cnt->fetchColumn() >= $form['max_submissions']) {
                    echo json_encode(['success'=>false,'error'=>'This form has reached its maximum number of submissions']); break;
                }
            }
            // Check duplicate
            $dup = $db->prepare("SELECT id FROM event_form_submissions WHERE form_id=? AND user_id=?");
            $dup->execute([$formId, $u['id']]);
            if ($dup->fetch()) { echo json_encode(['success'=>false,'error'=>'You have already submitted this form']); break; }
            // Load questions and validate
            $qStmt = $db->prepare("SELECT * FROM event_form_questions WHERE form_id=? ORDER BY display_order ASC");
            $qStmt->execute([$formId]);
            $questions = $qStmt->fetchAll();
            $answers   = $input['answers'] ?? [];
            foreach ($questions as $q) {
                $ans = trim($answers[$q['id']] ?? '');
                if ($q['is_required'] && $ans === '') {
                    echo json_encode(['success'=>false,'error'=>'Please answer: ' . $q['question_text']]); break 2;
                }
                if ($q['word_limit'] > 0 && $ans !== '') {
                    $words = str_word_count($ans);
                    if ($words > $q['word_limit']) {
                        echo json_encode(['success'=>false,'error'=>'Answer to "' . $q['question_text'] . '" exceeds ' . $q['word_limit'] . ' word limit']); break 2;
                    }
                }
                if ($q['char_limit'] > 0 && mb_strlen($ans) > $q['char_limit']) {
                    echo json_encode(['success'=>false,'error'=>'Answer to "' . $q['question_text'] . '" exceeds ' . $q['char_limit'] . ' character limit']); break 2;
                }
            }
            // Insert submission
            $db->prepare("INSERT INTO event_form_submissions (form_id,user_id) VALUES (?,?)")
               ->execute([$formId, $u['id']]);
            $subId = $db->lastInsertId();
            // Insert answers
            $insA = $db->prepare("INSERT INTO event_form_answers (submission_id,question_id,answer_text) VALUES (?,?,?)");
            foreach ($questions as $q) {
                $ans = $answers[$q['id']] ?? '';
                if (is_array($ans)) $ans = implode(', ', $ans);
                $insA->execute([$subId, $q['id'], trim($ans)]);
            }
            echo json_encode(['success'=>true,'submission_id'=>(int)$subId]);
            break;

        case 'get_form_submissions':
            requireRole(['admin','coordinator','cultural_coordinator','sports_coordinator','membership_coordinator']);
            $formId = (int)($_GET['form_id'] ?? $input['form_id'] ?? 0);
            if (!$formId) { echo json_encode(['success'=>false,'error'=>'form_id required']); break; }
            $db   = getDB();
            $stmt = $db->prepare(
                "SELECT s.*, u.first_name, u.last_name, u.email, u.membership_number
                 FROM event_form_submissions s
                 LEFT JOIN users u ON u.id = s.user_id
                 WHERE s.form_id=? ORDER BY s.submitted_at DESC"
            );
            $stmt->execute([$formId]);
            $subs = $stmt->fetchAll();
            // Attach answers to each submission
            foreach ($subs as &$sub) {
                $aStmt = $db->prepare(
                    "SELECT a.answer_text, q.question_text, q.input_type
                     FROM event_form_answers a JOIN event_form_questions q ON q.id=a.question_id
                     WHERE a.submission_id=? ORDER BY q.display_order ASC"
                );
                $aStmt->execute([$sub['id']]);
                $sub['answers'] = $aStmt->fetchAll();
            }
            unset($sub);
            echo json_encode(['success'=>true,'submissions'=>$subs]);
            break;

        case 'update_submission_status':
            requireMethod('POST');
            requireRole(['admin','coordinator','cultural_coordinator','sports_coordinator']);
            $db     = getDB();
            $id     = (int)($input['id'] ?? 0);
            $status = in_array($input['status'] ?? '', ['pending','approved','rejected']) ? $input['status'] : 'pending';
            $notes  = trim($input['admin_notes'] ?? '');
            $db->prepare("UPDATE event_form_submissions SET status=?,admin_notes=? WHERE id=?")->execute([$status, $notes, $id]);
            echo json_encode(['success'=>true]);
            break;

        // ── EVENT MEDIA (videos & links, public read) ────────────────────────
        case 'get_event_media':
            $eventId = (int)($_GET['event_id'] ?? 0);
            if (!$eventId) { echo json_encode(['success'=>false,'error'=>'event_id required']); break; }
            $db   = getDB();
            $stmt = $db->prepare("SELECT * FROM event_media WHERE event_id=? ORDER BY display_order ASC, created_at ASC");
            $stmt->execute([$eventId]);
            echo json_encode(['success' => true, 'media' => $stmt->fetchAll()]);
            break;

        case 'add_event_media':
            requireMethod('POST');
            requireRole(EVENT_MANAGE_ROLES);
            $db      = getDB();
            $eventId = (int)($input['event_id'] ?? 0);
            $url     = trim($input['url'] ?? '');
            $label   = trim($input['label'] ?? '');
            if (!$eventId || !$url) { echo json_encode(['success'=>false,'error'=>'event_id and url required']); break; }
            if (!filter_var($url, FILTER_VALIDATE_URL)) { echo json_encode(['success'=>false,'error'=>'Invalid URL']); break; }

            // Detect type
            $type = 'link';
            if (preg_match('/(?:youtube\.com\/(?:watch\?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([^&\s?]+)/', $url)) {
                $type = 'youtube';
            }

            $order = (int)$db->query("SELECT COALESCE(MAX(display_order),0)+1 FROM event_media WHERE event_id=$eventId")->fetchColumn();
            $ins = $db->prepare("INSERT INTO event_media (event_id, type, url, label, display_order) VALUES (?,?,?,?,?)");
            $ins->execute([$eventId, $type, $url, $label, $order]);
            echo json_encode(['success' => true, 'id' => $db->lastInsertId(), 'type' => $type]);
            break;

        case 'delete_event_media':
            requireMethod('POST');
            requireRole(['admin', 'coordinator']);
            $db = getDB();
            $id = (int)($input['id'] ?? 0);
            if (!$id) { echo json_encode(['success'=>false,'error'=>'id required']); break; }
            $db->prepare("DELETE FROM event_media WHERE id=?")->execute([$id]);
            echo json_encode(['success' => true]);
            break;

        // ── MEMBER ──────────────────────────────────────────────────────────
        case 'get_my_tickets':
            $user = requireLogin();
            $db = getDB();
            $stmt = $db->prepare(
                "SELECT t.*, e.title, e.event_date, e.event_time, e.location, e.image_path
                 FROM tickets t JOIN events e ON t.event_id=e.id
                 WHERE t.user_id=? ORDER BY t.purchase_date DESC"
            );
            $stmt->execute([$user['id']]);
            echo json_encode(['success' => true, 'tickets' => $stmt->fetchAll()]);
            break;

        case 'purchase_ticket':
            requireMethod('POST');
            $user  = requireLogin();
            $db    = getDB();
            $evtId = (int)($input['event_id'] ?? 0);
            $qty   = max(1, (int)($input['quantity'] ?? 1));
            $type  = isActiveMember($user) ? 'member' : 'regular';

            $evt = $db->prepare("SELECT * FROM events WHERE id=? AND is_published=1 LIMIT 1");
            $evt->execute([$evtId]);
            $event = $evt->fetch();
            if (!$event) { echo json_encode(['success'=>false,'error'=>'Event not found']); break; }

            $price = $type === 'member' ? $event['member_price'] : $event['regular_price'];
            $total = $price * $qty;

            $ins = $db->prepare("INSERT INTO tickets (user_id,event_id,ticket_type,quantity,total_price) VALUES (?,?,?,?,?)");
            $ins->execute([$user['id'], $evtId, $type, $qty, $total]);
            echo json_encode(['success' => true, 'ticket_id' => $db->lastInsertId(), 'total' => $total]);
            break;

        case 'cancel_ticket':
            requireMethod('POST');
            $user = requireLogin();
            $db   = getDB();
            $tid  = (int)($input['ticket_id'] ?? 0);
            $stmt = $db->prepare("UPDATE tickets SET status='cancelled' WHERE id=? AND user_id=?");
            $stmt->execute([$tid, $user['id']]);
            echo json_encode(['success' => true]);
            break;

        case 'update_profile':
            requireMethod('POST');
            $user = requireLogin();
            $db   = getDB();
            // Names can't be changed here (an admin can correct them); only the phone number and password.
            $db->prepare("UPDATE users SET phone=? WHERE id=?")->execute([trim((string)($input['phone'] ?? '')), $user['id']]);
            if (!empty($input['new_password'])) {
                if (strlen($input['new_password']) < 8) {
                    echo json_encode(['success'=>false,'error'=>'Password must be 8+ chars']); break;
                }
                $db->prepare("UPDATE users SET password=?, must_change_password=0 WHERE id=?")->execute([
                    password_hash($input['new_password'], PASSWORD_DEFAULT), $user['id']
                ]);
            }
            echo json_encode(['success' => true]);
            break;

        // ── COORDINATOR / ADMIN ─────────────────────────────────────────────
        case 'save_membership_tier':
            requireMethod('POST');
            requireRole('admin');
            $db   = getDB();
            $id   = (int)($input['id'] ?? 0);
            $name = trim($input['name'] ?? '');
            if (!$name) { echo json_encode(['success'=>false,'error'=>'Name required']); break; }
            if ($id) {
                $db->prepare("UPDATE membership_tiers SET name=?,icon=?,price=?,currency=?,description=?,is_featured=?,display_order=? WHERE id=?")
                   ->execute([
                       $name, trim($input['icon'] ?? 'bi-person'),
                       (float)($input['price'] ?? 0), trim($input['currency'] ?? '$'),
                       trim($input['description'] ?? ''),
                       (int)($input['is_featured'] ?? 0), (int)($input['display_order'] ?? 0), $id,
                   ]);
                echo json_encode(['success'=>true,'id'=>$id]);
            } else {
                $db->prepare("INSERT INTO membership_tiers (name,icon,price,currency,description,is_featured,display_order) VALUES (?,?,?,?,?,?,?)")
                   ->execute([
                       $name, trim($input['icon'] ?? 'bi-person'),
                       (float)($input['price'] ?? 0), trim($input['currency'] ?? '$'),
                       trim($input['description'] ?? ''),
                       (int)($input['is_featured'] ?? 0), (int)($input['display_order'] ?? 0),
                   ]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            }
            break;

        case 'delete_membership_tier':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $db->prepare("DELETE FROM membership_tiers WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success' => true]);
            break;

        case 'get_benefit_panels':
            $db = getDB();
            $panels = $db->query("SELECT * FROM benefit_panels ORDER BY display_order ASC, id ASC")->fetchAll();
            echo json_encode(['success'=>true,'panels'=>$panels]);
            break;

        case 'save_benefit_panel':
            requireMethod('POST');
            requireRole('admin');
            $db    = getDB();
            $id    = (int)($input['id'] ?? 0);
            $title = trim($input['title'] ?? '');
            if (!$title) { echo json_encode(['success'=>false,'error'=>'Title required']); break; }
            if ($id) {
                $db->prepare("UPDATE benefit_panels SET icon=?,title=?,content=?,display_order=? WHERE id=?")
                   ->execute([trim($input['icon'] ?? 'bi-star'), $title, $input['content'] ?? '', (int)($input['display_order'] ?? 0), $id]);
                echo json_encode(['success'=>true,'id'=>$id]);
            } else {
                $db->prepare("INSERT INTO benefit_panels (icon,title,content,display_order) VALUES (?,?,?,?)")
                   ->execute([trim($input['icon'] ?? 'bi-star'), $title, $input['content'] ?? '', (int)($input['display_order'] ?? 0)]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            }
            break;

        case 'delete_benefit_panel':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $db->prepare("DELETE FROM benefit_panels WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'get_vision_stats':
            $db = getDB();
            $stats = $db->query("SELECT * FROM vision_stats ORDER BY display_order ASC, id ASC")->fetchAll();
            echo json_encode(['success'=>true,'stats'=>$stats]);
            break;

        case 'save_vision_stat':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $id  = (int)($input['id'] ?? 0);
            $num = trim($input['number_text'] ?? '');
            $lbl = trim($input['label'] ?? '');
            if (!$num || !$lbl) { echo json_encode(['success'=>false,'error'=>'Number and label required']); break; }
            if ($id) {
                $db->prepare("UPDATE vision_stats SET number_text=?,label=?,display_order=? WHERE id=?")
                   ->execute([$num, $lbl, (int)($input['display_order'] ?? 0), $id]);
                echo json_encode(['success'=>true,'id'=>$id]);
            } else {
                $db->prepare("INSERT INTO vision_stats (number_text,label,display_order) VALUES (?,?,?)")
                   ->execute([$num, $lbl, (int)($input['display_order'] ?? 0)]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            }
            break;

        case 'delete_vision_stat':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $db->prepare("DELETE FROM vision_stats WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'get_vision_core_values':
            $db = getDB();
            $vals = $db->query("SELECT * FROM vision_core_values ORDER BY display_order ASC, id ASC")->fetchAll();
            echo json_encode(['success'=>true,'values'=>$vals]);
            break;

        case 'save_vision_core_value':
            requireMethod('POST');
            requireRole('admin');
            $db    = getDB();
            $id    = (int)($input['id'] ?? 0);
            $title = trim($input['title'] ?? '');
            if (!$title) { echo json_encode(['success'=>false,'error'=>'Title required']); break; }
            if ($id) {
                $db->prepare("UPDATE vision_core_values SET title=?,description=?,display_order=? WHERE id=?")
                   ->execute([$title, $input['description'] ?? '', (int)($input['display_order'] ?? 0), $id]);
                echo json_encode(['success'=>true,'id'=>$id]);
            } else {
                $db->prepare("INSERT INTO vision_core_values (title,description,display_order) VALUES (?,?,?)")
                   ->execute([$title, $input['description'] ?? '', (int)($input['display_order'] ?? 0)]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            }
            break;

        case 'delete_vision_core_value':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $db->prepare("DELETE FROM vision_core_values WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'get_contact_settings':
            requireRole('admin');
            echo json_encode([
                'success'                 => true,
                'contact_recipient_email' => getSetting('contact_recipient_email', 'admin@ottawatamilsangam.com'),
            ]);
            break;

        case 'save_contact_settings':
            requireMethod('POST');
            requireRole('admin');
            $recip = trim($input['contact_recipient_email'] ?? '');
            if (!validEmail($recip)) {
                echo json_encode(['success'=>false,'error'=>'Invalid email address']); break;
            }
            putSetting('contact_recipient_email', $recip);
            echo json_encode(['success'=>true]);
            break;

        case 'send_contact_message':
            requireMethod('POST');
            // Names go into the email's subject line: no line breaks or other control characters.
            $oneLine   = fn($v) => trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v));
            $firstName = $oneLine($input['first_name'] ?? '');
            $lastName  = $oneLine($input['last_name']  ?? '');
            $senderEmail = trim((string)($input['email'] ?? ''));
            $message   = trim((string)($input['message'] ?? ''));
            if ($firstName === '' || $lastName === '' || $senderEmail === '' || $message === '') {
                echo json_encode(['success'=>false,'error'=>'Please fill in every field.']); break;
            }
            if (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
                echo json_encode(['success'=>false,'error'=>'Names can be up to 100 characters.']); break;
            }
            if (!validEmail($senderEmail)) {
                echo json_encode(['success'=>false,'error'=>'Enter a valid email address, like name@example.com.']); break;
            }
            if (mb_strlen($message) > CONTACT_MESSAGE_MAX) {
                echo json_encode(['success'=>false,'error'=>'Your message is too long. Keep it under ' . number_format(CONTACT_MESSAGE_MAX) . ' characters.']); break;
            }

            // Store the message first so it's captured even if the email fails.
            $db = getDB();
            $db->prepare("INSERT INTO contact_messages (first_name,last_name,email,message) VALUES (?,?,?,?)")
               ->execute([$firstName, $lastName, $senderEmail, $message]);
            $msgRowId = (int)$db->lastInsertId();

            $recip   = getSetting('contact_recipient_email', 'admin@ottawatamilsangam.com');
            $subject = 'OTS Website Email from ' . $firstName . ' ' . $lastName;
            $msgHtml = nl2br(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $replyName = $firstName . ' ' . $lastName;
            $firstName = htmlspecialchars($firstName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');   // from here on: inside HTML
            $lastName  = htmlspecialchars($lastName,  ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $body = mailBody(htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), <<<HTML
              <h2>New Message from {$firstName} {$lastName}</h2>
              <table style="border-collapse:collapse;margin-bottom:20px;font-size:.95rem">
                <tr>
                  <td style="padding:6px 16px 6px 0;color:#6b7280;font-weight:600;white-space:nowrap">Name</td>
                  <td style="padding:6px 0">{$firstName} {$lastName}</td>
                </tr>
                <tr style="background:#faf8f3">
                  <td style="padding:6px 16px 6px 0;color:#6b7280;font-weight:600;white-space:nowrap">Reply&nbsp;To</td>
                  <td style="padding:6px 0"><a href="mailto:{$senderEmail}" style="color:#6b0f1a;font-weight:700">{$senderEmail}</a></td>
                </tr>
              </table>
              <hr style="border:none;border-top:1px solid #e5e7eb;margin:0 0 20px"/>
              <h3 style="color:#333;font-family:Georgia,'Baloo Thambi 2',serif;font-size:1rem;margin-bottom:10px">Message</h3>
              <p style="background:#faf8f3;border-left:3px solid #d4a73a;padding:16px 20px;border-radius:0 8px 8px 0;white-space:pre-wrap">{$msgHtml}</p>
HTML);
            // Add Reply-To header so admin can reply directly
            // We re-use sendMail but need reply-to — pass senderEmail as "name" in a custom call
            // Workaround: override MAIL_FROM in header via custom send
            $sent = _sendContactMail($recip, $subject, $body, $senderEmail, $replyName);
            if ($sent) {
                $db->prepare("UPDATE contact_messages SET emailed=1 WHERE id=?")->execute([$msgRowId]);
            }
            // The message is saved either way, so the submission succeeds.
            echo json_encode(['success'=>true]);
            break;

        case 'get_contact_messages':
            requireRole(['admin', 'coordinator', 'social_media']);
            $db = getDB();
            $rows = $db->query("SELECT * FROM contact_messages ORDER BY created_at DESC, id DESC")->fetchAll();
            $unread = (int)$db->query("SELECT COUNT(*) FROM contact_messages WHERE is_read=0")->fetchColumn();
            echo json_encode(['success'=>true, 'messages'=>$rows, 'unread'=>$unread]);
            break;

        case 'mark_contact_message_read':
            requireMethod('POST');
            requireRole(['admin', 'coordinator', 'social_media']);
            $db = getDB();
            $db->prepare("UPDATE contact_messages SET is_read=1 WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'delete_contact_message':
            requireMethod('POST');
            requireRole(['admin', 'coordinator', 'social_media']);
            $db = getDB();
            $db->prepare("DELETE FROM contact_messages WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success'=>true]);
            break;

        case 'upload_slideshow_photo':
            requireRole(['admin', 'coordinator', 'social_media', 'cultural_coordinator', 'sports_coordinator']);
            if (empty($_FILES['photo'])) { echo json_encode(['success'=>false,'error'=>'No file uploaded']); break; }
            $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
            $exts    = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];
            $file = $_FILES['photo'];
            if ($file['error'] !== UPLOAD_ERR_OK) { echo json_encode(['success'=>false,'error'=>'Upload error']); break; }
            $mime = mime_content_type($file['tmp_name']);
            if (!in_array($mime, $allowed)) { echo json_encode(['success'=>false,'error'=>'Images only (JPEG, PNG, WebP, GIF)']); break; }
            if ($file['size'] > 25 * 1024 * 1024) { echo json_encode(['success'=>false,'error'=>'Max 25 MB']); break; }
            $dir = __DIR__ . '/assets/OTS_pics/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $filename = uniqid('slide_', true) . '.' . ($exts[$mime] ?? 'jpg');
            if (!move_uploaded_file($file['tmp_name'], $dir . $filename)) {
                echo json_encode(['success'=>false,'error'=>'Could not save file']); break;
            }
            $path = 'OTS_pics/' . $filename;
            $db   = getDB();
            $maxOrder = $db->query("SELECT COALESCE(MAX(display_order),0) FROM slideshow_photos")->fetchColumn();
            $db->prepare("INSERT INTO slideshow_photos (photo_path,is_active,display_order) VALUES (?,1,?)")
               ->execute([$path, $maxOrder + 1]);
            echo json_encode(['success'=>true,'path'=>$path,'id'=>$db->lastInsertId()]);
            break;

        case 'delete_slideshow_photo':
            requireMethod('POST');
            requireRole(['admin', 'coordinator', 'social_media', 'cultural_coordinator', 'sports_coordinator']);
            $db = getDB();
            $id = (int)($input['id'] ?? 0);
            $row = $db->prepare("SELECT photo_path FROM slideshow_photos WHERE id=?");
            $row->execute([$id]);
            $photo = $row->fetch();
            if ($photo) {
                // Only delete file if it's in our managed OTS_pics folder
                $fullPath = __DIR__ . '/assets/' . $photo['photo_path'];
                if (str_starts_with($photo['photo_path'], 'OTS_pics/slide_') && file_exists($fullPath)) {
                    unlink($fullPath);
                }
                $db->prepare("DELETE FROM slideshow_photos WHERE id=?")->execute([$id]);
            }
            echo json_encode(['success' => true]);
            break;

        case 'toggle_slideshow_photo':
            requireMethod('POST');
            requireRole(['admin', 'coordinator', 'social_media', 'cultural_coordinator', 'sports_coordinator']);
            $db = getDB();
            $db->prepare("UPDATE slideshow_photos SET is_active = CASE WHEN is_active=1 THEN 0 ELSE 1 END WHERE id=?")
               ->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success' => true]);
            break;

        case 'reorder_slideshow_photos':
            requireMethod('POST');
            requireRole(['admin', 'coordinator', 'social_media', 'cultural_coordinator', 'sports_coordinator']);
            $items = $input['items'] ?? [];
            if (!is_array($items)) { echo json_encode(['success'=>false,'error'=>'items must be array']); break; }
            $db  = getDB();
            $upd = $db->prepare("UPDATE slideshow_photos SET display_order=? WHERE id=?");
            foreach ($items as $item) {
                if (isset($item['id'], $item['order'])) $upd->execute([(int)$item['order'], (int)$item['id']]);
            }
            echo json_encode(['success' => true]);
            break;

        case 'save_committee_member':
            requireMethod('POST');
            requireRole(['admin', 'coordinator']);
            $db = getDB();
            $id           = (int)($input['id'] ?? 0);
            $nameEn       = trim($input['name_english'] ?? '');
            $nameTa       = trim($input['name_tamil']   ?? '');
            $roleEn       = trim($input['role_english'] ?? '');
            $roleTa       = trim($input['role_tamil']   ?? '');
            $photo        = trim($input['photo_path']   ?? '');
            $order        = (int)($input['display_order'] ?? 0);
            if (!$nameEn) { echo json_encode(['success'=>false,'error'=>'Name is required']); break; }
            if ($id) {
                $db->prepare("UPDATE committee_members SET name_english=?,name_tamil=?,role_english=?,role_tamil=?,photo_path=?,display_order=? WHERE id=?")
                   ->execute([$nameEn, $nameTa, $roleEn, $roleTa, $photo, $order, $id]);
                echo json_encode(['success'=>true,'id'=>$id]);
            } else {
                $db->prepare("INSERT INTO committee_members (name_english,name_tamil,role_english,role_tamil,photo_path,display_order) VALUES (?,?,?,?,?,?)")
                   ->execute([$nameEn, $nameTa, $roleEn, $roleTa, $photo, $order]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            }
            break;

        case 'delete_committee_member':
            requireMethod('POST');
            requireRole(['admin', 'coordinator']);
            $db = getDB();
            $db->prepare("DELETE FROM committee_members WHERE id=?")->execute([(int)($input['id'] ?? 0)]);
            echo json_encode(['success' => true]);
            break;

        case 'reorder_committee_members':
            requireMethod('POST');
            requireRole(['admin', 'coordinator']);
            $items = $input['items'] ?? [];
            if (!is_array($items)) { echo json_encode(['success'=>false,'error'=>'items must be array']); break; }
            $db  = getDB();
            $upd = $db->prepare("UPDATE committee_members SET display_order=? WHERE id=?");
            foreach ($items as $item) {
                if (isset($item['id'], $item['order'])) $upd->execute([(int)$item['order'], (int)$item['id']]);
            }
            echo json_encode(['success' => true]);
            break;

        case 'upload_committee_photo':
            requireRole(['admin', 'coordinator']);
            if (empty($_FILES['photo'])) { echo json_encode(['success'=>false,'error'=>'No file uploaded']); break; }
            $result = handleImageUpload($_FILES['photo'], 'committee');
            if ($result['success']) $result['path'] = $result['path']; // already relative
            echo json_encode($result);
            break;

        case 'create_event':
            requireMethod('POST');
            // Adding an event means setting its date, place and prices: admins and Social Media.
            $user = requireRole(EVENT_FULL_EDIT_ROLES);
            $db   = getDB();
            $ev   = eventDetailsFromInput($input);
            if (isset($ev['error'])) { echo json_encode(['success' => false, 'error' => $ev['error']]); break; }
            $ins  = $db->prepare(
                "INSERT INTO events (title,title_tamil,description,event_date,event_time,event_end_time,location,image_path,ticket_url,member_price,regular_price,is_upcoming,is_published,created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $ins->execute([...array_values($ev), $user['id']]);
            echo json_encode(['success' => true, 'id' => $db->lastInsertId()]);
            break;

        case 'update_event':
            requireMethod('POST');
            $user = requireRole(EVENT_MANAGE_ROLES);
            $db   = getDB();
            $id   = (int)($input['id'] ?? 0);
            $st   = $db->prepare("SELECT * FROM events WHERE id=?");
            $st->execute([$id]);
            $current = $st->fetch();
            if (!$current) { echo json_encode(['success' => false, 'error' => 'That event no longer exists.']); break; }

            if (!userHasRole($user, EVENT_FULL_EDIT_ROLES)) {
                // The other event organisers change only the description and picture.
                $db->prepare("UPDATE events SET description=?,image_path=?,updated_at=CURRENT_TIMESTAMP WHERE id=?")
                   ->execute([
                       (string)($input['description'] ?? $current['description'] ?? ''),
                       (string)($input['image_path'] ?? $current['image_path'] ?? ''),
                       $id,
                   ]);
            } else {
                $ev = eventDetailsFromInput($input, $current);
                if (isset($ev['error'])) { echo json_encode(['success' => false, 'error' => $ev['error']]); break; }
                $db->prepare(
                    "UPDATE events SET title=?,title_tamil=?,description=?,event_date=?,event_time=?,event_end_time=?,
                     location=?,image_path=?,ticket_url=?,member_price=?,regular_price=?,is_upcoming=?,is_published=?,updated_at=CURRENT_TIMESTAMP
                     WHERE id=?"
                )->execute([...array_values($ev), $id]);
            }
            echo json_encode(['success' => true]);
            break;

        case 'delete_event':
            requireMethod('POST');
            requireRole('admin');
            $db  = getDB();
            $eid = (int)($input['id'] ?? 0);
            // tickets references events(id) without ON DELETE CASCADE, so with
            // PRAGMA foreign_keys=ON the parent delete would fail. Remove them first.
            $db->prepare("DELETE FROM tickets WHERE event_id=?")->execute([$eid]);
            foreach (agendaImages($db, $eid) as $img) {
                if ($img['public_id'] !== '') _deleteFromCloudinary($img['public_id']);
            }
            $db->prepare("DELETE FROM events WHERE id=?")->execute([$eid]);
            echo json_encode(['success' => true]);
            break;

        case 'create_post':
        case 'update_post':
            // Any post organiser can write, edit and delete every post (it's the team's news, not one person's).
            requireMethod('POST');
            $user = requireRole(POST_MANAGE_ROLES);
            $db   = getDB();
            $title = trim((string)($input['title'] ?? ''));
            $type  = (string)($input['post_type'] ?? 'announcement');
            if ($title === '') { echo json_encode(['success' => false, 'error' => 'Add a title.']); break; }
            if (!isset(POST_TYPES[$type])) { echo json_encode(['success' => false, 'error' => 'Choose Announcement or News.']); break; }
            $vals = [$title, (string)($input['content'] ?? ''), (string)($input['image_path'] ?? ''), $type,
                     (int)($input['is_published'] ?? 0) ? 1 : 0];
            if ($action === 'create_post') {
                $db->prepare("INSERT INTO posts (title,content,image_path,post_type,is_published,created_by) VALUES (?,?,?,?,?,?)")
                   ->execute([...$vals, $user['id']]);
                echo json_encode(['success' => true, 'id' => $db->lastInsertId()]);
                break;
            }
            $upd = $db->prepare("UPDATE posts SET title=?,content=?,image_path=?,post_type=?,is_published=?,updated_at=CURRENT_TIMESTAMP WHERE id=?");
            $upd->execute([...$vals, (int)($input['id'] ?? 0)]);
            echo json_encode($upd->rowCount() ? ['success' => true] : ['success' => false, 'error' => 'That post no longer exists.']);
            break;

        case 'delete_post':
            requireMethod('POST');
            requireRole(POST_MANAGE_ROLES);
            $del = getDB()->prepare("DELETE FROM posts WHERE id=?");
            $del->execute([(int)($input['id'] ?? 0)]);
            echo json_encode($del->rowCount() ? ['success' => true] : ['success' => false, 'error' => 'That post was already deleted.']);
            break;

        case 'update_site_content':
            requireMethod('POST');
            requireRole(['admin', 'coordinator', 'social_media']);
            $user = getCurrentUser();
            $db   = getDB();

            $key = $input['section_key'] ?? '';
            if (!$key) { echo json_encode(['success'=>false,'error'=>'section_key required']); break; }

            $upd = $db->prepare(
                "INSERT INTO site_content (section_key,content_html,image_path,updated_by,updated_at)
                 VALUES (?,?,?,?,CURRENT_TIMESTAMP)
                 ON CONFLICT(section_key) DO UPDATE SET
                   content_html=excluded.content_html,
                   image_path=excluded.image_path,
                   updated_by=excluded.updated_by,
                   updated_at=CURRENT_TIMESTAMP"
            );
            $upd->execute([
                $key,
                $input['content_html'] ?? '',
                $input['image_path'] ?? '',
                $user['id'],
            ]);
            echo json_encode(['success' => true]);
            break;

        // ── EVENT PHOTOS (coordinator/admin write) ───────────────────────────
        case 'upload_event_photo':
            requireRole(EVENT_MANAGE_ROLES);
            $eventId = (int)($_POST['event_id'] ?? 0);
            if (!$eventId) { echo json_encode(['success'=>false,'error'=>'event_id required']); break; }
            if (empty($_FILES['photo'])) { echo json_encode(['success'=>false,'error'=>'No file uploaded']); break; }

            $db = getDB();
            // Check photo limit (max 200 per event)
            $count = $db->prepare("SELECT COUNT(*) FROM event_photos WHERE event_id=?");
            $count->execute([$eventId]);
            if ($count->fetchColumn() >= 200) {
                echo json_encode(['success'=>false,'error'=>'Maximum 200 photos per event.']); break;
            }

            $result = uploadToCloudinaryOrLocal($_FILES['photo'], (string)$eventId);
            if (!$result['success']) { echo json_encode($result); break; }

            $caption = trim($_POST['caption'] ?? '');
            $order   = (int)($_POST['display_order'] ?? 0);
            $ins = $db->prepare(
                "INSERT INTO event_photos (event_id, photo_url, public_id, caption, display_order) VALUES (?,?,?,?,?)"
            );
            $ins->execute([$eventId, $result['url'], $result['public_id'], $caption, $order]);
            echo json_encode([
                'success'  => true,
                'photo_id' => $db->lastInsertId(),
                'url'      => $result['url'],
                'public_id'=> $result['public_id'],
            ]);
            break;

        case 'delete_event_photo':
            requireMethod('POST');
            requireRole(EVENT_MANAGE_ROLES);
            $photoId = (int)($input['id'] ?? 0);
            if (!$photoId) { echo json_encode(['success'=>false,'error'=>'id required']); break; }

            $db   = getDB();
            $stmt = $db->prepare("SELECT * FROM event_photos WHERE id=? LIMIT 1");
            $stmt->execute([$photoId]);
            $photo = $stmt->fetch();
            if (!$photo) { echo json_encode(['success'=>false,'error'=>'Photo not found']); break; }

            // Delete from Cloudinary if we have a public_id
            if (!empty($photo['public_id']) && CLOUDINARY_CLOUD_NAME && CLOUDINARY_API_KEY && CLOUDINARY_API_SECRET) {
                _deleteFromCloudinary($photo['public_id']);
            }

            $db->prepare("DELETE FROM event_photos WHERE id=?")->execute([$photoId]);
            echo json_encode(['success' => true]);
            break;

        case 'reorder_event_photos':
            requireMethod('POST');
            requireRole(EVENT_MANAGE_ROLES);
            $items = $input['items'] ?? [];
            if (!is_array($items)) { echo json_encode(['success'=>false,'error'=>'items must be array']); break; }

            $db  = getDB();
            $upd = $db->prepare("UPDATE event_photos SET display_order=? WHERE id=?");
            foreach ($items as $item) {
                if (isset($item['id'], $item['order'])) {
                    $upd->execute([(int)$item['order'], (int)$item['id']]);
                }
            }
            echo json_encode(['success' => true]);
            break;

        case 'update_photo_caption':
            requireMethod('POST');
            requireRole(EVENT_MANAGE_ROLES);
            $photoId = (int)($input['id'] ?? 0);
            $caption = trim($input['caption'] ?? '');
            if (!$photoId) { echo json_encode(['success'=>false,'error'=>'id required']); break; }
            $db = getDB();
            $db->prepare("UPDATE event_photos SET caption=? WHERE id=?")->execute([$caption, $photoId]);
            echo json_encode(['success' => true]);
            break;

        // ── SPONSORS (strip along the bottom of every page) ────────────────
        // See sponsors_lib.php. Organisers: SPONSOR_MANAGE_ROLES.
        case 'get_sponsors_admin':
            requireRole(SPONSOR_MANAGE_ROLES);
            $db = getDB();
            $today = sponsorToday();
            $tiers = [];
            foreach (SPONSOR_TIERS as $slug => $t) $tiers[] = ['slug' => $slug, 'label' => $t['label'], 'sticker' => sponsorStickerUrl($slug)];
            $rows = array_map(function ($r) use ($today) {
                $r['sticker']    = sponsorStickerUrl($r['tier']);
                $r['tier_label'] = sponsorTierLabel($r['tier'], $r['custom_label'] ?? '');
                $r['logo_small'] = sponsorLogoUrl($r['logo_url']);
                $r['ended']      = !empty($r['show_until']) && $r['show_until'] < $today;
                return $r;
            }, sponsorsAll($db));
            echo json_encode(['success' => true, 'sponsors' => $rows, 'tiers' => $tiers, 'today' => $today]);
            break;

        case 'save_sponsor':
            // New sponsor (logo required) or changes to one (id); multipart form.
            requireMethod('POST');
            $user = requireRole(SPONSOR_MANAGE_ROLES);
            $db   = getDB();
            sponsorEnsureTable($db);
            $id    = (int)($_POST['id'] ?? 0);
            $name  = trim((string)($_POST['name'] ?? ''));
            $tier  = (string)($_POST['tier'] ?? '');
            $site  = trim((string)($_POST['website_url'] ?? ''));
            $until = trim((string)($_POST['show_until'] ?? ''));
            $about = trim(preg_replace('/[ \t]+/', ' ', strip_tags((string)($_POST['about'] ?? ''))));
            $active = !empty($_POST['is_active']) && $_POST['is_active'] !== '0' ? 1 : 0;
            if ($name === '' || mb_strlen($name) > 120) { echo json_encode(['success' => false, 'error' => 'Enter the sponsor\'s name (up to 120 characters).']); break; }
            if (!isset(SPONSOR_TIERS[$tier])) { echo json_encode(['success' => false, 'error' => 'Choose a sponsor type.']); break; }
            // Custom type: the organiser's own label replaces the sticker.
            $customLabel = $tier === 'custom' ? trim((string)($_POST['custom_label'] ?? '')) : '';
            if ($tier === 'custom' && ($customLabel === '' || mb_strlen($customLabel) > SPONSOR_CUSTOM_LABEL_MAX)) {
                echo json_encode(['success' => false, 'error' => 'Enter the label to show on the logo (up to ' . SPONSOR_CUSTOM_LABEL_MAX . ' characters), for example Media Partner.']); break;
            }
            if (mb_strlen($about) > SPONSOR_ABOUT_MAX) { echo json_encode(['success' => false, 'error' => 'Keep "About" to ' . SPONSOR_ABOUT_MAX . ' characters.']); break; }
            $cleanSite = sponsorCleanWebsite($site);
            if ($site !== '' && $cleanSite === '') { echo json_encode(['success' => false, 'error' => 'The website doesn\'t look like a web address. Use something like example.com, or leave it blank.']); break; }
            if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) { echo json_encode(['success' => false, 'error' => 'Pick a valid "show until" date, or leave it blank.']); break; }
            $old = null;
            if ($id) {
                $st = $db->prepare("SELECT * FROM sponsors WHERE id=?"); $st->execute([$id]); $old = $st->fetch();
                if (!$old) { echo json_encode(['success' => false, 'error' => 'That sponsor no longer exists. Refresh and try again.']); break; }
            }
            $hasFile = !empty($_FILES['logo']) && ($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            if (!$old && !$hasFile) { echo json_encode(['success' => false, 'error' => 'Add the sponsor\'s logo.']); break; }
            $logo = $old['logo_url'] ?? ''; $pid = $old['public_id'] ?? '';
            if ($hasFile) {
                $up = uploadToCloudinaryOrLocal($_FILES['logo'], '0', 'sponsors');
                if (!$up['success']) { echo json_encode($up); break; }
                if ($old && $old['public_id'] !== '') _deleteFromCloudinary($old['public_id']);
                $logo = $up['url']; $pid = $up['public_id'];
            }
            if ($old) {
                // Moving to another tier puts it at the end of that tier.
                $order = (int)$old['display_order'];
                if ($old['tier'] !== $tier) { $o = $db->prepare("SELECT COALESCE(MAX(display_order),0)+1 FROM sponsors WHERE tier=?"); $o->execute([$tier]); $order = (int)$o->fetchColumn(); }
                $db->prepare("UPDATE sponsors SET name=?, tier=?, custom_label=?, logo_url=?, public_id=?, website_url=?, about=?, show_until=?, is_active=?, display_order=?, updated_at=CURRENT_TIMESTAMP WHERE id=?")
                   ->execute([$name, $tier, $customLabel, $logo, $pid, $cleanSite, $about, $until ?: null, $active, $order, $id]);
            } else {
                $o = $db->prepare("SELECT COALESCE(MAX(display_order),0)+1 FROM sponsors WHERE tier=?"); $o->execute([$tier]);
                $db->prepare("INSERT INTO sponsors (name, tier, custom_label, logo_url, public_id, website_url, about, show_until, is_active, display_order, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
                   ->execute([$name, $tier, $customLabel, $logo, $pid, $cleanSite, $about, $until ?: null, $active, (int)$o->fetchColumn(), $user['id']]);
                $id = (int)$db->lastInsertId();
            }
            echo json_encode(['success' => true, 'id' => $id]);
            break;

        case 'toggle_sponsor':
            requireMethod('POST');
            requireRole(SPONSOR_MANAGE_ROLES);
            $db = getDB(); sponsorEnsureTable($db);
            $st = $db->prepare("UPDATE sponsors SET is_active=?, updated_at=CURRENT_TIMESTAMP WHERE id=?");
            $st->execute([!empty($input['is_active']) ? 1 : 0, (int)($input['id'] ?? 0)]);
            echo json_encode(['success' => $st->rowCount() > 0, 'error' => $st->rowCount() ? null : 'That sponsor no longer exists.']);
            break;

        case 'move_sponsor':
            // Up / down within its tier.
            requireMethod('POST');
            requireRole(SPONSOR_MANAGE_ROLES);
            $db = getDB(); sponsorEnsureTable($db);
            $st = $db->prepare("SELECT * FROM sponsors WHERE id=?"); $st->execute([(int)($input['id'] ?? 0)]); $sp = $st->fetch();
            if (!$sp) { echo json_encode(['success' => false, 'error' => 'That sponsor no longer exists.']); break; }
            $same = array_values(array_filter(sponsorsAll($db), fn($r) => $r['tier'] === $sp['tier']));
            $ids = array_map(fn($r) => (int)$r['id'], $same);
            $pos = array_search((int)$sp['id'], $ids, true);
            $to  = $pos + ((int)($input['direction'] ?? 0) < 0 ? -1 : 1);
            if ($to >= 0 && $to < count($ids)) [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];
            $upd = $db->prepare("UPDATE sponsors SET display_order=? WHERE id=?");
            foreach ($ids as $i => $sid) $upd->execute([$i + 1, $sid]);
            echo json_encode(['success' => true]);
            break;

        case 'delete_sponsor':
            requireMethod('POST');
            requireRole(SPONSOR_MANAGE_ROLES);
            $db = getDB(); sponsorEnsureTable($db);
            $st = $db->prepare("SELECT * FROM sponsors WHERE id=?"); $st->execute([(int)($input['id'] ?? 0)]); $sp = $st->fetch();
            if (!$sp) { echo json_encode(['success' => false, 'error' => 'That sponsor no longer exists.']); break; }
            $db->prepare("DELETE FROM sponsors WHERE id=?")->execute([$sp['id']]);
            if ($sp['public_id'] !== '') _deleteFromCloudinary($sp['public_id']);
            echo json_encode(['success' => true]);
            break;

        // ── EVENT AGENDA (images + QR code) ─────────────────────────────────
        // Organisers manage agenda images per event; the public sees them at
        // agenda.php?e=<id>, reached by a QR code. See agenda_lib.php.
        case 'get_event_agenda':
            requireRole(AGENDA_MANAGE_ROLES);
            $db  = getDB();
            $eid = (int)($_GET['event_id'] ?? 0);
            $ev  = agendaEvent($db, $eid, true);
            if (!$ev) { echo json_encode(['success' => false, 'error' => 'Event not found.']); break; }
            $main = agendaMainEvent($db);
            echo json_encode([
                'success'      => true,
                'event'        => $ev,
                'images'       => agendaImages($db, $eid),
                'url'          => agendaUrl($eid),
                'max'          => AGENDA_MAX_IMAGES,
                'is_main'      => $main['event'] && (int)$main['event']['id'] === $eid,
                'pinned'       => (int)getSetting('agenda_main_event', '0') === $eid,
                'site_problem' => siteAddressProblem(),
            ]);
            break;

        case 'agenda_main_status':
            requireRole(AGENDA_MANAGE_ROLES);
            $main = agendaMainEvent(getDB());
            echo json_encode([
                'success'      => true,
                'event'        => $main['event'],
                'reason'       => $main['reason'],
                'url'          => agendaUrl(null),
                'site_problem' => siteAddressProblem(),
            ]);
            break;

        case 'upload_agenda_image':
            // New image, or a replacement for one already there (replace_id) that
            // keeps its place in the agenda.
            requireMethod('POST');
            $user      = requireRole(AGENDA_MANAGE_ROLES);
            $db        = getDB();
            $eid       = (int)($_POST['event_id'] ?? 0);
            $replaceId = (int)($_POST['replace_id'] ?? 0);
            if (!agendaEvent($db, $eid, true)) { echo json_encode(['success' => false, 'error' => 'Event not found.']); break; }
            if (empty($_FILES['photo'])) { echo json_encode(['success' => false, 'error' => 'Choose an image to upload.']); break; }
            $old = null;
            if ($replaceId) {
                $st = $db->prepare("SELECT * FROM event_agenda_images WHERE id=? AND event_id=?");
                $st->execute([$replaceId, $eid]);
                $old = $st->fetch();
                if (!$old) { echo json_encode(['success' => false, 'error' => 'That agenda page no longer exists. Refresh and try again.']); break; }
            } elseif (count(agendaImages($db, $eid)) >= AGENDA_MAX_IMAGES) {
                echo json_encode(['success' => false, 'error' => 'An agenda can have up to ' . AGENDA_MAX_IMAGES . ' pages. Remove one first.']); break;
            }
            $up = uploadToCloudinaryOrLocal($_FILES['photo'], $eid . '/agenda');
            if (!$up['success']) { echo json_encode($up); break; }
            if ($old) {
                $db->prepare("UPDATE event_agenda_images SET image_url=?, public_id=?, uploaded_by=?, created_at=CURRENT_TIMESTAMP WHERE id=?")
                   ->execute([$up['url'], $up['public_id'], $user['id'], $old['id']]);
                if ($old['public_id'] !== '') _deleteFromCloudinary($old['public_id']);
            } else {
                $next = $db->prepare("SELECT COALESCE(MAX(display_order), 0) + 1 FROM event_agenda_images WHERE event_id=?");
                $next->execute([$eid]);
                $db->prepare("INSERT INTO event_agenda_images (event_id, image_url, public_id, display_order, uploaded_by) VALUES (?,?,?,?,?)")
                   ->execute([$eid, $up['url'], $up['public_id'], (int)$next->fetchColumn(), $user['id']]);
            }
            echo json_encode(['success' => true, 'images' => agendaImages($db, $eid)]);
            break;

        case 'delete_agenda_image':
        case 'move_agenda_image':
            requireMethod('POST');
            requireRole(AGENDA_MANAGE_ROLES);
            $db = getDB();
            $st = $db->prepare("SELECT * FROM event_agenda_images WHERE id=?");
            $st->execute([(int)($input['id'] ?? 0)]);
            $img = $st->fetch();
            if (!$img) { echo json_encode(['success' => false, 'error' => 'That agenda page no longer exists. Refresh and try again.']); break; }
            $eid  = (int)$img['event_id'];
            $list = agendaImages($db, $eid);
            $ids  = array_map(fn($r) => (int)$r['id'], $list);
            $pos  = array_search((int)$img['id'], $ids, true);
            if ($action === 'delete_agenda_image') {
                $db->prepare("DELETE FROM event_agenda_images WHERE id=?")->execute([$img['id']]);
                if ($img['public_id'] !== '') _deleteFromCloudinary($img['public_id']);
                array_splice($ids, $pos, 1);
            } else {
                $to = $pos + ((int)($input['direction'] ?? 0) < 0 ? -1 : 1);
                if ($to >= 0 && $to < count($ids)) [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];
            }
            $upd = $db->prepare("UPDATE event_agenda_images SET display_order=? WHERE id=?");
            foreach ($ids as $i => $id) $upd->execute([$i + 1, $id]);
            echo json_encode(['success' => true, 'images' => agendaImages($db, $eid)]);
            break;

        case 'clear_agenda':
            requireMethod('POST');
            requireRole(AGENDA_MANAGE_ROLES);
            $db  = getDB();
            $eid = (int)($input['event_id'] ?? 0);
            foreach (agendaImages($db, $eid) as $img) {
                if ($img['public_id'] !== '') _deleteFromCloudinary($img['public_id']);
            }
            $db->prepare("DELETE FROM event_agenda_images WHERE event_id=?")->execute([$eid]);
            echo json_encode(['success' => true, 'images' => []]);
            break;

        case 'agenda_set_main':
            // Pin an event to the main agenda QR (until its date passes), or 0 for automatic.
            requireMethod('POST');
            requireRole(AGENDA_MANAGE_ROLES);
            $db  = getDB();
            $eid = (int)($input['event_id'] ?? 0);
            if ($eid) {
                $ev = agendaEvent($db, $eid, true);
                if (!$ev) { echo json_encode(['success' => false, 'error' => 'Event not found.']); break; }
                if (!$ev['is_published']) { echo json_encode(['success' => false, 'error' => 'Publish the event first. The main agenda only shows published events.']); break; }
                if ($ev['event_date'] && $ev['event_date'] < agendaToday()) { echo json_encode(['success' => false, 'error' => 'This event has already happened, so it can\'t be pinned.']); break; }
            }
            putSetting('agenda_main_event', (string)$eid);
            $main = agendaMainEvent($db);
            echo json_encode(['success' => true, 'event' => $main['event'], 'reason' => $main['reason']]);
            break;

        case 'agenda_qr':
            // QR code image for an event's agenda (e=<id>) or the main agenda (no e).
            // format=png|svg; download=1 saves it as a file.
            requireRole(AGENDA_MANAGE_ROLES);
            $eid = (int)($_GET['e'] ?? 0);
            if ($eid && !agendaEvent(getDB(), $eid, true)) { http_response_code(404); echo json_encode(['success' => false, 'error' => 'Event not found.']); break; }
            $format = ($_GET['format'] ?? 'png') === 'svg' ? 'svg' : 'png';
            $qr = agendaQrImage(agendaUrl($eid ?: null), $format, (int)($_GET['size'] ?? 1000));
            if (!$qr['ok']) { http_response_code(502); echo json_encode(['success' => false, 'error' => $qr['error']]); break; }
            header('Content-Type: ' . $qr['type']);
            header('Cache-Control: private, max-age=3600');
            if (!empty($_GET['download'])) {
                header('Content-Disposition: attachment; filename="ots-agenda-qr' . ($eid ? '-event-' . $eid : '') . '.' . $format . '"');
            }
            echo $qr['body'];
            break;

        // ── MEMBERSHIP COORDINATOR ──────────────────────────────────────────
        case 'get_members_list':
            requireRole(['admin', 'membership_coordinator']);
            $db   = getDB();
            $rows = $db->query(
                "SELECT u.id,u.email,u.first_name,u.last_name,u.role,u.extra_roles,u.membership_number,u.membership_expiry,
                        u.membership_status,u.phone,u.created_at,u.account_status,u.status_changed_at,
                        cm.id AS cur_membership_id, cm.tier_name AS cur_plan, cm.started_at AS cur_started,
                        cm.expires_at AS cur_expires, cm.status AS cur_status, cm.family_members AS cur_family,
                        CASE WHEN c.id=u.id THEN 'self' WHEN c.account_status='deleted' THEN 'a deleted account'
                             ELSE trim(c.first_name||' '||c.last_name) END AS status_changed_by_name
                 FROM users u LEFT JOIN users c ON c.id=u.status_changed_by
                 LEFT JOIN memberships cm ON cm.id = " . currentMembershipSql() . "
                 WHERE u.account_status<>'deleted'
                 ORDER BY u.first_name||' '||u.last_name COLLATE NOCASE, u.id"
            )->fetchAll();
            echo json_encode(['success' => true, 'users' => $rows]);
            break;

        case 'mem_coord_save_user':
            requireMethod('POST');
            requireRole(['admin', 'membership_coordinator']);
            $db = getDB();
            $id = (int)($input['id'] ?? 0);
            // New user
            if (!$id) {
                $email = strtolower(trim($input['email'] ?? ''));
                if (!$email || !validEmail($email)) {
                    echo json_encode(['success'=>false,'error'=>'Valid email required']); break;
                }
                $exists = $db->prepare("SELECT id FROM users WHERE email=?")->execute([$email]);
                if ($db->prepare("SELECT id FROM users WHERE email=?")->execute([$email]) && $db->query("SELECT id FROM users WHERE email='".SQLite3::escapeString($email)."'")->fetchColumn()) {
                    echo json_encode(['success'=>false,'error'=>'Email already exists']); break;
                }
                $hash = password_hash($input['password'] ?? uniqid('tmp', true), PASSWORD_DEFAULT);
                $db->prepare(
                    "INSERT INTO users (first_name,last_name,email,password,phone,role,membership_status,email_verified,account_status)
                     VALUES (?,?,?,?,?,?,?,1,'active')"
                )->execute([
                    trim($input['first_name'] ?? ''),
                    trim($input['last_name']  ?? ''),
                    $email,
                    $hash,
                    trim($input['phone'] ?? ''),
                    'non_member',
                    'none',
                ]);
                echo json_encode(['success'=>true,'id'=>$db->lastInsertId()]);
            } else {
                if (!validEmail(strtolower(trim($input['email'] ?? '')))) {
                    echo json_encode(['success'=>false,'error'=>'Valid email required']); break;
                }
                // Update — membership coordinator cannot change roles to admin/coordinator
                $db->prepare(
                    "UPDATE users SET first_name=?,last_name=?,email=?,phone=?,
                     membership_status=?,membership_expiry=? WHERE id=? AND account_status<>'deleted'"
                )->execute([
                    trim($input['first_name'] ?? ''),
                    trim($input['last_name']  ?? ''),
                    strtolower(trim($input['email'] ?? '')),
                    trim($input['phone'] ?? ''),
                    $input['membership_status'] ?? 'none',
                    $input['membership_expiry'] ?: null,
                    $id,
                ]);
                echo json_encode(['success'=>true]);
            }
            break;

        case 'set_account_status':
            requireMethod('POST');
            requireRole(['admin', 'membership_coordinator']);
            $db     = getDB();
            $me     = getCurrentUser();
            $id     = (int)($input['id'] ?? 0);
            $status = in_array($input['status'] ?? '', ['active','inactive']) ? $input['status'] : 'inactive';
            $target = $db->prepare("SELECT id, role, extra_roles FROM users WHERE id=? AND account_status<>'deleted'");
            $target->execute([$id]);
            $target = $target->fetch();
            if (!$target) { echo json_encode(['success'=>false,'error'=>'That account no longer exists.']); break; }
            // Reactivating is for admins only: someone who was deactivated has to ask an admin.
            if ($status === 'active' && !isAdmin($me)) {
                echo json_encode(['success'=>false,'error'=>'Only an admin can reactivate an account.']); break;
            }
            // Deactivated accounts can't sign in, so guard against locking out the people who run the site.
            if ($status === 'inactive' && $id === (int)$me['id']) {
                echo json_encode(['success'=>false,'error'=>"You can't deactivate your own account."]); break;
            }
            if ($status === 'inactive' && !isAdmin($me) && isStaff($target)) {
                echo json_encode(['success'=>false,'error'=>"Only an admin can deactivate an organiser's account."]); break;
            }
            accountSetStatus($db, $id, $status, (int)$me['id']);
            echo json_encode(['success'=>true]);
            break;

        case 'request_account_deletion':
            // A member deleting their own account: password first, then a link by email to confirm.
            requireMethod('POST');
            $me = requireLogin();
            if (isAdmin($me)) {
                echo json_encode(['success'=>false,'error'=>'Admin accounts can\'t be deleted here. Ask another admin.']); break;
            }
            $db = getDB();
            $pw = $db->prepare("SELECT password FROM users WHERE id=?");
            $pw->execute([$me['id']]);
            if (!password_verify((string)($input['password'] ?? ''), (string)$pw->fetchColumn())) {
                echo json_encode(['success'=>false,'error'=>'That password isn\'t right.']); break;
            }
            $code = bin2hex(random_bytes(32));
            $db->prepare("UPDATE users SET delete_token=?, delete_expires=? WHERE id=?")
               ->execute([hash('sha256', $code), date('Y-m-d H:i:s', time() + ACCOUNT_DELETE_EXPIRES), $me['id']]);
            if (!mailAccountDeletion($me['email'], trim($me['first_name']), $code)) {
                echo json_encode(['success'=>false,'error'=>'We couldn\'t send the email. Please try again later.']); break;
            }
            echo json_encode(['success'=>true, 'email'=>$me['email']]);
            break;

        case 'confirm_account_deletion':
            // From the emailed link (delete_account.php). Posted from that page, never on just opening the
            // link, so an email program checking links can't delete anyone.
            requireMethod('POST');
            $db   = getDB();
            $user = accountForDeleteCode($db, (string)($input['token'] ?? ''));
            if (!$user) { echo json_encode(['success'=>false,'error'=>'This link has expired or was already used.']); break; }
            accountErase($db, (int)$user['id'], (int)$user['id']);
            if ((int)($_SESSION['user_id'] ?? 0) === (int)$user['id']) authLogout();
            echo json_encode(['success'=>true]);
            break;

        // ── ADMIN ONLY ───────────────────────────────────────────────────────
        case 'get_users':
            requireRole('admin');
            $db   = getDB();
            $rows = $db->query(
                "SELECT u.id,u.email,u.first_name,u.last_name,u.role,u.extra_roles,u.committee_title,u.membership_number,u.membership_expiry,
                        u.membership_status,u.phone,u.created_at,u.email_verified,u.account_status,u.invite_pending,u.invited_at,u.zeffy_email,
                        u.status_changed_at,
                        cm.id AS cur_membership_id, cm.tier_name AS cur_plan, cm.started_at AS cur_started,
                        cm.expires_at AS cur_expires, cm.status AS cur_status, cm.family_members AS cur_family,
                        CASE WHEN c.id=u.id THEN 'self' WHEN c.account_status='deleted' THEN 'a deleted account'
                             ELSE trim(c.first_name||' '||c.last_name) END AS status_changed_by_name
                 FROM users u LEFT JOIN users c ON c.id=u.status_changed_by
                 LEFT JOIN memberships cm ON cm.id = " . currentMembershipSql() . "
                 ORDER BY u.first_name||' '||u.last_name COLLATE NOCASE, u.id"
            )->fetchAll();
            echo json_encode(['success' => true, 'users' => $rows, 'committee_titles' => committeeTitleOptions($db)]);
            break;

        case 'invite_user':
            // Create a staff account and email the person a link to set their own password.
            requireMethod('POST');
            requireRole('admin');
            $db    = getDB();
            $email = strtolower(trim($input['email'] ?? ''));
            $first = trim($input['first_name'] ?? '');
            $last  = trim($input['last_name'] ?? '');
            if (!validEmail($email)) { echo json_encode(['success'=>false,'error'=>'Enter a valid email address.']); break; }
            if ($first === '') { echo json_encode(['success'=>false,'error'=>'First name is required.']); break; }

            $labels = ['admin'=>'Admin','coordinator'=>'Coordinator','cultural_coordinator'=>'Cultural Coordinator',
                       'sports_coordinator'=>'Sports Coordinator','membership_coordinator'=>'Membership Coordinator',
                       'social_media'=>'Social Media'];
            $roles = array_values(array_intersect(array_keys($labels), (array)($input['roles'] ?? [])));
            if (!$roles) { echo json_encode(['success'=>false,'error'=>'Choose at least one type of access.']); break; }

            $exists = $db->prepare("SELECT id FROM users WHERE lower(email)=? LIMIT 1");
            $exists->execute([$email]);
            if ($exists->fetch()) { echo json_encode(['success'=>false,'error'=>'That email already has an account. Use Assign Role below to give it access instead.']); break; }

            // $roles is already in privilege order (admin first), so [0] is the primary role
            $token   = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', time() + INVITE_EXPIRES);
            $db->prepare(
                "INSERT INTO users (email,password,first_name,last_name,role,extra_roles,email_verified,account_status,
                                    invite_pending,invited_at,reset_token,reset_expires)
                 VALUES (?,?,?,?,?,?,1,'active',1,CURRENT_TIMESTAMP,?,?)"
            )->execute([
                $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $first, $last,
                $roles[0], json_encode(array_slice($roles, 1)), $token, $expires,
            ]);

            $access = implode(', ', array_map(fn($r) => $labels[$r], $roles));
            $sent   = mailInvite($email, $first, $access, $token);
            echo json_encode(['success' => true, 'emailed' => $sent]);
            break;

        case 'resend_invite':
            requireMethod('POST');
            requireRole('admin');
            $db   = getDB();
            $stmt = $db->prepare("SELECT id,email,first_name,role,extra_roles FROM users WHERE id=? AND invite_pending=1 AND account_status='active' LIMIT 1");
            $stmt->execute([(int)($input['id'] ?? 0)]);
            $u = $stmt->fetch();
            if (!$u) { echo json_encode(['success'=>false,'error'=>'No pending invite for that user.']); break; }

            // Accounts made from Zeffy purchases get their own email (new temporary password)
            $auto = $db->prepare("SELECT 1 FROM auto_accounts WHERE user_id=?");
            $auto->execute([$u['id']]);
            if ($auto->fetchColumn()) {
                echo json_encode(['success' => true, 'emailed' => autoAccountSend($db, (int)$u['id'])]);
                break;
            }

            $token = bin2hex(random_bytes(32));
            $db->prepare("UPDATE users SET reset_token=?, reset_expires=?, invited_at=CURRENT_TIMESTAMP WHERE id=?")
               ->execute([$token, date('Y-m-d H:i:s', time() + INVITE_EXPIRES), $u['id']]);

            $labels = ['admin'=>'Admin','coordinator'=>'Coordinator','cultural_coordinator'=>'Cultural Coordinator',
                       'sports_coordinator'=>'Sports Coordinator','membership_coordinator'=>'Membership Coordinator',
                       'social_media'=>'Social Media','member'=>'Member','non_member'=>'Non-Member'];
            $roles  = array_merge([$u['role']], json_decode($u['extra_roles'] ?: '[]', true) ?: []);
            $access = implode(', ', array_map(fn($r) => $labels[$r] ?? $r, $roles));
            echo json_encode(['success' => true, 'emailed' => mailInvite($u['email'], $u['first_name'], $access, $token)]);
            break;

        // ── AUTOMATIC ACCOUNTS FROM ZEFFY ───────────────────────────────────
        case 'auto_accounts_status':
            requireRole('admin');
            echo json_encode(['success' => true] + autoAccountsStatus(getDB()));
            break;

        case 'auto_accounts_save':
            requireMethod('POST');
            requireRole('admin');
            if (array_key_exists('batch', $input)) {
                $n = (int)$input['batch'];
                if ($n < 1 || $n > 100) { echo json_encode(['success'=>false,'error'=>'Emails per hour must be between 1 and 100.']); break; }
                putSetting('auto_accounts_batch', (string)$n);
            }
            if (array_key_exists('enabled', $input)) {
                $on = !empty($input['enabled']);
                if ($on && ($problem = autoAccountsSiteUrlProblem())) {
                    echo json_encode(['success'=>false,'error'=>$problem]); break;
                }
                putSetting('auto_accounts_enabled', $on ? '1' : '0');
            }
            echo json_encode(['success' => true]);
            break;

        case 'auto_accounts_run':
            requireMethod('POST');
            requireRole('admin');
            if (!autoAccountsEnabled()) { echo json_encode(['success'=>false,'error'=>'Turn automatic accounts on first.']); break; }
            echo json_encode(['success' => true, 'result' => autoAccountsRun(getDB())]);
            break;

        case 'auto_accounts_test_email':
            // A sample of the email, sent only to the admin who asks. Creates nothing.
            requireMethod('POST');
            $me   = requireRole('admin');
            $kind = ($input['kind'] ?? '') === 'non_member' ? 'non_member' : 'member';
            $summary = $kind === 'member'
                ? ['plan' => 'Family of 4', 'expires' => date('Y-m-d', strtotime('+1 year')),
                   'tickets' => [['title' => 'Sample event', 'details' => '2x Members']]]
                : ['plan' => null, 'expires' => null,
                   'tickets' => [['title' => 'Sample event', 'details' => '2x Non-members']]];
            $ok = mailAutoAccount($me['email'], $me['first_name'], $kind, 'Kp7mQ4xa', 'sample-link-does-not-work',
                                  $summary, !empty($input['reminder']));
            echo json_encode(['success' => $ok, 'error' => $ok ? null : 'The email could not be sent.', 'to' => $me['email']]);
            break;

        case 'search_user_by_email':
            requireRole('admin');
            $db    = getDB();
            $email = strtolower(trim($input['email'] ?? ''));
            if (!$email) { echo json_encode(['success'=>false,'error'=>'Email required']); break; }
            $stmt  = $db->prepare("SELECT id,email,first_name,last_name,role,extra_roles,account_status FROM users WHERE email LIKE ? AND account_status<>'deleted' LIMIT 10");
            $stmt->execute(['%' . $email . '%']);
            echo json_encode(['success'=>true,'users'=>$stmt->fetchAll()]);
            break;

        case 'assign_role':
            requireMethod('POST');
            requireRole('admin');
            $db      = getDB();
            $id      = (int)($input['id'] ?? 0);
            $allowed = ['non_member','member','coordinator','social_media','membership_coordinator','cultural_coordinator','sports_coordinator','admin'];
            // Accept either a `roles` array (multi-role) or a single `role` (legacy)
            $roles = [];
            if (!empty($input['roles']) && is_array($input['roles'])) {
                foreach ($input['roles'] as $r) {
                    if (in_array($r, $allowed, true)) $roles[] = $r;
                }
            } elseif (!empty($input['role']) && in_array($input['role'], $allowed, true)) {
                $roles[] = $input['role'];
            }
            if (!$id || empty($roles)) { echo json_encode(['success'=>false,'error'=>'User id and at least one valid role required']); break; }
            // Determine primary role by hierarchy; remainder go into extra_roles
            $hierarchy = ['admin','coordinator','cultural_coordinator','sports_coordinator','membership_coordinator','social_media','member','non_member'];
            usort($roles, fn($a,$b) => array_search($a,$hierarchy) <=> array_search($b,$hierarchy));
            $primaryRole = $roles[0];
            $extraRoles  = array_slice($roles, 1);
            $db->prepare("UPDATE users SET role=?, extra_roles=? WHERE id=? AND account_status<>'deleted'")->execute([$primaryRole, json_encode($extraRoles), $id]);
            echo json_encode(['success'=>true,'role'=>$primaryRole,'extra_roles'=>$extraRoles]);
            break;

        case 'update_user':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            if (!validEmail(strtolower(trim($input['email'] ?? '')))) {
                echo json_encode(['success'=>false,'error'=>'Enter a valid email address.']); break;
            }
            $upd = $db->prepare(
                "UPDATE users SET first_name=?,last_name=?,email=?,role=?,extra_roles=?,membership_expiry=?,membership_status=COALESCE(?,membership_status),phone=?,
                                  committee_title=COALESCE(?,committee_title) WHERE id=? AND account_status<>'deleted'"
            );
            // Committee title: just a name shown on their announcements ("Secretary"); unchanged unless sent.
            $committeeTitle = array_key_exists('committee_title', $input)
                ? mb_substr(trim(strip_tags((string)$input['committee_title'])), 0, 60) : null;
            // If extra_roles provided (array), validate and re-sort just like assign_role
            $allowedRoles = ['non_member','member','coordinator','social_media','membership_coordinator','cultural_coordinator','sports_coordinator','admin'];
            $updRoles = [];
            if (!empty($input['extra_roles']) && is_array($input['extra_roles'])) {
                foreach ($input['extra_roles'] as $r) { if (in_array($r,$allowedRoles,true)) $updRoles[]=$r; }
            }
            $upd->execute([
                trim($input['first_name'] ?? ''),
                trim($input['last_name']  ?? ''),
                strtolower(trim($input['email'] ?? '')),
                in_array($input['role']??'',$allowedRoles,true) ? $input['role'] : 'non_member',
                json_encode($updRoles),
                $input['membership_expiry'] ?? null,
                $input['membership_status'] ?? null, // unchanged unless sent
                trim($input['phone'] ?? ''),
                $committeeTitle,
                (int)($input['id'] ?? 0),
            ]);
            if (!empty($input['new_password'])) {
                $db->prepare("UPDATE users SET password=? WHERE id=? AND account_status<>'deleted'")->execute([
                    password_hash($input['new_password'], PASSWORD_DEFAULT), (int)$input['id']
                ]);
            }
            echo json_encode(['success' => true]);
            break;

        case 'admin_set_zeffy_email':
            // Admin override for members who can't open the inbox they used on Zeffy.
            requireMethod('POST');
            requireRole('admin');
            echo json_encode(zeffyAdminSetEmail(getDB(), (int)($input['id'] ?? 0), (string)($input['zeffy_email'] ?? '')));
            break;

        case 'delete_user':
            requireMethod('POST');
            requireRole('admin');
            // Erases the person and their records but keeps the row with its member ID, shown as
            // "Deleted account", so the admin can see the number existed and it's never reused.
            $uid = (int)($input['id'] ?? 0);
            $me  = getCurrentUser();
            if ($uid === (int)$me['id']) { echo json_encode(['success'=>false,'error'=>'Cannot delete yourself']); break; }
            $db = getDB();
            $found = $db->prepare("SELECT 1 FROM users WHERE id=? AND account_status<>'deleted'");
            $found->execute([$uid]);
            if (!$found->fetch()) { echo json_encode(['success'=>false,'error'=>'That account has already been deleted.']); break; }
            accountErase($db, $uid, (int)$me['id']);
            echo json_encode(['success' => true]);
            break;

        case 'get_all_tickets':
            requireRole('admin');
            $db   = getDB();
            $rows = $db->query(
                "SELECT t.*, e.title AS event_title, e.event_date,
                        u.first_name||' '||u.last_name AS member_name, u.email AS member_email, u.membership_number
                 FROM tickets t
                 JOIN events e ON t.event_id=e.id
                 JOIN users  u ON t.user_id=u.id
                 ORDER BY t.purchase_date DESC"
            )->fetchAll();
            echo json_encode(['success' => true, 'tickets' => $rows]);
            break;

        case 'update_ticket_status':
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $db->prepare("UPDATE tickets SET status=? WHERE id=?")->execute([
                $input['status'] ?? 'confirmed',
                (int)($input['id'] ?? 0),
            ]);
            echo json_encode(['success' => true]);
            break;

        // ── ZEFFY INTEGRATION ────────────────────────────────────────────────

        case 'zeffy_verify_membership':
            // Zeffy purchases flow in automatically via the Zapier webhook. This
            // endpoint lets a member re-check immediately: it optionally records
            // an alternate Zeffy email, then applies any pending payments held
            // for their email(s).
            requireMethod('POST');
            $user = requireLogin();
            $db   = getDB();

            // A different Zeffy email must be confirmed from its own inbox first.
            $altEmail = strtolower(trim($input['zeffy_email'] ?? ''));
            if ($altEmail !== '' && $altEmail !== strtolower($user['email'])) {
                $link = zeffyRequestEmailLink($db, $user, $altEmail);
                if (empty($link['already'])) { echo json_encode($link); break; }
            }

            $applied = zeffyReconcilePending($db, (int)$user['id']);

            // Re-read membership status after reconciliation.
            $st = $db->prepare("SELECT membership_status, membership_expiry FROM users WHERE id=?");
            $st->execute([$user['id']]);
            $info = $st->fetch();

            if ($applied > 0 || ($info['membership_status'] ?? 'none') === 'active') {
                echo json_encode([
                    'success'   => true,
                    'message'   => $applied > 0
                        ? 'Found your Zeffy purchase. Your membership is now active!'
                        : 'Your membership is already active.',
                    'expires_at' => $info['membership_expiry'] ?? null,
                ]);
            } else {
                echo json_encode([
                    'success' => false,
                    'error'   => "We haven't received a Zeffy purchase for your email yet. Purchases sync automatically within a minute of paying. If you used a different email on Zeffy, enter it above and try again.",
                ]);
            }
            break;

        case 'zeffy_sync_tickets':
            // Re-apply any pending Zeffy purchases for this user, then return cache.
            requireMethod('POST');
            $user = requireLogin();
            $db   = getDB();

            zeffyReconcilePending($db, (int)$user['id']);

            // Always stamp the sync time on every click, even if nothing changed.
            $syncedAt = date('Y-m-d H:i:s');
            $db->prepare("UPDATE users SET zeffy_synced_at=? WHERE id=?")->execute([$syncedAt, $user['id']]);

            $stmt = $db->prepare("SELECT * FROM zeffy_purchases WHERE user_id=? ORDER BY bought_at DESC");
            $stmt->execute([$user['id']]);
            $purchases = zeffyPurchasesForMember($stmt->fetchAll());
            echo json_encode(['success' => true, 'purchases' => $purchases, 'count' => count($purchases), 'synced_at' => $syncedAt]);
            break;

        case 'zeffy_get_tickets':
            // Return cached Zeffy purchases for the current user
            $user = requireLogin();
            $db   = getDB();
            $stmt = $db->prepare("SELECT * FROM zeffy_purchases WHERE user_id=? ORDER BY bought_at DESC");
            $stmt->execute([$user['id']]);
            $rows = zeffyPurchasesForMember($stmt->fetchAll());

            $ur2 = $db->prepare("SELECT zeffy_synced_at, zeffy_email, zeffy_email_pending FROM users WHERE id=?");
            $ur2->execute([$user['id']]);
            $uInfo = $ur2->fetch();

            echo json_encode([
                'success'   => true,
                'purchases' => $rows,
                'synced_at' => $uInfo['zeffy_synced_at'] ?? null,
                'zeffy_email' => $uInfo['zeffy_email'] ?? null,
                'zeffy_email_pending' => $uInfo['zeffy_email_pending'] ?? null,
            ]);
            break;

        case 'zeffy_all_purchases':
            // Every stored Zeffy purchase (tickets and memberships) for the admin
            // list: ones linked to an account plus ones held until the buyer signs up.
            requireRole('admin');
            $db   = getDB();
            $rows = [];

            $linked = $db->query(
                "SELECT p.*, u.first_name||' '||u.last_name AS account_name, u.email AS account_email,
                        u.membership_number AS account_member_id
                 FROM zeffy_purchases p JOIN users u ON p.user_id=u.id"
            )->fetchAll();
            foreach ($linked as $p) {
                $d = zeffyPurchaseDisplay($p);
                $rows[] = [
                    'buyer_name'  => $d['buyer_name'] ?: trim($p['account_name']),
                    'buyer_email' => $d['buyer_email'] ?: $p['account_email'],
                    'event'       => $p['form_title'],
                    'details'     => $d['details'],
                    'quantity'    => $d['quantity'],
                    'amount'      => (float)$p['amount'],
                    'currency'    => $p['currency'],
                    'status'      => $p['status'],
                    'bought_at'   => $p['bought_at'],
                    'family'      => $d['family'],
                    'member_id'   => (string)$p['account_member_id'],
                    'has_account' => true,
                ];
            }

            $pending = $db->query("SELECT * FROM zeffy_pending_payments")->fetchAll();
            foreach ($pending as $p) {
                $d = zeffyPurchaseDisplay($p);
                $rows[] = [
                    'buyer_name'  => $d['buyer_name'],
                    'buyer_email' => $d['buyer_email'] ?: $p['email'],
                    'event'       => $p['form_title'],
                    'details'     => $d['details'],
                    'quantity'    => $d['quantity'],
                    'amount'      => (float)$p['amount'],
                    'currency'    => $p['currency'],
                    'status'      => $p['status'],
                    'bought_at'   => $p['bought_at'],
                    'family'      => $d['family'],
                    'member_id'   => $d['entered_member_id'],   // as typed on the Zeffy form (no account yet)
                    'has_account' => false,
                ];
            }

            usort($rows, fn($a, $b) => strcmp((string)$b['bought_at'], (string)$a['bought_at']));
            echo json_encode(['success' => true, 'purchases' => $rows]);
            break;

        case 'zeffy_save_settings':
            requireMethod('POST');
            requireRole('admin');
            $formSlug = trim($input['zeffy_membership_form_slug'] ?? '');
            putSetting('zeffy_membership_form_slug', $formSlug);
            echo json_encode(['success' => true]);
            break;

        case 'zeffy_get_settings':
            // Returns the Zapier webhook details + live receive stats for the admin.
            requireRole('admin');
            $secret = zeffyWebhookSecret();
            $base   = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
                      . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
            $dir    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
            $webhookUrl = $base . $dir . '/api.php?action=zeffy_webhook&token=' . $secret;

            $db = getDB();
            $pending = (int)$db->query("SELECT COUNT(*) c FROM zeffy_pending_payments")->fetch()['c'];

            echo json_encode([
                'success'      => true,
                'webhook_url'  => $webhookUrl,
                'form_slug'    => getSetting('zeffy_membership_form_slug', ZEFFY_MEMBERSHIP_FORM_SLUG),
                'last_received' => getSetting('zeffy_webhook_last_at', ''),
                'total_received' => (int)getSetting('zeffy_webhook_count', '0'),
                'pending_count' => $pending,
                'last_payload' => getSetting('zeffy_webhook_last_payload', ''),
                'api_key_set'     => (getSetting('zeffy_api_key', '') ?: ZEFFY_API_KEY) !== '',
                'api_last_sync'   => getSetting('zeffy_api_last_sync', ''),
                'api_last_result' => json_decode(getSetting('zeffy_api_last_result', '') ?: 'null', true),
                'api_last_error'  => getSetting('zeffy_api_last_error', ''),
            ]);
            break;

        case 'zeffy_api_sync':
            // Admin: pull payments from the Zeffy API now (the hourly job does the same).
            // Records purchases only; never sends email.
            requireMethod('POST');
            requireRole('admin');
            echo json_encode(zeffyApiSync(getDB(), !empty($input['full'])));
            break;

        case 'zeffy_regenerate_webhook':
            // Rotate the webhook secret (invalidates the old URL).
            requireMethod('POST');
            requireRole('admin');
            putSetting('zeffy_webhook_secret', bin2hex(random_bytes(24)));
            echo json_encode(['success' => true]);
            break;

        case 'zeffy_reconcile_all':
            // Admin: re-apply every held pending payment against existing accounts.
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();
            $emails = $db->query("SELECT DISTINCT lower(email) e FROM zeffy_pending_payments")->fetchAll();
            $applied = 0;
            foreach ($emails as $row) {
                $u = zeffyFindUserByEmail($db, $row['e']);
                if ($u) $applied += zeffyReconcilePending($db, (int)$u['id']);
            }
            // Also repair the plan/tier on existing memberships (fixes any that
            // were activated before tier resolution was corrected).
            $repaired  = zeffyResyncMembershipPlans($db);
            $remaining = (int)$db->query("SELECT COUNT(*) c FROM zeffy_pending_payments")->fetch()['c'];
            echo json_encode(['success' => true, 'applied' => $applied, 'plans_fixed' => $repaired, 'pending_remaining' => $remaining]);
            break;

        case 'zeffy_import_csv':
            // Admin uploads an export of purchases; each row is matched to an
            // account by email. Memberships activate; other purchases (event
            // tickets, etc.) are recorded on the buyer's account.
            requireMethod('POST');
            requireRole('admin');
            $db = getDB();

            if (empty($_FILES['csv']) || ($_FILES['csv']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                echo json_encode(['success' => false, 'error' => 'No file uploaded. Choose a CSV file and try again.']);
                break;
            }
            $fh = fopen($_FILES['csv']['tmp_name'], 'r');
            if (!$fh) {
                echo json_encode(['success' => false, 'error' => 'Could not read the uploaded file.']);
                break;
            }

            $headers = fgetcsv($fh, 0, ',', '"', '\\');
            // Strip a UTF-8 BOM from the first header if present.
            if ($headers && isset($headers[0])) $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
            if (!$headers) {
                fclose($fh);
                echo json_encode(['success' => false, 'error' => 'The file appears to be empty.']);
                break;
            }

            $stats = ['rows' => 0, 'matched' => 0, 'activated' => 0, 'tickets' => 0, 'pending' => 0, 'skipped' => 0, 'refunded' => 0];
            while (($data = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
                // Skip fully blank lines.
                if (count(array_filter($data, fn($v) => trim((string)$v) !== '')) === 0) continue;

                $assoc = [];
                foreach ($headers as $i => $h) { $assoc[$h] = $data[$i] ?? ''; }

                $norm  = zeffyCsvRowToNorm($assoc);
                $stats['rows']++;

                // Refunded/cancelled rows never count, and undo an earlier import of the same payment.
                if (zeffyIsRefunded($norm)) {
                    $stats['refunded'] += zeffyRemoveRefunded($db, $norm) > 0 ? 1 : 0;
                    $stats['skipped']++;
                    continue;
                }

                $email = strtolower(trim($norm['buyer_email'] ?? ''));
                if ($email === '' || !validEmail($email)) {
                    $stats['skipped']++;
                    continue;
                }

                $u = zeffyFindUserByEmail($db, $email);
                if ($u) {
                    $stats['matched']++;
                    if (zeffyApplyPaymentToUser($db, (int)$u['id'], $norm)) $stats['activated']++;
                    else $stats['tickets']++;
                } else {
                    zeffyStorePending($db, $email, $norm);
                    $stats['pending']++;
                }
            }
            fclose($fh);

            putSetting('zeffy_webhook_last_at', date('Y-m-d H:i:s'));

            echo json_encode(['success' => true] + $stats);
            break;

        case 'zeffy_update_user_email':
            requireMethod('POST');
            $user = requireLogin();
            echo json_encode(zeffyRequestEmailLink(getDB(), $user, (string)($input['zeffy_email'] ?? '')));
            break;

        case 'zeffy_confirm_email':
            // Public: the token itself proves the visitor received the email.
            requireMethod('POST');
            echo json_encode(zeffyConfirmEmailLink(getDB(), trim((string)($input['token'] ?? ''))));
            break;

        case 'zeffy_cancel_email':
            requireMethod('POST');
            zeffyCancelEmailLink(getDB(), trim((string)($input['token'] ?? '')));
            echo json_encode(['success' => true]);
            break;

        // ── MEMBERSHIP MANAGEMENT ────────────────────────────────────────────
        case 'get_my_membership':
            $user = requireLogin();
            $db   = getDB();
            $stmt = $db->prepare(
                "SELECT m.id, m.tier_name, m.price_paid, m.started_at, m.expires_at, m.status, m.is_recurring,
                        m.family_members, mt.icon
                 FROM memberships m LEFT JOIN membership_tiers mt ON m.tier_id=mt.id
                 WHERE m.user_id=?
                 ORDER BY (m.status IN ('active','cancelled')) DESC, m.expires_at DESC, m.id DESC"   // current first (see currentMembershipSql)
            );
            $stmt->execute([$user['id']]);
            $all = $stmt->fetchAll();
            foreach ($all as &$m) $m['family'] = familyList($m['family_members']);
            unset($m);
            echo json_encode([
                'success'    => true,
                'membership' => $all[0] ?? null,
                'history'    => array_slice($all, 1),
                'primary'    => trim($user['first_name'] . ' ' . $user['last_name']),
                'status'     => $user['membership_status'] ?? 'none',
                'summary'    => membershipSummary($db, $user),
            ]);
            break;

        case 'mark_seen':
            // The person opened News or Events: newer items there stop showing "New" in the menu.
            requireMethod('POST');
            $me   = getCurrentUser();
            $what = ['news' => 'seen_news_at', 'events' => 'seen_events_at'][$input['what'] ?? ''] ?? null;
            if ($me && $what) getDB()->prepare("UPDATE users SET $what=CURRENT_TIMESTAMP WHERE id=?")->execute([$me['id']]);
            echo json_encode(['success' => true]);
            break;

        case 'cancel_membership':
            requireMethod('POST');
            $user = requireLogin();
            if (!isActiveMember($user)) { echo json_encode(['success'=>false,'error'=>'No active membership']); break; }
            $db = getDB();
            // Mark the most recent active membership as cancelled (expires at period end)
            $db->prepare("UPDATE memberships SET is_recurring=0, status='cancelled' WHERE user_id=? AND status='active'")
               ->execute([$user['id']]);
            echo json_encode(['success' => true, 'message' => 'Membership will not renew. Access continues until expiry.']);
            break;

        case 'toggle_membership_recurring':
            requireMethod('POST');
            $user = requireLogin();
            if (!isActiveMember($user)) { echo json_encode(['success'=>false,'error'=>'No active membership']); break; }
            $db   = getDB();
            $val  = (int)($input['is_recurring'] ?? 0);
            $db->prepare("UPDATE memberships SET is_recurring=? WHERE user_id=? AND status='active'")
               ->execute([$val, $user['id']]);
            echo json_encode(['success' => true]);
            break;

        case 'get_member_details':
            // One account's membership details for the admin and membership coordinator:
            // the primary member (the account holder), every membership, each with its family.
            requireRole(['admin', 'membership_coordinator']);
            $db = getDB();
            $id = (int)($_GET['id'] ?? 0);
            $u  = $db->prepare("SELECT id, first_name, last_name, email, phone, membership_number, membership_status,
                                       membership_expiry, account_status
                                FROM users WHERE id=? AND account_status<>'deleted'");
            $u->execute([$id]);
            $u = $u->fetch();
            if (!$u) { echo json_encode(['success' => false, 'error' => 'That account no longer exists.']); break; }
            $ms = $db->prepare("SELECT id, tier_name, price_paid, started_at, expires_at, status, notes, family_members, family_source
                                FROM memberships WHERE user_id=?
                                ORDER BY (status IN ('active','cancelled')) DESC, expires_at DESC, id DESC");
            $ms->execute([$id]);
            $ms = $ms->fetchAll();
            foreach ($ms as &$m) { $m['family'] = familyList($m['family_members']); unset($m['family_members']); }
            unset($m);
            echo json_encode(['success' => true, 'member' => $u, 'memberships' => $ms]);
            break;

        case 'set_family_members':
            // Correct a membership's family members. Saved names stay as entered (the Zeffy pull no
            // longer changes them); {reset:true} goes back to the names given on Zeffy.
            requireMethod('POST');
            requireRole(['admin', 'membership_coordinator']);
            $db  = getDB();
            $mid = (int)($input['membership_id'] ?? 0);
            $m   = $db->prepare("SELECT m.id, m.user_id FROM memberships m JOIN users u ON u.id=m.user_id
                                 WHERE m.id=? AND u.account_status<>'deleted'");
            $m->execute([$mid]);
            $m = $m->fetch();
            if (!$m) { echo json_encode(['success' => false, 'error' => 'That membership no longer exists.']); break; }
            if (!empty($input['reset'])) {
                $db->prepare("UPDATE memberships SET family_members='[]', family_source='' WHERE id=?")->execute([$mid]);
                zeffyRefreshFamily($db, (int)$m['user_id']);
            } else {
                $names = [];
                foreach ((array)($input['names'] ?? []) as $n) {
                    $n = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)$n))), 0, 80);
                    if ($n !== '' && !in_array(mb_strtolower($n), array_map('mb_strtolower', $names), true)) $names[] = $n;
                }
                if (count($names) > 12) { echo json_encode(['success' => false, 'error' => 'A membership can list at most 12 family members.']); break; }
                $db->prepare("UPDATE memberships SET family_members=?, family_source='staff' WHERE id=?")
                   ->execute([json_encode($names, JSON_UNESCAPED_UNICODE), $mid]);
            }
            $f = $db->prepare("SELECT family_members, family_source FROM memberships WHERE id=?");
            $f->execute([$mid]);
            $f = $f->fetch();
            echo json_encode(['success' => true, 'family' => familyList($f['family_members']), 'family_source' => $f['family_source']]);
            break;

        case 'get_all_memberships':
            requireRole('admin');
            $db   = getDB();
            $rows = $db->query(
                "SELECT m.*, u.first_name||' '||u.last_name AS member_name, u.email AS member_email,
                        u.membership_number, u.membership_status
                 FROM memberships m
                 JOIN users u ON m.user_id=u.id
                 ORDER BY m.created_at DESC, m.id DESC"
            )->fetchAll();
            echo json_encode(['success' => true, 'memberships' => $rows]);
            break;

        case 'activate_membership':
            requireMethod('POST');
            requireRole('admin');
            $db        = getDB();
            $uid       = (int)($input['user_id'] ?? 0);
            $tierId    = (int)($input['tier_id'] ?? 0);
            $tierName  = trim($input['tier_name'] ?? '');
            $pricePaid = (float)($input['price_paid'] ?? 0);
            $startedAt = $input['started_at'] ?? date('Y-m-d');
            $expiresAt = $input['expires_at'] ?? date('Y-m-d', strtotime('+1 year'));
            $recurring = (int)($input['is_recurring'] ?? 0);
            $notes     = trim($input['notes'] ?? '');
            $family    = [];
            foreach ((array)($input['family'] ?? []) as $n) {
                $n = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)$n))), 0, 80);
                if ($n !== '' && !in_array(mb_strtolower($n), array_map('mb_strtolower', $family), true)) $family[] = $n;
            }
            $family = array_slice($family, 0, 12);

            if (!$uid) { echo json_encode(['success'=>false,'error'=>'user_id required']); break; }

            // Close any existing active memberships for this user
            $db->prepare("UPDATE memberships SET status='superseded' WHERE user_id=? AND status='active'")
               ->execute([$uid]);

            // Insert new membership record
            $db->prepare("INSERT INTO memberships (user_id,tier_id,tier_name,price_paid,started_at,expires_at,is_recurring,status,notes,
                                                   family_members,family_source)
                          VALUES (?,?,?,?,?,?,?,'active',?,?,?)")
               ->execute([$uid, $tierId ?: null, $tierName, $pricePaid, $startedAt, $expiresAt, $recurring, $notes,
                          json_encode($family, JSON_UNESCAPED_UNICODE), $family ? 'staff' : '']);

            // Update membership status and expiry. A non-member becomes a member; an organiser keeps their role.
            $db->prepare("UPDATE users SET role=CASE WHEN role='non_member' THEN 'member' ELSE role END,
                                 membership_status='active', membership_expiry=? WHERE id=?")
               ->execute([$expiresAt, $uid]);

            echo json_encode(['success' => true]);
            break;

        case 'deactivate_membership':
            requireMethod('POST');
            requireRole('admin');
            $db  = getDB();
            $uid = (int)($input['user_id'] ?? 0);
            if (!$uid) { echo json_encode(['success'=>false,'error'=>'user_id required']); break; }

            $db->prepare("UPDATE memberships SET status='expired' WHERE user_id=? AND status='active'")
               ->execute([$uid]);
            // A member goes back to non-member; an organiser keeps their role.
            $db->prepare("UPDATE users SET role=CASE WHEN role='member' THEN 'non_member' ELSE role END,
                                 membership_status='expired', membership_expiry=? WHERE id=?")
               ->execute([date('Y-m-d'), $uid]);

            echo json_encode(['success' => true]);
            break;

        // ── FILE UPLOAD ──────────────────────────────────────────────────────
        case 'upload_image':
            // Posts (social media), event pictures (cultural and sports coordinators), committee
            // photos: the same roles that can open those editors. Membership-only coordinators can't.
            requireRole(['admin', 'coordinator', 'social_media', 'cultural_coordinator', 'sports_coordinator']);
            requireMethod('POST');
            if (empty($_FILES['image'])) {
                // An upload bigger than the server takes arrives with no file at all.
                echo json_encode(['success'=>false,'error'=>'The picture didn\'t arrive. It may be too large: please use one under 25 MB.']); break;
            }
            $dir = (string)($_POST['upload_dir'] ?? 'posts');
            if (!in_array($dir, ['posts', 'events', 'committee', 'content', 'slideshow'], true)) $dir = 'posts';
            $result = handleImageUpload($_FILES['image'], $dir);
            echo json_encode($result);
            break;

        default:
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => "Unknown action: $action"]);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}

// ─── Helpers ────────────────────────────────────────────────────────────────

/**
 * An event's details from a create_event / update_event request, cleaned and checked, in the
 * column order of those two queries. A field the request leaves out keeps its value from $current
 * (the event as saved), so a form that sends only some fields can't blank the others.
 * Returns ['error' => message] when something needs fixing.
 */
function eventDetailsFromInput(array $input, array $current = []): array {
    $get = fn(string $k, $default = '') => array_key_exists($k, $input) ? $input[$k] : ($current[$k] ?? $default);

    $title = trim((string)$get('title'));
    if ($title === '') return ['error' => 'Please give the event a title.'];
    $date = trim((string)$get('event_date'));
    if ($date !== '' && !(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date))) {
        return ['error' => 'Please pick the date from the calendar.'];
    }
    // The ticket link becomes a button on the event page, so only real web addresses.
    $ticket = trim((string)$get('ticket_url'));
    if ($ticket !== '' && !(preg_match('#^https?://#i', $ticket) && filter_var($ticket, FILTER_VALIDATE_URL))) {
        return ['error' => 'The ticket link must be a full web address starting with https://'];
    }
    $prices = [];
    foreach (['member_price', 'regular_price'] as $k) {
        $p = $get($k, 0);
        if ($p === '' || $p === null) $p = 0;
        if (!is_numeric($p) || $p < 0) return ['error' => 'Prices must be numbers (0 or more).'];
        $prices[$k] = round((float)$p, 2);
    }
    return [
        'title'          => $title,
        'title_tamil'    => trim((string)$get('title_tamil')),
        'description'    => (string)$get('description'),
        'event_date'     => $date === '' ? null : $date,
        'event_time'     => trim((string)$get('event_time')),
        'event_end_time' => trim((string)$get('event_end_time')),
        'location'       => trim((string)$get('location')),
        'image_path'     => (string)$get('image_path'),
        'ticket_url'     => $ticket,
        'member_price'   => $prices['member_price'],
        'regular_price'  => $prices['regular_price'],
        // Upcoming follows the date; an event with no date yet counts as upcoming unless set otherwise.
        'is_upcoming'    => $date !== '' ? (int)(strtotime($date) >= strtotime(date('Y-m-d'))) : (int)$get('is_upcoming', 1),
        'is_published'   => (int)$get('is_published', 1) ? 1 : 0,
    ];
}

function requireMethod(string $method): void {
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Method not allowed']);
        exit;
    }
}

function handleImageUpload(array $file, string $subdir = 'posts'): array {
    $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
    $exts    = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $why = [UPLOAD_ERR_INI_SIZE => 'The picture is too large: please use one under 25 MB.',
                UPLOAD_ERR_FORM_SIZE => 'The picture is too large: please use one under 25 MB.',
                UPLOAD_ERR_PARTIAL => 'The upload was interrupted. Please try again.',
                UPLOAD_ERR_NO_FILE => 'No picture was chosen.'][$file['error']] ?? null;
        return ['success'=>false,'error'=> $why ?? 'Upload failed: error code '.$file['error']];
    }
    $mime = mime_content_type($file['tmp_name']);
    if (!in_array($mime, $allowed)) {
        $hint = match (true) {
            in_array($mime, ['image/heic', 'image/heif'], true) => ' This one is HEIC (the iPhone/Mac photo format): export it as JPEG first.',
            $mime === 'application/pdf' => ' This one is a PDF: save the poster as a JPEG or PNG picture first.',
            default => '',
        };
        return ['success'=>false,'error'=>'Only JPEG, PNG, GIF and WebP images allowed.' . $hint];
    }
    if ($file['size'] > 25 * 1024 * 1024) {
        return ['success'=>false,'error'=>'Image must be under 25 MB.'];
    }

    $dir = UPLOADS_PATH . $subdir . '/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $filename = uniqid('img_', true) . '.' . $exts[$mime];
    $dest     = $dir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['success'=>false,'error'=>'Could not save file.'];
    }

    return [
        'success'  => true,
        'path'     => UPLOADS_URL . $subdir . '/' . $filename,
        'filename' => $filename,
    ];
}

/**
 * Upload photo to Cloudinary (if configured) or local storage.
 */
function uploadToCloudinaryOrLocal(array $file, string $eventId, ?string $folder = null): array {
    // $folder: storage folder instead of the event's (e.g. 'sponsors')
    // Validate file type and size
    $allowed = ['image/jpeg', 'image/png', 'image/webp'];
    $exts    = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success'=>false,'error'=>'Upload failed: error code '.$file['error']];
    }
    $mime = mime_content_type($file['tmp_name']);
    if (!in_array($mime, $allowed)) {
        return ['success'=>false,'error'=>'Only JPEG, PNG, and WebP images allowed.'];
    }
    if ($file['size'] > 10 * 1024 * 1024) {
        return ['success'=>false,'error'=>'Image must be under 10 MB.'];
    }

    $cloudName = CLOUDINARY_CLOUD_NAME;
    $apiKey    = CLOUDINARY_API_KEY;
    $apiSecret = CLOUDINARY_API_SECRET;

    if ($cloudName && $apiKey && $apiSecret) {
        // Upload to Cloudinary
        $cldFolder = CLOUDINARY_FOLDER . '/' . ($folder ?? 'event_' . $eventId);
        $timestamp = time();
        $sigStr    = "folder={$cldFolder}&timestamp={$timestamp}" . $apiSecret;
        $signature = sha1($sigStr);

        $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloudName}/image/upload");
        $postFields = [
            'file'      => new CURLFile($file['tmp_name'], $mime, $file['name']),
            'api_key'   => $apiKey,
            'timestamp' => $timestamp,
            'folder'    => $cldFolder,
            'signature' => $signature,
        ];
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postFields,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($code === 200 && $resp) {
            $data = json_decode($resp, true);
            if (!empty($data['secure_url'])) {
                return [
                    'success'   => true,
                    'url'       => $data['secure_url'],
                    'public_id' => $data['public_id'] ?? '',
                ];
            }
        }
        // Cloudinary failed — return its error message if available
        $errMsg = 'Upload to photo service failed.';
        if ($resp) {
            $errData = json_decode($resp, true);
            if (!empty($errData['error']['message'])) {
                $errMsg = $errData['error']['message'];
            }
        }
        return ['success'=>false,'error'=>$errMsg];
    }

    // Local file storage
    $ext    = $exts[$mime] ?? 'jpg';
    $sub    = $folder ?? ('events/' . $eventId);
    $dir    = UPLOADS_PATH . $sub . '/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $filename = uniqid('photo_', true) . '.' . $ext;
    $dest     = $dir . $filename;

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['success'=>false,'error'=>'Could not save file.'];
    }

    return [
        'success'   => true,
        'url'       => UPLOADS_URL . $sub . '/' . $filename,
        'public_id' => '',
    ];
}

/**
 * Delete an image from Cloudinary by public_id.
 */
function _deleteFromCloudinary(string $publicId): bool {
    $cloudName = CLOUDINARY_CLOUD_NAME;
    $apiKey    = CLOUDINARY_API_KEY;
    $apiSecret = CLOUDINARY_API_SECRET;
    if (!$cloudName || !$apiKey || !$apiSecret) return false;

    $timestamp = time();
    $sigStr    = "public_id={$publicId}&timestamp={$timestamp}" . $apiSecret;
    $signature = sha1($sigStr);

    $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloudName}/image/destroy");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            'public_id' => $publicId,
            'api_key'   => $apiKey,
            'timestamp' => $timestamp,
            'signature' => $signature,
        ],
        CURLOPT_TIMEOUT        => 15,
    ]);
    $resp = curl_exec($ch);
    $data = json_decode($resp, true);
    return isset($data['result']) && $data['result'] === 'ok';
}
