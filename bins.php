<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Waste bins | GreenCity';
$isAdmin = user_role() === 'Admin';
[$byAdmin, $bySup] = actor_ids();       // who is logged in: admin_id or supervisor_id

/* ----------------------------- POST actions ----------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    if (!$isAdmin && !allowed($pdo, 'supervisor_manage_bins')) { flash('Updating bins is disabled for supervisors by the administrator.', 'error'); go('bins.php'); }

    /* Supervisor + Admin: update fill level / status (or mark cleaned) */
    if ($action === 'update') {
        $binId  = (int)($_POST['bin_id'] ?? 0);
        $fill   = max(0, min(100, (int)($_POST['fill_level'] ?? 0)));
        $status = $_POST['status'] ?? '';
        $clean  = !empty($_POST['cleaned']);

        if ($binId > 0 && in_array($status, BIN_STATUSES, true)) {
            if ($clean) {
                $pdo->prepare("UPDATE waste_bins SET fill_level = 0, status = 'Normal', last_collected_at = NOW(), updated_by_admin = ?, updated_by_supervisor = ? WHERE bin_id = ?")
                    ->execute([$byAdmin, $bySup, $binId]);
                $pdo->prepare("INSERT INTO bin_cleaning_records (bin_id, supervisor_id, admin_id, cleaned_at, notes) VALUES (?, ?, ?, NOW(), 'Marked cleaned from Waste Bins page')")
                    ->execute([$binId, $bySup, $byAdmin]);
                log_activity($pdo, 'Bin cleaned', '#' . $binId);
                flash('Bin marked as cleaned (fill level 0%, status Normal).');
            } else {
                $pdo->prepare('UPDATE waste_bins SET fill_level = ?, status = ?, updated_by_admin = ?, updated_by_supervisor = ? WHERE bin_id = ?')
                    ->execute([$fill, $status, $byAdmin, $bySup, $binId]);
                flash('Bin status updated.');
            }
        }
    }

    /* Admin only: add a new bin */
    if ($action === 'add' && $isAdmin) {
        $code  = strtoupper(trim($_POST['bin_code'] ?? ''));
        $ward  = valid_ward($_POST['ward_id'] ?? 0);
        $area  = trim($_POST['area_road'] ?? '');
        $zip   = trim($_POST['zip_code'] ?? '');
        $mark  = trim($_POST['landmark'] ?? '');
        $lat   = clean_coord($_POST['latitude'] ?? '', 90);
        $lng   = clean_coord($_POST['longitude'] ?? '', 180);
        $pos   = trim($_POST['bin_position'] ?? '');
        $type  = $_POST['bin_type'] ?? 'General';
        $cap   = (float)($_POST['capacity_liters'] ?? 0);
        $date  = $_POST['install_date'] ?? date('Y-m-d');
        $fill  = max(0, min(100, (int)($_POST['fill_level'] ?? 0)));
        $status = $_POST['status'] ?? 'Normal';

        if (!preg_match('/^[A-Z0-9\-]{2,30}$/', $code) || $ward === 0 || $area === '' || $mark === '' || ($zip !== '' && !preg_match('/^[0-9]{4}$/', $zip))
            || $cap <= 0 || !in_array($status, BIN_STATUSES, true) || !in_array($type, BIN_TYPES, true)) {
            flash('Please enter a valid Bin ID (letters, numbers, hyphen), a ward (1-41), area / road, landmark, a 4-digit zip code (or leave it empty), a bin type and a capacity.', 'error');
        } else {
            try {
                $pdo->prepare('INSERT INTO waste_bins (bin_code, ward_id, area_road, zip_code, landmark, latitude, longitude, bin_position, bin_type, capacity_liters, fill_level, status, install_date, added_by_admin, updated_by_admin)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$code, $ward, $area, $zip ?: null, $mark, $lat, $lng, $pos ?: null, $type, $cap, $fill, $status, $date ?: null, $byAdmin, $byAdmin]);
                flash("New waste bin {$code} added.");
            } catch (PDOException $e) {
                flash($e->getCode() === '23000' ? "Bin ID {$code} already exists." : 'Could not add the bin: ' . $e->getMessage(), 'error');
            }
        }
    }

    /* Admin only: edit bin details / move bin */
    if ($action === 'edit' && $isAdmin) {
        $binId = (int)($_POST['bin_id'] ?? 0);
        $ward  = valid_ward($_POST['ward_id'] ?? 0);
        $area  = trim($_POST['area_road'] ?? '');
        $zip   = trim($_POST['zip_code'] ?? '');
        $mark  = trim($_POST['landmark'] ?? '');
        $lat   = clean_coord($_POST['latitude'] ?? '', 90);
        $lng   = clean_coord($_POST['longitude'] ?? '', 180);
        $pos   = trim($_POST['bin_position'] ?? '');
        $type  = $_POST['bin_type'] ?? 'General';
        $cap   = (float)($_POST['capacity_liters'] ?? 0);
        if ($binId > 0 && $ward > 0 && $area !== '' && $mark !== '' && ($zip === '' || preg_match('/^[0-9]{4}$/', $zip))
            && $cap > 0 && in_array($type, BIN_TYPES, true)) {
            $pdo->prepare('UPDATE waste_bins SET ward_id = ?, area_road = ?, zip_code = ?, landmark = ?, latitude = ?, longitude = ?, bin_position = ?, bin_type = ?, capacity_liters = ?, updated_by_admin = ?, updated_by_supervisor = ? WHERE bin_id = ?')
                ->execute([$ward, $area, $zip ?: null, $mark, $lat, $lng, $pos ?: null, $type, $cap, $byAdmin, $bySup, $binId]);
            flash('Bin details saved.');
        } else {
            flash('Please check the bin details.', 'error');
        }
    }
    $back = $_POST['back'] ?? '';
    go('bins.php' . (preg_match('/^[A-Za-z0-9_=&%+.\-]+$/', $back) ? '?' . $back : ''));
}

