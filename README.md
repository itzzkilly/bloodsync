# BloodSync: Comprehensive Technical and Functional System Documentation

## 1. Executive Summary

BloodSync is a role-based, web-based blood supply coordination and inventory system implemented in PHP, MySQL/MariaDB, HTML, CSS, and JavaScript. It connects Philippine Red Cross (PRC) administrators, Red Cross chapter personnel, partner hospitals, and registered blood donors.

The implemented system supports:

- Chapter and hospital account management.
- Serialized blood-unit tracking, component shelf-life settings, and expiration status.
- Donor registration and eligibility determination.
- Donation recording, approval/rejection, and inventory integration.
- Hospital and inter-chapter requisitions.
- Reservation, shipment, receipt, and transfusion workflows.
- Hospital buffer stocks and critical-stock reconciliation.
- Role-specific notifications, reports, dashboards, profile management, and password reset.

The source confirms a PHP/PDO application with session-based role control and a relational MariaDB/MySQL schema. Several features are present in different levels of maturity: core workflows are implemented, while audit, API, transaction, isolation, accessibility, and compatibility controls have limitations described in this document.

## 2. Introduction and System Background

The system provides a shared operational environment for blood inventory and logistics activities. Chapter personnel maintain blood inventory and process requests; hospitals request and receive blood, record patient requests, and record transfusions; donors view eligibility and donation opportunities; and a PRC administrator manages chapter accounts.

BloodSync is designed around actual organizational records represented in the database:

- `prc_admins`
- `chapters`
- `hospitals`
- `donors`

Hospitals reference a chapter with `chapter_id`. Donors also reference a chapter. Chapters operate province-wide or city-wide inventory views based on PSGC region/province/city location data.

## 3. Problem Statement

Blood coordination involves distributed stock, strict blood-unit traceability, expiration monitoring, allocation to hospitals or patients, and notification of shortages. BloodSync addresses these needs through centralized database records and role-specific dashboards. The code does not claim to replace clinical procedures, laboratory accreditation processes, national transfusion standards, or physician approval; those external processes are not fully implemented or verified.

## 4. General and Specific Objectives

### General Objective

Provide an information system that supports blood inventory, requests, distribution, transfusions, donor management, and basic reporting for participating PRC chapters and hospitals.

### Specific Objectives

- Separate operations for PRC administrators, chapters, hospitals, and donors.
- Maintain unique serialized blood-unit records.
- Apply collection dates and configurable component shelf-life periods.
- Prevent expired units from normal availability and allocation.
- Integrate approved donations into chapter inventory.
- Support full and partial hospital requisition approval.
- Record hospital stock, patient requests, and transfusions.
- Reconcile hospital stock against configurable buffer levels.
- Notify authorized users of requests, shipment, delivery, donation decisions, and critical stock.
- Provide chapter and hospital reports and basic dashboard analytics.

## 5. Scope and Limitations

### Implemented scope

- Four authentication roles.
- Account profiles and role-specific account editing.
- Philippine region, province, city/municipality, and barangay address validation.
- Chapter inventory and blood-unit status history.
- Donation schedules and donor reservations.
- Hospital requisitions and patient matching/transfusion records.
- Inter-chapter requisitions.
- Password reset using Mailjet/SMTP and PHPMailer.
- Scheduled critical-stock monitoring through a CLI script.

### Explicit limitations

- No evidence of laboratory information-system integration or cross-agency APIs.
- No evidence of formal sample compatibility/matching rules beyond blood type and component equality.
- Inter-chapter request implementation is less transactional and less unit-linked than hospital request processing.
- Reports are HTML/PHP summaries; no verified PDF or spreadsheet export implementation is present.
- CSRF protection is implemented on selected forms but is not universal.
- Session-cookie and HTTP security headers are not comprehensively configured in source.
- Role checks are page/action-oriented, not backed by a centralized authorization framework or database permissions.
- Automated tests and CI configuration are not present in the repository.
- Medical, legal, and Philippine regulatory compliance is not proven by implementation alone.

## 6. System Users and Roles

| Role | Purpose | Primary modules | Restrictions |
|---|---|---|---|
| PRC Administrator | Manage chapter accounts and chapter locations | Chapter CRUD, chapter passwords, profile | Should not access chapter operational workflows through its page-level role checks |
| Red Cross Chapter | Operate chapter inventory and supply workflows | Inventory, donors, donations, requests, hospitals, inter-chapter requests, reports | Operational pages require chapter session role |
| Hospital | Submit and receive requests, record patient information and transfusions | Hospital dashboard, inventory, patient requests, requisitions, buffer stock, reports | Restricted to its own `hospital_id` in implemented hospital workflows |
| Donor | View eligibility and chapter opportunities | Donor dashboard, schedules/bookings, donor notifications, profile | Restricted to donor-specific page and its own donor record |

### Role-permission matrix

| Capability | PRC Admin | Chapter | Hospital | Donor |
|---|:---:|:---:|:---:|:---:|
| Manage chapter accounts | Yes | No | No | No |
| Verify/update chapter password | Yes | No | No | No |
| Add/dispose blood units | No | Yes | No | No |
| Review/approve/reject donation | No | Yes | No | No |
| Register/manage donors | No | Yes | No | No |
| Submit hospital requisition | No | No | Yes | No |
| Approve/reserve/ship requisition | No | Yes | No | No |
| Confirm delivery | No | No | Yes | No |
| Record transfusion | No | No | Yes | No |
| Configure buffer stock | No | No | Yes | No |
| Submit inter-chapter request | No | Yes | No | No |
| Book donation schedule | No | No | No | Yes |

Account isolation is implemented through separate tables and session values. Many pages use the session `username` and resolve the role-specific database record.

## 7. System Features and Modules

### Authentication and password reset

- Login searches `prc_admins`, `chapters`, `hospitals`, then `donors`.
- Successful login verifies bcrypt/PHP password hashes with `password_verify()`.
- Login regenerates the session ID and stores `username`, `role`, and role-specific IDs.
- Accounts with `password_reset_required = 1` cannot log in normally until reset.
- Forgotten-password search identifies one account by email and optional username.
- Reset tokens are SHA-256 hashed in `password_resets`; the source does not store the raw token.
- PHPMailer sends Mailjet SMTP reset links.

### PRC chapter management

The PRC administrator can add, edit, and delete chapters. Chapter creation validates:

- Chapter name length.
- Username format and uniqueness across account tables.
- Email format and length.
- Password length of at least eight characters.
- PSGC-style location codes.

A chapter password can be changed only after administrator password verification. Direct chapter password updates in profile editing require the account's current password.

### Donor management

Chapters view donor records and can create, edit, or manage associated donors. Donor eligibility is derived from stored status and the latest approved donation date. The implementation uses a 56-day eligibility period after a whole-blood approval; age and other medical screening are not fully enforced in code.

