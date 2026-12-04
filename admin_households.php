<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Households | GreenCity';

function hh_form_data(PDO $pdo): array
{
    $d = [
        'household_name' => trim($_POST['household_name'] ?? ''), 'address' => trim($_POST['address'] ?? ''),
        'ward_id' => valid_ward($_POST['ward_id'] ?? 0), 'route_id' => (int)($_POST['route_id'] ?? 0),
        'latitude' => clean_coord($_POST['latitude'] ?? '', 90), 'longitude' => clean_coord($_POST['longitude'] ?? '', 180),
        'household_type' => $_POST['household_type'] ?? '', 'members' => (int)($_POST['members'] ?? 0),
        'collection_frequency' => $_POST['collection_frequency'] ?? '', 'status' => $_POST['status'] ?? 'Active',
    ];
    if ($d['household_name'] === '' || $d['address'] === '' || $d['ward_id'] === 0) { throw new RuntimeException('Enter the household name, address and ward.'); }
    if (!in_array($d['household_type'], ['Residential', 'Commercial'], true) || $d['members'] < 1 || !in_array($d['collection_frequency'], FREQUENCIES, true) || !in_array($d['status'], ['Active', 'Inactive'], true)) {
        throw new RuntimeException('Check the type, members, frequency and status.');
    }
    $d['scp_id'] = null;
    if ($d['route_id']) {
        $r = $pdo->prepare('SELECT ward_id, scp_id FROM routes WHERE route_id = ?');
        $r->execute([$d['route_id']]);
        $route = $r->fetch();
        if (!$route || (int)$route['ward_id'] !== $d['ward_id']) { throw new RuntimeException('The route must be in the same ward as the household.'); }
        $d['scp_id'] = (int)$route['scp_id'];
    } else { $d['route_id'] = null; }
    return $d;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $a = $_POST['action'] ?? '';
    try {
        if ($a === 'create' || $a === 'update') {
            $d = hh_form_data($pdo);
            if ($a === 'create') {
                $pdo->prepare('INSERT INTO households (household_name, address, ward_id, route_id, latitude, longitude, household_type, members, scp_id, collection_frequency, status) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$d['household_name'], $d['address'], $d['ward_id'], $d['route_id'], $d['latitude'], $d['longitude'], $d['household_type'], $d['members'], $d['scp_id'], $d['collection_frequency'], $d['status']]);
                $hid = (int)$pdo->lastInsertId();
                log_activity($pdo, 'Household created', hh_code($hid));
                flash('Household ' . hh_code($hid) . ' created.');
            } else {
                $hid = (int)($_POST['household_id'] ?? 0);
                $pdo->prepare('UPDATE households SET household_name=?, address=?, ward_id=?, route_id=?, latitude=?, longitude=?, household_type=?, members=?, scp_id=?, collection_frequency=?, status=? WHERE household_id=?')
                    ->execute([$d['household_name'], $d['address'], $d['ward_id'], $d['route_id'], $d['latitude'], $d['longitude'], $d['household_type'], $d['members'], $d['scp_id'], $d['collection_frequency'], $d['status'], $hid]);
                $pdo->prepare('UPDATE citizens SET ward_id = ? WHERE household_id = ?')->execute([$d['ward_id'], $hid]);
                if ($d['route_id']) { notify_household($pdo, $hid, 'Your household ' . hh_code($hid) . ' information was updated by the administrator.'); }
                log_activity($pdo, 'Household updated', hh_code($hid));
                flash('Household ' . hh_code($hid) . ' saved.');
            }
        } elseif ($a === 'link') {
            $hid = (int)($_POST['household_id'] ?? 0);
            $cid = id_from_code($_POST['citizen_code'] ?? '');
            $c = $pdo->prepare('SELECT citizen_id FROM citizens WHERE citizen_id = ?');
            $c->execute([$cid]);
            if (!$c->fetch()) { throw new RuntimeException('Citizen ID not found.'); }
            $pdo->prepare('UPDATE citizens SET household_id = ?, ward_id = (SELECT ward_id FROM households WHERE household_id = ?) WHERE citizen_id = ?')->execute([$hid, $hid, $cid]);
            notify($pdo, 'Citizen', $cid, 'Your account was connected to household ' . hh_code($hid) . '.');
            log_activity($pdo, 'Citizen linked to household', display_id('Citizen', $cid) . ' → ' . hh_code($hid));
            flash(display_id('Citizen', $cid) . ' connected to ' . hh_code($hid) . '.');
        }
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error');
    }
    go('admin_households.php?' . ($_POST['back'] ?? ''));
}

$q = trim($_GET['search'] ?? '');
$fWard = (int)($_GET['ward'] ?? 0);
$fNoRoute = !empty($_GET['noroute']);
$sql = "SELECT h.*, r.route_code, s.scp_name, (SELECT GROUP_CONCAT(CONCAT('CIT-', LPAD(c.citizen_id,4,'0'), ' ', c.full_name) SEPARATOR ', ') FROM citizens c WHERE c.household_id = h.household_id) AS citizens,
               (SELECT COUNT(*) FROM collection_records cr WHERE cr.household_id = h.household_id AND cr.status = 'Collected') AS collected
        FROM households h LEFT JOIN routes r ON r.route_id = h.route_id LEFT JOIN scps s ON s.scp_id = h.scp_id WHERE 1=1";
$args = [];
if ($q !== '') { $sql .= ' AND (h.household_name LIKE ? OR h.address LIKE ? OR h.household_id = ?)'; array_push($args, "%{$q}%", "%{$q}%", id_from_code($q)); }
if ($fWard) { $sql .= ' AND h.ward_id = ?'; $args[] = $fWard; }
if ($fNoRoute) { $sql .= ' AND h.route_id IS NULL'; }
$st = $pdo->prepare($sql . ' ORDER BY h.household_id DESC');
$st->execute($args);
$rows = $st->fetchAll();
$routes = $pdo->query('SELECT route_id, route_code, route_name, ward_id FROM routes WHERE is_active = 1 ORDER BY ward_id, route_code')->fetchAll();
function route_opts(array $routes, $sel): string
{
    $o = '<option value="0">— no route —</option>';
    foreach ($routes as $r) { $o .= '<option value="' . (int)$r['route_id'] . '"' . ((int)$sel === (int)$r['route_id'] ? ' selected' : '') . '>' . h(ward_label($r['ward_id']) . ' · ' . $r['route_code']) . '</option>'; }
    return $o;
}
$back = http_build_query(array_filter(['search' => $q, 'ward' => $fWard ?: null, 'noroute' => $fNoRoute ?: null]));
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · LOCATIONS</div>
    <h1>Household <em>records</em></h1>
    <details class="form-card add-bin">
      <summary class="add-summary">+ Register a household</summary>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="create">
        <div class="form-grid three-col">
          <label>Household name *<input name="household_name" required maxlength="120"></label>
          <label class="span2">Address *<input name="address" required maxlength="255"></label>
          <label>Ward *<select name="ward_id" required><option value="">Select</option><?= ward_options($pdo) ?></select></label>
          <label>Route<select name="route_id"><?= route_opts($routes, 0) ?></select></label>
          <label>Type<select name="household_type"><?= options(['Residential', 'Commercial']) ?></select></label>
          <label>Latitude<input name="latitude" inputmode="decimal"></label><label>Longitude<input name="longitude" inputmode="decimal"></label>
          <label>Members<input type="number" name="members" min="1" value="1"></label>
          <label>Frequency<select name="collection_frequency"><?= options(FREQUENCIES) ?></select></label>
          <label>Status<select name="status"><?= options(['Active', 'Inactive']) ?></select></label>
        </div>
        <button class="btn btn-green">Register household →</button></form>
    </details>

    <form class="filter-bar" method="get">
      <input name="search" value="<?= h($q) ?>" placeholder="Search HH-00012, name or address">
      <select name="ward"><option value="0">All wards</option><?= ward_options($pdo, $fWard) ?></select>
      <label class="check"><input type="checkbox" name="noroute" value="1" <?= $fNoRoute ? 'checked' : '' ?>> Without route</label>
      <button class="btn btn-green">Search</button><a class="btn btn-outline-green" href="admin_households.php">Reset</a>
    </form>
    <p class="muted small"><?= count($rows) ?> household(s)</p>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Household ID</th><th>Name / address</th><th>Ward / route / SCP</th><th>Type</th><th>Citizens</th><th>Collected</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $hh): ?>
          <tr>
            <td><strong><?= h(hh_code($hh['household_id'])) ?></strong></td>
            <td><?= h($hh['household_name']) ?><small class="block muted"><?= h($hh['address']) ?></small></td>
            <td><?= h(ward_label($hh['ward_id'])) ?><small class="block muted"><?= h(($hh['route_code'] ?: 'No route') . ' · ' . ($hh['scp_name'] ?: 'No SCP')) ?></small></td>
            <td><?= h($hh['household_type']) ?><small class="block muted"><?= (int)$hh['members'] ?> members · <?= h($hh['collection_frequency']) ?></small></td>
            <td><small><?= h($hh['citizens'] ?: '—') ?></small></td>
            <td><?= (int)$hh['collected'] ?></td>
            <td><span class="status-pill <?= h(css_class($hh['status'])) ?>"><?= h($hh['status']) ?></span></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="household_id" value="<?= (int)$hh['household_id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
                <label>Name<input name="household_name" required value="<?= h($hh['household_name']) ?>"></label>
                <label>Address<input name="address" required value="<?= h($hh['address']) ?>"></label>
                <label>Ward<select name="ward_id"><?= ward_options($pdo, (int)$hh['ward_id']) ?></select></label>
                <label>Route<select name="route_id"><?= route_opts($routes, $hh['route_id']) ?></select></label>
                <label>Latitude<input name="latitude" value="<?= h($hh['latitude'] !== null ? $hh['latitude'] + 0 : '') ?>"></label>
                <label>Longitude<input name="longitude" value="<?= h($hh['longitude'] !== null ? $hh['longitude'] + 0 : '') ?>"></label>
                <label>Type<select name="household_type"><?= options(['Residential', 'Commercial'], $hh['household_type']) ?></select></label>
                <label>Members<input type="number" name="members" min="1" value="<?= (int)$hh['members'] ?>"></label>
                <label>Frequency<select name="collection_frequency"><?= options(FREQUENCIES, $hh['collection_frequency']) ?></select></label>
                <label>Status<select name="status"><?= options(['Active', 'Inactive'], $hh['status']) ?></select></label>
                <button class="btn btn-outline-green btn-xs">Save</button></form>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="link"><input type="hidden" name="household_id" value="<?= (int)$hh['household_id'] ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
                <label>Connect citizen (Citizen ID)<input name="citizen_code" required placeholder="CIT-0003"></label>
                <button class="btn btn-outline-green btn-xs">Connect</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">No households found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
