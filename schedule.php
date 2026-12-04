<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Citizen']);

$pageTitle = 'Collection schedule | GreenCity';
$q = $pdo->prepare('SELECT h.household_id, h.household_name, h.collection_frequency, r.route_id, r.route_code, r.route_name, s.scp_name
                    FROM citizens c JOIN households h ON h.household_id = c.household_id
                    LEFT JOIN routes r ON r.route_id = h.route_id LEFT JOIN scps s ON s.scp_id = h.scp_id
                    WHERE c.citizen_id = ?');
$q->execute([user_id()]);
$hh = $q->fetch();
$rows = [];
if ($hh && $hh['route_id']) {
    $s = $pdo->prepare("SELECT * FROM schedules WHERE route_id = ? ORDER BY FIELD(day_of_week,'Saturday','Sunday','Monday','Tuesday','Wednesday','Thursday','Friday'), start_time");
    $s->execute([$hh['route_id']]);
    $rows = $s->fetchAll();
    $a = $pdo->prepare("SELECT a.assignment_date, a.status, col.full_name, v.registration_no FROM assignments a
                        JOIN collectors col ON col.collector_id = a.collector_id JOIN vehicles v ON v.vehicle_id = a.vehicle_id
                        WHERE a.route_id = ? AND a.assignment_date >= CURDATE() AND a.status <> 'Cancelled' ORDER BY a.assignment_date LIMIT 7");
    $a->execute([$hh['route_id']]);
    $upcoming = $a->fetchAll();
}
$today = date('l');
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">CITIZEN · COLLECTION SCHEDULE</div>
    <h1>Collection <em>schedule</em></h1>
<?php if (!$hh): ?>
    <div class="form-card" style="text-align:center"><h2>Register your household first</h2><p class="muted">The schedule depends on your household's collection route.</p><a class="btn btn-green" href="household.php">My household →</a></div>
<?php elseif (!$hh['route_id']): ?>
    <div class="notice">Household <?= h(hh_code($hh['household_id'])) ?> is not assigned to a collection route yet. The administrator will assign it soon.</div>
<?php else: ?>
    <p class="muted">Household <strong><?= h(hh_code($hh['household_id'])) ?></strong> · Route <strong><?= h($hh['route_code'] . ' – ' . $hh['route_name']) ?></strong> · SCP <?= h($hh['scp_name']) ?> · Frequency <?= h($hh['collection_frequency']) ?></p>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Day</th><th>Time</th><th>Waste type</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr><td><strong><?= h($r['day_of_week']) ?></strong><?= $r['day_of_week'] === $today ? ' <span class="status-pill active">Today</span>' : '' ?></td>
              <td><?= h(substr($r['start_time'], 0, 5) . ' – ' . substr($r['end_time'], 0, 5)) ?></td><td><?= h($r['waste_type']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="3" class="empty-state">No schedule has been set for this route yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <h2 class="section-subtitle">Upcoming collections on your route</h2>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Date</th><th>Collector</th><th>Vehicle</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($upcoming as $u): ?>
          <tr><td><?= h(fmt_date($u['assignment_date'], 'l, d M Y')) ?></td><td><?= h($u['full_name']) ?></td><td><?= h($u['registration_no']) ?></td>
              <td><span class="status-pill <?= h(css_class($u['status'])) ?>"><?= h($u['status']) ?></span></td></tr>
        <?php endforeach; ?>
        <?php if (!$upcoming): ?><tr><td colspan="4" class="empty-state">No upcoming collection has been assigned yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
<?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