Donors have:

- Blood type and chapter association.
- Address, occupation, education, identity, and contact fields.
- Eligibility status.
- Next eligible date.
- Donation history.
- Donation schedule bookings.

### Donation workflows

Chapter staff log a donation with:

- Donor.
- Blood type.
- Component.
- Collection date.
- Quantity from 1 to 10.

The system generates one serial number per unit, creates a pending `donation_records` row, and creates pending `donation_record_units` rows. Approval:

1. Locks and validates the pending record.
2. Recalculates or uses the recorded expiration date.
3. Rejects expired or invalid records.
4. Creates one `blood_units` row per serial number.
5. Links donation units to inventory.
6. Updates the donor status and eligibility information.
7. Records approval history.

Rejection requires a reason and creates a rejection/audit history entry without entering inventory.

### Blood inventory

Blood units are the primary traceable inventory ledger. Supported blood types are A+, A-, B+, B-, AB+, AB-, O+, and O-. Components include whole blood, packed RBC, washed RBC, platelets, plasma, and cryoprecipitate.

Blood-unit states are:

- Available
- Reserved
- Shipped
- Delivered
- Transfused
- Expired
- Disposed

Chapter personnel can add serialized units and dispose available or expired units. Page reads auto-expire available units whose expiration date is earlier than the current Manila date.

The legacy `blood_inventory` table also exists. It stores aggregate or batch quantities and statuses, but the request and transfusion code generally operates through the more detailed `blood_units` ledger.

### Inventory expiry configuration

Chapters can configure 1 to 36,500 days per blood component. Default component periods are:

| Component | Default |
|---|---:|
| Whole Blood | 35 days |
| Packed RBC | 35 days |
| Washed RBC | 1 day |
| Buffy Coat-Poor RBC | 3 days |
| Platelet Concentrate | 5 days |
| Apheresis Platelets | 5 days |
| Leukocyte-Poor Platelet Concentrate | 5 days |
| Fresh Frozen Plasma | 365 days |
| Leukocyte-Poor Fresh Frozen Plasma | 365 days |
| Cryoprecipitate | 365 days |

Existing units retain their recorded expiration dates; settings affect only new units and donations.

### Serial numbers

Serial templates require exactly one `{DATE}` token and one `{SEQ}` token. `{DATE}` is MMDDYYYY and `{SEQ}` is a daily sequence padded to at least three digits. The system checks both `blood_units` and `donation_record_units` to avoid duplicates.

### Hospital requisitions

Hospitals submit requisitions to their linked chapter with:

- Blood type.
- Component.
- Quantity.
- Routine or emergency urgency.

The requisition status progresses through:

- Pending
- Partially Approved
- Approved
- Rejected
- Shipped
- Delivered
- Transfused
- Fulfilled

Chapter staff approve selected units by serial number. Approval reserves each unit and adds an approval-history row. Partial approval leaves the remaining quantity pending. Shipping changes reserved units to Shipped. Hospital delivery confirmation changes units to Delivered and reconciles hospital stock.

### Hospital patient requests and transfusions

Hospitals can create patient requests containing patient name/number, room, blood type, quantity, component, urgency, municipality, barangay, and PSGC address codes.

Before recording a transfusion, the system verifies:

- The patient request belongs to the hospital.
- The bag is in the hospital.
- The blood type and component match.
- The unit is Delivered.
- The unit is not expired.
- The bag count does not exceed the remaining patient quantity.
- Serial numbers are unique within one submission.

The unit becomes Transfused and is linked to the patient request. It is recorded in `blood_usage`, removed from available hospital stock, and a donor notification is created when the unit originated from a donor.

### Inter-chapter requests

Chapters can request whole blood from another chapter or allow an open fulfillment request.

Statuses are Pending, Approved, Rejected, Shipped, and Received. The fulfilling chapter validates available units and serials, reserves units, ships, and the requesting chapter confirms receipt and generates new inventory units for its own chapter.

This workflow is implemented, but it has weaker transaction/locking and traceability than hospital requisition processing.

### Hospital buffer stock and critical alerts

Hospitals configure one buffer quantity per blood type and component. Critical reconciliation:

1. Counts hospital units in `Delivered` or `Available` status that are not expired.
2. Groups stock by blood type and component.
3. Compares it with configured buffer quantities.
4. Creates or updates an Active alert when stock is below buffer.
5. Marks an alert Acknowledged when chapter staff acknowledge it.
6. Resolves it automatically when replenished or when hospital/chapter assignment changes.

The reconciliation job runs from CLI and iterates all hospitals with a chapter assignment. It also runs opportunistically for chapter/hospital header badge rendering.

### Notifications

Notifications are role/username targeted and may use `recipient_id`, `recipient_username`, or `recipient_type = 'all'`. Implemented notifications cover request creation, approval, partial approval, rejection, shipment, delivery, donation decisions, critical stock, schedules, urgent stock appeals, and transfusions.

### Reports and analytics

Chapter and hospital report pages provide report-period summaries, donated/distributed/remaining/transfused units, and geographic transfusion summaries. The chapter report also uses donation and fulfillment data. Chart helpers create server-rendered grouped bar chart markup.

### Accounts and profiles

Users can edit approved profile fields and upload JPG, PNG, or WEBP avatars up to 5 MB. Upload validation checks MIME type and image metadata and stores randomized filenames. Password changes require the current password except for administrator-managed chapter passwords.

## 8. Complete System Workflows

### A. Registration, authentication, and access

```mermaid
flowchart TD
    A[User submits login] --> B[Search role account tables]
    B --> C{Account found and password valid?}
    C -->|No| D[Generic login error]
    C -->|Yes| E{password_reset_required?}
    E -->|Yes| F[Require password reset]
    E -->|No| G[Regenerate session ID]
    G --> H[Store role and account IDs]
    H --> I[Redirect to role dashboard]
```

Page-level checks verify the session role for chapter, hospital, donor, or PRC-admin pages. Missing or incorrect roles redirect or display an unauthorized message.

### B. Donor eligibility

The donor dashboard calculates eligibility from stored status and recent approved donations. An approved donation sets the donor status to Ineligible and records a next eligible date. Subsequent queries return Eligible after the period expires. Chapter management can also set or derive status while recording donations.

### C. Donation review

```mermaid
sequenceDiagram
    participant C as Chapter
    participant D as Donation Records
    participant U as Blood Units
    participant G as Donor
    C->>D: Log donor, component, quantity, collection date
    D-->>C: Pending Approval with unique serials
    C->>D: Approve or reject
    alt Approve
        D->>U: Create one unit row per serial
        D->>D: Set Approved and approved_by
        D->>G: Update eligibility and history
    else Reject
        D->>D: Set Rejected, reason, and performed_by
    end
```

