<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'SCP, transfer station & landfill operations | GreenCity';
$scope = scope_wards($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $a = $_POST['action'] ?? '';
    $batches = (array)($_POST['batch_ids'] ?? []);
    if ($a === 'scp_trip') {
        run_flow($pdo, fn() => start_scp_to_station($pdo, (int)$_POST['vehicle_id'], (int)$_POST['scp_id'], (int)$_POST['station_id'], $batches, trim($_POST['driver_name'] ?? '')));
    } elseif ($a === 'arrive_station') {
        run_flow($pdo, fn() => complete_at_station($pdo, (int)$_POST['trip_id']));
    } elseif ($a === 'landfill_trip') {
        run_flow($pdo, fn() => start_station_to_landfill($pdo, (int)$_POST['vehicle_id'], (int)$_POST['station_id'], (int)$_POST['landfill_id'], $batches, trim($_POST['driver_name'] ?? '')));
    } elseif ($a === 'arrive_landfill') {
        run_flow($pdo, fn() => complete_at_landfill($pdo, (int)$_POST['trip_id']));
    } elseif ($a === 'dispose') {
        run_flow($pdo, fn() => mark_disposed($pdo, (int)$_POST['disposal_id']));
    }
    go('transport.php');
}

$scps = $pdo->query('SELECT s.*, w.ward_name FROM scps s JOIN wards w ON w.ward_id = s.ward_id WHERE 1=1' . scope_sql($scope, 's.ward_id') . ' ORDER BY s.ward_id, s.scp_name')->fetchAll();
$stations = $pdo->query('SELECT * FROM transfer_stations ORDER BY station_name')->fetchAll();
$landfills = $pdo->query('SELECT * FROM landfills ORDER BY landfill_name')->fetchAll();
$large = $pdo->query("SELECT vehicle_id, registration_no, max_capacity_kg, driver_name FROM vehicles WHERE vehicle_type = 'Large' AND current_status = 'Available' ORDER BY registration_no")->fetchAll();

