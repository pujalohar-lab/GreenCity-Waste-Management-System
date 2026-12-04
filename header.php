<?php
require_once __DIR__ . '/functions.php';
$pageTitle = $pageTitle ?? 'GreenCity | Smart Waste Management';
$role      = user_role();
$self      = basename($_SERVER['SCRIPT_NAME']);

/* Menu depends on who is logged in. An array value = dropdown group. */
if ($role === 'Admin') {
    $menu = [
        'dashboard.php' => 'Dashboard',
        'Users' => ['admin_admins.php' => 'Admins', 'admin_supervisors.php' => 'Supervisors', 'admin_collectors.php' => 'Collectors',
                    'admin_users.php' => 'Citizens & records', 'admin_applications.php' => 'Job applications'],
        'Locations' => ['admin_wards.php' => 'Wards & zones', 'admin_routes.php' => 'Routes & schedules', 'admin_households.php' => 'Households',
                        'admin_locations.php' => 'SCP / Transfer / Landfill', 'bins.php' => 'Public bins'],
        'Vehicles' => ['admin_vehicles.php' => 'Vehicles', 'maintenance.php' => 'Maintenance'],
        'Operations' => ['assignments.php' => 'Assignments', 'monitoring.php' => 'Route monitoring', 'transport.php' => 'SCP → Transfer → Landfill',
                         'trips.php' => 'Trips & verification', 'issues.php' => 'Problems & missed', 'reports.php' => 'Complaints'],
        'Reports' => ['analytics.php' => 'Reports & analytics', 'waste_history.php' => 'Waste movement history', 'activity_log.php' => 'Activity log'],
        'admin_settings.php' => 'Settings',
    ];
} elseif ($role === 'Supervisor') {
    $menu = [
        'dashboard.php' => 'Dashboard',
        'assignments.php' => 'Assignments',
        'Monitoring' => ['monitoring.php' => 'Routes & households', 'transport.php' => 'SCP / Transfer / Landfill', 'trips.php' => 'Trips & verification'],
        'Fleet & staff' => ['sup_collectors.php' => 'Collectors', 'sup_vehicles.php' => 'Vehicles', 'maintenance.php' => 'Maintenance'],
        'issues.php' => 'Problems',
        'reports.php' => 'Complaints',
        'bins.php' => 'Bins',
    ];
} elseif ($role === 'Collector') {
    $menu = ['dashboard.php' => 'Dashboard', 'collection.php' => 'My Collection', 'my_trips.php' => 'My Trips', 'faqs.php' => 'FAQs'];
} elseif ($role === 'Citizen') {
    $menu = ['index.php' => 'Home', 'dashboard.php' => 'Dashboard', 'household.php' => 'My Household', 'schedule.php' => 'Schedule',
             'report.php' => 'Report Issue', 'my_complaints.php' => 'Track Complaint'];
} else {
    $menu = ['index.php' => 'Home', 'faqs.php' => 'FAQs', 'report.php' => 'Report an Issue', 'apply.php' => 'Apply for a Job'];
}
$unread = isset($pdo) ? unread_count($pdo) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($pageTitle) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="style.css">
</head>
<body>
<div class="top-strip"><div class="container top-inner"><span>Chittagong City Corporation · 41 Wards</span><span>Household → Small vehicle → SCP → Large vehicle → Transfer station → Landfill</span></div></div>

<header class="site-header">
  <div class="container nav-wrap">
    <a class="brand" href="index.php">
      <span class="brand-mark">G</span>
      <span><strong>GreenCity</strong><small>SMART WASTE MANAGEMENT</small></span>
    </a>

    <button class="menu-toggle" type="button" aria-label="Toggle menu"
            onclick="document.getElementById('mainNav').classList.toggle('open')">☰</button>

    <nav class="main-nav <?= count($menu) > 5 ? 'compact-nav' : '' ?>" id="mainNav">
      <?php foreach ($menu as $file => $label): ?>
        <?php if (is_array($label)): $isActive = array_key_exists($self, $label); ?>
          <div class="nav-group">
            <button type="button" class="nav-group-btn <?= $isActive ? 'active' : '' ?>"><?= h($file) ?> ▾</button>
            <div class="nav-drop">
              <?php foreach ($label as $f => $l): ?><a href="<?= h($f) ?>" class="<?= $self === $f ? 'active' : '' ?>"><?= h($l) ?></a><?php endforeach; ?>
            </div>
          </div>
        <?php else: ?>
          <a href="<?= h($file) ?>" class="<?= $self === $file ? 'active' : '' ?>"><?= h($label) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>

    <div class="nav-actions">
      <?php if (logged_in()): ?>
        <a class="bell <?= $self === 'notifications.php' ? 'active' : '' ?>" href="notifications.php" title="Notifications">🔔<?php if ($unread): ?><span class="bell-count"><?= $unread ?></span><?php endif; ?></a>
        <a class="profile-chip" href="profile.php" title="My profile">
          <span class="avatar"><?= h(strtoupper(substr(current_user()['name'], 0, 1))) ?></span>
          <span class="chip-name"><?= h(current_user()['name']) ?></span>
          <span class="role-tag role-<?= h(strtolower($role)) ?>"><?= h($role) ?></span>
        </a>
        <a class="btn btn-green btn-small" href="logout.php">Log out</a>
      <?php else: ?>
        <a class="login-link" href="login.php">Log in</a>
        <a class="btn btn-green btn-small" href="register.php">Create account</a>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="main-content">
<div class="container"><?php show_flash(); ?></div>
