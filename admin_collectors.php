<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Collectors | GreenCity';
$adminId = user_id();
$appId = (int)($_GET['application_id'] ?? $_POST['application_id'] ?? 0);
$in = ['full_name' => '', 'employee_id' => '', 'email' => '', 'phone' => '', 'ward_id' => '', 'supervisor_id' => '', 'vehicle_id' => '', 'employment_status' => 'Active'];
if ($appId) {
    $a = $pdo->prepare("SELECT * FROM staff_applications WHERE application_id = ? AND application_status = 'Pending' AND position = 'Collector'");
    $a->execute([$appId]);
    if ($app = $a->fetch()) { $in = array_merge($in, ['full_name' => $app['full_name'], 'email' => $app['email'], 'phone' => $app['phone']]); } else { $appId = 0; }
}

/* A collector's assigned vehicle must be a SMALL vehicle not driven by someone else */
function set_vehicle(PDO $pdo, int $collectorId, int $vehicleId): void
{
    $pdo->prepare('UPDATE vehicles SET assigned_collector_id = NULL WHERE assigned_collector_id = ?')->execute([$collectorId]);
    if ($vehicleId <= 0) { return; }
    $q = $pdo->prepare('SELECT vehicle_type, assigned_collector_id FROM vehicles WHERE vehicle_id = ?');
    $q->execute([$vehicleId]);
    $v = $q->fetch();
    if (!$v) { throw new RuntimeException('Vehicle not found.'); }
    if ($v['vehicle_type'] !== 'Small') { throw new RuntimeException('Collectors can only be given a small collection vehicle.'); }
    if ($v['assigned_collector_id'] && (int)$v['assigned_collector_id'] !== $collectorId) { throw new RuntimeException('That vehicle is already assigned to another collector.'); }
    $pdo->prepare('UPDATE vehicles SET assigned_collector_id = ? WHERE vehicle_id = ?')->execute([$collectorId, $vehicleId]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        foreach ($in as $k => $_) { $in[$k] = trim($_POST[$k] ?? ''); }
        $in['email'] = strtolower($in['email']);
        $in['employee_id'] = strtoupper($in['employee_id']);
        $pass = $_POST['password'] ?? '';
        $ward = valid_ward($in['ward_id']);
        if ($in['full_name'] === '' || !filter_var($in['email'], FILTER_VALIDATE_EMAIL) || !preg_match('/^01[3-9][0-9]{8}$/', $in['phone'])) {
            flash('Enter the full name, a valid email and an 11-digit mobile number.', 'error');
        } elseif (!preg_match('/^[A-Z0-9\-]{3,30}$/', $in['employee_id'])) {
            flash('Employee ID must be 3–30 letters, numbers or hyphens.', 'error');
        } elseif ($ward === 0 || (int)$in['supervisor_id'] <= 0 || !in_array($in['employment_status'], EMPLOYMENT, true)) {
            flash('Choose the assigned ward, supervisor and employment status.', 'error');
        } elseif (strlen($pass) < 8) {
            flash('The starting password must contain at least 8 characters.', 'error');
        } elseif (email_taken($pdo, $in['email'])) {
            flash('This email already has an account.', 'error');
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO collectors (full_name, employee_id, phone, email, password_hash, ward_id, supervisor_id, employment_status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$in['full_name'], $in['employee_id'], $in['phone'], $in['email'], password_hash($pass, PASSWORD_DEFAULT), $ward, (int)$in['supervisor_id'], $in['employment_status'], $adminId]);
                $cid = (int)$pdo->lastInsertId();
                set_vehicle($pdo, $cid, (int)$in['vehicle_id']);
                if ($appId) {
                    $pdo->prepare("UPDATE staff_applications SET application_status = 'Hired', reviewed_by_admin = ?, reviewed_at = NOW(), collector_id = ? WHERE application_id = ? AND application_status = 'Pending'")
                        ->execute([$adminId, $cid, $appId]);
                }
                notify($pdo, 'Supervisor', (int)$in['supervisor_id'], 'New collector ' . $in['full_name'] . ' (' . display_id('Collector', $cid) . ') is now in your team.');
                log_activity($pdo, 'Collector created', display_id('Collector', $cid) . ' ' . $in['full_name']);
                $pdo->commit();
                flash('Collector created. Collector ID: ' . display_id('Collector', $cid) . ' · login: ' . $in['email']);
                go('admin_collectors.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                flash(($e instanceof PDOException && $e->getCode() === '23000') ? 'This employee ID or email already exists.' : $e->getMessage(), 'error');
            }
        }
    }
    if ($action === 'update') {
        $cid = (int)($_POST['collector_id'] ?? 0);
        $ward = valid_ward($_POST['ward_id'] ?? 0);
        $status = $_POST['employment_status'] ?? '';
        $phone = trim($_POST['phone'] ?? '');
        try {
            if ($ward === 0 || !in_array($status, EMPLOYMENT, true) || !preg_match('/^01[3-9][0-9]{8}$/', $phone)) { throw new RuntimeException('Check the phone, ward and status.'); }
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE collectors SET phone = ?, ward_id = ?, supervisor_id = ?, employment_status = ? WHERE collector_id = ?')
                ->execute([$phone, $ward, (int)($_POST['supervisor_id'] ?? 0) ?: null, $status, $cid]);
            set_vehicle($pdo, $cid, (int)($_POST['vehicle_id'] ?? 0));
            if (!empty($_POST['new_password'])) {
                if (strlen($_POST['new_password']) < 8) { throw new RuntimeException('New password must be at least 8 characters.'); }
                $pdo->prepare('UPDATE collectors SET password_hash = ? WHERE collector_id = ?')->execute([password_hash($_POST['new_password'], PASSWORD_DEFAULT), $cid]);
            }
            log_activity($pdo, 'Collector updated', display_id('Collector', $cid));
            $pdo->commit();
            flash('Collector ' . display_id('Collector', $cid) . ' updated.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            flash($e->getMessage(), 'error');
        }
        go('admin_collectors.php');
    }
}

