<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Activity log | GreenCity';
$role = $_GET['role'] ?? '';
$q = trim($_GET['search'] ?? '');
$sql = 'SELECT * FROM activity_logs WHERE 1=1';
$args = [];
if (in_array($role, ['Admin', 'Supervisor', 'Collector', 'Citizen', 'System'], true)) { $sql .= ' AND user_role = ?'; $args[] = $role; }
if ($q !== '') { $sql .= ' AND (action LIKE ? OR details LIKE ?)'; array_push($args, "%{$q}%", "%{$q}%"); }
$st = $pdo->prepare($sql . ' ORDER BY log_id DESC LIMIT 300');
$st->execute($args);
$rows = $st->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · AUDIT</div>
    <h1>Activity <em>log</em></h1>
    <p class="muted">Every operation records the responsible user and the time.</p>
    <form class="filter-bar" method="get">
      <input name="search" value="<?= h($q) ?>" placeholder="Search action or details">
      <select name="role"><option value="">All roles</option><?= options(['Admin', 'Supervisor', 'Collector', 'Citizen', 'System'], $role) ?></select>
      <button class="btn btn-green">Filter</button><a class="btn btn-outline-green" href="activity_log.php">Reset</a>
    </form>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Time</th><th>User</th><th>Action</th><th>Details</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr><td><?= h(fmt_date($r['created_at'], 'd M Y, H:i:s')) ?></td>
            <td><span class="role-tag role-<?= h(strtolower($r['user_role'])) ?>"><?= h($r['user_role']) ?></span><small class="block muted"><?= $r['user_id'] && isset(ACCOUNT_TABLES[$r['user_role']]) ? h(display_id($r['user_role'], (int)$r['user_id'])) : '' ?></small></td>
            <td><strong><?= h($r['action']) ?></strong></td><td><?= h($r['details']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="4" class="empty-state">No activity found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
