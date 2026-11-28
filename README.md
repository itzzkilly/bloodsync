# bloodsync
Capstone Project

Members:
Killy Magallanes
Jowelyn Liza
Kathrina Cassandra Sison
John Pabriaga
Kea Joy Langreo


Novemebr 28, 2026
-Added a PRC administrator account:
Username: prc_admin
Dashboard: prc_admin.php
-Added PRC chapter management:
Add, edit, view, and delete chapters.
-Chapter passwords require PRC administrator verification before resetting.
-Chapters can no longer add chapters.
-Replaced chapter province/city fields with structured location data:
-Chapter location type: Province or City.
-Region, province, city/municipality, and barangay codes.
-Integrated the existing address JSON files into:
address_helpers.php
address_dropdowns.js
-Updated donor registration and patient blood requests with cascading Philippine address dropdowns.
-Added PHP validation for mismatched or invalid address selections.
-Added PSGC-style code columns to chapter, donor, and patient-request records.
-Consolidated PRC, password-reset, chapter, donor, and patient address schemas into bloodsync.sql.
-Removed the separate PRC and password-reset migration SQL files.