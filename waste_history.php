<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin', 'Supervisor']);

$pageTitle = 'Waste movement history | GreenCity';
$code = strtoupper(trim($_GET['batch'] ?? ''));
$fStage = $_GET['stage'] ?? '';
$fYear  = (int)($_GET['year'] ?? 0);      // 0 = all years
$fMonth = (int)($_GET['month'] ?? 0);     // 0 = all months
$scope = scope_wards($pdo);

$sql = 'SELECT b.*, r.route_code, s.scp_name, t.station_name, l.landfill_name FROM waste_batches b JOIN routes r ON r.route_id = b.route_id JOIN scps s ON s.scp_id = b.scp_id
        LEFT JOIN transfer_stations t ON t.station_id = b.station_id LEFT JOIN landfills l ON l.landfill_id = b.landfill_id WHERE 1=1' . scope_sql($scope, 'b.ward_id');
$args = [];
if ($code !== '') { $sql .= ' AND b.batch_code LIKE ?'; $args[] = "%{$code}%"; }
if (in_array($fStage, BATCH_STAGES, true)) { $sql .= ' AND b.current_stage = ?'; $args[] = $fStage; }
if ($fYear >= 2000 && $fYear <= 2100) { $sql .= ' AND YEAR(b.created_at) = ?'; $args[] = $fYear; }
if ($fMonth >= 1 && $fMonth <= 12) { $sql .= ' AND MONTH(b.created_at) = ?'; $args[] = $fMonth; }
$histYears = $pdo->query('SELECT DISTINCT YEAR(created_at) FROM waste_batches ORDER BY 1 DESC')->fetchAll(PDO::FETCH_COLUMN);
$q = $pdo->prepare($sql . ' ORDER BY b.created_at DESC, b.batch_id DESC LIMIT 500');
$q->execute($args);
$batches = $q->fetchAll();

