<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Supervisors | GreenCity';
$adminId = user_id();

$appId = (int)($_GET['application_id'] ?? $_POST['application_id'] ?? 0);
$in = ['full_name' => '', 'employee_id' => '', 'email' => '', 'phone' => '', 'assigned_area' => '', 'employment_status' => 'Active'];
$inWards = [];
if ($appId) {
    $a = $pdo->prepare("SELECT * FROM staff_applications WHERE application_id = ? AND application_status = 'Pending' AND position = 'Supervisor'");
    $a->execute([$appId]);
    if ($app = $a->fetch()) { $in = array_merge($in, ['full_name' => $app['full_name'], 'email' => $app['email'], 'phone' => $app['phone']]); } else { $appId = 0; }
}

function save_wards(PDO $pdo, int $sid, array $wards): void
{
    $pdo->prepare('DELETE FROM supervisor_wards WHERE supervisor_id = ?')->execute([$sid]);
    $ins = $pdo->prepare('INSERT INTO supervisor_wards (supervisor_id, ward_id) VALUES (?, ?)');
    foreach (array_unique(array_filter(array_map('valid_ward', $wards))) as $w) { $ins->execute([$sid, $w]); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        foreach ($in as $k => $_) { $in[$k] = trim($_POST[$k] ?? ''); }
        $in['email'] = strtolower($in['email']);
        $in['employee_id'] = strtoupper($in['employee_id']);
        $inWards = (array)($_POST['wards'] ?? []);
        $pass = $_POST['password'] ?? '';
        if ($in['full_name'] === '' || !filter_var($in['email'], FILTER_VALIDATE_EMAIL) || !preg_match('/^01[3-9][0-9]{8}$/', $in['phone'])) {
            flash('Enter the full name, a valid email and an 11-digit mobile number.', 'error');
        } elseif (!preg_match('/^[A-Z0-9\-]{3,30}$/', $in['employee_id'])) {
            flash('Employee ID must be 3–30 letters, numbers or hyphens (e.g. EMP-1021).', 'error');
        } elseif (!in_array($in['employment_status'], EMPLOYMENT, true)) {
            flash('Choose an employment status.', 'error');
        } elseif (!$inWards) {
            flash('Assign at least one ward.', 'error');
        } elseif (strlen($pass) < 8) {
            flash('The starting password must contain at least 8 characters.', 'error');
        } elseif (email_taken($pdo, $in['email'])) {
            flash('This email already has an account.', 'error');
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO supervisors (full_name, employee_id, phone, email, password_hash, assigned_area, employment_status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$in['full_name'], $in['employee_id'], $in['phone'], $in['email'], password_hash($pass, PASSWORD_DEFAULT), $in['assigned_area'] ?: null, $in['employment_status'], $adminId]);
                $sid = (int)$pdo->lastInsertId();
                save_wards($pdo, $sid, $inWards);
                if ($appId) {
                    $pdo->prepare("UPDATE staff_applications SET application_status = 'Hired', reviewed_by_admin = ?, reviewed_at = NOW(), supervisor_id = ? WHERE application_id = ? AND application_status = 'Pending'")
                        ->execute([$adminId, $sid, $appId]);
                }
                log_activity($pdo, 'Supervisor created', display_id('Supervisor', $sid) . ' ' . $in['full_name']);
                $pdo->commit();
                flash('Supervisor created. Supervisor ID: ' . display_id('Supervisor', $sid) . ' · login: ' . $in['email']);
                go('admin_supervisors.php');
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                flash($e->getCode() === '23000' ? 'This employee ID or email already exists.' : 'Could not save: ' . $e->getMessage(), 'error');
            }
        }
    }
    if ($action === 'update') {
        $sid = (int)($_POST['supervisor_id'] ?? 0);
        $status = $_POST['employment_status'] ?? '';
        $phone = trim($_POST['phone'] ?? '');
        if (!in_array($status, EMPLOYMENT, true) || !preg_match('/^01[3-9][0-9]{8}$/', $phone)) {
            flash('Check the phone number and status.', 'error');
        } else {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE supervisors SET phone = ?, assigned_area = ?, employment_status = ? WHERE supervisor_id = ?')
                ->execute([$phone, trim($_POST['assigned_area'] ?? '') ?: null, $status, $sid]);
            save_wards($pdo, $sid, (array)($_POST['wards'] ?? []));
            if (!empty($_POST['new_password'])) {
                if (strlen($_POST['new_password']) < 8) { $pdo->rollBack(); flash('New password must be at least 8 characters.', 'error'); go('admin_supervisors.php'); }
                $pdo->prepare('UPDATE supervisors SET password_hash = ? WHERE supervisor_id = ?')->execute([password_hash($_POST['new_password'], PASSWORD_DEFAULT), $sid]);
            }
            log_activity($pdo, 'Supervisor updated', display_id('Supervisor', $sid));
            $pdo->commit();
            flash('Supervisor ' . display_id('Supervisor', $sid) . ' updated.');
        }
        go('admin_supervisors.php');
    }
}

