<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Route monitoring | GreenCity';
$scope = scope_wards($pdo);
$date = $_GET['date'] ?? date('Y-m-d');
if (!DateTime::createFromFormat('Y-m-d', $date)) { $date = date('Y-m-d'); }
$routeId = (int)($_GET['route'] ?? 0);

$q = $pdo->prepare("SELECT r.*, w.ward_name, s.scp_name,
                           (SELECT COUNT(*) FROM households h WHERE h.route_id = r.route_id AND h.status = 'Active') AS hh,
                           a.assignment_id, a.status AS asg_status, c.full_name AS collector, v.registration_no,
                           (SELECT COUNT(*) FROM collection_records cr WHERE cr.assignment_id = a.assignment_id AND cr.status = 'Collected') AS collected,
                           (SELECT COUNT(*) FROM collection_records cr WHERE cr.assignment_id = a.assignment_id AND cr.status = 'Not Collected') AS missed,
                           (SELECT COALESCE(SUM(cr.quantity_kg),0) FROM collection_records cr WHERE cr.assignment_id = a.assignment_id) AS kg
                    FROM routes r JOIN wards w ON w.ward_id = r.ward_id JOIN scps s ON s.scp_id = r.scp_id
                    LEFT JOIN assignments a ON a.route_id = r.route_id AND a.assignment_date = ? AND a.status <> 'Cancelled'
                    LEFT JOIN collectors c ON c.collector_id = a.collector_id LEFT JOIN vehicles v ON v.vehicle_id = a.vehicle_id
                    WHERE r.is_active = 1" . scope_sql($scope, 'r.ward_id') . " ORDER BY r.ward_id, r.route_code");
$q->execute([$date]);
$routes = $q->fetchAll();

$detail = [];
$selected = null;
foreach ($routes as $r) { if ((int)$r['route_id'] === $routeId) { $selected = $r; } }
if ($selected) {
    $d = $pdo->prepare("SELECT h.*, cr.status AS col_status, cr.quantity_kg, cr.collected_at, cr.reason,
                               (SELECT MAX(x.collected_at) FROM collection_records x WHERE x.household_id = h.household_id AND x.status = 'Collected') AS last_collected
                        FROM households h LEFT JOIN collection_records cr ON cr.household_id = h.household_id AND cr.assignment_id <=> ?
                        WHERE h.route_id = ? ORDER BY h.household_id");
    $d->execute([$selected['assignment_id'], $routeId]);
    $detail = $d->fetchAll();
}
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · ROUTE MONITORING</div>
    <h1>Collection <em>progress</em></h1>
    <form class="filter-bar" method="get">
      <input type="date" name="date" value="<?= h($date) ?>"><button class="btn btn-green">Show</button><a class="btn btn-outline-green" href="monitoring.php">Today</a>
    </form>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Route</th><th>Ward / SCP</th><th>Collector &amp; vehicle</th><th>Collected</th><th>Missed</th><th>Waste</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($routes as $r): $pct = $r['hh'] ? round(($r['collected'] + $r['missed']) * 100 / $r['hh']) : 0; ?>
          <tr>
            <td><strong><?= h($r['route_code']) ?></strong><small class="block muted"><?= h($r['route_name']) ?> · <?= (int)$r['hh'] ?> households</small></td>
            <td><?= h(ward_label($r['ward_id']) . ' – ' . $r['ward_name']) ?><small class="block muted"><?= h($r['scp_name']) ?></small></td>
            <td><?= $r['assignment_id'] ? h($r['collector']) . '<small class="block muted">' . h($r['registration_no']) . '</small>' : '<span class="muted">Not assigned</span>' ?></td>
            <td><?= (int)$r['collected'] ?><div class="progress"><span style="width:<?= min(100, $pct) ?>%"></span></div></td>
            <td><?= (int)$r['missed'] ?></td>
            <td><?= h(kg($r['kg'])) ?></td>
            <td><?php if ($r['assignment_id']): ?><span class="status-pill <?= h(css_class($r['asg_status'])) ?>"><?= h($r['asg_status']) ?></span><?php else: ?>—<?php endif; ?></td>
            <td><a class="text-link" href="monitoring.php?<?= h(http_build_query(['date' => $date, 'route' => $r['route_id']])) ?>">Households →</a></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$routes): ?><tr><td colspan="8" class="empty-state">No routes in your wards.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if ($selected): ?>
    <h2 class="section-subtitle">Households on <?= h($selected['route_code']) ?> · <?= h(fmt_date($date)) ?></h2>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Household</th><th>Address</th><th>Status (<?= h(fmt_date($date)) ?>)</th><th>Quantity</th><th>Last collected</th></tr></thead>
        <tbody>
        <?php foreach ($detail as $d): ?>
          <tr><td><strong><?= h(hh_code($d['household_id'])) ?></strong><small class="block muted"><?= h($d['household_name']) ?> · <?= h($d['status']) ?></small></td><td><?= h($d['address']) ?></td>
            <td><?php if ($d['col_status']): ?><span class="status-pill <?= h(css_class($d['col_status'])) ?>"><?= h($d['col_status']) ?></span><small class="block muted"><?= h(fmt_date($d['collected_at'], 'H:i')) ?> <?= h($d['reason'] ?? '') ?></small><?php else: ?><span class="muted">Not marked</span><?php endif; ?></td>
            <td><?= $d['col_status'] ? h(kg($d['quantity_kg'])) : '—' ?></td><td><?= h(fmt_date($d['last_collected'], 'd M Y, H:i')) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$detail): ?><tr><td colspan="5" class="empty-state">No households on this route.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
