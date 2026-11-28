# BloodSync — Bug Fix Changelog

This documents every issue found and fixed while reviewing the codebase against
the BloodSync database schema (donors, hospitals, chapters, notifications) and
the project paper. No new pages, layouts, styling, or database columns were
added — every fix either corrects broken logic/markup or aligns the PHP code
with the database structure you already have.

## Accessibility baseline (2026-11-12)
Added a skip link, named navigation landmarks, a focusable main-content target,
accessible names and expanded-state announcements for shared navigation
controls, and keyboard focus return for the account and sidebar disclosures.
The page title bar now sticks below the global navigation, beside the sidebar,
and fills the main content area.
Global styles now provide visible focus indicators, respect reduced-motion
preferences, allow login content to grow when zoomed, and no longer force a
minimum width on every table. The login form now has associated visible labels.
Transactional success and error messages in donor, inventory, request, hospital,
and profile workflows are exposed as status or alert announcements.

PHP syntax checks passed for all pages. Browser checks verified skip-link
keyboard operation, navigation disclosure focus behavior, and no horizontal
overflow at a narrow viewport on the reports page. This is a baseline
improvement, not a completed WCAG 2.2 AA audit; remaining page-specific
accessibility issues, including modal focus management and assistive-technology
testing, still require review.

## Hospital dashboard presentation
Removed the redundant manual "Report Blood Stock" form and its summary-inventory
update handler. The hospital dashboard now uses a unified content layout, shows
the registered Red Cross chapter, and calculates open-request and eligible
available-unit summaries from existing records.

## 1. Duplicate / nested HTML documents (broken layout on most pages)
`includes/header.php` renders the *entire* page shell — `<!DOCTYPE html>`,
`<head>`, the top nav, the left sidebar, and an opening `<main>` — and expects
the including page to just print its content and then close `</main></div>`
before `</body></html>`.

Several pages instead printed a **second** full `<!DOCTYPE html><html><head>
<body>` right after including the header, and never closed the sidebar/main
wrapper the header had opened. This produced invalid, broken markup (two
`<html>`/`<body>` tags on one page) and an inconsistent layout.

Fixed in:
- `dashboards/donor.php`
- `dashboards/hospital.php`
- `dashboards/iloilo.php`
- `notifications.php`
- `profile/profile_settings.php`
- `profile/edit_profile.php`

## 2. Asset/link path bug on root-level pages (`includes/header.php`)
`$base_path` used to be decided by `file_exists(__DIR__.'/../assets/images/logo.png')`,
which always evaluates the same way no matter which script included the
header. In practice this meant every link/asset always got a `../` prefix —
correct for pages under `dashboards/` or `profile/`, but **wrong** for
root-level pages like `notifications.php` (logo, CSS, "About", notification
bell, logout, etc. would all point one directory too high).

Fixed by computing the real folder depth of the *calling* script relative to
the project root, so the prefix is correct regardless of where a script lives.

## 3. Wrong notifications link in the profile dropdown (`includes/header.php`)
The dropdown menu linked to `notifications.php` with an extra, incorrect
`bloodsync/` segment (`$base_path . 'bloodsync/notifications.php'`), while the
bell icon in the top bar correctly used `$base_path . 'notifications.php'`.
The dropdown link is now consistent with the bell icon.

## 4. Sidebar showed chapter-admin links to every role (`includes/header.php`)
The left sidebar was hard-coded to always show the full Guimaras Chapter admin
menu (Manage Inventory, Manage Requests, Manage Donors, Register Hospital,
Generate Reports, Inventory Analytics) — even to hospital and donor accounts,
who have no business seeing (or clicking into) those admin-only tools. The
sidebar label was also hard-coded to "Guimaras Chapter" for every user.

The menu and label are now built based on `$_SESSION['role']`:
- **Chapter**: full admin menu (unchanged from before).
- **Hospital**: Request Blood Units, Blood Availability.
- **Donor**: Donation History.
- Sidebar subtitle now reads "Guimaras Chapter" / "Iloilo Chapter" / "Partner
  Hospital" / "Registered Donor" as appropriate.

## 5. Cross-chapter access control gap
- `dashboards/guimaras.php` only checked `role === 'chapter'`, so the Iloilo
  (or any other) chapter account could open the **Guimaras admin dashboard**
  directly by URL.
- `dashboards/iloilo.php` had **no role check at all** — it only ran
  `includes/auth_check.php`, which merely confirms *someone* is logged in.
  Any authenticated donor or hospital account could open this chapter
  dashboard directly by URL.

Both pages now verify the specific chapter account (`guimaras` vs. any other
chapter), and `includes/header.php`'s "Home" link was updated to route each
chapter account to the correct dashboard (previously it always pointed
"chapter" role users at `guimaras.php`, which would have bounced an Iloilo
user straight into the new access-denied check).