$rows = $pdo->query("SELECT s.*, a.full_name AS creator,
                            (SELECT GROUP_CONCAT(sw.ward_id ORDER BY sw.ward_id) FROM supervisor_wards sw WHERE sw.supervisor_id = s.supervisor_id) AS wards,
                            (SELECT COUNT(*) FROM collectors c WHERE c.supervisor_id = s.supervisor_id) AS collectors
                     FROM supervisors s LEFT JOIN admins a ON a.admin_id = s.created_by ORDER BY s.supervisor_id DESC")->fetchAll();
$allWards = $pdo->query('SELECT ward_id, ward_name FROM wards ORDER BY ward_id')->fetchAll();
function ward_multi(array $all, array $sel): string
{
    $o = '';
    foreach ($all as $w) { $o .= '<option value="' . (int)$w['ward_id'] . '"' . (in_array((int)$w['ward_id'], $sel, true) ? ' selected' : '') . '>' . h(ward_label($w['ward_id']) . ' – ' . $w['ward_name']) . '</option>'; }
    return $o;
}
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · USERS</div>
    <h1>Supervisor <em>management</em></h1>
    <div class="form-card add-bin">
      <h2><?= $appId ? 'Hire applicant as supervisor' : 'Add a supervisor' ?></h2>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="application_id" value="<?= $appId ?>">
        <div class="form-grid three-col">
          <label>Full name *<input name="full_name" required maxlength="120" value="<?= h($in['full_name']) ?>"></label>
          <label>Employee ID *<input name="employee_id" required maxlength="30" value="<?= h($in['employee_id']) ?>" placeholder="e.g. SUP-EMP-101" style="text-transform:uppercase"></label>
          <label>Phone *<input name="phone" required pattern="01[3-9][0-9]{8}" value="<?= h($in['phone']) ?>" placeholder="01XXXXXXXXX"></label>
          <label>Email (login) *<input type="email" name="email" required value="<?= h($in['email']) ?>"></label>
          <label>Starting password *<input type="text" name="password" required minlength="8" autocomplete="off"></label>
          <label>Employment status<select name="employment_status"><?= options(EMPLOYMENT, $in['employment_status']) ?></select></label>
          <label class="span2">Assigned collection area<input name="assigned_area" maxlength="160" value="<?= h($in['assigned_area']) ?>" placeholder="e.g. North zone – Panchlaish &amp; Chandgaon"></label>
          <label>Assigned wards * (Ctrl/Cmd + click for several)<select name="wards[]" multiple size="6" required><?= ward_multi($allWards, array_map('intval', $inWards)) ?></select></label>
        </div>
        <button class="btn btn-green">Create supervisor →</button>
      </form>
    </div>

    <h2 class="section-subtitle">All supervisors (<?= count($rows) ?>)</h2>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Supervisor ID</th><th>Name / employee ID</th><th>Contact</th><th>Wards / area</th><th>Collectors</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $s): $sw = $s['wards'] ? array_map('intval', explode(',', $s['wards'])) : []; ?>
          <tr>
            <td><strong><?= h(display_id('Supervisor', (int)$s['supervisor_id'])) ?></strong><small class="block muted">by <?= h($s['creator'] ?: '—') ?></small></td>
            <td><?= h($s['full_name']) ?><small class="block muted"><?= h($s['employee_id']) ?></small></td>
            <td><?= h($s['phone']) ?><small class="block muted"><?= h($s['email']) ?></small></td>
            <td><?= $sw ? h(implode(', ', array_map('ward_label', $sw))) : '—' ?><small class="block muted"><?= h($s['assigned_area'] ?: '') ?></small></td>
            <td><?= (int)$s['collectors'] ?></td>
            <td><span class="status-pill <?= h(css_class($s['employment_status'])) ?>"><?= h($s['employment_status']) ?></span></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="supervisor_id" value="<?= (int)$s['supervisor_id'] ?>">
                <label>Phone<input name="phone" required value="<?= h($s['phone']) ?>"></label>
                <label>Area<input name="assigned_area" value="<?= h($s['assigned_area']) ?>"></label>
                <label>Status<select name="employment_status"><?= options(EMPLOYMENT, $s['employment_status']) ?></select></label>
                <label>Wards<select name="wards[]" multiple size="5"><?= ward_multi($allWards, $sw) ?></select></label>
                <label>New password (optional)<input name="new_password" minlength="8" autocomplete="off"></label>
                <button class="btn btn-outline-green btn-xs">Save</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="empty-state">No supervisors yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