### D. Hospital requisition

```mermaid
flowchart TD
    A[Hospital submits requisition] --> B[Chapter receives notification]
    B --> C[Chapter locks request]
    C --> D[Calculate remaining quantity]
    D --> E[Select unique non-expired available units]
    E --> F{Enough units?}
    F -->|No| G[Cannot approve requested quantity]
    F -->|Yes| H[Approve selected quantity]
    H --> I[Reserve units]
    I --> J{Remaining quantity?}
    J -->|Yes| K[Partially Approved]
    J -->|No| L[Approved]
    L --> M[Chapter ships reserved units]
    K --> N[Later approval of remaining units]
    N --> M
    M --> O[Hospital confirms delivery]
    O --> P[Units become Delivered]
```

Partial approval uses `blood_request_approval_history`. A status of `Partially Approved` can still be shipped for already approved units without prematurely marking the remaining quantity fulfilled.

### E. Inter-chapter supply

The requesting chapter submits the request, the fulfilling chapter approves selected unit quantities or rejects, the fulfilling chapter marks units shipped, and the requester marks the shipment received. Receiving creates new serialled units in the requesting chapter.

### F. Hospital transfusion

The hospital creates a patient request, selects matching delivered units, and records transfusion. Each unit becomes Transfused, is linked to the patient request, decrements stock, and is logged. Hospital inventory totals are reconciled in `hospital_inventory` and detailed stock uses `blood_units`.

### G. Critical stock monitoring

The CLI job loads chapter-linked hospitals and reconciles every configured buffer. For each deficit it creates or updates a critical-stock alert and sends a chapter notification. If replenishment makes stock meet the buffer, an open Active/Acknowledged alert becomes Resolved.

### Exceptional scenarios

| Scenario | Implemented behavior |
|---|---|
| Insufficient chapter inventory | Approval or inter-chapter approval is rejected; no units are reserved |
| Repeated shipment/delivery | Status and row-count checks prevent duplicate state transitions |
| Duplicate serial | Serial uniqueness is checked against inventory and pending donation-unit rows |
| Expired unit | Excluded from available allocation and transfusion; page can mark it Expired |
| Invalid/expired donation | Approval is blocked without adding inventory |
| Duplicate donation approval | Pending-status check and unit-link checks prevent reprocessing |
| Rejection of partially/fully approved request | Rejection is only allowed before approved units exist |
| Canceled donation schedule booking | Booking status becomes Cancelled and later capacity becomes available |
| Hospital without chapter | Critical-stock reconciliation refuses alert routing |
| Invalid PSGC address | Address or chapter-location validation returns an error |

## 9. Functional Requirements

| ID | Functional Requirement | Role | Module | Status |
|---|---|---|---|---|
| FR-001 | The system shall authenticate users against role-specific account tables. | All | Authentication | Implemented |
| FR-002 | The system shall reject accounts with a required password reset. | All | Authentication | Implemented |
| FR-003 | The system shall regenerate the session ID after login. | All | Session | Implemented |
| FR-004 | The system shall route users to role-specific dashboards. | All | Navigation | Implemented |
| FR-005 | The system shall restrict operational pages according to the session role. | All | Authorization | Implemented with page checks |
| FR-006 | The PRC administrator shall create, edit, and delete chapters. | PRC Admin | Chapter management | Implemented |
| FR-007 | The system shall prevent duplicate usernames across account types. | PRC Admin/User | Account management | Implemented |
| FR-008 | The system shall validate chapter PSGC location codes. | PRC Admin | Chapter management | Implemented |
| FR-009 | The system shall verify the administrator password before chapter password change. | PRC Admin | Chapter password | Implemented |
| FR-010 | The system shall hash passwords with PHP password-hashing functions. | All | Authentication | Implemented |
| FR-011 | The system shall support password reset links with SHA-256 token hashes. | All | Password reset | Implemented |
| FR-012 | The system shall send password-reset email through configured Mailjet SMTP. | All | Password reset | Implemented when Mail configured |
| FR-013 | The system shall maintain donor demographic, contact, identity, and chapter data. | Chapter | Donor management | Implemented |
| FR-014 | The system shall calculate donor eligibility and next eligible date. | Donor/Chapter | Donor eligibility | Implemented partly |
| FR-015 | The system shall create pending donation records and unique bag serials. | Chapter | Donations | Implemented |
| FR-016 | The system shall prevent donation approval for invalid or expired donations. | Chapter | Donation approval | Implemented |
| FR-017 | The system shall create inventory units only after donation approval. | Chapter | Donation approval | Implemented |
| FR-018 | The system shall require a rejection reason for rejected donations. | Chapter | Donation approval | Implemented |
| FR-019 | The system shall maintain donation approval history. | Chapter | Donations | Implemented |
| FR-020 | The system shall store one serialled record for every blood unit. | Chapter | Inventory | Implemented |
| FR-021 | The system shall calculate expiration dates by component and chapter setting. | Chapter | Inventory | Implemented |
| FR-022 | The system shall expire available units past their expiration date. | Chapter/System | Inventory | Implemented by read/job-adjacent updates |
| FR-023 | The system shall allow disposal only of available or expired units. | Chapter | Inventory | Implemented |
| FR-024 | The system shall prevent allocation of expired or unavailable units. | Chapter | Allocation | Implemented |
| FR-025 | The system shall allow hospitals to submit linked-chapter requisitions. | Hospital | Requisitions | Implemented |
| FR-026 | The system shall support full, partial, rejected, shipped, delivered, transfused, and fulfilled states. | Chapter/Hospital | Requisitions | Partially implemented |
| FR-027 | The system shall prevent approval beyond the remaining requested quantity. | Chapter | Requisition approval | Implemented |
| FR-028 | The system shall reserve unique matching units during approval. | Chapter | Allocation | Implemented |
| FR-029 | The system shall preserve remaining quantities after partial approval. | Chapter | Partial approval | Implemented |
| FR-030 | The system shall record all approval actions in approval history. | Chapter | Audit | Implemented |
| FR-031 | The system shall allow a hospital to confirm shipment delivery. | Hospital | Delivery | Implemented |
| FR-032 | The system shall decrement hospital stock after transfusion. | Hospital | Transfusion | Implemented |
| FR-033 | The system shall prevent transfusion of mismatched, expired, or unavailable units. | Hospital | Transfusion | Implemented |
| FR-034 | The system shall record transfusion donor traceability where donor data exists. | Hospital | Transfusion | Implemented |
| FR-035 | The system shall support inter-chapter requests and receipt. | Chapter | Inter-chapter logistics | Implemented |
| FR-036 | The system shall configure hospital buffer quantities per blood type/component. | Hospital | Buffer stock | Implemented |
| FR-037 | The system shall create alerts for stock below configured buffer levels. | System/Chapter | Critical stock | Implemented |
| FR-038 | The system shall resolve alerts when replenishment satisfies the buffer. | System | Critical stock | Implemented |
| FR-039 | The system shall allow chapter acknowledgement of critical-stock alerts. | Chapter | Critical stock | Implemented |
| FR-040 | The system shall send role-appropriate notifications for operational changes. | System | Notifications | Implemented |
| FR-041 | The system shall allow chapters to schedule donation drives and capacity. | Chapter | Donation schedules | Implemented |
| FR-042 | The system shall prevent duplicate donor bookings for one schedule. | Donor | Donation schedules | Implemented |
| FR-043 | The system shall provide chapter and hospital reports for selected periods. | Chapter/Hospital | Reports | Implemented |
| FR-044 | The system shall allow role-specific profile editing and avatar upload. | All | Profiles | Implemented |

