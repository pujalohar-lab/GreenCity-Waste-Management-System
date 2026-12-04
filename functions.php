<?php
/* ------------------------------------------------------------------
   Shared helper functions: sessions, login checks, CSRF, flash messages,
   activity logging, notifications and display helpers
------------------------------------------------------------------- */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
    session_start();
}
date_default_timezone_set('Asia/Dhaka');

const REPORT_STATUSES  = ['Pending', 'In Progress', 'Resolved'];
const BIN_STATUSES     = ['Normal', 'Needs Collection', 'Urgent'];
const ISSUE_TYPES      = ['Overflowing bin', 'Missed collection', 'Damaged waste bin', 'Illegal dumping', 'Bad smell / unhygienic area', 'Other'];
const TOTAL_WARDS      = 41;
const BIN_TYPES        = ['General', 'Large municipal bin', 'Wheelie bin', 'Public litter bin', 'Organic waste bin', 'Recyclable bin', 'Hazardous waste bin'];
const VEHICLE_STATUSES = ['Available', 'Assigned', 'On Trip', 'Under Maintenance', 'Out of Service'];
const FUEL_TYPES       = ['Diesel', 'Petrol', 'CNG', 'Electric'];
const EMPLOYMENT       = ['Active', 'On Leave', 'Suspended', 'Resigned'];
const FREQUENCIES      = ['Daily', 'Alternate Days', 'Twice Weekly', 'Weekly'];
const WEEK_DAYS        = ['Saturday', 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
const WASTE_TYPES      = ['Mixed', 'Organic', 'Recyclable', 'Hazardous'];
const PROBLEM_TYPES    = ['Missed collection', 'Blocked road', 'Vehicle problem', 'Overloaded vehicle', 'Safety issue', 'Other'];
const LOCATION_STATUSES = ['Operational', 'Full', 'Closed'];
const BATCH_STAGES     = ['Collecting', 'At SCP', 'To Transfer Station', 'At Transfer Station', 'To Landfill', 'At Landfill', 'Disposed'];

function h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

function logged_in(): bool      { return !empty($_SESSION['user']); }
function current_user(): array  { return $_SESSION['user'] ?? []; }
function user_role(): string    { return $_SESSION['user']['role'] ?? ''; }
function user_id(): int         { return (int)($_SESSION['user']['id'] ?? 0); }
function is_manager(): bool     { return in_array(user_role(), ['Supervisor', 'Admin'], true); }

function go(string $url): void { header('Location: ' . $url); exit; }

function require_login(): void
{
    if (!logged_in()) { flash('Please log in to continue.', 'error'); go('login.php'); }
}

function require_role(array $roles): void
{
    require_login();
    if (!in_array(user_role(), $roles, true)) {
        http_response_code(403);
        exit('Access denied. You do not have permission to open this page. <a href="dashboard.php">Back to dashboard</a>');
    }
}

/* ---------- CSRF ---------- */
function csrf_field(): string
{
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}
function verify_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419);
        exit('Your session expired. Please go back, refresh the page and try again.');
    }
}

/* ---------- Flash messages ---------- */
function flash(string $message, string $type = 'success'): void { $_SESSION['flash'] = ['message' => $message, 'type' => $type]; }
function show_flash(): void
{
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        echo '<div class="notice ' . h($f['type']) . '">' . h($f['message']) . '</div>';
        unset($_SESSION['flash']);
    }
}

