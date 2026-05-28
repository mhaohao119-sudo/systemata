# School Enrollment System Revision Plan

## Updated Database Schema
- `enrollees.student_id VARCHAR(10) UNIQUE`: automatic `YYYY-NNNNN` student number.
- `student_id_sequences(enrollment_year, last_sequence)`: row-locked yearly counter that resets naturally per year.
- `users.employee_name`, `users.status`, `users.is_archived`, `users.archived_at`: employee account management with Active, Inactive, Archived states.
- `maintenance_records`: shared maintenance table for User Roles, Tuition Fees, School Year, Grade Levels, Sections, Subjects, and Miscellaneous Fees.
- Optional `telephone_number` and `mobile_number` columns were added to parent tables for future split contact fields.

## ERD Suggestions
- `users 1..n audit_log`: user actions and login/logout events.
- `users 1..n maintenance_records`: `created_by` and `updated_by` ownership.
- `enrollees 1..n payment_transactions`: payments, online payments, refunds.
- `enrollees 1..1 documents`, `mother_info`, `father_info`, `emergency_consent`.
- `student_id_sequences 1..n enrollees` by enrollment year convention, not a hard FK.
- Future normalization: replace `program_level` strings with `grade_level_id` from maintenance records and add `sections.grade_level_id`.

## Backend Logic
- Student IDs are generated inside the enrollment transaction using `SELECT ... FOR UPDATE`.
- Contact validation accepts mobile and landline formats. Optional telephone fields can be blank.
- Role middleware is centralized through `requireRole()`.
- Audit logs now include login, logout, user creation/edit/archive/delete, and maintenance changes.
- Manual backup now uses the shared backup function and basename-protected restore/download/delete paths.

## Frontend UI Improvements
- Added `maintenance.php` for separate CRUD-style maintenance modules.
- Added `reports.php` with filters, print, CSV, Excel, and print-to-PDF output.
- Added SweetAlert confirmations for archive/delete/restore-sensitive actions where updated.
- Added Home and Back buttons on the verified Request Refund screen.
- Removed direct maintenance mode toggle from the Admin Dashboard; it remains in System Settings.

## Migration / Update Script
- Run `database_updates.sql` in phpMyAdmin or MySQL CLI.
- The PHP helper `ensureCoreSchema()` also guards required tables/columns at runtime.

## Security Improvements
- PDO emulated prepares disabled.
- New pages use role checks.
- Backup file actions are constrained to the backup directory.
- Archived/inactive employee accounts cannot log in.
- Permanent delete actions require confirmation in updated modules.

## Suggested Folder Structure
- `includes/`: move `db_connection.php`, shared helpers, auth middleware.
- `modules/admin/`: admin dashboard, user management, settings, backup.
- `modules/maintenance/`: maintenance controllers/views.
- `modules/reports/`: report generation/export handlers.
- `modules/enrollment/`: public registration, student views.
- `modules/payments/`: cashier, online payment, receipts, refunds.
- `assets/js/`: shared validation and SweetAlert helpers.
- `assets/css/`: admin theme and public theme.

## Full Implementation Plan
1. Apply `database_updates.sql`.
2. Smoke-test enrollment and confirm IDs like `2026-00001`.
3. Verify admin can add/edit/deactivate/archive/delete employee accounts.
4. Populate maintenance records for roles, school years, grade levels, sections, subjects, tuition fees, and miscellaneous fees.
5. Replace remaining hardcoded dropdowns with active `maintenance_records` queries.
6. Expand SweetAlert to all legacy confirm/alert calls.
7. Add a real PDF library such as TCPDF or Dompdf if direct PDF downloads are required beyond browser save-as-PDF.
8. Move flat PHP files into the suggested folders during a second refactor pass.