## 10. Non-Functional Requirements

### Functional suitability

The core blood, donor, requisition, allocation, and stock functions are implemented and connected. Gaps remain around medical workflow completeness and formal acceptance testing.

Testable requirement: selected workflows shall maintain consistent status and stock changes in both success and rollback scenarios.

### Performance efficiency

The application uses PDO prepared queries and indexes for major foreign keys and lookup fields. Some pages perform multiple queries and reconcile critical stock during page rendering.

Testable requirement: standard dashboard and request pages should remain usable with representative capstone datasets; monitor and document p95 response time. Large data exports or analytics are not paginated consistently.

### Compatibility

The implementation targets PHP 8.2+, PDO MySQL, MySQL/MariaDB, XAMPP/Apache, and modern browsers. Server-generated HTML and JavaScript are primarily vanilla.

Testable requirement: run login and principal workflows on supported PHP/MariaDB and browser combinations.

### Interaction capability

Role dashboards, navigation, skip-link markup, status messages, labels, and responsive viewport metadata are present. Many interfaces use inline styles and JavaScript alerts.

Testable requirement: validate keyboard operation, visible focus, labels, error announcements, zoom/reflow, and sufficient contrast. No formal WCAG 2.2 conformance claim is supported.

### Reliability

PDO transactions and row-count checks protect key donation, approval, shipment, delivery, and transfusion operations. Some inter-chapter operations and profile updates are not fully transactional.

Testable requirement: every tested stock mutation shall either commit consistently or roll back without partial allocation.

### Security

Passwords use `password_hash()`/`password_verify()`. Most database inputs use prepared statements. Selected forms use CSRF sessions, and avatar upload validates MIME and metadata.

Weaknesses:

- CSRF is not applied consistently.
- Session-cookie flags, CSP, HSTS, and security header configuration are not evident.
- Several exceptions expose database error text to the UI.
- Authorization is page-based rather than centralized.
- Password-reset and profile paths need rate limiting and robust account-enumeration controls.
- Uploaded files are not scanned by antivirus.
- Audit coverage is uneven, especially for account changes and inter-chapter actions.

Testable requirement: unauthorized role requests, tampered IDs, expired units, duplicate serials, and CSRF tampering shall be rejected.

### Maintainability

Shared helpers separate blood-request, blood-unit, donation, donor, address, and critical-stock logic. However, business logic is also embedded in dashboard files, and SQL schema repair is performed dynamically.

Testable requirement: maintain named helper coverage for each critical workflow and automated tests for all status transitions.

### Flexibility

The application is adaptable in local PHP deployments and configurable for component shelf life and serial formats. It does not provide environment-independent deployment tooling, Docker, migrations, or formal configuration for all services.

### Accessibility evidence

Positive evidence includes a skip link, viewport metadata, `role="status"`, `role="alert"`, `aria-live`, and form labels on several pages. The remainder requires audit: many low-level HTML controls use inline presentation, icon/status meaning may rely on color, and no evidence of formal keyboard or screen-reader testing exists.

## 11. System Architecture

### Technology

- PHP 8.2+.
- PDO MySQL/MariaDB.
- HTML5 and CSS.
- Vanilla JavaScript.
- PHPMailer as vendor dependency for password reset.
- XAMPP/Apache local deployment.
- Philippine address JSON assets.

### Architecture

![BloodSync System Architecture](docs/diagrams/system-architecture.svg)

<details>
<summary>View Mermaid source</summary>

```mermaid
flowchart LR
    U[Web browser] --> P[Presentation: PHP/HTML/CSS/JavaScript]
    P --> A[Application logic: dashboard PHP and includes helpers]
    A --> D[(MySQL/MariaDB bloodsync)]
    A --> N[Mailjet SMTP through PHPMailer]
    J[CLI critical-stock monitor] --> A
```

</details>

- Presentation: role dashboards, forms, charts, CSS, and browser scripts.
- Application/business logic: session checks, role routing, validation, transactions, serial generation, expiration, notifications, stock reconciliation.
- Data: normalized relational tables in `bloodsync`; uploads in `uploads/`; geographic JSON assets in `address/`.

### UML Use-Case Diagram

![BloodSync UML Use-Case Diagram](docs/diagrams/use-case.svg)

<details>
<summary>View Mermaid source</summary>

```mermaid
flowchart LR
    PRA((PRC Administrator))
    CH((Red Cross Chapter))
    HO((Hospital))
    DO((Donor))
    SYS[(BloodSync System)]

    PRA --> U1[Manage chapter accounts]
    PRA --> U2[Verify and reset chapter passwords]
    PRA --> U3[Manage chapter locations]

    CH --> U4[Manage serialized inventory]
    CH --> U5[Configure serial and expiry settings]
    CH --> U6[Manage donors and donation records]
    CH --> U7[Approve or reject donations]
    CH --> U8[Approve, reject, and ship requisitions]
    CH --> U9[Schedule donation drives]
    CH --> U10[Manage partner hospitals]
    CH --> U11[Process inter-chapter requests]
    CH --> U12[Acknowledge critical-stock alerts]
    CH --> U13[Generate chapter reports]

    HO --> U14[Submit blood requisitions]
    HO --> U15[Confirm blood delivery]
    HO --> U16[Create patient blood requests]
    HO --> U17[Record transfusions]
    HO --> U18[Configure buffer stock]
    HO --> U19[Generate hospital reports]
    HO --> U20[Maintain hospital profile]

    DO --> U21[View eligibility and next eligible date]
    DO --> U22[View donation history]
    DO --> U23[View donation drives]
    DO --> U24[Book or cancel a drive slot]
    DO --> U25[Maintain donor profile]

    U1 --> SYS
    U2 --> SYS
    U3 --> SYS
    U4 --> SYS
    U5 --> SYS
    U6 --> SYS
    U7 --> SYS
    U8 --> SYS
    U9 --> SYS
    U10 --> SYS
    U11 --> SYS
    U12 --> SYS
    U13 --> SYS
    U14 --> SYS
    U15 --> SYS
    U16 --> SYS
    U17 --> SYS
    U18 --> SYS
    U19 --> SYS
    U20 --> SYS
    U21 --> SYS
    U22 --> SYS
    U23 --> SYS
    U24 --> SYS
    U25 --> SYS
```

