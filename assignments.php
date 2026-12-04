<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Assignments | GreenCity';
$scope = scope_wards($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        run_flow($pdo, fn() => create_assignment($pdo, $_POST['assignment_date'] ?? '', (int)($_POST['collector_id'] ?? 0), (int)($_POST['vehicle_id'] ?? 0), (int)($_POST['route_id'] ?? 0)));
    } elseif ($action === 'cancel') {
        run_flow($pdo, fn() => cancel_assignment($pdo, (int)($_POST['assignment_id'] ?? 0)));
    } elseif ($action === 'replace') {
        run_flow($pdo, fn() => replace_vehicle($pdo, (int)($_POST['assignment_id'] ?? 0), (int)($_POST['vehicle_id'] ?? 0), trim($_POST['problem'] ?? '')));
    }
    go('assignments.php?date=' . urlencode($_POST['back_date'] ?? date('Y-m-d')));
}

$date = $_GET['date'] ?? date('Y-m-d');
if (!DateTime::createFromFormat('Y-m-d', $date)) { $date = date('Y-m-d'); }

$routes = $pdo->query('SELECT r.route_id, r.route_code, r.route_name, r.ward_id,
                              (SELECT COUNT(*) FROM households h WHERE h.route_id = r.route_id AND h.status = \'Active\') AS hh
                       FROM routes r WHERE r.is_active = 1' . scope_sql($scope, 'r.ward_id') . ' ORDER BY r.ward_id, r.route_code')->fetchAll();
$colSql = "SELECT c.collector_id, c.full_name, c.ward_id FROM collectors c WHERE c.employment_status = 'Active'";
if ($scope !== null) {
    $colSql .= ' AND (c.supervisor_id = ' . user_id() . ($scope ? ' OR c.ward_id IN (' . implode(',', $scope) . ')' : '') . ')';
}
$collectors = $pdo->query($colSql . ' ORDER BY c.full_name')->fetchAll();
$vehicles = $pdo->query("SELECT v.vehicle_id, v.registration_no, v.max_capacity_kg, v.ward_id, c.full_name AS driver
                         FROM vehicles v LEFT JOIN collectors c ON c.collector_id = v.assigned_collector_id
                         WHERE v.vehicle_type = 'Small' AND v.current_status = 'Available' ORDER BY v.registration_no")->fetchAll();

$st = $pdo->prepare("SELECT a.*, r.route_code, r.route_name, r.ward_id, c.full_name AS collector, v.registration_no, v.current_status AS vstatus,
                            (SELECT COUNT(*) FROM collection_records cr WHERE cr.assignment_id = a.assignment_id) AS marked,
                            (SELECT COUNT(*) FROM households h WHERE h.route_id = a.route_id AND h.status = 'Active') AS total_hh
                     FROM assignments a JOIN routes r ON r.route_id = a.route_id JOIN collectors c ON c.collector_id = a.collector_id
                     JOIN vehicles v ON v.vehicle_id = a.vehicle_id
                     WHERE a.assignment_date = ?" . scope_sql($scope, 'r.ward_id') . " ORDER BY FIELD(a.status,'In Progress','Assigned','Completed','Verified','Cancelled'), r.route_code");
$st->execute([$date]);
$rows = $st->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · ASSIGNMENTS</div>
    <h1>Daily <em>assignments</em></h1>
    <p class="muted">Assign a collector, a <strong>small</strong> collection vehicle and a route for a date. Vehicles under maintenance, already assigned or on a trip are not offered. Large vehicles are assigned on the <a class="text-link" href="transport.php">SCP → Transfer → Landfill</a> page.</p>
    <?php if ($scope !== null && !$scope): ?><div class="notice error">No wards are assigned to you yet. Ask the administrator to assign your wards.</div><?php endif; ?>

    <div class="form-card add-bin">
      <h2>New assignment</h2>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="create"><input type="hidden" name="back_date" value="<?= h($date) ?>">
        <div class="form-grid">
          <label>Date *<input type="date" name="assignment_date" required min="<?= date('Y-m-d') ?>" value="<?= h(max($date, date('Y-m-d'))) ?>"></label>
          <label>Route *<select name="route_id" required><option value="">Select route</option>
            <?php foreach ($routes as $r): ?><option value="<?= (int)$r['route_id'] ?>"><?= h(ward_label($r['ward_id']) . ' · ' . $r['route_code'] . ' – ' . $r['route_name'] . ' (' . $r['hh'] . ' households)') ?></option><?php endforeach; ?></select></label>
          <label>Collector *<select name="collector_id" required><option value="">Select collector</option>
            <?php foreach ($collectors as $c): ?><option value="<?= (int)$c['collector_id'] ?>"><?= h(display_id('Collector', (int)$c['collector_id']) . ' · ' . $c['full_name'] . ($c['ward_id'] ? ' (' . ward_label($c['ward_id']) . ')' : '')) ?></option><?php endforeach; ?></select></label>
          <label>Small vehicle (available) *<select name="vehicle_id" required><option value="">Select vehicle</option>
            <?php foreach ($vehicles as $v): ?><option value="<?= (int)$v['vehicle_id'] ?>"><?= h($v['registration_no'] . ' · ' . kg($v['max_capacity_kg']) . ($v['driver'] ? ' · driver ' . $v['driver'] : '')) ?></option><?php endforeach; ?></select></label>
        </div>
        <button class="btn btn-green">Create assignment →</button>
      </form>
    </div>

    <form class="filter-bar" method="get">
      <input type="date" name="date" value="<?= h($date) ?>"><button class="btn btn-green">Show date</button>
      <a class="btn btn-outline-green" href="assignments.php">Today</a>
    </form>

    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Assignment</th><th>Route</th><th>Collector</th><th>Vehicle</th><th>Progress</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $a): ?>
          <tr>
            <td><strong><?= h(asg_code($a['assignment_id'])) ?></strong><small class="block muted">by <?= h(account_name($pdo, $a['assigned_role'], $a['assigned_by'])) ?></small></td>
            <td><?= h($a['route_code']) ?><small class="block muted"><?= h(ward_label($a['ward_id']) . ' · ' . $a['route_name']) ?></small></td>
            <td><?= h($a['collector']) ?></td>
            <td><?= h($a['registration_no']) ?><small class="block muted"><?= h($a['vstatus']) ?></small></td>
            <td><?= (int)$a['marked'] ?> / <?= (int)$a['total_hh'] ?> households
                <small class="block muted"><?= $a['started_at'] ? 'Started ' . h(fmt_date($a['started_at'], 'H:i')) : '' ?><?= $a['completed_at'] ? ' · done ' . h(fmt_date($a['completed_at'], 'H:i')) : '' ?></small></td>
            <td><span class="status-pill <?= h(css_class($a['status'])) ?>"><?= h($a['status']) ?></span></td>
            <td>
              <?php if ($a['status'] === 'Assigned'): ?>
                <form method="post" class="stack-actions"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="assignment_id" value="<?= (int)$a['assignment_id'] ?>"><input type="hidden" name="back_date" value="<?= h($date) ?>">
                  <button class="btn btn-danger btn-xs" onclick="return confirm('Cancel this assignment?')">Cancel</button></form>
              <?php endif; ?>
              <?php if (in_array($a['status'], ['Assigned', 'In Progress'], true)): ?>
                <details class="edit-details"><summary>Breakdown – replace vehicle</summary>
                  <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="replace"><input type="hidden" name="assignment_id" value="<?= (int)$a['assignment_id'] ?>"><input type="hidden" name="back_date" value="<?= h($date) ?>">
                    <label>Problem<input name="problem" required maxlength="255"></label>
                    <label>Replacement small vehicle<select name="vehicle_id" required><option value="">Select</option><?php foreach ($vehicles as $v): ?><option value="<?= (int)$v['vehicle_id'] ?>"><?= h($v['registration_no'] . ' · ' . kg($v['max_capacity_kg'])) ?></option><?php endforeach; ?></select></label>
                    <button class="btn btn-outline-green btn-xs">Replace vehicle</button></form>
                </details>
              <?php endif; ?>
              <?php if ($a['status'] === 'Completed'): ?><a class="btn btn-green btn-xs" href="trips.php?status=Completed">Verify trip</a><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="empty-state">No assignments on <?= h(fmt_date($date)) ?>.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