/* ----------------------------- Search + filters ----------------------------- */
$q      = trim($_GET['search'] ?? '');
$fWard  = (int)($_GET['ward'] ?? 0);
$fStat  = $_GET['status'] ?? '';

$sql = 'SELECT b.* FROM waste_bins b WHERE 1=1';
$args = [];
if ($q !== '') {
    $sql .= ' AND (b.bin_code LIKE ? OR b.area_road LIKE ? OR b.zip_code LIKE ? OR b.landmark LIKE ?
               OR b.bin_position LIKE ? OR CAST(b.ward_id AS CHAR) = ?)';
    array_push($args, ...array_fill(0, 5, "%{$q}%"));
    $args[] = ltrim(preg_replace('/\D/', '', $q), '0');     // "Ward 5" -> "5"
}
if ($fWard > 0)                              { $sql .= ' AND b.ward_id = ?';  $args[] = $fWard; }
if (in_array($fStat, BIN_STATUSES, true))    { $sql .= ' AND b.status = ?';   $args[] = $fStat; }
$sql .= ' ORDER BY b.ward_id, b.area_road, b.bin_code';
$st = $pdo->prepare($sql);
$st->execute($args);
$bins = $st->fetchAll();

$wards = $pdo->query('SELECT ward_id FROM wards ORDER BY ward_id')->fetchAll(PDO::FETCH_COLUMN);
$back = http_build_query(array_filter(['search' => $q, 'ward' => $fWard ?: null, 'status' => $fStat]));

function bin_ward_options(array $wards, int $selected = 0): void {
    foreach ($wards as $w) {
        echo '<option value="' . (int)$w . '"' . ($selected === (int)$w ? ' selected' : '') . '>' . h(ward_label($w)) . '</option>';
    }
}

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> WORKSPACE</div>
    <h1>Waste bin <em>management</em></h1>
    <p class="muted">Search by Bin ID, ward number, area / road, zip code or landmark, then update the condition of the bin. Bin IDs are visible only to supervisors and administrators.</p>

    <form class="filter-bar" method="get">
      <input name="search" value="<?= h($q) ?>" placeholder="Search B-104, Ward 5, road, zip code, landmark...">
      <select name="ward">
        <option value="0">All wards</option>
        <?php foreach ($wards as $w): ?>
          <option value="<?= (int)$w ?>" <?= $fWard === (int)$w ? 'selected' : '' ?>><?= h(ward_label($w)) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status">
        <option value="">All conditions</option>
        <?php foreach (BIN_STATUSES as $s): ?><option <?= $fStat === $s ? 'selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-green">Search</button>
      <a class="btn btn-outline-green" href="bins.php">Reset</a>
    </form>

<?php if ($isAdmin): ?>
    <details class="form-card add-bin" <?= isset($_GET['add']) ? 'open' : '' ?>>
      <summary class="add-summary">+ Add a new waste bin</summary>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div class="form-grid three-col">
          <label>Bin ID *<input name="bin_code" required maxlength="30" placeholder="e.g. B-513" style="text-transform:uppercase"></label>
          <label>Ward * (1 – 41)
            <select name="ward_id" required><option value="">Select ward</option><?php bin_ward_options($wards); ?></select>
          </label>
          <label>Area / Road *<input name="area_road" required maxlength="160" placeholder="e.g. GEC Circle, CDA Avenue"></label>
          <label>Zip code (optional)<input name="zip_code" maxlength="4" inputmode="numeric" pattern="[0-9]{4}" placeholder="e.g. 4000"></label>
          <label class="span2">Landmark *<input name="landmark" required maxlength="160" placeholder="e.g. Beside the pharmacy"></label>
          <label>Latitude (optional)<input name="latitude" inputmode="decimal" placeholder="e.g. 22.3569"></label>
          <label>Longitude (optional)<input name="longitude" inputmode="decimal" placeholder="e.g. 91.7832"></label>
          <label class="span3">Exact position of the bin
            <input name="bin_position" maxlength="200" placeholder="e.g. Left side of the main gate, beside lamp post 12">
          </label>
          <label>Bin type *
            <select name="bin_type" required><?php foreach (BIN_TYPES as $t): ?><option><?= h($t) ?></option><?php endforeach; ?></select>
          </label>
          <label>Capacity (litres) *<input name="capacity_liters" type="number" min="1" step="0.1" required value="240"></label>
          <label>Installation date<input name="install_date" type="date" value="<?= date('Y-m-d') ?>"></label>
          <label>Current fill level (%)<input name="fill_level" type="number" min="0" max="100" value="0"></label>
          <label>Condition
            <select name="status"><?php foreach (BIN_STATUSES as $s): ?><option><?= h($s) ?></option><?php endforeach; ?></select>
          </label>
        </div>
        <button class="btn btn-green">Add bin →</button>
      </form>
    </details>
