<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Collector']);

$pageTitle = 'My trips | GreenCity';
$q = $pdo->prepare("SELECT t.*, v.registration_no, a.assignment_date, a.status AS asg_status, b.batch_code, b.household_count, b.current_stage
                    FROM vehicle_trips t JOIN assignments a ON a.assignment_id = t.assignment_id JOIN vehicles v ON v.vehicle_id = t.vehicle_id
                    LEFT JOIN trip_batches tb ON tb.trip_id = t.trip_id LEFT JOIN waste_batches b ON b.batch_id = tb.batch_id
                    WHERE a.collector_id = ? ORDER BY t.started_at DESC");
$q->execute([user_id()]);
$rows = $q->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">COLLECTOR · MY TRIPS</div>
    <h1>My <em>trips</em></h1>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Trip</th><th>Vehicle</th><th>Origin → destination</th><th>Start / completion</th><th>Load</th><th>Waste Batch</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $t): ?>
          <tr>
            <td><strong><?= h(trip_code($t['trip_id'])) ?></strong><small class="block muted"><?= h(asg_code($t['assignment_id'])) ?></small></td>
            <td><?= h($t['registration_no']) ?></td>
            <td><?= h($t['origin_label']) ?><small class="block">→ <?= h($t['destination_label']) ?></small></td>
            <td><?= h(fmt_date($t['started_at'], 'd M Y, H:i')) ?><small class="block muted"><?= h(fmt_date($t['completed_at'], 'd M Y, H:i')) ?></small></td>
            <td><?= h(kg($t['load_kg'])) ?><small class="block muted"><?= (int)$t['household_count'] ?> households</small></td>
            <td><strong><?= h($t['batch_code']) ?></strong><small class="block muted"><?= h($t['current_stage']) ?></small></td>
            <td><span class="status-pill <?= h(css_class($t['status'])) ?>"><?= h($t['status']) ?></span></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="empty-state">No trips yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