$detail = null; $events = [];
if ($code !== '' && count($batches) === 1) {
    $detail = $batches[0];
    $id = (int)$detail['batch_id'];
    $ev = function (string $sql) use ($pdo, $id) { $s = $pdo->prepare($sql); $s->execute([$id]); return $s->fetchAll(); };
    foreach ($ev("SELECT cr.collected_at t, CONCAT(h.household_name, ' (HH-', LPAD(h.household_id,5,'0'), ') ', cr.status, ' – ', cr.quantity_kg, ' kg', IFNULL(CONCAT(' · ', cr.reason), '')) d, CONCAT('Collector ', c.full_name) who
                  FROM collection_records cr JOIN households h ON h.household_id = cr.household_id JOIN collectors c ON c.collector_id = cr.collector_id WHERE cr.batch_id = ?") as $e) { $events[] = ['1 Household collection'] + $e; }
    foreach ($ev("SELECT t.started_at, t.completed_at, t.trip_id, t.trip_type, t.origin_label, t.destination_label, v.registration_no, tb.quantity_kg, t.status, t.verified_at
                  FROM trip_batches tb JOIN vehicle_trips t ON t.trip_id = tb.trip_id JOIN vehicles v ON v.vehicle_id = t.vehicle_id WHERE tb.batch_id = ?") as $t) {
        $events[] = ['2 Trip started', 't' => $t['started_at'], 'd' => trip_code($t['trip_id']) . ' ' . $t['trip_type'] . ': ' . $t['origin_label'] . ' → ' . $t['destination_label'], 'who' => $t['registration_no']];
        if ($t['completed_at']) { $events[] = ['3 Trip completed', 't' => $t['completed_at'], 'd' => trip_code($t['trip_id']) . ' unloaded ' . kg($t['quantity_kg']) . ' · ' . $t['status'], 'who' => $t['registration_no']]; }
        if ($t['verified_at']) { $events[] = ['4 Trip verified', 't' => $t['verified_at'], 'd' => trip_code($t['trip_id']) . ' verified by supervisor', 'who' => '']; }
    }
    foreach ($ev("SELECT r.recorded_at t, CONCAT('SCP ', s.scp_name, ' – ', r.movement, ' ', r.quantity_kg, ' kg') d, r.recorded_role who FROM scp_records r JOIN scps s ON s.scp_id = r.scp_id WHERE r.batch_id = ?") as $e) { $events[] = ['5 SCP record'] + $e; }
    foreach ($ev("SELECT r.recorded_at t, CONCAT('Transfer station ', s.station_name, ' – ', r.movement, ' ', r.quantity_kg, ' kg') d, r.recorded_role who FROM transfer_records r JOIN transfer_stations s ON s.station_id = r.station_id WHERE r.batch_id = ?") as $e) { $events[] = ['6 Transfer record'] + $e; }
    foreach ($ev("SELECT d.received_at t, CONCAT('Landfill ', l.landfill_name, ' – received ', d.quantity_kg, ' kg') d, d.recorded_role who FROM disposal_records d JOIN landfills l ON l.landfill_id = d.landfill_id WHERE d.batch_id = ?") as $e) { $events[] = ['7 Landfill received'] + $e; }
    if ($detail['disposed_at']) { $events[] = ['8 Final disposal', 't' => $detail['disposed_at'], 'd' => 'Final disposal recorded', 'who' => '']; }
    usort($events, fn($a, $b) => [$a['t'], $a[0]] <=> [$b['t'], $b[0]]);
}
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · WASTE MOVEMENT</div>
    <h1>Waste movement <em>history</em></h1>
    <p class="muted">Every Waste Batch ID follows the waste from household collection to final disposal. Search a batch to see its complete history.</p>
    <form class="filter-bar" method="get">
      <input name="batch" value="<?= h($code) ?>" placeholder="Waste Batch ID, e.g. WB-20261125-0004">
      <select name="stage"><option value="">All stages</option><?= options(BATCH_STAGES, $fStage) ?></select>
      <select name="year"><option value="0">All years</option><?php foreach ($histYears as $yy): ?><option value="<?= (int)$yy ?>"<?= $fYear === (int)$yy ? ' selected' : '' ?>><?= (int)$yy ?></option><?php endforeach; ?></select>
      <select name="month"><option value="0">All months</option><?php foreach (['January','February','March','April','May','June','July','August','September','October','November','December'] as $mi => $mn): ?><option value="<?= $mi + 1 ?>"<?= $fMonth === $mi + 1 ? ' selected' : '' ?>><?= $mn ?></option><?php endforeach; ?></select>
      <button class="btn btn-green">Search</button><a class="btn btn-outline-green" href="waste_history.php">Reset</a>
    </form>

    <?php if ($detail): ?>
      <div class="panel">
        <h3><?= h($detail['batch_code']) ?> <span class="status-pill <?= h(css_class($detail['current_stage'])) ?>"><?= h($detail['current_stage']) ?></span></h3>
        <?php $idx = array_search($detail['current_stage'], BATCH_STAGES, true); ?>
        <div class="flow"><?php foreach (['Household', 'Small vehicle', 'SCP', 'Large vehicle', 'Transfer station', 'Large vehicle', 'Landfill', 'Disposed'] as $i => $s): ?><span class="<?= $i <= $idx + 1 ? 'done' : '' ?>"><?= h($s) ?></span><?= $i < 7 ? '<i>→</i>' : '' ?><?php endforeach; ?></div>
        <dl class="kv"><dt>Route / ward</dt><dd><?= h($detail['route_code'] . ' · ' . ward_label($detail['ward_id'])) ?></dd><dt>Waste type</dt><dd><?= h($detail['waste_type']) ?></dd>
          <dt>Households (quantity)</dt><dd><?= (int)$detail['household_count'] ?></dd><dt>Weight</dt><dd><?= h(kg($detail['total_weight_kg'])) ?></dd>
          <dt>SCP → station → landfill</dt><dd><?= h($detail['scp_name'] . ' → ' . ($detail['station_name'] ?: '…') . ' → ' . ($detail['landfill_name'] ?: '…')) ?></dd></dl>
      </div>
      <h2 class="section-subtitle">Timeline</h2>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Time</th><th>Stage</th><th>Details</th><th>By / vehicle</th></tr></thead><tbody>
        <?php foreach ($events as $e): ?><tr><td><?= h(fmt_date($e['t'], 'd M Y, H:i:s')) ?></td><td><strong><?= h(substr($e[0], 2)) ?></strong></td><td><?= h($e['d']) ?></td><td><?= h($e['who']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table wide">
          <thead><tr><th>Waste Batch ID</th><th>Route / ward</th><th>Households</th><th>Weight</th><th>SCP → station → landfill</th><th>Created</th><th>Stage</th></tr></thead>
          <tbody>
          <?php foreach ($batches as $b): ?>
            <tr><td><a class="text-link" href="waste_history.php?batch=<?= h(urlencode($b['batch_code'])) ?>"><strong><?= h($b['batch_code']) ?></strong></a></td>
              <td><?= h($b['route_code']) ?><small class="block muted"><?= h(ward_label($b['ward_id'])) ?></small></td><td><?= (int)$b['household_count'] ?></td><td><?= h(kg($b['total_weight_kg'])) ?></td>
              <td><small><?= h($b['scp_name'] . ' → ' . ($b['station_name'] ?: '…') . ' → ' . ($b['landfill_name'] ?: '…')) ?></small></td>
              <td><?= h(fmt_date($b['created_at'], 'd M Y, H:i')) ?></td><td><span class="status-pill <?= h(css_class($b['current_stage'])) ?>"><?= h($b['current_stage']) ?></span></td></tr>
          <?php endforeach; ?>
          <?php if (!$batches): ?><tr><td colspan="7" class="empty-state">No waste batches found.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