$sups = $pdo->query("SELECT supervisor_id, full_name FROM supervisors WHERE employment_status = 'Active' ORDER BY full_name")->fetchAll();
$supOpts = []; foreach ($sups as $s) { $supOpts[$s['supervisor_id']] = display_id('Supervisor', (int)$s['supervisor_id']) . ' · ' . $s['full_name']; }
$smallVeh = $pdo->query("SELECT vehicle_id, registration_no, assigned_collector_id FROM vehicles WHERE vehicle_type = 'Small' ORDER BY registration_no")->fetchAll();
function veh_opts(array $vs, int $cid, $sel): string
{
    $o = '<option value="0">— none —</option>';
    foreach ($vs as $v) {
        if ($v['assigned_collector_id'] && (int)$v['assigned_collector_id'] !== $cid) { continue; }
        $o .= '<option value="' . (int)$v['vehicle_id'] . '"' . ((int)$sel === (int)$v['vehicle_id'] ? ' selected' : '') . '>' . h($v['registration_no']) . '</option>';
    }
    return $o;
}
$rows = $pdo->query("SELECT c.*, s.full_name AS supervisor, v.vehicle_id, v.registration_no, a.full_name AS creator,
                            (SELECT COUNT(*) FROM collection_records cr WHERE cr.collector_id = c.collector_id) AS records
                     FROM collectors c LEFT JOIN supervisors s ON s.supervisor_id = c.supervisor_id
                     LEFT JOIN vehicles v ON v.assigned_collector_id = c.collector_id LEFT JOIN admins a ON a.admin_id = c.created_by
                     ORDER BY c.collector_id DESC")->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · USERS</div>
    <h1>Collector <em>management</em></h1>
    <?php if (!$sups): ?><div class="notice error">Create a supervisor first – every collector needs an assigned supervisor.</div><?php endif; ?>
    <div class="form-card add-bin">
      <h2><?= $appId ? 'Hire applicant as collector' : 'Add a collector' ?></h2>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="application_id" value="<?= $appId ?>">
        <div class="form-grid three-col">
          <label>Full name *<input name="full_name" required maxlength="120" value="<?= h($in['full_name']) ?>"></label>
          <label>Employee ID *<input name="employee_id" required maxlength="30" value="<?= h($in['employee_id']) ?>" placeholder="e.g. COL-EMP-201" style="text-transform:uppercase"></label>
          <label>Phone *<input name="phone" required pattern="01[3-9][0-9]{8}" value="<?= h($in['phone']) ?>" placeholder="01XXXXXXXXX"></label>
          <label>Email (login) *<input type="email" name="email" required value="<?= h($in['email']) ?>"></label>
          <label>Starting password *<input type="text" name="password" required minlength="8" autocomplete="off"></label>
          <label>Employment status<select name="employment_status"><?= options(EMPLOYMENT, $in['employment_status']) ?></select></label>
          <label>Assigned ward *<select name="ward_id" required><option value="">Select ward</option><?= ward_options($pdo, (int)$in['ward_id']) ?></select></label>
          <label>Assigned supervisor *<select name="supervisor_id" required><option value="">Select supervisor</option><?= options($supOpts, $in['supervisor_id'], true) ?></select></label>
          <label>Assigned small vehicle<select name="vehicle_id"><?= veh_opts($smallVeh, 0, $in['vehicle_id']) ?></select></label>
        </div>
        <button class="btn btn-green">Create collector →</button>
      </form>
    </div>

    <h2 class="section-subtitle">All collectors (<?= count($rows) ?>)</h2>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Collector ID</th><th>Name / employee ID</th><th>Contact</th><th>Ward / supervisor</th><th>Vehicle</th><th>Records</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $c): ?>
          <tr>
            <td><strong><?= h(display_id('Collector', (int)$c['collector_id'])) ?></strong><small class="block muted">by <?= h($c['creator'] ?: '—') ?></small></td>
            <td><?= h($c['full_name']) ?><small class="block muted"><?= h($c['employee_id']) ?></small></td>
            <td><?= h($c['phone']) ?><small class="block muted"><?= h($c['email']) ?></small></td>
            <td><?= $c['ward_id'] ? h(ward_label($c['ward_id'])) : '—' ?><small class="block muted"><?= h($c['supervisor'] ?: 'No supervisor') ?></small></td>
            <td><?= h($c['registration_no'] ?: '—') ?></td>
            <td><?= (int)$c['records'] ?></td>
            <td><span class="status-pill <?= h(css_class($c['employment_status'])) ?>"><?= h($c['employment_status']) ?></span></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="collector_id" value="<?= (int)$c['collector_id'] ?>">
                <label>Phone<input name="phone" required value="<?= h($c['phone']) ?>"></label>
                <label>Ward<select name="ward_id"><?= ward_options($pdo, (int)$c['ward_id']) ?></select></label>
                <label>Supervisor<select name="supervisor_id"><option value="0">—</option><?= options($supOpts, $c['supervisor_id'], true) ?></select></label>
                <label>Vehicle<select name="vehicle_id"><?= veh_opts($smallVeh, (int)$c['collector_id'], $c['vehicle_id']) ?></select></label>
                <label>Status<select name="employment_status"><?= options(EMPLOYMENT, $c['employment_status']) ?></select></label>
                <label>New password (optional)<input name="new_password" minlength="8" autocomplete="off"></label>
                <button class="btn btn-outline-green btn-xs">Save</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">No collectors yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
