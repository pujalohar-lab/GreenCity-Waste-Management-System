<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Supervisor']);

$pageTitle = 'Vehicles | GreenCity';
$rows = $pdo->query('SELECT v.*, c.full_name AS collector FROM vehicles v LEFT JOIN collectors c ON c.collector_id = v.assigned_collector_id ORDER BY v.vehicle_type, v.registration_no')->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">SUPERVISOR · VEHICLES</div>
    <h1>Vehicle <em>status</em></h1>
    <p class="muted">Small vehicles collect from households and deliver to SCPs. Large vehicles carry waste from SCPs to transfer stations and landfills. Breakdowns and replacements are handled on the Maintenance and Assignments pages.</p>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Vehicle ID</th><th>Registration / model</th><th>Type</th><th>Capacity</th><th>Driver</th><th>Ward</th><th>Maintenance</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $v): ?>
          <tr><td><strong><?= h(veh_code($v['vehicle_id'])) ?></strong></td><td><?= h($v['registration_no']) ?><small class="block muted"><?= h($v['vehicle_model'] . ' · ' . $v['fuel_type']) ?></small></td>
            <td><?= h($v['vehicle_type']) ?></td><td><?= h(kg($v['max_capacity_kg'])) ?></td><td><?= h($v['collector'] ?: ($v['driver_name'] ?: '—')) ?></td>
            <td><?= $v['ward_id'] ? h(ward_label($v['ward_id'])) : '—' ?></td>
            <td><small class="block">Last: <?= h(fmt_date($v['last_maintenance_date'])) ?></small><small class="block muted">Next: <?= h(fmt_date($v['next_maintenance_date'])) ?></small></td>
            <td><span class="status-pill <?= h(css_class($v['current_status'])) ?>"><?= h($v['current_status']) ?></span></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">No vehicles registered.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