/* ---------- Display IDs ---------- */
function ref_code(int $id): string   { return 'GC-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT); }   // complaint
function hh_code($id): string        { return $id ? 'HH-' . str_pad((string)(int)$id, 5, '0', STR_PAD_LEFT) : '—'; }
function veh_code($id): string       { return $id ? 'VEH-' . str_pad((string)(int)$id, 4, '0', STR_PAD_LEFT) : '—'; }
function trip_code($id): string      { return 'TRP-' . str_pad((string)(int)$id, 5, '0', STR_PAD_LEFT); }
function asg_code($id): string       { return 'ASG-' . str_pad((string)(int)$id, 5, '0', STR_PAD_LEFT); }
function id_from_code(string $code): int { return (int)ltrim(preg_replace('/\D/', '', $code), '0'); }

function css_class(string $text): string { return strtolower(str_replace([' ', '/'], '-', $text)); }
function fmt_date(?string $date, string $format = 'd M Y'): string { return $date ? date($format, strtotime($date)) : '—'; }
function kg($v): string { return number_format((float)$v, 1) . ' kg'; }

function ward_label($no): string { return 'Ward ' . (int)$no; }
function valid_ward($value): int { $n = (int)$value; return ($n >= 1 && $n <= TOTAL_WARDS) ? $n : 0; }
function clean_coord($value, float $limit): ?string
{
    $value = trim((string)$value);
    if ($value === '' || !is_numeric($value) || abs((float)$value) > $limit) { return null; }
    return $value;
}

/* ---------- Account tables (each role has its own table and id) ---------- */
const ACCOUNT_TABLES = [
    'Admin'      => ['table' => 'admins',      'id' => 'admin_id',      'prefix' => 'ADM', 'active' => 'is_active = 1'],
    'Supervisor' => ['table' => 'supervisors', 'id' => 'supervisor_id', 'prefix' => 'SUP', 'active' => "employment_status = 'Active'"],
    'Collector'  => ['table' => 'collectors',  'id' => 'collector_id',  'prefix' => 'COL', 'active' => "employment_status = 'Active'"],
    'Citizen'    => ['table' => 'citizens',    'id' => 'citizen_id',    'prefix' => 'CIT', 'active' => 'is_active = 1'],
];

function display_id(string $role, int $id): string
{
    return ACCOUNT_TABLES[$role]['prefix'] . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

function email_taken(PDO $pdo, string $email, string $exceptRole = '', int $exceptId = 0): bool
{
    foreach (ACCOUNT_TABLES as $role => $t) {
        $q = $pdo->prepare("SELECT {$t['id']} FROM {$t['table']} WHERE email = ? LIMIT 1");
        $q->execute([$email]);
        $id = $q->fetchColumn();
        if ($id && !($role === $exceptRole && (int)$id === $exceptId)) { return true; }
    }
    return false;
}

/* Name of any account (for "done by" columns) */
function account_name(PDO $pdo, ?string $role, $id): string
{
    if (!$role || !$id || !isset(ACCOUNT_TABLES[$role])) { return '—'; }
    $t = ACCOUNT_TABLES[$role];
    $q = $pdo->prepare("SELECT full_name FROM {$t['table']} WHERE {$t['id']} = ?");
    $q->execute([(int)$id]);
    $n = $q->fetchColumn();
    return $n ? $n . ' (' . display_id($role, (int)$id) . ')' : display_id($role, (int)$id);
}

/* [admin_id, supervisor_id] of the logged-in manager */
function actor_ids(): array
{
    return user_role() === 'Admin' ? [user_id(), null] : [null, user_id()];
}

/* ---------- Activity log + notifications ---------- */
function log_activity(PDO $pdo, string $action, string $details = ''): void
{
    $role = user_role() ?: 'System';
    $pdo->prepare('INSERT INTO activity_logs (user_role, user_id, action, details, created_at) VALUES (?, ?, ?, ?, NOW())')
        ->execute([$role, user_id() ?: null, mb_substr($action, 0, 80), mb_substr($details, 0, 255)]);
}

function notify(PDO $pdo, string $role, int $id, string $message): void
{
    if ($id <= 0) { return; }
    $pdo->prepare('INSERT INTO notifications (recipient_role, recipient_id, message, created_at) VALUES (?, ?, ?, NOW())')
        ->execute([$role, $id, mb_substr($message, 0, 255)]);
}

function notify_household(PDO $pdo, int $householdId, string $message): void
{
    $q = $pdo->prepare('SELECT citizen_id FROM citizens WHERE household_id = ?');
    $q->execute([$householdId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $cid) { notify($pdo, 'Citizen', (int)$cid, $message); }
}

function notify_ward_supervisors(PDO $pdo, int $wardId, string $message): void
{
    $q = $pdo->prepare('SELECT supervisor_id FROM supervisor_wards WHERE ward_id = ?');
    $q->execute([$wardId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $sid) { notify($pdo, 'Supervisor', (int)$sid, $message); }
}

function unread_count(PDO $pdo): int
{
    if (!logged_in()) { return 0; }
    $q = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE recipient_role = ? AND recipient_id = ? AND is_read = 0');
    $q->execute([user_role(), user_id()]);
    return (int)$q->fetchColumn();
}

/* ---------- Permissions (Admin -> Settings) ---------- */
function allowed(PDO $pdo, string $key): bool
{
    if (user_role() === 'Admin') { return true; }
    $q = $pdo->prepare('SELECT is_allowed FROM role_permissions WHERE permission_key = ?');
    $q->execute([$key]);
    $v = $q->fetchColumn();
    return $v === false ? true : (bool)$v;
}

/* ---------- Supervisor scope: wards the logged-in supervisor is responsible for.
   Returns null for admins (= all wards).                                        */
function scope_wards(PDO $pdo): ?array
{
    if (user_role() === 'Admin') { return null; }
    $q = $pdo->prepare('SELECT ward_id FROM supervisor_wards WHERE supervisor_id = ?');
    $q->execute([user_id()]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}

/* SQL fragment " AND col IN (..)" for the scope (empty list -> nothing visible) */
function scope_sql(?array $wards, string $col): string
{
    if ($wards === null) { return ''; }
    if (!$wards) { return ' AND 1=0'; }
    return ' AND ' . $col . ' IN (' . implode(',', array_map('intval', $wards)) . ')';
}

function age_from(string $dob): int
{
    $d = DateTime::createFromFormat('Y-m-d', $dob);
    return $d ? $d->diff(new DateTime('today'))->y : 0;
}

/* Generic <option> list helper */
function options(array $items, $selected = null, bool $assoc = false): string
{
    $out = '';
    foreach ($items as $k => $v) {
        $val = $assoc ? $k : $v;
        $out .= '<option value="' . h($val) . '"' . ((string)$selected === (string)$val ? ' selected' : '') . '>' . h($v) . '</option>';
    }
    return $out;
}

function ward_options(PDO $pdo, $selected = 0, ?array $only = null): string
{
    $out = '';
    foreach ($pdo->query('SELECT ward_id, ward_name FROM wards ORDER BY ward_id') as $w) {
        if ($only !== null && !in_array((int)$w['ward_id'], $only, true)) { continue; }
        $out .= '<option value="' . (int)$w['ward_id'] . '"' . ((int)$selected === (int)$w['ward_id'] ? ' selected' : '') . '>'
              . h(ward_label($w['ward_id']) . ' – ' . $w['ward_name']) . '</option>';
    }
    return $out;
}

/* Saves an uploaded complaint photo (JPG / PNG / WEBP, max 2 MB).
   Returns the relative path, null when no file was chosen, or throws RuntimeException. */
function save_complaint_image(string $field): ?string
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) { return null; }
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK) { throw new RuntimeException('The photo could not be uploaded.'); }
    if ($f['size'] > 2 * 1024 * 1024) { throw new RuntimeException('The photo must be smaller than 2 MB.'); }
    $info = @getimagesize($f['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
    if (!$ext) { throw new RuntimeException('Only JPG, PNG or WEBP photos are allowed.'); }
    $dir = __DIR__ . '/../uploads/complaints';
    if (!is_dir($dir)) { mkdir($dir, 0775, true); }
    $name = date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { throw new RuntimeException('The photo could not be saved.'); }
    return 'uploads/complaints/' . $name;
}
