<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

if (logged_in()) { go('dashboard.php'); }

$pageTitle = 'Log in | GreenCity';
$error = '';
$emailValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $emailValue = strtolower(trim($_POST['email'] ?? ''));
    $password   = $_POST['password'] ?? '';

    try {
        // The account type (Citizen / Collector / Supervisor / Admin) is read from the database,
        // so nobody has to choose it and nobody can pretend to be someone else.
        // Every role is kept in its own table (admins, supervisors, collectors, citizens),
        // so the email is looked up in each of them.
        $user = null;
        foreach (ACCOUNT_TABLES as $role => $t) {
            $stmt = $pdo->prepare("SELECT {$t['id']} AS account_id, full_name, email, password_hash, ({$t['active']}) AS is_active
                                   FROM {$t['table']} WHERE email = ? LIMIT 1");
            $stmt->execute([$emailValue]);
            if ($found = $stmt->fetch()) { $user = $found + ['role' => $role]; break; }
        }

        if ($user && (int)$user['is_active'] === 1 && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'    => (int)$user['account_id'],     // admin_id, supervisor_id, collector_id or citizen_id
                'name'  => $user['full_name'],
                'email' => $user['email'],
                'role'  => $user['role'],
            ];
            log_activity($pdo, 'Logged in', $user['role'] . ' ' . display_id($user['role'], (int)$user['account_id']));
            flash('Welcome back, ' . $user['full_name'] . '.');
            go('dashboard.php');
        }
        $error = ($user && (int)$user['is_active'] === 0)
            ? 'This account is not active. Please contact the administrator.'
            : 'Incorrect email or password.';
    } catch (PDOException $e) {
        $error = 'Database error: ' . $e->getMessage() . ' — import database.sql and check config/db.php.';
    }
}

require __DIR__ . '/includes/header.php';
?>
<section class="auth-section">
  <div class="auth-card">
    <div class="eyebrow">SECURE PORTAL</div>
    <h1>Welcome <em>back.</em></h1>
    <p>Citizens, collectors, supervisors and administrators all log in here. Your role is detected automatically.</p>

    <?php if ($error): ?><div class="notice error"><?= h($error) ?></div><?php endif; ?>

    <form method="post" action="login.php">
      <?= csrf_field() ?>
      <label>Email address
        <input type="email" name="email" required autocomplete="username" value="<?= h($emailValue) ?>" placeholder="Enter your email">
      </label>
      <label>Password
        <input type="password" name="password" required autocomplete="current-password" placeholder="Enter your password">
      </label>
      <button type="submit" class="btn btn-green full-button">Log in →</button>
    </form>
    <p>New citizen? <a href="register.php">Create an account</a></p>
    <p class="small">Collector, supervisor and admin accounts are created by an administrator.</p>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
