<?php
/* ------------------------------------------------------------------
   OPTIONAL repair tool – only works from your own computer (localhost).
   Open  http://localhost/greencity_project/fix_admin.php  once if the
   admin login ever fails, then DELETE this file.
------------------------------------------------------------------- */
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($ip, ['127.0.0.1', '::1'], true)) { http_response_code(403); exit('Only available on localhost.'); }

require_once __DIR__ . '/config/db.php';

$email = 'puja.lohar@auw.edu.bd';
$name  = 'Puja Lohar';
$hash  = password_hash('PUJA321', PASSWORD_DEFAULT);

$st = $pdo->prepare('SELECT admin_id FROM admins WHERE email = ?');
$st->execute([$email]);
if ($id = $st->fetchColumn()) {
    $pdo->prepare("UPDATE admins SET full_name = ?, password_hash = ?, is_active = 1 WHERE admin_id = ?")->execute([$name, $hash, $id]);
    $msg = 'Admin account repaired.';
} else {
    $pdo->prepare("INSERT INTO admins (full_name, email, password_hash, is_active) VALUES (?, ?, ?, 1)")->execute([$name, $email, $hash]);
    $msg = 'Admin account created.';
}
?>
<!doctype html><meta charset="utf-8"><title>Admin repair</title>
<h2><?= htmlspecialchars($msg) ?></h2>
<p>Email: <b><?= htmlspecialchars($email) ?></b><br>Password: <b>PUJA321</b></p>
<p><b>Now delete fix_admin.php</b>, then <a href="login.php">log in</a>.</p>
