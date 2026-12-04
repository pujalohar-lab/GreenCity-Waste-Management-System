<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Citizen']);

$pageTitle = 'My household | GreenCity';
$cid = user_id();
$me = $pdo->prepare('SELECT * FROM citizens WHERE citizen_id = ?');
$me->execute([$cid]);
$me = $me->fetch();

/* Reads + validates the household form. Returns [data, error]. */
function household_input(PDO $pdo): array
{
    $d = [
        'household_name' => trim($_POST['household_name'] ?? ''),
        'address'        => trim($_POST['address'] ?? ''),
        'ward_id'        => valid_ward($_POST['ward_id'] ?? 0),
        'route_id'       => (int)($_POST['route_id'] ?? 0),
        'latitude'       => clean_coord($_POST['latitude'] ?? '', 90),
        'longitude'      => clean_coord($_POST['longitude'] ?? '', 180),
        'household_type' => $_POST['household_type'] ?? '',
        'members'        => (int)($_POST['members'] ?? 0),
        'collection_frequency' => $_POST['collection_frequency'] ?? '',
    ];
    if ($d['household_name'] === '' || $d['address'] === '' || $d['ward_id'] === 0) { return [$d, 'Please enter the household name, address and ward.']; }
    if (!in_array($d['household_type'], ['Residential', 'Commercial'], true)) { return [$d, 'Choose the household type.']; }
    if ($d['members'] < 1 || $d['members'] > 200) { return [$d, 'Number of members must be between 1 and 200.']; }
    if (!in_array($d['collection_frequency'], FREQUENCIES, true)) { return [$d, 'Choose a collection frequency.']; }
    $d['scp_id'] = null;
    if ($d['route_id'] > 0) {
        $r = $pdo->prepare('SELECT ward_id, scp_id FROM routes WHERE route_id = ? AND is_active = 1');
        $r->execute([$d['route_id']]);
        $route = $r->fetch();
        if (!$route) { return [$d, 'Choose a valid collection route.']; }
        if ((int)$route['ward_id'] !== $d['ward_id']) { return [$d, 'The selected route is not in ' . ward_label($d['ward_id']) . '.']; }
        $d['scp_id'] = (int)$route['scp_id'];       // assigned SCP comes from the route
    } else {
        $d['route_id'] = null;
    }
    return [$d, ''];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create' && !$me['household_id']) {
        [$d, $err] = household_input($pdo);
        if ($err) { flash($err, 'error'); go('household.php'); }
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO households (household_name, address, ward_id, route_id, latitude, longitude, household_type, members, scp_id, collection_frequency)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$d['household_name'], $d['address'], $d['ward_id'], $d['route_id'], $d['latitude'], $d['longitude'],
                       $d['household_type'], $d['members'], $d['scp_id'], $d['collection_frequency']]);
        $hid = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE citizens SET household_id = ?, ward_id = ? WHERE citizen_id = ?')->execute([$hid, $d['ward_id'], $cid]);
        log_activity($pdo, 'Household created', hh_code($hid));
        $pdo->commit();
        flash('Household registered. Your Household ID is ' . hh_code($hid) . '. Family members can join with this ID.');
        go('household.php');
    }

    if ($action === 'join' && !$me['household_id']) {
        $hid = id_from_code($_POST['household_code'] ?? '');
        $ward = valid_ward($_POST['ward_id'] ?? 0);
        $q = $pdo->prepare("SELECT household_id, ward_id FROM households WHERE household_id = ? AND status = 'Active'");
        $q->execute([$hid]);
        $hh = $q->fetch();
        if (!$hh || (int)$hh['ward_id'] !== $ward) {
            flash('No active household with that ID was found in the selected ward.', 'error');
        } else {
            $pdo->prepare('UPDATE citizens SET household_id = ?, ward_id = ? WHERE citizen_id = ?')->execute([$hid, $ward, $cid]);
            log_activity($pdo, 'Joined household', hh_code($hid));
            flash('You are now connected to household ' . hh_code($hid) . '.');
        }
        go('household.php');
    }

    if ($action === 'update' && $me['household_id']) {
        [$d, $err] = household_input($pdo);
        if ($err) { flash($err, 'error'); go('household.php'); }
        $pdo->prepare('UPDATE households SET household_name = ?, address = ?, ward_id = ?, route_id = ?, latitude = ?, longitude = ?, household_type = ?,
                              members = ?, scp_id = ?, collection_frequency = ? WHERE household_id = ?')
            ->execute([$d['household_name'], $d['address'], $d['ward_id'], $d['route_id'], $d['latitude'], $d['longitude'], $d['household_type'],
                       $d['members'], $d['scp_id'], $d['collection_frequency'], $me['household_id']]);
        $pdo->prepare('UPDATE citizens SET ward_id = ? WHERE household_id = ?')->execute([$d['ward_id'], $me['household_id']]);
        log_activity($pdo, 'Household updated', hh_code($me['household_id']));
        flash('Household information saved.');
        go('household.php');
    }

    if ($action === 'leave' && $me['household_id']) {
        $pdo->prepare('UPDATE citizens SET household_id = NULL WHERE citizen_id = ?')->execute([$cid]);
        log_activity($pdo, 'Left household', hh_code($me['household_id']));
        flash('You are no longer connected to ' . hh_code($me['household_id']) . '.');
        go('household.php');
    }
    go('household.php');
}

