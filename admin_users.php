<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Citizens & account records | GreenCity';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $cid = (int)($_POST['citizen_id'] ?? 0);
    $pdo->prepare('UPDATE citizens SET is_active = 1 - is_active WHERE citizen_id = ?')->execute([$cid]);
    log_activity($pdo, 'Citizen account status changed', display_id('Citizen', $cid));
    flash('Citizen account ' . display_id('Citizen', $cid) . ' updated.');
    go('admin_users.php');
}

$q = trim($_GET['search'] ?? '');
$like = "%{$q}%";
$idNum = id_from_code($q);
$where = $q !== '' ? ' WHERE (t.full_name LIKE ? OR t.email LIKE ? OR t.phone LIKE ? OR t.%s = ?)' : '';
$args = $q !== '' ? [$like, $like, $like, $idNum] : [];
$run = function (string $sql) use ($pdo, $args) { $s = $pdo->prepare($sql); $s->execute($args); return $s->fetchAll(); };

$citizens = $run("SELECT t.*, (SELECT COUNT(*) FROM reports r WHERE r.citizen_id = t.citizen_id) AS complaints,
                         (SELECT COUNT(*) FROM reports r WHERE r.citizen_id = t.citizen_id AND r.status = 'Resolved') AS resolved
                  FROM citizens t" . sprintf($where, 'citizen_id') . ' ORDER BY t.citizen_id DESC');
$admins = $run('SELECT t.* FROM admins t' . sprintf($where, 'admin_id') . ' ORDER BY t.admin_id');
$sups   = $run('SELECT t.* FROM supervisors t' . sprintf($where, 'supervisor_id') . ' ORDER BY t.supervisor_id');
$cols   = $run('SELECT t.* FROM collectors t' . sprintf($where, 'collector_id') . ' ORDER BY t.collector_id');

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · USERS</div>
    <h1>Citizens &amp; account <em>records</em></h1>
    <p class="muted">Every role has its own table and its own ID: Admin (ADM), Supervisor (SUP), Collector (COL) and Citizen (CIT). Passwords are stored only as secure hashes.</p>
    <form class="filter-bar" method="get">
      <input name="search" value="<?= h($q) ?>" placeholder="Search by name, email, phone or ID (e.g. CIT-0004)">
      <button class="btn btn-green">Search</button><a class="btn btn-outline-green" href="admin_users.php">Reset</a>
    </form>

    <h2 class="section-subtitle">Citizens (<?= count($citizens) ?>)</h2>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Citizen ID</th><th>Name</th><th>Email / phone</th><th>Address / ward</th><th>Household ID</th><th>Complaints (resolved)</th><th>Account</th></tr></thead>
        <tbody>
        <?php foreach ($citizens as $u): ?>
          <tr>
            <td><strong><?= h(display_id('Citizen', (int)$u['citizen_id'])) ?></strong><small class="block muted"><?= h(fmt_date($u['created_at'])) ?></small></td>
            <td><?= h($u['full_name']) ?></td>
            <td><?= h($u['email']) ?><small class="block muted"><?= h($u['phone'] ?: '—') ?></small></td>
            <td><?= h($u['address'] ?: '—') ?><small class="block muted"><?= $u['ward_id'] ? h(ward_label($u['ward_id'])) : '' ?></small></td>
            <td><?= h(hh_code($u['household_id'])) ?></td>
            <td><?= (int)$u['complaints'] ?> (<?= (int)$u['resolved'] ?>)</td>
            <td><span class="status-pill <?= $u['is_active'] ? 'active' : 'disabled' ?>"><?= $u['is_active'] ? 'Active' : 'Disabled' ?></span>
              <form method="post" class="stack-actions"><?= csrf_field() ?><input type="hidden" name="citizen_id" value="<?= (int)$u['citizen_id'] ?>"><button class="btn btn-outline-green btn-xs"><?= $u['is_active'] ? 'Disable' : 'Enable' ?></button></form></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$citizens): ?><tr><td colspan="7" class="empty-state">No citizen accounts found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>

    <h2 class="section-subtitle">Admins (<?= count($admins) ?>)</h2>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Admin ID</th><th>Name</th><th>Email</th><th>Phone</th><th>Role</th><th>Account</th></tr></thead><tbody>
      <?php foreach ($admins as $u): ?><tr><td><strong><?= h(display_id('Admin', (int)$u['admin_id'])) ?></strong></td><td><?= h($u['full_name']) ?></td><td><?= h($u['email']) ?></td><td><?= h($u['phone'] ?: '—') ?></td><td><?= h($u['admin_role']) ?></td><td><?= $u['is_active'] ? 'Active' : 'Disabled' ?></td></tr><?php endforeach; ?>
      <?php if (!$admins): ?><tr><td colspan="6" class="empty-state">None found.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p><a class="btn btn-green" href="admin_admins.php">Manage admins</a></p>

    <h2 class="section-subtitle">Supervisors (<?= count($sups) ?>)</h2>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Supervisor ID</th><th>Name</th><th>Employee ID</th><th>Email</th><th>Phone</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($sups as $u): ?><tr><td><strong><?= h(display_id('Supervisor', (int)$u['supervisor_id'])) ?></strong></td><td><?= h($u['full_name']) ?></td><td><?= h($u['employee_id']) ?></td><td><?= h($u['email']) ?></td><td><?= h($u['phone']) ?></td><td><?= h($u['employment_status']) ?></td></tr><?php endforeach; ?>
      <?php if (!$sups): ?><tr><td colspan="6" class="empty-state">None found.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p><a class="btn btn-green" href="admin_supervisors.php">Manage supervisors</a></p>

    <h2 class="section-subtitle">Collectors (<?= count($cols) ?>)</h2>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Collector ID</th><th>Name</th><th>Employee ID</th><th>Email</th><th>Phone</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($cols as $u): ?><tr><td><strong><?= h(display_id('Collector', (int)$u['collector_id'])) ?></strong></td><td><?= h($u['full_name']) ?></td><td><?= h($u['employee_id']) ?></td><td><?= h($u['email']) ?></td><td><?= h($u['phone']) ?></td><td><?= h($u['employment_status']) ?></td></tr><?php endforeach; ?>
      <?php if (!$cols): ?><tr><td colspan="6" class="empty-state">None found.</td></tr><?php endif; ?>
    </tbody></table></div>
    <p><a class="btn btn-green" href="admin_collectors.php">Manage collectors</a></p>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
