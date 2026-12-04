<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

$pageTitle = 'Notifications | GreenCity';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE recipient_role = ? AND recipient_id = ?')->execute([user_role(), user_id()]);
    flash('All notifications marked as read.');
    go('notifications.php');
}
$q = $pdo->prepare('SELECT * FROM notifications WHERE recipient_role = ? AND recipient_id = ? ORDER BY created_at DESC, notification_id DESC LIMIT 100');
$q->execute([user_role(), user_id()]);
$rows = $q->fetchAll();
require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="dash-head">
      <div><div class="eyebrow">MESSAGES</div><h1>My <em>notifications</em></h1></div>
      <form method="post"><?= csrf_field() ?><button class="btn btn-outline-green">Mark all as read</button></form>
    </div>
    <?php foreach ($rows as $n): ?>
      <div class="notif <?= $n['is_read'] ? '' : 'unread' ?>"><strong><?= h($n['message']) ?></strong><small class="block muted"><?= h(fmt_date($n['created_at'], 'd M Y, H:i')) ?></small></div>
    <?php endforeach; ?>
    <?php if (!$rows): ?><p class="empty-state">You have no notifications yet.</p><?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
