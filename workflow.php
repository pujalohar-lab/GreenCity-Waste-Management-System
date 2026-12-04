<?php
/* =====================================================================
   includes/workflow.php
   Every rule of the waste movement lives here, so that no page can skip
   a stage:
   Household -> Small Vehicle -> SCP -> Large Vehicle -> Transfer Station
   -> Large Vehicle -> Landfill -> Final Disposal Record
   Each function throws FlowError with a clear message when a rule is broken.
   Every function is called inside run_flow(), i.e. inside ONE transaction.
   ===================================================================== */
require_once __DIR__ . '/functions.php';

class FlowError extends RuntimeException {}
function fail(string $message): void { throw new FlowError($message); }

/* Runs $fn in a transaction. Shows the success / error message as a flash. */
function run_flow(PDO $pdo, callable $fn, string $successMessage = ''): bool
{
    try {
        $pdo->beginTransaction();
        $msg = $fn();
        $pdo->commit();
        flash(is_string($msg) && $msg !== '' ? $msg : ($successMessage ?: 'Saved.'));
        return true;
    } catch (FlowError $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash($e->getMessage(), 'error');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash('Database error: ' . $e->getMessage(), 'error');
    }
    return false;
}

function fetch_one(PDO $pdo, string $sql, array $args = []): ?array
{
    $q = $pdo->prepare($sql);
    $q->execute($args);
    $r = $q->fetch();
    return $r ?: null;
}

function vehicle_lock(PDO $pdo, int $id): array
{
    $v = fetch_one($pdo, 'SELECT * FROM vehicles WHERE vehicle_id = ? FOR UPDATE', [$id]);
    if (!$v) { fail('Vehicle not found.'); }
    return $v;
}

/* A vehicle may receive a new job only when it is Available and has no active job */
function check_vehicle_free(PDO $pdo, array $v): void
{
    if ($v['current_status'] === 'Under Maintenance') { fail(veh_code($v['vehicle_id']) . ' is under maintenance and cannot be assigned.'); }
    if ($v['current_status'] === 'Out of Service')    { fail(veh_code($v['vehicle_id']) . ' is out of service and cannot be assigned.'); }
    if ($v['current_status'] !== 'Available')         { fail(veh_code($v['vehicle_id']) . ' is already ' . $v['current_status'] . ' – it cannot receive a conflicting assignment.'); }
    $a = fetch_one($pdo, "SELECT assignment_id FROM assignments WHERE vehicle_id = ? AND status IN ('Assigned','In Progress') LIMIT 1", [$v['vehicle_id']]);
    $t = fetch_one($pdo, "SELECT trip_id FROM vehicle_trips WHERE vehicle_id = ? AND status = 'On Trip' LIMIT 1", [$v['vehicle_id']]);
    if ($a || $t) { fail(veh_code($v['vehicle_id']) . ' already has an active assignment or trip.'); }
}

/* After a job ends: vehicle becomes Available again (unless it has another active job) */
function release_vehicle(PDO $pdo, int $vehicleId): void
{
    $a = fetch_one($pdo, "SELECT 1 FROM assignments WHERE vehicle_id = ? AND status IN ('Assigned','In Progress') LIMIT 1", [$vehicleId]);
    $t = fetch_one($pdo, "SELECT 1 FROM vehicle_trips WHERE vehicle_id = ? AND status = 'On Trip' LIMIT 1", [$vehicleId]);
    $new = $t ? 'On Trip' : ($a ? 'Assigned' : 'Available');
    $pdo->prepare("UPDATE vehicles SET current_status = ? WHERE vehicle_id = ? AND current_status IN ('Assigned','On Trip')")
        ->execute([$new, $vehicleId]);
}

function check_scope_ward(PDO $pdo, int $wardId): void
{
    $scope = scope_wards($pdo);
    if ($scope !== null && !in_array($wardId, $scope, true)) { fail(ward_label($wardId) . ' is not one of your assigned wards.'); }
}

