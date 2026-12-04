<?php
/* ------------------------------------------------------------------
   Yearly / monthly analytics (used by analytics.php, Admin only)
   - "All years"  -> charts compare years (GROUP BY YEAR(date))
   - one year     -> charts show Jan..Dec of that year (WHERE YEAR(date)=? GROUP BY MONTH(date))
   Every number comes from live SQL, so new 2026 records appear after a refresh.
------------------------------------------------------------------- */
$yrows = $pdo->query("SELECT y FROM (
        SELECT YEAR(created_at) y FROM reports UNION SELECT YEAR(created_at) FROM waste_batches
        UNION SELECT YEAR(collected_at) FROM collection_records UNION SELECT YEAR(started_at) FROM vehicle_trips
        UNION SELECT YEAR(reported_at) FROM maintenance_records) t WHERE y IS NOT NULL ORDER BY y")->fetchAll(PDO::FETCH_COLUMN);
$yearList = array_values(array_unique(array_merge(array_map('intval', $yrows), [(int)date('Y')])));
sort($yearList);
$selYear = $_GET['year'] ?? 'all';
$selYear = ($selYear !== 'all' && in_array((int)$selYear, $yearList, true)) ? (int)$selYear : 'all';
$isAll   = $selYear === 'all';
$MONTHS  = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$xLabels = $isAll ? array_map('strval', $yearList) : $MONTHS;
$periodWord = $isAll ? 'per year' : 'per month – ' . $selYear;
$scopeWord  = $isAll ? 'all years' : (string)$selYear;

/* Builds one series: $col = date column, $agg = COUNT/SUM expression, $from = FROM/JOIN part, $where = extra filter */
$series = function (string $col, string $agg, string $from, string $where = '1=1', ?int $forYear = null) use ($pdo, $isAll, $selYear, $yearList) {
    $y = $forYear ?? ($isAll ? null : $selYear);
    if ($y === null) {
        $q = $pdo->query("SELECT YEAR($col) k, $agg v FROM $from WHERE $where GROUP BY YEAR($col)");
        $keys = $yearList;
    } else {
        $q = $pdo->prepare("SELECT MONTH($col) k, $agg v FROM $from WHERE $where AND YEAR($col) = ? GROUP BY MONTH($col)");
        $q->execute([$y]);
        $keys = range(1, 12);
    }
    $map = [];
    foreach ($q->fetchAll() as $r) { $map[(int)$r['k']] = round((float)$r['v'], 1); }
    return array_map(fn($k) => $map[$k] ?? 0, $keys);   // months/years with no records show 0
};
$yFilter = fn(string $col) => $isAll ? '1=1' : "YEAR($col) = " . (int)$selYear;   // value is a validated integer
$grouped = function (string $sql) use ($pdo) { return $pdo->query($sql)->fetchAll(); };

$sComplaints = $series('created_at', 'COUNT(*)', 'reports');
$sWaste      = $series('collected_at', 'SUM(quantity_kg)', 'collection_records', "status = 'Collected'");
$sTrips      = $series('started_at', 'COUNT(*)', 'vehicle_trips', "status <> 'On Trip'");
$sMaint      = $series('reported_at', 'COUNT(*)', 'maintenance_records');
$sStatus = [];
foreach (REPORT_STATUSES as $st) { $sStatus[$st] = $series('created_at', 'COUNT(*)', 'reports', 'status = ' . $pdo->quote($st)); }
$sDisposed   = $series('disposal_date', 'SUM(quantity_kg)', 'disposal_records', "status = 'Disposed'");

