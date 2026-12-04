<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/functions.php';
require_role(['Supervisor', 'Admin']);

$pageTitle = 'Citizen complaints | GreenCity';
$scope = scope_wards($pdo);
[$byAdmin, $bySup] = actor_ids();       // who is logged in: admin_id or supervisor_id

/* ----------------------------- Update a report (and its bin) ----------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!allowed($pdo, 'supervisor_handle_complaints')) { flash('Updating complaints is disabled for supervisors by the administrator.', 'error'); go('reports.php'); }
    $reportId  = (int)($_POST['report_id'] ?? 0);
    $status    = $_POST['status'] ?? '';
    $binId     = (int)($_POST['bin_id'] ?? 0);
    $binStatus = $_POST['bin_status'] ?? '';
    $fillRaw   = trim($_POST['fill_level'] ?? '');
    $cleaned   = !empty($_POST['cleaned']);

    $rp = $pdo->prepare('SELECT report_id, ward_id, citizen_id, status FROM reports WHERE report_id = ?');
    $rp->execute([$reportId]);
    $report = $rp->fetch();

    if ($report && $scope !== null && !in_array((int)$report['ward_id'], $scope, true)) { $report = null; }
    if (!$report || !in_array($status, REPORT_STATUSES, true)) {
        flash('Invalid report or status.', 'error');
        go('reports.php');
    }

    try {
        $pdo->beginTransaction();

        // The chosen bin must be in the same ward as the report
        $binOk = false;
        if ($binId > 0) {
            $bc = $pdo->prepare('SELECT 1 FROM waste_bins WHERE bin_id = ? AND ward_id = ?');
            $bc->execute([$binId, $report['ward_id']]);
            $binOk = (bool)$bc->fetch();
            if (!$binOk) { throw new RuntimeException('The selected bin is not in this report\'s ward.'); }
        }

        if ($binOk) {
            if ($cleaned) {
                $pdo->prepare("UPDATE waste_bins SET fill_level = 0, status = 'Normal', last_collected_at = NOW(), updated_by_admin = ?, updated_by_supervisor = ? WHERE bin_id = ?")
                    ->execute([$byAdmin, $bySup, $binId]);
                $pdo->prepare("INSERT INTO bin_cleaning_records (bin_id, report_id, supervisor_id, admin_id, cleaned_at, notes) VALUES (?, ?, ?, ?, NOW(), 'Cleaned after citizen report')")
                    ->execute([$binId, $reportId, $bySup, $byAdmin]);
            } else {
                if (in_array($binStatus, BIN_STATUSES, true)) {
                    $pdo->prepare('UPDATE waste_bins SET status = ?, updated_by_admin = ?, updated_by_supervisor = ? WHERE bin_id = ?')->execute([$binStatus, $byAdmin, $bySup, $binId]);
                }
                if ($fillRaw !== '' && is_numeric($fillRaw)) {
                    $pdo->prepare('UPDATE waste_bins SET fill_level = ?, updated_by_admin = ?, updated_by_supervisor = ? WHERE bin_id = ?')
                        ->execute([max(0, min(100, (int)$fillRaw)), $byAdmin, $bySup, $binId]);
                }
            }
        }

        $pdo->prepare('UPDATE reports
                       SET status = ?, bin_id = ?, updated_at = NOW(), updated_by_admin = ?, updated_by_supervisor = ?,
                           resolved_at = CASE WHEN ? = \'Resolved\' THEN NOW() ELSE NULL END
                       WHERE report_id = ?')
            ->execute([$status, $binOk ? $binId : null, $byAdmin, $bySup, $status, $reportId]);

        if ($status !== $report['status']) {
            notify($pdo, 'Citizen', (int)$report['citizen_id'], 'Your complaint ' . ref_code($reportId) . ' is now: ' . $status . '.');
        }
        log_activity($pdo, 'Complaint updated', ref_code($reportId) . ' → ' . $status);
        $pdo->commit();
        flash(ref_code($reportId) . ' updated: ' . $status . '.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash('Could not update: ' . $e->getMessage(), 'error');
    }

    $back = $_POST['back'] ?? '';
    go('reports.php' . (preg_match('/^[A-Za-z0-9_=&%+.\-]+$/', $back) ? '?' . $back : ''));
}

/* ----------------------------- Search + filters ----------------------------- */
$q     = trim($_GET['search'] ?? '');
$fWard = (int)($_GET['ward'] ?? 0);
$fStat = $_GET['status'] ?? '';
$fYear = (int)($_GET['year'] ?? 0);      // 0 = all years
$yearList = array_map('intval', $pdo->query('SELECT DISTINCT YEAR(created_at) FROM reports WHERE created_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
$yearList = array_values(array_unique(array_merge($yearList, [(int)date('Y')])));
rsort($yearList);
if (!in_array($fYear, $yearList, true)) { $fYear = 0; }

$sql = 'SELECT r.*, b.bin_code, b.bin_position, b.status AS bin_status, b.fill_level
        FROM reports r
        LEFT JOIN waste_bins b ON b.bin_id = r.bin_id
        WHERE 1=1' . scope_sql($scope, 'r.ward_id');
$args = [];
if ($q !== '') {
    $sql .= ' AND (b.bin_code LIKE ? OR r.area_road LIKE ? OR r.zip_code LIKE ? OR r.landmark LIKE ?
               OR r.citizen_name LIKE ? OR r.issue_type LIKE ? OR r.details LIKE ?
               OR CAST(r.report_id AS CHAR) = ? OR CAST(r.ward_id AS CHAR) = ?)';
    array_push($args, ...array_fill(0, 7, "%{$q}%"));
    $digits = ltrim(preg_replace('/\D/', '', $q), '0');    // "GC-00012" -> "12", "Ward 5" -> "5"
    $args[] = $digits;
    $args[] = $digits;
}
if ($fWard > 0)                                 { $sql .= ' AND r.ward_id = ?';  $args[] = $fWard; }
if (in_array($fStat, REPORT_STATUSES, true))    { $sql .= ' AND r.status = ?';   $args[] = $fStat; }
if ($fYear > 0)                                 { $sql .= ' AND YEAR(r.created_at) = ?'; $args[] = $fYear; }
$sql .= ' ORDER BY FIELD(r.status, \'Pending\', \'In Progress\', \'Resolved\'), r.created_at DESC';
$st = $pdo->prepare($sql);
$st->execute($args);
$rows = $st->fetchAll();

// Bins grouped by ward, so supervisors can pick the exact bin for a report
$binsByWard = [];
foreach ($pdo->query('SELECT bin_id, bin_code, ward_id, area_road, bin_position FROM waste_bins ORDER BY bin_code') as $b) {
    $binsByWard[$b['ward_id']][] = $b;
}
$wards = $pdo->query('SELECT ward_id FROM wards WHERE 1=1' . scope_sql($scope, 'ward_id') . ' ORDER BY ward_id')->fetchAll(PDO::FETCH_COLUMN);
$back = http_build_query(array_filter(['search' => $q, 'ward' => $fWard ?: null, 'status' => $fStat, 'year' => $fYear ?: null]));

require __DIR__ . '/includes/header.php';
?>
<section class="section dashboard">
  <div class="container">
    <div class="eyebrow"><?= h(strtoupper(user_role())) ?> WORKSPACE</div>
    <h1>Citizen <em>complaints</em></h1>
    <p class="muted">Search by report number, Bin ID, ward number, area / road, zip code, landmark or citizen name. Open <strong>Update</strong> to change the report status and the condition of the exact bin. Every status change is sent to the citizen as a notification.</p>

    <form class="filter-bar" method="get">
      <input name="search" value="<?= h($q) ?>" placeholder="Search GC-00012, B-104, Ward 5, road, landmark, citizen...">
      <select name="ward">
        <option value="0">All wards</option>
        <?php foreach ($wards as $w): ?>
          <option value="<?= (int)$w ?>" <?= $fWard === (int)$w ? 'selected' : '' ?>><?= h(ward_label($w)) ?></option>
        <?php endforeach; ?>
      </select>
      <select name="status">
        <option value="">All statuses</option>
        <?php foreach (REPORT_STATUSES as $s): ?><option <?= $fStat === $s ? 'selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?>
      </select>
      <select name="year">
        <option value="0">All years</option>
        <?php foreach ($yearList as $yy): ?><option value="<?= $yy ?>" <?= $fYear === $yy ? 'selected' : '' ?>><?= $yy ?></option><?php endforeach; ?>
      </select>
      <button class="btn btn-green">Search</button>
      <a class="btn btn-outline-green" href="reports.php">Reset</a>
    </form>

    <p class="muted small"><?= count($rows) ?> report(s) found<?= $fYear ? ' in ' . $fYear : '' ?></p>
    <div class="table-wrap">
      <table class="data-table wide">
        <thead><tr><th>Report</th><th>Citizen</th><th>Ward · area / road · landmark</th><th>Issue</th><th>Bin</th><th>Status &amp; update</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $locBins = $binsByWard[$r['ward_id']] ?? []; ?>
          <tr>
            <td><strong><?= h(ref_code((int)$r['report_id'])) ?></strong><small class="block muted"><?= h(fmt_date($r['created_at'], 'd M Y, H:i')) ?></small></td>
            <td><?= h($r['citizen_name']) ?><small class="block muted"><?= h($r['phone'] ?: 'No phone') ?></small></td>
            <td><strong><?= h(ward_label($r['ward_id'])) ?></strong>
                <small class="block"><?= h($r['area_road']) ?><?= $r['zip_code'] ? ' — ' . h($r['zip_code']) : '' ?></small>
                <small class="block muted">Landmark: <?= h($r['landmark']) ?></small>
                <?php if ($r['latitude'] !== null && $r['longitude'] !== null): ?>
                  <small class="block muted">Lat/Long: <?= h($r['latitude'] + 0) ?>, <?= h($r['longitude'] + 0) ?></small>
                <?php endif; ?></td>
            <td><strong><?= h($r['issue_type']) ?></strong><small class="block"><?= h($r['details']) ?></small>
                <?php if ($r['image_path']): ?><a href="<?= h($r['image_path']) ?>" target="_blank"><img class="complaint-img" src="<?= h($r['image_path']) ?>" alt="Complaint photo"></a><?php endif; ?>
                <?php if ($r['household_id']): ?><small class="block muted">Household <?= h(hh_code($r['household_id'])) ?></small><?php endif; ?></td>
            <td>
              <?php if ($r['bin_code']): ?>
                <strong class="bin-code"><?= h($r['bin_code']) ?></strong>
                <small class="block muted"><?= h($r['bin_position'] ?: '') ?></small>
                <span class="status-pill <?= h(css_class($r['bin_status'])) ?>"><?= h($r['bin_status']) ?> · <?= (int)$r['fill_level'] ?>%</span>
              <?php else: ?>
                <span class="muted">Not identified yet</span>
              <?php endif; ?>
            </td>
            <td>
              <span class="status-pill <?= h(css_class($r['status'])) ?>"><?= h($r['status']) ?></span>
              <details class="edit-details">
                <summary>Update</summary>
                <form method="post" class="edit-form">
                  <?= csrf_field() ?><input type="hidden" name="back" value="<?= h($back) ?>">
                  <input type="hidden" name="report_id" value="<?= (int)$r['report_id'] ?>">

                  <label>Report status
                    <select name="status"><?php foreach (REPORT_STATUSES as $s): ?><option <?= $r['status'] === $s ? 'selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select>
                  </label>

                  <label>Exact bin (in this ward)
                    <select name="bin_id">
                      <option value="0">— none / not identified —</option>
                      <?php foreach ($locBins as $lb): ?>
                        <option value="<?= (int)$lb['bin_id'] ?>" <?= (int)$r['bin_id'] === (int)$lb['bin_id'] ? 'selected' : '' ?>>
                          <?= h($lb['bin_code'] . ' — ' . $lb['area_road']) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <?php if (!$locBins): ?><small class="muted">No bin is registered in this ward yet. Admin can add one in Bins.</small><?php endif; ?>

                  <label>Bin condition
                    <select name="bin_status"><option value="">No change</option><?php foreach (BIN_STATUSES as $s): ?><option><?= h($s) ?></option><?php endforeach; ?></select>
                  </label>
                  <label>Bin fill level % <input type="number" name="fill_level" min="0" max="100" placeholder="No change"></label>
                  <label class="check"><input type="checkbox" name="cleaned" value="1"> Bin has been cleaned (sets 0% and Normal)</label>
                  <button class="btn btn-green btn-xs">Save update</button>
                </form>
              </details>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="empty-state">No matching reports found.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
