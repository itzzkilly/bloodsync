-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 14, 2026 at 05:24 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `bloodsync`
--

-- --------------------------------------------------------

--
-- Table structure for table `blood_inventory`
--

CREATE TABLE `blood_inventory` (
  `id` int(11) NOT NULL,
  `chapter_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `component` varchar(60) NOT NULL DEFAULT 'Whole Blood',
  `units` int(11) NOT NULL DEFAULT 0,
  `collection_date` date DEFAULT NULL,
  `expiration_date` date DEFAULT NULL,
  `status` enum('Available','Reserved','Expired','Used') NOT NULL DEFAULT 'Available',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_inventory`
--

INSERT INTO `blood_inventory` (`id`, `chapter_id`, `blood_type`, `component`, `units`, `collection_date`, `expiration_date`, `status`, `created_at`, `updated_at`) VALUES
(2, 1, 'A+', 'Whole Blood', 18, '2026-06-24', '2026-10-05', 'Available', '2026-09-05 12:03:29', '2026-09-22 02:30:43'),
(3, 1, 'B+', 'Whole Blood', 4, '2026-02-18', '2026-09-04', 'Expired', '2026-09-05 12:04:07', '2026-09-22 02:30:43'),
(4, 1, 'O+', 'Whole Blood', 3, '2026-09-02', '2026-09-17', 'Available', '2026-09-05 12:22:05', '2026-09-22 02:30:43'),
(5, 1, 'O+', 'Whole Blood', 3, '2026-09-01', '2026-09-22', 'Available', '2026-09-05 12:22:28', '2026-09-22 02:30:43'),
(6, 1, 'B+', 'Whole Blood', 2, '2026-08-13', '2026-09-29', 'Available', '2026-09-05 12:23:08', '2026-09-22 02:30:43'),
(7, 1, 'AB+', 'Whole Blood', 0, '2026-09-05', NULL, 'Available', '2026-09-05 12:31:21', '2026-09-22 02:30:43'),
(8, 2, 'A+', 'Whole Blood', 0, NULL, NULL, 'Available', '2026-09-05 12:45:02', '2026-09-22 02:30:43'),
(9, 1, 'A+', 'Whole Blood', 1, '2026-09-05', NULL, 'Available', '2026-09-05 12:45:50', '2026-09-22 02:30:43'),
(10, 2, 'AB+', 'Whole Blood', 1, NULL, NULL, 'Available', '2026-09-05 12:47:03', '2026-09-22 02:30:43'),
(11, 1, 'AB+', 'Whole Blood', 1, '2026-09-05', NULL, 'Available', '2026-09-05 12:47:42', '2026-09-22 02:30:43'),
(12, 1, 'O-', 'Whole Blood', 1, '2026-09-05', NULL, 'Available', '2026-09-05 20:09:27', '2026-09-22 02:30:43'),
(13, 1, 'A+', 'Whole Blood', 9, '2026-09-01', '2026-09-30', 'Available', '2026-09-08 15:08:14', '2026-09-22 02:30:43');

-- --------------------------------------------------------

--
-- Table structure for table `blood_requests`
--

CREATE TABLE `blood_requests` (
  `id` int(11) NOT NULL,
  `chapter_id` int(11) NOT NULL,
  `hospital_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `units` int(11) NOT NULL,
  `urgency` enum('Routine','Emergency') NOT NULL DEFAULT 'Routine',
  `status` enum('Pending','Partially Approved','Approved','Rejected','Shipped','Delivered','Transfused','Fulfilled') NOT NULL DEFAULT 'Pending',
  `notes` varchar(255) DEFAULT NULL,
  `patient_surname` varchar(100) DEFAULT NULL,
  `patient_first_name` varchar(100) DEFAULT NULL,
  `patient_middle_name` varchar(100) DEFAULT NULL,
  `patient_age` int(3) DEFAULT NULL,
  `patient_birthdate` date DEFAULT NULL,
  `patient_sex` enum('Male','Female') DEFAULT NULL,
  `attending_physician` varchar(150) DEFAULT NULL,
  `ward` enum('Pay','Charity') DEFAULT NULL,
  `room_no` varchar(20) DEFAULT NULL,
  `tel_no` varchar(20) DEFAULT NULL,
  `clinical_diagnosis` varchar(255) DEFAULT NULL,
  `prev_transfusion_when` varchar(100) DEFAULT NULL,
  `prev_transfusion_where` varchar(100) DEFAULT NULL,
  `component` varchar(60) DEFAULT NULL,
  `indication_code` varchar(10) DEFAULT NULL,
  `indication_other` varchar(255) DEFAULT NULL,
  `requesting_physician` varchar(150) DEFAULT NULL,
  `time_prepared` varchar(10) DEFAULT NULL,
  `date_prepared` date DEFAULT NULL,
  `or_number` varchar(50) DEFAULT NULL,
  `psi_number` varchar(50) DEFAULT NULL,
  `med_tech_on_duty` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_requests`
--

INSERT INTO `blood_requests` (`id`, `chapter_id`, `hospital_id`, `blood_type`, `units`, `urgency`, `status`, `notes`, `patient_surname`, `patient_first_name`, `patient_middle_name`, `patient_age`, `patient_birthdate`, `patient_sex`, `attending_physician`, `ward`, `room_no`, `tel_no`, `clinical_diagnosis`, `prev_transfusion_when`, `prev_transfusion_where`, `component`, `indication_code`, `indication_other`, `requesting_physician`, `time_prepared`, `date_prepared`, `or_number`, `psi_number`, `med_tech_on_duty`, `created_at`, `updated_at`) VALUES
(5, 1, 2, 'A+', 2, 'Emergency', 'Transfused', '', 'Magallanes', 'Killy', 'Tajonera', 21, '2005-04-30', 'Male', 'Dr. Magallanes', 'Charity', '4', NULL, 'fhjnawdje', 'kgkdsk', 'kfjsk', 'Whole Blood', 'WB1', NULL, 'jfjeskef', '10:30Am', '2026-09-05', 'nfjf', 'ebb', 'wenbb', '2026-09-05 12:35:10', '2026-09-22 02:30:43'),
(6, 1, 2, 'AB+', 2, 'Emergency', 'Transfused', '', 'Liza', 'Jowelyn', 'fjk', 20, '2004-02-04', 'Female', 'nndffnj', 'Charity', '55', NULL, 'djsfnk', 'nnfj', 'fnjnfjs', 'Washed RBC', 'WP3', NULL, 'bmdkmvsm', NULL, '2026-09-05', NULL, NULL, NULL, '2026-09-05 12:41:03', '2026-09-22 02:30:43'),
(7, 1, 2, 'A+', 1, 'Routine', 'Transfused', '', 'kjgh', 'hjj', 'kjjk', 7, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Whole Blood', 'WB1', NULL, NULL, NULL, '2026-09-05', NULL, NULL, NULL, '2026-09-05 13:01:00', '2026-09-22 02:30:43'),
(8, 1, 1, 'A+', 1, 'Routine', 'Delivered', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Whole Blood', NULL, NULL, NULL, '02:34 PM', '2026-11-12', NULL, NULL, NULL, '2026-11-12 06:20:56', '2026-11-12 06:34:40'),
(9, 1, 1, 'A+', 2, 'Routine', 'Delivered', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Packed RBC', NULL, NULL, NULL, '06:06 PM', '2026-11-12', NULL, NULL, 'dsd', '2026-11-12 06:41:41', '2026-11-12 10:07:07'),
(10, 1, 1, 'O+', 5, 'Routine', 'Pending', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Whole Blood', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-11-12 11:25:19', '2026-11-12 11:25:19');

-- --------------------------------------------------------

--
-- Table structure for table `blood_request_approval_history`
--

CREATE TABLE `blood_request_approval_history` (
  `id` int(11) NOT NULL,
  `request_id` int(11) NOT NULL,
  `approved_units` int(11) NOT NULL,
  `remaining_units` int(11) NOT NULL,
  `approved_by` varchar(100) NOT NULL,
  `approved_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_request_approval_history`
--

INSERT INTO `blood_request_approval_history` (`id`, `request_id`, `approved_units`, `remaining_units`, `approved_by`, `approved_at`) VALUES
(1, 8, 1, 0, 'guimaras', '2026-11-12 06:34:12'),
(2, 9, 1, 1, 'guimaras', '2026-11-12 10:02:38'),
(3, 9, 1, 0, 'guimaras', '2026-11-12 10:06:39');

-- --------------------------------------------------------

--
-- Table structure for table `blood_request_units`
--

CREATE TABLE `blood_request_units` (
  `id` int(11) NOT NULL,
  `request_id` int(11) NOT NULL,
  `blood_unit_id` int(11) DEFAULT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `component` varchar(60) NOT NULL,
  `quantity` int(11) NOT NULL DEFAULT 1,
  `collection_date` date DEFAULT NULL,
  `expiration_date` date DEFAULT NULL,
  `remarks` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_request_units`
--

INSERT INTO `blood_request_units` (`id`, `request_id`, `blood_unit_id`, `blood_type`, `component`, `quantity`, `collection_date`, `expiration_date`, `remarks`, `created_at`) VALUES
(2, 8, 2, 'A+', 'Whole Blood', 1, '2026-11-11', '2026-12-16', NULL, '2026-11-12 06:34:12'),
(3, 9, 5, 'A+', 'Packed RBC', 1, '2026-11-11', '2026-12-16', NULL, '2026-11-12 10:02:38'),
(4, 9, 6, 'A+', 'Packed RBC', 1, '2026-11-10', '2026-12-15', NULL, '2026-11-12 10:06:39');

-- --------------------------------------------------------

--
-- Table structure for table `blood_units`
--

CREATE TABLE `blood_units` (
  `id` int(11) NOT NULL,
  `serial_number` varchar(100) NOT NULL,
  `donor_id` int(11) DEFAULT NULL,
  `donation_record_id` int(11) DEFAULT NULL,
  `chapter_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `component` varchar(60) NOT NULL DEFAULT 'Whole Blood',
  `collection_date` date DEFAULT NULL,
  `expiration_date` date DEFAULT NULL,
  `status` enum('Available','Reserved','Shipped','Delivered','Transfused','Expired','Disposed') NOT NULL DEFAULT 'Available',
  `hospital_id` int(11) DEFAULT NULL,
  `blood_request_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `hospital_patient_request_id` int(11) DEFAULT NULL,
  `patient_name` varchar(255) DEFAULT NULL,
  `patient_municipality` varchar(150) DEFAULT NULL,
  `transfused_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_units`
--

INSERT INTO `blood_units` (`id`, `serial_number`, `donor_id`, `donation_record_id`, `chapter_id`, `blood_type`, `component`, `collection_date`, `expiration_date`, `status`, `hospital_id`, `blood_request_id`, `created_at`, `updated_at`, `hospital_patient_request_id`, `patient_name`, `patient_municipality`, `transfused_at`) VALUES
(1, 'BU-2026-0505', 6, 2, 1, 'O-', 'Whole Blood', '2026-09-05', '2027-02-15', 'Available', NULL, NULL, '2026-09-05 20:09:27', '2026-09-22 02:30:43', NULL, NULL, NULL, NULL),
(2, 'BSU-20261112142605-0E3BBFC2', NULL, NULL, 1, 'A+', 'Whole Blood', '2026-11-11', '2026-12-16', 'Delivered', 1, 8, '2026-11-12 06:26:05', '2026-11-12 06:34:40', NULL, NULL, NULL, NULL),
(3, 'BSU-20261112143317-974BC681', NULL, NULL, 1, 'A+', 'Whole Blood', '2026-11-11', '2026-12-16', 'Available', NULL, NULL, '2026-11-12 06:33:17', '2026-11-12 06:33:17', NULL, NULL, NULL, NULL),
(4, 'BSU-20261112143329-0B311826', NULL, NULL, 1, 'A+', 'Whole Blood', '2026-11-11', '2026-12-16', 'Available', NULL, NULL, '2026-11-12 06:33:29', '2026-11-12 06:33:29', NULL, NULL, NULL, NULL),
(5, 'BSU-20261112144057-7FF303FF', NULL, NULL, 1, 'A+', 'Packed RBC', '2026-11-11', '2026-12-16', 'Delivered', 1, 9, '2026-11-12 06:40:57', '2026-11-12 10:04:42', NULL, NULL, NULL, NULL),
(6, 'BSU-20261112180620-80984203', NULL, NULL, 1, 'A+', 'Packed RBC', '2026-11-10', '2026-12-15', 'Delivered', 1, 9, '2026-11-12 10:06:20', '2026-11-12 10:07:07', NULL, NULL, NULL, NULL),
(7, 'BSU-20261112192613-0686D633', NULL, NULL, 1, 'O+', 'Whole Blood', '2026-11-04', '2026-12-09', 'Available', NULL, NULL, '2026-11-12 11:26:13', '2026-11-12 11:26:13', NULL, NULL, NULL, NULL),
(8, 'PRC-GUI-12112026-001', NULL, NULL, 1, 'A-', 'Whole Blood', '2026-11-02', '2026-12-07', 'Available', NULL, NULL, '2026-11-12 11:41:39', '2026-11-12 11:41:39', NULL, NULL, NULL, NULL),
(9, 'PRC-GUI-12112026-002', NULL, NULL, 1, 'A+', 'Packed RBC', '2026-11-10', '2026-12-15', 'Available', NULL, NULL, '2026-11-12 11:50:19', '2026-11-12 11:50:19', NULL, NULL, NULL, NULL),
(10, 'PRC-GUI-12112026-003', NULL, NULL, 1, 'A+', 'Whole Blood', '2026-05-12', '2026-06-16', 'Expired', NULL, NULL, '2026-11-12 11:54:33', '2026-11-12 12:03:29', NULL, NULL, NULL, NULL),
(25, 'PRC-GUI-11122026-013', 7, 13, 1, 'A+', 'Whole Blood', '2026-11-12', '2026-12-17', 'Available', NULL, NULL, '2026-11-12 14:24:24', '2026-11-12 14:24:24', NULL, NULL, NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `blood_unit_serial_sequences`
--

CREATE TABLE `blood_unit_serial_sequences` (
  `serial_template` varchar(100) NOT NULL,
  `serial_day` date NOT NULL,
  `last_sequence` int(10) UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_unit_serial_sequences`
--

INSERT INTO `blood_unit_serial_sequences` (`serial_template`, `serial_day`, `last_sequence`) VALUES
('PRC-GUI-{DATE}-{SEQ}', '2026-11-12', 13);

-- --------------------------------------------------------

--
-- Table structure for table `blood_unit_serial_settings`
--

CREATE TABLE `blood_unit_serial_settings` (
  `chapter_username` varchar(100) NOT NULL,
  `serial_template` varchar(100) NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_unit_serial_settings`
--

INSERT INTO `blood_unit_serial_settings` (`chapter_username`, `serial_template`, `updated_at`) VALUES
('guimaras', 'PRC-GUI-{DATE}-{SEQ}', '2026-11-12 11:41:26');

-- --------------------------------------------------------

--
-- Table structure for table `blood_unit_status_log`
--

CREATE TABLE `blood_unit_status_log` (
  `id` int(11) NOT NULL,
  `blood_unit_id` int(11) NOT NULL,
  `status` enum('Available','Reserved','Shipped','Delivered','Transfused','Expired','Disposed') NOT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `changed_by` varchar(50) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `blood_unit_status_log`
--

INSERT INTO `blood_unit_status_log` (`id`, `blood_unit_id`, `status`, `notes`, `changed_by`, `created_at`) VALUES
(1, 1, 'Available', 'Collected from donor', 'guimaras', '2026-09-05 20:09:27'),
(2, 2, 'Reserved', 'Allocated to request #REQ-8', 'guimaras', '2026-11-12 06:34:12'),
(3, 5, 'Reserved', 'Allocated to request #REQ-9', 'guimaras', '2026-11-12 10:02:38'),
(4, 6, 'Reserved', 'Allocated to request #REQ-9', 'guimaras', '2026-11-12 10:06:39'),
(9, 25, 'Available', 'Added to inventory after donation approval', 'guimaras', '2026-11-12 14:24:24');

-- --------------------------------------------------------

--
-- Table structure for table `blood_usage`
--

CREATE TABLE `blood_usage` (
  `id` int(11) NOT NULL,
  `hospital_id` int(11) NOT NULL,
  `blood_unit_id` int(11) DEFAULT NULL,
  `blood_request_id` int(11) DEFAULT NULL,
  `patient_surname` varchar(100) DEFAULT NULL,
  `patient_first_name` varchar(100) DEFAULT NULL,
  `patient_middle_name` varchar(100) DEFAULT NULL,
  `patient_age` int(3) DEFAULT NULL,
  `patient_birthdate` date DEFAULT NULL,
  `patient_sex` enum('Male','Female') DEFAULT NULL,
  `ward` varchar(20) DEFAULT NULL,
  `room_no` varchar(20) DEFAULT NULL,
  `attending_physician` varchar(150) DEFAULT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `component` varchar(60) NOT NULL DEFAULT 'Whole Blood',
  `units_used` int(11) NOT NULL DEFAULT 1,
  `date_transfused` timestamp NOT NULL DEFAULT current_timestamp(),
  `administered_by` varchar(100) DEFAULT NULL,
  `remarks` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chapters`
--

CREATE TABLE `chapters` (
  `id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `chapter_name` varchar(100) NOT NULL,
  `email` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `password_reset_required` tinyint(1) NOT NULL DEFAULT 0,
  `contact_number` varchar(20) DEFAULT NULL,
  `location_type` enum('Province','City') DEFAULT NULL,
  `location_name` varchar(100) DEFAULT NULL,
  `region_code` varchar(10) DEFAULT NULL,
  `province_code` varchar(10) DEFAULT NULL,
  `citymun_code` varchar(10) DEFAULT NULL,
  `barangay_code` varchar(10) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `profile_pic` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `chapters`
--

INSERT INTO `chapters` (`id`, `username`, `chapter_name`, `email`, `password`, `password_reset_required`, `contact_number`, `location_type`, `location_name`, `region_code`, `province_code`, `citymun_code`, `barangay_code`, `address`, `profile_pic`, `created_at`) VALUES
(1, 'guimaras', 'Guimaras Chapter', 'guimaras@bloodsync.local', '!RESET_REQUIRED!', 1, NULL, 'Province', 'GUIMARAS', '06', '0679', NULL, NULL, NULL, NULL, '2026-09-22 02:30:42'),
(2, 'iloilo', 'Iloilo Chapter', 'iloilo@bloodsync.local', '!RESET_REQUIRED!', 1, NULL, 'City', 'ILOILO CITY (Capital)', '06', '0630', '063022', NULL, NULL, NULL, '2026-09-22 02:30:42'),
(3, 'bacolod', 'Bacolod City', 'magallaneskilly@gmail.com', '$2y$10$IFEtGkTR6d048ZmuVfikOOJWF7RXEAmr76GTTHv07zm.xym/3Cb4i', 0, '09155365929', 'City', 'BACOLOD CITY', '06', '0645', '064501', NULL, NULL, NULL, '2026-11-09 13:41:39');

-- --------------------------------------------------------

-- --------------------------------------------------------

--
-- Table structure for table `chapter_blood_requests`
--

CREATE TABLE `chapter_blood_requests` (
  `id` int(11) NOT NULL,
  `requesting_chapter_id` int(11) NOT NULL,
  `fulfilling_chapter_id` int(11) DEFAULT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `units` int(11) NOT NULL,
  `urgency` enum('Routine','Emergency') NOT NULL DEFAULT 'Routine',
  `status` enum('Pending','Approved','Rejected','Shipped','Received') NOT NULL DEFAULT 'Pending',
  `notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `chapter_blood_requests`
--

INSERT INTO `chapter_blood_requests` (`id`, `requesting_chapter_id`, `fulfilling_chapter_id`, `blood_type`, `units`, `urgency`, `status`, `notes`, `created_at`, `updated_at`) VALUES
(1, 1, 2, 'A+', 2, 'Emergency', 'Received', NULL, '2026-09-05 12:44:00', '2026-09-22 02:30:43'),
(2, 1, 2, 'AB+', 2, 'Emergency', 'Received', NULL, '2026-09-05 12:46:31', '2026-09-22 02:30:43');

-- --------------------------------------------------------

--
-- Table structure for table `chapter_donor_stock_alerts`
--

CREATE TABLE `chapter_donor_stock_alerts` (
  `id` int(10) UNSIGNED NOT NULL,
  `chapter_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 0,
  `available_units` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `chapter_donor_stock_alerts`
--

INSERT INTO `chapter_donor_stock_alerts` (`id`, `chapter_id`, `blood_type`, `active`, `available_units`, `updated_at`) VALUES
(1, 1, 'A+', 1, 4, '2026-11-14 23:18:26'),
(2, 1, 'A-', 1, 1, '2026-11-14 23:18:26'),
(3, 1, 'B+', 1, 0, '2026-11-14 23:18:26'),
(4, 1, 'B-', 1, 0, '2026-11-14 23:18:26'),
(5, 1, 'AB+', 1, 0, '2026-11-14 23:18:26'),
(6, 1, 'AB-', 1, 0, '2026-11-14 23:18:26'),
(7, 1, 'O+', 1, 1, '2026-11-14 23:18:26'),
(8, 1, 'O-', 1, 1, '2026-11-14 23:18:26');

-- --------------------------------------------------------

--
-- Table structure for table `critical_stock_alerts`
--

CREATE TABLE `critical_stock_alerts` (
  `alert_id` bigint(20) UNSIGNED NOT NULL,
  `hospital_id` int(11) NOT NULL,
  `red_cross_chapter_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `component` varchar(60) NOT NULL,
  `current_stock` int(10) UNSIGNED NOT NULL,
  `buffer_quantity` int(10) UNSIGNED NOT NULL,
  `stock_deficit` int(10) UNSIGNED NOT NULL,
  `alert_status` enum('Active','Acknowledged','Resolved') NOT NULL DEFAULT 'Active',
  `triggered_at` datetime NOT NULL DEFAULT current_timestamp(),
  `acknowledged_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `critical_stock_alerts`
--

INSERT INTO `critical_stock_alerts` (`alert_id`, `hospital_id`, `red_cross_chapter_id`, `blood_type`, `component`, `current_stock`, `buffer_quantity`, `stock_deficit`, `alert_status`, `triggered_at`, `acknowledged_at`, `resolved_at`, `updated_at`) VALUES
(6, 2, 1, 'A+', 'Whole Blood', 0, 5, 5, 'Acknowledged', '2026-11-12 20:53:54', '2026-11-12 20:54:32', NULL, '2026-11-12 12:54:32');

-- --------------------------------------------------------

--
-- Table structure for table `donation_approval_history`
--

CREATE TABLE `donation_approval_history` (
  `id` int(11) NOT NULL,
  `donation_record_id` int(11) NOT NULL,
  `donor_id` int(11) NOT NULL,
  `serial_numbers` text DEFAULT NULL,
  `previous_status` varchar(30) NOT NULL,
  `new_status` varchar(30) NOT NULL,
  `action` varchar(20) NOT NULL,
  `performed_by` varchar(100) NOT NULL,
  `performed_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reason` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `donation_approval_history`
--

INSERT INTO `donation_approval_history` (`id`, `donation_record_id`, `donor_id`, `serial_numbers`, `previous_status`, `new_status`, `action`, `performed_by`, `performed_at`, `reason`) VALUES
(7, 1, 5, 'BU-05-09-2026', 'Pending Approval', 'Rejected', 'Rejected', 'guimaras', '2026-11-12 22:22:50', 'expired'),
(8, 13, 7, 'PRC-GUI-11122026-013', 'Pending Approval', 'Approved', 'Approved', 'guimaras', '2026-11-12 22:24:24', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `donation_records`
--

CREATE TABLE `donation_records` (
  `id` int(11) NOT NULL,
  `donor_id` int(11) NOT NULL,
  `chapter_id` int(11) NOT NULL,
  `donation_date` date NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `units` int(11) NOT NULL DEFAULT 1,
  `blood_unit_serial_number` varchar(100) DEFAULT NULL,
  `interview_sheet_path` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `approval_status` enum('Pending Approval','Approved','Rejected') NOT NULL DEFAULT 'Pending Approval',
  `component` varchar(60) NOT NULL DEFAULT 'Whole Blood',
  `collection_date` date DEFAULT NULL,
  `expiration_date` date DEFAULT NULL,
  `approved_by` varchar(100) DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `donation_records`
--

INSERT INTO `donation_records` (`id`, `donor_id`, `chapter_id`, `donation_date`, `blood_type`, `units`, `blood_unit_serial_number`, `interview_sheet_path`, `created_at`, `approval_status`, `component`, `collection_date`, `expiration_date`, `approved_by`, `approved_at`, `rejection_reason`) VALUES
(1, 5, 1, '2026-09-05', 'AB+', 1, 'BU-05-09-2026', 'uploads/interview_sheets/interview_79ce3969e73ca7c6015c00d89cb52fd1.png', '2026-09-05 12:31:21', 'Rejected', 'Whole Blood', '2026-09-05', NULL, 'guimaras', '2026-11-12 22:22:50', 'expired'),
(2, 6, 1, '2026-09-05', 'O-', 1, 'BU-2026-0505', 'uploads/interview_sheets/interview_aea9f9a0cf04e4daecf996b91aa8c03e.png', '2026-09-05 20:09:27', 'Approved', 'Whole Blood', '2026-09-05', '2027-02-15', 'System migration', '2026-09-06 04:09:27', NULL),
(13, 7, 1, '2026-11-12', 'A+', 1, 'PRC-GUI-11122026-013', NULL, '2026-11-12 14:23:26', 'Approved', 'Whole Blood', '2026-11-12', '2026-12-17', 'guimaras', '2026-11-12 22:24:24', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `donation_record_units`
--

CREATE TABLE `donation_record_units` (
  `id` int(11) NOT NULL,
  `donation_record_id` int(11) NOT NULL,
  `serial_number` varchar(100) NOT NULL,
  `blood_unit_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `donation_record_units`
--

INSERT INTO `donation_record_units` (`id`, `donation_record_id`, `serial_number`, `blood_unit_id`, `created_at`) VALUES
(1, 2, 'BU-2026-0505', 1, '2026-11-12 14:07:44'),
(15, 13, 'PRC-GUI-11122026-013', 25, '2026-11-12 14:23:26');

-- --------------------------------------------------------

--
-- Table structure for table `donation_schedules`
--

CREATE TABLE `donation_schedules` (
  `id` int(10) UNSIGNED NOT NULL,
  `chapter_id` int(11) NOT NULL,
  `created_by` varchar(50) NOT NULL,
  `title` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `venue` varchar(255) NOT NULL,
  `starts_at` datetime NOT NULL,
  `ends_at` datetime NOT NULL,
  `capacity` int(10) UNSIGNED NOT NULL,
  `status` enum('Scheduled','Cancelled','Completed') NOT NULL DEFAULT 'Scheduled',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `donation_schedules`
--

INSERT INTO `donation_schedules` (`id`, `chapter_id`, `created_by`, `title`, `description`, `venue`, `starts_at`, `ends_at`, `capacity`, `status`, `created_at`, `updated_at`) VALUES
(1, 1, 'guimaras', 'Dugong Bombo', NULL, 'ISATU', '2026-11-15 09:30:00', '2026-11-15 17:16:00', 100, 'Scheduled', '2026-11-14 23:16:37', '2026-11-14 23:16:37');

-- --------------------------------------------------------

--
-- Table structure for table `donation_schedule_bookings`
--

CREATE TABLE `donation_schedule_bookings` (
  `id` int(10) UNSIGNED NOT NULL,
  `schedule_id` int(10) UNSIGNED NOT NULL,
  `donor_id` int(11) NOT NULL,
  `status` enum('Booked','Cancelled','Attended') NOT NULL DEFAULT 'Booked',
  `booked_at` datetime NOT NULL DEFAULT current_timestamp(),
  `cancelled_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `donors`
--

CREATE TABLE `donors` (
  `id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `password_reset_required` tinyint(1) NOT NULL DEFAULT 0,
  `full_name` varchar(100) NOT NULL,
  `surname` varchar(100) DEFAULT NULL,
  `first_name` varchar(100) DEFAULT NULL,
  `middle_name` varchar(100) DEFAULT NULL,
  `birthdate` date DEFAULT NULL,
  `age` int(3) DEFAULT NULL,
  `civil_status` enum('Single','Married','Widowed','Separated','Divorced') DEFAULT NULL,
  `sex` enum('Male','Female') DEFAULT NULL,
  `perm_no_street` varchar(150) DEFAULT NULL,
  `perm_brgy` varchar(100) DEFAULT NULL,
  `perm_town` varchar(100) DEFAULT NULL,
  `perm_province` varchar(100) DEFAULT NULL,
  `region_code` varchar(10) DEFAULT NULL,
  `province_code` varchar(10) DEFAULT NULL,
  `citymun_code` varchar(10) DEFAULT NULL,
  `barangay_code` varchar(10) DEFAULT NULL,
  `perm_zip` varchar(10) DEFAULT NULL,
  `office_address` varchar(255) DEFAULT NULL,
  `nationality` varchar(50) DEFAULT NULL,
  `religion` varchar(50) DEFAULT NULL,
  `education` varchar(100) DEFAULT NULL,
  `occupation` enum('Student','Employed','Self-Employed','Unemployed','Retired','Government Employee','Private Employee','Others') DEFAULT NULL,
  `contact_number` varchar(20) DEFAULT NULL,
  `telephone_number` varchar(20) DEFAULT NULL,
  `mobile_number` varchar(20) DEFAULT NULL,
  `email` varchar(150) DEFAULT NULL,
  `id_type` enum('School','Company','PRC','Drivers License','SSS/GSIS/BIR','Others') DEFAULT NULL,
  `id_number` varchar(100) DEFAULT NULL,
  `prc_blood_donor_number` varchar(100) DEFAULT NULL,
  `blood_type` varchar(5) NOT NULL,
  `chapter_id` int(11) NOT NULL,
  `status` varchar(20) DEFAULT 'Eligible',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `profile_pic` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `donors`
--

INSERT INTO `donors` (`id`, `username`, `password`, `full_name`, `surname`, `first_name`, `middle_name`, `birthdate`, `age`, `civil_status`, `sex`, `perm_no_street`, `perm_brgy`, `perm_town`, `perm_province`, `perm_zip`, `office_address`, `nationality`, `religion`, `education`, `occupation`, `contact_number`, `telephone_number`, `mobile_number`, `email`, `id_type`, `id_number`, `prc_blood_donor_number`, `blood_type`, `chapter_id`, `status`, `created_at`, `profile_pic`) VALUES
(5, 'Killy', '$2y$10$.SbaRsKKGj80bnjMeYAdseUafMqARu3j8Xsa4CpFGo1ZJVs.JpwF.', 'Killy Tajonera Magallanes', 'Magallanes', 'Killy', 'Tajonera', '2005-04-30', 21, 'Single', 'Male', 'Miagos', 'M.Chavez', 'San Lorenzo', 'Guimaras', '5047', 'NA', 'filipino', 'catholic', 'Bachelors Degree', 'Student', '09155365929', '0324583', '09155365929', 'magallaneskilly@gmail.com', 'School', '2023-5770-I', '123456', 'AB+', 1, 'Ineligible', '2026-09-05 12:30:05', NULL),
(6, 'liza', '$2y$10$BZeGVOz2NL39OFfVQXyWBOm5rTiIjcMNemC5qAHBiSTHD243Lq9wi', 'jowelyn kjandj Liza', 'Liza', 'jowelyn', 'kjandj', '2004-05-25', 22, 'Single', 'Female', NULL, NULL, NULL, NULL, NULL, NULL, 'filipino', 'catholic', 'High school', 'Employed', '09155365929', '0324583', '09155365929', 'magallaneskilly@gmail.com', 'Company', NULL, '123459', 'O-', 1, 'Ineligible', '2026-09-05 20:08:19', NULL),
(7, 'John Martin', '$2y$10$IjC1AdkFhrhiDNHqPkJcruQIAfddt676Y/KFVTH6wI5OapCTYTIoO', 'Pabriaga, John Martin', 'Pabriaga', 'John Martin', '', '2005-01-01', NULL, 'Single', 'Male', '', 'San Nicolas', 'La Paz', 'Iloilo', '5000', '', 'Filipino', 'Roman Catholic', 'College', 'Student', '09123456789', '', '', '', '', '', 'PRC-20261109-290751', 'A+', 2, 'Eligible', '2026-11-09 14:03:56', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `hospitals`
--

CREATE TABLE `hospitals` (
  `id` int(11) NOT NULL,
  `hospital_name` varchar(150) NOT NULL,
  `username` varchar(50) NOT NULL,
  `email` varchar(150) DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `password_reset_required` tinyint(1) NOT NULL DEFAULT 0,
  `location` varchar(100) DEFAULT 'Guimaras',
  `chapter_id` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `profile_pic` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `hospitals`
--

INSERT INTO `hospitals` (`id`, `hospital_name`, `username`, `email`, `password`, `password_reset_required`, `location`, `chapter_id`, `created_at`, `profile_pic`) VALUES
(1, 'Dr. Catalino Gallego Nava Medical Center', 'Catalino', NULL, '!RESET_REQUIRED!', 1, 'San Miguel, Jordan, Guimaras', 1, '2026-08-18 15:35:52', NULL),
(2, 'Buenavista Emergency Hospital', 'Buenavista', NULL, '!RESET_REQUIRED!', 1, 'Buenavista, Guimaras', 1, '2026-08-18 15:35:52', NULL),
(3, 'Guimaras Specialist Medical Senter', 'Specialist', NULL, '!RESET_REQUIRED!', 1, 'Bugnay, Jordan, Guimaras', 1, '2026-08-18 15:35:52', NULL),
(4, 'Iloilo Mission Hospital', 'Mission', NULL, '!RESET_REQUIRED!', 1, 'Iloilo City', 2, '2026-11-09 13:25:32', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `hospital_buffer_stocks`
--

CREATE TABLE `hospital_buffer_stocks` (
  `id` int(10) UNSIGNED NOT NULL,
  `hospital_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `component` varchar(60) NOT NULL DEFAULT 'Whole Blood',
  `buffer_quantity` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `hospital_buffer_stocks`
--

INSERT INTO `hospital_buffer_stocks` (`id`, `hospital_id`, `blood_type`, `component`, `buffer_quantity`, `created_at`, `updated_at`) VALUES
(11, 2, 'A+', 'Whole Blood', 5, '2026-11-12 12:53:54', '2026-11-12 12:53:54');

-- --------------------------------------------------------

--
-- Table structure for table `hospital_inventory`
--

CREATE TABLE `hospital_inventory` (
  `id` int(11) NOT NULL,
  `hospital_id` int(11) NOT NULL,
  `blood_type` enum('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  `units` int(11) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `hospital_inventory`
--

INSERT INTO `hospital_inventory` (`id`, `hospital_id`, `blood_type`, `units`, `updated_at`) VALUES
(4, 2, 'A+', 0, '2026-09-05 20:19:50'),
(5, 2, 'AB+', 0, '2026-09-05 12:51:05'),
(7, 1, 'A+', 3, '2026-11-12 10:07:07');

-- --------------------------------------------------------

--
-- Table structure for table `hospital_patient_requests`
--

CREATE TABLE `hospital_patient_requests` (
  `id` int(10) UNSIGNED NOT NULL,
  `hospital_id` int(11) NOT NULL,
  `patient_name` varchar(255) NOT NULL,
  `patient_number` varchar(100) NOT NULL DEFAULT '',
  `room_number` varchar(100) NOT NULL DEFAULT '',
  `blood_type` varchar(3) NOT NULL,
  `quantity` int(11) NOT NULL,
  `component` varchar(100) NOT NULL DEFAULT 'Whole Blood',
  `urgency` enum('Routine','Emergency') NOT NULL DEFAULT 'Routine',
  `municipality` varchar(150) NOT NULL,
  `barangay` varchar(150) NOT NULL DEFAULT '',
  `region_code` varchar(10) DEFAULT NULL,
  `province_code` varchar(10) DEFAULT NULL,
  `citymun_code` varchar(10) DEFAULT NULL,
  `barangay_code` varchar(10) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `id` int(11) NOT NULL,
  `recipient_type` enum('chapter','hospital','donor','all') NOT NULL,
  `recipient_id` int(11) DEFAULT NULL,
  `recipient_username` varchar(50) DEFAULT NULL,
  `title` varchar(150) NOT NULL,
  `message` text NOT NULL,
  `type` enum('info','alert','request','success') DEFAULT 'info',
  `is_read` tinyint(1) DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`id`, `recipient_type`, `recipient_id`, `recipient_username`, `title`, `message`, `type`, `is_read`, `created_at`) VALUES
(14, 'chapter', 1, 'guimaras', 'New Blood Request', 'Buenavista Emergency Hospital requested 2 unit(s) of A+ (Whole Blood).', 'request', 1, '2026-09-05 12:35:10'),
(15, 'hospital', 2, 'Buenavista', 'Request Approved', 'Your request for 2 unit(s) of A+ has been approved.', 'success', 1, '2026-09-05 12:36:40'),
(16, 'hospital', 2, 'Buenavista', 'Blood Shipped', '2 unit(s) of A+ have been shipped to your facility.', 'success', 1, '2026-09-05 12:37:41'),
(17, 'chapter', 1, 'guimaras', 'Blood Delivered', 'Buenavista Emergency Hospital confirmed delivery of 2 unit(s) of A+.', 'success', 1, '2026-09-05 12:38:11'),
(18, 'chapter', 1, 'guimaras', 'New Blood Request', 'Buenavista Emergency Hospital requested 2 unit(s) of AB+ (Washed RBC).', 'request', 1, '2026-09-05 12:41:03'),
(19, 'chapter', 2, 'iloilo', 'Inter-Chapter Blood Request', 'guimaras requested 2 unit(s) of A+.', 'request', 0, '2026-09-05 12:44:00'),
(20, 'chapter', 1, 'guimaras', 'Inter-Chapter Request Approved', 'iloilo approved your request for 2 unit(s) of A+.', 'success', 1, '2026-09-05 12:45:12'),
(21, 'chapter', 1, 'guimaras', 'Inter-Chapter Blood Shipped', 'iloilo shipped 2 unit(s) of A+.', 'success', 1, '2026-09-05 12:45:15'),
(22, 'chapter', 2, 'iloilo', 'Inter-Chapter Blood Received', 'guimaras confirmed receipt of 2 unit(s) of A+.', 'success', 0, '2026-09-05 12:45:50'),
(23, 'chapter', 2, 'iloilo', 'Inter-Chapter Blood Request', 'guimaras requested 2 unit(s) of AB+.', 'request', 0, '2026-09-05 12:46:31'),
(24, 'chapter', 1, 'guimaras', 'Inter-Chapter Request Approved', 'iloilo approved your request for 2 unit(s) of AB+.', 'success', 1, '2026-09-05 12:47:10'),
(25, 'chapter', 1, 'guimaras', 'Inter-Chapter Blood Shipped', 'iloilo shipped 2 unit(s) of AB+.', 'success', 1, '2026-09-05 12:47:13'),
(26, 'chapter', 2, 'iloilo', 'Inter-Chapter Blood Received', 'guimaras confirmed receipt of 2 unit(s) of AB+.', 'success', 1, '2026-09-05 12:47:42'),
(27, 'hospital', 2, 'Buenavista', 'Request Approved', 'Your request for 2 unit(s) of AB+ has been approved.', 'success', 1, '2026-09-05 12:47:55'),
(28, 'hospital', 2, 'Buenavista', 'Blood Shipped', '2 unit(s) of AB+ have been shipped to your facility.', 'success', 1, '2026-09-05 12:48:57'),
(29, 'chapter', 1, 'guimaras', 'Blood Delivered', 'Buenavista Emergency Hospital confirmed delivery of 2 unit(s) of AB+.', 'success', 1, '2026-09-05 12:49:14'),
(30, 'chapter', 1, 'guimaras', 'New Blood Request', 'Buenavista Emergency Hospital requested 1 unit(s) of A+ (Whole Blood).', 'request', 1, '2026-09-05 13:01:00'),
(31, 'hospital', 2, 'Buenavista', 'Request Approved', 'Your request for 1 unit(s) of A+ has been approved.', 'success', 1, '2026-09-05 13:01:55'),
(32, 'hospital', 2, 'Buenavista', 'Blood Shipped', '1 unit(s) of A+ have been shipped to your facility.', 'success', 1, '2026-09-05 13:01:57'),
(33, 'chapter', 1, 'guimaras', 'Blood Delivered', 'Buenavista Emergency Hospital confirmed delivery of 1 unit(s) of A+.', 'success', 1, '2026-09-05 20:19:39'),
(34, 'chapter', NULL, 'guimaras', 'New Blood Request', 'Dr. Catalino Gallego Nava Medical Center requested 1 unit(s) of A+.', 'request', 1, '2026-11-12 06:20:56'),
(35, 'hospital', NULL, 'Catalino', 'Request Approved', '1 unit(s) of your 1 requested A+ unit(s) were approved. 0 unit(s) remain pending.', 'success', 1, '2026-11-12 06:34:12'),
(36, 'hospital', NULL, 'Catalino', 'Blood Shipped', '1 approved unit(s) of A+ have been shipped to your facility.', 'success', 1, '2026-11-12 06:34:15'),
(37, 'chapter', NULL, 'guimaras', 'Blood Delivered', 'Dr. Catalino Gallego Nava Medical Center confirmed delivery of 1 unit(s) of A+.', 'success', 1, '2026-11-12 06:34:40'),
(38, 'chapter', NULL, 'guimaras', 'New Blood Request', 'Dr. Catalino Gallego Nava Medical Center requested 2 unit(s) of A+.', 'request', 1, '2026-11-12 06:41:41'),
(39, 'hospital', NULL, 'Catalino', 'Request Partially Approved', '1 unit(s) of your 2 requested A+ unit(s) were approved. 1 unit(s) remain pending.', 'success', 1, '2026-11-12 10:02:38'),
(40, 'hospital', NULL, 'Catalino', 'Blood Shipped', '1 approved unit(s) of A+ have been shipped to your facility.', 'success', 1, '2026-11-12 10:04:17'),
(41, 'chapter', NULL, 'guimaras', 'Blood Delivered', 'Dr. Catalino Gallego Nava Medical Center confirmed delivery of 1 unit(s) of A+. 1 requested unit(s) remain pending.', 'success', 1, '2026-11-12 10:04:42'),
(42, 'hospital', NULL, 'Catalino', 'Request Approved', '1 unit(s) of your 2 requested A+ unit(s) were approved. 0 unit(s) remain pending.', 'success', 1, '2026-11-12 10:06:39'),
(43, 'hospital', NULL, 'Catalino', 'Blood Shipped', '1 approved unit(s) of A+ have been shipped to your facility.', 'success', 1, '2026-11-12 10:06:42'),
(44, 'chapter', NULL, 'guimaras', 'Blood Delivered', 'Dr. Catalino Gallego Nava Medical Center confirmed delivery of 1 unit(s) of A+.', 'success', 1, '2026-11-12 10:07:07'),
(45, 'chapter', NULL, 'guimaras', 'New Blood Request', 'Dr. Catalino Gallego Nava Medical Center requested 5 unit(s) of O+.', 'request', 1, '2026-11-12 11:25:20'),
(51, 'chapter', NULL, 'guimaras', 'Critical Stock Alert', 'CRITICAL STOCK ALERT\nHospital: Buenavista Emergency Hospital\nBlood Type: A+\nBlood Component: Whole Blood\nCurrent Available Stock: 0 unit(s)\nRequired Buffer Stock: 5 unit(s)\nStock Deficit: 5 unit(s)\nDate and Time Generated: 11/12/2026 08:53 PM\nSeverity: Critical\nStatus: Active — Below Buffer Stock\n\nPlease coordinate with the hospital regarding possible blood replenishment.', 'alert', 1, '2026-11-12 12:53:54'),
(52, 'chapter', NULL, 'guimaras', 'Donated Blood Rejected', 'Killy Tajonera Magallanes\'s donation #DON-1 was rejected. Reason: expired', 'alert', 1, '2026-11-12 14:22:50'),
(53, 'donor', NULL, 'Killy', 'Blood Donation Drive Scheduled', 'Dugong Bombo is scheduled for Nov 15, 2026 9:30 AM at ISATU. Sign in to book a slot.', 'info', 0, '2026-11-14 15:16:37'),
(54, 'donor', NULL, 'liza', 'Blood Donation Drive Scheduled', 'Dugong Bombo is scheduled for Nov 15, 2026 9:30 AM at ISATU. Sign in to book a slot.', 'info', 0, '2026-11-14 15:16:37'),
(55, 'donor', NULL, 'Killy', 'Urgent Blood Appeal', 'Urgent appeal: your chapter has 0 available unit(s) of type AB+, below its 10-unit low-stock level. Please check your donor dashboard for upcoming donation drives.', 'alert', 1, '2026-11-14 15:16:56'),
(56, 'donor', NULL, 'liza', 'Urgent Blood Appeal', 'Urgent appeal: your chapter has 1 available unit(s) of type O-, below its 10-unit low-stock level. Please check your donor dashboard for upcoming donation drives.', 'alert', 0, '2026-11-14 15:16:56');

-- --------------------------------------------------------

--
-- Table structure for table `prc_admins`
--

CREATE TABLE `prc_admins` (
  `id` int(11) NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `password_reset_required` tinyint(1) NOT NULL DEFAULT 0,
  `email` varchar(150) NOT NULL,
  `profile_pic` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `prc_admins` (`id`, `username`, `password`, `email`, `profile_pic`, `created_at`) VALUES
(1, 'prc_admin', '$2y$10$wrESa1PiHKb8Rqk5MYZbT.VkMlroP0NS6Tx.3MBEBj6.pJl8xlvaO', 'prc_admin@bloodsync.local', NULL, '2026-11-28 16:18:43');

-- --------------------------------------------------------

--
-- Table structure for table `password_resets`
--

CREATE TABLE `password_resets` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `account_type` enum('donor','hospital','chapter','prc_admin') DEFAULT NULL,
  `account_id` int(11) DEFAULT NULL,
  `token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `ip_address` varchar(45) NOT NULL,
  `expires_at` datetime DEFAULT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `password_resets`
--

INSERT INTO `password_resets` (`id`, `account_type`, `account_id`, `token_hash`, `ip_address`, `expires_at`, `used_at`, `created_at`) VALUES
(1, NULL, NULL, NULL, '::1', NULL, NULL, '2026-11-14 22:25:43'),
(2, 'donor', 5, NULL, '::1', '2026-11-14 23:07:34', '2026-11-14 22:37:34', '2026-11-14 22:37:34');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `blood_inventory`
--
ALTER TABLE `blood_inventory`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_blood_inventory_chapter` (`chapter_id`);

--
-- Indexes for table `blood_requests`
--
ALTER TABLE `blood_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `hospital_id` (`hospital_id`),
  ADD KEY `fk_blood_requests_chapter` (`chapter_id`);

--
-- Indexes for table `blood_request_approval_history`
--
ALTER TABLE `blood_request_approval_history`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_blood_request_approval_history_request` (`request_id`);

--
-- Indexes for table `blood_request_units`
--
ALTER TABLE `blood_request_units`
  ADD PRIMARY KEY (`id`),
  ADD KEY `request_id` (`request_id`),
  ADD KEY `fk_bru_unit` (`blood_unit_id`);

--
-- Indexes for table `blood_units`
--
ALTER TABLE `blood_units`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_serial_number` (`serial_number`),
  ADD KEY `donor_id` (`donor_id`),
  ADD KEY `donation_record_id` (`donation_record_id`),
  ADD KEY `hospital_id` (`hospital_id`),
  ADD KEY `fk_blood_units_chapter` (`chapter_id`);

--
-- Indexes for table `blood_unit_serial_sequences`
--
ALTER TABLE `blood_unit_serial_sequences`
  ADD PRIMARY KEY (`serial_template`,`serial_day`);

--
-- Indexes for table `blood_unit_serial_settings`
--
ALTER TABLE `blood_unit_serial_settings`
  ADD PRIMARY KEY (`chapter_username`);

--
-- Indexes for table `blood_unit_status_log`
--
ALTER TABLE `blood_unit_status_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `blood_unit_id` (`blood_unit_id`);

--
-- Indexes for table `blood_usage`
--
ALTER TABLE `blood_usage`
  ADD PRIMARY KEY (`id`),
  ADD KEY `hospital_id` (`hospital_id`),
  ADD KEY `blood_unit_id` (`blood_unit_id`),
  ADD KEY `blood_request_id` (`blood_request_id`);

--
-- Indexes for table `chapters`
--
ALTER TABLE `chapters`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `email` (`email`);

--
-- Indexes for table `chapter_blood_requests`
--
ALTER TABLE `chapter_blood_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `fk_cbr_requesting_chapter` (`requesting_chapter_id`),
  ADD KEY `fk_cbr_fulfilling_chapter` (`fulfilling_chapter_id`);

--
-- Indexes for table `chapter_donor_stock_alerts`
--
ALTER TABLE `chapter_donor_stock_alerts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_chapter_donor_stock_alert` (`chapter_id`,`blood_type`);

--
-- Indexes for table `critical_stock_alerts`
--
ALTER TABLE `critical_stock_alerts`
  ADD PRIMARY KEY (`alert_id`),
  ADD KEY `idx_critical_stock_alert_chapter` (`red_cross_chapter_id`,`alert_status`,`triggered_at`),
  ADD KEY `idx_critical_stock_alert_hospital` (`hospital_id`,`blood_type`,`component`,`alert_status`);

--
-- Indexes for table `donation_approval_history`
--
ALTER TABLE `donation_approval_history`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_donation_approval_action` (`donation_record_id`,`action`),
  ADD KEY `idx_donation_approval_history_record` (`donation_record_id`);

--
-- Indexes for table `donation_records`
--
ALTER TABLE `donation_records`
  ADD PRIMARY KEY (`id`),
  ADD KEY `donor_id` (`donor_id`),
  ADD KEY `fk_donation_records_chapter` (`chapter_id`);

--
-- Indexes for table `donation_record_units`
--
ALTER TABLE `donation_record_units`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_donation_record_units_serial` (`serial_number`),
  ADD UNIQUE KEY `uq_donation_record_units_blood_unit` (`blood_unit_id`),
  ADD KEY `idx_donation_record_units_record` (`donation_record_id`);

--
-- Indexes for table `donation_schedules`
--
ALTER TABLE `donation_schedules`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_donation_schedules_chapter_start` (`chapter_id`,`status`,`starts_at`);

--
-- Indexes for table `donation_schedule_bookings`
--
ALTER TABLE `donation_schedule_bookings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_donation_schedule_donor` (`schedule_id`,`donor_id`),
  ADD KEY `idx_donation_schedule_bookings_donor` (`donor_id`,`status`);

--
-- Indexes for table `donors`
--
ALTER TABLE `donors`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD UNIQUE KEY `uniq_prc_blood_donor_number` (`prc_blood_donor_number`),
  ADD KEY `fk_donors_chapter` (`chapter_id`);

--
-- Indexes for table `hospitals`
--
ALTER TABLE `hospitals`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD KEY `fk_hospitals_chapter` (`chapter_id`);

--
-- Indexes for table `hospital_buffer_stocks`
--
ALTER TABLE `hospital_buffer_stocks`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uniq_hospital_buffer_stock` (`hospital_id`,`blood_type`,`component`),
  ADD KEY `idx_hospital_buffer_stock_hospital` (`hospital_id`);

--
-- Indexes for table `hospital_inventory`
--
ALTER TABLE `hospital_inventory`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `hosp_type` (`hospital_id`,`blood_type`);

--
-- Indexes for table `hospital_patient_requests`
--
ALTER TABLE `hospital_patient_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_hospital_patient_requests_hospital` (`hospital_id`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `prc_admins`
--
ALTER TABLE `prc_admins`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_prc_admin_username` (`username`),
  ADD UNIQUE KEY `uq_prc_admin_email` (`email`);

--
-- Indexes for table `password_resets`
--
ALTER TABLE `password_resets`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `uq_password_resets_token_hash` (`token_hash`),
  ADD KEY `idx_password_resets_ip_created` (`ip_address`,`created_at`),
  ADD KEY `idx_password_resets_account_created` (`account_type`,`account_id`,`created_at`),
  ADD KEY `idx_password_resets_expiry` (`expires_at`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `blood_inventory`
--
ALTER TABLE `blood_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `blood_requests`
--
ALTER TABLE `blood_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=11;

--
-- AUTO_INCREMENT for table `blood_request_approval_history`
--
ALTER TABLE `blood_request_approval_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `blood_request_units`
--
ALTER TABLE `blood_request_units`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `blood_units`
--
ALTER TABLE `blood_units`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=26;

--
-- AUTO_INCREMENT for table `blood_unit_status_log`
--
ALTER TABLE `blood_unit_status_log`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `blood_usage`
--
ALTER TABLE `blood_usage`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `chapters`
--
ALTER TABLE `chapters`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `chapter_blood_requests`
--
ALTER TABLE `chapter_blood_requests`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `chapter_donor_stock_alerts`
--
ALTER TABLE `chapter_donor_stock_alerts`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=33;

--
-- AUTO_INCREMENT for table `critical_stock_alerts`
--
ALTER TABLE `critical_stock_alerts`
  MODIFY `alert_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `donation_approval_history`
--
ALTER TABLE `donation_approval_history`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `donation_records`
--
ALTER TABLE `donation_records`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `donation_record_units`
--
ALTER TABLE `donation_record_units`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `donation_schedules`
--
ALTER TABLE `donation_schedules`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `donation_schedule_bookings`
--
ALTER TABLE `donation_schedule_bookings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `donors`
--
ALTER TABLE `donors`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `hospitals`
--
ALTER TABLE `hospitals`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `hospital_buffer_stocks`
--
ALTER TABLE `hospital_buffer_stocks`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `hospital_inventory`
--
ALTER TABLE `hospital_inventory`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `hospital_patient_requests`
--
ALTER TABLE `hospital_patient_requests`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=57;

--
-- AUTO_INCREMENT for table `prc_admins`
--
ALTER TABLE `prc_admins`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `password_resets`
--
ALTER TABLE `password_resets`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `blood_inventory`
--
ALTER TABLE `blood_inventory`
  ADD CONSTRAINT `fk_blood_inventory_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`);

--
-- Constraints for table `blood_requests`
--
ALTER TABLE `blood_requests`
  ADD CONSTRAINT `blood_requests_ibfk_1` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_blood_requests_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`);

--
-- Constraints for table `blood_request_approval_history`
--
ALTER TABLE `blood_request_approval_history`
  ADD CONSTRAINT `fk_blood_request_approval_history_request` FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `blood_request_units`
--
ALTER TABLE `blood_request_units`
  ADD CONSTRAINT `fk_blood_request_units_request` FOREIGN KEY (`request_id`) REFERENCES `blood_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_bru_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `blood_units`
--
ALTER TABLE `blood_units`
  ADD CONSTRAINT `fk_blood_units_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`),
  ADD CONSTRAINT `fk_blood_units_donation` FOREIGN KEY (`donation_record_id`) REFERENCES `donation_records` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_blood_units_donor` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_blood_units_hospital` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `blood_unit_status_log`
--
ALTER TABLE `blood_unit_status_log`
  ADD CONSTRAINT `fk_bu_status_log_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `blood_usage`
--
ALTER TABLE `blood_usage`
  ADD CONSTRAINT `fk_blood_usage_hospital` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_blood_usage_request` FOREIGN KEY (`blood_request_id`) REFERENCES `blood_requests` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_blood_usage_unit` FOREIGN KEY (`blood_unit_id`) REFERENCES `blood_units` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `chapter_blood_requests`
--
ALTER TABLE `chapter_blood_requests`
  ADD CONSTRAINT `fk_cbr_fulfilling_chapter` FOREIGN KEY (`fulfilling_chapter_id`) REFERENCES `chapters` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_cbr_requesting_chapter` FOREIGN KEY (`requesting_chapter_id`) REFERENCES `chapters` (`id`);

--
-- Constraints for table `donation_records`
--
ALTER TABLE `donation_records`
  ADD CONSTRAINT `donation_records_ibfk_1` FOREIGN KEY (`donor_id`) REFERENCES `donors` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `fk_donation_records_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`);

--
-- Constraints for table `donation_schedule_bookings`
--
ALTER TABLE `donation_schedule_bookings`
  ADD CONSTRAINT `fk_donation_schedule_booking_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `donation_schedules` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `donors`
--
ALTER TABLE `donors`
  ADD CONSTRAINT `fk_donors_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`);

--
-- Constraints for table `hospitals`
--
ALTER TABLE `hospitals`
  ADD CONSTRAINT `fk_hospitals_chapter` FOREIGN KEY (`chapter_id`) REFERENCES `chapters` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `hospital_inventory`
--
ALTER TABLE `hospital_inventory`
  ADD CONSTRAINT `hospital_inventory_ibfk_1` FOREIGN KEY (`hospital_id`) REFERENCES `hospitals` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