$pieCat  = $grouped("SELECT issue_type k, COUNT(*) v FROM reports WHERE " . $yFilter('created_at') . " GROUP BY issue_type ORDER BY v DESC");
$donut   = $grouped("SELECT status k, COUNT(*) v FROM collection_records WHERE " . $yFilter('collected_at') . " GROUP BY status ORDER BY v DESC");
$topWard = $grouped("SELECT h.ward_id k, SUM(cr.quantity_kg) v FROM collection_records cr JOIN households h ON h.household_id = cr.household_id
                     WHERE cr.status = 'Collected' AND " . $yFilter('cr.collected_at') . " GROUP BY h.ward_id ORDER BY v DESC LIMIT 5");
$vType   = $grouped("SELECT trip_type k, COUNT(*) v FROM vehicle_trips WHERE status <> 'On Trip' AND " . $yFilter('started_at') . " GROUP BY trip_type");

$prevYear = $isAll ? null : $selYear - 1;
$cmpNow  = $isAll ? [] : $sComplaints;
$cmpPrev = $isAll ? [] : $series('created_at', 'COUNT(*)', 'reports', '1=1', $prevYear);
$cmpWNow = $isAll ? [] : $sWaste;
$cmpWPrev= $isAll ? [] : $series('collected_at', 'SUM(quantity_kg)', 'collection_records', "status = 'Collected'", $prevYear);

$sumC   = array_sum($sComplaints);
$sumRes = array_sum($sStatus['Resolved'] ?? []);
$cards  = ['complaints' => $sumC, 'waste' => array_sum($sWaste), 'trips' => array_sum($sTrips), 'resolved' => $sumC ? round($sumRes * 100 / $sumC) : 0];

$chartData = [
    'labels' => $xLabels,
    'complaints' => $sComplaints, 'waste' => $sWaste, 'trips' => $sTrips, 'maint' => $sMaint, 'disposed' => $sDisposed,
    'status' => $sStatus,
    'pie'   => ['labels' => array_column($pieCat, 'k'), 'values' => array_map('floatval', array_column($pieCat, 'v'))],
    'donut' => ['labels' => array_column($donut, 'k'), 'values' => array_map('floatval', array_column($donut, 'v'))],
    'wards' => ['labels' => array_map(fn($r) => ward_label($r['k']), $topWard), 'values' => array_map(fn($r) => round((float)$r['v'], 1), $topWard)],
    'vtype' => ['labels' => array_column($vType, 'k'), 'values' => array_map('floatval', array_column($vType, 'v'))],
    'cmp'   => $isAll ? null : ['now' => $selYear, 'prev' => $prevYear, 'c' => [$cmpNow, $cmpPrev], 'w' => [$cmpWNow, $cmpWPrev]],
];
?>
<div class="year-analytics">
  <div class="year-head">
    <div><h2 class="section-subtitle">Year &amp; month <em>charts</em></h2>
      <p class="muted"><?= $isAll ? 'Comparing every year in the database. Choose a year to see it month by month.' : 'Showing ' . $selYear . ' month by month (Jan – Dec). Months without records show 0.' ?></p></div>
    <form method="get" class="year-form">
      <?php foreach (['period', 'from', 'to'] as $keep): if (isset($_GET[$keep])): ?><input type="hidden" name="<?= $keep ?>" value="<?= h((string)$_GET[$keep]) ?>"><?php endif; endforeach; ?>
      <label>Year
        <select name="year" onchange="this.form.submit()">
          <option value="all"<?= $isAll ? ' selected' : '' ?>>All years</option>
          <?php foreach (array_reverse($yearList) as $yy): ?><option value="<?= $yy ?>"<?= $selYear === $yy ? ' selected' : '' ?>><?= $yy ?></option><?php endforeach; ?>
        </select></label>
    </form>
  </div>

  <div class="stats-grid">
    <div class="stat-card"><span>Complaints (<?= h($scopeWord) ?>)</span><strong><?= number_format($cards['complaints']) ?></strong></div>
    <div class="stat-card"><span>Waste collected (<?= h($scopeWord) ?>)</span><strong><?= number_format($cards['waste'], 1) ?></strong><small>kg</small></div>
    <div class="stat-card"><span>Trips completed (<?= h($scopeWord) ?>)</span><strong><?= number_format($cards['trips']) ?></strong></div>
    <div class="stat-card"><span>Complaints resolved</span><strong><?= $cards['resolved'] ?>%</strong></div>
  </div>

  <div class="chart-grid two">
    <?php
    $ycards = [
        ['complaints', 'Complaints ' . $periodWord, 'Bar'],
        ['waste', 'Waste collected (kg) ' . $periodWord, 'Line'],
        ['trips', 'Trips completed ' . $periodWord, 'Area'],
        ['status', 'Complaints by status ' . $periodWord, 'Stacked bar'],
        ['maint', 'Vehicle maintenance records ' . $periodWord, 'Bar'],
        ['disposed', 'Waste finally disposed (kg) ' . $periodWord, 'Line'],
        ['pie', 'Complaints by category – ' . $scopeWord, 'Pie'],
        ['donut', 'Household collections: collected vs missed – ' . $scopeWord, 'Donut'],
        ['wards', 'Top 5 wards by waste (kg) – ' . $scopeWord, 'Horizontal bar'],
        ['vtype', 'Vehicle trips by type – ' . $scopeWord, 'Polar area'],
    ];
    if (!$isAll) {
        $ycards[] = ['cmpc', "Complaints: $selYear vs $prevYear", 'Line'];
        $ycards[] = ['cmpw', "Waste collected (kg): $selYear vs $prevYear", 'Line'];
    }
    foreach ($ycards as [$id, $title, $type]): ?>
      <div class="chart-card"><div class="chart-head"><h3><?= h($title) ?> <small class="chart-type"><?= h($type) ?></small></h3>
        <button class="btn btn-outline-green btn-xs" type="button" data-ydownload="<?= h($id) ?>">Download PNG</button></div>
        <div class="ychart-box"><canvas class="ychart" id="ychart-<?= h($id) ?>" data-title="<?= h($title) ?>"></canvas></div></div>
    <?php endforeach; ?>
  </div>
</div>
<script id="year-chart-data" type="application/json"><?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="assets/chart.umd.min.js"></script>
<script src="assets/analytics-charts.js"></script>
