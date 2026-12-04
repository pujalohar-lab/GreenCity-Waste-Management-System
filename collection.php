<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Collector']);

$pageTitle = 'My collection | GreenCity';
$cid = user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $aid = (int)($_POST['assignment_id'] ?? 0);

    if ($action === 'start') {
        run_flow($pdo, fn() => start_collection($pdo, $aid, $cid, $_POST['waste_type'] ?? 'Mixed'));
    } elseif ($action === 'record') {
        run_flow($pdo, fn() => record_household($pdo, $aid, $cid, (int)($_POST['household_id'] ?? 0), $_POST['status'] ?? '',
                                                (float)($_POST['quantity_kg'] ?? 0), $_POST['waste_type'] ?? 'Mixed', trim($_POST['reason'] ?? '')));
    } elseif ($action === 'unload') {
        run_flow($pdo, fn() => unload_at_scp($pdo, $aid, $cid));
    } elseif ($action === 'problem') {
        if (!allowed($pdo, 'collector_report_problem')) { flash('Problem reporting is disabled by the administrator.', 'error'); go('collection.php'); }
        run_flow($pdo, function () use ($pdo, $aid, $cid) {
            $type = $_POST['issue_type'] ?? '';
            $desc = trim($_POST['description'] ?? '');
            if (!in_array($type, PROBLEM_TYPES, true) || $desc === '') { fail('Choose a problem type and describe it.'); }
            $a = collector_assignment($pdo, $aid, $cid);
            $hid = (int)($_POST['household_id'] ?? 0) ?: null;
            $pdo->prepare('INSERT INTO operation_issues (assignment_id, household_id, collector_id, issue_type, description, reported_at) VALUES (?, ?, ?, ?, ?, NOW())')
                ->execute([$aid, $hid, $cid, $type, $desc]);
            notify_ward_supervisors($pdo, (int)$a['ward_id'], "Problem on route {$a['route_code']}: {$type} – {$desc}");
            log_activity($pdo, 'Collection problem reported', asg_code($aid) . " {$type}");
            return 'Problem reported to your supervisor.';
        });
    } elseif ($action === 'breakdown') {
        run_flow($pdo, fn() => report_breakdown($pdo, (int)($_POST['vehicle_id'] ?? 0), 'Breakdown', trim($_POST['problem'] ?? '')));
    }
    go('collection.php');
}

