<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';

$pageTitle = 'GreenCity | Cleaner streets, smarter communities';

/* ---------- Dashboard numbers (no Bin IDs are shown on the public page) ---------- */
$stats = [
    'bins'      => (int)$pdo->query("SELECT COUNT(*) FROM waste_bins")->fetchColumn(),
    'wards'     => (int)$pdo->query("SELECT COUNT(*) FROM wards")->fetchColumn(),
    'reports'   => (int)$pdo->query("SELECT COUNT(*) FROM reports")->fetchColumn(),
    'resolved'  => (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE status='Resolved'")->fetchColumn(),
    'attention' => (int)$pdo->query("SELECT COUNT(*) FROM waste_bins WHERE status <> 'Normal'")->fetchColumn(),
];
$flow = [
    'households' => (int)$pdo->query("SELECT COUNT(*) FROM households WHERE status = 'Active'")->fetchColumn(),
    'collected'  => (float)$pdo->query("SELECT COALESCE(SUM(quantity_kg),0) FROM collection_records WHERE status = 'Collected'")->fetchColumn(),
    'transport'  => (float)$pdo->query("SELECT COALESCE(SUM(load_kg),0) FROM vehicle_trips WHERE trip_type <> 'Household to SCP' AND status <> 'On Trip'")->fetchColumn(),
    'disposed'   => (float)$pdo->query("SELECT COALESCE(SUM(quantity_kg),0) FROM disposal_records WHERE status = 'Disposed'")->fetchColumn(),
];
$rate = $stats['reports'] > 0 ? round($stats['resolved'] * 100 / $stats['reports']) : 0;

// Bins per ward (all 41 wards of Chittagong City Corporation, Ward 1 ... Ward 41)
$wardRows = $pdo->query("SELECT w.ward_id, COUNT(b.bin_id) AS total
                         FROM wards w
                         LEFT JOIN waste_bins b ON b.ward_id = w.ward_id
                         GROUP BY w.ward_id ORDER BY w.ward_id")->fetchAll();
$wardLabels = array_map(fn($r) => ward_label($r['ward_id']), $wardRows);
$wardValues = array_map('intval', array_column($wardRows, 'total'));

// Bins by condition
$binStatus = ['Normal' => 0, 'Needs Collection' => 0, 'Urgent' => 0];
foreach ($pdo->query("SELECT status, COUNT(*) c FROM waste_bins GROUP BY status") as $r) { $binStatus[$r['status']] = (int)$r['c']; }

// Reports by progress
$repStatus = ['Pending' => 0, 'In Progress' => 0, 'Resolved' => 0];
foreach ($pdo->query("SELECT status, COUNT(*) c FROM reports GROUP BY status") as $r) { $repStatus[$r['status']] = (int)$r['c']; }

require __DIR__ . '/includes/header.php';
?>

<!-- ============ HERO (photo is shown sharp, at its natural quality) ============ -->
<section class="hero">
  <div class="container hero-grid">
    <div class="hero-text">
      <div class="eyebrow light"><span></span> A SMARTER WAY TO KEEP CHITTAGONG CLEAN</div>
      <h1>Cleaner streets.<br><em>Smarter</em> communities.</h1>
      <p>GreenCity serves all 41 wards of Chittagong City Corporation. It connects citizens, collectors, supervisors and administrators so that every kilogram of household waste is tracked from the doorstep to the landfill.</p>
      <div class="hero-buttons">
        <a class="btn btn-orange" href="report.php">Report a problem →</a>
        <a class="btn btn-outline" href="faqs.php">How it works</a>
      </div>
      <div class="hero-note">● A cleaner city starts with community action.</div>
    </div>
    <div class="hero-photo">
      <img src="assets/waste-bins.jpg" alt="A row of municipal waste bins beside a clean street" width="516" height="387">
    </div>
  </div>
</section>

<!-- ============ LIVE DASHBOARD ============ -->
<section class="section" id="dashboard">
  <div class="container">
    <div class="section-heading">
      <div class="eyebrow">GREENCITY AT A GLANCE</div>
      <h2>Live information that helps us <em>act faster.</em></h2>
      <p class="section-intro">These numbers update automatically from the GreenCity database every time a bin is added or a report is handled, across all 41 wards of Chittagong City Corporation.</p>
    </div>

    <div class="stats-grid">
      <div class="stat-card"><span>Registered waste bins</span><strong><?= $stats['bins'] ?></strong><small>Across all wards</small></div>
      <div class="stat-card"><span>Wards covered</span><strong><?= $stats['wards'] ?></strong><small>Chittagong City Corporation</small></div>
      <div class="stat-card"><span>Complaints received</span><strong><?= $stats['reports'] ?></strong><small>Submitted by citizens</small></div>
      <div class="stat-card"><span>Issues resolved</span><strong><?= $stats['resolved'] ?></strong><small><?= $rate ?>% resolution rate</small></div>
    </div>

    <div class="stats-grid">
      <div class="stat-card"><span>Registered households</span><strong><?= $flow['households'] ?></strong><small>Linked to wards &amp; routes</small></div>
      <div class="stat-card"><span>Waste collected</span><strong><?= number_format($flow['collected'] / 1000, 2) ?> t</strong><small>From households</small></div>
      <div class="stat-card"><span>Waste transported</span><strong><?= number_format($flow['transport'] / 1000, 2) ?> t</strong><small>By large vehicles</small></div>
      <div class="stat-card"><span>Waste disposed</span><strong><?= number_format($flow['disposed'] / 1000, 2) ?> t</strong><small>Final disposal records</small></div>
    </div>

    <div class="chart-grid home-charts">
      <div class="chart-card chart-wide">
        <div class="chart-head"><h3>Waste bins per ward (Ward 1 – 41)</h3></div>
        <canvas class="hchart" data-title="Waste bins per ward"
                data-labels="<?= h(json_encode($wardLabels)) ?>" data-values="<?= h(json_encode($wardValues)) ?>"></canvas>
      </div>
      <div class="chart-card">
        <div class="chart-head"><h3>Bin condition</h3></div>
        <canvas class="hchart" data-title="Bin condition"
                data-labels="<?= h(json_encode(array_keys($binStatus))) ?>" data-values="<?= h(json_encode(array_values($binStatus))) ?>"></canvas>
      </div>
      <div class="chart-card">
        <div class="chart-head"><h3>Citizen reports by progress</h3></div>
        <canvas class="hchart" data-title="Citizen reports by progress"
                data-labels="<?= h(json_encode(array_keys($repStatus))) ?>" data-values="<?= h(json_encode(array_values($repStatus))) ?>"></canvas>
      </div>
    </div>
  </div>
</section>

<!-- ============ ABOUT US ============ -->
<section class="section section-soft" id="about">
  <div class="container about-grid">
    <div>
      <div class="eyebrow">ABOUT US</div>
      <h2 class="big-h2">Better waste services through <em>shared responsibility.</em></h2>
      <p>GreenCity is a smart municipal waste management platform built on a simple idea: a clean city is made by people and by data working together. Every waste bin in Chittagong City Corporation is registered with its own Bin ID, ward (1 to 41), area / road, landmark and exact position, so the right team can reach the right bin at the right time.</p>
      <p>Collectors pick up waste from every registered household and unload it at the Secondary Collection Point. Large trucks carry it to the transfer station and then to the landfill. Supervisors verify every trip, and administrators see the complete history of each Waste Batch. Citizens register their household, see the schedule and track their complaints.</p>
    </div>
    <div class="mission-card">
      <h3>Our mission</h3>
      <p>To make every neighbourhood cleaner by turning waste complaints into fast, trackable action, and by using accurate bin records to plan collection before bins overflow.</p>
      <h3>Our promise</h3>
      <p>Every report receives a reference number. You will always see whether your report is resolved.</p>
    </div>
  </div>
</section>

<!-- ============ WHAT WE DO / PROVIDE ============ -->
<section class="section">
  <div class="container">
    <div class="section-heading">
      <div class="eyebrow">WHAT WE DO &amp; WHAT WE PROVIDE</div>
      <h2>Everything a clean city needs, <em>in one place.</em></h2>
    </div>
    <div class="card-grid">
      <div class="info-card"><div class="icon">📍</div><h3>Exact bin identification</h3><p>Each bin has a unique Bin ID, ward number, area / road, landmark and exact position, so nobody wastes time searching.</p></div>
      <div class="info-card"><div class="icon">📣</div><h3>Easy issue reporting</h3><p>Citizens report overflowing, damaged or missed bins in under a minute and receive a reference number.</p></div>
      <div class="info-card"><div class="icon">✅</div><h3>Transparent progress</h3><p>Your dashboard shows every report you submitted and marks it <strong>Resolved</strong> once the bin has been cleaned.</p></div>
      <div class="info-card"><div class="icon">🧹</div><h3>Household collection</h3><p>Collectors see their route, households and vehicle, then mark every household Collected or Not Collected with the quantity.</p></div>
      <div class="info-card"><div class="icon">📊</div><h3>Live monitoring</h3><p>Administrators see bin conditions, report progress and all 41 wards in a single dashboard.</p></div>
      <div class="info-card"><div class="icon">🤝</div><h3>Careers in public service</h3><p>Eligible young people can apply to join our team as collectors or supervisors through the Apply for a Job page.</p></div>
    </div>
  </div>
</section>

<!-- ============ HOW IT WORKS ============ -->
<section class="section section-soft">
  <div class="container">
    <div class="section-heading">
      <div class="eyebrow">HOW IT WORKS</div>
      <h2>Four simple steps from <em>problem to clean street.</em></h2>
    </div>
    <div class="steps-grid">
      <div class="step"><span>1</span><h3>Create an account</h3><p>Register as a citizen with your email and password.</p></div>
      <div class="step"><span>2</span><h3>Report the issue</h3><p>Choose your ward (1 to 41), area / road, landmark and (if you know it) the Bin ID, then describe the problem.</p></div>
      <div class="step"><span>3</span><h3>Supervisors take action</h3><p>Supervisors assign collectors and vehicles, handle missed collections and verify every trip.</p></div>
      <div class="step"><span>4</span><h3>You see the result</h3><p>Your report shows <strong>Resolved</strong> in your dashboard.</p></div>
    </div>
  </div>
</section>

<section class="cta-band">
  <div class="container cta-inner">
    <div>
      <div class="eyebrow light">YOUR NEIGHBOURHOOD MATTERS</div>
      <h2>See a waste problem? <em>Tell us about it.</em></h2>
      <p>Submit a report with the location and details so the service team can take action.</p>
    </div>
    <a class="btn btn-orange" href="report.php">Report an issue →</a>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
