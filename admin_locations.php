<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'SCPs, transfer stations & landfills | GreenCity';

/* The three facility tables share the same structure */
const FACILITIES = [
    'scp'      => ['table' => 'scps',              'id' => 'scp_id',      'name' => 'scp_name',      'load' => 'current_load_kg',   'label' => 'Secondary Collection Point (SCP)', 'ward' => true],
    'station'  => ['table' => 'transfer_stations', 'id' => 'station_id',  'name' => 'station_name',  'load' => 'current_load_kg',   'label' => 'Transfer station', 'ward' => false],
    'landfill' => ['table' => 'landfills',         'id' => 'landfill_id', 'name' => 'landfill_name', 'load' => 'total_received_kg', 'label' => 'Landfill', 'ward' => false],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $kind = $_POST['kind'] ?? '';
    $f = FACILITIES[$kind] ?? null;
    $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $loc = trim($_POST['location'] ?? '');
    $cap = (float)($_POST['capacity_kg'] ?? 0);
    $ward = valid_ward($_POST['ward_id'] ?? 0);
    $status = $_POST['status'] ?? 'Operational';
    $lat = clean_coord($_POST['latitude'] ?? '', 90);
    $lng = clean_coord($_POST['longitude'] ?? '', 180);
    try {
        if (!$f || $name === '' || $loc === '' || $cap <= 0 || ($f['ward'] && $ward === 0) || !in_array($status, LOCATION_STATUSES, true)) {
            throw new RuntimeException('Enter the name, location, capacity' . ($f && $f['ward'] ? ', ward' : '') . ' and status.');
        }
        if ($id) {
            $cur = $pdo->prepare("SELECT {$f['load']} FROM {$f['table']} WHERE {$f['id']} = ?");
            $cur->execute([$id]);
            if ($cap < (float)$cur->fetchColumn()) { throw new RuntimeException('Capacity cannot be lower than the waste already there.'); }
            $sql = "UPDATE {$f['table']} SET {$f['name']} = ?, location = ?, latitude = ?, longitude = ?, capacity_kg = ?, status = ?" . ($f['ward'] ? ', ward_id = ?' : '') . " WHERE {$f['id']} = ?";
            $args = [$name, $loc, $lat, $lng, $cap, $status];
            if ($f['ward']) { $args[] = $ward; }
            $args[] = $id;
            $pdo->prepare($sql)->execute($args);
            log_activity($pdo, $f['label'] . ' updated', $name);
            flash("{$name} saved.");
        } else {
            $cols = "{$f['name']}, location, latitude, longitude, capacity_kg, status" . ($f['ward'] ? ', ward_id' : '');
            $args = [$name, $loc, $lat, $lng, $cap, $status];
            if ($f['ward']) { $args[] = $ward; }
            $pdo->prepare("INSERT INTO {$f['table']} ({$cols}) VALUES (" . implode(',', array_fill(0, count($args), '?')) . ')')->execute($args);
            log_activity($pdo, $f['label'] . ' registered', $name);
            flash("{$f['label']} {$name} registered.");
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    } catch (PDOException $e) {
        flash($e->getCode() === '23000' ? 'A facility with this name already exists.' : 'Database error: ' . $e->getMessage(), 'error');
    }
    go('admin_locations.php#' . $kind);
}

$data = [];
foreach (FACILITIES as $k => $f) {
    $data[$k] = $pdo->query("SELECT *, {$f['id']} AS id, {$f['name']} AS name, {$f['load']} AS load_kg FROM {$f['table']} ORDER BY {$f['name']}")->fetchAll();
}
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · LOCATIONS</div>
    <h1>SCPs, transfer stations &amp; <em>landfills</em></h1>
    <div class="flow"><span>Household</span><i>→</i><span>Small vehicle</span><i>→</i><span class="done">SCP</span><i>→</i><span>Large vehicle</span><i>→</i><span class="done">Transfer station</span><i>→</i><span class="done">Landfill</span></div>

    <?php foreach (FACILITIES as $k => $f): ?>
    <h2 class="section-subtitle" id="<?= h($k) ?>"><?= h($f['label']) ?>s (<?= count($data[$k]) ?>)</h2>
    <details class="form-card add-bin">
      <summary class="add-summary">+ Register a <?= h(strtolower($f['label'])) ?></summary>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="kind" value="<?= h($k) ?>">
        <div class="form-grid three-col">
          <label>Name *<input name="name" required maxlength="120"></label>
          <label class="span2">Location *<input name="location" required maxlength="200"></label>
          <?php if ($f['ward']): ?><label>Ward *<select name="ward_id" required><option value="">Select</option><?= ward_options($pdo) ?></select></label><?php endif; ?>
          <label>Capacity (kg) *<input type="number" name="capacity_kg" min="1" step="0.01" required></label>
          <label>Latitude<input name="latitude" inputmode="decimal"></label>
          <label>Longitude<input name="longitude" inputmode="decimal"></label>
          <label>Status<select name="status"><?= options(LOCATION_STATUSES) ?></select></label>
        </div>
        <button class="btn btn-green">Register →</button></form>
    </details>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Name</th><th>Location</th><th><?= $k === 'landfill' ? 'Received / capacity' : 'Current load / capacity' ?></th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($data[$k] as $r): $pct = min(100, round((float)$r['load_kg'] * 100 / max(1, (float)$r['capacity_kg']))); ?>
          <tr>
            <td><strong><?= h($r['name']) ?></strong><?php if ($f['ward']): ?><small class="block muted"><?= h(ward_label($r['ward_id'])) ?></small><?php endif; ?></td>
            <td><?= h($r['location']) ?><?php if ($r['latitude'] !== null): ?><small class="block muted"><?= h(($r['latitude'] + 0) . ', ' . ($r['longitude'] + 0)) ?></small><?php endif; ?></td>
            <td><?= h(kg($r['load_kg'])) ?> / <?= h(kg($r['capacity_kg'])) ?><div class="progress"><span style="width:<?= $pct ?>%"></span></div></td>
            <td><span class="status-pill <?= h(css_class($r['status'])) ?>"><?= h($r['status']) ?></span></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="kind" value="<?= h($k) ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <label>Name<input name="name" required value="<?= h($r['name']) ?>"></label>
                <label>Location<input name="location" required value="<?= h($r['location']) ?>"></label>
                <?php if ($f['ward']): ?><label>Ward<select name="ward_id"><?= ward_options($pdo, (int)$r['ward_id']) ?></select></label><?php endif; ?>
                <label>Capacity (kg)<input type="number" name="capacity_kg" min="1" step="0.01" value="<?= h($r['capacity_kg'] + 0) ?>"></label>
                <label>Latitude<input name="latitude" value="<?= h($r['latitude'] !== null ? $r['latitude'] + 0 : '') ?>"></label>
                <label>Longitude<input name="longitude" value="<?= h($r['longitude'] !== null ? $r['longitude'] + 0 : '') ?>"></label>
                <label>Status<select name="status"><?= options(LOCATION_STATUSES, $r['status']) ?></select></label>
                <button class="btn btn-outline-green btn-xs">Save</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$data[$k]): ?><tr><td colspan="5" class="empty-state">None registered yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php endforeach; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
