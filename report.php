<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

$pageTitle = 'Report an issue | GreenCity';
$isCitizen = user_role() === 'Citizen';
$editId    = (int)($_GET['edit'] ?? $_POST['edit_id'] ?? 0);

$me = null; $edit = null;
if ($isCitizen) {
    $q = $pdo->prepare('SELECT c.*, h.address AS hh_address FROM citizens c LEFT JOIN households h ON h.household_id = c.household_id WHERE c.citizen_id = ?');
    $q->execute([user_id()]);
    $me = $q->fetch();
    if ($editId) {
        $e = $pdo->prepare('SELECT r.*, b.bin_code FROM reports r LEFT JOIN waste_bins b ON b.bin_id = r.bin_id WHERE r.report_id = ? AND r.citizen_id = ?');
        $e->execute([$editId, user_id()]);
        $edit = $e->fetch();
        if (!$edit) { flash('Complaint not found.', 'error'); go('my_complaints.php'); }
        if ($edit['status'] !== 'Pending') { flash('Only complaints that are still Pending can be edited.', 'error'); go('my_complaints.php'); }
        if (!allowed($pdo, 'citizen_edit_complaint')) { flash('Editing complaints is currently disabled by the administrator.', 'error'); go('my_complaints.php'); }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$isCitizen) { flash('Please log in with a citizen account to submit a complaint.', 'error'); go('login.php'); }
    if (!$edit && !allowed($pdo, 'citizen_submit_complaint')) { flash('New complaints are currently disabled by the administrator.', 'error'); go('report.php'); }
    $back = $edit ? 'report.php?edit=' . $editId : 'report.php';

    $name    = trim($_POST['citizen_name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $binCode = strtoupper(trim($_POST['bin_code'] ?? ''));
    $wardId  = valid_ward($_POST['ward_id'] ?? 0);
    $area    = trim($_POST['area_road'] ?? '');
    $zip     = trim($_POST['zip_code'] ?? '');
    $mark    = trim($_POST['landmark'] ?? '');
    $lat     = clean_coord($_POST['latitude'] ?? '', 90);
    $lng     = clean_coord($_POST['longitude'] ?? '', 180);
    $type    = trim($_POST['issue_type'] ?? '');
    $details = trim($_POST['details'] ?? '');

    if ($name === '' || $wardId === 0 || $area === '' || $mark === '' || !in_array($type, ISSUE_TYPES, true) || strlen($details) < 8) {
        flash('Please complete all required fields. The description needs at least 8 characters.', 'error');
        go($back);
    }
    if ($zip !== '' && !preg_match('/^[0-9]{4}$/', $zip)) { flash('The zip code must be 4 digits (for example 4000), or leave it empty.', 'error'); go($back); }

    $binId = null;
    if ($binCode !== '') {
        $b = $pdo->prepare('SELECT bin_id, ward_id FROM waste_bins WHERE bin_code = ?');
        $b->execute([$binCode]);
        $bin = $b->fetch();
        if (!$bin) { flash("Bin ID {$binCode} was not found. Check the ID printed on the bin or leave it empty.", 'error'); go($back); }
        if ((int)$bin['ward_id'] !== $wardId) { flash("Bin {$binCode} belongs to " . ward_label($bin['ward_id']) . ', not ' . ward_label($wardId) . '.', 'error'); go($back); }
        $binId = (int)$bin['bin_id'];
    }

    try {
        $img = save_complaint_image('image');
    } catch (RuntimeException $e) {
        flash($e->getMessage(), 'error'); go($back);
    }

    if ($edit) {
        $pdo->prepare("UPDATE reports SET citizen_name = ?, phone = ?, bin_id = ?, ward_id = ?, area_road = ?, zip_code = ?, landmark = ?, latitude = ?, longitude = ?,
                              issue_type = ?, details = ?, image_path = COALESCE(?, image_path), edited_at = NOW()
                       WHERE report_id = ? AND citizen_id = ? AND status = 'Pending'")
            ->execute([$name, $phone ?: null, $binId, $wardId, $area, $zip ?: null, $mark, $lat, $lng, $type, $details, $img, $editId, user_id()]);
        log_activity($pdo, 'Complaint edited', ref_code($editId));
        flash('Complaint ' . ref_code($editId) . ' updated.');
        go('my_complaints.php');
    }

    $pdo->prepare("INSERT INTO reports (citizen_id, household_id, citizen_name, phone, bin_id, ward_id, area_road, zip_code, landmark, latitude, longitude, issue_type, details, image_path, status)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')")
        ->execute([user_id(), $me['household_id'], $name, $phone ?: null, $binId, $wardId, $area, $zip ?: null, $mark, $lat, $lng, $type, $details, $img]);
    $rid = (int)$pdo->lastInsertId();
    log_activity($pdo, 'Complaint submitted', ref_code($rid) . ' ' . $type);
    notify_ward_supervisors($pdo, $wardId, 'New complaint ' . ref_code($rid) . ' in ' . ward_label($wardId) . ': ' . $type);
    notify($pdo, 'Citizen', user_id(), 'Complaint ' . ref_code($rid) . ' received. We will update you when its status changes.');
    flash('Your complaint was submitted. Complaint number: ' . ref_code($rid));
    go('my_complaints.php');
}

$v = $edit ?: ['citizen_name' => current_user()['name'] ?? '', 'phone' => $me['phone'] ?? '', 'bin_code' => '', 'ward_id' => $me['ward_id'] ?? 0,
               'area_road' => $me['hh_address'] ?? '', 'zip_code' => '', 'landmark' => '', 'latitude' => null, 'longitude' => null, 'issue_type' => '', 'details' => '', 'image_path' => null];

require __DIR__ . '/includes/header.php';
?>
<section class="page-hero">
  <div class="eyebrow">CITIZEN PARTICIPATION</div>
  <h1><?= $edit ? 'Edit complaint <em>' . h(ref_code($editId)) . '.</em>' : 'Report a waste <em>issue.</em>' ?></h1>
  <p>Tell us the ward, road and landmark (and the Bin ID if you know it) so the service team can find the exact place and take action.</p>
</section>

<section class="section">
<?php if (!$isCitizen): ?>
  <div class="form-card" style="text-align:center">
    <h2>Please log in first</h2>
    <?php if (logged_in()): ?>
      <p class="muted">You are logged in as <strong><?= h(user_role()) ?></strong>. Only citizen accounts can submit complaints.</p>
      <?php if (is_manager()): ?><a class="btn btn-green" href="reports.php">Open complaints →</a><?php endif; ?>
    <?php else: ?>
      <p class="muted">Complaints are linked to your citizen account so you can follow their progress.</p>
      <a class="btn btn-green" href="login.php">Log in</a>
      <a class="btn btn-outline-green" href="register.php">Create an account</a>
    <?php endif; ?>
  </div>
<?php else: ?>
  <form class="form-card" method="post" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="edit_id" value="<?= (int)$editId ?>">
    <div class="form-grid">
      <label>Full name *<input name="citizen_name" required maxlength="120" value="<?= h($v['citizen_name']) ?>"></label>
      <label>Phone number<input name="phone" type="tel" maxlength="30" placeholder="01XXXXXXXXX" value="<?= h($v['phone']) ?>"></label>
      <label>Bin ID (optional)<input name="bin_code" maxlength="30" value="<?= h($v['bin_code']) ?>" placeholder="e.g. B-104 — printed on the bin" style="text-transform:uppercase"></label>
      <label>Ward * (Chittagong City Corporation)
        <select name="ward_id" required><option value="">Select ward (1 – 41)</option><?= ward_options($pdo, (int)$v['ward_id']) ?></select></label>
      <label>Area / Road *<input name="area_road" required maxlength="160" value="<?= h($v['area_road']) ?>" placeholder="e.g. GEC Circle, CDA Avenue"></label>
      <label>Zip code (optional)<input name="zip_code" maxlength="4" inputmode="numeric" pattern="[0-9]{4}" value="<?= h($v['zip_code']) ?>" placeholder="e.g. 4000"></label>
      <label>Landmark *<input name="landmark" required maxlength="160" value="<?= h($v['landmark']) ?>" placeholder="e.g. Beside the pharmacy"></label>
      <label>Issue type *<select name="issue_type" required><option value="">Select issue</option><?= options(ISSUE_TYPES, $v['issue_type']) ?></select></label>
      <label>Latitude (optional)<input name="latitude" inputmode="decimal" value="<?= h($v['latitude'] !== null ? $v['latitude'] + 0 : '') ?>" placeholder="e.g. 22.3569"></label>
      <label>Longitude (optional)<input name="longitude" inputmode="decimal" value="<?= h($v['longitude'] !== null ? $v['longitude'] + 0 : '') ?>" placeholder="e.g. 91.7832"></label>
      <label class="full">Describe the problem *<textarea name="details" rows="5" minlength="8" required placeholder="Describe what happened..."><?= h($v['details']) ?></textarea></label>
      <label class="full">Photo (optional, JPG / PNG / WEBP, max 2 MB)<input type="file" name="image" accept="image/jpeg,image/png,image/webp">
        <?php if (!empty($v['image_path'])): ?><img class="complaint-img" src="<?= h($v['image_path']) ?>" alt="Current complaint photo"><small class="muted">Choose a new file to replace this photo.</small><?php endif; ?></label>
    </div>
    <p class="muted small">After you submit, the complaint appears in Track Complaint. You can edit it while it is still Pending.</p>
    <button class="btn btn-green" type="submit"><?= $edit ? 'Save changes →' : 'Submit complaint →' ?></button>
    <?php if ($edit): ?><a class="btn btn-outline-green" href="my_complaints.php">Cancel</a><?php endif; ?>
  </form>
<?php endif; ?>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
