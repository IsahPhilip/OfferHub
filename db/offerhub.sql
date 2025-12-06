-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 29, 2025 at 04:03 PM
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
-- Database: `offerhub`
--

-- --------------------------------------------------------

--
-- Table structure for table `addresses`
--

CREATE TABLE `addresses` (
  `addressId` int(11) NOT NULL,
  `userId` int(11) DEFAULT NULL,
  `addressLine1` varchar(255) NOT NULL,
  `addressLine2` varchar(255) DEFAULT NULL,
  `city` varchar(100) NOT NULL,
  `state` varchar(100) NOT NULL,
  `zipCode` varchar(20) NOT NULL,
  `country` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin`
--

CREATE TABLE `admin` (
  `adminId` int(11) NOT NULL,
  `adminName` varchar(50) NOT NULL,
  `email` varchar(100) NOT NULL,
  `password` varchar(255) NOT NULL,
  `phoneNumber` varchar(15) DEFAULT NULL,
  `status` enum('Active','On standby','Offline','Away','Deactivated') NOT NULL DEFAULT 'Active',
  `role` enum('superadmin','admin','editor','viewer','customer_support','marketing_manager','sales_manager','developer','finance_manager','content_creator') NOT NULL DEFAULT 'viewer',
  `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`permissions`)),
  `inviteToken` varchar(255) DEFAULT NULL,
  `inviteExpires` datetime DEFAULT NULL,
  `adminImage` varchar(255) DEFAULT '/assets/icons/default-admin.png',
  `lastActive` timestamp NULL DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `admin`
--

INSERT INTO `admin` (`adminId`, `adminName`, `email`, `password`, `phoneNumber`, `status`, `role`, `permissions`, `inviteToken`, `inviteExpires`, `adminImage`, `lastActive`, `createdAt`) VALUES
(1, 'Super Admin', 'superadmin@offerhub.com', '$2y$10$XAxbPGCcXJJA1AUUKoSK8evo2c.9fwWKfFnvtIiA5u0xtvqNC9mYu', '08010000000', 'Active', 'superadmin', NULL, NULL, NULL, '/assets/icons/default-admin.png', '2025-09-04 23:29:53', '2025-08-22 10:09:13'),
(2, 'Alice Johnson', 'alice@offerhub.com', '$2y$10$frfS3Yl2g6hfgazu9vBIJeV21VE5HTMhLeIQcmPNLKwaThunillo.', '08020000000', 'Active', 'admin', NULL, NULL, NULL, '/assets/icons/default-admin.png', NULL, '2025-08-22 10:09:13'),
(3, 'Bob Smith', 'bob@offerhub.com', '$2y$10$1.lYneQiIYf1HP/1dN7IGeWi0RQRLK2ifzj8XijzYSFYvcDjdjup.', '08030000000', 'Active', 'editor', NULL, NULL, NULL, '/assets/icons/default-admin.png', NULL, '2025-08-22 10:09:13'),
(4, 'Charlie Green', 'charlie@offerhub.com', '$2y$10$ARoM7xycJTxujJj5SDYku.5o2rWQXNiypMu2LUvsWJtnFo/pX2aNO', '08040000000', 'Active', 'viewer', NULL, NULL, NULL, '/assets/icons/default-admin.png', NULL, '2025-08-22 10:09:13'),
(5, 'Diana Prince', 'diana@offerhub.com', '$2y$10$naC2s0kH1UpF1IbyIbTCpeYGaxHU14Mo8nR6VPXKS4DaShS59cRLy', '08050000000', 'Active', 'customer_support', NULL, NULL, NULL, '/assets/icons/default-admin.png', NULL, '2025-08-22 10:09:13');

--
-- Triggers `admin`
--
DELIMITER $$
CREATE TRIGGER `before_admin_insert` BEFORE INSERT ON `admin` FOR EACH ROW BEGIN
    DECLARE superadminCount INT;
    SELECT COUNT(*) INTO superadminCount
    FROM admin
    WHERE role = 'superadmin' AND NEW.role != 'superadmin';
    IF superadminCount = 0 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Only a superadmin can add or register other admins.';
    END IF;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `admin_billing`
--

CREATE TABLE `admin_billing` (
  `billingId` int(11) NOT NULL,
  `adminId` int(11) NOT NULL,
  `plan` enum('Free','Pro','Enterprise') DEFAULT 'Free',
  `paymentMethod` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`paymentMethod`)),
  `billingHistory` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`billingHistory`)),
  `nextBillingDate` date DEFAULT NULL,
  `updatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_notifications`
--

CREATE TABLE `admin_notifications` (
  `id` int(11) NOT NULL,
  `adminId` int(11) NOT NULL,
  `type` varchar(50) NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `is_read` tinyint(1) DEFAULT 0,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_sessions`
--

CREATE TABLE `admin_sessions` (
  `sessionId` int(11) NOT NULL,
  `adminId` int(11) NOT NULL,
  `sessionToken` varchar(255) NOT NULL,
  `device` varchar(100) DEFAULT NULL,
  `location` varchar(100) DEFAULT NULL,
  `ipAddress` varchar(45) NOT NULL,
  `expires` datetime NOT NULL,
  `lastActivity` timestamp NOT NULL DEFAULT current_timestamp(),
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `admin_sessions`
--

INSERT INTO `admin_sessions` (`sessionId`, `adminId`, `sessionToken`, `device`, `location`, `ipAddress`, `expires`, `lastActivity`, `createdAt`) VALUES
(1, 1, 'f73b881fea59e50d8c6bfda3d8704aeeb1d83b90e60e31959f3e3eea7ab98ae3', 'Chrome on Windows', 'Localhost', '::1', '2025-08-23 13:30:53', '2025-08-22 12:49:03', '2025-08-22 12:30:53'),
(2, 1, '65fce575ccf1ab86755e7853d9f03797d23e921daeac161f4ea766dd5ae936de', 'Chrome on Windows', 'Localhost', '::1', '2025-08-23 21:40:32', '2025-08-22 20:41:18', '2025-08-22 20:40:32'),
(3, 1, '81e56cd4115c08983fa0ff41ac953e445a9625bc2fd874acc466ee84573c18d7', 'Chrome on Windows', 'Localhost', '::1', '2025-08-23 22:11:31', '2025-08-22 21:12:09', '2025-08-22 21:11:31'),
(4, 1, '0391c45b373d00564ade56d3317f9316b5c634af3b8b2f431fd1caa931e949f2', 'Chrome on Windows', 'Localhost', '::1', '2025-08-23 23:04:40', '2025-08-22 22:23:51', '2025-08-22 22:04:40'),
(5, 1, 'aa1b07871a392991972b1e655fe3e9fb05bdd8db9f015df4608007296fa6df65', 'Chrome on Windows', 'Localhost', '::1', '2025-08-23 23:45:19', '2025-08-22 22:45:20', '2025-08-22 22:45:19'),
(6, 1, '2977536f835a90d0166eec04b10f0f1e8a9f12f0759ba1d65bee158842c42e17', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 07:44:33', '2025-08-23 07:00:41', '2025-08-23 06:44:33'),
(7, 1, 'cc9ae9e7055de0b13a8db030d0063ce190c5f4a65ec1020444a5146316e8f0d9', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 08:24:12', '2025-08-23 07:24:19', '2025-08-23 07:24:12'),
(8, 1, 'e9c1779939cdaf0ae538000603745e9971b04ab195aaa4515bd4c887c3210031', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 09:25:42', '2025-08-23 08:25:44', '2025-08-23 08:25:42'),
(9, 1, 'e6ed4aa54bafb3c8c3b1459c95b0d32e405d3a0a148bcbf9d3bce03631c4955f', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 10:12:24', '2025-08-23 09:18:24', '2025-08-23 09:12:24'),
(10, 1, '9fef8aa8faff172178ae4df30e4790dc7dfca1c83f9d711a1a4676ea6e87c4a8', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 10:46:04', '2025-08-23 10:11:51', '2025-08-23 09:46:04'),
(12, 1, '96577b067ab7dbcd85a65919972f2f46052c25b074fbc93b8fa43802789633fb', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 11:25:03', '2025-08-23 10:42:51', '2025-08-23 10:25:03'),
(13, 1, '86dda220d599a66694f356a344ab151a93e43dd5f95f9b48af6445f53f619800', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 12:20:08', '2025-08-23 11:42:17', '2025-08-23 11:20:08'),
(14, 1, '9167a1d99dbd3bfc57ab9ed132a8800d733a98616c1433e08fdc5636fe6c9f7c', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 12:55:31', '2025-08-23 11:56:59', '2025-08-23 11:55:31'),
(15, 1, 'f5dd3c3a562c0d03cc167e33169640728c84fbcc7bbb45405839f57437d7e111', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 21:35:09', '2025-08-23 20:40:42', '2025-08-23 20:35:09'),
(16, 1, '48ed4f16d74351e87a4c679cf5f8c69d655502e07a8c5bf0be444cec61182143', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 22:13:39', '2025-08-23 21:13:41', '2025-08-23 21:13:39'),
(17, 1, '815adf1228cb77fd9cb7e0ee2a49f51e7171522f8650dc9fac93c1726fdef816', 'Chrome on Windows', 'Localhost', '::1', '2025-08-24 22:47:09', '2025-08-23 21:49:43', '2025-08-23 21:47:09'),
(18, 1, 'c95f4e8e85941ab5b42af47b7efcc66b73b045f2e95987f34af619361b52f0dd', 'Chrome on Windows', 'Localhost', '::1', '2025-08-25 09:04:57', '2025-08-24 08:26:11', '2025-08-24 08:04:57'),
(19, 1, '0c237adeb421854c0bcb2dce5913e6c8ce5e13bae01970d118abece0bb3bb5f4', 'Chrome on Windows', 'Localhost', '::1', '2025-08-25 09:43:39', '2025-08-24 08:47:52', '2025-08-24 08:43:39'),
(20, 1, '1e1207dbcdfe84632edcdec44fba23f814d1ab75fcabfd8d670a46f3f7dc25e3', 'Chrome on Windows', 'Localhost', '::1', '2025-08-25 14:05:16', '2025-08-24 13:10:28', '2025-08-24 13:05:16'),
(21, 1, 'd07242c6df2159a00f6f3c9a455d5bea8a306f5a41e2fedff80da2996c55a7e9', 'Chrome on Windows', 'Localhost', '::1', '2025-08-25 15:39:08', '2025-08-24 15:08:13', '2025-08-24 14:39:08'),
(22, 1, '95d29fe91cbe4df3e2b9e151b1638ab9906238116d7695ce00f01088373aa8db', 'Chrome on Windows', 'Localhost', '::1', '2025-08-25 16:10:38', '2025-08-24 15:40:36', '2025-08-24 15:10:38'),
(23, 1, '777d1bc3717841f5285c874695c70652221d4da45debcf9485c241d0763d8249', 'Chrome on Windows', 'Localhost', '::1', '2025-08-25 16:40:43', '2025-08-24 16:07:33', '2025-08-24 15:40:43'),
(24, 1, '14f3d1fb2269ef56b717983018cc817a677a2f888a5e107c179e92c97197a19d', 'Chrome on Windows', 'Localhost', '::1', '2025-08-26 16:01:01', '2025-08-25 15:22:41', '2025-08-25 15:01:01'),
(25, 1, 'a006620ec1dd38691a1955060da35ad213dc52d2bd5f219fbfba14f6ae7f0299', 'Chrome on Windows', 'Localhost', '::1', '2025-08-26 20:20:52', '2025-08-25 19:44:47', '2025-08-25 19:20:52'),
(26, 1, '61e0ca353b133b4fc6373187f8fe5df59a123829a74bc9584ab26a33d31e2004', 'Chrome on Windows', 'Localhost', '::1', '2025-08-26 20:55:59', '2025-08-25 20:24:16', '2025-08-25 19:55:59'),
(27, 1, 'b4af00968d3b451963e9000c0be15bab98a99a079f26c87339f1cdad66458ee7', 'Chrome on Windows', 'Localhost', '::1', '2025-08-26 21:31:14', '2025-08-25 21:00:43', '2025-08-25 20:31:14'),
(28, 1, 'f1e9b6b355cd83a91c10ad6f9698db93f6185122c27734208d087f95bf919a2c', 'Chrome on Windows', 'Localhost', '::1', '2025-08-26 22:01:23', '2025-08-25 21:08:06', '2025-08-25 21:01:23'),
(29, 1, '5e1020e3aae7c47227d482845ebee3672b711eca9f2dcfbc3e472b4ce810612a', 'Chrome on Windows', 'Localhost', '::1', '2025-08-29 21:16:20', '2025-08-28 20:17:16', '2025-08-28 20:16:20'),
(30, 1, 'afae94b92514424ea3d1b3ce56d2d0ad07987196aa72c7abb98a8ea1adc285a3', 'Chrome on Windows', 'Localhost', '::1', '2025-09-01 16:59:37', '2025-08-31 17:55:50', '2025-08-31 15:59:37'),
(31, 1, '60f22d31cdc1491f228d2fdbfe472a795b09a74aa61df683cbf30aa2d656bbae', 'Chrome on Windows', 'Localhost', '::1', '2025-09-01 20:19:59', '2025-08-31 19:44:30', '2025-08-31 19:19:59'),
(32, 1, '7f4f8f758a7afe55350f31b4046776b629c06d489a70793e0c57b6e0410b65d3', 'Chrome on Windows', 'Localhost', '::1', '2025-09-05 09:12:05', '2025-09-04 08:26:17', '2025-09-04 08:12:05'),
(33, 1, '8dd81853aefd710af3844df9e4eeb346341af1afbc030548eeffa85ad75bf906', 'Chrome on Windows', 'Localhost', '::1', '2025-09-05 23:18:20', '2025-09-04 22:47:28', '2025-09-04 22:18:20'),
(34, 1, 'f89c59f27ccd68a66a9d020fc834e815b0a6c1094d8de06b014bf2a712859f4b', 'Chrome on Windows', 'Localhost', '::1', '2025-09-05 23:56:21', '2025-09-04 23:26:25', '2025-09-04 22:56:21'),
(35, 1, 'e3545a134296f6c5674a1d4553d69ece8bfc7faf610da85edb53bbea385efd68', 'Chrome on Windows', 'Localhost', '::1', '2025-09-06 00:27:20', '2025-09-04 23:29:53', '2025-09-04 23:27:20');

-- --------------------------------------------------------

--
-- Table structure for table `admin_settings`
--

CREATE TABLE `admin_settings` (
  `settingId` int(11) NOT NULL,
  `adminId` int(11) NOT NULL,
  `theme` enum('Light','Dark') DEFAULT 'Light',
  `language` varchar(10) DEFAULT 'en',
  `currency` varchar(10) DEFAULT 'USD',
  `email_notifications` tinyint(1) DEFAULT 1,
  `in_app_notifications` tinyint(1) DEFAULT 1,
  `notification_frequency` enum('Instant','Daily','Weekly') DEFAULT 'Instant',
  `muted_categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`muted_categories`)),
  `social_media` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`social_media`)),
  `updatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `twoFactorEnabled` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `admin_settings`
--

INSERT INTO `admin_settings` (`settingId`, `adminId`, `theme`, `language`, `currency`, `email_notifications`, `in_app_notifications`, `notification_frequency`, `muted_categories`, `social_media`, `updatedAt`, `twoFactorEnabled`) VALUES
(1, 1, 'Dark', 'en', 'USD', 1, 1, 'Instant', '[]', '{}', '2025-08-22 11:53:49', 0),
(2, 2, 'Light', 'en', 'USD', 1, 1, 'Daily', '[]', '{}', '2025-08-22 09:35:51', 0),
(3, 3, 'Dark', 'fr', 'EUR', 1, 0, 'Weekly', '[]', '{}', '2025-08-22 09:35:51', 0),
(4, 4, 'Light', 'en', 'USD', 1, 1, 'Instant', '[]', '{}', '2025-08-22 09:35:51', 0),
(5, 5, 'Dark', 'en', 'USD', 1, 1, 'Daily', '[]', '{}', '2025-08-22 09:35:51', 1),
(6, 1, 'Light', 'en', 'USD', 1, 0, 'Instant', NULL, NULL, '2025-08-31 19:28:06', 0),
(7, 1, 'Light', 'en', 'USD', 1, 0, 'Instant', NULL, NULL, '2025-08-31 19:29:08', 0);

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `logId` int(11) NOT NULL,
  `adminId` int(11) DEFAULT NULL,
  `action` varchar(50) NOT NULL,
  `resource` varchar(255) DEFAULT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `audit_logs`
--

INSERT INTO `audit_logs` (`logId`, `adminId`, `action`, `resource`, `ip`, `createdAt`) VALUES
(1, 1, 'login', 'admin_login', '::1', '2025-08-22 12:30:56'),
(2, 1, 'login', 'admin_login', '::1', '2025-08-22 20:41:00'),
(3, 1, 'login', 'admin_login', '::1', '2025-08-22 21:11:36'),
(4, 1, 'login', 'admin_login', '::1', '2025-08-22 22:04:43'),
(5, 1, 'login', 'admin_login', '::1', '2025-08-22 22:45:19'),
(6, 1, 'login', 'admin_login', '::1', '2025-08-23 06:44:33'),
(7, 1, 'login', 'admin_login', '::1', '2025-08-23 07:24:19'),
(8, 1, 'login', 'admin_login', '::1', '2025-08-23 08:25:44'),
(9, 1, 'login', 'admin_login', '::1', '2025-08-23 09:12:25'),
(10, 1, 'login', 'admin_login', '::1', '2025-08-23 09:46:07'),
(11, 1, 'login', 'admin_login', '::1', '2025-08-23 10:16:59'),
(12, 1, 'login', 'admin_login', '::1', '2025-08-23 10:25:04'),
(13, 1, 'login', 'admin_login', '::1', '2025-08-23 11:20:10'),
(14, 1, 'login', 'admin_login', '::1', '2025-08-23 11:55:35'),
(15, 1, 'login', 'admin_login', '::1', '2025-08-23 20:35:09'),
(16, 1, 'login', 'admin_login', '::1', '2025-08-23 21:13:39'),
(17, 1, 'login', 'admin_login', '::1', '2025-08-23 21:47:09'),
(18, 1, 'login', 'admin_login', '::1', '2025-08-24 08:04:57'),
(19, 1, 'login', 'admin_login', '::1', '2025-08-24 08:43:39'),
(20, 1, 'login', 'admin_login', '::1', '2025-08-24 13:05:16'),
(21, 1, 'login', 'admin_login', '::1', '2025-08-24 14:39:09'),
(22, 1, 'login', 'admin_login', '::1', '2025-08-24 15:10:38'),
(23, 1, 'login', 'admin_login', '::1', '2025-08-24 15:40:44'),
(24, 1, 'login', 'admin_login', '::1', '2025-08-25 15:01:02'),
(25, 1, 'login', 'admin_login', '::1', '2025-08-25 19:21:03'),
(26, 1, 'login', 'admin_login', '::1', '2025-08-25 19:56:02'),
(27, 1, 'login', 'admin_login', '::1', '2025-08-25 20:31:15'),
(28, 1, 'login', 'admin_login', '::1', '2025-08-25 21:01:26'),
(29, 1, 'login', 'admin_login', '::1', '2025-08-28 20:16:21'),
(30, 1, 'login', 'admin_login', '::1', '2025-08-31 15:59:43'),
(31, 1, 'login', 'admin_login', '::1', '2025-08-31 19:20:02'),
(32, 1, 'login', 'admin_login', '::1', '2025-09-04 08:12:06'),
(33, 1, 'login', 'admin_login', '::1', '2025-09-04 22:18:21'),
(34, 1, 'login', 'admin_login', '::1', '2025-09-04 22:56:22'),
(35, 1, 'login', 'admin_login', '::1', '2025-09-04 23:27:26');

-- --------------------------------------------------------

--
-- Table structure for table `billing_addresses`
--

CREATE TABLE `billing_addresses` (
  `addressId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `billingAddressLine1` varchar(255) NOT NULL,
  `billingAddressLine2` varchar(255) DEFAULT NULL,
  `billingCity` varchar(100) NOT NULL,
  `billingZip` varchar(20) NOT NULL,
  `billingCountry` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `billing_addresses`
