# BloodSync

BloodSync is a centralized blood inventory and medical logistics system for the Philippine Red Cross and partner healthcare facilities. It connects chapter administrators, hospitals, and registered blood donors in one system for managing blood stock, donation activity, blood requests, dispatches, transfusions, and reports.

## System Features

### Role-Based Portals

- **PRC Administrator**
  - Manage Philippine Red Cross chapters.
  - Add, edit, view, and delete chapter accounts.
  - Manage chapter credentials with administrator password verification.
  - Configure chapter locations using Philippine region, province, city/municipality, and barangay data.
- **Red Cross Chapter**
  - Monitor inventory by blood type and blood component.
  - Add serialized blood units and track collection and expiration dates.
  - Auto-expire eligible units and dispose of unavailable stock.
  - Review, approve, or reject donor donations.
  - Create and manage blood donation drives and donor bookings.
  - Manage chapter donors and partner hospitals.
  - Process hospital and inter-chapter blood requests.
  - Monitor hospital critical-stock alerts and chapter-level supply needs.
- **Hospital**
  - Submit routine or emergency blood requisitions.
  - Record patient blood requests and matching/transfusion details.
  - Confirm receipt of shipped blood units.
  - Configure buffer stock thresholds for each blood type and component.
  - View available blood, open requests, and critical-stock conditions.
  - Generate transfusion and supply reports.
- **Donor**
  - View personal blood type, eligibility status, donation history, and next eligible date.
  - Browse blood needs and available chapter donation drives.
  - Reserve or cancel donation slots.
  - View urgent blood-stock appeals and chapter information.

### Blood Inventory and Unit Tracking

- Supports A+, A-, B+, B-, AB+, AB-, O+, and O- blood types.
- Tracks blood components such as whole blood and packed red blood cells.
- Uses serialized blood unit records with collection, expiration, and status data.
- Maintains inventory history for available, reserved, shipped, delivered, transfused, expired, and disposed units.
- Calculates component-level stock totals and hospital availability.

### Requests and Fulfillment

- Supports hospital requisitions with patient, physician, clinical, and preparation details.
- Tracks request states including pending, partially approved, approved, rejected, shipped, delivered, transfused, and fulfilled.
- Allocates specific blood units to approved requests.
- Supports inter-chapter requests, approval, rejection, shipping, and receipt workflows.
- Sends role-specific notifications for new requests, approvals, shipment, receipt, donations, and stock alerts.

### Donations and Donor Management

- Records donation dates, components, units, serial numbers, interview sheets, and approval decisions.
- Separates pending, approved, and rejected donations.
- Adds approved donations to chapter inventory.
- Records approval or rejection history for audit purposes.
- Applies donor eligibility periods after donations.
- Allows chapters to publish donation schedules and donors to book limited-capacity slots.

### Critical Stock and Reporting

- Compares hospital current stock with configured buffer-stock minimums.
- Generates active and acknowledged critical-stock alerts.
- **Active** alerts indicate stock below the buffer requirement and can be acknowledged by the chapter.
- **Acknowledged** alerts show that the chapter reviewed the condition and can be resolved after replenishment.
- **Resolved** alerts indicate the buffer requirement is met and are updated automatically by stock reconciliation.
- Shows a prominent critical-stock badge in the header for chapter and hospital users.
- Chapter users can quickly see the number of hospitals with critical stock conditions.
- Hospital users can quickly see the number of their own critical stock conditions.
- Includes a scheduled CLI monitor for reconciling hospital critical-stock conditions.
- Provides weekly and monthly chapter and hospital reports.
- Reports donated, distributed, remaining, and transfused units.
- Supports geographic summaries for donor locations and transfusions.

### Accounts and Security

- Separate authentication flows for PRC administrators, chapters, hospitals, and donors.
- Role and session checks restrict access to authorized portals and actions.
- Password changes are handled through verified role-specific administrator controls.
- PRC, chapter, and hospital password-management actions require the relevant account verification.
- Profiles and uploaded files, including avatars and interview sheets, are managed through account settings.
- Philippine address selections are validated against PSGC-style region, province, city/municipality, and barangay codes.

## Technology

- PHP
- MySQL / MariaDB
- HTML and CSS
- JavaScript
- PDO database access

## Requirements

- XAMPP or another PHP and MySQL/MariaDB environment
- PHP 8.2 or later
- PDO MySQL extension
- A modern web browser

## Local Setup

1. Place the project in a local web-server directory such as `C:\xampp\htdocs\bloodsync`.
2. Start Apache and MySQL from the XAMPP control panel.
3. Create a MySQL database named `bloodsync`.
4. Import [`database/bloodsync.sql`](database/bloodsync.sql) through phpMyAdmin or the MySQL command line.
5. Confirm the database settings in [`config/db.php`](config/db.php). The default local configuration uses:
   - Host: `localhost`
   - User: `root`
   - Password: empty
   - Database: `bloodsync`
6. Open `http://localhost/bloodsync/` in a browser.

## Mailjet Password Reset Setup

Composer and PHPMailer are used for password-reset email delivery:

```bash
C:\xampp\php\php.exe C:\path\to\composer.phar require phpmailer/phpmailer
```

This project includes its Mailjet SMTP values in `C:\xampp\config\bloodsync-mail.php`, outside the public web root. Keep this file private and never add it to Git.

The configured reset sender is `killy.magallanes@students.isatu.edu.ph`. It must be verified in the Mailjet account. Environment variables can override the private configuration:

- `MAILJET_SMTP_HOST`
- `MAILJET_SMTP_PORT`
- `MAILJET_SMTP_ENCRYPTION`
- `MAILJET_SMTP_USERNAME`
- `MAILJET_SMTP_PASSWORD`
- `MAILJET_FROM_EMAIL`
- `MAILJET_FROM_NAME`
- `BLOODSYNC_BASE_URL`

The existing `password_resets` table can also support PRC administrators. Apply the following live-database update if it has not already been imported:

```sql
ALTER TABLE password_resets
MODIFY account_type ENUM('donor','hospital','chapter','prc_admin') DEFAULT NULL;
```

The Forgot Password workflow searches account email fields across `prc_admins`, `chapters`, `hospitals`, and `donors`. If an email belongs to multiple accounts, enter the matching username to select the correct account safely. It always returns a generic success response and stores only the SHA-256 hash of the reset token.

## Critical Stock Monitor

The critical-stock reconciliation job is restricted to CLI execution:

```bash
php jobs/monitor_critical_stock.php
```

It can be scheduled periodically with the Windows Task Scheduler or another system scheduler.

## Project Structure

- `dashboards/` - Role-specific dashboards and workflows
- `includes/` - Authentication, database helpers, reporting, inventory, and request logic
- `config/` - Database configuration
- `database/` - Consolidated database schema and seed data
- `address/` - Philippine PSGC region, province, city/municipality, and barangay JSON data
- `assets/` - CSS and JavaScript files
- `profile/` - Profile settings and profile editing
- `jobs/` - Scheduled background tasks
- `uploads/` - Profile pictures and donation interview sheets
