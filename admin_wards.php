<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Wards & zones | GreenCity';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $w = valid_ward($_POST['ward_id'] ?? 0);
    $name = trim($_POST['ward_name'] ?? '');
    if ($w === 0 || $name === '') {
        flash('Ward name is required.', 'error');
    } else {
        $pdo->prepare('UPDATE wards SET ward_name = ?, zone_name = ?, boundaries = ? WHERE ward_id = ?')
            ->execute([$name, trim($_POST['zone_name'] ?? '') ?: null, trim($_POST['boundaries'] ?? '') ?: null, $w]);
        log_activity($pdo, 'Ward updated', ward_label($w) . ' ' . $name);
        flash(ward_label($w) . ' saved.');
    }
    go('admin_wards.php#w' . $w);
}
$rows = $pdo->query("SELECT w.*,
        (SELECT COUNT(*) FROM routes r WHERE r.ward_id = w.ward_id) AS routes,
        (SELECT COUNT(*) FROM households h WHERE h.ward_id = w.ward_id) AS households,
        (SELECT COUNT(*) FROM scps s WHERE s.ward_id = w.ward_id) AS scps,
        (SELECT GROUP_CONCAT(s.full_name SEPARATOR ', ') FROM supervisor_wards sw JOIN supervisors s ON s.supervisor_id = sw.supervisor_id WHERE sw.ward_id = w.ward_id) AS supervisors
        FROM wards w ORDER BY w.ward_id")->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · LOCATIONS</div>
    <h1>Wards &amp; collection <em>zones</em></h1>
    <p class="muted">Chittagong City Corporation has 41 fixed wards (the ward number is the primary key). You can edit the name, collection zone and boundary description.</p>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Ward</th><th>Name / zone / boundaries</th><th>Routes</th><th>Households</th><th>SCPs</th><th>Supervisors</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $w): ?>
          <tr id="w<?= (int)$w['ward_id'] ?>">
            <td><strong><?= h(ward_label($w['ward_id'])) ?></strong></td>
            <td><?= h($w['ward_name']) ?><small class="block muted">Zone: <?= h($w['zone_name'] ?: '—') ?></small><small class="block muted"><?= h($w['boundaries'] ?: '') ?></small></td>
            <td><?= (int)$w['routes'] ?></td><td><?= (int)$w['households'] ?></td><td><?= (int)$w['scps'] ?></td><td><small><?= h($w['supervisors'] ?: '—') ?></small></td>
            <td><details class="edit-details"><summary>Edit</summary>
              <form method="post" class="edit-form"><?= csrf_field() ?><input type="hidden" name="ward_id" value="<?= (int)$w['ward_id'] ?>">
                <label>Name<input name="ward_name" required maxlength="100" value="<?= h($w['ward_name']) ?>"></label>
                <label>Zone<input name="zone_name" maxlength="100" value="<?= h($w['zone_name']) ?>"></label>
                <label>Boundaries<input name="boundaries" maxlength="255" value="<?= h($w['boundaries']) ?>"></label>
                <button class="btn btn-outline-green btn-xs">Save</button></form></details></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