$hh = null; $members = []; $history = [];
if ($me['household_id']) {
    $q = $pdo->prepare('SELECT h.*, w.ward_name, r.route_code, r.route_name, s.scp_name, s.location AS scp_location
                        FROM households h JOIN wards w ON w.ward_id = h.ward_id
                        LEFT JOIN routes r ON r.route_id = h.route_id LEFT JOIN scps s ON s.scp_id = h.scp_id
                        WHERE h.household_id = ?');
    $q->execute([$me['household_id']]);
    $hh = $q->fetch();
    $m = $pdo->prepare('SELECT citizen_id, full_name, phone FROM citizens WHERE household_id = ? ORDER BY citizen_id');
    $m->execute([$me['household_id']]);
    $members = $m->fetchAll();
    $c = $pdo->prepare('SELECT c.*, b.batch_code, b.current_stage, col.full_name AS collector
                        FROM collection_records c JOIN waste_batches b ON b.batch_id = c.batch_id JOIN collectors col ON col.collector_id = c.collector_id
                        WHERE c.household_id = ? ORDER BY c.collected_at DESC LIMIT 30');
    $c->execute([$me['household_id']]);
    $history = $c->fetchAll();
}
$routes = $pdo->query("SELECT r.route_id, r.route_code, r.route_name, r.ward_id, s.scp_name FROM routes r JOIN scps s ON s.scp_id = r.scp_id WHERE r.is_active = 1 ORDER BY r.ward_id, r.route_code")->fetchAll();
$f = $hh ?: ['household_name' => '', 'address' => $me['address'], 'ward_id' => $me['ward_id'], 'route_id' => 0, 'latitude' => null, 'longitude' => null,
             'household_type' => 'Residential', 'members' => 1, 'collection_frequency' => 'Daily'];

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">CITIZEN · MY HOUSEHOLD</div>
    <h1>My <em>household</em></h1>

<?php if ($hh): ?>
    <div class="panel-grid">
      <div class="panel">
        <h3><?= h(hh_code($hh['household_id'])) ?> · <?= h($hh['household_name']) ?></h3>
        <dl class="kv">
          <dt>Household ID</dt><dd><strong><?= h(hh_code($hh['household_id'])) ?></strong></dd>
          <dt>Address</dt><dd><?= h($hh['address']) ?></dd>
          <dt>Ward</dt><dd><?= h(ward_label($hh['ward_id']) . ' – ' . $hh['ward_name']) ?></dd>
          <dt>Collection route</dt><dd><?= $hh['route_code'] ? h($hh['route_code'] . ' – ' . $hh['route_name']) : '<span class="muted">Not assigned yet (admin will assign)</span>' ?></dd>
          <dt>Assigned SCP</dt><dd><?= $hh['scp_name'] ? h($hh['scp_name'] . ' (' . $hh['scp_location'] . ')') : '—' ?></dd>
          <dt>Latitude / longitude</dt><dd><?= $hh['latitude'] !== null ? h(($hh['latitude'] + 0) . ', ' . ($hh['longitude'] + 0)) : '—' ?></dd>
          <dt>Type</dt><dd><?= h($hh['household_type']) ?></dd>
          <dt>Members</dt><dd><?= (int)$hh['members'] ?></dd>
          <dt>Frequency</dt><dd><?= h($hh['collection_frequency']) ?></dd>
          <dt>Status</dt><dd><span class="status-pill <?= h(css_class($hh['status'])) ?>"><?= h($hh['status']) ?></span></dd>
        </dl>
      </div>
      <div class="panel">
        <h3>Connected citizen accounts (<?= count($members) ?>)</h3>
        <ul>
          <?php foreach ($members as $m): ?><li><strong><?= h(display_id('Citizen', (int)$m['citizen_id'])) ?></strong> · <?= h($m['full_name']) ?> <small class="muted"><?= h($m['phone']) ?></small></li><?php endforeach; ?>
        </ul>
        <p class="muted small">Family members can register with the Household ID <strong><?= h(hh_code($hh['household_id'])) ?></strong> to connect to this household.</p>
        <form method="post" onsubmit="return confirm('Disconnect your account from this household?')">
          <?= csrf_field() ?><input type="hidden" name="action" value="leave">
          <button class="btn btn-outline-green btn-xs">Leave this household</button>
        </form>
      </div>
    </div>

    <h2 class="section-subtitle">Collection history</h2>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Date &amp; time</th><th>Status</th><th>Quantity</th><th>Waste type</th><th>Collector</th><th>Waste Batch ID</th><th>Batch stage</th></tr></thead>
        <tbody>
        <?php foreach ($history as $c): ?>
          <tr>
            <td><?= h(fmt_date($c['collected_at'], 'd M Y, H:i')) ?></td>
            <td><span class="status-pill <?= h(css_class($c['status'])) ?>"><?= h($c['status']) ?></span><?php if ($c['reason']): ?><small class="block muted"><?= h($c['reason']) ?></small><?php endif; ?></td>
            <td><?= h(kg($c['quantity_kg'])) ?></td><td><?= h($c['waste_type']) ?></td><td><?= h($c['collector']) ?></td>
            <td><strong><?= h($c['batch_code']) ?></strong></td><td><span class="status-pill <?= h(css_class($c['current_stage'])) ?>"><?= h($c['current_stage']) ?></span></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$history): ?><tr><td colspan="7" class="empty-state">No collection has been recorded for this household yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
<?php endif; ?>

    <div class="form-card add-bin">
      <h2><?= $hh ? 'Edit household information' : 'Register your household' ?></h2>
      <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="<?= $hh ? 'update' : 'create' ?>">
        <div class="form-grid three-col">
          <label>Household name *<input name="household_name" required maxlength="120" value="<?= h($f['household_name']) ?>" placeholder="e.g. Lohar Family"></label>
          <label class="span2">Address *<input name="address" required maxlength="255" value="<?= h($f['address']) ?>"></label>
          <label>Ward *<select name="ward_id" required><option value="">Select ward</option><?= ward_options($pdo, (int)$f['ward_id']) ?></select></label>
          <label class="span2">Collection route (must be in the same ward)
            <select name="route_id"><option value="0">— Not sure / let the admin assign —</option>
              <?php foreach ($routes as $r): ?><option value="<?= (int)$r['route_id'] ?>" <?= (int)$f['route_id'] === (int)$r['route_id'] ? 'selected' : '' ?>><?= h(ward_label($r['ward_id']) . ' · ' . $r['route_code'] . ' – ' . $r['route_name'] . ' (SCP: ' . $r['scp_name'] . ')') ?></option><?php endforeach; ?>
            </select></label>
          <label>Latitude<input name="latitude" inputmode="decimal" value="<?= h($f['latitude'] !== null ? $f['latitude'] + 0 : '') ?>" placeholder="e.g. 22.3569"></label>
          <label>Longitude<input name="longitude" inputmode="decimal" value="<?= h($f['longitude'] !== null ? $f['longitude'] + 0 : '') ?>" placeholder="e.g. 91.7832"></label>
          <label>Household type *<select name="household_type"><?= options(['Residential', 'Commercial'], $f['household_type']) ?></select></label>
          <label>Number of members *<input type="number" name="members" min="1" max="200" required value="<?= (int)$f['members'] ?>"></label>
          <label>Collection frequency *<select name="collection_frequency"><?= options(FREQUENCIES, $f['collection_frequency']) ?></select></label>
        </div>
        <button class="btn btn-green"><?= $hh ? 'Save household →' : 'Register household →' ?></button>
      </form>
    </div>

<?php if (!$hh): ?>
    <div class="form-card add-bin">
      <h2>…or join an existing household</h2>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="join">
        <input name="household_code" required placeholder="Household ID, e.g. HH-00012">
        <select name="ward_id" required><option value="">Ward</option><?= ward_options($pdo, (int)$me['ward_id']) ?></select>
        <button class="btn btn-green btn-xs">Join household</button>
      </form>
    </div>
<?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
