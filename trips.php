<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Trips & verification | GreenCity';
$scope = scope_wards($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    run_flow($pdo, fn() => verify_trip($pdo, (int)($_POST['trip_id'] ?? 0)));
    go('trips.php?' . http_build_query(['status' => $_POST['f_status'] ?? '', 'type' => $_POST['f_type'] ?? '']));
}

$fStatus = $_GET['status'] ?? '';
$fType   = $_GET['type'] ?? '';
$fDate   = $_GET['date'] ?? '';
$sql = "SELECT t.*, v.registration_no, v.vehicle_type, r.ward_id, GROUP_CONCAT(b.batch_code ORDER BY b.batch_id SEPARATOR ', ') AS batches
        FROM vehicle_trips t JOIN vehicles v ON v.vehicle_id = t.vehicle_id
        LEFT JOIN routes r ON r.route_id = t.origin_route_id
        LEFT JOIN trip_batches tb ON tb.trip_id = t.trip_id LEFT JOIN waste_batches b ON b.batch_id = tb.batch_id
        WHERE 1=1";
$args = [];
if ($scope !== null) { $sql .= ' AND (t.origin_route_id IS NULL' . ($scope ? ' OR r.ward_id IN (' . implode(',', $scope) . ')' : '') . ')'; }
if (in_array($fStatus, ['On Trip', 'Completed', 'Verified'], true)) { $sql .= ' AND t.status = ?'; $args[] = $fStatus; }
if (in_array($fType, ['Household to SCP', 'SCP to Transfer Station', 'Transfer Station to Landfill'], true)) { $sql .= ' AND t.trip_type = ?'; $args[] = $fType; }
if ($fDate && DateTime::createFromFormat('Y-m-d', $fDate)) { $sql .= ' AND DATE(t.started_at) = ?'; $args[] = $fDate; }
$sql .= " GROUP BY t.trip_id ORDER BY FIELD(t.status, 'Completed', 'On Trip', 'Verified'), t.started_at DESC LIMIT 200";
$q = $pdo->prepare($sql);
$q->execute($args);
$rows = $q->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · TRIPS</div>
    <h1>Vehicle trips &amp; <em>verification</em></h1>
    <p class="muted">Every trip has an origin, destination, start and completion time. Completed trips must be verified by a supervisor. Trips that are still on the road cannot be verified.</p>
    <form class="filter-bar" method="get">
      <select name="status"><option value="">All statuses</option><?= options(['On Trip', 'Completed', 'Verified'], $fStatus) ?></select>
      <select name="type"><option value="">All trip types</option><?= options(['Household to SCP', 'SCP to Transfer Station', 'Transfer Station to Landfill'], $fType) ?></select>
      <input type="date" name="date" value="<?= h($fDate) ?>">
      <button class="btn btn-green">Filter</button><a class="btn btn-outline-green" href="trips.php">Reset</a>
    </form>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Trip</th><th>Vehicle</th><th>Origin → destination</th><th>Start / completion</th><th>Load</th><th>Waste batches</th><th>Responsible</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $t): ?>
          <tr>
            <td><strong><?= h(trip_code($t['trip_id'])) ?></strong><small class="block muted"><?= h($t['trip_type']) ?></small></td>
            <td><?= h($t['registration_no']) ?><small class="block muted"><?= h($t['vehicle_type']) ?> · <?= h($t['driver_name'] ?: '—') ?></small></td>
            <td><?= h($t['origin_label']) ?><small class="block">→ <?= h($t['destination_label']) ?></small></td>
            <td><?= h(fmt_date($t['started_at'], 'd M Y, H:i')) ?><small class="block muted"><?= $t['completed_at'] ? h(fmt_date($t['completed_at'], 'd M Y, H:i')) : 'not completed' ?></small></td>
            <td><?= h(kg($t['load_kg'])) ?></td>
            <td><small><?= h($t['batches'] ?: '—') ?></small></td>
            <td><small class="block">Started: <?= h(account_name($pdo, $t['started_role'], $t['started_by'])) ?></small>
                <?php if ($t['completed_by']): ?><small class="block">Completed: <?= h(account_name($pdo, $t['completed_role'], $t['completed_by'])) ?></small><?php endif; ?>
                <?php if ($t['verified_by']): ?><small class="block">Verified: <?= h(account_name($pdo, $t['verified_role'], $t['verified_by'])) ?></small><?php endif; ?></td>
            <td><span class="status-pill <?= h(css_class($t['status'])) ?>"><?= h($t['status']) ?></span>
              <?php if ($t['status'] === 'Completed'): ?>
                <form method="post" class="stack-actions"><?= csrf_field() ?><input type="hidden" name="trip_id" value="<?= (int)$t['trip_id'] ?>"><input type="hidden" name="f_status" value="<?= h($fStatus) ?>"><input type="hidden" name="f_type" value="<?= h($fType) ?>">
                  <button class="btn btn-green btn-xs">Verify &amp; close</button></form>
              <?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">No trips found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
