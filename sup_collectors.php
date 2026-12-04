<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Supervisor']);

$pageTitle = 'My collectors | GreenCity';
$scope = scope_wards($pdo);
$sql = "SELECT c.*, w.ward_name, v.registration_no,
               (SELECT a.status FROM assignments a WHERE a.collector_id = c.collector_id AND a.assignment_date = CURDATE() AND a.status <> 'Cancelled' LIMIT 1) AS today,
               (SELECT COUNT(*) FROM collection_records cr WHERE cr.collector_id = c.collector_id AND cr.status = 'Collected') AS collected,
               (SELECT COALESCE(SUM(cr.quantity_kg),0) FROM collection_records cr WHERE cr.collector_id = c.collector_id) AS kg
        FROM collectors c LEFT JOIN wards w ON w.ward_id = c.ward_id LEFT JOIN vehicles v ON v.assigned_collector_id = c.collector_id
        WHERE (c.supervisor_id = ?" . ($scope ? ' OR c.ward_id IN (' . implode(',', $scope) . ')' : '') . ') ORDER BY c.full_name';
$q = $pdo->prepare($sql);
$q->execute([user_id()]);
$rows = $q->fetchAll();
$wq = $pdo->prepare('SELECT w.ward_id, w.ward_name FROM supervisor_wards s JOIN wards w ON w.ward_id = s.ward_id WHERE s.supervisor_id = ? ORDER BY w.ward_id');
$wq->execute([user_id()]);
$wards = $wq->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">SUPERVISOR · COLLECTORS</div>
    <h1>My wards &amp; <em>collectors</em></h1>
    <p class="muted">Assigned wards: <?php foreach ($wards as $w): ?><span class="status-pill active"><?= h(ward_label($w['ward_id']) . ' – ' . $w['ward_name']) ?></span> <?php endforeach; ?><?= $wards ? '' : 'none yet' ?></p>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Collector ID</th><th>Name / employee ID</th><th>Phone / email</th><th>Ward</th><th>Default vehicle</th><th>Today</th><th>Performance</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $c): ?>
          <tr><td><strong><?= h(display_id('Collector', (int)$c['collector_id'])) ?></strong></td><td><?= h($c['full_name']) ?><small class="block muted"><?= h($c['employee_id']) ?></small></td>
            <td><?= h($c['phone']) ?><small class="block muted"><?= h($c['email']) ?></small></td><td><?= $c['ward_id'] ? h(ward_label($c['ward_id'])) : '—' ?></td>
            <td><?= h($c['registration_no'] ?: '—') ?></td><td><?= $c['today'] ? '<span class="status-pill ' . h(css_class($c['today'])) . '">' . h($c['today']) . '</span>' : '<span class="muted">Free</span>' ?></td>
            <td><?= (int)$c['collected'] ?> households<small class="block muted"><?= h(kg($c['kg'])) ?></small></td>
            <td><span class="status-pill <?= h(css_class($c['employment_status'])) ?>"><?= h($c['employment_status']) ?></span></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">No collectors are linked to you yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
