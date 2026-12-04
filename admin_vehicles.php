<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Admin']);

$pageTitle = 'Vehicles | GreenCity';

function vehicle_input(): array
{
    $d = [
        'registration_no' => strtoupper(trim($_POST['registration_no'] ?? '')), 'vehicle_type' => $_POST['vehicle_type'] ?? '',
        'vehicle_model' => trim($_POST['vehicle_model'] ?? ''), 'max_capacity_kg' => (float)($_POST['max_capacity_kg'] ?? 0),
        'fuel_type' => $_POST['fuel_type'] ?? '', 'driver_name' => trim($_POST['driver_name'] ?? ''), 'ward_id' => valid_ward($_POST['ward_id'] ?? 0) ?: null,
        'gps_device_id' => trim($_POST['gps_device_id'] ?? ''), 'last_maintenance_date' => $_POST['last_maintenance_date'] ?? '', 'next_maintenance_date' => $_POST['next_maintenance_date'] ?? '',
    ];
    if (!preg_match('/^[A-Z0-9 \-]{4,40}$/', $d['registration_no'])) { fail('Enter a valid registration number (e.g. CHATTA METRO-HA 11-2345).'); }
    if (!in_array($d['vehicle_type'], ['Small', 'Large'], true) || $d['vehicle_model'] === '' || !in_array($d['fuel_type'], FUEL_TYPES, true)) { fail('Choose the vehicle type, model and fuel type.'); }
    if ($d['max_capacity_kg'] <= 0 || $d['max_capacity_kg'] > 50000) { fail('Every vehicle must have a registered capacity (1 – 50,000 kg).'); }
    foreach (['last_maintenance_date', 'next_maintenance_date'] as $k) { $d[$k] = DateTime::createFromFormat('Y-m-d', $d[$k]) ? $d[$k] : null; }
    if ($d['last_maintenance_date'] && $d['next_maintenance_date'] && $d['next_maintenance_date'] < $d['last_maintenance_date']) { fail('Next maintenance date must be after the last one.'); }
    return $d;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $a = $_POST['action'] ?? '';
    if ($a === 'create') {
        run_flow($pdo, function () use ($pdo) {
            $d = vehicle_input();
            $pdo->prepare('INSERT INTO vehicles (registration_no, vehicle_type, vehicle_model, max_capacity_kg, fuel_type, driver_name, ward_id, gps_device_id, last_maintenance_date, next_maintenance_date)
                           VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$d['registration_no'], $d['vehicle_type'], $d['vehicle_model'], $d['max_capacity_kg'], $d['fuel_type'], $d['driver_name'] ?: null, $d['ward_id'], $d['gps_device_id'] ?: null, $d['last_maintenance_date'], $d['next_maintenance_date']]);
            $id = (int)$pdo->lastInsertId();
            log_activity($pdo, 'Vehicle registered', veh_code($id) . ' ' . $d['registration_no']);
            return 'Vehicle registered. Vehicle ID: ' . veh_code($id) . '.';
        });
    } elseif ($a === 'update') {
        run_flow($pdo, function () use ($pdo) {
            $id = (int)($_POST['vehicle_id'] ?? 0);
            $v = vehicle_lock($pdo, $id);
            $d = vehicle_input();
            if ($d['vehicle_type'] !== $v['vehicle_type'] && ($v['current_status'] !== 'Available' || $v['assigned_collector_id'])) {
                fail('The type can only be changed when the vehicle is Available and has no assigned collector.');
            }
            if (in_array($v['current_status'], ['Assigned', 'On Trip'], true) && $d['max_capacity_kg'] < (float)$v['max_capacity_kg']) {
                fail('Capacity cannot be reduced while the vehicle is ' . $v['current_status'] . '.');
            }
            $status = $_POST['current_status'] ?? $v['current_status'];
            if ($status !== $v['current_status']) {
                if (in_array($v['current_status'], ['Assigned', 'On Trip'], true)) { fail('The status of a vehicle that is ' . $v['current_status'] . ' changes automatically when its job ends.'); }
                if (!in_array($status, ['Available', 'Under Maintenance', 'Out of Service'], true)) { fail('Assigned / On Trip are set automatically by assignments and trips.'); }
            }
            $pdo->prepare('UPDATE vehicles SET registration_no=?, vehicle_type=?, vehicle_model=?, max_capacity_kg=?, fuel_type=?, driver_name=?, ward_id=?, gps_device_id=?, last_maintenance_date=?, next_maintenance_date=?, current_status=? WHERE vehicle_id=?')
                ->execute([$d['registration_no'], $d['vehicle_type'], $d['vehicle_model'], $d['max_capacity_kg'], $d['fuel_type'], $d['driver_name'] ?: null, $d['ward_id'], $d['gps_device_id'] ?: null, $d['last_maintenance_date'], $d['next_maintenance_date'], $status, $id]);
            log_activity($pdo, 'Vehicle updated', veh_code($id) . " status {$status}");
            return veh_code($id) . ' saved.';
        });
    }
    go('admin_vehicles.php');
}

