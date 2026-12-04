<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$u    = current_user();
$role = $u['role'];
$uid  = user_id();
$pageTitle = $role . ' dashboard | GreenCity';
$c = function (string $sql, array $args = []) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($args); return $q->fetchColumn(); };

if ($role === 'Citizen') {
    $hq = $pdo->prepare('SELECT h.*, r.route_code, r.route_name, s.scp_name FROM citizens c JOIN households h ON h.household_id = c.household_id
                         LEFT JOIN routes r ON r.route_id = h.route_id LEFT JOIN scps s ON s.scp_id = h.scp_id WHERE c.citizen_id = ?');
    $hq->execute([$uid]);
    $hh = $hq->fetch();
    $st = $pdo->prepare('SELECT * FROM reports WHERE citizen_id = ? ORDER BY created_at DESC');
    $st->execute([$uid]);
    $reports = $st->fetchAll();
    $resolved = count(array_filter($reports, fn($r) => $r['status'] === 'Resolved'));
    $next = null; $last = null;
    if ($hh && $hh['route_id']) {
        $days = WEEK_DAYS; $today = date('l');
        $sq = $pdo->prepare('SELECT * FROM schedules WHERE route_id = ?');
        $sq->execute([$hh['route_id']]);
        $best = 99;
        foreach ($sq->fetchAll() as $s) {
            $diff = (array_search($s['day_of_week'], $days, true) - array_search($today, $days, true) + 7) % 7;
            if ($diff === 0 && $s['end_time'] < date('H:i:s')) { $diff = 7; }
            if ($diff < $best) { $best = $diff; $next = $s + ['in_days' => $diff]; }
        }
        $lq = $pdo->prepare('SELECT * FROM collection_records WHERE household_id = ? ORDER BY collected_at DESC LIMIT 1');
        $lq->execute([$hh['household_id']]);
        $last = $lq->fetch();
    }
} elseif ($role === 'Collector') {
    $tq = $pdo->prepare("SELECT a.*, r.route_code, r.route_name, v.registration_no FROM assignments a JOIN routes r ON r.route_id = a.route_id JOIN vehicles v ON v.vehicle_id = a.vehicle_id
                         WHERE a.collector_id = ? AND (a.status = 'In Progress' OR (a.assignment_date = CURDATE() AND a.status <> 'Cancelled')) ORDER BY FIELD(a.status,'In Progress','Assigned','Completed','Verified') LIMIT 1");
    $tq->execute([$uid]);
    $today = $tq->fetch();
    $me = $pdo->prepare('SELECT c.*, s.full_name AS supervisor, v.registration_no FROM collectors c LEFT JOIN supervisors s ON s.supervisor_id = c.supervisor_id LEFT JOIN vehicles v ON v.assigned_collector_id = c.collector_id WHERE c.collector_id = ?');
    $me->execute([$uid]);
    $me = $me->fetch();
    $k = [
        'collected' => (int)$c("SELECT COUNT(*) FROM collection_records WHERE collector_id = ? AND status = 'Collected'", [$uid]),
        'missed'    => (int)$c("SELECT COUNT(*) FROM collection_records WHERE collector_id = ? AND status = 'Not Collected'", [$uid]),
        'kg'        => (float)$c('SELECT COALESCE(SUM(quantity_kg),0) FROM collection_records WHERE collector_id = ?', [$uid]),
        'trips'     => (int)$c("SELECT COUNT(*) FROM vehicle_trips t JOIN assignments a ON a.assignment_id = t.assignment_id WHERE a.collector_id = ?", [$uid]),
    ];
} else {
    $scope = scope_wards($pdo);
    $sw = fn(string $col) => scope_sql($scope, $col);
    $k = [
        'asg_today'  => (int)$c("SELECT COUNT(*) FROM assignments a JOIN routes r ON r.route_id = a.route_id WHERE a.assignment_date = CURDATE() AND a.status <> 'Cancelled'" . $sw('r.ward_id')),
        'in_prog'    => (int)$c("SELECT COUNT(*) FROM assignments a JOIN routes r ON r.route_id = a.route_id WHERE a.status = 'In Progress'" . $sw('r.ward_id')),
        'to_verify'  => (int)$c("SELECT COUNT(*) FROM vehicle_trips t LEFT JOIN routes r ON r.route_id = t.origin_route_id WHERE t.status = 'Completed'" . ($scope === null ? '' : ' AND (t.origin_route_id IS NULL' . ($scope ? ' OR r.ward_id IN (' . implode(',', $scope) . ')' : '') . ')')),
        'issues'     => (int)$c("SELECT COUNT(*) FROM operation_issues i LEFT JOIN assignments a ON a.assignment_id = i.assignment_id LEFT JOIN routes r ON r.route_id = a.route_id WHERE i.status = 'Open'" . $sw('r.ward_id')),
        'missed'     => (int)$c("SELECT COUNT(*) FROM collection_records cr JOIN households h ON h.household_id = cr.household_id WHERE cr.status = 'Not Collected' AND DATE(cr.collected_at) = CURDATE()" . $sw('h.ward_id')),
        'collected'  => (float)$c("SELECT COALESCE(SUM(cr.quantity_kg),0) FROM collection_records cr JOIN households h ON h.household_id = cr.household_id WHERE DATE(cr.collected_at) = CURDATE()" . $sw('h.ward_id')),
        'v_avail'    => (int)$c("SELECT COUNT(*) FROM vehicles WHERE current_status = 'Available'"),
        'v_maint'    => (int)$c("SELECT COUNT(*) FROM vehicles WHERE current_status IN ('Under Maintenance','Out of Service')"),
        'complaints' => (int)$c("SELECT COUNT(*) FROM reports WHERE status <> 'Resolved'" . $sw('ward_id')),
        'households' => (int)$c("SELECT COUNT(*) FROM households WHERE status = 'Active'" . $sw('ward_id')),
        'at_scp'     => (float)$c("SELECT COALESCE(SUM(total_weight_kg),0) FROM waste_batches WHERE current_stage = 'At SCP'" . $sw('ward_id')),
        'disposed'   => (float)$c("SELECT COALESCE(SUM(quantity_kg),0) FROM disposal_records WHERE status = 'Disposed'"),
    ];
    if ($role === 'Admin') {
        $k += [
            'citizens' => (int)$c('SELECT COUNT(*) FROM citizens'), 'collectors' => (int)$c('SELECT COUNT(*) FROM collectors'),
            'supervisors' => (int)$c('SELECT COUNT(*) FROM supervisors'), 'apps' => (int)$c("SELECT COUNT(*) FROM staff_applications WHERE application_status = 'Pending'"),
        ];
    }
    $wr = $pdo->query("SELECT w.ward_id, COALESCE(SUM(cr.quantity_kg),0) AS total FROM wards w
                       LEFT JOIN households h ON h.ward_id = w.ward_id LEFT JOIN collection_records cr ON cr.household_id = h.household_id AND cr.status = 'Collected'
                       WHERE 1=1" . $sw('w.ward_id') . " GROUP BY w.ward_id ORDER BY w.ward_id")->fetchAll();
    $stage = [];
    foreach (BATCH_STAGES as $s) { $stage[$s] = 0; }
    foreach ($pdo->query('SELECT current_stage, COUNT(*) n FROM waste_batches WHERE 1=1' . $sw('ward_id') . ' GROUP BY current_stage') as $r) { $stage[$r['current_stage']] = (int)$r['n']; }
}

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="dash-head">
      <div>
        <div class="eyebrow"><?= h(strtoupper($role)) ?> PORTAL</div>
        <h1>Welcome, <em><?= h($u['name']) ?></em></h1>
        <p class="muted">You are logged in as <span class="role-tag role-<?= h(strtolower($role)) ?>"><?= h($role) ?></span> · <?= h(display_id($role, $uid)) ?></p>
      </div>
      <a class="btn btn-outline-green" href="profile.php">My profile</a>
    </div>

<?php if ($role === 'Citizen'): ?>
    <div class="stats-grid three">
      <div class="stat-card"><span>Complaints submitted</span><strong><?= count($reports) ?></strong></div>
      <div class="stat-card"><span>Resolved</span><strong><?= $resolved ?></strong></div>
      <div class="stat-card"><span>Not resolved yet</span><strong><?= count($reports) - $resolved ?></strong></div>
    </div>
    <div class="panel-grid">
      <div class="panel">
        <h3>My household</h3>
        <?php if ($hh): ?>
          <dl class="kv">
            <dt>Household ID</dt><dd><strong><?= h(hh_code($hh['household_id'])) ?></strong> · <?= h($hh['household_name']) ?></dd>
            <dt>Ward / route</dt><dd><?= h(ward_label($hh['ward_id'])) ?> · <?= h($hh['route_code'] ?: 'Route not assigned yet') ?></dd>
            <dt>Assigned SCP</dt><dd><?= h($hh['scp_name'] ?: '—') ?></dd>
            <dt>Last collection</dt><dd><?= $last ? h(fmt_date($last['collected_at'], 'd M Y, H:i') . ' · ' . $last['status'] . ' · ' . kg($last['quantity_kg'])) : '—' ?></dd>
          </dl>
          <a class="text-link" href="household.php">Manage household →</a>
        <?php else: ?>
          <p class="muted">You have not registered a household yet.</p><a class="btn btn-green btn-small" href="household.php">Register household →</a>
        <?php endif; ?>
      </div>
      <div class="panel">
        <h3>Next collection</h3>
        <?php if ($next): ?>
          <p><strong><?= h($next['day_of_week']) ?></strong> <?= $next['in_days'] === 0 ? '(today)' : '(in ' . (int)$next['in_days'] . ' day' . ($next['in_days'] > 1 ? 's' : '') . ')' ?>, <?= h(substr($next['start_time'], 0, 5) . ' – ' . substr($next['end_time'], 0, 5)) ?> · <?= h($next['waste_type']) ?></p>
        <?php else: ?><p class="muted">No schedule available yet.</p><?php endif; ?>
        <a class="text-link" href="schedule.php">Full schedule →</a>
      </div>
    </div>
    <div class="section-heading compact">
      <h2>Your <em>complaints</em></h2>
      <a class="btn btn-green btn-small" href="report.php">Report an issue →</a>
    </div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Complaint No.</th><th>Issue</th><th>Ward / area / road</th><th>Date</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($reports, 0, 8) as $r): ?>
          <tr><td><strong><?= h(ref_code((int)$r['report_id'])) ?></strong></td><td><?= h($r['issue_type']) ?></td>
            <td><?= h(ward_label($r['ward_id'])) ?><small class="block muted"><?= h($r['area_road']) ?></small></td><td><?= h(fmt_date($r['created_at'])) ?></td>
            <td><span class="status-pill <?= h(css_class($r['status'])) ?>"><?= h($r['status']) ?></span></td></tr>
        <?php endforeach; ?>
        <?php if (!$reports): ?><tr><td colspan="5" class="empty-state">You have not submitted any complaint yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <div class="quick-actions"><a href="my_complaints.php">Track all complaints →</a><a href="notifications.php">Notifications →</a></div>

<?php elseif ($role === 'Collector'): ?>
    <div class="stats-grid">
      <div class="stat-card"><span>Households collected</span><strong><?= $k['collected'] ?></strong></div>
      <div class="stat-card"><span>Not collected</span><strong><?= $k['missed'] ?></strong></div>
      <div class="stat-card"><span>Waste collected</span><strong><?= number_format($k['kg'], 1) ?></strong><small>kg in total</small></div>
      <div class="stat-card"><span>Trips</span><strong><?= $k['trips'] ?></strong></div>
    </div>
    <div class="panel-grid">
      <div class="panel">
        <h3>Today</h3>
        <?php if ($today): ?>
          <dl class="kv"><dt>Assignment</dt><dd><?= h(asg_code($today['assignment_id'])) ?> · <span class="status-pill <?= h(css_class($today['status'])) ?>"><?= h($today['status']) ?></span></dd>
            <dt>Route</dt><dd><?= h($today['route_code'] . ' – ' . $today['route_name']) ?></dd><dt>Vehicle</dt><dd><?= h($today['registration_no']) ?></dd></dl>
          <a class="btn btn-green btn-small" href="collection.php">Open my collection →</a>
        <?php else: ?><p class="muted">No assignment for today. You cannot start work without an assigned route and vehicle.</p><?php endif; ?>
      </div>
      <div class="panel">
        <h3>My details</h3>
        <dl class="kv"><dt>Employee ID</dt><dd><?= h($me['employee_id']) ?></dd><dt>Ward</dt><dd><?= $me['ward_id'] ? h(ward_label($me['ward_id'])) : '—' ?></dd>
          <dt>Supervisor</dt><dd><?= h($me['supervisor'] ?: '—') ?></dd><dt>Default vehicle</dt><dd><?= h($me['registration_no'] ?: '—') ?></dd></dl>
      </div>
    </div>
    <div class="quick-actions"><a href="collection.php">My route &amp; households →</a><a href="my_trips.php">My trips →</a><a href="notifications.php">Notifications →</a></div>

<?php else: ?>
    <div class="stats-grid">
      <div class="stat-card"><span>Assignments today</span><strong><?= $k['asg_today'] ?></strong><small><?= $k['in_prog'] ?> in progress</small></div>
      <div class="stat-card"><span>Trips to verify</span><strong><?= $k['to_verify'] ?></strong></div>
      <div class="stat-card"><span>Open problems</span><strong><?= $k['issues'] ?></strong><small><?= $k['missed'] ?> missed today</small></div>
      <div class="stat-card"><span>Collected today</span><strong><?= number_format($k['collected'], 1) ?></strong><small>kg</small></div>
    </div>
    <div class="stats-grid">
      <div class="stat-card"><span>Active households</span><strong><?= $k['households'] ?></strong></div>
      <div class="stat-card"><span>Waiting at SCPs</span><strong><?= number_format($k['at_scp'], 1) ?></strong><small>kg</small></div>
      <div class="stat-card"><span>Vehicles available</span><strong><?= $k['v_avail'] ?></strong><small><?= $k['v_maint'] ?> in maintenance / out of service</small></div>
      <div class="stat-card"><span>Open complaints</span><strong><?= $k['complaints'] ?></strong></div>
    </div>
    <?php if ($role === 'Admin'): ?>
    <div class="stats-grid">
      <div class="stat-card"><span>Citizens</span><strong><?= $k['citizens'] ?></strong></div>
      <div class="stat-card"><span>Collectors</span><strong><?= $k['collectors'] ?></strong></div>
      <div class="stat-card"><span>Supervisors</span><strong><?= $k['supervisors'] ?></strong></div>
      <div class="stat-card"><span>Applications waiting</span><strong><?= $k['apps'] ?></strong></div>
    </div>
    <?php endif; ?>
    <div class="quick-actions">
      <a href="assignments.php">Assignments →</a><a href="monitoring.php">Route monitoring →</a><a href="transport.php">SCP → Transfer → Landfill →</a>
      <a href="trips.php?status=Completed">Verify trips →</a><a href="issues.php">Problems →</a>
      <?php if ($role === 'Admin'): ?><a href="analytics.php">Reports &amp; analytics →</a><a href="waste_history.php">Waste movement history →</a><?php endif; ?>
    </div>
    <div class="chart-grid">
      <div class="chart-card">
        <div class="chart-head"><h3>Waste batches by stage</h3><button class="btn btn-outline-green btn-xs" type="button" data-download>Download PNG</button></div>
        <canvas class="hchart" data-title="Waste batches by stage" data-labels="<?= h(json_encode(array_keys($stage))) ?>" data-values="<?= h(json_encode(array_values($stage))) ?>"></canvas>
      </div>
      <div class="chart-card">
        <div class="chart-head"><h3>Ward-wise waste collected (kg)</h3><button class="btn btn-outline-green btn-xs" type="button" data-download>Download PNG</button></div>
        <canvas class="hchart" data-title="Ward-wise waste collected" data-labels="<?= h(json_encode(array_map(fn($r) => ward_label($r['ward_id']), $wr))) ?>" data-values="<?= h(json_encode(array_map(fn($r) => round((float)$r['total'], 1), $wr))) ?>"></canvas>
      </div>
    </div>
<?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