/* ===================== 1. ASSIGNMENTS (collector + small vehicle + route) ===================== */
function create_assignment(PDO $pdo, string $date, int $collectorId, int $vehicleId, int $routeId): string
{
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) { fail('Please choose a valid date.'); }
    if ($date < date('Y-m-d')) { fail('An assignment cannot be created for a past date.'); }

    $route = fetch_one($pdo, 'SELECT * FROM routes WHERE route_id = ? AND is_active = 1', [$routeId]);
    if (!$route) { fail('Please choose an active collection route.'); }
    check_scope_ward($pdo, (int)$route['ward_id']);

    $col = fetch_one($pdo, 'SELECT * FROM collectors WHERE collector_id = ?', [$collectorId]);
    if (!$col) { fail('Collector not found.'); }
    if ($col['employment_status'] !== 'Active') { fail($col['full_name'] . ' is ' . $col['employment_status'] . ' and cannot receive work.'); }

    $v = vehicle_lock($pdo, $vehicleId);
    if ($v['vehicle_type'] !== 'Small') { fail('A large vehicle cannot perform household collection. Choose a small collection vehicle.'); }
    check_vehicle_free($pdo, $v);

    if (fetch_one($pdo, "SELECT 1 FROM assignments WHERE collector_id = ? AND assignment_date = ? AND status IN ('Assigned','In Progress')", [$collectorId, $date])) {
        fail($col['full_name'] . ' already has an active assignment on ' . fmt_date($date) . '.');
    }
    if (fetch_one($pdo, "SELECT 1 FROM assignments WHERE route_id = ? AND assignment_date = ? AND status IN ('Assigned','In Progress','Completed','Verified')", [$routeId, $date])) {
        fail('Route ' . $route['route_code'] . ' is already assigned on ' . fmt_date($date) . '.');
    }

    $pdo->prepare('INSERT INTO assignments (assignment_date, collector_id, vehicle_id, route_id, status, assigned_role, assigned_by, assigned_at)
                   VALUES (?, ?, ?, ?, \'Assigned\', ?, ?, NOW())')
        ->execute([$date, $collectorId, $vehicleId, $routeId, user_role(), user_id()]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE vehicles SET current_status = 'Assigned' WHERE vehicle_id = ?")->execute([$vehicleId]);

    notify($pdo, 'Collector', $collectorId, 'New assignment ' . asg_code($id) . ': route ' . $route['route_code'] . ' with ' . $v['registration_no'] . ' on ' . fmt_date($date) . '.');
    log_activity($pdo, 'Assignment created', asg_code($id) . " collector #{$collectorId}, vehicle " . veh_code($vehicleId) . ", route {$route['route_code']}, {$date}");
    return 'Assignment ' . asg_code($id) . ' created.';
}

function cancel_assignment(PDO $pdo, int $id): string
{
    $a = fetch_one($pdo, 'SELECT a.*, r.ward_id FROM assignments a JOIN routes r ON r.route_id = a.route_id WHERE a.assignment_id = ? FOR UPDATE', [$id]);
    if (!$a) { fail('Assignment not found.'); }
    check_scope_ward($pdo, (int)$a['ward_id']);
    if ($a['status'] !== 'Assigned') { fail('Only assignments that have not started can be cancelled.'); }
    $pdo->prepare("UPDATE assignments SET status = 'Cancelled' WHERE assignment_id = ?")->execute([$id]);
    release_vehicle($pdo, (int)$a['vehicle_id']);
    notify($pdo, 'Collector', (int)$a['collector_id'], 'Assignment ' . asg_code($id) . ' was cancelled.');
    log_activity($pdo, 'Assignment cancelled', asg_code($id));
    return asg_code($id) . ' cancelled.';
}

/* ===================== 2. HOUSEHOLD COLLECTION (small vehicle) ===================== */
function collector_assignment(PDO $pdo, int $assignmentId, int $collectorId): array
{
    $a = fetch_one($pdo, 'SELECT a.*, r.route_code, r.route_name, r.ward_id, r.scp_id, s.scp_name
                          FROM assignments a JOIN routes r ON r.route_id = a.route_id JOIN scps s ON s.scp_id = r.scp_id
                          WHERE a.assignment_id = ? AND a.collector_id = ? FOR UPDATE', [$assignmentId, $collectorId]);
    if (!$a) { fail('This assignment does not belong to you.'); }
    return $a;
}

function start_collection(PDO $pdo, int $assignmentId, int $collectorId, string $wasteType): string
{
    $a = collector_assignment($pdo, $assignmentId, $collectorId);
    if (!in_array($wasteType, WASTE_TYPES, true)) { $wasteType = 'Mixed'; }
    if ($a['status'] !== 'Assigned') { fail('This assignment is ' . $a['status'] . ' – it cannot be started.'); }
    if ($a['assignment_date'] !== date('Y-m-d')) { fail('You can only start the assignment on its date (' . fmt_date($a['assignment_date']) . ').'); }
    if (!$a['route_id'] || !$a['vehicle_id']) { fail('You cannot start work without an assigned route and vehicle.'); }

    $col = fetch_one($pdo, 'SELECT employment_status FROM collectors WHERE collector_id = ?', [$collectorId]);
    if (!$col || $col['employment_status'] !== 'Active') { fail('Your account is not active.'); }
    if (fetch_one($pdo, "SELECT 1 FROM assignments WHERE collector_id = ? AND status = 'In Progress'", [$collectorId])) {
        fail('You already have a collection in progress. Finish it first.');
    }

    $v = vehicle_lock($pdo, (int)$a['vehicle_id']);
    if ($v['vehicle_type'] !== 'Small') { fail('A large vehicle cannot perform household collection.'); }
    if ($v['current_status'] !== 'Assigned') { fail('The vehicle is ' . $v['current_status'] . '. Ask your supervisor for a replacement vehicle.'); }

    $hh = fetch_one($pdo, "SELECT COUNT(*) c FROM households WHERE route_id = ? AND status = 'Active'", [$a['route_id']]);
    if ((int)$hh['c'] === 0) { fail('There are no active households on this route yet.'); }

    // Waste Batch ID: WB-YYYYMMDD-<batch_id>
    $pdo->prepare('INSERT INTO waste_batches (batch_code, assignment_id, route_id, ward_id, scp_id, waste_type, current_stage, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, \'Collecting\', NOW())')
        ->execute(['TMP-' . bin2hex(random_bytes(6)), $assignmentId, $a['route_id'], $a['ward_id'], $a['scp_id'], $wasteType]);
    $batchId = (int)$pdo->lastInsertId();
    $code = 'WB-' . date('Ymd') . '-' . str_pad((string)$batchId, 4, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE waste_batches SET batch_code = ? WHERE batch_id = ?')->execute([$code, $batchId]);

    $pdo->prepare("INSERT INTO vehicle_trips (vehicle_id, assignment_id, trip_type, origin_route_id, dest_scp_id, origin_label, destination_label,
                                              driver_name, status, started_at, started_role, started_by)
                   VALUES (?, ?, 'Household to SCP', ?, ?, ?, ?, ?, 'On Trip', NOW(), 'Collector', ?)")
        ->execute([$v['vehicle_id'], $assignmentId, $a['route_id'], $a['scp_id'], 'Route ' . $a['route_code'] . ' households',
                   'SCP: ' . $a['scp_name'], current_user()['name'] ?? null, $collectorId]);
    $tripId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO trip_batches (trip_id, batch_id, quantity_kg) VALUES (?, ?, 0)")->execute([$tripId, $batchId]);

    $pdo->prepare("UPDATE assignments SET status = 'In Progress', started_at = NOW() WHERE assignment_id = ?")->execute([$assignmentId]);
    $pdo->prepare("UPDATE vehicles SET current_status = 'On Trip' WHERE vehicle_id = ?")->execute([$v['vehicle_id']]);
    log_activity($pdo, 'Collection started', asg_code($assignmentId) . " batch {$code}, trip " . trip_code($tripId));
    return "Collection started. Waste Batch ID: {$code}.";
}

function open_small_trip(PDO $pdo, int $assignmentId): array
{
    $t = fetch_one($pdo, "SELECT t.*, b.batch_id, b.batch_code FROM vehicle_trips t
                          JOIN trip_batches tb ON tb.trip_id = t.trip_id JOIN waste_batches b ON b.batch_id = tb.batch_id
                          WHERE t.assignment_id = ? AND t.status = 'On Trip' FOR UPDATE", [$assignmentId]);
    if (!$t) { fail('No open trip was found for this assignment.'); }
    return $t;
}

function record_household(PDO $pdo, int $assignmentId, int $collectorId, int $householdId, string $status, float $qty, string $wasteType, string $reason): string
{
    $a = collector_assignment($pdo, $assignmentId, $collectorId);
    if ($a['status'] !== 'In Progress') { fail('Start the collection first.'); }
    if (!in_array($status, ['Collected', 'Not Collected'], true)) { fail('Choose Collected or Not Collected.'); }
    if (!in_array($wasteType, WASTE_TYPES, true)) { $wasteType = 'Mixed'; }

    $hh = fetch_one($pdo, "SELECT * FROM households WHERE household_id = ? AND route_id = ? AND status = 'Active'", [$householdId, $a['route_id']]);
    if (!$hh) { fail('This household is not on your route.'); }
    if (fetch_one($pdo, 'SELECT 1 FROM collection_records WHERE assignment_id = ? AND household_id = ?', [$assignmentId, $householdId])) {
        fail(hh_code($householdId) . ' has already been recorded for this trip.');
    }

    $trip = open_small_trip($pdo, $assignmentId);
    $v = vehicle_lock($pdo, (int)$trip['vehicle_id']);

    if ($status === 'Collected') {
        if ($qty <= 0 || $qty > 1000) { fail('Enter the collected quantity in kg (more than 0).'); }
        if ((float)$trip['load_kg'] + $qty > (float)$v['max_capacity_kg']) {
            fail('Capacity exceeded: the vehicle already carries ' . kg($trip['load_kg']) . ' of ' . kg($v['max_capacity_kg']) . '. Unload at the SCP or ask the supervisor.');
        }
        $reason = '';
    } else {
        $qty = 0;
        if (trim($reason) === '') { fail('Please give the reason why the household was not collected.'); }
    }

    $pdo->prepare('INSERT INTO collection_records (assignment_id, batch_id, household_id, collector_id, status, quantity_kg, waste_type, reason, collected_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
        ->execute([$assignmentId, $trip['batch_id'], $householdId, $collectorId, $status, $qty, $wasteType, $reason ?: null]);

    if ($status === 'Collected') {
        $pdo->prepare('UPDATE waste_batches SET total_weight_kg = total_weight_kg + ?, household_count = household_count + 1 WHERE batch_id = ?')->execute([$qty, $trip['batch_id']]);
        $pdo->prepare('UPDATE vehicle_trips SET load_kg = load_kg + ? WHERE trip_id = ?')->execute([$qty, $trip['trip_id']]);
        $pdo->prepare('UPDATE trip_batches SET quantity_kg = quantity_kg + ? WHERE trip_id = ? AND batch_id = ?')->execute([$qty, $trip['trip_id'], $trip['batch_id']]);
        notify_household($pdo, $householdId, 'Your waste was collected today (' . kg($qty) . '). Waste Batch ' . $trip['batch_code'] . '.');
    } else {
        $pdo->prepare("INSERT INTO operation_issues (assignment_id, household_id, collector_id, issue_type, description, reported_at)
                       VALUES (?, ?, ?, 'Missed collection', ?, NOW())")
            ->execute([$assignmentId, $householdId, $collectorId, mb_substr('Not collected: ' . $reason, 0, 255)]);
        notify_household($pdo, $householdId, 'Your waste could not be collected today. Reason: ' . $reason . '. The supervisor has been informed.');
        notify_ward_supervisors($pdo, (int)$a['ward_id'], 'Missed collection at ' . hh_code($householdId) . ' (route ' . $a['route_code'] . '): ' . $reason);
    }
    log_activity($pdo, 'Household ' . strtolower($status), hh_code($householdId) . ' ' . asg_code($assignmentId) . ' ' . $qty . ' kg');
    return hh_code($householdId) . " marked {$status}.";
}

function unload_at_scp(PDO $pdo, int $assignmentId, int $collectorId): string
{
    $a = collector_assignment($pdo, $assignmentId, $collectorId);
    if ($a['status'] !== 'In Progress') { fail('Only a collection in progress can be unloaded.'); }

    $left = fetch_one($pdo, "SELECT COUNT(*) c FROM households h
                             WHERE h.route_id = ? AND h.status = 'Active'
                               AND NOT EXISTS (SELECT 1 FROM collection_records c WHERE c.assignment_id = ? AND c.household_id = h.household_id)",
                      [$a['route_id'], $assignmentId]);
    if ((int)$left['c'] > 0) { fail('Incomplete trip: ' . (int)$left['c'] . ' household(s) are not marked yet. Mark every household as Collected or Not Collected first.'); }

    $trip = open_small_trip($pdo, $assignmentId);
    $load = (float)$trip['load_kg'];
    $scp = fetch_one($pdo, 'SELECT * FROM scps WHERE scp_id = ? FOR UPDATE', [$a['scp_id']]);
    if ($scp['status'] === 'Closed') { fail('SCP ' . $scp['scp_name'] . ' is closed. Contact your supervisor.'); }
    if ((float)$scp['current_load_kg'] + $load > (float)$scp['capacity_kg']) {
        fail('SCP ' . $scp['scp_name'] . ' does not have enough free capacity (' . kg((float)$scp['capacity_kg'] - (float)$scp['current_load_kg']) . ' free). Contact your supervisor.');
    }

    $pdo->prepare("UPDATE vehicle_trips SET status = 'Completed', completed_at = NOW(), completed_role = 'Collector', completed_by = ? WHERE trip_id = ?")
        ->execute([$collectorId, $trip['trip_id']]);
    $pdo->prepare("INSERT INTO scp_records (scp_id, batch_id, trip_id, movement, quantity_kg, recorded_role, recorded_by, recorded_at)
                   VALUES (?, ?, ?, 'Received', ?, 'Collector', ?, NOW())")
        ->execute([$scp['scp_id'], $trip['batch_id'], $trip['trip_id'], $load, $collectorId]);
    $newLoad = (float)$scp['current_load_kg'] + $load;
    $pdo->prepare('UPDATE scps SET current_load_kg = ?, status = ? WHERE scp_id = ?')
        ->execute([$newLoad, $newLoad >= (float)$scp['capacity_kg'] ? 'Full' : $scp['status'], $scp['scp_id']]);
    $pdo->prepare("UPDATE waste_batches SET current_stage = 'At SCP' WHERE batch_id = ?")->execute([$trip['batch_id']]);
    $pdo->prepare("UPDATE assignments SET status = 'Completed', completed_at = NOW() WHERE assignment_id = ?")->execute([$assignmentId]);
    $pdo->prepare("UPDATE vehicles SET current_status = 'Assigned' WHERE vehicle_id = ?")->execute([$trip['vehicle_id']]);
    release_vehicle($pdo, (int)$trip['vehicle_id']);

    notify_ward_supervisors($pdo, (int)$a['ward_id'], 'Trip ' . trip_code($trip['trip_id']) . ' unloaded ' . kg($load) . ' at ' . $scp['scp_name'] . ' – waiting for verification.');
    log_activity($pdo, 'Unloaded at SCP', trip_code($trip['trip_id']) . " batch {$trip['batch_code']} " . kg($load) . " at {$scp['scp_name']}");
    return 'Unloaded ' . kg($load) . ' at ' . $scp['scp_name'] . '. Trip completed – your supervisor will verify it.';
}

/* ===================== 3. LARGE VEHICLE TRANSPORT ===================== */
function selected_batches(PDO $pdo, array $batchIds, string $stage, string $col, int $placeId): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $batchIds))));
    if (!$ids) { fail('Select at least one waste batch.'); }
    $in = implode(',', $ids);
    $rows = $pdo->query("SELECT * FROM waste_batches WHERE batch_id IN ({$in}) FOR UPDATE")->fetchAll();
    if (count($rows) !== count($ids)) { fail('A selected batch was not found.'); }
    foreach ($rows as $b) {
        if ($b['current_stage'] !== $stage || (int)$b[$col] !== $placeId) {
            fail('Batch ' . $b['batch_code'] . ' is "' . $b['current_stage'] . '". Waste must follow the order SCP → Transfer Station → Landfill.');
        }
        if ((float)$b['total_weight_kg'] <= 0) { fail('Batch ' . $b['batch_code'] . ' contains no waste.'); }
    }
    return $rows;
}

function start_scp_to_station(PDO $pdo, int $vehicleId, int $scpId, int $stationId, array $batchIds, string $driver): string
{
    $scp = fetch_one($pdo, 'SELECT * FROM scps WHERE scp_id = ? FOR UPDATE', [$scpId]);
    if (!$scp) { fail('SCP not found.'); }
    check_scope_ward($pdo, (int)$scp['ward_id']);
    $st = fetch_one($pdo, 'SELECT * FROM transfer_stations WHERE station_id = ?', [$stationId]);
    if (!$st || $st['status'] === 'Closed') { fail('Choose an operational transfer station.'); }

    $v = vehicle_lock($pdo, $vehicleId);
    if ($v['vehicle_type'] !== 'Large') { fail('A small vehicle cannot perform large-truck transportation. Choose a large vehicle.'); }
    check_vehicle_free($pdo, $v);

    $batches = selected_batches($pdo, $batchIds, 'At SCP', 'scp_id', $scpId);
    $total = array_sum(array_map(fn($b) => (float)$b['total_weight_kg'], $batches));
    if ($total > (float)$v['max_capacity_kg']) { fail('Capacity exceeded: selected waste is ' . kg($total) . ', but ' . $v['registration_no'] . ' can carry only ' . kg($v['max_capacity_kg']) . '.'); }

    $pdo->prepare("INSERT INTO vehicle_trips (vehicle_id, trip_type, origin_scp_id, dest_station_id, origin_label, destination_label, driver_name, load_kg,
                                              status, started_at, started_role, started_by)
                   VALUES (?, 'SCP to Transfer Station', ?, ?, ?, ?, ?, ?, 'On Trip', NOW(), ?, ?)")
        ->execute([$vehicleId, $scpId, $stationId, 'SCP: ' . $scp['scp_name'], 'Transfer station: ' . $st['station_name'],
                   $driver ?: $v['driver_name'], $total, user_role(), user_id()]);
    $tripId = (int)$pdo->lastInsertId();
    foreach ($batches as $b) {
        $pdo->prepare('INSERT INTO trip_batches (trip_id, batch_id, quantity_kg) VALUES (?, ?, ?)')->execute([$tripId, $b['batch_id'], $b['total_weight_kg']]);
        $pdo->prepare("INSERT INTO scp_records (scp_id, batch_id, trip_id, movement, quantity_kg, recorded_role, recorded_by, recorded_at)
                       VALUES (?, ?, ?, 'Dispatched', ?, ?, ?, NOW())")
            ->execute([$scpId, $b['batch_id'], $tripId, $b['total_weight_kg'], user_role(), user_id()]);
        $pdo->prepare("UPDATE waste_batches SET current_stage = 'To Transfer Station', station_id = ? WHERE batch_id = ?")->execute([$stationId, $b['batch_id']]);
    }
    $newLoad = max(0, (float)$scp['current_load_kg'] - $total);
    $pdo->prepare("UPDATE scps SET current_load_kg = ?, status = IF(status = 'Full', 'Operational', status) WHERE scp_id = ?")->execute([$newLoad, $scpId]);
    $pdo->prepare("UPDATE vehicles SET current_status = 'On Trip' WHERE vehicle_id = ?")->execute([$vehicleId]);
    log_activity($pdo, 'Large trip started', trip_code($tripId) . ' ' . $scp['scp_name'] . ' → ' . $st['station_name'] . ' ' . kg($total));
    return 'Trip ' . trip_code($tripId) . ' started: ' . kg($total) . ' from ' . $scp['scp_name'] . ' to ' . $st['station_name'] . '.';
}

function trip_lock(PDO $pdo, int $tripId, string $type): array
{
    $t = fetch_one($pdo, 'SELECT * FROM vehicle_trips WHERE trip_id = ? FOR UPDATE', [$tripId]);
    if (!$t || $t['trip_type'] !== $type) { fail('Trip not found.'); }
    if ($t['status'] !== 'On Trip') { fail(trip_code($tripId) . ' is already ' . $t['status'] . '.'); }
    return $t;
}

function trip_batch_rows(PDO $pdo, int $tripId): array
{
    $q = $pdo->prepare('SELECT b.*, tb.quantity_kg FROM trip_batches tb JOIN waste_batches b ON b.batch_id = tb.batch_id WHERE tb.trip_id = ?');
    $q->execute([$tripId]);
    return $q->fetchAll();
}

function complete_at_station(PDO $pdo, int $tripId): string
{
    $t = trip_lock($pdo, $tripId, 'SCP to Transfer Station');
    $st = fetch_one($pdo, 'SELECT * FROM transfer_stations WHERE station_id = ? FOR UPDATE', [$t['dest_station_id']]);
    if ((float)$st['current_load_kg'] + (float)$t['load_kg'] > (float)$st['capacity_kg']) {
        fail($st['station_name'] . ' does not have enough free capacity.');
    }
    foreach (trip_batch_rows($pdo, $tripId) as $b) {
        if ($b['current_stage'] !== 'To Transfer Station') { fail('Batch ' . $b['batch_code'] . ' is not on its way to the transfer station.'); }
        $pdo->prepare("INSERT INTO transfer_records (station_id, batch_id, trip_id, movement, quantity_kg, recorded_role, recorded_by, recorded_at)
                       VALUES (?, ?, ?, 'Received', ?, ?, ?, NOW())")
            ->execute([$st['station_id'], $b['batch_id'], $tripId, $b['quantity_kg'], user_role(), user_id()]);
        $pdo->prepare("UPDATE waste_batches SET current_stage = 'At Transfer Station' WHERE batch_id = ?")->execute([$b['batch_id']]);
    }
    $newLoad = (float)$st['current_load_kg'] + (float)$t['load_kg'];
    $pdo->prepare('UPDATE transfer_stations SET current_load_kg = ?, status = ? WHERE station_id = ?')
        ->execute([$newLoad, $newLoad >= (float)$st['capacity_kg'] ? 'Full' : $st['status'], $st['station_id']]);
    $pdo->prepare('UPDATE vehicle_trips SET status = \'Completed\', completed_at = NOW(), completed_role = ?, completed_by = ? WHERE trip_id = ?')
        ->execute([user_role(), user_id(), $tripId]);
    release_vehicle($pdo, (int)$t['vehicle_id']);
    log_activity($pdo, 'Unloaded at transfer station', trip_code($tripId) . ' ' . kg($t['load_kg']) . ' at ' . $st['station_name']);
    return trip_code($tripId) . ' unloaded ' . kg($t['load_kg']) . ' at ' . $st['station_name'] . '.';
}

function start_station_to_landfill(PDO $pdo, int $vehicleId, int $stationId, int $landfillId, array $batchIds, string $driver): string
{
    $st = fetch_one($pdo, 'SELECT * FROM transfer_stations WHERE station_id = ? FOR UPDATE', [$stationId]);
    if (!$st) { fail('Transfer station not found.'); }
    $lf = fetch_one($pdo, 'SELECT * FROM landfills WHERE landfill_id = ?', [$landfillId]);
    if (!$lf || $lf['status'] === 'Closed') { fail('Choose an operational landfill.'); }

    $v = vehicle_lock($pdo, $vehicleId);
    if ($v['vehicle_type'] !== 'Large') { fail('A small vehicle cannot perform large-truck transportation. Choose a large vehicle.'); }
    check_vehicle_free($pdo, $v);

    $batches = selected_batches($pdo, $batchIds, 'At Transfer Station', 'station_id', $stationId);
    $total = array_sum(array_map(fn($b) => (float)$b['total_weight_kg'], $batches));
    if ($total > (float)$v['max_capacity_kg']) { fail('Capacity exceeded: selected waste is ' . kg($total) . ', but ' . $v['registration_no'] . ' can carry only ' . kg($v['max_capacity_kg']) . '.'); }

    $pdo->prepare("INSERT INTO vehicle_trips (vehicle_id, trip_type, origin_station_id, dest_landfill_id, origin_label, destination_label, driver_name, load_kg,
                                              status, started_at, started_role, started_by)
                   VALUES (?, 'Transfer Station to Landfill', ?, ?, ?, ?, ?, ?, 'On Trip', NOW(), ?, ?)")
        ->execute([$vehicleId, $stationId, $landfillId, 'Transfer station: ' . $st['station_name'], 'Landfill: ' . $lf['landfill_name'],
                   $driver ?: $v['driver_name'], $total, user_role(), user_id()]);
    $tripId = (int)$pdo->lastInsertId();
    foreach ($batches as $b) {
        $pdo->prepare('INSERT INTO trip_batches (trip_id, batch_id, quantity_kg) VALUES (?, ?, ?)')->execute([$tripId, $b['batch_id'], $b['total_weight_kg']]);
        $pdo->prepare("INSERT INTO transfer_records (station_id, batch_id, trip_id, movement, quantity_kg, recorded_role, recorded_by, recorded_at)
                       VALUES (?, ?, ?, 'Dispatched', ?, ?, ?, NOW())")
            ->execute([$stationId, $b['batch_id'], $tripId, $b['total_weight_kg'], user_role(), user_id()]);
        $pdo->prepare("UPDATE waste_batches SET current_stage = 'To Landfill', landfill_id = ? WHERE batch_id = ?")->execute([$landfillId, $b['batch_id']]);
    }
    $newLoad = max(0, (float)$st['current_load_kg'] - $total);
    $pdo->prepare("UPDATE transfer_stations SET current_load_kg = ?, status = IF(status = 'Full', 'Operational', status) WHERE station_id = ?")->execute([$newLoad, $stationId]);
    $pdo->prepare("UPDATE vehicles SET current_status = 'On Trip' WHERE vehicle_id = ?")->execute([$vehicleId]);
    log_activity($pdo, 'Landfill trip started', trip_code($tripId) . ' ' . $st['station_name'] . ' → ' . $lf['landfill_name'] . ' ' . kg($total));
    return 'Trip ' . trip_code($tripId) . ' started: ' . kg($total) . ' to ' . $lf['landfill_name'] . '.';
}

function complete_at_landfill(PDO $pdo, int $tripId): string
{
    $t = trip_lock($pdo, $tripId, 'Transfer Station to Landfill');
    $lf = fetch_one($pdo, 'SELECT * FROM landfills WHERE landfill_id = ? FOR UPDATE', [$t['dest_landfill_id']]);
    if ((float)$lf['total_received_kg'] + (float)$t['load_kg'] > (float)$lf['capacity_kg']) { fail($lf['landfill_name'] . ' does not have enough remaining capacity.'); }
    foreach (trip_batch_rows($pdo, $tripId) as $b) {
        if ($b['current_stage'] !== 'To Landfill') { fail('Batch ' . $b['batch_code'] . ' is not on its way to the landfill.'); }
        $pdo->prepare("INSERT INTO disposal_records (landfill_id, batch_id, trip_id, quantity_kg, received_at, status, recorded_role, recorded_by)
                       VALUES (?, ?, ?, ?, NOW(), 'Received', ?, ?)")
            ->execute([$lf['landfill_id'], $b['batch_id'], $tripId, $b['quantity_kg'], user_role(), user_id()]);
        $pdo->prepare("UPDATE waste_batches SET current_stage = 'At Landfill' WHERE batch_id = ?")->execute([$b['batch_id']]);
    }
    $newTotal = (float)$lf['total_received_kg'] + (float)$t['load_kg'];
    $pdo->prepare('UPDATE landfills SET total_received_kg = ?, status = ? WHERE landfill_id = ?')
        ->execute([$newTotal, $newTotal >= (float)$lf['capacity_kg'] ? 'Full' : $lf['status'], $lf['landfill_id']]);
    $pdo->prepare('UPDATE vehicle_trips SET status = \'Completed\', completed_at = NOW(), completed_role = ?, completed_by = ? WHERE trip_id = ?')
        ->execute([user_role(), user_id(), $tripId]);
    release_vehicle($pdo, (int)$t['vehicle_id']);
    log_activity($pdo, 'Received at landfill', trip_code($tripId) . ' ' . kg($t['load_kg']) . ' at ' . $lf['landfill_name']);
    return trip_code($tripId) . ' delivered ' . kg($t['load_kg']) . ' to ' . $lf['landfill_name'] . '. Disposal records created.';
}

function mark_disposed(PDO $pdo, int $disposalId): string
{
    $d = fetch_one($pdo, 'SELECT d.*, b.current_stage, b.batch_code FROM disposal_records d JOIN waste_batches b ON b.batch_id = d.batch_id WHERE d.disposal_id = ? FOR UPDATE', [$disposalId]);
    if (!$d) { fail('Disposal record not found.'); }
    if ($d['status'] === 'Disposed') { fail('Batch ' . $d['batch_code'] . ' is already disposed.'); }
    if ($d['current_stage'] !== 'At Landfill') { fail('Waste cannot be marked as finally disposed before reaching the landfill.'); }
    $t = fetch_one($pdo, 'SELECT status FROM vehicle_trips WHERE trip_id = ?', [$d['trip_id']]);
    if (!$t || $t['status'] === 'On Trip') { fail('The landfill trip is not completed yet.'); }
    $pdo->prepare("UPDATE disposal_records SET status = 'Disposed', disposal_date = CURDATE(), disposed_role = ?, disposed_by = ? WHERE disposal_id = ?")
        ->execute([user_role(), user_id(), $disposalId]);
    $pdo->prepare("UPDATE waste_batches SET current_stage = 'Disposed', disposed_at = NOW() WHERE batch_id = ?")->execute([$d['batch_id']]);
    log_activity($pdo, 'Final disposal', 'Batch ' . $d['batch_code'] . ' ' . kg($d['quantity_kg']));
    return 'Batch ' . $d['batch_code'] . ' recorded as finally disposed.';
}

/* ===================== 4. VERIFICATION ===================== */
function verify_trip(PDO $pdo, int $tripId): string
{
    $t = fetch_one($pdo, 'SELECT t.*, r.ward_id FROM vehicle_trips t LEFT JOIN routes r ON r.route_id = t.origin_route_id
                          LEFT JOIN scps s ON s.scp_id = t.origin_scp_id WHERE t.trip_id = ? FOR UPDATE', [$tripId]);
    if (!$t) { fail('Trip not found.'); }
    if ($t['status'] === 'On Trip') { fail('An incomplete trip cannot be verified.'); }
    if ($t['status'] === 'Verified') { fail(trip_code($tripId) . ' is already verified.'); }
    if (!$t['origin_label'] || !$t['destination_label'] || !$t['completed_at']) { fail('This trip has no origin, destination or completion time.'); }
    if ($t['ward_id']) { check_scope_ward($pdo, (int)$t['ward_id']); }

    $pdo->prepare("UPDATE vehicle_trips SET status = 'Verified', verified_role = ?, verified_by = ?, verified_at = NOW() WHERE trip_id = ?")
        ->execute([user_role(), user_id(), $tripId]);
    if ($t['assignment_id']) {
        $pdo->prepare("UPDATE assignments SET status = 'Verified', verified_role = ?, verified_by = ?, verified_at = NOW() WHERE assignment_id = ? AND status = 'Completed'")
            ->execute([user_role(), user_id(), $t['assignment_id']]);
        $c = fetch_one($pdo, 'SELECT collector_id FROM assignments WHERE assignment_id = ?', [$t['assignment_id']]);
        if ($c) { notify($pdo, 'Collector', (int)$c['collector_id'], trip_code($tripId) . ' was verified and closed by your supervisor.'); }
    }
    log_activity($pdo, 'Trip verified', trip_code($tripId));
    return trip_code($tripId) . ' verified and closed.';
}

/* ===================== 5. VEHICLE BREAKDOWN / REPLACEMENT / MAINTENANCE ===================== */
function replace_vehicle(PDO $pdo, int $assignmentId, int $newVehicleId, string $problem): string
{
    $a = fetch_one($pdo, 'SELECT a.*, r.ward_id FROM assignments a JOIN routes r ON r.route_id = a.route_id WHERE a.assignment_id = ? FOR UPDATE', [$assignmentId]);
    if (!$a) { fail('Assignment not found.'); }
    check_scope_ward($pdo, (int)$a['ward_id']);
    if (!in_array($a['status'], ['Assigned', 'In Progress'], true)) { fail('Only an active assignment can get a replacement vehicle.'); }
    if (trim($problem) === '') { fail('Describe the problem with the current vehicle.'); }
    $old = vehicle_lock($pdo, (int)$a['vehicle_id']);
    $new = vehicle_lock($pdo, $newVehicleId);
    if ($new['vehicle_type'] !== 'Small') { fail('A large vehicle cannot perform household collection.'); }
    check_vehicle_free($pdo, $new);

    $load = 0.0;
    if ($a['status'] === 'In Progress') {
        $trip = open_small_trip($pdo, $assignmentId);
        $load = (float)$trip['load_kg'];
        if ($load > (float)$new['max_capacity_kg']) { fail('The replacement vehicle is too small for the current load (' . kg($load) . ').'); }
        $pdo->prepare('UPDATE vehicle_trips SET vehicle_id = ? WHERE trip_id = ?')->execute([$newVehicleId, $trip['trip_id']]);
    }
    $pdo->prepare('UPDATE assignments SET vehicle_id = ? WHERE assignment_id = ?')->execute([$newVehicleId, $assignmentId]);
    $pdo->prepare('UPDATE vehicles SET current_status = ? WHERE vehicle_id = ?')->execute([$old['current_status'], $newVehicleId]);
    $pdo->prepare("UPDATE vehicles SET current_status = 'Under Maintenance' WHERE vehicle_id = ?")->execute([$old['vehicle_id']]);
    $pdo->prepare("INSERT INTO maintenance_records (vehicle_id, record_type, problem, replacement_vehicle_id, status, reported_role, reported_by, reported_at)
                   VALUES (?, 'Replacement Request', ?, ?, 'In Repair', ?, ?, NOW())")
        ->execute([$old['vehicle_id'], $problem, $newVehicleId, user_role(), user_id()]);
    notify($pdo, 'Collector', (int)$a['collector_id'], 'Vehicle replaced for ' . asg_code($assignmentId) . ': use ' . $new['registration_no'] . '.');
    log_activity($pdo, 'Vehicle replaced', asg_code($assignmentId) . ' ' . $old['registration_no'] . ' → ' . $new['registration_no']);
    return $old['registration_no'] . ' sent to maintenance; ' . $new['registration_no'] . ' now serves ' . asg_code($assignmentId) . '.';
}

function report_breakdown(PDO $pdo, int $vehicleId, string $type, string $problem): string
{
    $types = ['Breakdown', 'Scheduled Service', 'Replacement Request'];
    if (!in_array($type, $types, true) || trim($problem) === '') { fail('Choose a type and describe the problem.'); }
    $v = vehicle_lock($pdo, $vehicleId);
    if (user_role() === 'Collector') {
        $mine = fetch_one($pdo, "SELECT 1 FROM vehicles WHERE vehicle_id = ? AND assigned_collector_id = ?
                                 UNION SELECT 1 FROM assignments WHERE vehicle_id = ? AND collector_id = ? AND status IN ('Assigned','In Progress')",
                          [$vehicleId, user_id(), $vehicleId, user_id()]);
        if (!$mine) { fail('You can only report problems for your own vehicle.'); }
    }
    $pdo->prepare("INSERT INTO maintenance_records (vehicle_id, record_type, problem, status, reported_role, reported_by, reported_at)
                   VALUES (?, ?, ?, 'Reported', ?, ?, NOW())")->execute([$vehicleId, $type, $problem, user_role(), user_id()]);
    if ($v['ward_id']) { notify_ward_supervisors($pdo, (int)$v['ward_id'], $type . ' reported for ' . $v['registration_no'] . ': ' . $problem); }
    log_activity($pdo, 'Vehicle problem reported', $v['registration_no'] . ': ' . $problem);
    return 'Problem reported for ' . $v['registration_no'] . '.';
}

function start_repair(PDO $pdo, int $maintenanceId): string
{
    $m = fetch_one($pdo, 'SELECT * FROM maintenance_records WHERE maintenance_id = ? FOR UPDATE', [$maintenanceId]);
    if (!$m || $m['status'] !== 'Reported') { fail('Only reported problems can be moved to repair.'); }
    $v = vehicle_lock($pdo, (int)$m['vehicle_id']);
    if (in_array($v['current_status'], ['Assigned', 'On Trip'], true)) {
        fail($v['registration_no'] . ' is ' . $v['current_status'] . '. Give its assignment a replacement vehicle first (Assignments page).');
    }
    $pdo->prepare("UPDATE maintenance_records SET status = 'In Repair', handled_role = ?, handled_by = ? WHERE maintenance_id = ?")->execute([user_role(), user_id(), $maintenanceId]);
    $pdo->prepare("UPDATE vehicles SET current_status = 'Under Maintenance' WHERE vehicle_id = ?")->execute([$v['vehicle_id']]);
    log_activity($pdo, 'Repair started', $v['registration_no']);
    return $v['registration_no'] . ' is now under maintenance.';
}

function complete_repair(PDO $pdo, int $maintenanceId, string $repair, float $cost, string $nextDate): string
{
    $m = fetch_one($pdo, 'SELECT * FROM maintenance_records WHERE maintenance_id = ? FOR UPDATE', [$maintenanceId]);
    if (!$m || $m['status'] !== 'In Repair') { fail('Only vehicles in repair can be completed.'); }
    if (trim($repair) === '' || $cost < 0) { fail('Enter the repair details and a valid cost.'); }
    $pdo->prepare("UPDATE maintenance_records SET status = 'Completed', repair_details = ?, cost = ?, completed_at = NOW(), handled_role = ?, handled_by = ? WHERE maintenance_id = ?")
        ->execute([$repair, $cost, user_role(), user_id(), $maintenanceId]);
    $next = DateTime::createFromFormat('Y-m-d', $nextDate) ? $nextDate : null;
    $pdo->prepare("UPDATE vehicles SET current_status = 'Available', last_maintenance_date = CURDATE(), next_maintenance_date = COALESCE(?, next_maintenance_date)
                   WHERE vehicle_id = ? AND current_status = 'Under Maintenance'")->execute([$next, $m['vehicle_id']]);
    log_activity($pdo, 'Repair completed', veh_code($m['vehicle_id']) . ' cost ' . $cost);
    return 'Repair completed. ' . veh_code($m['vehicle_id']) . ' is available again.';
}