## 6. `dashboards/iloilo.php` copy‑paste content bugs
This page was a copy of `guimaras.php` that was never updated: the `<title>`,
the welcome banner, and the "System Overview" text all said **"Guimaras
Chapter"**. It now:
- Looks up the real chapter name from the `chapters` table (falls back to a
  readable version of the username if the table can't be reached).
- Uses that name in the title, welcome banner, and overview text.

## 7. `login.php` never queried the `chapters` database table
Chapter login only ever checked a hard-coded array of two accounts
(`guimaras` / `iloilo`). The `chapters` table from your schema — meant to hold
Guimaras, Iloilo, and any other Red Cross chapter an admin registers — was
never queried, so any chapter added through the database could never log in.

`login.php` now also checks the `chapters` table (bcrypt or legacy plain-text
password, same tolerant check already used for hospitals/donors), and routes
any chapter other than `guimaras` to the shared partner-chapter dashboard.
The original two hard-coded accounts still work unchanged, so nothing that
worked before stops working.

## 8. `index.php` redirected every returning session to the same dashboard
If you were already logged in and revisited `index.php`, it always redirected
you to `dashboards/guimaras.php` — regardless of whether you were actually a
donor, a hospital, or the Iloilo chapter. Fixed to route by the session's
actual role/username, matching the logic already used in `login.php` and
`notifications.php`.

## 9. Profile editing was completely broken for every role (schema mismatch)
This is the most serious bug: `profile/edit_profile.php`'s `UPDATE`
statements referenced columns that **do not exist** on the real tables:

| Role     | Table       | Bug                                                              |
|----------|-------------|-------------------------------------------------------------------|
| Hospital | `hospitals` | Tried to `SET contact = ?` and `email = ?` — neither column exists |
| Donor    | `donors`    | Tried to `SET email = ?, contact = ?` — neither column exists      |
| Chapter  | `chapters`  | Tried to `SET contact = ?` — the real column is `contact_number`   |

Because of this, **saving your profile always failed with a database error**,
for every single role, every time. The form has been corrected to only submit
and update columns that actually exist:
- **Hospitals** can now edit `hospital_name` and `location` (both real
  columns that were previously not editable at all) instead of the phantom
  email/contact fields.
- **Donors** keep editing `full_name` and `blood_type` (both real columns);
  the phantom email/contact fields were removed.
- **Chapters** keep editing `email` and contact number, now correctly mapped
  to the real `contact_number` column.

Two related fixes in the same file:
- **Password change validation** now also accepts a legacy plain-text stored
  password (mirroring the tolerant check `login.php` already uses), so
  accounts seeded with a plain-text password aren't permanently unable to set
  a new one.
- **Username uniqueness** is now checked across `chapters`, `hospitals`, and
  `donors` together (it used to only check the current user's own table),
  preventing a renamed account from silently colliding with an account of a
  different role, which would confuse `login.php`'s lookup order.

## 10. `profile/profile_settings.php` display bugs
- Removed a dead lookup against a `facilities` table keyed on a
  `facility_id` column — neither exists in the schema. It never actually ran
  (the guard condition was always false), but it referenced structure that
  isn't part of your database.
- The hospital "Location" field was reading a non-existent `address` key and
  therefore always showed the hard-coded fallback text. It now reads the
  real `location` column from the `hospitals` table.
- The "Organization / Chapter" block was hard-coded to "Guimaras Chapter" for
  every chapter account. It now shows the real `chapter_name` from the
  database (or a sensible fallback based on the username) — so an Iloilo
  chapter user viewing their own profile no longer sees "Guimaras Chapter".

## 11. Minor correctness fix
`includes/header.php`'s notification-count query compared the
**HTML-escaped** copy of the username (`$session_user`, run through
`htmlspecialchars()`) against the raw value stored in the database. For
ordinary usernames this made no visible difference, but it was technically
comparing the wrong value. It now uses the raw session username for the
database query and only escapes for on-screen display.

---

### Not changed in the original bug-fix review
During that review, no database schema, authentication mechanism, navigation
structure, or visual styling was altered beyond what was needed to fix the
bugs above. Sidebar links to modules that weren't part of that bug-fix pass
were left as-is.

## 12. Hospital buffer stock and critical alerts
Hospitals can configure minimum quantities by blood type and component from
**Buffer Stock**. Their dashboard compares those minimums with eligible,
unexpired hospital units. A shortage creates one active alert and a chapter
notification; repeated checks update the same alert rather than sending
duplicates. Chapter personnel can filter, inspect, and acknowledge alerts.
Alerts are automatically resolved when stock reaches the buffer amount, and a
later shortage creates a new history record.

The monitor counts hospital `blood_units` in `Delivered` or `Available` status
with a non-expired expiration date. Delivery confirmation, transfusion, buffer
updates, and hospital/chapter dashboard views trigger reconciliation.

To also catch time-based expiration changes while nobody is using the web app,
schedule `jobs/monitor_critical_stock.php` to run periodically. On Windows,
configure Task Scheduler to run `C:\xampp\php\php.exe` with
`C:\xampp\htdocs\bloodsync\jobs\monitor_critical_stock.php` every five minutes.

## 13. Donated blood approval workflow
New donations logged by chapter personnel are recorded as **Pending Approval**
and keep their serial-number reservations outside `blood_units`, so they do not
increase available inventory. Chapter personnel can search and filter the
chapter-scoped donation queue, review donor and collection details, then
approve or reject each record. Approval creates the inventory units once in a
transaction; rejection requires a reason and is recorded in the audit history
and chapter notifications.

Existing donations already linked to inventory are retained as approved during
the schema migration. Hospital and inter-chapter allocation queries only use
available, unexpired units whose linked donation has been approved.