/* The current job: a collection in progress, otherwise today's assignment */
$q = $pdo->prepare("SELECT a.*, r.route_code, r.route_name, r.ward_id, w.ward_name, s.scp_name, s.location AS scp_location,
                           v.registration_no, v.vehicle_model, v.max_capacity_kg, v.current_status AS vehicle_status
                    FROM assignments a JOIN routes r ON r.route_id = a.route_id JOIN wards w ON w.ward_id = r.ward_id
                    JOIN scps s ON s.scp_id = r.scp_id JOIN vehicles v ON v.vehicle_id = a.vehicle_id
                    WHERE a.collector_id = ? AND (a.status = 'In Progress' OR (a.status = 'Assigned' AND a.assignment_date = CURDATE()))
                    ORDER BY FIELD(a.status, 'In Progress', 'Assigned') LIMIT 1");
$q->execute([$cid]);
$job = $q->fetch();

$households = []; $trip = null; $done = 0;
if ($job) {
    $h = $pdo->prepare("SELECT h.*, c.status AS col_status, c.quantity_kg, c.reason, c.collected_at
                        FROM households h LEFT JOIN collection_records c ON c.household_id = h.household_id AND c.assignment_id = ?
                        WHERE h.route_id = ? AND h.status = 'Active' ORDER BY h.household_id");
    $h->execute([$job['assignment_id'], $job['route_id']]);
    $households = $h->fetchAll();
    $done = count(array_filter($households, fn($x) => $x['col_status'] !== null));
    $t = $pdo->prepare("SELECT t.*, b.batch_code FROM vehicle_trips t JOIN trip_batches tb ON tb.trip_id = t.trip_id JOIN waste_batches b ON b.batch_id = tb.batch_id
                        WHERE t.assignment_id = ? ORDER BY t.trip_id DESC LIMIT 1");
    $t->execute([$job['assignment_id']]);
    $trip = $t->fetch();
}
$up = $pdo->prepare("SELECT a.*, r.route_code, r.route_name, v.registration_no FROM assignments a JOIN routes r ON r.route_id = a.route_id JOIN vehicles v ON v.vehicle_id = a.vehicle_id
                     WHERE a.collector_id = ? AND a.status = 'Assigned' AND a.assignment_date > CURDATE() ORDER BY a.assignment_date");
$up->execute([$cid]);
$upcoming = $up->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">COLLECTOR · START COLLECTION</div>
    <h1>My <em>collection</em></h1>

<?php if (!$job): ?>
    <div class="form-card" style="text-align:center">
      <h2>No assignment for today</h2>
      <p class="muted">You cannot start work without an assigned route and vehicle. Your supervisor assigns them on the Assignments page.</p>
    </div>
<?php else:
    $stage = $job['status'] === 'Assigned' ? 0 : 1; ?>
    <div class="flow">
      <span class="done">Household</span><i>→</i><span class="<?= $stage ? 'done' : '' ?>">Small vehicle</span><i>→</i><span>SCP</span><i>→</i><span>Large vehicle</span><i>→</i><span>Transfer station</span><i>→</i><span>Landfill</span>
    </div>
    <div class="panel-grid">
      <div class="panel">
        <h3>My route</h3>
        <dl class="kv">
          <dt>Assignment</dt><dd><strong><?= h(asg_code($job['assignment_id'])) ?></strong> · <?= h(fmt_date($job['assignment_date'])) ?> · <span class="status-pill <?= h(css_class($job['status'])) ?>"><?= h($job['status']) ?></span></dd>
          <dt>Route</dt><dd><?= h($job['route_code'] . ' – ' . $job['route_name']) ?></dd>
          <dt>Ward</dt><dd><?= h(ward_label($job['ward_id']) . ' – ' . $job['ward_name']) ?></dd>
          <dt>Unload at (SCP)</dt><dd><?= h($job['scp_name'] . ' · ' . $job['scp_location']) ?></dd>
          <dt>Households</dt><dd><?= $done ?> of <?= count($households) ?> marked</dd>
        </dl>
      </div>
      <div class="panel">
        <h3>My small vehicle</h3>
        <dl class="kv">
          <dt>Vehicle</dt><dd><strong><?= h($job['registration_no']) ?></strong> (<?= h(veh_code($job['vehicle_id'])) ?>) · <?= h($job['vehicle_model']) ?></dd>
          <dt>Status</dt><dd><span class="status-pill <?= h(css_class($job['vehicle_status'])) ?>"><?= h($job['vehicle_status']) ?></span></dd>
          <dt>Capacity</dt><dd><?= h(kg($job['max_capacity_kg'])) ?></dd>
          <?php if ($trip): $pct = min(100, round((float)$trip['load_kg'] * 100 / max(1, (float)$job['max_capacity_kg']))); ?>
          <dt>Current load</dt><dd><?= h(kg($trip['load_kg'])) ?> (<?= $pct ?>%)<div class="progress"><span style="width:<?= $pct ?>%"></span></div></dd>
          <dt>Waste Batch ID</dt><dd><strong><?= h($trip['batch_code']) ?></strong> · trip <?= h(trip_code($trip['trip_id'])) ?></dd>
          <?php endif; ?>
        </dl>
        <details class="edit-details"><summary>Report vehicle breakdown</summary>
          <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="breakdown"><input type="hidden" name="vehicle_id" value="<?= (int)$job['vehicle_id'] ?>">
            <label>What is wrong?<input name="problem" required maxlength="255"></label><button class="btn btn-outline-green btn-xs">Report breakdown</button></form>
        </details>
      </div>
    </div>

  <?php if ($job['status'] === 'Assigned'): ?>
    <div class="form-card add-bin">
      <h2>Start today's collection</h2>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="assignment_id" value="<?= (int)$job['assignment_id'] ?>">
        <label>Main waste type <select name="waste_type"><?= options(WASTE_TYPES, 'Mixed') ?></select></label>
        <button class="btn btn-green">Start collection →</button>
      </form>
    </div>
  <?php endif; ?>

    <h2 class="section-subtitle">Assigned households (<?= count($households) ?>)</h2>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Household</th><th>Address</th><th>Type / members</th><th>Status</th><th>Record collection</th></tr></thead>
        <tbody>
        <?php foreach ($households as $hh): ?>
          <tr>
            <td><strong><?= h(hh_code($hh['household_id'])) ?></strong><small class="block muted"><?= h($hh['household_name']) ?></small></td>
            <td><?= h($hh['address']) ?><?php if ($hh['latitude'] !== null): ?><small class="block muted"><?= h(($hh['latitude'] + 0) . ', ' . ($hh['longitude'] + 0)) ?></small><?php endif; ?></td>
            <td><?= h($hh['household_type']) ?><small class="block muted"><?= (int)$hh['members'] ?> members</small></td>
            <td><?php if ($hh['col_status']): ?><span class="status-pill <?= h(css_class($hh['col_status'])) ?>"><?= h($hh['col_status']) ?></span>
                  <small class="block muted"><?= h(fmt_date($hh['collected_at'], 'H:i')) ?> · <?= h(kg($hh['quantity_kg'])) ?><?= $hh['reason'] ? ' · ' . h($hh['reason']) : '' ?></small>
                <?php else: ?><span class="muted">Not marked</span><?php endif; ?></td>
            <td>
              <?php if ($job['status'] === 'In Progress' && !$hh['col_status']): ?>
                <form method="post" class="inline-form">
                  <?= csrf_field() ?><input type="hidden" name="action" value="record"><input type="hidden" name="assignment_id" value="<?= (int)$job['assignment_id'] ?>">
                  <input type="hidden" name="household_id" value="<?= (int)$hh['household_id'] ?>">
                  <input type="hidden" name="status" value="Collected">
                  <input type="number" name="quantity_kg" min="0.1" step="0.1" placeholder="kg" required aria-label="Quantity in kg">
                  <select name="waste_type"><?= options(WASTE_TYPES, 'Mixed') ?></select>
                  <button class="btn btn-green btn-xs">Collected</button>
                </form>
                <details class="edit-details"><summary>Not collected</summary>
                  <form method="post" class="edit-form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="record"><input type="hidden" name="assignment_id" value="<?= (int)$job['assignment_id'] ?>">
                    <input type="hidden" name="household_id" value="<?= (int)$hh['household_id'] ?>"><input type="hidden" name="status" value="Not Collected">
                    <label>Reason<input name="reason" required maxlength="200" placeholder="e.g. House locked, no waste out"></label>
                    <button class="btn btn-danger btn-xs">Mark not collected</button>
                  </form>
                </details>
              <?php elseif ($job['status'] === 'Assigned'): ?><span class="muted small">Start the collection first</span><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$households): ?><tr><td colspan="5" class="empty-state">No active households on this route.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>

  <?php if ($job['status'] === 'In Progress'): ?>
    <div class="panel-grid">
      <div class="panel">
        <h3>Transport to SCP and complete the trip</h3>
        <p class="muted">Allowed only after every household is marked. The load is recorded as received at <strong><?= h($job['scp_name']) ?></strong>.</p>
        <form method="post" onsubmit="return confirm('Unload at the SCP and complete this trip?')">
          <?= csrf_field() ?><input type="hidden" name="action" value="unload"><input type="hidden" name="assignment_id" value="<?= (int)$job['assignment_id'] ?>">
          <button class="btn btn-green" <?= $done < count($households) ? 'disabled title="Mark every household first"' : '' ?>>Record unloading at SCP →</button>
        </form>
      </div>
      <div class="panel">
        <h3>Report a collection problem</h3>
        <form method="post" class="edit-form">
          <?= csrf_field() ?><input type="hidden" name="action" value="problem"><input type="hidden" name="assignment_id" value="<?= (int)$job['assignment_id'] ?>">
          <label>Problem type<select name="issue_type"><?= options(PROBLEM_TYPES) ?></select></label>
          <label>Household (optional)<select name="household_id"><option value="0">—</option><?php foreach ($households as $hh): ?><option value="<?= (int)$hh['household_id'] ?>"><?= h(hh_code($hh['household_id'])) ?></option><?php endforeach; ?></select></label>
          <label>Description<input name="description" required maxlength="255"></label>
          <button class="btn btn-outline-green btn-xs">Send to supervisor</button>
        </form>
      </div>
    </div>
  <?php endif; ?>
<?php endif; ?>

    <h2 class="section-subtitle">Upcoming assignments</h2>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Assignment</th><th>Date</th><th>Route</th><th>Vehicle</th></tr></thead>
        <tbody>
        <?php foreach ($upcoming as $u): ?>
          <tr><td><?= h(asg_code($u['assignment_id'])) ?></td><td><?= h(fmt_date($u['assignment_date'], 'l, d M Y')) ?></td><td><?= h($u['route_code'] . ' – ' . $u['route_name']) ?></td><td><?= h($u['registration_no']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$upcoming): ?><tr><td colspan="4" class="empty-state">No upcoming assignments.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