</details>

Use-case relationships implemented in the source include donor booking schedule capacity/duplicate checks, chapter approval of hospital or inter-chapter requests, hospital delivery/transfusion confirmation, and chapter acknowledgement of stock alerts.

### UML Class Diagram

![BloodSync UML Class Diagram](docs/diagrams/class-diagram.svg)

<details>
<summary>View Mermaid source</summary>

```mermaid
classDiagram
    class Account {
        <<abstract>>
        +int id
        +string username
        +string password
        +boolean passwordResetRequired
        +string profilePic
    }

    class PRCAdministrator {
        +string email
        +manageChapters()
        +verifyChapterPassword()
    }

    class Chapter {
        +string chapterName
        +string email
        +string locationType
        +string locationName
        +string regionCode
        +string provinceCode
        +manageInventory()
        +reviewDonation()
        +processRequest()
    }

    class Hospital {
        +string hospitalName
        +string location
        +submitRequisition()
        +confirmDelivery()
        +recordTransfusion()
        +configureBufferStock()
    }

    class Donor {
        +string fullName
        +date birthdate
        +string bloodType
        +string status
        +checkEligibility()
        +bookDonationDrive()
    }

    class BloodUnit {
        +int id
        +string serialNumber
        +string bloodType
        +string component
        +date collectionDate
        +date expirationDate
        +BloodUnitStatus status
        +logStatus()
    }

    class DonationRecord {
        +int id
        +date donationDate
        +int units
        +string approvalStatus
        +string component
        +approve()
        +reject(reason)
    }

    class BloodRequest {
        +int id
        +string bloodType
        +string component
        +int units
        +string urgency
        +RequestStatus status
        +approveUnits()
        +reject()
        +ship()
    }

    class BloodRequestUnit {
        +int quantity
        +date collectionDate
        +date expirationDate
        +string remarks
    }

    class HospitalPatientRequest {
        +string patientName
        +string patientNumber
        +string bloodType
        +string component
        +int quantity
        +string municipality
        +recordTransfusion()
    }

    class BloodUsage {
        +int unitsUsed
        +datetime dateTransfused
        +string administeredBy
        +string remarks
    }

    class HospitalBufferStock {
        +string bloodType
        +string component
        +int bufferQuantity
    }

    class CriticalStockAlert {
        +int currentStock
        +int bufferQuantity
        +int stockDeficit
        +AlertStatus alertStatus
        +acknowledge()
        +resolve()
    }

    class DonationSchedule {
        +string title
        +datetime startsAt
        +datetime endsAt
        +int capacity
        +ScheduleStatus status
    }

    class DonationScheduleBooking {
        +BookingStatus status
        +datetime bookedAt
        +cancel()
    }

    class Notification {
        +string recipientType
        +string recipientUsername
        +string title
        +string message
        +boolean isRead
    }

    Account <|-- PRCAdministrator
    Account <|-- Chapter
    Account <|-- Hospital
    Account <|-- Donor
    Chapter "1" --> "0..*" Hospital : affiliates
    Chapter "1" --> "0..*" Donor : manages
    Chapter "1" --> "0..*" BloodUnit : owns
    Chapter "1" --> "0..*" DonationRecord : reviews
    Chapter "1" --> "0..*" DonationSchedule : publishes
    Hospital "1" --> "0..*" BloodRequest : submits
    Hospital "1" --> "0..*" HospitalPatientRequest : creates
    Hospital "1" --> "0..*" HospitalBufferStock : configures
    Hospital "1" --> "0..*" CriticalStockAlert : receives
    Hospital "1" --> "0..*" BloodUsage : records
    Donor "1" --> "0..*" DonationRecord : performs
    Donor "1" --> "0..*" DonationScheduleBooking : creates
    DonationRecord "1" --> "1..*" BloodUnit : creates approved units
    BloodRequest "1" --> "0..*" BloodRequestUnit : allocates
    BloodRequestUnit "0..*" --> "0..1" BloodUnit : references
    HospitalPatientRequest "1" --> "0..*" BloodUsage : has
    BloodUnit "0..1" --> "0..1" BloodUsage : is transfused by
    BloodUnit "0..*" --> "1" Chapter : belongs to
    DonationSchedule "1" --> "0..*" DonationScheduleBooking : contains
    Chapter "1" --> "0..*" CriticalStockAlert : is notified for
    Notification "0..*" --> "1" Account : can target
```

</details>

### Blood Unit Lifecycle State Diagram

![Blood Unit Lifecycle State Diagram](docs/diagrams/blood-unit-lifecycle.svg)

<details>
<summary>View Mermaid source</summary>

```mermaid
stateDiagram-v2
    [*] --> Available : Donation approved or unit manually added
    Available --> Reserved : Allocated to requisition
    Available --> Expired : Expiration date passed
    Available --> Disposed : Chapter disposes unit
    Reserved --> Shipped : Chapter ships allocated unit
    Reserved --> Available : Reservation canceled or corrected
    Shipped --> Delivered : Hospital confirms receipt
    Delivered --> Transfused : Hospital records matching transfusion
    Expired --> Disposed : Chapter disposes expired unit
    Delivered --> [*]
    Transfused --> [*]
    Disposed --> [*]
```

</details>

### Hospital Requisition State Diagram

```mermaid
stateDiagram-v2
    [*] --> Pending : Hospital submits request
    Pending --> PartiallyApproved : Some units approved
    Pending --> Approved : All units approved
    Pending --> Rejected : Chapter rejects pending request
    PartiallyApproved --> Approved : Remaining units approved
    PartiallyApproved --> Shipped : Approved units shipped
    Approved --> Shipped : Reserved units shipped
    Shipped --> Delivered : Hospital confirms receipt
    Delivered --> Transfused : Units used for patient transfusion
    Transfused --> Fulfilled : Remaining quantity and process completed
    Rejected --> [*]
    Fulfilled --> [*]
```

### Activity Diagram: Donation Approval and Inventory Integration

