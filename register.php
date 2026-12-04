<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

if (logged_in()) { go('dashboard.php'); }

$pageTitle = 'Create citizen account | GreenCity';
$error = '';
$old = ['full_name' => '', 'email' => '', 'phone' => '', 'address' => '', 'ward_id' => '', 'household_code' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    foreach ($old as $k => $_) { $old[$k] = trim($_POST[$k] ?? ''); }
    $old['email'] = strtolower($old['email']);
    $pass    = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $ward    = valid_ward($old['ward_id']);
    $hhId    = $old['household_code'] !== '' ? id_from_code($old['household_code']) : 0;

    if ($old['full_name'] === '' || !filter_var($old['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter your name and a valid email address.';
    } elseif (!preg_match('/^01[3-9][0-9]{8}$/', $old['phone'])) {
        $error = 'Please enter a valid Bangladeshi mobile number (11 digits, e.g. 01712345678).';
    } elseif ($old['address'] === '' || $ward === 0) {
        $error = 'Please enter your residential address and choose your ward.';
    } elseif (strlen($pass) < 8) {
        $error = 'Password must contain at least 8 characters.';
    } elseif ($pass !== $confirm) {
        $error = 'The two passwords do not match.';
    } else {
        try {
            if (email_taken($pdo, $old['email'])) { throw new PDOException('duplicate email', 23000); }
            if ($old['household_code'] !== '') {
                $hq = $pdo->prepare('SELECT household_id, ward_id FROM households WHERE household_id = ?');
                $hq->execute([$hhId]);
                $hh = $hq->fetch();
                if (!$hh) { throw new RuntimeException('Household ID ' . $old['household_code'] . ' was not found. Leave it empty and create your household after registering.'); }
                if ((int)$hh['ward_id'] !== $ward) { throw new RuntimeException('Household ' . hh_code($hhId) . ' is in ' . ward_label($hh['ward_id']) . ', not ' . ward_label($ward) . '.'); }
            }
            $pdo->prepare('INSERT INTO citizens (full_name, email, password_hash, phone, address, ward_id, household_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$old['full_name'], $old['email'], password_hash($pass, PASSWORD_DEFAULT), $old['phone'], $old['address'], $ward, $hhId ?: null]);
            $newId = (int)$pdo->lastInsertId();
            session_regenerate_id(true);
            $_SESSION['user'] = ['id' => $newId, 'name' => $old['full_name'], 'email' => $old['email'], 'role' => 'Citizen'];
            log_activity($pdo, 'Citizen registered', display_id('Citizen', $newId));
            flash('Your citizen account has been created. Citizen ID: ' . display_id('Citizen', $newId) . '.' . ($hhId ? '' : ' Next, register your household.'));
            go($hhId ? 'dashboard.php' : 'household.php');
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        } catch (PDOException $e) {
            $error = ((string)$e->getCode() === '23000') ? 'This email is already registered. Please log in.' : 'Could not create the account: ' . $e->getMessage();
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<section class="auth-section">
  <div class="auth-card">
    <div class="eyebrow">CITIZEN PORTAL</div>
    <h1>Create your <em>account.</em></h1>
    <p>Register your household, see collection schedules and submit complaints.</p>

    <?php if ($error): ?><div class="notice error"><?= h($error) ?></div><?php endif; ?>

    <form method="post">
      <?= csrf_field() ?>
      <label>Full name *<input name="full_name" required maxlength="120" value="<?= h($old['full_name']) ?>"></label>
      <label>Email address *<input type="email" name="email" required value="<?= h($old['email']) ?>"></label>
      <label>Phone number *<input type="tel" name="phone" required pattern="01[3-9][0-9]{8}" maxlength="11" value="<?= h($old['phone']) ?>" placeholder="01XXXXXXXXX"></label>
      <label>Residential address *<input name="address" required maxlength="255" value="<?= h($old['address']) ?>"></label>
      <label>Ward *<select name="ward_id" required><option value="">Select ward (1 – 41)</option><?= ward_options($pdo, (int)$old['ward_id']) ?></select></label>
      <label>Household ID (optional – only if your household is already registered)<input name="household_code" maxlength="12" value="<?= h($old['household_code']) ?>" placeholder="e.g. HH-00012"></label>
      <label>Password * (at least 8 characters)<input type="password" name="password" minlength="8" required></label>
      <label>Confirm password *<input type="password" name="confirm_password" minlength="8" required></label>
      <button class="btn btn-green full-button">Create citizen account →</button>
    </form>
    <p>Already registered? <a href="login.php">Log in</a></p>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