--

INSERT INTO `billing_addresses` (`addressId`, `userId`, `billingAddressLine1`, `billingAddressLine2`, `billingCity`, `billingZip`, `billingCountry`) VALUES
(1, 1, 'Bwari Area Council,Abuja.', '', 'Abuja', '901101', 'Nigeria');

-- --------------------------------------------------------

--
-- Table structure for table `bookmarks`
--

CREATE TABLE `bookmarks` (
  `userId` int(11) NOT NULL,
  `productId` int(11) NOT NULL,
  `bookmarked_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `bookmarks`
--

INSERT INTO `bookmarks` (`userId`, `productId`, `bookmarked_at`) VALUES
(1, 3, '2025-08-26 20:02:09'),
(1, 36, '2025-08-26 18:24:49'),
(1, 43, '2025-08-29 00:07:21');

-- --------------------------------------------------------

--
-- Table structure for table `brands`
--

CREATE TABLE `brands` (
  `brandId` int(11) NOT NULL,
  `name` varchar(100) DEFAULT NULL,
  `logoURL` varchar(255) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `email` varchar(50) DEFAULT NULL,
  `phone` int(11) DEFAULT NULL,
  `address` varchar(50) DEFAULT NULL,
  `facebookURL` varchar(255) DEFAULT NULL,
  `twitterURL` varchar(255) DEFAULT NULL,
  `instagramURL` varchar(255) DEFAULT NULL,
  `websiteURL` varchar(50) DEFAULT NULL,
  `promotionBannerURL` varchar(255) DEFAULT NULL,
  `promotionText` text DEFAULT NULL,
  `promotionEndDate` datetime DEFAULT NULL,
  `returnPolicy` varchar(250) DEFAULT NULL,
  `shippingPolicy` varchar(250) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `brands`
--

INSERT INTO `brands` (`brandId`, `name`, `logoURL`, `description`, `email`, `phone`, `address`, `facebookURL`, `twitterURL`, `instagramURL`, `websiteURL`, `promotionBannerURL`, `promotionText`, `promotionEndDate`, `returnPolicy`, `shippingPolicy`) VALUES
(1, 'Adidas', 'public/assets/images/brands/adidas.png', 'Popular sportswear brand offering shoes, clothing, and accessories.', NULL, NULL, NULL, '', '', '', NULL, 'public/assets/images/categories/profile cover.jpeg', 'Buy One Get One Free', '2025-04-22 09:50:00', NULL, NULL),
(2, 'Apple', 'public/assets/images/brands/apples.png', 'Premium brand for smartphones, laptops, and smart devices.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(3, 'Asus', 'public/assets/images/brands/asus.png', 'Leading brand for laptops, gaming PCs, and components.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(4, 'Bata', 'public/assets/images/brands/bata.png', 'Global footwear brand offering stylish and durable shoes.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(5, 'Binatone', 'public/assets/images/brands/binatone.png', 'Leading brand for home appliances and electronics.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(6, 'Canon', 'public/assets/images/brands/canon.png', 'Renowned brand for cameras, printers, and imaging solutions.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(7, 'Chanel', 'public/assets/images/brands/chanel.png', 'Luxury fashion and fragrance brand known for elegance and sophistication.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(8, 'Coca-Cola', 'public/assets/images/brands/coca-cola.png', 'Iconic beverage brand known for its refreshing drinks.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(9, 'Dell', 'public/assets/images/brands/dell.png', 'Top-tier brand for laptops, desktops, and IT solutions.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(10, 'Givenchy', 'public/assets/images/brands/givenchy.png', 'High-end fashion and fragrance brand offering timeless designs.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(11, 'Google', 'public/assets/images/brands/google.png', 'Innovative brand offering software, hardware, and cloud solutions.', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(12, 'HP', 'public/assets/images/brands/hp.png', 'Global leader in personal computing and printing solutions.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(13, 'Huawei', 'public/assets/images/brands/huawei.png', 'Innovative brand for smartphones, networking, and telecom equipment.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(14, 'Itel', 'public/assets/images/brands/itel.jpeg', 'Affordable and reliable mobile phone brand.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(15, 'Jameson Black Barrel', 'public/assets/images/brands/jameson black barrel.png', 'Premium whiskey brand with rich and smooth flavors.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(16, 'Jameson Irish Whiskey', 'public/assets/images/brands/jameson irish whiskey.png', 'World-famous Irish whiskey known for its smooth taste.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(17, 'JBL', 'public/assets/images/brands/jbl.png', 'High-quality audio brand specializing in speakers and headphones.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(18, 'Jordan', 'public/assets/images/brands/jordan.png', 'Iconic sportswear brand inspired by Michael Jordan.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(19, 'Lacoste', 'public/assets/images/brands/lacoste.png', 'Premium brand known for its iconic polo shirts and casual wear.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(20, 'Lenovo', 'public/assets/images/brands/lenovo.png', 'Global leader in laptops, desktops, and smart devices.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(21, 'Lontor', 'public/assets/images/brands/lontor.jpeg', 'Trusted brand for energy-efficient lighting and appliances.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(22, 'MTN', 'public/assets/images/brands/mtn.png', 'Leading telecommunications brand in Africa and the Middle East.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(23, 'Nexus', 'public/assets/images/brands/nexus.png', 'Reliable brand for home appliances and electronics.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(24, 'Nike', 'public/assets/images/brands/nike.png', 'World-famous sportswear brand offering innovative products.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(25, 'Nintendo', 'public/assets/images/brands/nintendo.png', 'Legendary gaming brand known for consoles and games.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(26, 'Nivea', 'public/assets/images/brands/nivea.png', 'Trusted skincare brand offering a wide range of products.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(27, 'LG', 'public/assets/images/brands/lg.png', 'Trusted brand for home appliances and electronics.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(28, 'Panasonic', 'public/assets/images/brands/panasonic.png', 'Global leader in electronics, home appliances, and industrial solutions.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(29, 'Pepsi', 'public/assets/images/brands/pepsi.png', 'Global beverage brand offering a variety of soft drinks.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(30, 'Playstation', 'public/assets/images/brands/ps.png', 'Sony’s iconic gaming brand known for its powerful consoles and exclusive games.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(31, 'Prada', 'public/assets/images/brands/prada.png', 'Luxury fashion brand offering high-end clothing, accessories, and fragrances.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(32, 'Philips', 'public/assets/images/brands/philips.png', 'Trusted brand for electronics, lighting, and healthcare solutions.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(33, 'Puma', 'public/assets/images/brands/puma.png', 'Global sportswear brand known for its stylish and durable products.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(34, 'Razer', 'public/assets/images/brands/razer.png', 'Premium brand for gaming peripherals and laptops.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(35, 'Realme', 'public/assets/images/brands/realme.png', 'Fast-growing smartphone brand offering innovative devices.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(36, 'Respawn', 'public/assets/images/brands/respawn.png', 'Gaming furniture brand specializing in ergonomic chairs.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(37, 'Rolex', 'public/assets/images/brands/rolex.png', 'World-renowned luxury watch brand known for precision and craftsmanship.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(38, 'Xbox', 'public/assets/images/brands/xbox.png', 'Microsoft’s gaming brand known for consoles and games.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(39, 'Xiaomi', 'public/assets/images/brands/xiaomi.png', 'Innovative brand for smartphones, IoT, and smart devices.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(40, 'Samsung', 'public/assets/images/brands/samsung.png', 'Global leader in electronics, smartphones, and appliances.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(41, 'Sony', 'public/assets/images/brands/sony.png', 'Renowned brand for electronics, gaming, and entertainment.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(42, 'Strega', 'public/assets/images/brands/strega.jpg', 'Premium Italian liqueur brand known for its herbal flavors.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(43, 'Vivo', 'public/assets/images/brands/vivo.png', 'Innovative smartphone brand offering cutting-edge technology and design.', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(44, 'Eageat', 'public/assets/images/brands/eageat.png', 'Known that their impressive game products', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL),
(45, 'HiSense', 'public/assets/images/brands/hisense.svg', 'Known that their impressive electronic products', NULL, NULL, NULL, '', '', '', NULL, '', '', '0000-00-00 00:00:00', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `brand_reviews`
--

CREATE TABLE `brand_reviews` (
  `reviewId` int(11) NOT NULL,
  `brandId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `rating` int(11) NOT NULL CHECK (`rating` between 1 and 5),
  `comment` text DEFAULT NULL,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `brand_reviews`
--

INSERT INTO `brand_reviews` (`reviewId`, `brandId`, `userId`, `rating`, `comment`, `createdAt`) VALUES
(1, 26, 1, 5, 'I love your product, keep it up', '2025-04-17 01:13:23');

-- --------------------------------------------------------

--
-- Table structure for table `campaigns`
--

CREATE TABLE `campaigns` (
  `campaignId` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` varchar(255) NOT NULL,
  `imageURL` varchar(255) NOT NULL,
  `link` varchar(255) NOT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `endDate` datetime DEFAULT NULL,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `campaigns`
--

INSERT INTO `campaigns` (`campaignId`, `title`, `description`, `imageURL`, `link`, `status`, `endDate`, `createdAt`) VALUES
(1, 'Big Savings on Washing Machines', 'Limited time offer, shop now!', 'public/assets/images/campaigns/7664.png', 'public/pages/shop.php?category=Electronics', 'active', NULL, '2025-04-12 20:35:43'),
(2, 'Flash Sale', 'Up to 50% off on Shirts!', 'public/assets/images/campaigns/blue-shirt.png', 'public/pages/shop.php?filter=flash_sale', 'active', NULL, '2025-04-12 20:35:43'),
(3, 'Upgrade Your Home With Our Latest Appliances!', 'Shop now and Enjoy Modern Convenience!', 'public/assets/images/campaigns/home-appliances.png', 'public/pages/shop.php?category=Electronics', 'active', NULL, '2025-04-12 20:35:43'),
(4, 'Feel the Power of Pure Sound', 'Immerse yourself in superior audio with JBL Headphones.', 'public/assets/images/campaigns/headphone.png', 'public/pages/shop.php?category=Electronics', 'active', NULL, '2025-04-12 20:35:43'),
(5, 'Elevate Your Style With Exclusive Deals', 'Stay ahead of the trends with exclusive fashion deals.', 'public/assets/images/campaigns/hero-woman.png', 'public/pages/shop.php?category=Fashion', 'active', '2025-08-31 00:00:00', '2025-04-12 22:19:51'),
(6, 'Unbeatable Prices on Electronics', 'Discover the latest gadgets at unbeatable prices.', 'public/assets/images/campaigns/Black LED tv.png', 'public/pages/shop.php?category=Electronics', 'active', '2025-08-31 00:00:00', '2025-04-12 22:22:29'),
(7, 'Winter Wonderland Sale', 'Cozy up with hot deals! Up to 50% off on winter essentials. Limited time only!', 'public/assets/images/campaigns/christmas-tree.png', 'public/pages/shop.php?filter=winter_sale', 'active', '2025-08-31 00:00:00', '2025-04-12 22:23:44');

-- --------------------------------------------------------

--
-- Table structure for table `cart`
--

CREATE TABLE `cart` (
  `cartId` int(11) NOT NULL,
  `userId` int(11) DEFAULT NULL,
  `productId` int(11) DEFAULT NULL,
  `quantity` int(11) DEFAULT 1,
  `size` varchar(10) DEFAULT NULL,
  `color` varchar(50) DEFAULT NULL,
  `updatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `cart`
--

INSERT INTO `cart` (`cartId`, `userId`, `productId`, `quantity`, `size`, `color`, `updatedAt`, `createdAt`) VALUES
(41, 1, 6, 1, NULL, NULL, '2025-08-29 21:30:12', '2025-08-29 21:27:09'),
(42, 1, 7, 1, NULL, NULL, '2025-08-29 21:30:07', '2025-08-29 21:27:11'),
(43, 1, 44, 1, NULL, NULL, '2025-08-30 17:29:45', '2025-08-29 21:27:22'),
(44, 1, 53, 1, 'L', 'blue', '2025-09-20 07:46:14', '2025-09-20 07:46:14');

-- --------------------------------------------------------

--
-- Table structure for table `categories`
--

CREATE TABLE `categories` (
  `categoryId` int(11) NOT NULL,
  `parentId` int(11) DEFAULT NULL,
  `categoryName` varchar(50) NOT NULL,
  `description` text DEFAULT NULL,
  `categoryImg` varchar(255) DEFAULT NULL,
  `deletedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `categories`
--

INSERT INTO `categories` (`categoryId`, `parentId`, `categoryName`, `description`, `categoryImg`, `deletedAt`) VALUES
(1, NULL, 'Fashion', 'Clothing and accessories for men, women, and kids', 'public/assets/images/categories/fashion.png', NULL),
(2, NULL, 'Food', 'Gourmet food items, snacks, and beverages', 'public/assets/images/categories/food.png', NULL),
(3, NULL, 'Electronics', 'Latest gadgets, smartphones, TVs, and more', 'public/assets/images/categories/electronics.png', NULL),
(4, NULL, 'Garden', 'Gardening tools, plants, and outdoor decor', 'public/assets/images/categories/garden.png', NULL),
(5, NULL, 'Books', 'Fiction, non-fiction, textbooks, and more', 'public/assets/images/categories/books.png', NULL),
(6, NULL, 'Beauty', 'Makeup, skincare, and personal care products', 'public/assets/images/categories/beauty.png', NULL),
(7, NULL, 'Kids', 'Toys, clothing, and accessories for children', 'public/assets/images/categories/kids.png', NULL),
(8, NULL, 'Sports', 'Sporting goods, equipment, and apparel', 'public/assets/images/categories/sports.png', NULL),
(9, NULL, 'Automotive', 'Car accessories, tools, and parts', 'public/assets/images/categories/category_1745028669_6803063dc451b.png', NULL),
(10, NULL, 'Home & Kitchen', 'Furniture, appliances, and decor for your home', 'public/assets/images/categories/home&kitchen.png', NULL),
(11, NULL, 'Health & Wellness', 'Fitness, supplements, and personal care', 'public/assets/images/categories/health.png', NULL),
(12, NULL, 'Pet Supplies', 'Food, toys, and accessories for pets', 'public/assets/images/categories/pet supplies.png', NULL),
(13, NULL, 'Office Supplies', 'Stationery, furniture, and electronics for offices', 'public/assets/images/categories/office supplies.png', NULL),
(14, NULL, 'Travel & Luggage', 'Luggage, backpacks, and travel accessories', 'public/assets/images/categories/travel&luggage.png', NULL),
(16, NULL, 'Jewelry & Watches', 'Jewelry, watches, and related accessories', 'public/assets/images/categories/jewelry&watches.png', NULL),
(17, NULL, 'Music & Instruments', 'Musical instruments and audio equipment', 'public/assets/images/categories/music&instruments.png', NULL),
(18, NULL, 'Baby Products', 'Clothing, gear, and nursery items for babies', 'public/assets/images/categories/baby.png', NULL),
(19, NULL, 'Tools & Hardware', 'Power tools, hand tools, and building materials', 'public/assets/images/categories/tools&hardware.png', NULL),
(20, 1, 'Men', 'Clothing and accessories for men', 'public/assets/images/categories/men.png', NULL),
(21, 1, 'Women', 'Clothing and accessories for women', 'public/assets/images/categories/women.png', NULL),
(22, 2, 'Snacks', 'Chips, cookies, and other snacks', 'public/assets/images/categories/snacks.png', NULL),
(23, 2, 'Beverages', 'Soft drinks, juices, and more', 'public/assets/images/categories/beverages.png', NULL),
(24, 3, 'Smartphones', 'Latest smartphones and accessories', 'public/assets/images/categories/smartphones.png', NULL),
(25, 3, 'TVs', 'Televisions and home entertainment systems', 'public/assets/images/categories/category_1745189450_68057a4a7f33a.png', NULL),
(26, 4, 'Gardening Tools', 'Tools for gardening and landscaping', 'public/assets/images/categories/category_1745188789_680577b547002.png', NULL),
(27, 4, 'Plants', 'Indoor and outdoor plants', 'public/assets/images/categories/category_1745187333_680572050e97f.png', NULL),
(28, 5, 'Fiction', 'Novels and fictional books', 'public/assets/images/categories/category_1745186999_680570b7bb64f.png', NULL),
(29, 5, 'Non-Fiction', 'Biographies, self-help, and more', 'public/assets/images/categories/category_1745188477_6805767dee1c2.png', NULL),
(30, 6, 'Makeup', 'Cosmetics and beauty products', 'public/assets/images/categories/category_1745186908_6805705c95cf9.png', NULL),
(31, 6, 'Skincare', 'Products for skincare routines', 'public/assets/images/categories/category_1745186936_6805707883497.png', NULL),
(32, 7, 'Toys', 'Toys for children of all ages', NULL, NULL),
(33, 7, 'Clothing', 'Clothing for kids', NULL, NULL),
(34, 8, 'Outdoor Sports', 'Equipment for outdoor sports', NULL, NULL),
(35, 8, 'Indoor Sports', 'Equipment for indoor sports', NULL, NULL),
(36, 9, 'Car Accessories', 'Accessories for cars', 'public/assets/images/categories/category_1745189232_68057970f3adf.png', NULL),
(37, 9, 'Car Tools', 'Tools for car maintenance', 'public/assets/images/categories/category_1745186785_68056fe10e1ec.png', NULL),
(38, 10, 'Home', 'Appliances for your home', 'public/assets/images/categories/category_1745189114_680578fa92497.png', NULL),
(39, 10, 'Kitchen Appliances', 'Appliances for your kitchen', 'public/assets/images/categories/category_1745188072_680574e8980cc.png', NULL),
(41, 10, 'Bedding', 'Bedding items for your bedroom', NULL, NULL),
(42, 11, 'Fitness Equipment', 'Equipment for fitness and exercise', 'public/assets/images/categories/category_1745188657_6805773194e1d.png', NULL),
(43, 11, 'Supplements', 'Health and dietary supplements', 'public/assets/images/categories/category_1745188871_680578076a209.png', NULL),
(44, 11, 'Personal Care', 'Products for personal care', 'public/assets/images/categories/category_1745189025_680578a142813.png', NULL),
(45, 11, 'Medical Supplies', 'Essential medical supplies', 'public/assets/images/categories/category_1745188624_68057710dc509.png', NULL),
(46, 12, 'Pet Food', 'Food for pets', NULL, NULL),
(47, 12, 'Pet Toys', 'Toys for pets', NULL, NULL),
(48, 12, 'Pet Grooming', 'Grooming products for pets', NULL, NULL),
(49, 12, 'Pet Accessories', 'Accessories for pets', NULL, NULL),
(50, 13, 'Stationery', 'Office stationery items', NULL, NULL),
(51, 13, 'Office Furniture', 'Furniture for offices', NULL, NULL),
(52, 13, 'Office electronics', 'Office electronics', NULL, NULL),
(53, 13, 'Storage Solutions', 'Storage solutions for offices', NULL, NULL),
(54, 14, 'Luggage', 'Travel luggage and bags', NULL, NULL),
(55, 14, 'Travel Accessories', 'Accessories for travel', NULL, NULL),
(56, 14, 'Backpacks', 'Backpacks for travel and daily use', NULL, NULL),
(57, 14, 'Outdoor Gear', 'Gear for outdoor adventures', NULL, NULL),
(59, 150, 'Games', 'Video games', 'public/assets/images/categories/category_1745188434_68057652aa47f.png', NULL),
(60, 150, 'Game Accessories', 'Gaming accessories', NULL, NULL),
(61, 150, 'Gaming PCs', 'PCs for gaming', 'public/assets/images/categories/category_1745187273_680571c97a0bd.png', NULL),
(62, 16, 'Jewelry', 'Jewelry items', NULL, NULL),
(63, 16, 'Watches', 'Watches for men and women', NULL, NULL),
(64, 16, 'Accessories', 'Accessories for jewelry and watches', NULL, NULL),
(65, 17, 'Musical Instruments', 'Instruments for music', NULL, NULL),
(66, 17, 'Accessories', 'Accessories for musical instruments', NULL, NULL),
(67, 17, 'Audio Equipment', 'Audio equipment for music', NULL, NULL),
(68, 18, 'Baby Clothing', 'Clothing for babies', 'public/assets/images/categories/category_1745186813_68056ffdbfccc.png', NULL),
(69, 18, 'Baby Gear', 'Gear for babies', 'public/assets/images/categories/category_1745186839_68057017cb2a4.png', NULL),
(70, 18, 'Feeding', 'Feeding products for babies', 'public/assets/images/categories/category_1745186867_6805703363eea.png', NULL),
(71, 18, 'Nursery', 'Nursery items for babies', NULL, NULL),
(72, 19, 'Power Tools', 'Power tools for construction and repair', NULL, NULL),
(73, 19, 'Hand Tools', 'Hand tools for various tasks', NULL, NULL),
(74, 19, 'Safety Equipment', 'Safety equipment for work', NULL, NULL),
(75, 19, 'Building Materials', 'Materials for construction', NULL, NULL),
(76, 20, 'Suits', 'Formal suits for men', NULL, NULL),
(77, 20, 'Casual Wear', 'Casual clothing for men', NULL, NULL),
(78, 21, 'Dresses', 'Dresses for women', NULL, NULL),
(79, 21, 'Jewelry', 'Jewelry and accessories for women', NULL, NULL),
(80, 22, 'Chocolates', 'Chocolate snacks and treats', NULL, NULL),
(81, 22, 'Chips', 'Potato chips and similar snacks', 'public/assets/images/categories/category_1745187422_6805725e90700.png', NULL),
(82, 23, 'Juices', 'Fruit juices and smoothies', NULL, NULL),
(83, 23, 'Soft Drinks', 'Carbonated beverages', NULL, NULL),
(84, 24, 'Android Phones', 'Smartphones running Android OS', 'public/assets/images/categories/category_1745187739_6805739b710fc.png', NULL),
(85, 24, 'iPhones', 'Apple iPhones and accessories', 'public/assets/images/categories/category_1745187607_68057317460e8.png', NULL),
(86, 25, 'LED TVs', 'LED televisions', 'public/assets/images/categories/category_1745187836_680573fc841ff.png', NULL),
(87, 25, 'Smart TVs', 'Smart televisions with internet connectivity', 'public/assets/images/categories/category_1745188514_680576a239a75.png', NULL),
(88, 26, 'Shovels', 'Shovels for gardening', NULL, NULL),
(89, 26, 'Pruners', 'Pruning tools for plants', NULL, NULL),
(90, 27, 'Indoor Plants', 'Plants for indoor spaces', NULL, NULL),
(91, 27, 'Outdoor Plants', 'Plants for gardens and outdoor spaces', NULL, NULL),
(92, 28, 'Mystery', 'Mystery and thriller novels', NULL, NULL),
(93, 28, 'Romance', 'Romantic novels', NULL, NULL),
(94, 29, 'Biographies', 'Biographies of famous personalities', NULL, NULL),
(95, 29, 'Self-Help', 'Books for personal development', NULL, NULL),
(96, 30, 'Lipsticks', 'Lipsticks in various shades', NULL, NULL),
(97, 30, 'Foundations', 'Makeup foundations', NULL, NULL),
(98, 31, 'Moisturizers', 'Skincare moisturizers', 'public/assets/images/categories/category_1745186966_680570961a328.png', NULL),
(99, 31, 'Sunscreens', 'Skincare sunscreens', NULL, NULL),
(100, 32, 'Action Figures', 'Action figures for kids', NULL, NULL),
(101, 32, 'Board Games', 'Board games for kids', NULL, NULL),
(102, 33, 'Winter Wear', 'Winter clothing for kids', NULL, NULL),
(103, 33, 'Summer Wear', 'Summer clothing for kids', NULL, NULL),
(104, 34, 'Football', 'Football equipment', NULL, NULL),
(105, 34, 'Basketball', 'Basketball equipment', NULL, NULL),
(106, 35, 'Table Tennis', 'Table tennis equipment', NULL, NULL),
(107, 35, 'Badminton', 'Badminton equipment', NULL, NULL),
(108, 36, 'Seat Covers', 'Car seat covers', NULL, NULL),
(109, 36, 'Floor Mats', 'Car floor mats', NULL, NULL),
(110, 37, 'Wrenches', 'Wrenches for car repairs', NULL, NULL),
(111, 37, 'Jacks', 'Car jacks for lifting vehicles', NULL, NULL),
(112, 38, 'Air conditions', 'Ventilating Air conditions for your living room', NULL, NULL),
(113, 38, 'Fans', 'Fans for your home', NULL, NULL),
(114, 38, 'Fridges', 'Fridge for preservation', NULL, NULL),
(115, 39, 'Blenders', 'Blenders for your kitchen', NULL, NULL),
(116, 39, 'Microwaves', 'Microwave ovens', NULL, NULL),
(117, 39, 'Coffee Makers', 'Coffee makers for your kitchen', NULL, NULL),
(118, 10, 'Wall Art', 'Art for your walls', NULL, NULL),
(119, 10, 'Rugs', 'Rugs for your home', NULL, NULL),
(120, 10, 'Curtains', 'Curtains for your windows', 'public/assets/images/categories/category_1745189161_680579291e158.png', NULL),
(121, 41, 'Bedsheets', 'Bedsheets for your bedroom', NULL, NULL),
(122, 41, 'Pillows', 'Comfortable pillows', NULL, NULL),
(123, 41, 'Comforters', 'Warm comforters for your bed', NULL, NULL),
(124, 42, 'Treadmills', 'Treadmills for exercise', NULL, NULL),
(125, 42, 'Dumbbells', 'Dumbbells for strength training', NULL, NULL),
(126, 42, 'Yoga Mats', 'Yoga mats for workouts', NULL, NULL),
(127, 43, 'Vitamins', 'Vitamins for health', NULL, NULL),
(128, 43, 'Protein Powders', 'Protein powders for fitness', NULL, NULL),
(129, 43, 'Herbal Supplements', 'Herbal supplements for wellness', NULL, NULL),
(130, 44, 'Hair Care', 'Products for hair care', NULL, NULL),
(131, 44, 'Oral Care', 'Products for oral hygiene', NULL, NULL),
(132, 44, 'Body Care', 'Products for body care', NULL, NULL),
(133, 45, 'First Aid Kits', 'First aid kits for emergencies', NULL, NULL),
(134, 45, 'Thermometers', 'Thermometers for health monitoring', NULL, NULL),
(135, 45, 'Blood Pressure Monitors', 'Devices to monitor blood pressure', NULL, NULL),
(136, 38, 'Furniture', 'Furnitures for your living room', NULL, NULL),
(137, 38, 'Irons', 'Pressing irons for your clothes', NULL, NULL),
(138, 38, 'Washing Machine', 'Automatic washer for your clothes', NULL, NULL),
(139, 136, 'Sofas', 'Comfortable sofas for your living room', NULL, NULL),
(140, 136, 'Dining Tables', 'Dining tables for your home', NULL, NULL),
(141, 136, 'Chairs', 'Chairs for various purposes', NULL, NULL),
(142, 138, 'Bedding', 'Bedding items for your bedroom', 'public/assets/images/categories/category_1745187907_68057443dacd7.png', NULL),
(143, 38, 'Home Decor', 'Decorative items for your home', NULL, NULL),
(145, 39, 'Cooker', 'Cooker for heating your pots', NULL, NULL),
(146, 39, 'Toaster', 'Toasters for your kitchen', NULL, NULL),
(147, 3, 'Clippers', 'Products for hair care', 'public/assets/images/categories/category_1745187038_680570de62f1c.png', NULL),
(148, 3, 'Computing', 'All things computers and personal devices', 'public/assets/images/categories/category_1745187105_68057121e6a84.png', NULL),
(149, 3, 'Gadgets', 'Products for body care', NULL, NULL),
(150, 3, 'Gaming', 'First aid kits for emergencies', 'public/assets/images/categories/category_1745187199_6805717f8fdf9.png', NULL),
(151, 148, 'Computing chairs', 'Chairs for computer setups', NULL, NULL),
(152, 148, 'Desktop', 'Computer desktop', NULL, NULL),
(153, 148, 'Laptops', 'Laptops personal space and portable needs', NULL, NULL),
(154, 148, 'Mouse', 'Mouse for computers', NULL, NULL),
(155, 148, 'Printer', 'Printers for computers', NULL, NULL),
(156, 149, 'Airpods', 'Airpods for buetooth devices', NULL, NULL),
(157, 149, 'MiFi', 'MiFi routers for internet connectivity', NULL, NULL),
(158, 149, 'Usb', 'USB storage device', NULL, NULL),
(159, 150, 'Gaming chairs', 'Chairs for gaming setups', 'public/assets/images/categories/category_1745187240_680571a8ec9d4.png', NULL),
(160, 150, 'Consoles', 'Game consoles', NULL, NULL),
(161, 150, 'Gaming headphones', 'A gaming headphone', NULL, NULL),
(162, 150, 'Nintendo', 'Nintendo switch game device', 'public/assets/images/categories/category_1745186408_68056e682faff.png', NULL),
(163, 150, 'PS2', 'Sony Playstation game 2', 'public/assets/images/categories/category_1745187305_680571e99b808.png', NULL),
(164, 150, 'PS3', 'Sony Playstation game 3', 'public/assets/images/categories/category_1745187396_68057244698c8.png', NULL),
(165, 150, 'PS4', 'Sony Playstation game 4', 'public/assets/images/categories/category_1745187443_68057273f0d54.png', NULL),
(166, 150, 'PS5', 'Sony Playstation game 5', 'public/assets/images/categories/category_1745187472_680572906182e.png', NULL),
(167, 24, 'Tablets', 'Tablet devices', 'public/assets/images/categories/category_1745187371_6805722b5725f.png', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `conversion_funnel`
--

CREATE TABLE `conversion_funnel` (
  `funnelId` int(11) NOT NULL,
  `userId` int(11) DEFAULT NULL,
  `stage` enum('product_views','add_to_cart','proceed_to_checkout','completed_purchases','abandoned_carts','user_register','user_login','view_order_confirmation') NOT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `conversion_funnel`
--

INSERT INTO `conversion_funnel` (`funnelId`, `userId`, `stage`, `createdAt`) VALUES
(9, 1, 'product_views', '2025-05-01 08:00:00'),
(10, 1, 'add_to_cart', '2025-05-01 08:05:00'),
(11, 2, 'product_views', '2025-05-01 09:00:00'),
(12, 2, 'abandoned_carts', '2025-05-01 09:10:00'),
(13, 1, 'user_login', '2025-08-24 06:27:32'),
(14, 1, 'view_order_confirmation', '2025-08-24 06:30:20'),
(15, 1, 'user_login', '2025-08-24 14:11:09'),
(16, 1, 'user_login', '2025-08-24 14:29:33'),
(17, 1, 'user_login', '2025-08-24 16:22:58'),
(18, 1, 'user_login', '2025-08-26 13:25:38'),
(19, 1, 'product_views', '2025-08-26 13:57:54'),
(20, 1, 'add_to_cart', '2025-08-26 17:38:27'),
(21, 1, 'add_to_cart', '2025-08-26 17:38:47'),
(22, 1, 'product_views', '2025-08-26 18:01:15'),
(23, 1, 'add_to_cart', '2025-08-26 18:09:59'),
(24, 1, 'add_to_cart', '2025-08-26 18:10:17'),
(25, 1, 'add_to_cart', '2025-08-26 18:19:07'),
(26, 1, 'product_views', '2025-08-26 19:50:48'),
(27, 1, 'product_views', '2025-08-26 20:51:05'),
(28, 1, 'product_views', '2025-08-26 20:53:51'),
(29, 1, 'product_views', '2025-08-26 20:54:05'),
(30, 1, 'product_views', '2025-08-26 20:54:23'),
(31, 1, 'product_views', '2025-08-26 20:54:35'),
(32, 1, 'product_views', '2025-08-26 20:56:20'),
(33, 1, 'product_views', '2025-08-26 20:56:38'),
(34, 1, 'product_views', '2025-08-26 21:00:19'),
(35, 1, 'product_views', '2025-08-26 21:01:53'),
(36, 1, 'product_views', '2025-08-26 21:05:50'),
(37, 1, 'add_to_cart', '2025-08-26 21:07:00'),
(38, 1, 'product_views', '2025-08-26 21:09:57'),
(39, 1, 'add_to_cart', '2025-08-26 21:10:38'),
(40, 1, 'product_views', '2025-08-26 21:17:04'),
(41, 1, 'product_views', '2025-08-26 21:18:25'),
(42, 1, 'product_views', '2025-08-26 21:37:12'),
(43, 1, 'product_views', '2025-08-26 21:38:13'),
(44, 1, 'proceed_to_checkout', '2025-08-26 21:48:02'),
(45, 1, 'proceed_to_checkout', '2025-08-26 21:49:33'),
(46, 1, 'proceed_to_checkout', '2025-08-26 21:50:34'),
(47, 1, 'proceed_to_checkout', '2025-08-26 21:53:03'),
(48, 1, 'proceed_to_checkout', '2025-08-26 22:06:15'),
(49, 1, 'proceed_to_checkout', '2025-08-27 08:31:55'),
(50, 1, 'proceed_to_checkout', '2025-08-27 08:46:47'),
(51, 1, 'proceed_to_checkout', '2025-08-27 08:51:47'),
(52, 1, 'proceed_to_checkout', '2025-08-27 08:54:19'),
(53, 1, 'proceed_to_checkout', '2025-08-27 08:58:33'),
(54, 1, 'proceed_to_checkout', '2025-08-27 09:06:45'),
(55, 1, 'proceed_to_checkout', '2025-08-27 09:35:48'),
(56, 1, 'proceed_to_checkout', '2025-08-27 10:50:21'),
(57, 1, 'proceed_to_checkout', '2025-08-27 11:15:42'),
(58, 1, 'proceed_to_checkout', '2025-08-27 11:21:06'),
(59, 1, 'proceed_to_checkout', '2025-08-27 11:23:02'),
(60, 1, 'proceed_to_checkout', '2025-08-27 11:56:36'),
(61, 1, 'proceed_to_checkout', '2025-08-27 12:19:06'),
(62, 1, 'add_to_cart', '2025-08-28 05:52:08'),
(63, 1, 'add_to_cart', '2025-08-28 05:52:11'),
(64, 1, 'proceed_to_checkout', '2025-08-28 05:52:32'),
(65, 1, 'add_to_cart', '2025-08-28 05:55:16'),
(66, 1, 'user_login', '2025-08-28 22:51:42'),
(67, 1, 'user_login', '2025-08-28 23:49:44'),
(68, 1, 'product_views', '2025-08-29 00:00:12'),
(69, 1, 'add_to_cart', '2025-08-29 00:00:26'),
(70, 1, 'add_to_cart', '2025-08-29 08:11:34'),
(71, 1, 'add_to_cart', '2025-08-29 08:11:40'),
(72, 1, 'add_to_cart', '2025-08-29 12:41:14'),
(73, 1, 'add_to_cart', '2025-08-29 12:41:38'),
(74, 1, 'proceed_to_checkout', '2025-08-29 12:42:09'),
(75, 1, 'add_to_cart', '2025-08-29 21:27:10'),
(76, 1, 'add_to_cart', '2025-08-29 21:27:12'),
(77, 1, 'add_to_cart', '2025-08-29 21:27:22'),
(78, 1, 'user_login', '2025-08-30 15:46:50'),
(79, 1, 'product_views', '2025-08-30 17:25:22'),
(80, 1, 'user_login', '2025-08-31 19:47:51'),
(81, NULL, 'product_views', '2025-08-31 19:50:42'),
(82, NULL, 'proceed_to_checkout', '2025-08-31 19:51:09'),
(83, NULL, 'product_views', '2025-08-31 19:52:06'),
(84, 1, 'user_login', '2025-08-31 19:53:37'),
(85, 1, 'product_views', '2025-08-31 19:53:52'),
(86, 1, 'user_login', '2025-09-01 15:15:46'),
(87, 1, 'product_views', '2025-09-02 08:33:11'),
(88, 1, 'product_views', '2025-09-02 08:34:37'),
(89, 1, 'user_login', '2025-09-02 10:44:02'),
(90, 1, 'user_login', '2025-09-03 13:49:07'),
(91, 1, 'user_login', '2025-09-04 21:49:47'),
(92, 1, 'user_login', '2025-09-04 22:56:01'),
(93, 1, 'user_login', '2025-09-04 23:29:16'),
(94, 1, 'user_login', '2025-09-04 23:30:12'),
(95, 1, 'user_login', '2025-09-20 07:42:59'),
(96, 1, 'proceed_to_checkout', '2025-09-20 07:44:30'),
(97, 1, 'product_views', '2025-09-20 07:46:05'),
(98, 1, 'proceed_to_checkout', '2025-09-20 07:46:14'),
(99, 1, 'product_views', '2025-09-20 07:48:11');

-- --------------------------------------------------------

--
-- Table structure for table `coupons`
--

CREATE TABLE `coupons` (
  `couponId` int(11) NOT NULL,
  `brandId` int(11) NOT NULL,
  `code` varchar(10) NOT NULL,
  `discount` varchar(50) DEFAULT NULL,
  `discount_type` enum('percentage','fixed') DEFAULT 'percentage',
  `discount_percentage` decimal(5,2) DEFAULT NULL,
  `min_order_value` decimal(10,2) DEFAULT 0.00,
  `expiry_date` datetime DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `imageURL` varchar(255) DEFAULT NULL,
  `link` varchar(255) DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `deletedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `coupons`
--

INSERT INTO `coupons` (`couponId`, `brandId`, `code`, `discount`, `discount_type`, `discount_percentage`, `min_order_value`, `expiry_date`, `is_active`, `imageURL`, `link`, `createdAt`, `deletedAt`) VALUES
(1, 0, '', '20% Off', 'percentage', 20.00, 1000.00, '2026-12-31 23:59:59', 1, 'public/assets/images/coupons/beautiful-burger-dark-surface.jpg', NULL, '2025-04-12 21:41:12', NULL),
(2, 0, '', 'Flat 50%', 'percentage', 50.00, 1000.00, '2026-12-31 23:59:59', 1, 'public/assets/images/coupons/apex.jpeg', NULL, '2025-04-12 21:41:12', NULL),
(3, 0, '', 'Buy 1 Get 1', '', 0.00, 1000.00, '2026-12-31 23:59:59', 1, 'public/assets/images/coupons/pizza.jpg', NULL, '2025-04-12 21:41:12', NULL),
(4, 0, '', '10% Off', 'percentage', 10.00, 1000.00, '2026-12-31 23:59:59', 1, 'public/assets/images/coupons/bata-shoes.png', NULL, '2025-04-12 21:41:12', NULL),
(9, 1, 'BET338A', '20% on all adidas product', 'percentage', 20.00, 1000.00, '2025-04-30 09:34:00', 1, 'admin/assets/images/car.png', '', '2025-04-24 02:35:59', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `drivers`
--

CREATE TABLE `drivers` (
  `driverId` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `phone` varchar(20) NOT NULL,
  `image` varchar(255) DEFAULT NULL,
  `vehicleType` varchar(50) DEFAULT NULL,
  `vehicleNumber` varchar(20) DEFAULT NULL,
  `status` enum('Online','Offline') DEFAULT 'Offline',
  `latitude` decimal(9,6) DEFAULT NULL,
  `longitude` decimal(9,6) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `drivers`
--

INSERT INTO `drivers` (`driverId`, `name`, `phone`, `image`, `vehicleType`, `vehicleNumber`, `status`, `latitude`, `longitude`) VALUES
(1, 'Jack Anderson', '(555) 345-7890', NULL, 'Motorcycle', 'MM1340', 'Online', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `driver_messages`
--

CREATE TABLE `driver_messages` (
  `id` int(11) NOT NULL,
  `driverId` int(11) NOT NULL,
  `orderId` int(11) NOT NULL,
  `message` text NOT NULL,
  `createdAt` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `faqs`
--

CREATE TABLE `faqs` (
  `faqId` int(11) NOT NULL,
  `productId` int(11) NOT NULL,
  `question` text NOT NULL,
  `answer` text NOT NULL,
  `updatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `faqs`
--

INSERT INTO `faqs` (`faqId`, `productId`, `question`, `answer`, `updatedAt`, `createdAt`) VALUES
(1, 1, 'What is the warranty period for this product?', 'This product comes with a 1-year warranty.', '2025-04-19 02:33:20', '2025-04-19 02:33:20'),
(2, 1, 'How do I clean this product?', 'Use a soft, damp cloth to clean the surface. Avoid using harsh chemicals.', '2025-04-19 02:33:20', '2025-04-19 02:33:20'),
(3, 2, 'Is this product compatible with XYZ devices?', 'Yes, it is compatible with all XYZ devices manufactured after 2020.', '2025-04-19 02:33:20', '2025-04-19 02:33:20');

-- --------------------------------------------------------

--
-- Table structure for table `integrations`
--

CREATE TABLE `integrations` (
  `integrationId` int(11) NOT NULL,
  `name` varchar(50) NOT NULL,
  `description` text NOT NULL,
  `icon` varchar(255) DEFAULT '/admin/assets/icons/default-integration.png',
  `isActive` tinyint(1) DEFAULT 0,
  `requiresApi` tinyint(1) DEFAULT 0,
  `updatedAt` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `integrations`
--

INSERT INTO `integrations` (`integrationId`, `name`, `description`, `icon`, `isActive`, `requiresApi`, `updatedAt`, `createdAt`) VALUES
(1, 'Google Analytics', 'Track and analyze your website traffic with Google Analytics.', '/admin/assets/icons/google-analytics.png', 0, 0, '2025-05-12 18:02:47', '2025-05-04 11:00:00'),
(2, 'Stripe', 'Enable secure payment processing with Stripe.', '/admin/assets/icons/stripe.png', 0, 1, '2025-05-12 18:28:37', '2025-05-04 11:00:00'),
(3, 'Mailchimp', 'Manage email campaigns and newsletters with Mailchimp.', '/admin/assets/icons/mailchimp.png', 0, 1, '2025-05-12 18:28:37', '2025-05-04 11:00:00'),
(4, 'Facebook Ads', 'Run and manage ad campaigns on Facebook.', '/admin/assets/icons/facebook.png', 0, 0, '2025-05-12 18:02:47', '2025-05-04 11:00:00'),
(5, 'Shopify', 'Sync your products and orders with Shopify.', '/admin/assets/icons/shopify.png', 0, 1, '2025-05-12 18:28:37', '2025-05-04 11:00:00');

-- --------------------------------------------------------

--
-- Table structure for table `integration_settings`
--

CREATE TABLE `integration_settings` (
  `settingId` int(11) NOT NULL,
  `integrationId` int(11) NOT NULL,
  `key` varchar(50) NOT NULL,
  `value` text NOT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `monthly_targets`
--

CREATE TABLE `monthly_targets` (
  `targetId` int(11) NOT NULL,
  `adminId` int(11) DEFAULT NULL,
  `month` varchar(7) NOT NULL,
  `target_amount` decimal(10,2) NOT NULL,
  `achieved_amount` decimal(10,2) NOT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `monthly_targets`
--

INSERT INTO `monthly_targets` (`targetId`, `adminId`, `month`, `target_amount`, `achieved_amount`, `createdAt`) VALUES
(1, NULL, '2025-05', 600000.00, 510000.00, '2025-05-04 21:59:30');

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `notificationId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `recipientId` int(11) DEFAULT NULL,
  `type` enum('announcement','order','chat','nearby_deal','flash_sale') NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `icon` varchar(255) DEFAULT NULL,
  `isRead` tinyint(1) DEFAULT 0,
  `createdAt` datetime DEFAULT current_timestamp(),
  `ticketId` int(11) DEFAULT NULL,
  `recipientType` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`notificationId`, `userId`, `recipientId`, `type`, `title`, `message`, `link`, `icon`, `isRead`, `createdAt`, `ticketId`, `recipientType`) VALUES
(4, 1, NULL, 'order', 'Order #12 Confirmed', 'Your order #12 has been confirmed and will be shipped soon.', '/orders/12', '/public/assets/icons/order.png', 1, '2025-08-19 18:30:24', NULL, NULL),
(5, 1, NULL, 'order', 'Order #13 Confirmed', 'Your order #13 has been confirmed and will be shipped soon.', '/orders/13', '/public/assets/icons/order.png', 1, '2025-08-19 19:16:04', NULL, NULL),
(6, 1, NULL, 'order', 'Order #14 Confirmed', 'Your order #14 has been confirmed and will be shipped soon.', '/public/pages/order.php?order_id=14', '/public/assets/icons/order.png', 1, '2025-08-20 01:15:52', NULL, NULL),
(7, 1, NULL, 'order', 'Order #15 Confirmed', 'Your order #15 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=15', '/public/assets/icons/order.png', 1, '2025-08-20 01:22:04', NULL, NULL),
(8, 1, NULL, 'order', 'Order #16 Confirmed', 'Your order #16 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=16', '/public/assets/icons/order.png', 1, '2025-08-20 02:18:43', NULL, NULL),
(9, 1, NULL, 'order', 'Order #17 Confirmed', 'Your order #17 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=17', '/public/assets/icons/order.png', 1, '2025-08-22 00:55:51', NULL, NULL),
(10, 1, NULL, 'order', 'Order #18 Confirmed', 'Your order #18 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=18', '/public/assets/icons/order.png', 1, '2025-08-22 08:44:40', NULL, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `notification_queue`
--

CREATE TABLE `notification_queue` (
  `id` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `channel` enum('email','push','sms','promo_email','promo_push','promo_sms') NOT NULL,
  `type` enum('announcement','order','chat','nearby_deal','flash_sale') NOT NULL,
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `icon` varchar(255) DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('pending','processed','failed') DEFAULT 'pending',
  `processedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notification_queue`
--

INSERT INTO `notification_queue` (`id`, `userId`, `channel`, `type`, `title`, `message`, `link`, `icon`, `createdAt`, `status`, `processedAt`) VALUES
(1, 1, 'email', 'order', 'Order #7 Confirmed', 'Your order #7 has been confirmed and will be shipped soon.', '/orders/7', '/public/assets/icons/order.png', '2025-08-16 08:23:37', 'failed', '2025-08-29 14:26:17'),
(2, 1, 'push', 'order', 'Order #7 Confirmed', 'Your order #7 has been confirmed and will be shipped soon.', '/orders/7', '/public/assets/icons/order.png', '2025-08-16 08:23:37', 'failed', '2025-09-01 16:32:58'),
(3, 1, 'sms', 'order', 'Order #7 Confirmed', 'Your order #7 has been confirmed and will be shipped soon.', '/orders/7', '/public/assets/icons/order.png', '2025-08-16 08:23:38', 'failed', '2025-09-01 16:32:58'),
(4, 1, 'email', 'order', 'Order #8 Confirmed', 'Your order #8 has been confirmed and will be shipped soon.', '/orders/8', '/public/assets/icons/order.png', '2025-08-19 16:09:19', 'failed', '2025-09-01 16:32:58'),
(5, 1, 'push', 'order', 'Order #8 Confirmed', 'Your order #8 has been confirmed and will be shipped soon.', '/orders/8', '/public/assets/icons/order.png', '2025-08-19 16:09:21', 'failed', '2025-09-01 16:32:58'),
(6, 1, 'sms', 'order', 'Order #8 Confirmed', 'Your order #8 has been confirmed and will be shipped soon.', '/orders/8', '/public/assets/icons/order.png', '2025-08-19 16:09:22', 'failed', '2025-09-01 16:32:58'),
(7, 1, 'email', 'order', 'Order #9 Confirmed', 'Your order #9 has been confirmed and will be shipped soon.', '/orders/9', '/public/assets/icons/order.png', '2025-08-19 16:58:20', 'failed', '2025-09-01 16:32:58'),
(8, 1, 'push', 'order', 'Order #9 Confirmed', 'Your order #9 has been confirmed and will be shipped soon.', '/orders/9', '/public/assets/icons/order.png', '2025-08-19 16:58:28', 'failed', '2025-09-01 16:32:59'),
(9, 1, 'sms', 'order', 'Order #9 Confirmed', 'Your order #9 has been confirmed and will be shipped soon.', '/orders/9', '/public/assets/icons/order.png', '2025-08-19 16:58:29', 'failed', '2025-09-01 16:33:00'),
(10, 1, 'email', 'order', 'Order #12 Confirmed', 'Your order #12 has been confirmed and will be shipped soon.', '/orders/12', '/public/assets/icons/order.png', '2025-08-19 17:30:25', 'failed', '2025-09-01 16:33:01'),
(11, 1, 'push', 'order', 'Order #12 Confirmed', 'Your order #12 has been confirmed and will be shipped soon.', '/orders/12', '/public/assets/icons/order.png', '2025-08-19 17:30:25', 'failed', '2025-09-01 16:33:01'),
(12, 1, 'sms', 'order', 'Order #12 Confirmed', 'Your order #12 has been confirmed and will be shipped soon.', '/orders/12', '/public/assets/icons/order.png', '2025-08-19 17:30:25', 'failed', '2025-09-01 16:33:02'),
(13, 1, 'email', 'order', 'Order #13 Confirmed', 'Your order #13 has been confirmed and will be shipped soon.', '/orders/13', '/public/assets/icons/order.png', '2025-08-19 18:16:07', 'failed', '2025-09-01 16:33:03'),
(14, 1, 'push', 'order', 'Order #13 Confirmed', 'Your order #13 has been confirmed and will be shipped soon.', '/orders/13', '/public/assets/icons/order.png', '2025-08-19 18:16:24', 'failed', '2025-09-01 16:33:03'),
(15, 1, 'sms', 'order', 'Order #13 Confirmed', 'Your order #13 has been confirmed and will be shipped soon.', '/orders/13', '/public/assets/icons/order.png', '2025-08-19 18:16:26', 'failed', '2025-09-01 16:33:03'),
(16, 1, 'email', 'order', 'Order #14 Confirmed', 'Your order #14 has been confirmed and will be shipped soon.', '/public/pages/order.php?order_id=14', '/public/assets/icons/order.png', '2025-08-20 00:15:52', 'failed', '2025-09-01 16:33:03'),
(17, 1, 'push', 'order', 'Order #14 Confirmed', 'Your order #14 has been confirmed and will be shipped soon.', '/public/pages/order.php?order_id=14', '/public/assets/icons/order.png', '2025-08-20 00:15:54', 'failed', '2025-09-01 16:33:03'),
(18, 1, 'sms', 'order', 'Order #14 Confirmed', 'Your order #14 has been confirmed and will be shipped soon.', '/public/pages/order.php?order_id=14', '/public/assets/icons/order.png', '2025-08-20 00:15:55', 'failed', '2025-09-01 16:33:04'),
(19, 1, 'email', 'order', 'Order #15 Confirmed', 'Your order #15 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=15', '/public/assets/icons/order.png', '2025-08-20 00:22:15', 'failed', '2025-09-01 16:33:04'),
(20, 1, 'push', 'order', 'Order #15 Confirmed', 'Your order #15 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=15', '/public/assets/icons/order.png', '2025-08-20 00:22:31', 'failed', '2025-09-01 16:33:04'),
(21, 1, 'sms', 'order', 'Order #15 Confirmed', 'Your order #15 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=15', '/public/assets/icons/order.png', '2025-08-20 00:22:41', 'failed', '2025-09-01 16:33:04'),
(22, 1, 'email', 'order', 'Order #16 Confirmed', 'Your order #16 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=16', '/public/assets/icons/order.png', '2025-08-20 01:18:43', 'failed', '2025-09-01 16:33:04'),
(23, 1, 'push', 'order', 'Order #16 Confirmed', 'Your order #16 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=16', '/public/assets/icons/order.png', '2025-08-20 01:18:44', 'failed', '2025-09-01 16:33:04'),
(24, 1, 'sms', 'order', 'Order #16 Confirmed', 'Your order #16 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=16', '/public/assets/icons/order.png', '2025-08-20 01:18:45', 'failed', '2025-09-01 16:33:04'),
(25, 1, 'email', 'order', 'Order #17 Confirmed', 'Your order #17 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=17', '/public/assets/icons/order.png', '2025-08-21 23:55:51', 'failed', '2025-09-01 16:33:04'),
(26, 1, 'push', 'order', 'Order #17 Confirmed', 'Your order #17 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=17', '/public/assets/icons/order.png', '2025-08-21 23:55:51', 'failed', '2025-09-01 16:33:04'),
(27, 1, 'sms', 'order', 'Order #17 Confirmed', 'Your order #17 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=17', '/public/assets/icons/order.png', '2025-08-21 23:55:51', 'failed', '2025-09-01 16:33:04'),
(28, 1, 'email', 'order', 'Order #18 Confirmed', 'Your order #18 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=18', '/public/assets/icons/order.png', '2025-08-22 07:44:41', 'failed', '2025-09-01 16:33:05'),
(29, 1, 'push', 'order', 'Order #18 Confirmed', 'Your order #18 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=18', '/public/assets/icons/order.png', '2025-08-22 07:44:42', 'failed', '2025-09-01 16:33:05'),
(30, 1, 'sms', 'order', 'Order #18 Confirmed', 'Your order #18 has been confirmed and will be shipped soon.', '../../public/pages/order.php?order_id=18', '/public/assets/icons/order.png', '2025-08-22 07:44:42', 'failed', '2025-09-01 16:33:05');

-- --------------------------------------------------------

--
-- Table structure for table `orders`
--

CREATE TABLE `orders` (
  `orderId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `total` decimal(10,2) NOT NULL,
  `status` enum('Pending','Shipped','Delivered','Failed') DEFAULT 'Pending',
  `createdAt` datetime DEFAULT current_timestamp(),
  `archived` tinyint(1) DEFAULT 0,
  `deletedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `orders`
--

INSERT INTO `orders` (`orderId`, `userId`, `total`, `status`, `createdAt`, `archived`, `deletedAt`) VALUES
(1, 1, 972100.00, 'Pending', '2025-04-15 14:50:51', 0, NULL),
(2, 1, 8000.00, 'Pending', '2025-04-19 10:01:14', 0, NULL),
(4, 1, 49.99, 'Pending', '2025-05-02 11:00:00', 0, NULL),
(5, 1, 149.97, 'Shipped', '2025-05-02 12:00:00', 0, NULL),
(6, 1, 99.99, 'Failed', '2025-05-02 13:00:00', 0, NULL),
(7, 1, 830500.00, 'Pending', '2025-08-16 09:23:36', 0, NULL),
(8, 1, 830500.00, 'Pending', '2025-08-19 17:07:38', 0, NULL),
(9, 1, 5500.00, '', '2025-08-19 17:58:01', 0, NULL),
(12, 1, 5500.00, '', '2025-08-19 18:30:24', 0, NULL),
(13, 1, 5500.00, 'Pending', '2025-08-19 19:15:52', 0, NULL),
(14, 1, 137500.00, 'Pending', '2025-08-20 01:15:49', 0, NULL),
(15, 1, 39050.00, 'Pending', '2025-08-20 01:21:51', 0, NULL),
(16, 1, 357720.00, 'Pending', '2025-08-20 02:18:41', 0, NULL),
(17, 1, 396770.00, 'Pending', '2025-08-22 00:55:45', 0, NULL),
(18, 1, 127149.00, 'Pending', '2025-08-22 08:44:36', 0, NULL),
(29, 1, 170709.00, 'Pending', '2025-08-27 12:24:42', 0, NULL),
(30, 1, 16500.00, 'Pending', '2025-08-28 06:53:14', 0, NULL),
(31, 1, 70400.00, 'Pending', '2025-08-29 13:43:05', 0, NULL);

-- --------------------------------------------------------

--
-- Table structure for table `order_driver`
--

CREATE TABLE `order_driver` (
  `orderId` int(11) NOT NULL,
  `driverId` int(11) NOT NULL,
  `assignedAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `order_driver`
--

INSERT INTO `order_driver` (`orderId`, `driverId`, `assignedAt`) VALUES
(1, 1, '2025-05-14 09:12:37');

-- --------------------------------------------------------

--
-- Table structure for table `order_items`
--

CREATE TABLE `order_items` (
  `orderItemId` int(11) NOT NULL,
  `orderId` int(11) NOT NULL,
  `productId` int(11) NOT NULL,
  `quantity` int(11) NOT NULL,
  `size` varchar(50) DEFAULT NULL,
  `color` varchar(50) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL,
  `subtotal` decimal(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `order_items`
--

INSERT INTO `order_items` (`orderItemId`, `orderId`, `productId`, `quantity`, `size`, `color`, `price`, `subtotal`) VALUES
(1, 1, 31, 2, 'M', 'white', 485500.00, 971000.00),
(2, 1, 2, 1, 'M', '#000', 1100.00, 1100.00),
(3, 2, 7, 1, 'M', 'gold', 6000.00, 6000.00),
(4, 2, 6, 1, 'M', 'white', 2000.00, 2000.00),
(5, 7, 10, 1, '', 'gold', 750000.00, 750000.00),
(6, 7, 6, 1, 'M', 'white', 5000.00, 5000.00),
(7, 8, 10, 1, '', 'gold', 750000.00, 750000.00),
(8, 8, 6, 1, 'M', 'white', 5000.00, 5000.00),
(9, 9, 6, 1, 'M', 'white', 5000.00, 5000.00),
(12, 12, 6, 1, 'M', 'white', 5000.00, 5000.00),
(13, 13, 6, 1, 'M', 'white', 5000.00, 5000.00),
(14, 14, 8, 1, NULL, 'blue', 120000.00, 120000.00),
(15, 14, 6, 1, 'M', 'white', 5000.00, 5000.00),
(16, 15, 52, 1, '', 'black', 35500.00, 35500.00),
(17, 16, 53, 1, 'L', 'red', 325200.00, 325200.00),
(18, 17, 53, 1, 'L', 'red', 325200.00, 325200.00),
(19, 17, 52, 1, '', 'black', 35500.00, 35500.00),
(20, 18, 21, 1, '', 'black', 115590.00, 115590.00),
(41, 29, 50, 2, NULL, NULL, 19800.00, 39600.00),
(42, 29, 21, 1, '', 'black', 115590.00, 115590.00),
(43, 30, 7, 1, NULL, NULL, 10000.00, 10000.00),
(44, 30, 6, 1, NULL, NULL, 5000.00, 5000.00),
(45, 31, 38, 1, NULL, NULL, 40000.00, 40000.00),
(46, 31, 43, 1, NULL, NULL, 24000.00, 24000.00);

-- --------------------------------------------------------

--
-- Table structure for table `order_tracking`
--

CREATE TABLE `order_tracking` (
  `trackingId` int(11) NOT NULL,
  `orderId` int(11) NOT NULL,
  `tracking_number` varchar(50) DEFAULT NULL,
  `event` enum('Pending','Shipped','Delivered','Failed') NOT NULL DEFAULT 'Pending',
  `event_date` datetime NOT NULL,
  `location` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `order_tracking`
--

INSERT INTO `order_tracking` (`trackingId`, `orderId`, `tracking_number`, `event`, `event_date`, `location`, `notes`) VALUES
(1, 1, 'TRK123456789', 'Pending', '2025-08-22 09:00:00', 'Lagos Warehouse', ''),
(2, 1, 'TRK123456789', 'Pending', '2025-08-23 10:00:00', 'Lagos Sorting Center', 'Shipped'),
(3, 2, 'TRK987654321', 'Pending', '2025-08-22 11:00:00', 'Abuja Warehouse', '');

--
-- Triggers `order_tracking`
--
DELIMITER $$
CREATE TRIGGER `sync_order_status` AFTER INSERT ON `order_tracking` FOR EACH ROW BEGIN
    UPDATE orders 
    SET status = NEW.event
    WHERE orderId = NEW.orderId 
    AND status IN ('Pending', 'Shipped', 'Delivered', 'Failed')
    AND archived = 0 
    AND deletedAt IS NULL;
END
$$
DELIMITER ;

-- --------------------------------------------------------

--
-- Table structure for table `payments`
--

CREATE TABLE `payments` (
  `paymentId` int(11) NOT NULL,
  `orderId` int(11) DEFAULT NULL,
  `paymentMethod` varchar(50) DEFAULT NULL,
  `paymentDate` timestamp NOT NULL DEFAULT current_timestamp(),
  `amount` decimal(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `payments`
--

INSERT INTO `payments` (`paymentId`, `orderId`, `paymentMethod`, `paymentDate`, `amount`) VALUES
(3, 12, 'card', '2025-08-19 17:30:24', 5500.00),
(4, 13, 'card', '2025-08-19 18:15:53', 5500.00),
(5, 14, 'card', '2025-08-20 00:15:49', 137500.00),
(6, 15, 'card', '2025-08-20 00:21:51', 39050.00),
(7, 16, 'card', '2025-08-20 01:18:42', 357720.00),
(8, 17, 'card', '2025-08-21 23:55:45', 396770.00),
(9, 18, 'card', '2025-08-22 07:44:36', 127149.00),
(20, 29, 'card', '2025-08-27 11:24:42', 170709.00),
(21, 30, 'card', '2025-08-28 05:53:14', 16500.00),
(22, 31, 'card', '2025-08-29 12:43:05', 70400.00);

-- --------------------------------------------------------

--
-- Table structure for table `payment_methods`
--

CREATE TABLE `payment_methods` (
  `paymentId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `paymentMethod` varchar(50) NOT NULL,
  `label` varchar(50) DEFAULT NULL,
  `authorizationCode` varchar(255) NOT NULL,
  `lastFourDigits` varchar(4) NOT NULL,
  `expiryDate` varchar(5) NOT NULL,
  `isDefault` tinyint(1) NOT NULL DEFAULT 0,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `payment_methods`
--

INSERT INTO `payment_methods` (`paymentId`, `userId`, `paymentMethod`, `label`, `authorizationCode`, `lastFourDigits`, `expiryDate`, `isDefault`, `createdAt`) VALUES
(4, 1, 'visa', 'Personal', 'tok_NDExMTExMTExMTExMTExMXwx', '1111', '12/25', 0, '2025-08-21 21:34:48'),
(5, 1, 'card', '', 'AUTH_453z07d8jq', '4081', '12/30', 1, '2025-08-21 23:55:45');

-- --------------------------------------------------------

--
-- Table structure for table `permissions`
--

CREATE TABLE `permissions` (
  `permissionId` int(11) NOT NULL,
  `permissionName` varchar(50) NOT NULL,
  `description` text DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `permissions`
--

INSERT INTO `permissions` (`permissionId`, `permissionName`, `description`, `createdAt`) VALUES
(1, 'manage_users', 'Manage admin users', '2025-08-22 09:48:22'),
(2, 'manage_roles', 'Manage roles and permissions', '2025-08-22 09:48:22'),
(3, 'manage_site_settings', 'Manage site-wide settings', '2025-08-22 09:48:22'),
(4, 'manage_billing', 'Manage billing and payments', '2025-08-22 09:48:22'),
(5, 'manage_security', 'Manage security settings', '2025-08-22 09:48:22'),
(6, 'manage_content', 'Manage all content', '2025-08-22 09:48:22'),
(7, 'view_reports', 'View reports and analytics', '2025-08-22 09:48:22'),
(8, 'edit_all_content', 'Edit all content', '2025-08-22 09:48:22'),
(9, 'delete_content', 'Delete content', '2025-08-22 09:48:22'),
(10, 'manage_orders', 'Manage customer orders', '2025-08-22 09:48:22'),
(11, 'manage_tickets', 'Manage support tickets', '2025-08-22 09:48:22'),
(12, 'manage_marketing', 'Manage marketing campaigns', '2025-08-22 09:48:22'),
(13, 'manage_integrations', 'Manage third-party integrations', '2025-08-22 09:48:22'),
(14, 'manage_invoices', 'Manage invoices', '2025-08-22 09:48:22'),
(15, 'publish_content', 'Publish content', '2025-08-22 09:48:22'),
(16, 'create_content', 'Create new content', '2025-08-22 09:48:22'),
(17, 'moderate_comments', 'Moderate comments', '2025-08-22 09:48:22'),
(18, 'moderate_reviews', 'Moderate reviews', '2025-08-22 09:48:22'),
(19, 'view_orders', 'View customer orders', '2025-08-22 09:48:22'),
(20, 'view_sales_reports', 'View sales reports', '2025-08-22 09:48:22'),
(21, 'view_marketing_reports', 'View marketing reports', '2025-08-22 09:48:22'),
(22, 'respond_inquiries', 'Respond to customer inquiries', '2025-08-22 09:48:22'),
(23, 'manage_products', 'Manage products', '2025-08-22 09:48:22'),
(24, 'manage_categories', 'Manage product categories', '2025-08-22 09:48:22'),
(25, 'manage_coupons', 'Manage discount coupons', '2025-08-22 09:48:22'),
(26, 'manage_promotions', 'Manage promotional campaigns', '2025-08-22 09:48:22'),
(27, 'manage_technical_settings', 'Manage technical settings', '2025-08-22 09:48:22'),
(28, 'view_content', 'View content', '2025-08-22 09:48:22'),
(29, 'view_tickets', 'View support tickets', '2025-08-22 09:48:22'),
(30, 'edit_content', 'Edit existing content', '2025-08-22 09:48:22'),
(31, 'manage_brands', 'Manage product brands', '2025-08-22 09:48:22');

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
  `productId` int(11) NOT NULL,
  `categoryId` int(11) DEFAULT NULL,
  `brandId` int(11) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `price` decimal(10,2) NOT NULL,
  `stock` int(11) DEFAULT 0,
  `sizes` text DEFAULT NULL,
  `colors` text DEFAULT NULL,
  `features` text DEFAULT NULL,
  `isFeatured` tinyint(1) DEFAULT 0,
  `discountPrice` decimal(10,2) DEFAULT NULL,
  `dealEndDate` datetime DEFAULT NULL,
  `views` int(11) DEFAULT 0,
  `totalSold` int(11) DEFAULT 0,
  `season` varchar(50) DEFAULT NULL,
  `isExclusive` int(11) DEFAULT 0,
  `isEditorChoice` int(11) DEFAULT 0,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `deletedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`productId`, `categoryId`, `brandId`, `name`, `description`, `price`, `stock`, `sizes`, `colors`, `features`, `isFeatured`, `discountPrice`, `dealEndDate`, `views`, `totalSold`, `season`, `isExclusive`, `isEditorChoice`, `createdAt`, `deletedAt`) VALUES
(1, 1, 1, 'Classic Leather Jacket', 'Timeless leather jacket for style and durability.', 290.00, 10, 'S,M,L,XL', '#000,#ff5722,#fff', 'Premium Leather Material,Water-Resistant Finish,Adjustable Cuffs,Multiple Pockets', 1, 260.00, '2025-12-31 00:00:00', 3, 0, NULL, 0, 0, '2025-04-13 11:22:46', NULL),
(2, 3, 2, 'Apple MacBook Air 13\"', 'A powerful macbook designed to cater for your computing needs', 1380.00, 4, '', '#000,gold,gray', NULL, 0, NULL, NULL, 7, 0, NULL, 0, 0, '2025-04-13 23:53:33', NULL),
(3, 23, 15, 'Jameson Black Barrel 70cl', 'Have a taste of Jameson Black Barrel 70cl with a soothing satisfaction', 50.00, 8, NULL, NULL, NULL, 1, NULL, NULL, 4, 0, NULL, 0, 0, '2025-04-14 16:30:31', NULL),
(4, 154, 12, '2.4G Wireless Mouse Ultra-thin Mute Mouse 4 Keys2.jpg', 'A 2.4G wireless mouse, ultra-thin, mute mouse with 4 Keys', 4600.00, 20, 'S', 'blue', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 18:02:20', NULL),
(5, 154, 44, 'EAGEAT 2.4GHz Three-speed Wireless Rechargeable Game Mouse5.jpg', 'Stylish Gaming Mouse from EAGEAT that\'s wireless rechargeable', 8000.00, 60, '', 'green', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 18:29:44', NULL),
(6, 98, 26, 'NIVEA Radiant & Beauty Even Glow Body Lotion5.jpg', 'NIVEA Body Lotion deeply moisturizes and nourishes your skin for 48 hours of smoothness and care', 5000.00, 65, 'M', 'white', NULL, 1, NULL, NULL, 18, 0, NULL, 0, 0, '2025-04-14 19:43:29', NULL),
(7, 147, 27, 'Professional Electric Hair Clipper.jpg', 'Retro Carved Electric Hair Clipper offers precision cutting with a vintage design and powerful motor', 10000.00, 68, '', 'gold', NULL, 1, NULL, NULL, 15, 0, NULL, 0, 0, '2025-04-14 20:04:51', NULL),
(8, 159, 44, 'GTPLAYER Gaming Chair Fabric with Pocket Spring Cushion5.jpg', 'GTPLAYER Gaming Chair Fabric with Pocket Spring Cushion delivers ergonomic comfort and support with breathable fabric and a plush spring seat', 150000.00, 79, '', 'black, blue, green, red', NULL, 0, 120000.00, NULL, 1, 0, NULL, 0, 0, '2025-04-14 22:42:57', NULL),
(9, 152, 12, 'Hp Desktop Computer 18.5 Monitor2.jpg', 'HP Desktop Computer with 18.5\" Monitor offers reliable performance for everyday tasks', 150000.00, 40, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 22:51:27', NULL),
(10, 153, 2, 'Apple MacBook Air 13 M1 Chip 8GB 256GB 2020 Model - Gold2.jpg', 'Apple MacBook Air 13\" (2020, M1 Chip, 8GB RAM, 256GB SSD, Gold) delivers blazing-fast performance in a sleek, fanless design', 750000.00, 95, '', 'gold', NULL, 0, NULL, NULL, 20, 0, NULL, 0, 0, '2025-04-14 23:06:41', NULL),
(11, 153, 9, 'DELL Refurbished Dell Latitude E5470 14-Inch Laptop5.jpg', 'Refurbished Dell Latitude E5470 14-Inch Laptop offers solid performance and durability for business and everyday use', 180000.00, 95, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:09:32', NULL),
(12, 153, 44, 'EAGEAT 10 Speed Adjustable Laptop Stand+phone Stand4.jpg', 'ensures ergonomic comfort and multi-device convenience', 10000.00, 10, '', 'grey', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:12:18', NULL),
(13, 153, 12, 'Hp EliteBook 845 G8 - Ryzen 5 Pro 5650U AMD 2.33.jpg', 'Delivers powerful business-grade performance in a sleek andsecure design', 600000.00, 70, '', 'grey', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:15:24', NULL),
(14, 153, 12, 'Lenovo IDEAPAD 1 INTEL CELERON4.jpg', 'Offers essential computing for everyday tasks in a compact and budget-friendly design', 250000.00, 70, '', 'grey', NULL, 0, NULL, NULL, 3, 0, NULL, 0, 0, '2025-04-14 23:17:30', NULL),
(15, 154, 44, 'EAGEAT 2.4GHz Three-speed Wireless Rechargeable Game Mouse5.jpg', 'Delivers responsive control and adjustable DPI for smooth gaming', 8000.00, 30, '', 'black', NULL, 0, NULL, NULL, 10, 0, NULL, 0, 0, '2025-04-14 23:19:40', NULL),
(16, 155, 6, 'Cannon PIXMA TS705a Wireless Printer5.jpg', 'High-quality printing with compact design, Wi-Fi connectivity, and smart device support', 110000.00, 30, '', 'black', NULL, 0, NULL, NULL, 5, 0, NULL, 0, 0, '2025-04-14 23:21:31', NULL),
(17, 155, 12, 'Hp DeskJet 2720 All-in-One Wireless Printer3.jpg', 'Provides easy printing, scanning, and copying with Wi-Fi connectivity', 90000.00, 30, '', 'white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:23:04', NULL),
(18, 156, 14, 'itel Buds Neo 3 Super Bass ENC BT 5.3 Earbuds5.jpg', 'eliver immersive sound with enhanced noise cancellation and stable connectivity', 15000.00, 30, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:25:39', NULL),
(19, 157, 22, 'Mtng 4G LTE MiFi - M30S PRO3.jpg', 'Offers fast, reliable internet connectivity for up to 10 devices', 30000.00, 30, '', 'white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:27:27', NULL),
(20, 158, 14, 'UWY 128G Three-in-one OTG Multi-function USB Flash Drive TYPE-C5.jpg', 'Featuring USB-A, USB-C, and micro-USB connectors, offering seamless data transfer across various devices', 7100.00, 30, '', 'purple', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:32:50', NULL),
(21, 160, 38, 'Microsoft Xbox One S One X Wireless Bluetooth Controller- 1708 Model + Charge Kit - Black4.jpg', 'Offers wireless gaming convenience with a rechargeable battery', 115590.00, 28, '', 'black', NULL, 0, NULL, NULL, 1, 0, NULL, 0, 0, '2025-04-14 23:35:23', NULL),
(22, 160, 38, 'Microsoft Xbox One S One X Wireless Bluetooth Controller- 1708 Model + Charge Kit - White3.jpg', 'Offers wireless gaming convenience with a rechargeable battery', 115590.00, 30, '', 'white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:36:08', NULL),
(23, 160, 41, 'Mutlifunctional Cooling Stand Vertical Charging Dock Station For PS5 Consoles PS5 Controller3.jpg', 'Positions your PS5, cools it with built-in fans, and charges up to two controllers simultaneously', 50000.00, 30, '', 'white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:40:59', NULL),
(24, 160, 41, 'Mutlifunctional Cooling Stand Vertical Charging Dock Station For PS5 Consoles PS5 Controller3.jpg', 'Offers precise motion sensing and vibration feedback for immersive gaming experiences', 9900.00, 30, '', 'bl', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:42:39', NULL),
(25, 160, 41, 'Sony PLAYSTATON PS3 DUAL SHOCK 3 WIRELESS PAD CONTROLLER - Black2.jpg', 'Offers precise motion sensing and vibration feedback for immersive gaming experiences', 9900.00, 30, '', 'black, blue', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:43:44', NULL),
(26, 160, 41, 'Sony PLAYSTATON PS3 DUAL SHOCK 3 WIRELESS PAD CONTROLLER - Black2.jpg', 'Offers precise motion sensing and vibration feedback for immersive gaming experiences', 9900.00, 30, '', 'black, blue', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:44:33', NULL),
(27, 160, 41, 'Sony PS5 Controller- DualSense Wireless Pad- PlayStation 5- Black5.jpg', 'Offers immersive gaming with haptic feedback, adaptive triggers, and a built-in microphone', 125500.00, 30, '', 'black, white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:46:32', NULL),
(28, 160, 41, 'Sony PS5 Controller- DualSense Wireless Pad- PlayStation 5- White5.jpg', 'Offers immersive gaming with haptic feedback, adaptive triggers, and a built-in microphone', 125500.00, 30, '', 'black, white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:47:14', NULL),
(29, 159, 36, 'RESPAWN FLEXX Mesh Gaming Chair with Lumbar Support5.jpg', 'An ergonomic high-back chair designed for comfort during extended gaming or office sessions', 289000.00, 30, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-14 23:51:18', NULL),
(30, 161, 34, 'Razer Kraken Essential X Gaming Headset', 'Delivers immersive 7.1 surround sound, ultra-light comfort, and crystal-clear communication for gamers', 71200.00, 30, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 00:00:56', NULL),
(31, 150, 25, 'Nintendo Switch OLED NINTENDO SWITCH (WHITE)2.jpg', 'Offers a stunning 7-inch OLED display, enhanced audio, and 64GB of storage for an immersive gaming experience', 485500.00, 28, '', 'white', NULL, 0, NULL, NULL, 11, 0, NULL, 0, 0, '2025-04-15 00:08:35', NULL),
(32, 166, 41, 'Sony PlayStation 5 Slim (PS5 Slim) Console 1TB2.jpg', 'A compact and powerful gaming system featuring a 1TB SSD for ultra-fast load times and immersive 3D audio', 870000.00, 30, '', 'white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 00:11:25', NULL),
(33, 84, 35, 'Realme Note 505.jpg', 'An affordable smartphone offering a 6.74-inch HD+ IPS LCD display with a 90Hz refresh rate, powered by the Unisoc Tiger T612 chipset', 40050.00, 30, '', 'black', NULL, 0, NULL, NULL, 2, 0, NULL, 0, 0, '2025-04-15 00:15:22', NULL),
(34, 84, 39, 'XIAOMI Redmi 14C 6.88\'5.jpg', 'A budget-friendly smartphone featuring a large 6.88-inch display, a 50MP AI dual rear camera, and a 13MP front camera', 170000.00, 30, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 00:18:52', NULL),
(35, 84, 35, 'TiLECC Android 12 7 Inch Kid Tablet Dual Camera5.jpg', 'A child-friendly device featuring a 7-inch display, dual camerasfor educational and entertainment purposes', 69998.98, 30, '', 'blue', NULL, 0, NULL, NULL, 1, 0, NULL, 0, 0, '2025-04-15 00:21:46', NULL),
(36, 87, 27, 'Hisense 43 Inches LED HD TV (43A5200) - Black +1 Year Warranty5.jpg', 'A Full HD television offering a 43-inch screen with a resolution of 1920 x 1080 pixels', 278200.00, 30, '', 'black', NULL, 0, NULL, NULL, 1, 0, NULL, 0, 0, '2025-04-15 00:24:46', NULL),
(37, 87, 39, 'Untitled-design-10-9.png', 'A Full HD television offering a 43-inch screen with a resolution of 1920 x 1080 pixels', 93500.00, 30, '', 'black', NULL, 0, NULL, NULL, 1, 0, NULL, 0, 0, '2025-04-15 00:31:33', NULL),
(38, 20, 7, '2024 Men\'s Casual Shoes Popular Colour Design5.jpg', 'A brown comfortable casual shoe for your everyday walk about', 40000.00, 94, '', 'brown', NULL, 0, NULL, NULL, 11, 0, NULL, 0, 0, '2025-04-15 00:37:56', NULL),
(39, 20, 7, 'Men\'s Athletic Casual Shoe4.jpg', 'A black comfortable casual shoe for your sports', 30000.00, 95, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 00:39:30', NULL),
(40, 21, 19, 'Ladies Vintage Sexy Gown Office Birthday Party Dresses5.jpg', 'Ladies Vintage Sexy Gown Office Birthday Party Dresses', 10000.00, 95, '', 'white', NULL, 0, NULL, NULL, 1, 0, NULL, 0, 0, '2025-04-15 00:41:36', NULL),
(41, 21, 19, 'Low Heeled Slippers5.jpg', 'A low heeled slippers to easy wear and wash', 5000.00, 95, '', 'blue', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 00:44:45', NULL),
(42, 21, 19, 'Mateamoda Women Shoes Sandals4.jpg', 'A shoe sandals for women with quality taste in footwears', 5000.00, 95, '', 'brown', NULL, 0, NULL, NULL, 3, 0, NULL, 0, 0, '2025-04-15 00:46:39', NULL),
(43, 23, 16, 'Mateamoda Women Shoes Sandals4.jpg', 'A renowned triple-distilled blended Irish whiskey, celebrated for its smooth and balanced flavor profile', 24000.00, 94, '', 'green', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 00:48:54', NULL),
(44, 112, 45, 'Hisense 1HP Split Copper Inverter Air Conditioner (AS09DK) - White With One Year Warranty3.jpg', 'High-performance cooling unit designed for energy efficiency and durability.', 380000.00, 56, '', 'white', NULL, 0, NULL, NULL, 16, 0, NULL, 0, 0, '2025-04-15 00:59:18', NULL),
(45, 113, 45, 'Iwin Mini Rechargeable Desktop Fan-(8038-A)G4.jpg', 'A compact, portable fan designed for personal cooling needs', 8900.00, 56, '', 'green', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 01:02:21', NULL),
(46, 113, 21, 'th.jpeg', 'A versatile and energy-efficient fan designed for both indoor and outdoor use', 41039.00, 56, '', 'white', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 01:05:27', NULL),
(47, 113, 23, 'Nexus 18 Inch Standing Fan (NX-SF5400B)3.jpg', 'A high-performance fan designed to provide efficient and quiet cooling for your home or office', 28947.00, 56, '', 'white', NULL, 0, NULL, NULL, 1, 0, NULL, 0, 0, '2025-04-15 01:08:12', NULL),
(48, 114, 23, 'Nexus 87 Litres Double Door Fridge (NX-130)', 'A compact refrigerator designed to efficiently preserve your food and beverages', 220375.00, 56, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 01:11:12', NULL),
(49, 137, 5, 'Binatone Dry Iron (Di1255) + 2 Years Warranty4.jpg', 'A sleek and efficient appliance designed to make your ironing tasks easier', 17990.00, 56, '', 'black', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 01:13:51', NULL),
(50, 137, 32, 'Philips Classic Dry Iron (HD1172)', 'A compact and efficient appliance designed for everyday ironing needs', 19800.00, 54, '', 'grey', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 01:17:24', NULL),
(51, 137, 45, 'Electric Iron Multifunctional Dry Ironing - Black5.jpg', 'A compact and efficient appliance designed for everyday ironing needs', 20800.00, 56, '', 'grey', NULL, 0, NULL, NULL, 0, 0, NULL, 0, 0, '2025-04-15 01:18:59', NULL),
(52, 23, 15, 'Jameson black barrel 70cl', 'A premium Irish whiskey known for its rich and smooth flavor profile', 35500.00, 54, '', 'black', NULL, 0, NULL, NULL, 6, 0, NULL, 0, 0, '2025-04-15 01:28:52', NULL),
(53, 138, 45, 'Hisense 7.5kg Twin Tub Washing Machine - (WSQB 753 (JF)4.jpg', 'Sample Description', 325200.00, 58, 'L', 'blue, red, orange', '0', 0, NULL, NULL, 4, 0, 'Summer', 1, 1, '2025-04-24 15:12:07', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `product_images`
--

CREATE TABLE `product_images` (
  `imageId` int(11) NOT NULL,
  `productId` int(11) DEFAULT NULL,
  `imageURL` varchar(255) DEFAULT NULL,
  `isMain` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `recently_viewed`
--

CREATE TABLE `recently_viewed` (
  `viewId` int(11) NOT NULL,
  `userId` int(11) DEFAULT NULL,
  `productId` int(11) DEFAULT NULL,
  `viewedAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `recently_viewed`
--

INSERT INTO `recently_viewed` (`viewId`, `userId`, `productId`, `viewedAt`) VALUES
(1, 1, 2, '2025-04-18 01:54:33'),
(2, 1, 2, '2025-04-18 01:55:01'),
(3, 1, 2, '2025-04-18 01:55:41'),
(4, 1, 1, '2025-04-18 08:49:36'),
(5, 1, 3, '2025-04-18 09:00:18'),
(6, 1, 38, '2025-04-18 11:58:41'),
(7, 1, 15, '2025-04-18 11:59:36'),
(8, 1, 40, '2025-04-18 12:00:09'),
(9, 1, 42, '2025-04-18 16:47:19'),
(10, 1, 42, '2025-04-18 16:47:22'),
(11, 1, 42, '2025-04-18 16:47:23'),
(12, 1, 15, '2025-04-18 16:51:49'),
(13, 1, 15, '2025-04-18 16:51:52'),
(14, 1, 15, '2025-04-18 16:51:53'),
(15, 1, 10, '2025-04-19 01:37:55'),
(16, 1, 6, '2025-04-19 01:52:52'),
(17, 1, 6, '2025-04-19 01:58:05'),
(18, 1, 7, '2025-04-19 01:59:51'),
(19, 1, 7, '2025-04-19 02:04:25'),
(20, 1, 7, '2025-04-19 02:06:19'),
(21, 1, 7, '2025-04-19 02:07:16'),
(22, 1, 31, '2025-04-19 02:07:35'),
(23, 1, 31, '2025-04-19 02:07:39'),
(24, 1, 31, '2025-04-19 02:07:39'),
(25, 1, 31, '2025-04-19 02:11:48'),
(26, 1, 31, '2025-04-19 02:21:20'),
(27, 1, 31, '2025-04-19 02:23:19'),
(28, 1, 31, '2025-04-19 02:33:51'),
(29, 1, 31, '2025-04-19 02:45:18'),
(30, 1, 31, '2025-04-19 02:46:07'),
(31, 1, 7, '2025-04-19 06:47:12'),
(32, 1, 7, '2025-04-19 06:48:02'),
(33, 1, 7, '2025-04-19 07:09:03'),
(34, 1, 7, '2025-04-19 07:09:32'),
(35, 1, 7, '2025-04-19 07:10:47'),
(36, 1, 7, '2025-04-19 07:15:04'),
(37, 1, 7, '2025-04-19 07:16:18'),
(38, 1, 36, '2025-04-19 08:10:34'),
(39, 1, 3, '2025-04-19 11:48:30'),
(40, 1, 6, '2025-04-19 11:48:47'),
(41, 1, 52, '2025-04-19 22:47:27'),
(42, 1, 52, '2025-04-19 22:47:41'),
(43, 1, 52, '2025-04-19 22:49:45'),
(44, 1, 52, '2025-04-19 22:50:00'),
(45, 1, 52, '2025-04-19 22:53:52'),
(46, 1, 3, '2025-04-19 23:39:54'),
(47, 1, 16, '2025-04-20 07:52:06'),
(48, 1, 16, '2025-04-20 07:53:36'),
(49, 1, 2, '2025-04-20 09:16:10'),
(50, 1, 38, '2025-04-20 10:28:50'),
(51, 1, 38, '2025-04-20 10:31:12'),
(52, 1, 38, '2025-04-20 10:33:13'),
(53, 1, 38, '2025-04-20 10:33:26'),
(54, 1, 38, '2025-04-20 10:35:52'),
(55, 1, 38, '2025-04-20 10:41:22'),
(56, 1, 38, '2025-04-20 10:43:00'),
(57, 1, 38, '2025-04-20 10:44:49'),
(58, 1, 38, '2025-04-20 11:20:48'),
(59, 1, 10, '2025-04-20 12:39:42'),
(60, 1, 14, '2025-04-20 12:40:06'),
(61, 1, 14, '2025-04-20 12:41:18'),
(62, 1, 14, '2025-04-20 12:41:37'),
(63, 1, 15, '2025-04-20 12:41:51'),
(64, 1, 16, '2025-04-20 12:42:23'),
(65, 1, 38, '2025-04-20 12:43:51'),
(66, 1, 6, '2025-04-20 12:44:47'),
(67, 1, 6, '2025-04-20 12:51:50'),
(68, 1, 6, '2025-04-20 14:55:11'),
(69, 1, 10, '2025-04-20 14:57:46'),
(70, 1, 10, '2025-04-20 15:00:48'),
(71, 1, 10, '2025-04-20 15:02:50'),
(72, 1, 10, '2025-04-20 15:03:24'),
(73, 1, 10, '2025-04-20 15:03:50'),
(74, 1, 10, '2025-04-20 15:04:53'),
(75, 1, 15, '2025-04-20 15:06:38'),
(76, 1, 15, '2025-04-20 15:08:09'),
(77, 1, 15, '2025-04-20 15:08:39'),
(78, 1, 15, '2025-04-20 15:09:42'),
(79, 1, 15, '2025-04-20 15:14:51'),
(80, 1, 6, '2025-04-20 15:25:00'),
(81, 1, 6, '2025-04-20 15:28:02'),
(82, 1, 10, '2025-04-20 15:33:22'),
(83, 1, 10, '2025-04-20 15:33:47'),
(84, 1, 10, '2025-04-20 15:40:17'),
(85, 1, 10, '2025-04-20 15:42:19'),
(86, 1, 10, '2025-04-20 15:42:29'),
(87, 1, 10, '2025-04-20 15:42:56'),
(88, 1, 10, '2025-04-20 15:43:32'),
(89, 1, 10, '2025-04-20 15:44:48'),
(90, 1, 10, '2025-04-20 15:45:52'),
(91, 1, 10, '2025-04-20 15:46:09'),
(92, 1, 10, '2025-04-20 15:50:15'),
(93, 1, 10, '2025-04-20 15:51:47'),
(94, 1, 35, '2025-04-20 16:03:43'),
(95, 1, 33, '2025-04-20 16:36:46'),
(96, 1, 37, '2025-04-20 21:51:34'),
(97, 1, 6, '2025-04-20 21:56:33'),
(98, 1, 1, '2025-04-20 21:59:20'),
(99, 1, 1, '2025-04-20 22:05:27'),
(100, 1, 16, '2025-04-21 07:31:49'),
(101, 1, 31, '2025-04-21 07:50:37'),
(102, 1, 16, '2025-04-21 10:57:36'),
(103, 1, 7, '2025-04-22 05:35:27'),
(104, 1, 2, '2025-04-24 09:43:14'),
(105, 1, 33, '2025-04-24 09:48:48'),
(106, 1, 53, '2025-04-24 15:12:44'),
(107, 1, 6, '2025-05-16 11:52:13'),
(108, 1, 6, '2025-05-16 11:53:01'),
(109, 1, 2, '2025-05-16 11:53:48'),
(110, 1, 2, '2025-05-16 11:54:32'),
(111, 1, 6, '2025-05-16 12:10:50'),
(112, 1, 7, '2025-05-16 23:30:13'),
(113, 1, 6, '2025-08-19 16:31:26'),
(114, 1, 6, '2025-08-19 16:56:53'),
(115, 1, 6, '2025-08-19 17:11:39'),
(116, 1, 6, '2025-08-19 18:13:40'),
(117, 1, 8, '2025-08-20 00:14:17'),
(118, 1, 52, '2025-08-20 00:21:20'),
(119, 1, 53, '2025-08-20 01:17:39'),
(120, 1, 21, '2025-08-22 06:43:02'),
(121, 1, 6, '2025-08-26 13:57:55'),
(122, 1, 3, '2025-08-26 18:01:17'),
(123, 1, 31, '2025-08-26 19:50:48'),
(124, 1, 44, '2025-08-26 20:51:08'),
(125, 1, 44, '2025-08-26 20:53:52'),
(126, 1, 44, '2025-08-26 20:54:06'),
(127, 1, 44, '2025-08-26 20:54:25'),
(128, 1, 44, '2025-08-26 20:54:43'),
(129, 1, 44, '2025-08-26 20:56:22'),
(130, 1, 44, '2025-08-26 20:56:45'),
(131, 1, 44, '2025-08-26 21:00:21'),
(132, 1, 44, '2025-08-26 21:01:53'),
(133, 1, 44, '2025-08-26 21:05:54'),
(134, 1, 44, '2025-08-26 21:10:01'),
(135, 1, 44, '2025-08-26 21:17:22'),
(136, 1, 44, '2025-08-26 21:18:32'),
(137, 1, 44, '2025-08-26 21:37:16'),
(138, 1, 44, '2025-08-26 21:38:27'),
(139, 1, 7, '2025-08-29 00:00:13'),
(140, 1, 53, '2025-08-30 17:25:23'),
(141, 1, 6, '2025-08-31 19:53:52'),
(142, 1, 44, '2025-09-02 08:33:44'),
(143, 1, 47, '2025-09-02 08:34:41'),
(144, 1, 53, '2025-09-20 07:46:06'),
(145, 1, 7, '2025-09-20 07:48:11');

-- --------------------------------------------------------

--
-- Table structure for table `refunds`
--

CREATE TABLE `refunds` (
  `id` int(11) NOT NULL,
  `orderId` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `reason` text NOT NULL,
  `processedBy` int(11) NOT NULL,
  `status` varchar(50) NOT NULL,
  `refundId` varchar(255) DEFAULT NULL,
  `refundMethod` varchar(50) NOT NULL,
  `refundType` varchar(50) NOT NULL,
  `createdAt` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `reviews`
--

CREATE TABLE `reviews` (
  `reviewId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `productId` int(11) NOT NULL,
  `rating` int(11) NOT NULL CHECK (`rating` between 1 and 5),
  `comment` text DEFAULT NULL,
  `createdAt` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `reviews`
--

INSERT INTO `reviews` (`reviewId`, `userId`, `productId`, `rating`, `comment`, `createdAt`) VALUES
(1, 1, 44, 5, 'Good product. You should use it sometimes.', '2025-08-26 22:18:16');

-- --------------------------------------------------------

--
-- Table structure for table `role_permissions`
--

CREATE TABLE `role_permissions` (
  `role` enum('superadmin','admin','editor','viewer','customer_support','marketing_manager','sales_manager','developer','finance_manager','content_creator') NOT NULL,
  `permissionId` int(11) NOT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `role_permissions`
--

INSERT INTO `role_permissions` (`role`, `permissionId`, `createdAt`) VALUES
('superadmin', 1, '2025-08-22 09:48:23'),
('superadmin', 2, '2025-08-22 09:48:23'),
('superadmin', 3, '2025-08-22 09:48:23'),
('superadmin', 4, '2025-08-22 09:48:23'),
('superadmin', 5, '2025-08-22 09:48:23'),
('superadmin', 6, '2025-08-22 09:48:23'),
('superadmin', 7, '2025-08-22 09:48:23'),
('superadmin', 8, '2025-08-22 09:48:23'),
('superadmin', 9, '2025-08-22 09:48:23'),
('superadmin', 10, '2025-08-22 09:48:23'),
('superadmin', 11, '2025-08-22 09:48:23'),
('superadmin', 12, '2025-08-22 09:48:23'),
('superadmin', 13, '2025-08-22 09:48:23'),
('superadmin', 14, '2025-08-22 09:48:23'),
('superadmin', 15, '2025-08-22 09:48:23'),
('superadmin', 16, '2025-08-22 09:48:23'),
('superadmin', 17, '2025-08-22 09:48:23'),
('superadmin', 18, '2025-08-22 09:48:23'),
('superadmin', 19, '2025-08-22 09:48:23'),
('superadmin', 20, '2025-08-22 09:48:23'),
('superadmin', 21, '2025-08-22 09:48:23'),
('superadmin', 22, '2025-08-22 09:48:23'),
('superadmin', 23, '2025-08-22 09:48:23'),
('superadmin', 24, '2025-08-22 09:48:23'),
('superadmin', 25, '2025-08-22 09:48:23'),
('superadmin', 26, '2025-08-22 09:48:23'),
('superadmin', 27, '2025-08-22 09:48:23'),
('superadmin', 28, '2025-08-22 09:48:23'),
('superadmin', 29, '2025-08-22 09:48:23'),
('superadmin', 30, '2025-08-22 09:48:23'),
('superadmin', 31, '2025-08-22 09:48:23'),
('admin', 6, '2025-08-22 09:48:28'),
('admin', 7, '2025-08-22 09:48:28'),
('admin', 10, '2025-08-22 09:48:28'),
('admin', 19, '2025-08-22 09:48:28'),
('admin', 20, '2025-08-22 09:48:28'),
('admin', 23, '2025-08-22 09:48:28'),
('admin', 24, '2025-08-22 09:48:28'),
('admin', 25, '2025-08-22 09:48:28'),
('admin', 26, '2025-08-22 09:48:28'),
('admin', 31, '2025-08-22 09:48:28'),
('editor', 15, '2025-08-22 09:48:43'),
('editor', 16, '2025-08-22 09:48:43'),
('editor', 17, '2025-08-22 09:48:43'),
('editor', 18, '2025-08-22 09:48:43'),
('editor', 30, '2025-08-22 09:48:43'),
('viewer', 7, '2025-08-22 09:48:50'),
('viewer', 19, '2025-08-22 09:48:50'),
('viewer', 20, '2025-08-22 09:48:50'),
('viewer', 28, '2025-08-22 09:48:50'),
('customer_support', 11, '2025-08-22 09:49:05'),
('customer_support', 22, '2025-08-22 09:49:05'),
('customer_support', 29, '2025-08-22 09:49:05'),
('marketing_manager', 12, '2025-08-22 09:49:10'),
('marketing_manager', 21, '2025-08-22 09:49:10'),
('marketing_manager', 25, '2025-08-22 09:49:10'),
('marketing_manager', 26, '2025-08-22 09:49:10'),
('sales_manager', 10, '2025-08-22 09:49:25'),
('sales_manager', 19, '2025-08-22 09:49:25'),
('sales_manager', 20, '2025-08-22 09:49:25'),
('developer', 7, '2025-08-22 09:49:32'),
('developer', 13, '2025-08-22 09:49:32'),
('developer', 27, '2025-08-22 09:49:32'),
('finance_manager', 4, '2025-08-22 09:49:39'),
('finance_manager', 14, '2025-08-22 09:49:39'),
('finance_manager', 20, '2025-08-22 09:49:39'),
('content_creator', 15, '2025-08-22 09:49:44'),
('content_creator', 16, '2025-08-22 09:49:44'),
('content_creator', 30, '2025-08-22 09:49:44');

-- --------------------------------------------------------

--
-- Table structure for table `security_questions`
--

CREATE TABLE `security_questions` (
  `questionId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `question` varchar(255) NOT NULL,
  `answer` varchar(255) NOT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `security_questions`
--

INSERT INTO `security_questions` (`questionId`, `userId`, `question`, `answer`, `createdAt`) VALUES
(1, 1, 'What is your mother\'s maiden name?', '+1KynD2/zyItSAU+LNkbjA==', '2025-08-21 09:43:17'),
(2, 1, 'What is your favorite movie?', 'HSmXbg1wkXJ1kFllI14KRQ==', '2025-08-21 09:43:18');

-- --------------------------------------------------------

--
-- Table structure for table `shipping_addresses`
--

CREATE TABLE `shipping_addresses` (
  `addressId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `shippingAddressLine1` varchar(255) NOT NULL,
  `shippingAddressLine2` varchar(255) DEFAULT NULL,
  `shippingCity` varchar(100) NOT NULL,
  `shippingZip` varchar(20) NOT NULL,
  `shippingCountry` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `shipping_addresses`
--

INSERT INTO `shipping_addresses` (`addressId`, `userId`, `shippingAddressLine1`, `shippingAddressLine2`, `shippingCity`, `shippingZip`, `shippingCountry`) VALUES
(1, 1, 'Bwari Area Council,Abuja.', '', 'Abuja', '901101', 'Nigeria');

-- --------------------------------------------------------

--
-- Table structure for table `tickets`
--

CREATE TABLE `tickets` (
  `ticketId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `adminId` int(11) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `status` enum('Pending','Opened','Closed') NOT NULL DEFAULT 'Pending',
  `priority` enum('Low','Medium','High','Urgent') NOT NULL DEFAULT 'Medium',
  `department` varchar(100) DEFAULT NULL,
  `createdAt` datetime NOT NULL DEFAULT current_timestamp(),
  `updatedAt` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `category` varchar(100) DEFAULT NULL,
  `assignedTo` int(11) DEFAULT NULL,
  `resolution` text DEFAULT NULL,
  `archived` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `tickets`
--

INSERT INTO `tickets` (`ticketId`, `userId`, `adminId`, `subject`, `status`, `priority`, `department`, `createdAt`, `updatedAt`, `category`, `assignedTo`, `resolution`, `archived`) VALUES
(1, 1, NULL, 'Test the Ticket System', 'Pending', 'Medium', 'Support', '2025-08-24 15:38:18', '2025-08-24 15:38:18', NULL, NULL, NULL, NULL),
(2, 1, 5, 'Test the Ticket System', 'Opened', 'Medium', NULL, '2025-08-28 07:02:11', '2025-08-28 21:17:17', 'Order Issue', NULL, NULL, 0);

-- --------------------------------------------------------

--
-- Table structure for table `ticket_feedback`
--

CREATE TABLE `ticket_feedback` (
  `feedbackId` int(11) NOT NULL,
  `ticketId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `rating` int(11) NOT NULL CHECK (`rating` between 1 and 5),
  `comment` text DEFAULT NULL,
  `createdAt` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `ticket_messages`
--

CREATE TABLE `ticket_messages` (
  `messageId` int(11) NOT NULL,
  `ticketId` int(11) NOT NULL,
  `senderId` int(11) NOT NULL,
  `senderType` enum('user','admin') NOT NULL,
  `message` text NOT NULL,
  `isRead` tinyint(1) NOT NULL DEFAULT 0,
  `createdAt` datetime DEFAULT current_timestamp(),
  `files` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`files`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ticket_messages`
--

INSERT INTO `ticket_messages` (`messageId`, `ticketId`, `senderId`, `senderType`, `message`, `isRead`, `createdAt`, `files`) VALUES
(1, 1, 1, 'user', 'I have an issue with my order.', 0, '2025-05-13 20:26:38', NULL),
(3, 2, 1, 'user', 'This is only a description', 0, '2025-08-28 07:02:12', NULL),
(4, 2, 1, 'user', 'Can\'t do shit bro, your money\'s gone for good. Bye bitch.', 0, '2025-08-29 00:30:18', NULL),
(5, 2, 1, 'user', 'Okay im back', 0, '2025-08-29 00:36:05', NULL),
(6, 2, 1, 'user', '', 0, '2025-08-29 00:37:56', '[\"uploads\\/tickets\\/2_1756424276_0.png\"]'),
(7, 2, 2, 'admin', 'Could you please provide more details?', 1, '2025-05-13 20:26:38', NULL),
(8, 2, 1, 'user', 'Can you please look it up please?', 0, '2025-08-29 12:12:39', NULL),
(9, 2, 1, 'user', 'Hello', 0, '2025-09-01 16:41:08', NULL),
(10, 2, 1, 'user', 'Hello', 0, '2025-09-01 16:43:41', NULL),
(11, 2, 1, 'user', '', 0, '2025-09-02 10:32:15', '[\"..\\/..\\/public\\/uploads\\/tickets\\/2_1756805535_0.jpeg\"]'),
(12, 2, 1, 'user', 'Testing 1', 0, '2025-09-03 15:27:06', NULL),
(13, 2, 1, 'user', 'Testing 2', 0, '2025-09-04 09:11:13', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `ticket_time_tracking`
--

CREATE TABLE `ticket_time_tracking` (
  `trackingId` int(11) NOT NULL,
  `ticketId` int(11) NOT NULL,
  `adminId` int(11) NOT NULL,
  `startTime` datetime NOT NULL,
  `endTime` datetime DEFAULT NULL,
  `duration` int(11) DEFAULT 0,
  `status` enum('running','paused','stopped') NOT NULL DEFAULT 'stopped',
  `createdAt` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `ticket_time_tracking`
--

INSERT INTO `ticket_time_tracking` (`trackingId`, `ticketId`, `adminId`, `startTime`, `endTime`, `duration`, `status`, `createdAt`) VALUES
(1, 2, 1, '2025-09-05 00:28:44', '2025-09-05 00:18:44', 7788, 'running', '2025-09-04 09:16:44');

-- --------------------------------------------------------

--
-- Table structure for table `traffic_logs`
--

CREATE TABLE `traffic_logs` (
  `logId` int(11) NOT NULL,
  `userId` int(11) DEFAULT NULL,
  `source` varchar(50) NOT NULL,
  `visits` int(10) UNSIGNED DEFAULT 0,
  `page` varchar(255) DEFAULT NULL,
  `date` date NOT NULL,
  `campaign` varchar(50) DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `traffic_logs`
--

INSERT INTO `traffic_logs` (`logId`, `userId`, `source`, `visits`, `page`, `date`, `campaign`, `createdAt`) VALUES
(1, NULL, 'localhost', 1, NULL, '2025-08-24', NULL, '2025-08-24 06:28:12'),
(2, NULL, 'localhost', 1, NULL, '2025-08-24', NULL, '2025-08-24 06:33:47'),
(3, NULL, 'localhost', 1, NULL, '2025-08-24', NULL, '2025-08-24 11:05:24'),
(4, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 13:57:54'),
(5, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 14:32:34'),
(6, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 14:33:44'),
(7, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 17:38:39'),
(8, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:01:15'),
(9, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:10:24'),
(10, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:19:17'),
(11, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:19:22'),
(12, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:19:23'),
(13, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:19:25'),
(14, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:19:27'),
(15, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:24:58'),
(16, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:26:54'),
(17, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:29:13'),
(18, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 18:29:26'),
(19, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 19:50:48'),
(20, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:51:07'),
(21, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:53:51'),
(22, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:54:06'),
(23, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:54:24'),
(24, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:54:39'),
(25, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:56:21'),
(26, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 20:56:39'),
(27, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:00:19'),
(28, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:01:53'),
(29, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:05:52'),
(30, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:10:00'),
(31, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:17:07'),
(32, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:18:28'),
(33, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:37:14'),
(34, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:38:14'),
(35, NULL, 'localhost', 1, NULL, '2025-08-26', NULL, '2025-08-26 21:46:31'),
(36, NULL, 'localhost', 1, NULL, '2025-08-27', NULL, '2025-08-27 08:31:29'),
(37, NULL, 'localhost', 1, NULL, '2025-08-27', NULL, '2025-08-27 09:35:18'),
(38, NULL, 'localhost', 1, NULL, '2025-08-27', NULL, '2025-08-27 10:11:14'),
(39, NULL, 'localhost', 1, NULL, '2025-08-27', NULL, '2025-08-27 10:47:00'),
(40, NULL, 'localhost', 1, NULL, '2025-08-27', NULL, '2025-08-27 11:56:36'),
(41, NULL, 'localhost', 1, NULL, '2025-08-27', NULL, '2025-08-27 12:19:08'),
(42, NULL, 'localhost', 1, NULL, '2025-08-28', NULL, '2025-08-28 05:52:26'),
(43, NULL, 'localhost', 1, NULL, '2025-08-28', NULL, '2025-08-28 20:11:29'),
(44, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-28 23:59:11'),
(45, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-28 23:59:13'),
(46, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-28 23:59:21'),
(47, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-28 23:59:33'),
(48, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 00:00:12'),
(49, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 00:00:34'),
(50, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 00:00:38'),
(51, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 00:07:50'),
(52, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:09:06'),
(53, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:09:12'),
(54, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:11:45'),
(55, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:11:55'),
(56, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:11:59'),
(57, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:18:26'),
(58, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:18:32'),
(59, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:19:53'),
(60, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:22:25'),
(61, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:23:31'),
(62, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:23:43'),
(63, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 08:53:38'),
(64, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 09:47:26'),
(65, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 12:34:14'),
(66, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 12:40:56'),
(67, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 12:41:53'),
(68, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:26:42'),
(69, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:27:25'),
(70, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:27:32'),
(71, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:27:38'),
(72, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:27:44'),
(73, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:27:48'),
(74, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:30:02'),
(75, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:30:06'),
(76, NULL, 'localhost', 1, NULL, '2025-08-29', NULL, '2025-08-29 21:30:11'),
(77, NULL, 'localhost', 1, NULL, '2025-08-30', NULL, '2025-08-30 15:50:32'),
(78, NULL, 'localhost', 1, NULL, '2025-08-30', NULL, '2025-08-30 15:52:18'),
(79, NULL, 'localhost', 1, NULL, '2025-08-30', NULL, '2025-08-30 17:25:22'),
(80, NULL, 'localhost', 1, NULL, '2025-08-30', NULL, '2025-08-30 17:29:24'),
(81, NULL, 'localhost', 1, NULL, '2025-08-30', NULL, '2025-08-30 17:29:31'),
(82, NULL, 'localhost', 1, NULL, '2025-08-30', NULL, '2025-08-30 17:29:44'),
(83, NULL, 'localhost', 1, NULL, '2025-08-31', NULL, '2025-08-31 19:50:14'),
(84, NULL, 'localhost', 1, NULL, '2025-08-31', NULL, '2025-08-31 19:50:42'),
(85, NULL, 'localhost', 1, NULL, '2025-08-31', NULL, '2025-08-31 19:52:06'),
(86, NULL, 'localhost', 1, NULL, '2025-08-31', NULL, '2025-08-31 19:53:52'),
(87, NULL, 'localhost', 1, NULL, '2025-09-01', NULL, '2025-09-01 15:47:14'),
(88, NULL, 'localhost', 1, NULL, '2025-09-02', NULL, '2025-09-02 08:32:46'),
(89, NULL, 'localhost', 1, NULL, '2025-09-02', NULL, '2025-09-02 08:33:22'),
(90, NULL, 'localhost', 1, NULL, '2025-09-02', NULL, '2025-09-02 08:34:38'),
(91, NULL, 'localhost', 1, NULL, '2025-09-02', NULL, '2025-09-02 09:37:38'),
(92, NULL, 'localhost', 1, NULL, '2025-09-05', NULL, '2025-09-04 23:29:59'),
(93, NULL, 'localhost', 1, NULL, '2025-09-05', NULL, '2025-09-04 23:30:17'),
(94, NULL, 'localhost', 1, NULL, '2025-09-20', NULL, '2025-09-20 07:44:21'),
(95, NULL, 'localhost', 1, NULL, '2025-09-20', NULL, '2025-09-20 07:46:06'),
(96, NULL, 'localhost', 1, NULL, '2025-09-20', NULL, '2025-09-20 07:48:11');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `userId` int(11) NOT NULL,
  `userName` varchar(50) NOT NULL,
  `firstName` varchar(50) NOT NULL,
  `lastName` varchar(50) NOT NULL,
  `email` varchar(100) NOT NULL,
  `phoneNumber` varchar(15) NOT NULL,
  `bio` text DEFAULT NULL,
  `password` varchar(255) NOT NULL,
  `country` varchar(50) DEFAULT NULL,
  `emailNotifications` tinyint(1) DEFAULT 1,
  `pushNotifications` tinyint(1) DEFAULT 1,
  `smsNotifications` tinyint(1) DEFAULT 0,
  `promoNotifications` tinyint(1) DEFAULT 1,
  `doNotDisturb` tinyint(1) DEFAULT 0,
  `pushToken` varchar(20) DEFAULT NULL,
  `twoFactorEnabled` tinyint(1) DEFAULT 0,
  `twoFactorSecret` varchar(255) DEFAULT NULL,
  `userImage` varchar(255) NOT NULL DEFAULT '/public/assets/images/default-user.png',
  `lastActive` timestamp NULL DEFAULT NULL,
  `passwordUpdatedAt` timestamp NULL DEFAULT NULL,
  `createdAt` timestamp NOT NULL DEFAULT current_timestamp(),
  `deletedAt` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`userId`, `userName`, `firstName`, `lastName`, `email`, `phoneNumber`, `bio`, `password`, `country`, `emailNotifications`, `pushNotifications`, `smsNotifications`, `promoNotifications`, `doNotDisturb`, `pushToken`, `twoFactorEnabled`, `twoFactorSecret`, `userImage`, `lastActive`, `passwordUpdatedAt`, `createdAt`, `deletedAt`) VALUES
(1, 'Philip', 'Philip', 'Isah', 'isahphilip50@gmail.com', '09013643677', 'A web developer', '$2y$10$.bX.9A1tQVNfXt0zBClNKuk41JdVKaEIZSGLmuccc3MmjoSVmLfXW', 'Nigeria', 0, 0, 0, 1, 0, NULL, 1, 'BNDLVU4ALGZQGLEA', '/public/assets/images/default-user.png', '2025-08-28 06:06:56', '2025-08-21 12:41:54', '2025-08-15 19:18:50', NULL);

-- --------------------------------------------------------

--
-- Table structure for table `user_coupons`
--

CREATE TABLE `user_coupons` (
  `userId` int(11) NOT NULL,
  `couponId` int(11) NOT NULL,
  `saved_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `user_coupons`
--

INSERT INTO `user_coupons` (`userId`, `couponId`, `saved_at`) VALUES
(1, 1, '2025-04-12 21:42:25'),
(1, 2, '2025-04-12 21:42:25'),
(1, 3, '2025-04-12 21:42:25'),
(1, 4, '2025-04-12 21:42:25');

-- --------------------------------------------------------

--
-- Table structure for table `user_credits`
--

CREATE TABLE `user_credits` (
  `userId` int(11) NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `source` varchar(255) NOT NULL,
  `createdAt` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `addresses`
--
ALTER TABLE `addresses`
  ADD PRIMARY KEY (`addressId`),
  ADD KEY `idx_userId` (`userId`);

--
-- Indexes for table `admin`
--
ALTER TABLE `admin`
  ADD PRIMARY KEY (`adminId`),
  ADD UNIQUE KEY `email` (`email`);

--
-- Indexes for table `admin_billing`
--
ALTER TABLE `admin_billing`
  ADD PRIMARY KEY (`billingId`),
  ADD KEY `idx_adminId` (`adminId`);

--
-- Indexes for table `admin_notifications`
--
ALTER TABLE `admin_notifications`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_adminId` (`adminId`);

--
-- Indexes for table `admin_sessions`
--
ALTER TABLE `admin_sessions`
  ADD PRIMARY KEY (`sessionId`),
  ADD KEY `idx_sessionToken` (`sessionToken`),
  ADD KEY `idx_adminId` (`adminId`);

--
-- Indexes for table `admin_settings`
--
ALTER TABLE `admin_settings`
  ADD PRIMARY KEY (`settingId`),
  ADD KEY `idx_adminId` (`adminId`);

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`logId`),
  ADD KEY `idx_adminId` (`adminId`),
  ADD KEY `idx_audit_logs_resource` (`resource`);

--
-- Indexes for table `billing_addresses`
--
ALTER TABLE `billing_addresses`
  ADD PRIMARY KEY (`addressId`),
  ADD KEY `idx_userId` (`userId`);

--
-- Indexes for table `bookmarks`
--
ALTER TABLE `bookmarks`
  ADD PRIMARY KEY (`userId`,`productId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `brands`
--
ALTER TABLE `brands`
  ADD PRIMARY KEY (`brandId`);

--
-- Indexes for table `brand_reviews`
--
ALTER TABLE `brand_reviews`
  ADD PRIMARY KEY (`reviewId`),
  ADD KEY `idx_brandId` (`brandId`),
  ADD KEY `idx_userId` (`userId`);

--
-- Indexes for table `campaigns`
--
ALTER TABLE `campaigns`
  ADD PRIMARY KEY (`campaignId`);

--
-- Indexes for table `cart`
--
ALTER TABLE `cart`
  ADD PRIMARY KEY (`cartId`),
  ADD KEY `idx_userId` (`userId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `categories`
--
ALTER TABLE `categories`
  ADD PRIMARY KEY (`categoryId`),
  ADD KEY `idx_parentId` (`parentId`);

--
-- Indexes for table `conversion_funnel`
--
ALTER TABLE `conversion_funnel`
  ADD PRIMARY KEY (`funnelId`),
  ADD KEY `idx_userId` (`userId`);

--
-- Indexes for table `coupons`
--
ALTER TABLE `coupons`
  ADD PRIMARY KEY (`couponId`),
  ADD KEY `idx_brandId` (`brandId`);

--
-- Indexes for table `drivers`
--
ALTER TABLE `drivers`
  ADD PRIMARY KEY (`driverId`);

--
-- Indexes for table `driver_messages`
--
ALTER TABLE `driver_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `driverId` (`driverId`),
  ADD KEY `orderId` (`orderId`);

--
-- Indexes for table `faqs`
--
ALTER TABLE `faqs`
  ADD PRIMARY KEY (`faqId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `integrations`
--
ALTER TABLE `integrations`
  ADD PRIMARY KEY (`integrationId`),
  ADD UNIQUE KEY `name` (`name`);

--
-- Indexes for table `integration_settings`
--
ALTER TABLE `integration_settings`
  ADD PRIMARY KEY (`settingId`),
  ADD UNIQUE KEY `idx_integration_key` (`integrationId`,`key`);

--
-- Indexes for table `monthly_targets`
--
ALTER TABLE `monthly_targets`
  ADD PRIMARY KEY (`targetId`),
  ADD KEY `adminId` (`adminId`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`notificationId`),
  ADD KEY `idx_userId` (`userId`),
  ADD KEY `fk_notifications_ticketId` (`ticketId`),
  ADD KEY `idx_notifications_recipient` (`recipientId`,`recipientType`,`createdAt`);

--
-- Indexes for table `notification_queue`
--
ALTER TABLE `notification_queue`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_userId` (`userId`),
  ADD KEY `idx_notification_queue_status` (`status`,`createdAt`);

--
-- Indexes for table `orders`
--
ALTER TABLE `orders`
  ADD PRIMARY KEY (`orderId`),
  ADD KEY `idx_userId` (`userId`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_archived` (`archived`);

--
-- Indexes for table `order_driver`
--
ALTER TABLE `order_driver`
  ADD PRIMARY KEY (`orderId`,`driverId`),
  ADD KEY `idx_driverId` (`driverId`);

--
-- Indexes for table `order_items`
--
ALTER TABLE `order_items`
  ADD PRIMARY KEY (`orderItemId`),
  ADD KEY `idx_orderId` (`orderId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `order_tracking`
--
ALTER TABLE `order_tracking`
  ADD PRIMARY KEY (`trackingId`),
  ADD KEY `orderId` (`orderId`);

--
-- Indexes for table `payments`
--
ALTER TABLE `payments`
  ADD PRIMARY KEY (`paymentId`),
  ADD KEY `idx_orderId` (`orderId`);

--
-- Indexes for table `payment_methods`
--
ALTER TABLE `payment_methods`
  ADD PRIMARY KEY (`paymentId`),
  ADD KEY `idx_userId` (`userId`);

--
-- Indexes for table `permissions`
--
ALTER TABLE `permissions`
  ADD PRIMARY KEY (`permissionId`),
  ADD UNIQUE KEY `permissionName` (`permissionName`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`productId`),
  ADD KEY `idx_categoryId` (`categoryId`),
  ADD KEY `idx_brandId` (`brandId`);

--
-- Indexes for table `product_images`
--
ALTER TABLE `product_images`
  ADD PRIMARY KEY (`imageId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `recently_viewed`
--
ALTER TABLE `recently_viewed`
  ADD PRIMARY KEY (`viewId`),
  ADD KEY `idx_userId` (`userId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `refunds`
--
ALTER TABLE `refunds`
  ADD PRIMARY KEY (`id`),
  ADD KEY `orderId` (`orderId`),
  ADD KEY `processedBy` (`processedBy`);

--
-- Indexes for table `reviews`
--
ALTER TABLE `reviews`
  ADD PRIMARY KEY (`reviewId`),
  ADD KEY `idx_userId` (`userId`),
  ADD KEY `idx_productId` (`productId`);

--
-- Indexes for table `role_permissions`
--
ALTER TABLE `role_permissions`
  ADD PRIMARY KEY (`role`,`permissionId`),
  ADD KEY `permissionId` (`permissionId`);

--
-- Indexes for table `security_questions`
--
ALTER TABLE `security_questions`
  ADD PRIMARY KEY (`questionId`),
  ADD KEY `userId` (`userId`);

--
-- Indexes for table `shipping_addresses`
--
ALTER TABLE `shipping_addresses`
  ADD PRIMARY KEY (`addressId`),
  ADD KEY `idx_userId` (`userId`);

--
-- Indexes for table `tickets`
--
ALTER TABLE `tickets`
  ADD PRIMARY KEY (`ticketId`),
  ADD KEY `adminId` (`adminId`),
  ADD KEY `assignedTo` (`assignedTo`),
  ADD KEY `idx_status` (`status`),
  ADD KEY `idx_priority` (`priority`),
  ADD KEY `idx_createdAt` (`createdAt`),
  ADD KEY `idx_tickets_userId_updatedAt` (`userId`,`updatedAt`),
  ADD KEY `idx_tickets_ticketId_updatedAt` (`ticketId`,`updatedAt`);

--
-- Indexes for table `ticket_feedback`
--
ALTER TABLE `ticket_feedback`
  ADD PRIMARY KEY (`feedbackId`),
  ADD KEY `ticketId` (`ticketId`),
  ADD KEY `userId` (`userId`);

--
-- Indexes for table `ticket_messages`
--
ALTER TABLE `ticket_messages`
  ADD PRIMARY KEY (`messageId`),
  ADD KEY `idx_ticketId` (`ticketId`),
  ADD KEY `idx_sender` (`senderId`,`senderType`),
  ADD KEY `idx_ticket_messages_ticketId` (`ticketId`,`messageId`),
  ADD KEY `idx_ticket_messages_ticketId_createdAt` (`ticketId`,`createdAt`);

--
-- Indexes for table `ticket_time_tracking`
--
ALTER TABLE `ticket_time_tracking`
  ADD PRIMARY KEY (`trackingId`),
  ADD KEY `adminId` (`adminId`),
  ADD KEY `idx_ticketId_adminId_status` (`ticketId`,`adminId`,`status`);

--
-- Indexes for table `traffic_logs`
--
ALTER TABLE `traffic_logs`
  ADD PRIMARY KEY (`logId`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`userId`),
  ADD UNIQUE KEY `email` (`email`),
  ADD KEY `idx_lastActive` (`lastActive`);

--
-- Indexes for table `user_coupons`
--
ALTER TABLE `user_coupons`
  ADD PRIMARY KEY (`userId`,`couponId`),
  ADD KEY `idx_couponId` (`couponId`);

--
-- Indexes for table `user_credits`
--
ALTER TABLE `user_credits`
  ADD PRIMARY KEY (`userId`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `addresses`
--
ALTER TABLE `addresses`
  MODIFY `addressId` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin`
--
ALTER TABLE `admin`
  MODIFY `adminId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `admin_billing`
--
ALTER TABLE `admin_billing`
  MODIFY `billingId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `admin_notifications`
--
ALTER TABLE `admin_notifications`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_sessions`
--
ALTER TABLE `admin_sessions`
  MODIFY `sessionId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=36;

--
-- AUTO_INCREMENT for table `admin_settings`
--
ALTER TABLE `admin_settings`
  MODIFY `settingId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `logId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=36;

--
-- AUTO_INCREMENT for table `billing_addresses`
--
ALTER TABLE `billing_addresses`
  MODIFY `addressId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `brands`
--
ALTER TABLE `brands`
  MODIFY `brandId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=46;

--
-- AUTO_INCREMENT for table `brand_reviews`
--
ALTER TABLE `brand_reviews`
  MODIFY `reviewId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `campaigns`
--
ALTER TABLE `campaigns`
  MODIFY `campaignId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=8;

--
-- AUTO_INCREMENT for table `cart`
--
ALTER TABLE `cart`
  MODIFY `cartId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=45;

--
-- AUTO_INCREMENT for table `categories`
--
ALTER TABLE `categories`
  MODIFY `categoryId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=168;

--
-- AUTO_INCREMENT for table `conversion_funnel`
--
ALTER TABLE `conversion_funnel`
  MODIFY `funnelId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=100;

--
-- AUTO_INCREMENT for table `coupons`
--
ALTER TABLE `coupons`
  MODIFY `couponId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=10;

--
-- AUTO_INCREMENT for table `drivers`
--
ALTER TABLE `drivers`
  MODIFY `driverId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `driver_messages`
--
ALTER TABLE `driver_messages`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `faqs`
--
ALTER TABLE `faqs`
  MODIFY `faqId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `integrations`
--
ALTER TABLE `integrations`
  MODIFY `integrationId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `integration_settings`
--
ALTER TABLE `integration_settings`
  MODIFY `settingId` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `monthly_targets`
--
ALTER TABLE `monthly_targets`
  MODIFY `targetId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `notificationId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `notification_queue`
--
ALTER TABLE `notification_queue`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=31;

--
-- AUTO_INCREMENT for table `orders`
--
ALTER TABLE `orders`
  MODIFY `orderId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=32;

--
-- AUTO_INCREMENT for table `order_items`
--
ALTER TABLE `order_items`
  MODIFY `orderItemId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=47;

--
-- AUTO_INCREMENT for table `order_tracking`
--
ALTER TABLE `order_tracking`
  MODIFY `trackingId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `payments`
--
ALTER TABLE `payments`
  MODIFY `paymentId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=23;

--
-- AUTO_INCREMENT for table `payment_methods`
--
ALTER TABLE `payment_methods`
  MODIFY `paymentId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=12;

--
-- AUTO_INCREMENT for table `permissions`
--
ALTER TABLE `permissions`
  MODIFY `permissionId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=32;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `productId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=54;

--
-- AUTO_INCREMENT for table `product_images`
--
ALTER TABLE `product_images`
  MODIFY `imageId` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `recently_viewed`
--
ALTER TABLE `recently_viewed`
  MODIFY `viewId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=146;

--
-- AUTO_INCREMENT for table `refunds`
--
ALTER TABLE `refunds`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `reviews`
--
ALTER TABLE `reviews`
  MODIFY `reviewId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `security_questions`
--
ALTER TABLE `security_questions`
  MODIFY `questionId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `shipping_addresses`
--
ALTER TABLE `shipping_addresses`
  MODIFY `addressId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `tickets`
--
ALTER TABLE `tickets`
  MODIFY `ticketId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `ticket_feedback`
--
ALTER TABLE `ticket_feedback`
  MODIFY `feedbackId` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `ticket_messages`
--
ALTER TABLE `ticket_messages`
  MODIFY `messageId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=14;

--
-- AUTO_INCREMENT for table `ticket_time_tracking`
--
ALTER TABLE `ticket_time_tracking`
  MODIFY `trackingId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `traffic_logs`
--
ALTER TABLE `traffic_logs`
  MODIFY `logId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=97;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `userId` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `addresses`
--
ALTER TABLE `addresses`
  ADD CONSTRAINT `addresses_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`);

--
-- Constraints for table `admin_billing`
--
ALTER TABLE `admin_billing`
  ADD CONSTRAINT `admin_billing_ibfk_1` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`);

--
-- Constraints for table `admin_notifications`
--
ALTER TABLE `admin_notifications`
  ADD CONSTRAINT `admin_notifications_ibfk_1` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`) ON DELETE CASCADE;

--
-- Constraints for table `admin_sessions`
--
ALTER TABLE `admin_sessions`
  ADD CONSTRAINT `admin_sessions_ibfk_1` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`) ON DELETE CASCADE;

--
-- Constraints for table `admin_settings`
--
ALTER TABLE `admin_settings`
  ADD CONSTRAINT `admin_settings_ibfk_1` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`);

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`) ON DELETE SET NULL;

--
-- Constraints for table `billing_addresses`
--
ALTER TABLE `billing_addresses`
  ADD CONSTRAINT `billing_addresses_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `bookmarks`
--
ALTER TABLE `bookmarks`
  ADD CONSTRAINT `bookmarks_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`),
  ADD CONSTRAINT `bookmarks_ibfk_2` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`);

--
-- Constraints for table `brand_reviews`
--
ALTER TABLE `brand_reviews`
  ADD CONSTRAINT `brand_reviews_ibfk_1` FOREIGN KEY (`brandId`) REFERENCES `brands` (`brandId`) ON DELETE CASCADE,
  ADD CONSTRAINT `brand_reviews_ibfk_2` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `cart`
--
ALTER TABLE `cart`
  ADD CONSTRAINT `cart_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`),
  ADD CONSTRAINT `cart_ibfk_2` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`);

--
-- Constraints for table `categories`
--
ALTER TABLE `categories`
  ADD CONSTRAINT `categories_ibfk_1` FOREIGN KEY (`parentId`) REFERENCES `categories` (`categoryId`) ON DELETE SET NULL;

--
-- Constraints for table `conversion_funnel`
--
ALTER TABLE `conversion_funnel`
  ADD CONSTRAINT `conversion_funnel_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE SET NULL;

--
-- Constraints for table `coupons`
--
ALTER TABLE `coupons`
  ADD CONSTRAINT `coupons_ibfk_1` FOREIGN KEY (`brandId`) REFERENCES `brands` (`brandId`);

--
-- Constraints for table `driver_messages`
--
ALTER TABLE `driver_messages`
  ADD CONSTRAINT `driver_messages_ibfk_1` FOREIGN KEY (`driverId`) REFERENCES `drivers` (`driverId`),
  ADD CONSTRAINT `driver_messages_ibfk_2` FOREIGN KEY (`orderId`) REFERENCES `orders` (`orderId`);

--
-- Constraints for table `faqs`
--
ALTER TABLE `faqs`
  ADD CONSTRAINT `faqs_ibfk_1` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`) ON DELETE CASCADE;

--
-- Constraints for table `integration_settings`
--
ALTER TABLE `integration_settings`
  ADD CONSTRAINT `integration_settings_ibfk_1` FOREIGN KEY (`integrationId`) REFERENCES `integrations` (`integrationId`) ON DELETE CASCADE;

--
-- Constraints for table `monthly_targets`
--
ALTER TABLE `monthly_targets`
  ADD CONSTRAINT `monthly_targets_ibfk_1` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`);

--
-- Constraints for table `notifications`
--
ALTER TABLE `notifications`
  ADD CONSTRAINT `fk_notifications_ticketId` FOREIGN KEY (`ticketId`) REFERENCES `tickets` (`ticketId`) ON DELETE CASCADE,
  ADD CONSTRAINT `notifications_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `notification_queue`
--
ALTER TABLE `notification_queue`
  ADD CONSTRAINT `notification_queue_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`);

--
-- Constraints for table `orders`
--
ALTER TABLE `orders`
  ADD CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`);

--
-- Constraints for table `order_driver`
--
ALTER TABLE `order_driver`
  ADD CONSTRAINT `order_driver_ibfk_1` FOREIGN KEY (`orderId`) REFERENCES `orders` (`orderId`) ON DELETE CASCADE,
  ADD CONSTRAINT `order_driver_ibfk_2` FOREIGN KEY (`driverId`) REFERENCES `drivers` (`driverId`);

--
-- Constraints for table `order_items`
--
ALTER TABLE `order_items`
  ADD CONSTRAINT `order_items_ibfk_1` FOREIGN KEY (`orderId`) REFERENCES `orders` (`orderId`),
  ADD CONSTRAINT `order_items_ibfk_2` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`);

--
-- Constraints for table `order_tracking`
--
ALTER TABLE `order_tracking`
  ADD CONSTRAINT `order_tracking_ibfk_1` FOREIGN KEY (`orderId`) REFERENCES `orders` (`orderId`) ON DELETE CASCADE;

--
-- Constraints for table `payments`
--
ALTER TABLE `payments`
  ADD CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`orderId`) REFERENCES `orders` (`orderId`);

--
-- Constraints for table `payment_methods`
--
ALTER TABLE `payment_methods`
  ADD CONSTRAINT `payment_methods_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `products`
--
ALTER TABLE `products`
  ADD CONSTRAINT `products_ibfk_1` FOREIGN KEY (`categoryId`) REFERENCES `categories` (`categoryId`),
  ADD CONSTRAINT `products_ibfk_2` FOREIGN KEY (`brandId`) REFERENCES `brands` (`brandId`);

--
-- Constraints for table `product_images`
--
ALTER TABLE `product_images`
  ADD CONSTRAINT `product_images_ibfk_1` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`);

--
-- Constraints for table `recently_viewed`
--
ALTER TABLE `recently_viewed`
  ADD CONSTRAINT `recently_viewed_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`),
  ADD CONSTRAINT `recently_viewed_ibfk_2` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`);

--
-- Constraints for table `refunds`
--
ALTER TABLE `refunds`
  ADD CONSTRAINT `refunds_ibfk_1` FOREIGN KEY (`orderId`) REFERENCES `orders` (`orderId`),
  ADD CONSTRAINT `refunds_ibfk_2` FOREIGN KEY (`processedBy`) REFERENCES `admin` (`adminId`);

--
-- Constraints for table `reviews`
--
ALTER TABLE `reviews`
  ADD CONSTRAINT `reviews_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE,
  ADD CONSTRAINT `reviews_ibfk_2` FOREIGN KEY (`productId`) REFERENCES `products` (`productId`) ON DELETE CASCADE;

--
-- Constraints for table `role_permissions`
--
ALTER TABLE `role_permissions`
  ADD CONSTRAINT `role_permissions_ibfk_1` FOREIGN KEY (`permissionId`) REFERENCES `permissions` (`permissionId`) ON DELETE CASCADE;

--
-- Constraints for table `security_questions`
--
ALTER TABLE `security_questions`
  ADD CONSTRAINT `security_questions_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `shipping_addresses`
--
ALTER TABLE `shipping_addresses`
  ADD CONSTRAINT `shipping_addresses_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `tickets`
--
ALTER TABLE `tickets`
  ADD CONSTRAINT `tickets_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE,
  ADD CONSTRAINT `tickets_ibfk_2` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`) ON DELETE SET NULL,
  ADD CONSTRAINT `tickets_ibfk_3` FOREIGN KEY (`assignedTo`) REFERENCES `admin` (`adminId`) ON DELETE SET NULL;

--
-- Constraints for table `ticket_feedback`
--
ALTER TABLE `ticket_feedback`
  ADD CONSTRAINT `ticket_feedback_ibfk_1` FOREIGN KEY (`ticketId`) REFERENCES `tickets` (`ticketId`) ON DELETE CASCADE,
  ADD CONSTRAINT `ticket_feedback_ibfk_2` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`) ON DELETE CASCADE;

--
-- Constraints for table `ticket_messages`
--
ALTER TABLE `ticket_messages`
  ADD CONSTRAINT `ticket_messages_ibfk_1` FOREIGN KEY (`ticketId`) REFERENCES `tickets` (`ticketId`) ON DELETE CASCADE;

--
-- Constraints for table `ticket_time_tracking`
--
ALTER TABLE `ticket_time_tracking`
  ADD CONSTRAINT `ticket_time_tracking_ibfk_1` FOREIGN KEY (`ticketId`) REFERENCES `tickets` (`ticketId`),
  ADD CONSTRAINT `ticket_time_tracking_ibfk_2` FOREIGN KEY (`adminId`) REFERENCES `admin` (`adminId`);

--
-- Constraints for table `user_coupons`
--
ALTER TABLE `user_coupons`
  ADD CONSTRAINT `user_coupons_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`),
  ADD CONSTRAINT `user_coupons_ibfk_2` FOREIGN KEY (`couponId`) REFERENCES `coupons` (`couponId`);

--
-- Constraints for table `user_credits`
--
ALTER TABLE `user_credits`
  ADD CONSTRAINT `user_credits_ibfk_1` FOREIGN KEY (`userId`) REFERENCES `users` (`userId`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
