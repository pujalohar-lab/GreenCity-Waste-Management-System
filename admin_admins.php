<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Admin']);

$pageTitle = 'Admin management | GreenCity';
$myAdminId = (int)current_user()['id'];          // admin_id of the logged-in admin

$in = ['full_name' => '', 'email' => '', 'phone' => '', 'address' => '', 'date_of_birth' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    /* Add another admin (the logged-in admin sets the starting password) */
    if ($action === 'create_admin') {
        foreach ($in as $k => $_) { $in[$k] = trim($_POST[$k] ?? ''); }
        $in['email'] = strtolower($in['email']);
        $pass = $_POST['password'] ?? '';

        if ($in['full_name'] === '' || !filter_var($in['email'], FILTER_VALIDATE_EMAIL)
            || $in['phone'] === '' || $in['address'] === '' || $in['date_of_birth'] === '') {
            flash('Please enter the full name, a valid email, phone number, full address and date of birth.', 'error');
        } elseif (age_from($in['date_of_birth']) < 18) {
            flash('A new admin must be at least 18 years old (check the date of birth).', 'error');
        } elseif (strlen($pass) < 8) {
            flash('The starting password must contain at least 8 characters.', 'error');
        } else {
            try {
                if (email_taken($pdo, $in['email'])) { throw new PDOException('duplicate email', 23000); }
                $pdo->prepare('INSERT INTO admins (full_name, email, password_hash, phone, address, date_of_birth, created_by)
                               VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$in['full_name'], $in['email'], password_hash($pass, PASSWORD_DEFAULT),
                               $in['phone'], $in['address'], $in['date_of_birth'], $myAdminId]);
                $newId = (int)$pdo->lastInsertId();
                log_activity($pdo, 'Admin created', display_id('Admin', $newId) . ' ' . $in['full_name']);
                flash('Admin account created. Admin ID: ' . display_id('Admin', $newId) . ' · Login email: ' . $in['email'] . '. Give the new admin the password you set.');
                go('admin_admins.php');
            } catch (PDOException $e) {
                flash((string)$e->getCode() === '23000' ? 'This email already has an account.' : 'Could not create the account: ' . $e->getMessage(), 'error');
            }
        }
    }

    /* Enable / disable another admin's login (you cannot disable yourself) */
    if ($action === 'toggle') {
        $aid = (int)($_POST['admin_id'] ?? 0);
        if ($aid === $myAdminId) {
            flash('You cannot disable your own account.', 'error');
        } else {
            $pdo->prepare('UPDATE admins SET is_active = 1 - is_active WHERE admin_id = ?')->execute([$aid]);
            log_activity($pdo, 'Admin account status changed', display_id('Admin', $aid));
            flash('Admin account updated.');
        }
        go('admin_admins.php');
    }
}

$admins = $pdo->query('SELECT a.*, c.full_name AS creator
                       FROM admins a LEFT JOIN admins c ON c.admin_id = a.created_by
                       ORDER BY a.admin_id')->fetchAll();

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow">ADMINISTRATOR</div>
    <h1>Admin <em>management</em></h1>
    <p class="muted">Add another administrator. The new admin gets their own Admin ID and logs in with the email and the password you set. Only logged-in admins can see this page.</p>

    <div class="form-card add-bin">
      <h2>Add another admin</h2>
      <form method="post" autocomplete="off">
        <?= csrf_field() ?><input type="hidden" name="action" value="create_admin">
        <div class="form-grid">
          <label>Full name *<input name="full_name" required maxlength="120" value="<?= h($in['full_name']) ?>"></label>
          <label>Email (login) *<input type="email" name="email" required maxlength="190" value="<?= h($in['email']) ?>"></label>
          <label>Phone number *<input type="tel" name="phone" required maxlength="30" placeholder="01XXXXXXXXX" value="<?= h($in['phone']) ?>"></label>
          <label>Date of birth *<input type="date" name="date_of_birth" required value="<?= h($in['date_of_birth']) ?>"></label>
          <label class="full">Full address *<input name="address" required maxlength="255" value="<?= h($in['address']) ?>"></label>
          <label>Starting password * (min 8 characters)<input type="text" name="password" required minlength="8" autocomplete="off" placeholder="Set a password for the new admin"></label>
        </div>
        <button class="btn btn-green">Create admin account →</button>
      </form>
    </div>

    <h2 class="section-subtitle">All admins (<?= count($admins) ?>)</h2>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Admin ID</th><th>Name / role</th><th>Email / phone</th><th>Address / DOB</th><th>Created</th><th>Account</th></tr></thead>
        <tbody>
        <?php foreach ($admins as $a): $isMe = (int)$a['admin_id'] === $myAdminId; ?>
          <tr>
            <td><strong><?= h(display_id('Admin', (int)$a['admin_id'])) ?></strong></td>
            <td><?= h($a['full_name']) ?><?= $isMe ? ' <small class="muted">(you)</small>' : '' ?><small class="block muted"><?= h($a['admin_role']) ?></small></td>
            <td><?= h($a['email']) ?><small class="block muted"><?= h($a['phone'] ?: '—') ?></small></td>
            <td><?= h($a['address'] ?: '—') ?><small class="block muted"><?= h(fmt_date($a['date_of_birth'])) ?></small></td>
            <td><?= h(fmt_date($a['created_at'])) ?><small class="block muted"><?= $a['creator'] ? 'by ' . h($a['creator']) : 'first admin' ?></small></td>
            <td>
              <span class="status-pill <?= $a['is_active'] ? 'resolved' : 'urgent' ?>"><?= $a['is_active'] ? 'Active' : 'Disabled' ?></span>
              <?php if (!$isMe): ?>
              <form method="post" class="stack-actions">
                <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="admin_id" value="<?= (int)$a['admin_id'] ?>">
                <button class="btn btn-outline-green btn-xs"><?= $a['is_active'] ? 'Disable login' : 'Enable login' ?></button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
