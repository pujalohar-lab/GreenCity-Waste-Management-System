<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Routes & schedules | GreenCity';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $a = $_POST['action'] ?? '';
    try {
        if ($a === 'save_route') {
            $rid = (int)($_POST['route_id'] ?? 0);
            $code = strtoupper(trim($_POST['route_code'] ?? ''));
            $name = trim($_POST['route_name'] ?? '');
            $ward = valid_ward($_POST['ward_id'] ?? 0);
            $scp = (int)($_POST['scp_id'] ?? 0);
            if (!preg_match('/^[A-Z0-9\-]{2,30}$/', $code) || $name === '' || $ward === 0 || $scp <= 0) { throw new RuntimeException('Enter a route code, name, ward and SCP.'); }
            $s = $pdo->prepare('SELECT ward_id FROM scps WHERE scp_id = ?');
            $s->execute([$scp]);
            if (!$s->fetch()) { throw new RuntimeException('SCP not found.'); }
            $active = isset($_POST['is_active']) ? 1 : 0;
            if ($rid) {
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE routes SET route_code = ?, route_name = ?, ward_id = ?, scp_id = ?, description = ?, is_active = ? WHERE route_id = ?')
                    ->execute([$code, $name, $ward, $scp, trim($_POST['description'] ?? '') ?: null, $active, $rid]);
                // keep households consistent: their SCP follows the route; households of another ward are detached
                $pdo->prepare('UPDATE households SET scp_id = ? WHERE route_id = ? AND ward_id = ?')->execute([$scp, $rid, $ward]);
                $pdo->prepare('UPDATE households SET route_id = NULL, scp_id = NULL WHERE route_id = ? AND ward_id <> ?')->execute([$rid, $ward]);
                $pdo->commit();
                log_activity($pdo, 'Route updated', $code);
                flash("Route {$code} saved.");
            } else {
                $pdo->prepare('INSERT INTO routes (route_code, route_name, ward_id, scp_id, description, is_active) VALUES (?, ?, ?, ?, ?, 1)')
                    ->execute([$code, $name, $ward, $scp, trim($_POST['description'] ?? '') ?: null]);
                log_activity($pdo, 'Route created', $code);
                flash("Route {$code} created. Now add its collection schedule.");
            }
        } elseif ($a === 'add_schedule') {
            $rid = (int)($_POST['route_id'] ?? 0);
            $day = $_POST['day_of_week'] ?? '';
            $st = $_POST['start_time'] ?? ''; $en = $_POST['end_time'] ?? '';
            $wt = $_POST['waste_type'] ?? 'Mixed';
            if (!in_array($day, WEEK_DAYS, true) || !preg_match('/^\d{2}:\d{2}$/', $st) || !preg_match('/^\d{2}:\d{2}$/', $en) || $en <= $st || !in_array($wt, WASTE_TYPES, true)) {
                throw new RuntimeException('Choose a day and a valid time window (end after start).');
            }
            $pdo->prepare('INSERT INTO schedules (route_id, day_of_week, start_time, end_time, waste_type, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$rid, $day, $st, $en, $wt, user_id()]);
            log_activity($pdo, 'Schedule added', "route #{$rid} {$day} {$st}-{$en}");
            flash('Schedule added.');
        } elseif ($a === 'delete_schedule') {
            $pdo->prepare('DELETE FROM schedules WHERE schedule_id = ?')->execute([(int)($_POST['schedule_id'] ?? 0)]);
            log_activity($pdo, 'Schedule removed', '#' . (int)($_POST['schedule_id'] ?? 0));
            flash('Schedule removed.');
        }
    } catch (RuntimeException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash($e->getMessage(), 'error');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash($e->getCode() === '23000' ? 'That route code or schedule already exists.' : 'Database error: ' . $e->getMessage(), 'error');
    }
    go('admin_routes.php');
}