$batchesAt = function (string $stage, string $col, int $id) use ($pdo): array {
    $q = $pdo->prepare("SELECT b.*, r.route_code FROM waste_batches b JOIN routes r ON r.route_id = b.route_id WHERE b.current_stage = ? AND b.{$col} = ? AND b.total_weight_kg > 0 ORDER BY b.batch_id");
    $q->execute([$stage, $id]);
    return $q->fetchAll();
};
$activeTrips = $pdo->query("SELECT t.*, v.registration_no FROM vehicle_trips t JOIN vehicles v ON v.vehicle_id = t.vehicle_id
                            WHERE t.status = 'On Trip' AND t.trip_type <> 'Household to SCP' ORDER BY t.started_at")->fetchAll();
$disposals = $pdo->query("SELECT d.*, b.batch_code, l.landfill_name FROM disposal_records d JOIN waste_batches b ON b.batch_id = d.batch_id
                          JOIN landfills l ON l.landfill_id = d.landfill_id ORDER BY d.status = 'Disposed', d.received_at DESC LIMIT 40")->fetchAll();

function vehicle_select(array $large): string
{
    $o = '<option value="">Large vehicle (available)</option>';
    foreach ($large as $v) { $o .= '<option value="' . (int)$v['vehicle_id'] . '">' . h($v['registration_no'] . ' · ' . kg($v['max_capacity_kg']) . ($v['driver_name'] ? ' · ' . $v['driver_name'] : '')) . '</option>'; }
    return $o;
}

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · TRANSPORTATION</div>
    <h1>SCP → Transfer station → <em>Landfill</em></h1>
    <div class="flow"><span class="done">Household</span><i>→</i><span class="done">Small vehicle</span><i>→</i><span>SCP</span><i>→</i><span>Large vehicle</span><i>→</i><span>Transfer station</span><i>→</i><span>Large vehicle</span><i>→</i><span>Landfill</span><i>→</i><span>Final disposal</span></div>
    <p class="muted">Only <strong>large</strong> vehicles can be used here. Waste batches can only be picked from the stage they are in, so no stage can be skipped. A vehicle cannot carry more than its registered capacity.</p>
    <?php if (!$large): ?><div class="notice">No large vehicle is available right now (all are assigned, on a trip or under maintenance).</div><?php endif; ?>

    <h2 class="section-subtitle">1 · Secondary Collection Points</h2>
    <?php foreach ($scps as $s): $bs = $batchesAt('At SCP', 'scp_id', (int)$s['scp_id']); $pct = min(100, round((float)$s['current_load_kg'] * 100 / max(1, (float)$s['capacity_kg']))); ?>
      <div class="panel" style="margin-bottom:16px">
        <h3><?= h($s['scp_name']) ?> <span class="status-pill <?= h(css_class($s['status'])) ?>"><?= h($s['status']) ?></span></h3>
        <p class="muted small"><?= h(ward_label($s['ward_id']) . ' – ' . $s['ward_name'] . ' · ' . $s['location']) ?> · load <?= h(kg($s['current_load_kg'])) ?> / <?= h(kg($s['capacity_kg'])) ?></p>
        <div class="progress"><span style="width:<?= $pct ?>%"></span></div>
        <?php if ($bs): ?>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="scp_trip"><input type="hidden" name="scp_id" value="<?= (int)$s['scp_id'] ?>">
          <table class="data-table"><thead><tr><th></th><th>Waste Batch ID</th><th>Route</th><th>Weight</th><th>Arrived</th></tr></thead><tbody>
            <?php foreach ($bs as $b): ?><tr><td><input type="checkbox" name="batch_ids[]" value="<?= (int)$b['batch_id'] ?>" checked></td><td><strong><?= h($b['batch_code']) ?></strong></td><td><?= h($b['route_code']) ?></td><td><?= h(kg($b['total_weight_kg'])) ?></td><td><?= h(fmt_date($b['created_at'], 'd M, H:i')) ?></td></tr><?php endforeach; ?>
          </tbody></table>
          <div class="inline-form" style="margin-top:10px">
            <select name="vehicle_id" required><?= vehicle_select($large) ?></select>
            <select name="station_id" required><option value="">Transfer station</option><?php foreach ($stations as $t): if ($t['status'] === 'Closed') continue; ?><option value="<?= (int)$t['station_id'] ?>"><?= h($t['station_name']) ?></option><?php endforeach; ?></select>
            <input name="driver_name" maxlength="120" placeholder="Driver name (optional)">
            <button class="btn btn-green btn-xs">Dispatch large vehicle →</button>
          </div>
        </form>
        <?php else: ?><p class="muted small">No waste waiting at this SCP.</p><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if (!$scps): ?><p class="empty-state">No SCP in your wards. The administrator registers SCPs under Locations.</p><?php endif; ?>

    <h2 class="section-subtitle">2 · Large vehicles on the road</h2>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Trip</th><th>Vehicle</th><th>Origin → destination</th><th>Load</th><th>Started</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($activeTrips as $t): ?>
          <tr><td><strong><?= h(trip_code($t['trip_id'])) ?></strong><small class="block muted"><?= h($t['trip_type']) ?></small></td><td><?= h($t['registration_no']) ?><small class="block muted"><?= h($t['driver_name'] ?: '') ?></small></td>
            <td><?= h($t['origin_label']) ?><small class="block">→ <?= h($t['destination_label']) ?></small></td><td><?= h(kg($t['load_kg'])) ?></td><td><?= h(fmt_date($t['started_at'], 'd M, H:i')) ?></td>
            <td><form method="post"><?= csrf_field() ?><input type="hidden" name="trip_id" value="<?= (int)$t['trip_id'] ?>">
              <input type="hidden" name="action" value="<?= $t['trip_type'] === 'SCP to Transfer Station' ? 'arrive_station' : 'arrive_landfill' ?>">
              <button class="btn btn-green btn-xs"><?= $t['trip_type'] === 'SCP to Transfer Station' ? 'Record unloading at transfer station' : 'Record arrival at landfill' ?></button></form></td></tr>
        <?php endforeach; ?>
        <?php if (!$activeTrips): ?><tr><td colspan="6" class="empty-state">No large vehicle is on a trip.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>

    <h2 class="section-subtitle">3 · Transfer stations</h2>
    <?php foreach ($stations as $s): $bs = $batchesAt('At Transfer Station', 'station_id', (int)$s['station_id']); $pct = min(100, round((float)$s['current_load_kg'] * 100 / max(1, (float)$s['capacity_kg']))); ?>
      <div class="panel" style="margin-bottom:16px">
        <h3><?= h($s['station_name']) ?> <span class="status-pill <?= h(css_class($s['status'])) ?>"><?= h($s['status']) ?></span></h3>
        <p class="muted small"><?= h($s['location']) ?> · load <?= h(kg($s['current_load_kg'])) ?> / <?= h(kg($s['capacity_kg'])) ?></p>
        <div class="progress"><span style="width:<?= $pct ?>%"></span></div>
        <?php if ($bs): ?>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="landfill_trip"><input type="hidden" name="station_id" value="<?= (int)$s['station_id'] ?>">
          <table class="data-table"><thead><tr><th></th><th>Waste Batch ID</th><th>Route</th><th>Weight</th></tr></thead><tbody>
            <?php foreach ($bs as $b): ?><tr><td><input type="checkbox" name="batch_ids[]" value="<?= (int)$b['batch_id'] ?>" checked></td><td><strong><?= h($b['batch_code']) ?></strong></td><td><?= h($b['route_code']) ?></td><td><?= h(kg($b['total_weight_kg'])) ?></td></tr><?php endforeach; ?>
          </tbody></table>
          <div class="inline-form" style="margin-top:10px">
            <select name="vehicle_id" required><?= vehicle_select($large) ?></select>
            <select name="landfill_id" required><option value="">Landfill</option><?php foreach ($landfills as $l): if ($l['status'] === 'Closed') continue; ?><option value="<?= (int)$l['landfill_id'] ?>"><?= h($l['landfill_name']) ?></option><?php endforeach; ?></select>
            <input name="driver_name" maxlength="120" placeholder="Driver name (optional)">
            <button class="btn btn-green btn-xs">Send to landfill →</button>
          </div>
        </form>
        <?php else: ?><p class="muted small">No waste waiting at this transfer station.</p><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if (!$stations): ?><p class="empty-state">No transfer station registered yet.</p><?php endif; ?>

    <h2 class="section-subtitle">4 · Landfill &amp; final disposal records</h2>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Disposal</th><th>Waste Batch ID</th><th>Landfill</th><th>Quantity</th><th>Received</th><th>Disposal date</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($disposals as $d): ?>
          <tr><td>#<?= (int)$d['disposal_id'] ?></td><td><strong><?= h($d['batch_code']) ?></strong></td><td><?= h($d['landfill_name']) ?></td><td><?= h(kg($d['quantity_kg'])) ?></td>
            <td><?= h(fmt_date($d['received_at'], 'd M Y, H:i')) ?></td><td><?= h(fmt_date($d['disposal_date'])) ?></td>
            <td><span class="status-pill <?= h(css_class($d['status'])) ?>"><?= h($d['status']) ?></span>
              <?php if ($d['status'] === 'Received'): ?><form method="post" class="stack-actions"><?= csrf_field() ?><input type="hidden" name="action" value="dispose"><input type="hidden" name="disposal_id" value="<?= (int)$d['disposal_id'] ?>"><button class="btn btn-green btn-xs">Record final disposal</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$disposals): ?><tr><td colspan="7" class="empty-state">No waste has reached a landfill yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
