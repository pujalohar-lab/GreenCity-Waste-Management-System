<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$pageTitle = 'My profile | GreenCity';
$role = user_role();
$t = ACCOUNT_TABLES[$role];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $q = $pdo->prepare("SELECT password_hash FROM {$t['table']} WHERE {$t['id']} = ?");
    $q->execute([user_id()]);
    $new = $_POST['new_password'] ?? '';
    if (!password_verify($_POST['current_password'] ?? '', (string)$q->fetchColumn())) {
        flash('Your current password is not correct.', 'error');
    } elseif (strlen($new) < 8 || $new !== ($_POST['confirm_password'] ?? '')) {
        flash('The new password must have at least 8 characters and both entries must match.', 'error');
    } else {
        $pdo->prepare("UPDATE {$t['table']} SET password_hash = ? WHERE {$t['id']} = ?")->execute([password_hash($new, PASSWORD_DEFAULT), user_id()]);
        log_activity($pdo, 'Password changed', display_id($role, user_id()));
        flash('Your password has been changed.');
    }
    go('profile.php');
}

$st = $pdo->prepare("SELECT * FROM {$t['table']} WHERE {$t['id']} = ?");
$st->execute([user_id()]);
$me = $st->fetch();
if (!$me) { go('logout.php'); }

$extra = [];
if ($role === 'Admin') {
    $extra = ['Role' => $me['admin_role'], 'Address' => $me['address'] ?: '—', 'Date of birth' => fmt_date($me['date_of_birth']), 'Account status' => $me['is_active'] ? 'Active' : 'Disabled'];
} elseif ($role === 'Supervisor') {
    $w = $pdo->prepare('SELECT ward_id FROM supervisor_wards WHERE supervisor_id = ? ORDER BY ward_id');
    $w->execute([user_id()]);
    $extra = ['Employee ID' => $me['employee_id'], 'Assigned wards' => implode(', ', array_map('ward_label', $w->fetchAll(PDO::FETCH_COLUMN))) ?: '—',
              'Assigned collection area' => $me['assigned_area'] ?: '—', 'Employment status' => $me['employment_status']];
} elseif ($role === 'Collector') {
    $x = $pdo->prepare('SELECT s.full_name AS sup, v.registration_no FROM collectors c LEFT JOIN supervisors s ON s.supervisor_id = c.supervisor_id LEFT JOIN vehicles v ON v.assigned_collector_id = c.collector_id WHERE c.collector_id = ?');
    $x->execute([user_id()]);
    $x = $x->fetch();
    $extra = ['Employee ID' => $me['employee_id'], 'Assigned ward' => $me['ward_id'] ? ward_label($me['ward_id']) : '—', 'Assigned supervisor' => $x['sup'] ?: '—',
              'Assigned vehicle' => $x['registration_no'] ?: '—', 'Employment status' => $me['employment_status']];
} else {
    $extra = ['Residential address' => $me['address'] ?: '—', 'Ward' => $me['ward_id'] ? ward_label($me['ward_id']) : '—', 'Household ID' => hh_code($me['household_id']),
              'Account status' => $me['is_active'] ? 'Active' : 'Disabled'];
}
require __DIR__ . '/includes/header.php';
?>
<section class="section">
  <div class="form-card profile-card">
    <div class="profile-top">
      <span class="avatar big"><?= h(strtoupper(substr($me['full_name'], 0, 1))) ?></span>
      <div>
        <div class="eyebrow">ACCOUNT PROFILE</div>
        <h1><?= h($me['full_name']) ?></h1>
        <span class="role-tag role-<?= h(strtolower($role)) ?> big-tag"><?= h($role) ?></span>
      </div>
    </div>
    <dl class="profile-list">
      <dt><?= h($role) ?> ID</dt><dd><?= h(display_id($role, user_id())) ?></dd>
      <dt>Email</dt><dd><?= h($me['email']) ?></dd>
      <dt>Phone</dt><dd><?= h($me['phone'] ?: '—') ?></dd>
      <?php foreach ($extra as $k => $v): ?><dt><?= h($k) ?></dt><dd><?= h($v) ?></dd><?php endforeach; ?>
      <dt>Account created</dt><dd><?= h(fmt_date($me['created_at'])) ?></dd>
    </dl>
    <details class="edit-details"><summary>Change password</summary>
      <form method="post" class="edit-form"><?= csrf_field() ?>
        <label>Current password<input type="password" name="current_password" required></label>
        <label>New password (min 8)<input type="password" name="new_password" minlength="8" required></label>
        <label>Confirm new password<input type="password" name="confirm_password" minlength="8" required></label>
        <button class="btn btn-green btn-xs">Change password</button></form>
    </details>
    <div class="quick-actions"><a class="btn btn-green" href="dashboard.php">Go to dashboard →</a><a href="notifications.php">Notifications</a></div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
