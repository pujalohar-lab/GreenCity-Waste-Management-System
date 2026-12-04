<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Job applications | GreenCity';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'reject') {
        $pdo->prepare("UPDATE staff_applications SET application_status = 'Rejected', reviewed_by_admin = ?, reviewed_at = NOW()
                       WHERE application_id = ? AND application_status = 'Pending'")
            ->execute([current_user()['id'], (int)($_POST['application_id'] ?? 0)]);
        log_activity($pdo, 'Application rejected', '#' . (int)($_POST['application_id'] ?? 0));
        flash('Application marked as rejected.');
    }
    go('admin_applications.php');
}

$filter = $_GET['status'] ?? '';
$sql = 'SELECT a.* FROM staff_applications a';
$args = [];
if (in_array($filter, ['Pending', 'Hired', 'Rejected'], true)) { $sql .= ' WHERE a.application_status = ?'; $args[] = $filter; }
$sql .= " ORDER BY FIELD(a.application_status, 'Pending', 'Hired', 'Rejected'), a.submitted_at DESC";
$st = $pdo->prepare($sql);
$st->execute($args);
$apps = $st->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR</div>
    <h1>Job <em>applications</em></h1>
    <p class="muted">Applications sent from the public "Apply for a Job" form. Click <strong>Hire</strong> to open the collector or supervisor form with the applicant's details filled in; the account gets its own Collector ID or Supervisor ID.</p>

    <form class="filter-bar" method="get">
      <select name="status">
        <option value="">All applications</option>
        <?php foreach (['Pending', 'Hired', 'Rejected'] as $s): ?><option <?= $filter === $s ? 'selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-green">Filter</button>
    </form>

    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Applicant</th><th>Position</th><th>Address / DOB</th><th>HSC GPA</th><th>Phone / email</th><th>Why this job</th><th>Status / action</th></tr></thead>
        <tbody>
        <?php foreach ($apps as $a): ?>
          <tr>
            <td><strong><?= h($a['full_name']) ?></strong><small class="block muted">Applied <?= h(fmt_date($a['submitted_at'])) ?></small></td>
            <td><span class="role-tag role-<?= h(strtolower($a['position'])) ?>"><?= h($a['position']) ?></span></td>
            <td><?= h($a['full_address']) ?><small class="block muted"><?= h(fmt_date($a['date_of_birth'])) ?> · age <?= age_from($a['date_of_birth']) ?></small></td>
            <td><?= h(number_format((float)$a['hsc_gpa'], 2)) ?></td>
            <td><?= h($a['phone']) ?><small class="block muted"><?= h($a['email']) ?></small></td>
            <td class="reason-cell"><?= h($a['reason']) ?></td>
            <td>
              <span class="status-pill <?= $a['application_status'] === 'Hired' ? 'resolved' : ($a['application_status'] === 'Rejected' ? 'urgent' : '') ?>"><?= h($a['application_status']) ?></span>
              <?php if ($a['collector_id']): ?><small class="block muted"><?= h(display_id('Collector', (int)$a['collector_id'])) ?></small><?php elseif ($a['supervisor_id']): ?><small class="block muted"><?= h(display_id('Supervisor', (int)$a['supervisor_id'])) ?></small><?php endif; ?>
              <?php if ($a['application_status'] === 'Pending'): ?>
                <div class="stack-actions">
                  <a class="btn btn-green btn-xs" href="<?= $a['position'] === 'Supervisor' ? 'admin_supervisors.php' : 'admin_collectors.php' ?>?application_id=<?= (int)$a['application_id'] ?>">Hire</a>
                  <form method="post" style="display:inline">
                    <?= csrf_field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="application_id" value="<?= (int)$a['application_id'] ?>">
                    <button class="btn btn-danger btn-xs" onclick="return confirm('Reject this application?')">Reject</button>
                  </form>
                </div>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$apps): ?><tr><td colspan="7" class="empty-state">No applications found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