```mermaid
flowchart TD
    A[Chapter logs donation] --> B[Generate unique serial numbers]
    B --> C[Save Pending Approval record]
    C --> D[Chapter reviews donation]
    D --> E{Approve or reject?}
    E -->|Reject| F[Require rejection reason]
    F --> G[Save Rejected status and history]
    G --> H[Notify chapter workflow]
    E -->|Approve| I[Validate collection date and expiration]
    I --> J{Donation expired or invalid?}
    J -->|Yes| K[Block approval]
    J -->|No| L[Lock donation record]
    L --> M[Create one Blood Unit per bag]
    M --> N[Link unit serials to donation]
    N --> O[Set donation to Approved]
    O --> P[Write approval history and status log]
    P --> Q[Update donor eligibility]
```

### Deployment Diagram

```mermaid
flowchart TB
    subgraph Client["User Workstations / Mobile Browsers"]
        B[Modern Web Browser]
    end

    subgraph Server["XAMPP / Apache Host"]
        W[Apache Web Server]
        P[PHP 8.2+ Runtime]
        A[BloodSync PHP Application]
        H[Includes and Dashboard Modules]
        J[Critical Stock CLI Job]
        U[Avatar and Interview Upload Storage]
    end

    subgraph Database["Database Server"]
        M[(MySQL or MariaDB)]
    end

    subgraph External["External Service"]
        MJ[Mailjet SMTP]
    end

    B -->|HTTP / HTTPS| W
    W --> P
    P --> A
    A --> H
    H --> M
    J --> M
    A --> U
    A -->|SMTP password reset| MJ
```

### Information Flow Diagram

```mermaid
flowchart LR
    PRA[PRC Administrator] -->|Chapter account/location data| CHAPTERDB[(BloodSync Database)]
    CHAPTER[Chapter] -->|Donation, inventory, serial, request decisions| CHAPTERDB
    CHAPTERDB -->|Inventory, requests, notifications, reports| CHAPTER
    DONOR[Donor] -->|Profile and schedule booking| CHAPTERDB
    CHAPTERDB -->|Eligibility, drives, urgent appeals| DONOR
    HOSPITAL[Hospital] -->|Requisition, patient request, buffer stock| CHAPTERDB
    CHAPTERDB -->|Approval, shipment, delivery, alerts, inventory, reports| HOSPITAL
    MONITOR[CLI Critical-Stock Monitor] -->|Read stock and buffers| CHAPTERDB
    CHAPTERDB -->|Critical and resolved alert records| MONITOR
    CHAPTERDB -->|Reset email data| SMTP[Mailjet SMTP]
```

### Database access

`config/db.php` sets `Asia/Manila`, creates a PDO connection, and sets MySQL session time zone to `+08:00`. Private database credentials may be supplied through environment variables or private outside-web-root files.

### Authentication and sessions

Sessions are the primary authentication state. Role and account ID values are set at login. Password-reset-required checks execute on protected pages.

### File handling

Profile avatars are stored in `uploads/avatars`. Donation interview sheets are referenced in `donation_records.interview_sheet_path`. No generic content-delivery or virus-scanning service is visible.

## 12. Database Design and Data Dictionary

### Table inventory

| Table | Purpose |
|---|---|
| `prc_admins` | PRC administrator accounts |
| `chapters` | Chapter accounts and PSGC locations |
| `hospitals` | Partner hospitals and chapter affiliations |
| `donors` | Donor profile, blood type, eligibility, and chapter |
| `blood_units` | Unique serialized blood-unit lifecycle ledger |
| `blood_inventory` | Legacy/batch quantity and status table |
| `blood_requests` | Hospital requisitions and clinical fields |
| `blood_request_units` | Unit quantities, serial/unit links, and remarks per requisition |
| `blood_request_approval_history` | Partial/full approval history |
| `blood_usage` | Hospital transfusion usage records |
| `blood_unit_status_log` | Unit lifecycle status history |
| `blood_unit_serial_settings` | Chapter serial format settings |
| `blood_unit_serial_sequences` | Daily sequence counters per template |
| `chapter_component_shelf_life_settings` | Dynamic chapter component expiry settings |
| `donation_records` | Donation and approval status |
| `donation_record_units` | One row per serial bag in a donation |
| `donation_approval_history` | Donation approval/rejection audit |
| `donation_schedules` | Chapter donation drives |
| `donation_schedule_bookings` | Donor schedule reservations |
| `chapter_blood_requests` | Inter-chapter supply requests |
| `chapter_donor_stock_alerts` | Chapter demand alerts by blood type |
| `hospital_buffer_stocks` | Configured hospital minimum stock |
| `critical_stock_alerts` | Active, acknowledged, or resolved hospital alerts |
| `hospital_inventory` | Legacy/blood-type-only hospital quantity summary |
| `hospital_patient_requests` | Hospital patient matching requests |
| `notifications` | Role-targeted operational notifications |
| `password_resets` | Reset token hashes and expiry/usage |

### Entity relationship diagram

```mermaid
erDiagram
    CHAPTERS ||--o{ HOSPITALS : affiliates
    CHAPTERS ||--o{ DONORS : manages
    CHAPTERS ||--o{ BLOOD_UNITS : owns
    CHAPTERS ||--o{ BLOOD_REQUESTS : receives
    CHAPTERS ||--o{ DONATION_RECORDS : reviews
    CHAPTERS ||--o{ DONATION_SCHEDULES : publishes
    HOSPITALS ||--o{ BLOOD_REQUESTS : submits
    HOSPITALS ||--o{ HOSPITAL_BUFFER_STOCKS : configures
    HOSPITALS ||--o{ CRITICAL_STOCK_ALERTS : has
    HOSPITALS ||--o{ HOSPITAL_PATIENT_REQUESTS : creates
    HOSPITALS ||--o{ BLOOD_USAGE : records
    DONORS ||--o{ DONATION_RECORDS : performs
    DONORS ||--o{ BLOOD_UNITS : donates
    DONATION_RECORDS ||--o{ DONATION_RECORD_UNITS : contains
    DONATION_RECORDS ||--o{ BLOOD_UNITS : creates
    BLOOD_REQUESTS ||--o{ BLOOD_REQUEST_UNITS : allocates
    BLOOD_REQUESTS ||--o{ BLOOD_REQUEST_APPROVAL_HISTORY : has
    BLOOD_UNITS ||--o{ BLOOD_UNIT_STATUS_LOG : logs
    BLOOD_UNITS ||--o{ BLOOD_USAGE : is_transfused
    DONATION_SCHEDULES ||--o{ DONATION_SCHEDULE_BOOKINGS : has
```

### Major data types and relationships

- `chapters.id` is referenced by hospitals and donors.
- `hospitals.id` is referenced by requests, patient requests, inventory, usage, buffer stock, and alerts.
- `blood_units.serial_number` has a unique index.
- `blood_requests` uses blood type, component, quantity, urgency, and status.
- `blood_request_units` links each allocation to a request and optional unit.
- `blood_usage` links hospital, unit, requisition, patient, blood type, component, and transfusion timestamp.
- `critical_stock_alerts` links hospital and chapter and stores current stock, buffer, deficit, and status timestamps.
- `password_resets` stores account type, account ID, token hash, IP, expiry, usage, and creation time.

