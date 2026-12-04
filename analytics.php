<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Reports & analytics | GreenCity';
$period = $_GET['period'] ?? 'month';
$presets = ['today' => [date('Y-m-d'), date('Y-m-d')], 'week' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
            'month' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')]];
[$from, $to] = $presets[$period] ?? [$_GET['from'] ?? date('Y-m-01'), $_GET['to'] ?? date('Y-m-d')];
if (!DateTime::createFromFormat('Y-m-d', $from) || !DateTime::createFromFormat('Y-m-d', $to) || $from > $to) { [$from, $to] = $presets['month']; $period = 'month'; }
$P = [$from, $to];
$all = function (string $sql, array $args = []) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($args); return $q->fetchAll(); };
$one = function (string $sql, array $args = []) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($args); return $q->fetchColumn(); };
$D = 'BETWEEN ? AND ?';

$tot = [
    'households' => (int)$one("SELECT COUNT(*) FROM households WHERE status = 'Active'"),
    'collected'  => (float)$one("SELECT COALESCE(SUM(quantity_kg),0) FROM collection_records WHERE status = 'Collected' AND DATE(collected_at) {$D}", $P),
    'transported'=> (float)$one("SELECT COALESCE(SUM(load_kg),0) FROM vehicle_trips WHERE trip_type <> 'Household to SCP' AND status <> 'On Trip' AND DATE(started_at) {$D}", $P),
    'disposed'   => (float)$one("SELECT COALESCE(SUM(quantity_kg),0) FROM disposal_records WHERE status = 'Disposed' AND disposal_date {$D}", $P),
    'pending'    => (int)$one("SELECT COUNT(*) FROM reports WHERE status <> 'Resolved'"),
    'resolved'   => (int)$one("SELECT COUNT(*) FROM reports WHERE status = 'Resolved' AND DATE(resolved_at) {$D}", $P),
    'missed'     => (int)$one("SELECT COUNT(*) FROM collection_records WHERE status = 'Not Collected' AND DATE(collected_at) {$D}", $P),
];
$daily = $all("SELECT DATE(collected_at) d, SUM(status='Collected') ok, SUM(status='Not Collected') miss, SUM(quantity_kg) kg FROM collection_records WHERE DATE(collected_at) {$D} GROUP BY DATE(collected_at) ORDER BY d", $P);
$wards = $all("SELECT w.ward_id, w.ward_name, COUNT(cr.collection_id) n, COALESCE(SUM(cr.quantity_kg),0) kg FROM wards w
               LEFT JOIN households h ON h.ward_id = w.ward_id LEFT JOIN collection_records cr ON cr.household_id = h.household_id AND cr.status = 'Collected' AND DATE(cr.collected_at) {$D}
               GROUP BY w.ward_id ORDER BY w.ward_id", $P);
$routes = $all("SELECT r.route_code, r.route_name, r.ward_id, SUM(cr.status='Collected') ok, SUM(cr.status='Not Collected') miss, COALESCE(SUM(cr.quantity_kg),0) kg,
                       COUNT(DISTINCT a.assignment_id) trips
                FROM routes r JOIN assignments a ON a.route_id = r.route_id AND a.assignment_date {$D} LEFT JOIN collection_records cr ON cr.assignment_id = a.assignment_id
                GROUP BY r.route_id ORDER BY r.ward_id, r.route_code", $P);
$collectors = $all("SELECT c.collector_id, c.full_name, COUNT(DISTINCT a.assignment_id) asg, SUM(cr.status='Collected') ok, SUM(cr.status='Not Collected') miss, COALESCE(SUM(cr.quantity_kg),0) kg
                    FROM collectors c JOIN assignments a ON a.collector_id = c.collector_id AND a.assignment_date {$D} LEFT JOIN collection_records cr ON cr.assignment_id = a.assignment_id
                    GROUP BY c.collector_id ORDER BY kg DESC", $P);
$vehicles = $all("SELECT v.vehicle_id, v.registration_no, v.vehicle_type, v.max_capacity_kg, COUNT(t.trip_id) trips, COALESCE(SUM(t.load_kg),0) kg, COALESCE(AVG(t.load_kg / v.max_capacity_kg)*100,0) util,
                         (SELECT COALESCE(SUM(m.cost),0) FROM maintenance_records m WHERE m.vehicle_id = v.vehicle_id AND m.status = 'Completed' AND DATE(m.completed_at) {$D}) cost
                  FROM vehicles v LEFT JOIN vehicle_trips t ON t.vehicle_id = v.vehicle_id AND t.status <> 'On Trip' AND DATE(t.started_at) {$D}
                  GROUP BY v.vehicle_id ORDER BY v.vehicle_type, kg DESC", array_merge($P, $P));
$maint = $all("SELECT m.record_type, COUNT(*) n, SUM(m.status = 'Completed') done, COALESCE(SUM(m.cost),0) cost FROM maintenance_records m WHERE DATE(m.reported_at) {$D} GROUP BY m.record_type", $P);
$scps = $all("SELECT s.scp_name, s.ward_id, s.current_load_kg, s.capacity_kg,
                     COALESCE(SUM(CASE WHEN r.movement='Received' THEN r.quantity_kg END),0) rec, COALESCE(SUM(CASE WHEN r.movement='Dispatched' THEN r.quantity_kg END),0) dis
              FROM scps s LEFT JOIN scp_records r ON r.scp_id = s.scp_id AND DATE(r.recorded_at) {$D} GROUP BY s.scp_id ORDER BY s.ward_id", $P);
$stations = $all("SELECT t.station_name, t.current_load_kg, t.capacity_kg,
                         COALESCE(SUM(CASE WHEN r.movement='Received' THEN r.quantity_kg END),0) rec, COALESCE(SUM(CASE WHEN r.movement='Dispatched' THEN r.quantity_kg END),0) dis
                  FROM transfer_stations t LEFT JOIN transfer_records r ON r.station_id = t.station_id AND DATE(r.recorded_at) {$D} GROUP BY t.station_id", $P);
$landfills = $all("SELECT l.landfill_name, l.total_received_kg, l.capacity_kg, COUNT(d.disposal_id) n, COALESCE(SUM(d.quantity_kg),0) kg, SUM(d.status='Disposed') disposed
                   FROM landfills l LEFT JOIN disposal_records d ON d.landfill_id = l.landfill_id AND DATE(d.received_at) {$D} GROUP BY l.landfill_id", $P);
$missed = $all("SELECT cr.collected_at, cr.reason, h.household_id, h.household_name, h.ward_id, c.full_name FROM collection_records cr JOIN households h ON h.household_id = cr.household_id
                JOIN collectors c ON c.collector_id = cr.collector_id WHERE cr.status = 'Not Collected' AND DATE(cr.collected_at) {$D} ORDER BY cr.collected_at DESC LIMIT 100", $P);
$compl = $all("SELECT status, COUNT(*) n FROM reports WHERE DATE(created_at) {$D} GROUP BY status", $P);

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="dash-head">
      <div><div class="eyebrow">ADMINISTRATOR · REPORTS</div><h1>Reports &amp; <em>analytics</em></h1>
            </div>
      <button class="btn btn-outline-green" type="button" onclick="window.print()">Print / save as PDF</button>
    </div>
    <?php require __DIR__ . '/includes/analytics_yearly.php'; ?>

    <h2 class="section-subtitle">Operational <em>reports</em></h2>
    <form class="filter-bar" method="get">
      <?php if (isset($_GET['year'])): ?><input type="hidden" name="year" value="<?= h((string)$_GET['year']) ?>"><?php endif; ?>
      <select name="period" onchange="this.form.submit()"><?= options(['today' => 'Daily (today)', 'week' => 'Weekly (last 7 days)', 'month' => 'Monthly (last 30 days)', 'custom' => 'Custom range'], $period, true) ?></select>
      <input type="date" name="from" value="<?= h($from) ?>"><input type="date" name="to" value="<?= h($to) ?>">
      <button class="btn btn-green">Apply</button>
    </form>

    <div class="stats-grid">
      <div class="stat-card"><span>Registered households</span><strong><?= $tot['households'] ?></strong></div>
      <div class="stat-card"><span>Total waste collected</span><strong><?= number_format($tot['collected'], 1) ?></strong><small>kg</small></div>
      <div class="stat-card"><span>Total waste transported</span><strong><?= number_format($tot['transported'], 1) ?></strong><small>kg (large vehicles)</small></div>
      <div class="stat-card"><span>Total waste disposed</span><strong><?= number_format($tot['disposed'], 1) ?></strong><small>kg</small></div>
    </div>
    <div class="stats-grid three">
      <div class="stat-card"><span>Pending complaints (all)</span><strong><?= $tot['pending'] ?></strong></div>
      <div class="stat-card"><span>Resolved</span><strong><?= $tot['resolved'] ?></strong></div>
      <div class="stat-card"><span>Missed household collections</span><strong><?= $tot['missed'] ?></strong></div>
    </div>

    <div class="chart-grid">
      <div class="chart-card"><div class="chart-head"><h3>Ward-wise waste collected (kg)</h3><button class="btn btn-outline-green btn-xs" type="button" data-download>Download PNG</button></div>
        <canvas class="hchart" data-title="Ward-wise collection" data-labels="<?= h(json_encode(array_map(fn($w) => ward_label($w['ward_id']), $wards))) ?>" data-values="<?= h(json_encode(array_map(fn($w) => round((float)$w['kg'], 1), $wards))) ?>"></canvas></div>
      <div class="chart-card"><div class="chart-head"><h3>Daily waste collected (kg)</h3><button class="btn btn-outline-green btn-xs" type="button" data-download>Download PNG</button></div>
        <canvas class="hchart" data-title="Daily collection" data-labels="<?= h(json_encode(array_map(fn($d) => fmt_date($d['d'], 'd M'), $daily))) ?>" data-values="<?= h(json_encode(array_map(fn($d) => round((float)$d['kg'], 1), $daily))) ?>"></canvas></div>
    </div>

    <?php
    function report_table(string $title, array $head, array $rows, callable $cells): void {
        echo '<h2 class="section-subtitle">' . h($title) . '</h2><div class="table-wrap"><table class="data-table"><thead><tr>';
        foreach ($head as $th) { echo '<th>' . h($th) . '</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) { echo '<tr>'; foreach ($cells($r) as $td) { echo '<td>' . h($td) . '</td>'; } echo '</tr>'; }
        if (!$rows) { echo '<tr><td colspan="' . count($head) . '" class="empty-state">No records in this period.</td></tr>'; }
        echo '</tbody></table></div>';
    }
    report_table('Daily report', ['Date', 'Collected households', 'Not collected', 'Waste (kg)'], $daily, fn($r) => [fmt_date($r['d'], 'D, d M Y'), (int)$r['ok'], (int)$r['miss'], number_format((float)$r['kg'], 1)]);
    report_table('Route-wise collection performance', ['Route', 'Ward', 'Trips', 'Collected', 'Missed', 'Success rate', 'Waste (kg)'], $routes,
        fn($r) => [$r['route_code'] . ' – ' . $r['route_name'], ward_label($r['ward_id']), (int)$r['trips'], (int)$r['ok'], (int)$r['miss'],
                   ((int)$r['ok'] + (int)$r['miss']) ? round($r['ok'] * 100 / ($r['ok'] + $r['miss'])) . '%' : '—', number_format((float)$r['kg'], 1)]);
    report_table('Collector-wise performance', ['Collector', 'Assignments', 'Collected', 'Missed', 'Waste (kg)'], $collectors,
        fn($r) => [display_id('Collector', (int)$r['collector_id']) . ' ' . $r['full_name'], (int)$r['asg'], (int)$r['ok'], (int)$r['miss'], number_format((float)$r['kg'], 1)]);
    report_table('Vehicle-wise performance', ['Vehicle', 'Type', 'Capacity', 'Trips', 'Waste carried (kg)', 'Avg. load', 'Repair cost (৳)'], $vehicles,
        fn($r) => [veh_code($r['vehicle_id']) . ' ' . $r['registration_no'], $r['vehicle_type'], kg($r['max_capacity_kg']), (int)$r['trips'], number_format((float)$r['kg'], 1), round((float)$r['util']) . '%', number_format((float)$r['cost'], 2)]);
    report_table('Vehicle maintenance report', ['Type', 'Records', 'Completed', 'Cost (৳)'], $maint, fn($r) => [$r['record_type'], (int)$r['n'], (int)$r['done'], number_format((float)$r['cost'], 2)]);
    report_table('SCP-wise waste quantity', ['SCP', 'Ward', 'Received (kg)', 'Dispatched (kg)', 'Current load / capacity'], $scps,
        fn($r) => [$r['scp_name'], ward_label($r['ward_id']), number_format((float)$r['rec'], 1), number_format((float)$r['dis'], 1), kg($r['current_load_kg']) . ' / ' . kg($r['capacity_kg'])]);
    report_table('Transfer station records', ['Transfer station', 'Received (kg)', 'Dispatched (kg)', 'Current load / capacity'], $stations,
        fn($r) => [$r['station_name'], number_format((float)$r['rec'], 1), number_format((float)$r['dis'], 1), kg($r['current_load_kg']) . ' / ' . kg($r['capacity_kg'])]);
    report_table('Landfill disposal records', ['Landfill', 'Batches received', 'Received (kg)', 'Finally disposed', 'Total / capacity'], $landfills,
        fn($r) => [$r['landfill_name'], (int)$r['n'], number_format((float)$r['kg'], 1), (int)$r['disposed'], kg($r['total_received_kg']) . ' / ' . kg($r['capacity_kg'])]);
    report_table('Complaints submitted in period', ['Status', 'Complaints'], $compl, fn($r) => [$r['status'], (int)$r['n']]);
    report_table('Missed household collections', ['Date', 'Household', 'Ward', 'Collector', 'Reason'], $missed,
        fn($r) => [fmt_date($r['collected_at'], 'd M Y, H:i'), hh_code($r['household_id']) . ' ' . $r['household_name'], ward_label($r['ward_id']), $r['full_name'], $r['reason']]);
    ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
