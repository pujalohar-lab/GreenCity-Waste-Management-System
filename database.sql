-- =====================================================================
--  GreenCity - Smart Municipal Waste Management   (database.sql  v4)
--  Chittagong City Corporation - 41 wards
--
--  Import this file in phpMyAdmin (Import tab). It (re)creates the
--  database  greencity_smart_db  with every table, key and relationship.
--
--  Waste must move in this fixed order (enforced by the website):
--  Household -> Small Vehicle -> SCP -> Large Vehicle -> Transfer Station
--  -> Large Vehicle -> Landfill -> Final Disposal Record
--  One WASTE BATCH ID (waste_batches.batch_code, e.g. WB-20261125-0001)
--  follows the waste through every stage.
-- =====================================================================
DROP DATABASE IF EXISTS greencity_smart_db;
CREATE DATABASE greencity_smart_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE greencity_smart_db;

-- =====================================================================
-- A. ACCOUNTS  (each role has its own table and its own primary key)
-- =====================================================================

-- A1. ADMINS  (Admin ID shown as ADM-0001)
CREATE TABLE admins (
  admin_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(120) NOT NULL,
  email          VARCHAR(190) NOT NULL UNIQUE,          -- official email
  password_hash  VARCHAR(255) NOT NULL,                 -- password_hash() / bcrypt
  phone          VARCHAR(30)  NULL,
  address        VARCHAR(255) NULL,
  date_of_birth  DATE         NULL,
  admin_role     ENUM('Super Admin','Admin') NOT NULL DEFAULT 'Admin',
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,       -- account status
  created_by     INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_admin_creator FOREIGN KEY (created_by) REFERENCES admins(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- A2. SUPERVISORS  (Supervisor ID shown as SUP-0001)
CREATE TABLE supervisors (
  supervisor_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name         VARCHAR(120) NOT NULL,
  employee_id       VARCHAR(30)  NOT NULL UNIQUE,
  phone             VARCHAR(30)  NOT NULL,
  email             VARCHAR(190) NOT NULL UNIQUE,
  password_hash     VARCHAR(255) NOT NULL,
  assigned_area     VARCHAR(160) NULL,                  -- assigned collection area
  employment_status ENUM('Active','On Leave','Suspended','Resigned') NOT NULL DEFAULT 'Active',
  created_by        INT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_sup_creator FOREIGN KEY (created_by) REFERENCES admins(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- B. LOCATIONS
-- =====================================================================

-- B1. WARDS (fixed 1 - 41; ward_id IS the ward number)
CREATE TABLE wards (
  ward_id      TINYINT UNSIGNED PRIMARY KEY,
  ward_name    VARCHAR(100) NOT NULL,
  zone_name    VARCHAR(100) NULL,                       -- collection zone
  boundaries   VARCHAR(255) NULL                        -- boundary description
) ENGINE=InnoDB;

-- B2. Supervisor <-> ward  (a supervisor can be responsible for several wards)
CREATE TABLE supervisor_wards (
  supervisor_id INT UNSIGNED NOT NULL,
  ward_id       TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (supervisor_id, ward_id),
  CONSTRAINT fk_sw_sup  FOREIGN KEY (supervisor_id) REFERENCES supervisors(supervisor_id) ON DELETE CASCADE,
  CONSTRAINT fk_sw_ward FOREIGN KEY (ward_id)       REFERENCES wards(ward_id)
) ENGINE=InnoDB;

-- B3. SECONDARY COLLECTION POINTS
CREATE TABLE scps (
  scp_id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scp_name        VARCHAR(120) NOT NULL UNIQUE,
  ward_id         TINYINT UNSIGNED NOT NULL,
  location        VARCHAR(200) NOT NULL,
  latitude        DECIMAL(10,7) NULL,
  longitude       DECIMAL(10,7) NULL,
  capacity_kg     DECIMAL(12,2) NOT NULL,
  current_load_kg DECIMAL(12,2) NOT NULL DEFAULT 0,
  status          ENUM('Operational','Full','Closed') NOT NULL DEFAULT 'Operational',
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_scp_ward FOREIGN KEY (ward_id) REFERENCES wards(ward_id),
  CONSTRAINT chk_scp_load CHECK (current_load_kg >= 0 AND current_load_kg <= capacity_kg)
) ENGINE=InnoDB;

-- B4. TRANSFER STATIONS
CREATE TABLE transfer_stations (
  station_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  station_name    VARCHAR(120) NOT NULL UNIQUE,
  location        VARCHAR(200) NOT NULL,
  latitude        DECIMAL(10,7) NULL,
  longitude       DECIMAL(10,7) NULL,
  capacity_kg     DECIMAL(12,2) NOT NULL,
  current_load_kg DECIMAL(12,2) NOT NULL DEFAULT 0,
  status          ENUM('Operational','Full','Closed') NOT NULL DEFAULT 'Operational',
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_ts_load CHECK (current_load_kg >= 0 AND current_load_kg <= capacity_kg)
) ENGINE=InnoDB;

-- B5. LANDFILLS
CREATE TABLE landfills (
  landfill_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  landfill_name     VARCHAR(120) NOT NULL UNIQUE,
  location          VARCHAR(200) NOT NULL,
  latitude          DECIMAL(10,7) NULL,
  longitude         DECIMAL(10,7) NULL,
  capacity_kg       DECIMAL(14,2) NOT NULL,
  total_received_kg DECIMAL(14,2) NOT NULL DEFAULT 0,
  status            ENUM('Operational','Full','Closed') NOT NULL DEFAULT 'Operational',
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT chk_lf_load CHECK (total_received_kg >= 0 AND total_received_kg <= capacity_kg)
) ENGINE=InnoDB;

-- B6. COLLECTION ROUTES (each route is in one ward and unloads at one SCP)
CREATE TABLE routes (
  route_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  route_code   VARCHAR(30)  NOT NULL UNIQUE,            -- e.g. R-07-A
  route_name   VARCHAR(120) NOT NULL,
  ward_id      TINYINT UNSIGNED NOT NULL,
  scp_id       INT UNSIGNED NOT NULL,
  description  VARCHAR(255) NULL,
  is_active    TINYINT(1) NOT NULL DEFAULT 1,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_route_ward FOREIGN KEY (ward_id) REFERENCES wards(ward_id),
  CONSTRAINT fk_route_scp  FOREIGN KEY (scp_id)  REFERENCES scps(scp_id)
) ENGINE=InnoDB;

-- B7. COLLECTION SCHEDULES (per route)
CREATE TABLE schedules (
  schedule_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  route_id     INT UNSIGNED NOT NULL,
  day_of_week  ENUM('Saturday','Sunday','Monday','Tuesday','Wednesday','Thursday','Friday') NOT NULL,
  start_time   TIME NOT NULL,
  end_time     TIME NOT NULL,
  waste_type   VARCHAR(40) NOT NULL DEFAULT 'Mixed',
  created_by   INT UNSIGNED NULL,
  UNIQUE KEY uq_schedule (route_id, day_of_week, start_time),
  CONSTRAINT fk_sch_route FOREIGN KEY (route_id) REFERENCES routes(route_id) ON DELETE CASCADE,
  CONSTRAINT fk_sch_admin FOREIGN KEY (created_by) REFERENCES admins(admin_id) ON DELETE SET NULL,
  CONSTRAINT chk_sch_time CHECK (end_time > start_time)
) ENGINE=InnoDB;

-- B8. HOUSEHOLDS (Household ID shown as HH-00001)
CREATE TABLE households (
  household_id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  household_name       VARCHAR(120) NOT NULL,
  address              VARCHAR(255) NOT NULL,
  ward_id              TINYINT UNSIGNED NOT NULL,
  route_id             INT UNSIGNED NULL,
  latitude             DECIMAL(10,7) NULL,
  longitude            DECIMAL(10,7) NULL,
  household_type       ENUM('Residential','Commercial') NOT NULL DEFAULT 'Residential',
  members              SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  scp_id               INT UNSIGNED NULL,               -- assigned SCP (taken from the route)
  collection_frequency ENUM('Daily','Alternate Days','Twice Weekly','Weekly') NOT NULL DEFAULT 'Daily',
  status               ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
  created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_hh_ward  FOREIGN KEY (ward_id)  REFERENCES wards(ward_id),
  CONSTRAINT fk_hh_route FOREIGN KEY (route_id) REFERENCES routes(route_id) ON DELETE SET NULL,
  CONSTRAINT fk_hh_scp   FOREIGN KEY (scp_id)   REFERENCES scps(scp_id) ON DELETE SET NULL,
  INDEX idx_hh_route (route_id)
) ENGINE=InnoDB;

-- A3. CITIZENS  (Citizen ID shown as CIT-0001). Many citizens can belong to one household.
CREATE TABLE citizens (
  citizen_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(120) NOT NULL,
  email          VARCHAR(190) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,
  phone          VARCHAR(30)  NULL,
  address        VARCHAR(255) NULL,                     -- residential address
  ward_id        TINYINT UNSIGNED NULL,
  household_id   INT UNSIGNED NULL,
  is_active      TINYINT(1)   NOT NULL DEFAULT 1,       -- account status
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cit_ward FOREIGN KEY (ward_id)      REFERENCES wards(ward_id),
  CONSTRAINT fk_cit_hh   FOREIGN KEY (household_id) REFERENCES households(household_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- C. VEHICLES AND COLLECTORS
-- =====================================================================

-- A4. COLLECTORS (Collector ID shown as COL-0001)
CREATE TABLE collectors (
  collector_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name         VARCHAR(120) NOT NULL,
  employee_id       VARCHAR(30)  NOT NULL UNIQUE,
  phone             VARCHAR(30)  NOT NULL,
  email             VARCHAR(190) NOT NULL UNIQUE,
  password_hash     VARCHAR(255) NOT NULL,
  ward_id           TINYINT UNSIGNED NULL,              -- assigned ward
  supervisor_id     INT UNSIGNED NULL,                  -- assigned supervisor
  employment_status ENUM('Active','On Leave','Suspended','Resigned') NOT NULL DEFAULT 'Active',
  created_by        INT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_col_ward    FOREIGN KEY (ward_id)       REFERENCES wards(ward_id),
  CONSTRAINT fk_col_sup     FOREIGN KEY (supervisor_id) REFERENCES supervisors(supervisor_id) ON DELETE SET NULL,
  CONSTRAINT fk_col_creator FOREIGN KEY (created_by)    REFERENCES admins(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- C1. VEHICLES (Vehicle ID shown as VEH-0001). Small = household collection, Large = SCP/transfer/landfill.
CREATE TABLE vehicles (
  vehicle_id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  registration_no       VARCHAR(40)  NOT NULL UNIQUE,
  vehicle_type          ENUM('Small','Large') NOT NULL,
  vehicle_model         VARCHAR(80)  NOT NULL,
  max_capacity_kg       DECIMAL(10,2) NOT NULL,
  fuel_type             ENUM('Diesel','Petrol','CNG','Electric') NOT NULL DEFAULT 'Diesel',
  assigned_collector_id INT UNSIGNED NULL UNIQUE,       -- driver of a SMALL vehicle (a collector)
  driver_name           VARCHAR(120) NULL,              -- driver of a LARGE vehicle
  ward_id               TINYINT UNSIGNED NULL,          -- assigned ward
  current_status        ENUM('Available','Assigned','On Trip','Under Maintenance','Out of Service') NOT NULL DEFAULT 'Available',
  gps_device_id         VARCHAR(60)  NULL,
  last_maintenance_date DATE NULL,
  next_maintenance_date DATE NULL,
  created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_veh_col  FOREIGN KEY (assigned_collector_id) REFERENCES collectors(collector_id) ON DELETE SET NULL,
  CONSTRAINT fk_veh_ward FOREIGN KEY (ward_id) REFERENCES wards(ward_id),
  CONSTRAINT chk_veh_cap CHECK (max_capacity_kg > 0)
) ENGINE=InnoDB;

-- C2. MAINTENANCE / BREAKDOWN / REPAIR HISTORY
CREATE TABLE maintenance_records (
  maintenance_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vehicle_id       INT UNSIGNED NOT NULL,
  record_type      ENUM('Breakdown','Scheduled Service','Replacement Request') NOT NULL,
  problem          VARCHAR(255) NOT NULL,
  repair_details   VARCHAR(255) NULL,
  cost             DECIMAL(10,2) NULL,
  replacement_vehicle_id INT UNSIGNED NULL,
  status           ENUM('Reported','In Repair','Completed') NOT NULL DEFAULT 'Reported',
  reported_role    ENUM('Admin','Supervisor','Collector') NOT NULL,
  reported_by      INT UNSIGNED NOT NULL,
  reported_at      DATETIME NOT NULL,
  completed_at     DATETIME NULL,
  handled_role     ENUM('Admin','Supervisor') NULL,
  handled_by       INT UNSIGNED NULL,
  CONSTRAINT fk_mnt_veh  FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE CASCADE,
  CONSTRAINT fk_mnt_repl FOREIGN KEY (replacement_vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- D. DAILY OPERATIONS AND WASTE MOVEMENT
-- =====================================================================

-- D1. ASSIGNMENTS  (collector + small vehicle + route + date)
CREATE TABLE assignments (
  assignment_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assignment_date DATE NOT NULL,
  collector_id    INT UNSIGNED NOT NULL,
  vehicle_id      INT UNSIGNED NOT NULL,
  route_id        INT UNSIGNED NOT NULL,
  status          ENUM('Assigned','In Progress','Completed','Verified','Cancelled') NOT NULL DEFAULT 'Assigned',
  assigned_role   ENUM('Admin','Supervisor') NOT NULL,
  assigned_by     INT UNSIGNED NOT NULL,
  assigned_at     DATETIME NOT NULL,
  started_at      DATETIME NULL,
  completed_at    DATETIME NULL,
  verified_role   ENUM('Admin','Supervisor') NULL,
  verified_by     INT UNSIGNED NULL,
  verified_at     DATETIME NULL,
  CONSTRAINT fk_asg_col   FOREIGN KEY (collector_id) REFERENCES collectors(collector_id),
  CONSTRAINT fk_asg_veh   FOREIGN KEY (vehicle_id)   REFERENCES vehicles(vehicle_id),
  CONSTRAINT fk_asg_route FOREIGN KEY (route_id)     REFERENCES routes(route_id),
  INDEX idx_asg_date (assignment_date),
  INDEX idx_asg_status (status)
) ENGINE=InnoDB;

-- D2. WASTE BATCHES  (the common Waste Batch / Waste Movement ID)
CREATE TABLE waste_batches (
  batch_id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  batch_code      VARCHAR(30) NOT NULL UNIQUE,          -- WB-YYYYMMDD-0001
  assignment_id   INT UNSIGNED NOT NULL UNIQUE,
  route_id        INT UNSIGNED NOT NULL,
  ward_id         TINYINT UNSIGNED NOT NULL,
  scp_id          INT UNSIGNED NOT NULL,
  station_id      INT UNSIGNED NULL,
  landfill_id     INT UNSIGNED NULL,
  waste_type      VARCHAR(40) NOT NULL DEFAULT 'Mixed',
  household_count SMALLINT UNSIGNED NOT NULL DEFAULT 0, -- quantity (households / bags)
  total_weight_kg DECIMAL(10,2) NOT NULL DEFAULT 0,     -- weight
  current_stage   ENUM('Collecting','At SCP','To Transfer Station','At Transfer Station','To Landfill','At Landfill','Disposed') NOT NULL DEFAULT 'Collecting',
  created_at      DATETIME NOT NULL,
  disposed_at     DATETIME NULL,
  CONSTRAINT fk_wb_asg   FOREIGN KEY (assignment_id) REFERENCES assignments(assignment_id),
  CONSTRAINT fk_wb_route FOREIGN KEY (route_id)      REFERENCES routes(route_id),
  CONSTRAINT fk_wb_ward  FOREIGN KEY (ward_id)       REFERENCES wards(ward_id),
  CONSTRAINT fk_wb_scp   FOREIGN KEY (scp_id)        REFERENCES scps(scp_id),
  CONSTRAINT fk_wb_ts    FOREIGN KEY (station_id)    REFERENCES transfer_stations(station_id),
  CONSTRAINT fk_wb_lf    FOREIGN KEY (landfill_id)   REFERENCES landfills(landfill_id),
  INDEX idx_wb_stage (current_stage)
) ENGINE=InnoDB;

-- D3. HOUSEHOLD COLLECTION RECORDS
CREATE TABLE collection_records (
  collection_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assignment_id  INT UNSIGNED NOT NULL,
  batch_id       INT UNSIGNED NOT NULL,
  household_id   INT UNSIGNED NOT NULL,
  collector_id   INT UNSIGNED NOT NULL,
  status         ENUM('Collected','Not Collected') NOT NULL,
  quantity_kg    DECIMAL(8,2) NOT NULL DEFAULT 0,
  waste_type     VARCHAR(40) NOT NULL DEFAULT 'Mixed',
  reason         VARCHAR(200) NULL,                     -- why not collected
  collected_at   DATETIME NOT NULL,
  UNIQUE KEY uq_col_once (assignment_id, household_id),
  CONSTRAINT fk_cr_asg FOREIGN KEY (assignment_id) REFERENCES assignments(assignment_id),
  CONSTRAINT fk_cr_wb  FOREIGN KEY (batch_id)      REFERENCES waste_batches(batch_id),
  CONSTRAINT fk_cr_hh  FOREIGN KEY (household_id)  REFERENCES households(household_id),
  CONSTRAINT fk_cr_col FOREIGN KEY (collector_id)  REFERENCES collectors(collector_id),
  CONSTRAINT chk_cr_qty CHECK (quantity_kg >= 0),
  INDEX idx_cr_date (collected_at)
) ENGINE=InnoDB;

-- D4. VEHICLE TRIPS  (every trip has an origin, a destination, start and completion time)
CREATE TABLE vehicle_trips (
  trip_id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vehicle_id         INT UNSIGNED NOT NULL,
  assignment_id      INT UNSIGNED NULL,                 -- small vehicle trips only
  trip_type          ENUM('Household to SCP','SCP to Transfer Station','Transfer Station to Landfill') NOT NULL,
  origin_route_id    INT UNSIGNED NULL,
  origin_scp_id      INT UNSIGNED NULL,
  origin_station_id  INT UNSIGNED NULL,
  dest_scp_id        INT UNSIGNED NULL,
  dest_station_id    INT UNSIGNED NULL,
  dest_landfill_id   INT UNSIGNED NULL,
  origin_label       VARCHAR(160) NOT NULL,
  destination_label  VARCHAR(160) NOT NULL,
  driver_name        VARCHAR(120) NULL,
  load_kg            DECIMAL(10,2) NOT NULL DEFAULT 0,
  status             ENUM('On Trip','Completed','Verified') NOT NULL DEFAULT 'On Trip',
  started_at         DATETIME NOT NULL,
  completed_at       DATETIME NULL,
  started_role       ENUM('Admin','Supervisor','Collector') NOT NULL,
  started_by         INT UNSIGNED NOT NULL,
  completed_role     ENUM('Admin','Supervisor','Collector') NULL,
  completed_by       INT UNSIGNED NULL,
  verified_role      ENUM('Admin','Supervisor') NULL,
  verified_by        INT UNSIGNED NULL,
  verified_at        DATETIME NULL,
  CONSTRAINT fk_trip_veh  FOREIGN KEY (vehicle_id)        REFERENCES vehicles(vehicle_id),
  CONSTRAINT fk_trip_asg  FOREIGN KEY (assignment_id)     REFERENCES assignments(assignment_id),
  CONSTRAINT fk_trip_or   FOREIGN KEY (origin_route_id)   REFERENCES routes(route_id),
  CONSTRAINT fk_trip_os   FOREIGN KEY (origin_scp_id)     REFERENCES scps(scp_id),
  CONSTRAINT fk_trip_ot   FOREIGN KEY (origin_station_id) REFERENCES transfer_stations(station_id),
  CONSTRAINT fk_trip_ds   FOREIGN KEY (dest_scp_id)       REFERENCES scps(scp_id),
  CONSTRAINT fk_trip_dt   FOREIGN KEY (dest_station_id)   REFERENCES transfer_stations(station_id),
  CONSTRAINT fk_trip_dl   FOREIGN KEY (dest_landfill_id)  REFERENCES landfills(landfill_id),
  CONSTRAINT chk_trip_time CHECK (completed_at IS NULL OR completed_at >= started_at),
  INDEX idx_trip_status (status)
) ENGINE=InnoDB;

-- D5. Which batches travelled on which trip
CREATE TABLE trip_batches (
  trip_id     INT UNSIGNED NOT NULL,
  batch_id    INT UNSIGNED NOT NULL,
  quantity_kg DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (trip_id, batch_id),
  CONSTRAINT fk_tb_trip  FOREIGN KEY (trip_id)  REFERENCES vehicle_trips(trip_id) ON DELETE CASCADE,
  CONSTRAINT fk_tb_batch FOREIGN KEY (batch_id) REFERENCES waste_batches(batch_id)
) ENGINE=InnoDB;

-- D6. SCP RECORDS (received from small vehicles / dispatched to large vehicles)
CREATE TABLE scp_records (
  scp_record_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  scp_id        INT UNSIGNED NOT NULL,
  batch_id      INT UNSIGNED NOT NULL,
  trip_id       INT UNSIGNED NOT NULL,
  movement      ENUM('Received','Dispatched') NOT NULL,
  quantity_kg   DECIMAL(10,2) NOT NULL,
  recorded_role ENUM('Admin','Supervisor','Collector') NOT NULL,
  recorded_by   INT UNSIGNED NOT NULL,
  recorded_at   DATETIME NOT NULL,
  UNIQUE KEY uq_scp_move (batch_id, movement),
  CONSTRAINT fk_scpr_scp   FOREIGN KEY (scp_id)   REFERENCES scps(scp_id),
  CONSTRAINT fk_scpr_batch FOREIGN KEY (batch_id) REFERENCES waste_batches(batch_id),
  CONSTRAINT fk_scpr_trip  FOREIGN KEY (trip_id)  REFERENCES vehicle_trips(trip_id)
) ENGINE=InnoDB;

-- D7. TRANSFER STATION RECORDS (received / dispatched quantity)
CREATE TABLE transfer_records (
  transfer_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  station_id    INT UNSIGNED NOT NULL,
  batch_id      INT UNSIGNED NOT NULL,
  trip_id       INT UNSIGNED NOT NULL,
  movement      ENUM('Received','Dispatched') NOT NULL,
  quantity_kg   DECIMAL(10,2) NOT NULL,
  recorded_role ENUM('Admin','Supervisor') NOT NULL,
  recorded_by   INT UNSIGNED NOT NULL,
  recorded_at   DATETIME NOT NULL,
  UNIQUE KEY uq_ts_move (batch_id, movement),
  CONSTRAINT fk_tr_ts    FOREIGN KEY (station_id) REFERENCES transfer_stations(station_id),
  CONSTRAINT fk_tr_batch FOREIGN KEY (batch_id)   REFERENCES waste_batches(batch_id),
  CONSTRAINT fk_tr_trip  FOREIGN KEY (trip_id)    REFERENCES vehicle_trips(trip_id)
) ENGINE=InnoDB;

-- D8. FINAL DISPOSAL RECORDS (landfill, quantity, date, status)
CREATE TABLE disposal_records (
  disposal_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  landfill_id    INT UNSIGNED NOT NULL,
  batch_id       INT UNSIGNED NOT NULL UNIQUE,
  trip_id        INT UNSIGNED NOT NULL,
  quantity_kg    DECIMAL(10,2) NOT NULL,
  received_at    DATETIME NOT NULL,
  disposal_date  DATE NULL,
  status         ENUM('Received','Disposed') NOT NULL DEFAULT 'Received',
  recorded_role  ENUM('Admin','Supervisor') NOT NULL,
  recorded_by    INT UNSIGNED NOT NULL,
  disposed_role  ENUM('Admin','Supervisor') NULL,
  disposed_by    INT UNSIGNED NULL,
  CONSTRAINT fk_dr_lf    FOREIGN KEY (landfill_id) REFERENCES landfills(landfill_id),
  CONSTRAINT fk_dr_batch FOREIGN KEY (batch_id)    REFERENCES waste_batches(batch_id),
  CONSTRAINT fk_dr_trip  FOREIGN KEY (trip_id)     REFERENCES vehicle_trips(trip_id)
) ENGINE=InnoDB;

-- D9. OPERATIONAL PROBLEMS reported by collectors (missed collection, blocked road ...)
CREATE TABLE operation_issues (
  issue_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assignment_id  INT UNSIGNED NULL,
  household_id   INT UNSIGNED NULL,
  collector_id   INT UNSIGNED NULL,
  issue_type     ENUM('Missed collection','Blocked road','Vehicle problem','Overloaded vehicle','Safety issue','Other') NOT NULL,
  description    VARCHAR(255) NOT NULL,
  status         ENUM('Open','Resolved') NOT NULL DEFAULT 'Open',
  resolution     VARCHAR(255) NULL,
  reported_at    DATETIME NOT NULL,
  resolved_role  ENUM('Admin','Supervisor') NULL,
  resolved_by    INT UNSIGNED NULL,
  resolved_at    DATETIME NULL,
  CONSTRAINT fk_oi_asg FOREIGN KEY (assignment_id) REFERENCES assignments(assignment_id) ON DELETE SET NULL,
  CONSTRAINT fk_oi_hh  FOREIGN KEY (household_id)  REFERENCES households(household_id) ON DELETE SET NULL,
  CONSTRAINT fk_oi_col FOREIGN KEY (collector_id)  REFERENCES collectors(collector_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- E. CITIZEN COMPLAINTS, PUBLIC BINS, APPLICATIONS
-- =====================================================================

-- E1. PUBLIC WASTE BINS (kept from the earlier version)
CREATE TABLE waste_bins (
  bin_id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bin_code          VARCHAR(30)  NOT NULL UNIQUE,
  ward_id           TINYINT UNSIGNED NOT NULL,
  area_road         VARCHAR(160) NOT NULL,
  zip_code          VARCHAR(10)  NULL,
  landmark          VARCHAR(160) NULL,
  latitude          DECIMAL(10,7) NULL,
  longitude         DECIMAL(10,7) NULL,
  bin_position      VARCHAR(200) NULL,
  bin_type          VARCHAR(60)  NOT NULL DEFAULT 'General',
  capacity_liters   DECIMAL(10,2) NOT NULL DEFAULT 240,
  fill_level        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  status            ENUM('Normal','Needs Collection','Urgent') NOT NULL DEFAULT 'Normal',
  install_date      DATE NULL,
  last_collected_at DATETIME NULL,
  added_by_admin    INT UNSIGNED NULL,
  updated_by_admin  INT UNSIGNED NULL,
  updated_by_supervisor INT UNSIGNED NULL,
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_bin_ward     FOREIGN KEY (ward_id)          REFERENCES wards(ward_id),
  CONSTRAINT fk_bin_added    FOREIGN KEY (added_by_admin)   REFERENCES admins(admin_id) ON DELETE SET NULL,
  CONSTRAINT fk_bin_upd_adm  FOREIGN KEY (updated_by_admin) REFERENCES admins(admin_id) ON DELETE SET NULL,
  CONSTRAINT fk_bin_upd_sup  FOREIGN KEY (updated_by_supervisor) REFERENCES supervisors(supervisor_id) ON DELETE SET NULL,
  INDEX idx_bin_status (status)
) ENGINE=InnoDB;

-- E2. COMPLAINTS (table name "reports" kept; Complaint No. shown as GC-00001)
CREATE TABLE reports (
  report_id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  citizen_id       INT UNSIGNED NOT NULL,
  household_id     INT UNSIGNED NULL,
  citizen_name     VARCHAR(120) NOT NULL,
  phone            VARCHAR(30)  NULL,
  bin_id           INT UNSIGNED NULL,
  ward_id          TINYINT UNSIGNED NOT NULL,
  area_road        VARCHAR(160) NOT NULL,
  zip_code         VARCHAR(10)  NULL,
  landmark         VARCHAR(160) NULL,
  latitude         DECIMAL(10,7) NULL,
  longitude        DECIMAL(10,7) NULL,
  issue_type       VARCHAR(80)  NOT NULL,
  details          TEXT NOT NULL,
  image_path       VARCHAR(255) NULL,
  status           ENUM('Pending','In Progress','Resolved') NOT NULL DEFAULT 'Pending',
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  edited_at        DATETIME NULL,
  updated_at       DATETIME NULL,
  updated_by_admin INT UNSIGNED NULL,
  updated_by_supervisor INT UNSIGNED NULL,
  resolved_at      DATETIME NULL,
  CONSTRAINT fk_report_citizen FOREIGN KEY (citizen_id)   REFERENCES citizens(citizen_id) ON DELETE CASCADE,
  CONSTRAINT fk_report_hh      FOREIGN KEY (household_id) REFERENCES households(household_id) ON DELETE SET NULL,
  CONSTRAINT fk_report_ward    FOREIGN KEY (ward_id)      REFERENCES wards(ward_id),
  CONSTRAINT fk_report_bin     FOREIGN KEY (bin_id)       REFERENCES waste_bins(bin_id) ON DELETE SET NULL,
  CONSTRAINT fk_report_upd_adm FOREIGN KEY (updated_by_admin) REFERENCES admins(admin_id) ON DELETE SET NULL,
  CONSTRAINT fk_report_upd_sup FOREIGN KEY (updated_by_supervisor) REFERENCES supervisors(supervisor_id) ON DELETE SET NULL,
  INDEX idx_report_status (status)
) ENGINE=InnoDB;

-- E3. BIN CLEANING RECORDS (public bins)
CREATE TABLE bin_cleaning_records (
  cleaning_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  bin_id         INT UNSIGNED NOT NULL,
  report_id      INT UNSIGNED NULL,
  supervisor_id  INT UNSIGNED NULL,
  admin_id       INT UNSIGNED NULL,
  cleaned_at     DATETIME NOT NULL,
  notes          VARCHAR(255) NULL,
  CONSTRAINT fk_bc_bin    FOREIGN KEY (bin_id)        REFERENCES waste_bins(bin_id) ON DELETE CASCADE,
  CONSTRAINT fk_bc_report FOREIGN KEY (report_id)     REFERENCES reports(report_id) ON DELETE SET NULL,
  CONSTRAINT fk_bc_sup    FOREIGN KEY (supervisor_id) REFERENCES supervisors(supervisor_id) ON DELETE SET NULL,
  CONSTRAINT fk_bc_admin  FOREIGN KEY (admin_id)      REFERENCES admins(admin_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- E4. JOB APPLICATIONS (Collector or Supervisor)
CREATE TABLE staff_applications (
  application_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  position            ENUM('Collector','Supervisor') NOT NULL DEFAULT 'Collector',
  full_name           VARCHAR(120) NOT NULL,
  email               VARCHAR(190) NOT NULL,
  full_address        VARCHAR(255) NOT NULL,
  date_of_birth       DATE NOT NULL,
  hsc_gpa             DECIMAL(3,2) NOT NULL,
  phone               VARCHAR(30) NOT NULL,
  reason              TEXT NOT NULL,
  application_status  ENUM('Pending','Hired','Rejected') NOT NULL DEFAULT 'Pending',
  submitted_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by_admin   INT UNSIGNED NULL,
  reviewed_at         DATETIME NULL,
  collector_id        INT UNSIGNED NULL,
  supervisor_id       INT UNSIGNED NULL,
  CONSTRAINT fk_app_admin FOREIGN KEY (reviewed_by_admin) REFERENCES admins(admin_id) ON DELETE SET NULL,
  CONSTRAINT fk_app_col   FOREIGN KEY (collector_id)  REFERENCES collectors(collector_id) ON DELETE SET NULL,
  CONSTRAINT fk_app_sup   FOREIGN KEY (supervisor_id) REFERENCES supervisors(supervisor_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- F. SYSTEM
-- =====================================================================
CREATE TABLE notifications (
  notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient_role  ENUM('Admin','Supervisor','Collector','Citizen') NOT NULL,
  recipient_id    INT UNSIGNED NOT NULL,
  message         VARCHAR(255) NOT NULL,
  is_read         TINYINT(1) NOT NULL DEFAULT 0,
  created_at      DATETIME NOT NULL,
  INDEX idx_notif_rec (recipient_role, recipient_id)
) ENGINE=InnoDB;

CREATE TABLE activity_logs (
  log_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_role  ENUM('Admin','Supervisor','Collector','Citizen','System') NOT NULL,
  user_id    INT UNSIGNED NULL,
  action     VARCHAR(80) NOT NULL,
  details    VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  INDEX idx_log_date (created_at)
) ENGINE=InnoDB;

CREATE TABLE role_permissions (
  permission_key VARCHAR(60) PRIMARY KEY,
  role_name      ENUM('Supervisor','Collector','Citizen') NOT NULL,
  description    VARCHAR(160) NOT NULL,
  is_allowed     TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- =====================================================================
--  STARTING DATA  (only master data - no fake operational records)
-- =====================================================================
--   First admin  ->  Email: puja.lohar@auw.edu.bd   Password: PUJA321
INSERT INTO admins (full_name, email, password_hash, admin_role, is_active)
VALUES ('Puja Lohar', 'puja.lohar@auw.edu.bd', '$2y$12$Z32njK17CPJOcoxKqO5TVO8JLcTzvYbnDMOglsQu3m3/DgjUzTZu2', 'Super Admin', 1);

INSERT INTO wards (ward_id, ward_name) VALUES
(1,'South Pahartali'),(2,'Jalalabad'),(3,'Panchlaish'),(4,'Chandgaon'),(5,'Mohra'),
(6,'East Sholoshahar'),(7,'West Sholoshahar'),(8,'Shulakbahar'),(9,'North Pahartali'),(10,'North Kattali'),
(11,'South Kattali'),(12,'Saraipara'),(13,'Pahartali'),(14,'Lalkhan Bazar'),(15,'Bagmoniram'),
(16,'Chawkbazar'),(17,'West Bakalia'),(18,'East Bakalia'),(19,'South Bakalia'),(20,'Dewan Bazar'),
(21,'Jamalkhan'),(22,'Enayet Bazar'),(23,'North Pathantuli'),(24,'North Agrabad'),(25,'Rampur'),
(26,'North Halishahar'),(27,'South Agrabad'),(28,'Pathantuli'),(29,'West Madarbari'),(30,'East Madarbari'),
(31,'Alkoron'),(32,'Andarkilla'),(33,'Firingee Bazar'),(34,'Patharghata'),(35,'Boxirhat'),
(36,'Gosaildanga'),(37,'North Middle Halishahar'),(38,'South Middle Halishahar'),(39,'South Halishahar'),(40,'North Patenga'),
(41,'South Patenga');

INSERT INTO role_permissions (permission_key, role_name, description, is_allowed) VALUES
('citizen_submit_complaint',   'Citizen',    'Citizens can submit new complaints', 1),
('citizen_edit_complaint',     'Citizen',    'Citizens can edit complaints that are still Pending', 1),
('collector_report_problem',   'Collector',  'Collectors can report collection / vehicle problems', 1),
('supervisor_manage_bins',     'Supervisor', 'Supervisors can update public waste bins', 1),
('supervisor_handle_complaints','Supervisor','Supervisors can update citizen complaints', 1);

-- Public bins from the earlier version (master data)
INSERT INTO waste_bins (bin_code, ward_id, area_road, zip_code, landmark, bin_position, bin_type, capacity_liters, fill_level, status, install_date, added_by_admin) VALUES
('B-104', 27, 'Agrabad Commercial Area, Sheikh Mujib Road', '4100', 'Near the bus stop',        'Left side of the bus stop, beside the lamp post', 'Large municipal bin', 1100, 0, 'Normal', '2025-02-12', 1),
('B-208', 15, 'GEC Circle, CDA Avenue',                     '4000', 'Beside the pharmacy',      'Right of the pharmacy entrance',                  'Wheelie bin',         660,  0, 'Normal', '2025-03-08', 1),
('B-410', 16, 'Chawkbazar Main Road',                       NULL,   'Beside the tea stall',     'At the junction corner, facing the tea stall',    'Public litter bin',   240,  0, 'Normal', '2025-06-01', 1);

INSERT INTO activity_logs (user_role, user_id, action, details, created_at)
VALUES ('System', NULL, 'Database created', 'GreenCity v4 schema installed', NOW());
