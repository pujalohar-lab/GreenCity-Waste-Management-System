<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Problems & missed collections | GreenCity';
$scope = scope_wards($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    run_flow($pdo, function () use ($pdo) {
        $id = (int)($_POST['issue_id'] ?? 0);
        $res = trim($_POST['resolution'] ?? '');
        if ($res === '') { fail('Write how the problem was handled.'); }
        $i = fetch_one($pdo, 'SELECT i.*, r.ward_id FROM operation_issues i LEFT JOIN assignments a ON a.assignment_id = i.assignment_id LEFT JOIN routes r ON r.route_id = a.route_id WHERE i.issue_id = ? FOR UPDATE', [$id]);
        if (!$i || $i['status'] !== 'Open') { fail('Only open problems can be resolved.'); }
        if ($i['ward_id']) { check_scope_ward($pdo, (int)$i['ward_id']); }
        $pdo->prepare("UPDATE operation_issues SET status = 'Resolved', resolution = ?, resolved_role = ?, resolved_by = ?, resolved_at = NOW() WHERE issue_id = ?")
            ->execute([$res, user_role(), user_id(), $id]);
        if ($i['collector_id']) { notify($pdo, 'Collector', (int)$i['collector_id'], 'Your reported problem #' . $id . ' was resolved: ' . $res); }
        if ($i['household_id'] && $i['issue_type'] === 'Missed collection') { notify_household($pdo, (int)$i['household_id'], 'Missed collection update: ' . $res); }
        log_activity($pdo, 'Problem resolved', '#' . $id . ' ' . $res);
        return 'Problem #' . $id . ' resolved.';
    });
    go('issues.php');
}

$f = $_GET['status'] ?? 'Open';
$sql = "SELECT i.*, r.route_code, r.ward_id, c.full_name AS collector
        FROM operation_issues i LEFT JOIN assignments a ON a.assignment_id = i.assignment_id
        LEFT JOIN routes r ON r.route_id = a.route_id LEFT JOIN collectors c ON c.collector_id = i.collector_id WHERE 1=1"
     . scope_sql($scope, 'r.ward_id');
$args = [];
if (in_array($f, ['Open', 'Resolved'], true)) { $sql .= ' AND i.status = ?'; $args[] = $f; }
$q = $pdo->prepare($sql . ' ORDER BY i.reported_at DESC LIMIT 200');
$q->execute($args);
$rows = $q->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · OPERATIONAL PROBLEMS</div>
    <h1>Problems &amp; <em>missed collections</em></h1>
    <form class="filter-bar" method="get"><select name="status"><?= options(['Open', 'Resolved', 'All'], $f) ?></select><button class="btn btn-green">Filter</button></form>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>#</th><th>Type</th><th>Description</th><th>Route / household</th><th>Reported by</th><th>Status / action</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $i): ?>
          <tr>
            <td>#<?= (int)$i['issue_id'] ?><small class="block muted"><?= h(fmt_date($i['reported_at'], 'd M, H:i')) ?></small></td>
            <td><strong><?= h($i['issue_type']) ?></strong></td>
            <td><?= h($i['description']) ?><?php if ($i['resolution']): ?><small class="block muted">Handled: <?= h($i['resolution']) ?> (<?= h(account_name($pdo, $i['resolved_role'], $i['resolved_by'])) ?>)</small><?php endif; ?></td>
            <td><?= h($i['route_code'] ?: '—') ?><small class="block muted"><?= $i['household_id'] ? h(hh_code($i['household_id'])) : '' ?></small></td>
            <td><?= h($i['collector'] ?: '—') ?></td>
            <td><span class="status-pill <?= h(css_class($i['status'])) ?>"><?= h($i['status']) ?></span>
              <?php if ($i['status'] === 'Open'): ?>
                <details class="edit-details"><summary>Resolve</summary>
                  <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="issue_id" value="<?= (int)$i['issue_id'] ?>">
                    <label>Action taken<input name="resolution" required maxlength="255" placeholder="e.g. Re-collection scheduled for tomorrow"></label>
                    <button class="btn btn-green btn-xs">Mark resolved</button></form></details>
              <?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="empty-state">No problems found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