$scps = $pdo->query('SELECT scp_id, scp_name, ward_id FROM scps ORDER BY ward_id, scp_name')->fetchAll();
$scpOpts = []; foreach ($scps as $s) { $scpOpts[$s['scp_id']] = ward_label($s['ward_id']) . ' · ' . $s['scp_name']; }
$routes = $pdo->query("SELECT r.*, w.ward_name, s.scp_name,
                              (SELECT COUNT(*) FROM households h WHERE h.route_id = r.route_id) AS hh
                       FROM routes r JOIN wards w ON w.ward_id = r.ward_id JOIN scps s ON s.scp_id = r.scp_id ORDER BY r.ward_id, r.route_code")->fetchAll();
$sched = [];
foreach ($pdo->query("SELECT * FROM schedules ORDER BY FIELD(day_of_week,'Saturday','Sunday','Monday','Tuesday','Wednesday','Thursday','Friday'), start_time") as $s) { $sched[$s['route_id']][] = $s; }
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · LOCATIONS</div>
    <h1>Collection routes &amp; <em>schedules</em></h1>
    <p class="muted">Each route belongs to one ward and unloads at one SCP. Households on the route automatically use that SCP.</p>
    <?php if (!$scps): ?><div class="notice error">Register an SCP first (Locations → SCP / Transfer / Landfill).</div><?php endif; ?>
    <div class="form-card add-bin">
      <h2>Add a route</h2>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_route">
        <div class="form-grid three-col">
          <label>Route code *<input name="route_code" required maxlength="30" placeholder="e.g. R-03-A" style="text-transform:uppercase"></label>
          <label class="span2">Route name *<input name="route_name" required maxlength="120" placeholder="e.g. Panchlaish R/A – Road 1 to 5"></label>
          <label>Ward *<select name="ward_id" required><option value="">Select ward</option><?= ward_options($pdo) ?></select></label>
          <label>Unloads at SCP *<select name="scp_id" required><option value="">Select SCP</option><?= options($scpOpts, null, true) ?></select></label>
          <label>Description<input name="description" maxlength="255"></label>
        </div>
        <button class="btn btn-green">Create route →</button>
      </form>
    </div>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Route</th><th>Ward / SCP</th><th>Households</th><th>Schedule</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($routes as $r): ?>
          <tr>
            <td><strong><?= h($r['route_code']) ?></strong><small class="block muted"><?= h($r['route_name']) ?></small></td>
            <td><?= h(ward_label($r['ward_id']) . ' – ' . $r['ward_name']) ?><small class="block muted"><?= h($r['scp_name']) ?></small></td>
            <td><?= (int)$r['hh'] ?></td>
            <td>
              <?php foreach ($sched[$r['route_id']] ?? [] as $s): ?>
                <form method="post" class="inline-form" style="margin-bottom:4px"><?= csrf_field() ?><input type="hidden" name="action" value="delete_schedule"><input type="hidden" name="schedule_id" value="<?= (int)$s['schedule_id'] ?>">
                  <small><strong><?= h($s['day_of_week']) ?></strong> <?= h(substr($s['start_time'], 0, 5) . '–' . substr($s['end_time'], 0, 5)) ?> · <?= h($s['waste_type']) ?></small>
                  <button class="btn btn-danger btn-xs" title="Remove">×</button></form>
              <?php endforeach; ?>
              <details class="edit-details"><summary>+ Add day</summary>
                <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="add_schedule"><input type="hidden" name="route_id" value="<?= (int)$r['route_id'] ?>">
                  <label>Day<select name="day_of_week"><?= options(WEEK_DAYS) ?></select></label>
                  <label>Start<input type="time" name="start_time" required value="07:00"></label>
                  <label>End<input type="time" name="end_time" required value="10:00"></label>
                  <label>Waste type<select name="waste_type"><?= options(WASTE_TYPES) ?></select></label>
                  <button class="btn btn-outline-green btn-xs">Add</button></form></details>
            </td>
            <td><span class="status-pill <?= $r['is_active'] ? 'active' : 'inactive' ?>"><?= $r['is_active'] ? 'Active' : 'Inactive' ?></span></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="save_route"><input type="hidden" name="route_id" value="<?= (int)$r['route_id'] ?>">
                <label>Code<input name="route_code" required value="<?= h($r['route_code']) ?>"></label>
                <label>Name<input name="route_name" required value="<?= h($r['route_name']) ?>"></label>
                <label>Ward<select name="ward_id"><?= ward_options($pdo, (int)$r['ward_id']) ?></select></label>
                <label>SCP<select name="scp_id"><?= options($scpOpts, $r['scp_id'], true) ?></select></label>
                <label>Description<input name="description" value="<?= h($r['description']) ?>"></label>
                <label class="check"><input type="checkbox" name="is_active" value="1" <?= $r['is_active'] ? 'checked' : '' ?>> Active</label>
                <button class="btn btn-outline-green btn-xs">Save</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$routes): ?><tr><td colspan="6" class="empty-state">No routes yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