### Normalization and integrity observations

- `blood_inventory`, `hospital_inventory`, and detailed unit ledger tables duplicate inventory information at different levels.
- `blood_requests.units` and `blood_request_units` represent total and approved quantities separately.
- `blood_units.hospital_id` and `blood_request_id` represent allocation state in parallel with request and allocation tables.
- `hospital_inventory` is blood-type-only and omits component, while detailed blood units include component.
- `chapters` and hospitals store textual locations as well as PSGC codes.
- Some dynamic schema helpers create tables without foreign keys or migrations.
- The consolidated SQL establishes important foreign keys and unique indexes, but not every helper-created table is constrained as strongly.
- Cascades can delete or null donor, unit, and request links; auditing must be considered before hard deletes.
- Chapter deletion may interact with dependent chapter, hospital, donor, and inventory records.

### Major transaction effects

| Operation | Database effects |
|---|---|
| Donation approval | Updates donation status; inserts blood units; links donation serial units; writes status log/history |
| Donation rejection | Updates status/reason; writes rejection history |
| Requisition approval | Inserts allocation units; reserves units; updates request status; writes history; creates notification |
| Shipment | Changes units Reserved→Shipped and request status as appropriate |
| Delivery | Changes units Shipped→Delivered; reconciles stock |
| Transfusion | Changes unit Delivered→Transfused; inserts usage; decrements hospital stock; creates donor notification |
| Inter-chapter receipt | Updates inter-chapter status and creates receiving chapter units |
| Critical stock reconciliation | Creates/updates/resolves alert records and may create chapter notifications |

## 13. Business Rules

1. Only approved donations enter chapter inventory.
2. Rejected and pending donations do not become Available units.
3. Every current inventory unit should have a unique serial number.
4. Available units require a valid, unexpired collection/expiration state for allocation.
5. Requisition approval cannot exceed the remaining requested quantity.
6. Partial approval leaves a remaining quantity and status `Partially Approved`.
7. Rejection is prevented after approved units exist.
8. Unit status transitions must match request state and prevent duplicate action.
9. Delivery confirmation belongs to the target hospital.
10. Transfusion requires matching blood type, component, hospital ownership, Delivered status, and unexpired unit.
11. Hospital stock is associated with a chapter for routing critical alerts.
12. Chapter stock aggregation supports province-wide inventory where valid location codes exist.
13. Hospital buffer alerts are component-specific.
14. Replenishment to or above buffer resolves an open alert.
15. Serial formats require `{DATE}` and `{SEQ}` exactly once.
16. Existing expiration dates do not change when chapter shelf-life settings change.
17. Schedule bookings are unique by schedule and donor.
18. Account usernames are checked across account types.

Rules only partly enforced:

- Donor medical eligibility is not a complete clinical screening system.
- Hospital blood-group compatibility is not implemented beyond matching type/component in transfusion.
- Inter-chapter unit allocations may not maintain the same persistent unit-level destination and audit trail.
- `Fulfilled` and `Transfused` statuses may be conceptual rather than consistently enforced by all transitions.
- Chapter/Hospital account removal can expose data-integrity issues without complete cascade planning.

## 14. Security and Data Privacy Analysis

### Positive controls

- PHP password hashing and verification.
- PDO parameterized statements in the reviewed modules.
- Role/session page checks.
- Session ID regeneration on login.
- Reset required state.
- SHA-256 reset-token storage.
- Reset expiry and used timestamp.
- Avatar MIME, metadata, size, and randomized filename checks.
- Selected CSRF tokens for profile, serial settings, transfusion, and donation actions.
- Upload path checks to prevent some arbitrary avatar paths.

### Areas requiring improvement

1. CSRF protection is not universal.
2. Session cookies do not show an explicit `HttpOnly`, `Secure`, `SameSite`, lifetime, or rotation policy.
3. Security headers are not clearly configured.
4. Database errors are displayed directly in some places.
5. Password reset does not show clear evidence of throttling or one-time transaction locking.
6. Upload directories should prevent execution and should ideally use object storage or malware scanning.
7. Sensitive patient names and request details appear in relational records and HTML reports; access and retention policies are not implemented/documented.
8. Audit logs cover units and donations but not every account, profile, hospital, or requisition action.
9. Dynamic role-to-table SQL is constrained by allowlists in the source but should be centralized.
10. Data export and backup encryption/recovery procedures are not implemented in source.

### SQL injection and XSS

Prepared statements are widely used for identifiers and user values. Dynamic table names are role-mapped and not taken directly from arbitrary request input. Output generally uses `htmlspecialchars()`, but inline page code should undergo a complete XSS audit, especially notification text and legacy values.

## 15. System Limitations and Recommendations

### Greatest-impact improvements

1. Add centralized authorization middleware and a formal permission matrix.
2. Add CSRF protection and hardened session/cookie settings on every state-changing request.
3. Add transactional locking to inter-chapter and profile workflows.
4. Unify inventory: choose `blood_units` as the source of truth and reconcile/replace aggregate tables.
5. Add automated unit/integration tests for status transitions and stock mutations.
6. Add comprehensive audit logging for account changes and all clinical/logistics decisions.
7. Add medical compatibility validation only after defining approved clinical rules and professional approval.
8. Implement pagination, query indexes, and monitoring for large inventory/report datasets.
9. Add role-based audit, backup, retention, and access-review procedures.
10. Conduct formal WCAG 2.2 keyboard, contrast, and screen-reader testing.

### Other limitations

- Dashboard JavaScript and CSS are partly inline, increasing maintainability risk.
- Error handling varies among modules.
- No migration framework or environment-specific deployment manifest.
- No formal API contract or external system integration.
- Report exports are not evident.
- The application uses multiple status fields for one lifecycle, creating inconsistency risk.
- Legacy seed data contains placeholder/reset credentials and sample records that must not be deployed unchanged.

## 16. System Testing and Acceptance Criteria