<?php endif; ?>

    <p class="muted small"><?= count($bins) ?> bin(s) found</p>
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr><th>Bin ID</th><th>Ward</th><th>Area / road · landmark</th><th>Type / capacity</th><th>Fill level</th><th>Condition &amp; update</th></tr>
        </thead>
        <tbody>
        <?php foreach ($bins as $b): ?>
          <tr>
            <td><strong class="bin-code"><?= h($b['bin_code']) ?></strong>
                <small class="block muted">Installed <?= h(fmt_date($b['install_date'])) ?></small>
                <small class="block muted">Last cleaned <?= h(fmt_date($b['last_collected_at'], 'd M Y, H:i')) ?></small></td>
            <td><strong><?= h(ward_label($b['ward_id'])) ?></strong><small class="block muted">Chittagong City Corporation</small></td>
            <td><strong><?= h($b['area_road']) ?></strong>
                <?php if ($b['zip_code']): ?><small class="block">Zip code: <?= h($b['zip_code']) ?></small><?php endif; ?>
                <small class="block muted">Landmark: <?= h($b['landmark']) ?></small>
                <?php if ($b['latitude'] !== null && $b['longitude'] !== null): ?><small class="block muted">Lat/Long: <?= h($b['latitude'] + 0) ?>, <?= h($b['longitude'] + 0) ?></small><?php endif; ?>
                <?php if ($b['bin_position']): ?><small class="block muted">Position: <?= h($b['bin_position']) ?></small><?php endif; ?></td>
            <td><?= h($b['bin_type']) ?><small class="block muted"><?= h($b['capacity_liters'] + 0) ?> L</small></td>
            <td><?= (int)$b['fill_level'] ?>%<div class="progress"><span style="width:<?= (int)$b['fill_level'] ?>%"></span></div>
                <span class="status-pill <?= h(css_class($b['status'])) ?>"><?= h($b['status']) ?></span></td>
            <td>
              <form method="post" class="bin-update">
                <?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="back" value="<?= h($back) ?>">
                <input type="hidden" name="bin_id" value="<?= (int)$b['bin_id'] ?>">
                <input type="number" name="fill_level" min="0" max="100" value="<?= (int)$b['fill_level'] ?>" aria-label="Fill level %">
                <select name="status" aria-label="Condition">
                  <?php foreach (BIN_STATUSES as $s): ?><option <?= $b['status'] === $s ? 'selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?>
                </select>
                <label class="check"><input type="checkbox" name="cleaned" value="1"> Cleaned</label>
                <button class="btn btn-green btn-xs">Save</button>
              </form>
              <?php if ($isAdmin): ?>
              <details class="edit-details">
                <summary>Edit bin details</summary>
                <form method="post" class="edit-form">
                  <?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="back" value="<?= h($back) ?>">
                  <input type="hidden" name="bin_id" value="<?= (int)$b['bin_id'] ?>">
                  <label>Ward<select name="ward_id"><?php bin_ward_options($wards, (int)$b['ward_id']); ?></select></label>
                  <label>Area / Road<input name="area_road" required maxlength="160" value="<?= h($b['area_road']) ?>"></label>
                  <label>Zip code<input name="zip_code" maxlength="4" inputmode="numeric" pattern="[0-9]{4}" value="<?= h($b['zip_code']) ?>"></label>
                  <label>Landmark<input name="landmark" required maxlength="160" value="<?= h($b['landmark']) ?>"></label>
                  <label>Latitude<input name="latitude" inputmode="decimal" value="<?= h($b['latitude'] !== null ? $b['latitude'] + 0 : '') ?>"></label>
                  <label>Longitude<input name="longitude" inputmode="decimal" value="<?= h($b['longitude'] !== null ? $b['longitude'] + 0 : '') ?>"></label>
                  <label>Exact position<input name="bin_position" maxlength="200" value="<?= h($b['bin_position']) ?>"></label>
                  <label>Type<select name="bin_type"><?php foreach (BIN_TYPES as $t): ?><option <?= $b['bin_type'] === $t ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach; ?></select></label>
                  <label>Capacity (L)<input type="number" name="capacity_liters" min="1" step="0.1" value="<?= h($b['capacity_liters'] + 0) ?>"></label>
                  <button class="btn btn-outline-green btn-xs">Save details</button>
                </form>
              </details>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$bins): ?><tr><td colspan="6" class="empty-state">No bins match your search.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
