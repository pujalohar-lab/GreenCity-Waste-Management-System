<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Settings & permissions | GreenCity';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $on = array_keys((array)($_POST['perm'] ?? []));
    foreach ($pdo->query('SELECT permission_key FROM role_permissions')->fetchAll(PDO::FETCH_COLUMN) as $key) {
        $pdo->prepare('UPDATE role_permissions SET is_allowed = ? WHERE permission_key = ?')->execute([in_array($key, $on, true) ? 1 : 0, $key]);
    }
    log_activity($pdo, 'Permissions updated', implode(', ', $on));
    flash('Permissions saved.');
    go('admin_settings.php');
}
$perms = $pdo->query("SELECT * FROM role_permissions ORDER BY FIELD(role_name,'Supervisor','Collector','Citizen'), permission_key")->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR · SETTINGS</div>
    <h1>System <em>permissions</em></h1>
    <p class="muted">Each role only sees its own pages. These switches turn individual actions on or off. Administrators always have full access.</p>
    <form method="post" class="form-card add-bin">
      <?= csrf_field() ?>
      <table class="data-table">
        <thead><tr><th>Role</th><th>Permission</th><th>Allowed</th></tr></thead>
        <tbody>
        <?php foreach ($perms as $p): ?>
          <tr><td><span class="role-tag role-<?= h(strtolower($p['role_name'])) ?>"><?= h($p['role_name']) ?></span></td><td><?= h($p['description']) ?><small class="block muted"><?= h($p['permission_key']) ?></small></td>
            <td><label class="check"><input type="checkbox" name="perm[<?= h($p['permission_key']) ?>]" value="1" <?= $p['is_allowed'] ? 'checked' : '' ?>> Allowed</label></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <button class="btn btn-green">Save permissions →</button>
    </form>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