| Test Case ID | Module | Scenario | Preconditions | Test Steps | Expected Result | Priority |
|---|---|---|---|---|---|---|
| TC-001 | Login | Valid chapter login | Chapter account active | Enter valid username/password | Chapter session and dashboard | High |
| TC-002 | Login | Required reset account | `password_reset_required=1` | Enter credentials | Login rejected; reset required | High |
| TC-003 | PRC Admin | Add chapter | Valid unique data | Submit chapter form | Chapter created and hashed password stored | High |
| TC-004 | PRC Admin | Duplicate username | Existing username in another role | Submit new chapter | Creation rejected | High |
| TC-005 | Donation | Approve valid unit | Pending unexpired donation | Approve donation | Unit rows and status history created | High |
| TC-006 | Donation | Reject donation | Pending donation | Enter reason and reject | Rejected status/history; no inventory | High |
| TC-007 | Donation | Expired donation | Collection date and expiry invalid | Attempt approval | Approval rejected; no unit added | High |
| TC-008 | Inventory | Add serialized stock | Chapter location valid | Add quantity/component/date | Unique units and calculated expiry | High |
| TC-009 | Inventory | Dispose expired unit | Expired unit available | Dispose unit | Status becomes Disposed | Medium |
| TC-010 | Requisition | Full approval | Enough available matching units | Approve full quantity | Unit rows reserved; status Approved | High |
| TC-011 | Requisition | Partial approval | Available < requested | Approve available quantity | Status Partially Approved; remainder retained | High |
| TC-012 | Requisition | Insufficient inventory | No matching unit | Attempt approval | Request remains and error shown | High |
| TC-013 | Requisition | Duplicate serial | One serial repeated | Submit approval | Duplicate rejected | High |
| TC-014 | Requisition | Ship and deliver | Approved reserved units | Ship then hospital confirm | Shipped→Delivered consistently | High |
| TC-015 | Requisition | Rejection after approval | Already partial/approved | Attempt reject | Rejected action blocked | High |
| TC-016 | Transfusion | Valid bag | Delivered matching unexpired unit | Record patient and bag | Unit Transfused; usage/stock updated | High |
| TC-017 | Transfusion | Expired bag | Unit expiration passed | Attempt transfusion | Rejected; status unchanged | High |
| TC-018 | Transfusion | Wrong component/type | Unit mismatch | Attempt transfusion | Rejected | High |
| TC-019 | Transfusion | Duplicate bag | Same serial selected twice | Submit | Rejected | High |
| TC-020 | Buffer | Below minimum | Configured buffer > stock | Run reconciliation | Active alert + chapter notification | High |
| TC-021 | Buffer | Alert acknowledgement | Active alert | Chapter acknowledges | Acknowledged status/timestamp | High |
| TC-022 | Buffer | Stock replenished | Stock >= buffer | Run reconciliation | Alert Resolved | High |
| TC-023 | Inter-chapter | Approval | Fulfiller has enough units | Approve and ship | Status transitions; shipment notification | High |
| TC-024 | Inter-chapter | Insufficient stock | Fulfiller lacks units | Approve | Rejected/blocked | High |
| TC-025 | Schedule | Duplicate booking | Donor already booked | Submit again | Duplicate rejected | Medium |
| TC-026 | Schedule | Capacity exceeded | Schedule full | Submit | Booking rejected | Medium |
| TC-027 | Profile | Avatar validation | Oversize/non-image file | Upload | Rejected safely | High |
| TC-028 | Security | Unauthorized chapter action | Hospital/donor session | Direct URL request | Access denied | High |
| TC-029 | Security | CSRF tampering | State-changing form | Invalid/missing token | Request rejected where protected | High |
| TC-030 | Accessibility | Keyboard navigation | Desktop browser | Navigate principal flows | Focus, labels, errors usable | Medium |

## 17. Overall End-to-End System Explanation

The four account types enter the system through a shared login page. On authentication, the server establishes a role and redirects to the appropriate dashboard. PRC administration manages chapter accounts, while chapters manage donors and the operational supply of blood. Hospitals submit requirements to their affiliated chapters, and donors interact with schedules and their own eligibility/health information.

A blood unit begins in one of several ways:

- Donor donation pending approval.
- Direct chapter inventory entry.
- Receipt of an inter-chapter shipment.

For a donor donation, the chapter records the bag quantity and serials. Approval validates the record and creates detailed blood-unit ledger rows. Rejection leaves the record in the audit history without entering inventory.

Chapter inventory is allocated to hospital requisitions. The chapter selects unique available units, reserves them, records approval, ships them, and the hospital confirms delivery. Delivered units become hospital stock. The hospital may add matching patient requests and then select eligible units for transfusion. Transfusion updates unit status, writes usage data, decrements stock, and preserves the unit/donor traceability chain where available.

Hospital stock is also compared to configured buffer stocks. The reconciliation process creates, acknowledges, updates, and resolves critical alerts. Chapter users receive alerts and hospital users see their own conditions.

Notifications connect these state changes to the relevant role. Reports aggregate donation, distribution, stock, and transfusion records for dashboard and period-based review.

The full implementation is therefore a closed loop: **account and organization setup → donor/donation → available serialized inventory → request and allocation → shipment/delivery → hospital inventory → transfusion and usage reporting**, with critical-stock and notification controls operating alongside the lifecycle.

## 18. Glossary

- **Blood Unit:** A single serialized blood bag or component record.
- **Buffer Stock:** Minimum stock quantity configured by a hospital for a blood type/component pair.
- **Chapter:** A Philippine Red Cross organizational account responsible for regional chapter operations.
- **Collection Date:** Date the blood unit is collected.
- **Component:** The blood product type, such as whole blood, packed RBC, plasma, or platelets.
- **Critical Stock:** Hospital stock below its configured buffer quantity.
- **Donation Record:** Donor-level source transaction pending approval or resolved by approval/rejection.
- **Delivered:** Unit has reached and been accepted by the hospital.
- **Disposed:** Unit deliberately removed from usable inventory.
- **Expiration Date:** Date after which allocation/transfusion is normally not allowed.
- **Fulfilled:** Requisition has completed all remaining operational requirements in status design.
- **Partially Approved:** Request has approved units but also retains remaining pending quantity.
- **PRC Administrator:** System administrator responsible for chapter account management.
- **PSGC:** Philippine Standard Geographic Code.
- **Reserved:** Unit is assigned to an approved request and unavailable to other allocations.
- **Serial Number:** Unique human-readable identifier for a blood unit.
- **Shipped:** Unit left the supplying chapter and is in shipment.
- **Shelf Life:** Configurable number of days between collection and expiration.
- **Transfused:** Unit was administered and recorded against a hospital patient request.

## Local Setup

1. Place the project in a local web-server directory such as `C:\xampp\htdocs\bloodsync`.
2. Start Apache and MySQL/MariaDB.
3. Create a database named `bloodsync`.
4. Import `database/bloodsync.sql`.
5. Verify `config/db.php` or supply private/environment database settings.
6. Open `http://localhost/bloodsync/`.

Default fallback credentials are not listed here. Obtain and reset seeded or live accounts before deployment.

## Critical Stock CLI

```bash
php jobs/monitor_critical_stock.php
```

The job exits with an error status if any hospital reconciliation fails. It may be scheduled using Windows Task Scheduler or another system scheduler.
