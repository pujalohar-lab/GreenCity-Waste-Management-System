<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Citizen']);

$pageTitle = 'Track complaints | GreenCity';
$q = $pdo->prepare('SELECT r.*, b.bin_code FROM reports r LEFT JOIN waste_bins b ON b.bin_id = r.bin_id WHERE r.citizen_id = ? ORDER BY r.created_at DESC');
$q->execute([user_id()]);
$rows = $q->fetchAll();
$canEdit = allowed($pdo, 'citizen_edit_complaint');
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="dash-head">
      <div><div class="eyebrow">CITIZEN · TRACK COMPLAINT</div><h1>My <em>complaints</em></h1></div>
      <a class="btn btn-green" href="report.php">Submit a new complaint →</a>
    </div>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Complaint No.</th><th>Issue</th><th>Location</th><th>Photo</th><th>Submitted / updated</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td><strong><?= h(ref_code((int)$r['report_id'])) ?></strong></td>
            <td><strong><?= h($r['issue_type']) ?></strong><small class="block"><?= h($r['details']) ?></small></td>
            <td><?= h(ward_label($r['ward_id'])) ?><small class="block muted"><?= h($r['area_road']) ?> · <?= h($r['landmark']) ?></small></td>
            <td><?php if ($r['image_path']): ?><a href="<?= h($r['image_path']) ?>" target="_blank"><img class="complaint-img" src="<?= h($r['image_path']) ?>" alt="Complaint photo"></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
            <td><?= h(fmt_date($r['created_at'], 'd M Y, H:i')) ?>
                <?php if ($r['edited_at']): ?><small class="block muted">Edited <?= h(fmt_date($r['edited_at'], 'd M Y, H:i')) ?></small><?php endif; ?>
                <?php if ($r['resolved_at']): ?><small class="block muted">Resolved <?= h(fmt_date($r['resolved_at'], 'd M Y, H:i')) ?></small><?php endif; ?></td>
            <td><span class="status-pill <?= h(css_class($r['status'])) ?>"><?= h($r['status']) ?></span></td>
            <td><?php if ($r['status'] === 'Pending' && $canEdit): ?><a class="btn btn-outline-green btn-xs" href="report.php?edit=<?= (int)$r['report_id'] ?>">Edit</a><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="7" class="empty-state">You have not submitted any complaint yet.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