$rows = $pdo->query("SELECT v.*, c.full_name AS collector,
        (SELECT COUNT(*) FROM vehicle_trips t WHERE t.vehicle_id = v.vehicle_id) AS trips,
        (SELECT COALESCE(SUM(t.load_kg),0) FROM vehicle_trips t WHERE t.vehicle_id = v.vehicle_id AND t.status <> 'On Trip') AS carried,
        (SELECT COUNT(*) FROM maintenance_records m WHERE m.vehicle_id = v.vehicle_id) AS repairs
        FROM vehicles v LEFT JOIN collectors c ON c.collector_id = v.assigned_collector_id ORDER BY v.vehicle_type DESC, v.registration_no")->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · VEHICLES</div>
    <h1>Vehicle <em>registry</em></h1>
    <p class="muted"><strong>Small</strong> vehicles collect from households and deliver to SCPs (driver = assigned collector, set on the Collectors page). <strong>Large</strong> vehicles carry waste SCP → transfer station → landfill. Assigned / On Trip statuses are set automatically.</p>
    <details class="form-card add-bin">
      <summary class="add-summary">+ Register a vehicle</summary>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create">
        <div class="form-grid three-col">
          <label>Registration number *<input name="registration_no" required maxlength="40" placeholder="CHATTA METRO-HA 11-2345" style="text-transform:uppercase"></label>
          <label>Vehicle type *<select name="vehicle_type" required><?= options(['Small', 'Large']) ?></select></label>
          <label>Model *<input name="vehicle_model" required maxlength="80" placeholder="e.g. Tata Ace / Isuzu NPR"></label>
          <label>Maximum capacity (kg) *<input type="number" name="max_capacity_kg" min="1" step="0.01" required></label>
          <label>Fuel type *<select name="fuel_type"><?= options(FUEL_TYPES) ?></select></label>
          <label>Driver name (large vehicles)<input name="driver_name" maxlength="120"></label>
          <label>Assigned ward<select name="ward_id"><option value="0">— any —</option><?= ward_options($pdo) ?></select></label>
          <label>GPS device ID (optional)<input name="gps_device_id" maxlength="60"></label>
          <label>Last maintenance<input type="date" name="last_maintenance_date"></label>
          <label>Next maintenance<input type="date" name="next_maintenance_date"></label>
        </div>
        <button class="btn btn-green">Register vehicle →</button></form>
    </details>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Vehicle ID</th><th>Registration / model</th><th>Type / capacity</th><th>Driver</th><th>Ward / GPS</th><th>Maintenance</th><th>Performance</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $v): ?>
          <tr>
            <td><strong><?= h(veh_code($v['vehicle_id'])) ?></strong></td>
            <td><?= h($v['registration_no']) ?><small class="block muted"><?= h($v['vehicle_model'] . ' · ' . $v['fuel_type']) ?></small></td>
            <td><?= h($v['vehicle_type']) ?><small class="block muted"><?= h(kg($v['max_capacity_kg'])) ?></small></td>
            <td><?= h($v['collector'] ?: ($v['driver_name'] ?: '—')) ?></td>
            <td><?= $v['ward_id'] ? h(ward_label($v['ward_id'])) : '—' ?><small class="block muted"><?= h($v['gps_device_id'] ?: 'No GPS') ?></small></td>
            <td><small class="block">Last <?= h(fmt_date($v['last_maintenance_date'])) ?></small><small class="block muted">Next <?= h(fmt_date($v['next_maintenance_date'])) ?></small></td>
            <td><?= (int)$v['trips'] ?> trips<small class="block muted"><?= h(kg($v['carried'])) ?> · <?= (int)$v['repairs'] ?> repairs</small></td>
            <td><span class="status-pill <?= h(css_class($v['current_status'])) ?>"><?= h($v['current_status']) ?></span></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="vehicle_id" value="<?= (int)$v['vehicle_id'] ?>">
                <label>Registration<input name="registration_no" required value="<?= h($v['registration_no']) ?>"></label>
                <label>Type<select name="vehicle_type"><?= options(['Small', 'Large'], $v['vehicle_type']) ?></select></label>
                <label>Model<input name="vehicle_model" required value="<?= h($v['vehicle_model']) ?>"></label>
                <label>Capacity (kg)<input type="number" name="max_capacity_kg" min="1" step="0.01" value="<?= h($v['max_capacity_kg'] + 0) ?>"></label>
                <label>Fuel<select name="fuel_type"><?= options(FUEL_TYPES, $v['fuel_type']) ?></select></label>
                <label>Driver name<input name="driver_name" value="<?= h($v['driver_name']) ?>"></label>
                <label>Ward<select name="ward_id"><option value="0">— any —</option><?= ward_options($pdo, (int)$v['ward_id']) ?></select></label>
                <label>GPS device<input name="gps_device_id" value="<?= h($v['gps_device_id']) ?>"></label>
                <label>Last maintenance<input type="date" name="last_maintenance_date" value="<?= h($v['last_maintenance_date']) ?>"></label>
                <label>Next maintenance<input type="date" name="next_maintenance_date" value="<?= h($v['next_maintenance_date']) ?>"></label>
                <label>Status<select name="current_status"><?= options(VEHICLE_STATUSES, $v['current_status']) ?></select></label>
                <button class="btn btn-outline-green btn-xs">Save</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="9" class="empty-state">No vehicles registered yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
