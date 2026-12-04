GREENCITY - SMART MUNICIPAL WASTE MANAGEMENT  (PHP + MySQL, version 4)
Chittagong City Corporation - 41 fixed wards
=====================================================================

INSTALL (XAMPP)
1. Copy the whole  greencity_project  folder into  C:\xampp\htdocs\
2. Start Apache and MySQL in the XAMPP Control Panel.
3. Open http://localhost/phpmyadmin -> Import -> choose  database.sql -> Go.
   (It re-creates the database  greencity_smart_db  with all tables, keys and relationships.)
4. Open http://localhost/greencity_project/
   If MySQL has a root password, change it in config/db.php.

FIRST ADMIN
   Email: puja.lohar@auw.edu.bd    Password: PUJA321
   (If the login ever fails, open fix_admin.php once on localhost, then delete it.)

QUICK SET-UP ORDER (all data is real - nothing fake is pre-loaded)
   1. Locations -> SCP / Transfer / Landfill : register SCPs, transfer stations, landfills
   2. Locations -> Routes & schedules       : create routes (ward + SCP) and their days/times
   3. Users -> Supervisors                  : create supervisors and assign their wards
   4. Vehicles -> Vehicles                  : register Small and Large vehicles with capacity
   5. Users -> Collectors                   : create collectors (ward, supervisor, small vehicle)
   6. Citizens register themselves and register / join a household (or admin adds households)
   7. Supervisor -> Assignments             : collector + small vehicle + route + date
   8. Collector -> My Collection            : start, mark each household, unload at SCP
   9. Supervisor -> Trips                   : verify the completed trip
  10. Supervisor -> SCP / Transfer / Landfill: large vehicle SCP -> transfer station -> landfill,
                                              then record the final disposal

MANDATORY WASTE SEQUENCE (enforced in includes/workflow.php)
   Household -> Small Vehicle -> SCP -> Large Vehicle -> Transfer Station -> Landfill -> Final Disposal
   One Waste Batch ID (e.g. WB-20261125-0001) connects every record of the same waste.

ROLES AND ACCOUNT IDs (each role has its own table)
   Admin      admins       ADM-0001
   Supervisor supervisors  SUP-0001
   Collector  collectors   COL-0001
   Citizen    citizens     CIT-0001
   Household  households   HH-00001     Vehicle  vehicles  VEH-0001
   Complaint  reports      GC-00001     Trip     vehicle_trips TRP-00001   Assignment ASG-00001
   Passwords are stored only as password_hash() values.

VALIDATIONS ENFORCED
   1  Collector cannot start without an assigned route and vehicle
   2  Small vehicle cannot do large-truck transport      3  Large vehicle cannot collect from households
   4  No vehicle can carry more than its capacity        5  No conflicting assignment for a busy vehicle
   6  Waste cannot be disposed before reaching the landfill
   7  SCP -> Transfer station -> Landfill order cannot be skipped
   8  Every trip stores origin, destination, start and completion time
   9  Supervisors verify completed trips                10 Admin sees the full waste movement history
   11 Every operation is written to activity_logs with user and time
   12 Incomplete trips cannot be completed or verified
   Also: vehicles under maintenance cannot be assigned; SCP / station / landfill capacity is checked.

DATABASE TABLES
   Accounts : admins, supervisors, supervisor_wards, collectors, citizens
   Locations: wards, scps, transfer_stations, landfills, routes, schedules, households
   Fleet    : vehicles, maintenance_records
   Waste    : assignments, waste_batches, collection_records, vehicle_trips, trip_batches,
              scp_records, transfer_records, disposal_records, operation_issues
   Citizens : reports (complaints with photo), waste_bins, bin_cleaning_records
   System   : staff_applications, notifications, activity_logs, role_permissions

Complaint photos are saved in  uploads/complaints/  (JPG / PNG / WEBP, max 2 MB).

======================================================================
 v5 – YEAR & MONTH CHARTS  (Admin > Reports > Reports & analytics)
======================================================================
Import order in phpMyAdmin:
  1. database.sql                  (creates the database – wipes old data)
  2. demo_history_2022_2025.sql    (adds past records for 2022–2025)

What the demo file adds: 3 history SCPs/routes (Wards 15, 7, 22), 24 households,
3 collectors, 5 vehicles, 6 citizens, 1 supervisor, about 177 waste batches that each
follow the full chain (Household -> Small vehicle -> SCP -> Large vehicle -> Transfer
station -> Large vehicle -> Landfill -> Final disposal), about 400 complaints and
about 100 maintenance records. Demo accounts use the password PUJA321.
2026 has no demo data: everything you enter in 2026 appears in the charts after a refresh.

Analytics page: the "Year" dropdown at the top.
  - All years  -> charts compare 2022, 2023, 2024, 2025, 2026
  - one year   -> the same charts switch to Jan – Dec of that year,
                  plus "selected year vs previous year" line charts.
Charts: bar, line, area, stacked bar, pie, donut, horizontal bar, polar area (orange & blue).
Each chart has a "Download PNG" button. Charts work offline (assets/chart.umd.min.js).

Waste movement history: new Year and Month filters to see old batches (e.g. June 2023).
