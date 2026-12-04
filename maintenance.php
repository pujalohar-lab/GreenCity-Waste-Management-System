<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/workflow.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Vehicle maintenance | GreenCity';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $a = $_POST['action'] ?? '';
    $mid = (int)($_POST['maintenance_id'] ?? 0);
    if ($a === 'report') {
        run_flow($pdo, fn() => report_breakdown($pdo, (int)($_POST['vehicle_id'] ?? 0), $_POST['record_type'] ?? '', trim($_POST['problem'] ?? '')));
    } elseif ($a === 'start') {
        run_flow($pdo, fn() => start_repair($pdo, $mid));
    } elseif ($a === 'complete') {
        run_flow($pdo, fn() => complete_repair($pdo, $mid, trim($_POST['repair_details'] ?? ''), (float)($_POST['cost'] ?? -1), $_POST['next_date'] ?? ''));
    }
    go('maintenance.php');
}
$vehicles = $pdo->query('SELECT vehicle_id, registration_no, vehicle_type, current_status FROM vehicles ORDER BY registration_no')->fetchAll();
$fVeh = (int)($_GET['vehicle'] ?? 0);
$sql = 'SELECT m.*, v.registration_no, v.vehicle_type, v.current_status, rv.registration_no AS replacement
        FROM maintenance_records m JOIN vehicles v ON v.vehicle_id = m.vehicle_id LEFT JOIN vehicles rv ON rv.vehicle_id = m.replacement_vehicle_id';
$args = [];
if ($fVeh) { $sql .= ' WHERE m.vehicle_id = ?'; $args[] = $fVeh; }
$q = $pdo->prepare($sql . " ORDER BY FIELD(m.status,'Reported','In Repair','Completed'), m.reported_at DESC LIMIT 200");
$q->execute($args);
$rows = $q->fetchAll();
$cost = $pdo->query("SELECT COALESCE(SUM(cost),0) FROM maintenance_records WHERE status = 'Completed'")->fetchColumn();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> · FLEET</div>
    <h1>Maintenance &amp; <em>repair history</em></h1>
    <p class="muted">Breakdowns, scheduled services and replacement requests. A vehicle under maintenance cannot be assigned. Total repair cost recorded: <strong>৳ <?= h(number_format((float)$cost, 2)) ?></strong></p>

    <div class="form-card add-bin">
      <h2>Report a vehicle problem / schedule a service</h2>
      <form method="post" class="inline-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="report">
        <select name="vehicle_id" required><option value="">Vehicle</option><?php foreach ($vehicles as $v): ?><option value="<?= (int)$v['vehicle_id'] ?>"><?= h($v['registration_no'] . ' (' . $v['vehicle_type'] . ', ' . $v['current_status'] . ')') ?></option><?php endforeach; ?></select>
        <select name="record_type"><?= options(['Breakdown', 'Scheduled Service', 'Replacement Request']) ?></select>
        <input name="problem" required maxlength="255" placeholder="Problem / service needed" style="min-width:260px">
        <button class="btn btn-green btn-xs">Save</button>
      </form>
    </div>

    <form class="filter-bar" method="get"><select name="vehicle"><option value="0">All vehicles</option><?php foreach ($vehicles as $v): ?><option value="<?= (int)$v['vehicle_id'] ?>" <?= $fVeh === (int)$v['vehicle_id'] ? 'selected' : '' ?>><?= h($v['registration_no']) ?></option><?php endforeach; ?></select><button class="btn btn-green">Show history</button></form>

    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>#</th><th>Vehicle</th><th>Type / problem</th><th>Repair / cost</th><th>Reported</th><th>Status / action</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $m): ?>
          <tr>
            <td>#<?= (int)$m['maintenance_id'] ?></td>
            <td><strong><?= h($m['registration_no']) ?></strong><small class="block muted"><?= h($m['vehicle_type']) ?> · now <?= h($m['current_status']) ?></small></td>
            <td><strong><?= h($m['record_type']) ?></strong><small class="block"><?= h($m['problem']) ?></small><?php if ($m['replacement']): ?><small class="block muted">Replaced by <?= h($m['replacement']) ?></small><?php endif; ?></td>
            <td><?= h($m['repair_details'] ?: '—') ?><small class="block muted"><?= $m['cost'] !== null ? '৳ ' . h(number_format((float)$m['cost'], 2)) : '' ?></small></td>
            <td><?= h(fmt_date($m['reported_at'], 'd M Y, H:i')) ?><small class="block muted"><?= h(account_name($pdo, $m['reported_role'], $m['reported_by'])) ?></small></td>
            <td><span class="status-pill <?= h(css_class($m['status'])) ?>"><?= h($m['status']) ?></span>
              <?php if ($m['status'] === 'Reported'): ?>
                <form method="post" class="stack-actions"><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="maintenance_id" value="<?= (int)$m['maintenance_id'] ?>"><button class="btn btn-outline-green btn-xs">Send to repair</button></form>
              <?php elseif ($m['status'] === 'In Repair'): ?>
                <details class="edit-details"><summary>Complete repair</summary>
                  <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="action" value="complete"><input type="hidden" name="maintenance_id" value="<?= (int)$m['maintenance_id'] ?>">
                    <label>Repair done<input name="repair_details" required maxlength="255"></label>
                    <label>Cost (৳)<input type="number" name="cost" min="0" step="0.01" required></label>
                    <label>Next maintenance date<input type="date" name="next_date"></label>
                    <button class="btn btn-green btn-xs">Complete</button></form></details>
              <?php else: ?><small class="block muted"><?= h(fmt_date($m['completed_at'], 'd M Y')) ?></small><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="empty-state">No maintenance records.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
