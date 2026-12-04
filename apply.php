<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

$pageTitle = 'Apply for a job | GreenCity';
$old = ['position' => 'Collector', 'full_name' => '', 'email' => '', 'full_address' => '', 'date_of_birth' => '', 'hsc_gpa' => '', 'phone' => '', 'reason' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    foreach ($old as $k => $_) { $old[$k] = trim($_POST[$k] ?? ''); }
    $old['email'] = strtolower($old['email']);
    $gpa = (float)$old['hsc_gpa'];
    $dobOk = (bool)DateTime::createFromFormat('Y-m-d', $old['date_of_birth']);
    $age = $dobOk ? age_from($old['date_of_birth']) : 0;

    if (!in_array($old['position'], ['Collector', 'Supervisor'], true) || $old['full_name'] === '' || $old['full_address'] === '' || $old['phone'] === '' || $old['reason'] === ''
        || !filter_var($old['email'], FILTER_VALIDATE_EMAIL) || !$dobOk) {
        flash('Please fill in every field correctly.', 'error');
    } elseif ($age <= 18) {
        flash('You must be more than 18 years old to apply.', 'error');
    } elseif ($gpa <= 3.00 || $gpa > 5.00) {
        flash('Your HSC GPA must be above 3.00 (maximum 5.00).', 'error');
    } else {
        $dup = $pdo->prepare("SELECT 1 FROM staff_applications WHERE email = ? AND application_status = 'Pending' LIMIT 1");
        $dup->execute([$old['email']]);
        if ($dup->fetch()) {
            flash('An application with this email is already waiting for review.', 'error');
        } else {
            $stmt = $pdo->prepare('INSERT INTO staff_applications (position, full_name, email, full_address, date_of_birth, hsc_gpa, phone, reason)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$old['position'], $old['full_name'], $old['email'], $old['full_address'], $old['date_of_birth'], number_format($gpa, 2, '.', ''), $old['phone'], $old['reason']]);
            flash('Thank you! Your application has been sent to the administrator for review.');
            go('apply.php');
        }
    }
}

require __DIR__ . '/includes/header.php';
?>
<section class="page-hero">
  <div class="eyebrow">JOIN OUR SERVICE TEAM</div>
  <h1>Join GreenCity as a <em>collector or supervisor.</em></h1>
  <p>Help make neighbourhood waste services more reliable and responsive.</p>
</section>

<section class="section">
  <div class="form-card">
    <div class="requirements">
      <h3>Eligibility requirements</h3>
      <ul>
        <li>HSC pass</li>
        <li>HSC GPA above 3.00</li>
        <li>Age more than 18 years</li>
      </ul>
    </div>

    <h2>Application form</h2>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-grid">
        <label>Position *<select name="position" required><?= options(['Collector', 'Supervisor'], $old['position']) ?></select></label>
        <label>Full name *<input name="full_name" required maxlength="120" value="<?= h($old['full_name']) ?>"></label>
        <label>Email address * <small class="muted">(used for your login)</small>
          <input type="email" name="email" required maxlength="190" value="<?= h($old['email']) ?>"></label>
        <label class="full">Full address *<input name="full_address" required maxlength="255" value="<?= h($old['full_address']) ?>"></label>
        <label>Date of birth *<input type="date" name="date_of_birth" required max="<?= date('Y-m-d', strtotime('-19 years')) ?>" value="<?= h($old['date_of_birth']) ?>"></label>
        <label>HSC GPA *<input type="number" name="hsc_gpa" required min="3.01" max="5" step="0.01" value="<?= h($old['hsc_gpa']) ?>" placeholder="e.g. 4.25"></label>
        <label>Phone number *<input type="tel" name="phone" required maxlength="30" value="<?= h($old['phone']) ?>"></label>
        <label class="full">Why do you want to do this job? *<textarea name="reason" rows="5" required minlength="20"><?= h($old['reason']) ?></textarea></label>
      </div>
      <button class="btn btn-green" type="submit">Submit application →</button>
    </form>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
