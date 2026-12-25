-- ============================================================================
-- GSO Integrated Services Operations and E-Ticketing System
-- Production Database Dump & Schema Updater
-- Compatible with MySQL 8.0+ and MariaDB 10.4+
-- 
-- SAFE UPDATER GUARANTEE:
-- 1. NEVER drops existing tables holding application or alpha test data.
-- 2. Uses CREATE TABLE IF NOT EXISTS for all 37 system entities.
-- 3. Automatically detects and adds missing columns/indexes via sp_gso_upgrade_schema.
-- 4. Uses INSERT IGNORE & ON DUPLICATE KEY UPDATE to protect existing accounts & settings.
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+08:00";

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================================
-- PHASE 1: IDEMPOTENT LIVE SCHEMA MIGRATION / COLUMN PATCHER
-- ============================================================================

DELIMITER $$

DROP PROCEDURE IF EXISTS `sp_gso_upgrade_schema` $$

CREATE PROCEDURE `sp_gso_upgrade_schema`()
BEGIN
    DECLARE current_db VARCHAR(128);
    SELECT DATABASE() INTO current_db;

    -- ------------------------------------------------------------------------
    -- 1. USERS TABLE UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'users') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'name_extension') THEN
            ALTER TABLE `users` ADD COLUMN `name_extension` VARCHAR(20) NULL DEFAULT NULL AFTER `last_name`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'username') THEN
            ALTER TABLE `users` ADD COLUMN `username` VARCHAR(100) NULL DEFAULT NULL AFTER `name_extension`;
            UPDATE `users` SET `username` = `email` WHERE `role` = 'worker' AND (`username` IS NULL OR `username` = '');
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'users' AND index_name = 'idx_users_username') THEN
            ALTER TABLE `users` ADD INDEX `idx_users_username` (`username`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'signature_path') THEN
            ALTER TABLE `users` ADD COLUMN `signature_path` VARCHAR(255) NULL DEFAULT NULL AFTER `avatar_path`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'student_type') THEN
            ALTER TABLE `users` ADD COLUMN `student_type` VARCHAR(50) NULL AFTER `student_id_number`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'employee_type') THEN
            ALTER TABLE `users` ADD COLUMN `employee_type` VARCHAR(100) NULL AFTER `student_type`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'organization_name') THEN
            ALTER TABLE `users` ADD COLUMN `organization_name` VARCHAR(150) NULL AFTER `employee_type`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'college') THEN
            ALTER TABLE `users` ADD COLUMN `college` VARCHAR(150) NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'id_selfie_image') THEN
            ALTER TABLE `users` ADD COLUMN `id_selfie_image` TEXT NULL AFTER `id_card_image`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'failed_login_attempts') THEN
            ALTER TABLE `users` ADD COLUMN `failed_login_attempts` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `is_verified`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'lockout_until') THEN
            ALTER TABLE `users` ADD COLUMN `lockout_until` DATETIME NULL DEFAULT NULL AFTER `failed_login_attempts`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'last_login_at') THEN
            ALTER TABLE `users` ADD COLUMN `last_login_at` DATETIME NULL DEFAULT NULL AFTER `lockout_until`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'users' AND index_name = 'idx_users_last_login') THEN
            ALTER TABLE `users` ADD INDEX `idx_users_last_login` (`last_login_at`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'email_notifications_enabled') THEN
            ALTER TABLE `users` ADD COLUMN `email_notifications_enabled` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Per-account opt-in for ticket/request email updates' AFTER `is_verified`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'users' AND column_name = 'is_mfa_enabled') THEN
            ALTER TABLE `users` ADD COLUMN `is_mfa_enabled` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Optional two-factor authentication via email OTP' AFTER `email_notifications_enabled`;
        END IF;

        -- Update Role ENUM to include 'staff' and 'worker'
        ALTER TABLE `users` MODIFY COLUMN `role` ENUM('student','employee','admin','staff','director','superadmin','worker') NOT NULL DEFAULT 'student';
        
        -- Update Status ENUM to standard system values including 'Archived' (Supports 6-month inactivity archiving)
        ALTER TABLE `users` MODIFY COLUMN `status` ENUM('Active','Pending','Rejected','Suspended','Archived') NOT NULL DEFAULT 'Active';
    END IF;

    -- ------------------------------------------------------------------------
    -- 2. PERSONNEL TABLE UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'personnel') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'personnel' AND column_name = 'contact_number') THEN
            ALTER TABLE `personnel` DROP COLUMN `contact_number`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'personnel' AND column_name = 'user_id') THEN
            ALTER TABLE `personnel` ADD COLUMN `user_id` VARCHAR(36) NULL DEFAULT NULL AFTER `unit_id`;
        END IF;

        -- Auto-heal and bind unlinked personnel records to existing worker accounts
        IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'users') THEN
            UPDATE `personnel` p
            INNER JOIN `users` u ON (
                (p.user_id IS NULL OR p.user_id = '')
                AND (
                    TRIM(LOWER(p.name)) = TRIM(LOWER(CONCAT(u.first_name, ' ', u.last_name)))
                    OR TRIM(LOWER(p.name)) = TRIM(LOWER(CONCAT(u.first_name, ' ', u.last_name, ' ', COALESCE(u.name_extension, ''))))
                    OR TRIM(LOWER(REPLACE(p.name, ' ', ''))) = TRIM(LOWER(REPLACE(CONCAT(u.first_name, u.last_name), ' ', '')))
                    OR TRIM(LOWER(REPLACE(p.name, ' ', ''))) = TRIM(LOWER(REPLACE(CONCAT(u.first_name, u.last_name, COALESCE(u.name_extension, '')), ' ', '')))
                )
                AND u.role IN ('worker', 'personnel', 'employee', 'staff')
            )
            SET p.user_id = u.id;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 3. PERSONNEL CATEGORIES TABLE UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'personnel_categories') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'personnel_categories' AND column_name = 'supported_services') THEN
            ALTER TABLE `personnel_categories` ADD COLUMN `supported_services` TEXT NULL AFTER `is_system`;
        END IF;

        -- Ensure Janitor / Janitorial category belongs to FGMU (unit_id 1)
        UPDATE `personnel_categories` 
        SET `unit_id` = 1, `supported_services` = '["Cleaning/ Grubbing", "Disinfection"]' 
        WHERE `name` IN ('Janitor', 'Janitorial') AND `unit_id` = 2;

        -- Ensure Hauler / Hauling category belongs to FGMU (unit_id 1)
        UPDATE `personnel_categories` 
        SET `unit_id` = 1, `name` = 'Hauler / Logistics', `supported_services` = '["Hauling"]' 
        WHERE `name` IN ('Hauler', 'Hauler & Event Setup', 'Garbage Collector') AND `unit_id` = 2;
    END IF;

    -- Ensure Unit descriptions reflect current operational responsibilities
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'units') THEN
        UPDATE `units` SET `description` = 'Manages structure, finishes, utilities, mechanical, electrical, carpentry repairs, janitorial sanitation, disinfection, cleaning/grubbing, and hauling services across campus.' WHERE `code` = 'FGMU';
        UPDATE `units` SET `description` = 'Responsible for campus landscaping, grounds maintenance, mowing, trimming, plant care, event decoration, and equipment/plant borrowing services.' WHERE `code` = 'LEAU';
    END IF;

    -- ------------------------------------------------------------------------
    -- 4. TICKETS TABLE UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'tickets') THEN
        -- Recategorization fields
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_recategorized') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_recategorized` TINYINT(1) NOT NULL DEFAULT 0 AFTER `service_type`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'original_service_type') THEN
            ALTER TABLE `tickets` ADD COLUMN `original_service_type` VARCHAR(150) DEFAULT NULL AFTER `is_recategorized`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'recategorized_at') THEN
            ALTER TABLE `tickets` ADD COLUMN `recategorized_at` DATETIME DEFAULT NULL AFTER `original_service_type`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'recategorized_by') THEN
            ALTER TABLE `tickets` ADD COLUMN `recategorized_by` VARCHAR(36) DEFAULT NULL AFTER `recategorized_at`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'recategorization_reason') THEN
            ALTER TABLE `tickets` ADD COLUMN `recategorization_reason` TEXT DEFAULT NULL AFTER `recategorized_by`;
        END IF;

        -- Emergency & approval delay fields
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_emergency') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_emergency` TINYINT(1) NOT NULL DEFAULT 0 AFTER `status_label`;
        END IF;

        -- Ocular Inspection Scheduling fields (Procedural flow: New Requests -> Under Inspection)
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_under_inspection') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_under_inspection` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_emergency`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_is_under_inspection') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_is_under_inspection` (`is_under_inspection`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_approval_delayed') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_approval_delayed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_emergency`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'approval_delay_reason') THEN
            ALTER TABLE `tickets` ADD COLUMN `approval_delay_reason` TEXT DEFAULT NULL AFTER `is_approval_delayed`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'approval_delayed_at') THEN
            ALTER TABLE `tickets` ADD COLUMN `approval_delayed_at` DATETIME DEFAULT NULL AFTER `approval_delay_reason`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'approval_delayed_by') THEN
            ALTER TABLE `tickets` ADD COLUMN `approval_delayed_by` VARCHAR(36) DEFAULT NULL AFTER `approval_delayed_at`;
        END IF;

        -- Ocular Required Materials & Requestor Confirmation fields
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'required_materials_status') THEN
            ALTER TABLE `tickets` ADD COLUMN `required_materials_status` VARCHAR(30) NOT NULL DEFAULT 'none' AFTER `approval_delayed_by`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'required_materials_notes') THEN
            ALTER TABLE `tickets` ADD COLUMN `required_materials_notes` TEXT DEFAULT NULL AFTER `required_materials_status`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'required_materials_requested_at') THEN
            ALTER TABLE `tickets` ADD COLUMN `required_materials_requested_at` DATETIME DEFAULT NULL AFTER `required_materials_notes`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'required_materials_requested_by') THEN
            ALTER TABLE `tickets` ADD COLUMN `required_materials_requested_by` VARCHAR(36) DEFAULT NULL AFTER `required_materials_requested_at`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'required_materials_confirmed_at') THEN
            ALTER TABLE `tickets` ADD COLUMN `required_materials_confirmed_at` DATETIME DEFAULT NULL AFTER `required_materials_requested_by`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'required_materials_confirmed_by') THEN
            ALTER TABLE `tickets` ADD COLUMN `required_materials_confirmed_by` VARCHAR(36) DEFAULT NULL AFTER `required_materials_confirmed_at`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'requestor_materials_note') THEN
            ALTER TABLE `tickets` ADD COLUMN `requestor_materials_note` TEXT DEFAULT NULL AFTER `required_materials_confirmed_by`;
        END IF;

        -- Director Escalation fields (Unit Head direct approval vs Director escalation)
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_escalated_to_director') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_escalated_to_director` TINYINT(1) NOT NULL DEFAULT 0 AFTER `approval_delayed_by`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'escalation_reason') THEN
            ALTER TABLE `tickets` ADD COLUMN `escalation_reason` TEXT DEFAULT NULL AFTER `is_escalated_to_director`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'escalated_at') THEN
            ALTER TABLE `tickets` ADD COLUMN `escalated_at` DATETIME DEFAULT NULL AFTER `escalation_reason`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'escalated_by') THEN
            ALTER TABLE `tickets` ADD COLUMN `escalated_by` VARCHAR(36) DEFAULT NULL AFTER `escalated_at`;
        END IF;

        -- Materials & Labor Only fields
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_labor_only') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_labor_only` TINYINT(1) NOT NULL DEFAULT 0 AFTER `materials_logged`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'materials_stage') THEN
            ALTER TABLE `tickets` ADD COLUMN `materials_stage` VARCHAR(20) NOT NULL DEFAULT 'none' AFTER `is_labor_only`;
        END IF;

        -- SSU investigation fields
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'is_under_investigation') THEN
            ALTER TABLE `tickets` ADD COLUMN `is_under_investigation` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'SSU only: 1 when flagged for active investigation' AFTER `materials_stage`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'ssu_notation') THEN
            ALTER TABLE `tickets` ADD COLUMN `ssu_notation` TEXT DEFAULT NULL COMMENT 'SSU only: staff recommendation/notation communicated to reporter' AFTER `is_under_investigation`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'staff_notation') THEN
            ALTER TABLE `tickets` ADD COLUMN `staff_notation` TEXT DEFAULT NULL COMMENT 'Staff notation/update communicated to requester' AFTER `ssu_notation`;
        END IF;

        -- Ticket Verification & Accomplishment Report fields
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'verification_status') THEN
            ALTER TABLE `tickets` ADD COLUMN `verification_status` ENUM('pending_report','pending_verification','verified_closed') NOT NULL DEFAULT 'pending_report' AFTER `escalated_by`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'accomplishment_report_path') THEN
            ALTER TABLE `tickets` ADD COLUMN `accomplishment_report_path` VARCHAR(255) DEFAULT NULL AFTER `verification_status`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'accomplishment_notes') THEN
            ALTER TABLE `tickets` ADD COLUMN `accomplishment_notes` TEXT DEFAULT NULL AFTER `accomplishment_report_path`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'verified_by_user_id') THEN
            ALTER TABLE `tickets` ADD COLUMN `verified_by_user_id` VARCHAR(36) DEFAULT NULL AFTER `accomplishment_notes`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'tickets' AND column_name = 'verified_at') THEN
            ALTER TABLE `tickets` ADD COLUMN `verified_at` DATETIME DEFAULT NULL AFTER `verified_by_user_id`;
        END IF;

        -- Indexes
        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_approval_delayed') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_approval_delayed` (`is_approval_delayed`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_escalated') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_escalated` (`is_escalated_to_director`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_investigating') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_investigating` (`unit_id`, `is_under_investigation`, `is_archived`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_inspection') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_inspection` (`unit_id`, `is_under_inspection`, `is_archived`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_verified_by') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_verified_by` (`verified_by_user_id`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_project_status_sub') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_project_status_sub` (`is_project`, `status`, `submitted_at`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_unit_arch_status') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_unit_arch_status` (`unit_id`, `is_archived`, `status`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'tickets' AND index_name = 'idx_tickets_user_arch_sub') THEN
            ALTER TABLE `tickets` ADD INDEX `idx_tickets_user_arch_sub` (`user_id`, `is_archived`, `submitted_at`);
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 5. SSU LOOKUPS COMPATIBILITY PATCH (Handles legacy 'name' column if present)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ssu_incident_types') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_types' AND column_name = 'name') 
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_types' AND column_name = 'type_name') THEN
            ALTER TABLE `ssu_incident_types` CHANGE COLUMN `name` `type_name` VARCHAR(150) NOT NULL;
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ssu_incident_issues') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_issues' AND column_name = 'name') 
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_issues' AND column_name = 'issue_name') THEN
            ALTER TABLE `ssu_incident_issues` CHANGE COLUMN `name` `issue_name` VARCHAR(150) NOT NULL;
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ssu_incident_roles') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_roles' AND column_name = 'name') 
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_roles' AND column_name = 'role_name') THEN
            ALTER TABLE `ssu_incident_roles` CHANGE COLUMN `name` `role_name` VARCHAR(150) NOT NULL;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 6. TICKET FEEDBACKS & DELAY REASONS UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ticket_feedbacks') THEN
        ALTER TABLE `ticket_feedbacks` 
        MODIFY COLUMN `completion_status` ENUM('early', 'on-time', 'beyond-time', 'not-completed') NOT NULL DEFAULT 'on-time';
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'feedback_delay_reasons') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'feedback_delay_reasons' AND column_name = 'name') 
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'feedback_delay_reasons' AND column_name = 'reason_code') THEN
            ALTER TABLE `feedback_delay_reasons` CHANGE COLUMN `name` `reason_code` VARCHAR(60) NOT NULL;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'feedback_delay_reasons' AND column_name = 'reason_label') THEN
            ALTER TABLE `feedback_delay_reasons` ADD COLUMN `reason_label` VARCHAR(200) NOT NULL DEFAULT '' AFTER `reason_code`;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 7. UNIT TICKET DETAILS UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'fgmu_ticket_details') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'fgmu_ticket_details' AND column_name = 'college_building') THEN
            ALTER TABLE `fgmu_ticket_details` ADD COLUMN `college_building` VARCHAR(255) NULL AFTER `ticket_id`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'fgmu_ticket_details' AND column_name = 'office_room') THEN
            ALTER TABLE `fgmu_ticket_details` ADD COLUMN `office_room` VARCHAR(100) NULL AFTER `college_building`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'fgmu_ticket_details' AND column_name = 'source_of_fund') THEN
            ALTER TABLE `fgmu_ticket_details` ADD COLUMN `source_of_fund` VARCHAR(150) NULL DEFAULT NULL AFTER `office_room`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'fgmu_ticket_details' AND column_name = 'jr_no') THEN
            ALTER TABLE `fgmu_ticket_details` ADD COLUMN `jr_no` VARCHAR(60) NULL DEFAULT NULL AFTER `source_of_fund`;
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'leau_ticket_details') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'leau_ticket_details' AND column_name = 'college_building') THEN
            ALTER TABLE `leau_ticket_details` ADD COLUMN `college_building` VARCHAR(255) NULL AFTER `ticket_id`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'leau_ticket_details' AND column_name = 'office_room') THEN
            ALTER TABLE `leau_ticket_details` ADD COLUMN `office_room` VARCHAR(100) NULL AFTER `college_building`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'leau_ticket_details' AND column_name = 'source_of_fund') THEN
            ALTER TABLE `leau_ticket_details` ADD COLUMN `source_of_fund` VARCHAR(150) NULL DEFAULT NULL AFTER `office_room`;
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ssu_incident_details') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'where_occurred') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `where_occurred` TEXT NULL AFTER `ticket_id`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'when_occurred') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `when_occurred` VARCHAR(150) NULL AFTER `where_occurred`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'how_narrative') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `how_narrative` TEXT NULL AFTER `when_occurred`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'reporter_name') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `reporter_name` VARCHAR(255) NULL AFTER `how_narrative`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'reporter_signature') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `reporter_signature` LONGTEXT NULL AFTER `reporter_name`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'other_incident') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `other_incident` TEXT NULL AFTER `reporter_signature`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'other_information') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `other_information` TEXT NULL AFTER `other_incident`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'follow_up') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `follow_up` TINYINT(1) NOT NULL DEFAULT 0 AFTER `other_information`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ssu_incident_details' AND column_name = 'who_involved') THEN
            ALTER TABLE `ssu_incident_details` ADD COLUMN `who_involved` TEXT NULL AFTER `follow_up`;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 8. TICKET ATTACHMENTS UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ticket_attachments') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_attachments' AND column_name = 'created_at')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_attachments' AND column_name = 'uploaded_at') THEN
            ALTER TABLE `ticket_attachments` CHANGE COLUMN `created_at` `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_attachments' AND column_name = 'is_encrypted') THEN
            ALTER TABLE `ticket_attachments` ADD COLUMN `is_encrypted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `file_size_bytes`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_attachments' AND column_name = 'encryption_iv') THEN
            ALTER TABLE `ticket_attachments` ADD COLUMN `encryption_iv` VARCHAR(64) NULL DEFAULT NULL AFTER `is_encrypted`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_attachments' AND column_name = 'encryption_tag') THEN
            ALTER TABLE `ticket_attachments` ADD COLUMN `encryption_tag` VARCHAR(64) NULL DEFAULT NULL AFTER `encryption_iv`;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 9. TICKET MATERIALS UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ticket_materials') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_materials' AND column_name = 'stage') THEN
            ALTER TABLE `ticket_materials` ADD COLUMN `stage` VARCHAR(20) NOT NULL DEFAULT 'assessment' AFTER `total_price`;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 9b. TICKET LOGS AUDIT TRAIL UPGRADES (Harmonizes legacy 'notes' to 'details')
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ticket_logs') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_logs' AND column_name = 'notes')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_logs' AND column_name = 'details') THEN
            ALTER TABLE `ticket_logs` CHANGE COLUMN `notes` `details` TEXT NULL;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'ticket_logs' AND column_name = 'details') THEN
            ALTER TABLE `ticket_logs` ADD COLUMN `details` TEXT NULL AFTER `action`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'ticket_logs' AND index_name = 'idx_tlogs_action_ticket_id') THEN
            ALTER TABLE `ticket_logs` ADD INDEX `idx_tlogs_action_ticket_id` (`action`, `ticket_id`, `id`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'ticket_logs' AND index_name = 'idx_tlogs_created_at') THEN
            ALTER TABLE `ticket_logs` ADD INDEX `idx_tlogs_created_at` (`created_at`);
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 10. NOTIFICATIONS & OTP UPGRADES
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'notifications') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'notifications' AND column_name = 'type') THEN
            ALTER TABLE `notifications` ADD COLUMN `type` VARCHAR(50) NOT NULL DEFAULT 'info' AFTER `user_id`;
        END IF;
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'notifications' AND column_name = 'updated_at') THEN
            ALTER TABLE `notifications` ADD COLUMN `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'notifications' AND index_name = 'idx_notifications_user_read_id') THEN
            ALTER TABLE `notifications` ADD INDEX `idx_notifications_user_read_id` (`user_id`, `is_read`, `id`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'notifications' AND index_name = 'idx_notifications_user_id_desc') THEN
            ALTER TABLE `notifications` ADD INDEX `idx_notifications_user_id_desc` (`user_id`, `id`);
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'otp_codes') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'otp_codes' AND column_name = 'user_data') THEN
            ALTER TABLE `otp_codes` ADD COLUMN `user_data` TEXT NULL AFTER `created_at`;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 11. SYSTEM SETTINGS COMPATIBILITY PATCH (Handles 'setting_key' vs 'key')
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'system_settings') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'system_settings' AND column_name = 'setting_key') 
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'system_settings' AND column_name = 'key') THEN
            ALTER TABLE `system_settings` CHANGE COLUMN `setting_key` `key` VARCHAR(100) NOT NULL;
        END IF;
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'system_settings' AND column_name = 'setting_value') 
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'system_settings' AND column_name = 'value') THEN
            ALTER TABLE `system_settings` CHANGE COLUMN `setting_value` `value` TEXT DEFAULT NULL;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 12. TICKET ASSIGNMENTS UPGRADES & RE-LINKING
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ticket_assignments')
       AND EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'personnel') THEN
        -- Re-link any assignments stored with a user_id to point to canonical personnel.id
        UPDATE `ticket_assignments` ta
        INNER JOIN `personnel` p ON ta.personnel_id = p.user_id
        SET ta.personnel_id = p.id;
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'ticket_assignments') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'ticket_assignments' AND index_name = 'idx_ta_personnel_completed') THEN
            ALTER TABLE `ticket_assignments` ADD INDEX `idx_ta_personnel_completed` (`personnel_id`, `completed_at`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'ticket_assignments' AND index_name = 'idx_ta_ticket_completed') THEN
            ALTER TABLE `ticket_assignments` ADD INDEX `idx_ta_ticket_completed` (`ticket_id`, `completed_at`);
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 13. USER SESSIONS TABLE UPGRADES (Single Active Session & Real-Time Presence)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'user_sessions') THEN
        -- Safely migrate legacy token_id to session_id if present
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_sessions' AND column_name = 'token_id')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_sessions' AND column_name = 'session_id') THEN
            ALTER TABLE `user_sessions` CHANGE COLUMN `token_id` `session_id` VARCHAR(64) NOT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_sessions' AND column_name = 'session_id') THEN
            ALTER TABLE `user_sessions` ADD COLUMN `session_id` VARCHAR(64) NOT NULL AFTER `user_id`;
        END IF;

        -- Safely migrate legacy last_active to last_activity if present
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_sessions' AND column_name = 'last_active')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_sessions' AND column_name = 'last_activity') THEN
            ALTER TABLE `user_sessions` CHANGE COLUMN `last_active` `last_activity` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_sessions' AND column_name = 'last_activity') THEN
            ALTER TABLE `user_sessions` ADD COLUMN `last_activity` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`;
        END IF;

        -- Ensure user_sessions.id is VARCHAR(36) to support UUIDs
        ALTER TABLE `user_sessions` MODIFY COLUMN `id` VARCHAR(36) NOT NULL;

        -- Enforce UNIQUE on user_id (One Active Session Per User)
        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'user_sessions' AND index_name = 'uq_user_sessions_user') THEN
            -- Deduplicate existing rows keeping newest prior to adding UNIQUE constraint
            DELETE s1 FROM `user_sessions` s1
            INNER JOIN `user_sessions` s2 
            WHERE s1.user_id = s2.user_id AND s1.created_at < s2.created_at;
            ALTER TABLE `user_sessions` ADD UNIQUE KEY `uq_user_sessions_user` (`user_id`);
        END IF;

        -- Index on session_id for fast JWT sid validation
        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'user_sessions' AND index_name = 'idx_user_sessions_sid') THEN
            ALTER TABLE `user_sessions` ADD INDEX `idx_user_sessions_sid` (`session_id`);
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 14. DROP DEPRECATED TABLES (Safe - only obsolete session/RBAC tables)
    -- ------------------------------------------------------------------------
    DROP TABLE IF EXISTS `ci_sessions`;
    DROP TABLE IF EXISTS `role_permissions`;

    -- ------------------------------------------------------------------------
    -- 15. SYSTEM_BACKUPS TABLE UPGRADES (Media vs Database vs Full Categorization)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'system_backups') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'system_backups' AND column_name = 'backup_category') THEN
            ALTER TABLE `system_backups` ADD COLUMN `backup_category` ENUM('database','media','full') NOT NULL DEFAULT 'database' AFTER `backup_type`;
        END IF;
    END IF;
    -- ------------------------------------------------------------------------
    -- 16. BORROWING REQUESTS & ATTACHMENTS UPGRADES (3NF Schema Harmonization)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'borrowing_requests') THEN
        -- Safely migrate legacy column names to 3NF standards if present
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'contact_number')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'borrower_contact') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `contact_number` `borrower_contact` VARCHAR(30) NOT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'borrow_date')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'date_needed') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `borrow_date` `date_needed` DATE NOT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'return_due_date')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'expected_return_date') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `return_due_date` `expected_return_date` DATE NOT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'purpose')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'purpose_project') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `purpose` `purpose_project` TEXT NOT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'item_name')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'item_name_requested') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `item_name` `item_name_requested` VARCHAR(255) NOT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'quantity_requested')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'quantity_needed') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `quantity_requested` `quantity_needed` INT(11) UNSIGNED NOT NULL DEFAULT 1;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'item_id')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'assigned_inventory_id') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `item_id` `assigned_inventory_id` INT(11) UNSIGNED NULL DEFAULT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'released_at')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'picked_up_at') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `released_at` `picked_up_at` DATETIME NULL DEFAULT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'released_by')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'picked_up_by') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `released_by` `picked_up_by` VARCHAR(36) NULL DEFAULT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'received_by')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'returned_by') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `received_by` `returned_by` VARCHAR(36) NULL DEFAULT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'condition_on_return')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'return_condition') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `condition_on_return` `return_condition` ENUM('excellent','good','fair','damaged','lost') NULL DEFAULT NULL;
        END IF;

        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'remarks')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'return_notes') THEN
            ALTER TABLE `borrowing_requests` CHANGE COLUMN `remarks` `return_notes` TEXT NULL DEFAULT NULL;
        END IF;

        -- Ensure all missing 3NF columns exist
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'borrower_id_number') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `borrower_id_number` VARCHAR(50) NOT NULL DEFAULT '' AFTER `borrower_name`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'department_major') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `department_major` VARCHAR(150) NULL DEFAULT NULL AFTER `borrower_type`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'borrower_email') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `borrower_email` VARCHAR(255) NOT NULL DEFAULT '' AFTER `department_major`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'borrower_contact') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `borrower_contact` VARCHAR(30) NOT NULL DEFAULT '' AFTER `borrower_email`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'item_name_requested') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `item_name_requested` VARCHAR(255) NOT NULL DEFAULT '' AFTER `borrower_contact`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'item_model_requested') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `item_model_requested` VARCHAR(255) NULL DEFAULT NULL AFTER `item_name_requested`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'quantity_needed') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `quantity_needed` INT(11) UNSIGNED NOT NULL DEFAULT 1 AFTER `item_model_requested`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'purpose_project') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `purpose_project` TEXT NOT NULL AFTER `quantity_needed`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'date_needed') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `date_needed` DATE NOT NULL AFTER `purpose_project`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'expected_return_date') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `expected_return_date` DATE NOT NULL AFTER `date_needed`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'terms_agreed') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `terms_agreed` TINYINT(1) NOT NULL DEFAULT 1 AFTER `expected_return_date`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'terms_agreed_at') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `terms_agreed_at` DATETIME NULL DEFAULT NULL AFTER `terms_agreed`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'assigned_inventory_id') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `assigned_inventory_id` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `status`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'assigned_quantity') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `assigned_quantity` INT(11) UNSIGNED NULL DEFAULT NULL AFTER `assigned_inventory_id`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'picked_up_at') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `picked_up_at` DATETIME NULL DEFAULT NULL AFTER `assigned_quantity`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'picked_up_by') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `picked_up_by` VARCHAR(36) NULL DEFAULT NULL AFTER `picked_up_at`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'returned_at') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `returned_at` DATETIME NULL DEFAULT NULL AFTER `picked_up_by`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'returned_by') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `returned_by` VARCHAR(36) NULL DEFAULT NULL AFTER `returned_at`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'return_condition') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `return_condition` ENUM('excellent','good','fair','damaged','lost') NULL DEFAULT NULL AFTER `returned_by`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND column_name = 'return_notes') THEN
            ALTER TABLE `borrowing_requests` ADD COLUMN `return_notes` TEXT NULL DEFAULT NULL AFTER `return_condition`;
        END IF;

        -- Harmonize ENUM values
        ALTER TABLE `borrowing_requests` 
        MODIFY COLUMN `borrower_type` ENUM('student','faculty','staff') NOT NULL DEFAULT 'student',
        MODIFY COLUMN `status` ENUM('pending_director','approved_director','declined_director','inventory_assigned','ready_for_pickup','picked_up','returned','overdue','cancelled') NOT NULL DEFAULT 'pending_director';

        -- Ensure unique constraint on ticket_id if not present
        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND index_name = 'uq_borrowing_ticket') THEN
            ALTER TABLE `borrowing_requests` ADD UNIQUE KEY `uq_borrowing_ticket` (`ticket_id`);
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'borrowing_requests' AND index_name = 'idx_borrowing_status_return') THEN
            ALTER TABLE `borrowing_requests` ADD INDEX `idx_borrowing_status_return` (`status`, `expected_return_date`);
        END IF;
    END IF;

    -- Attachments column harmonization
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'borrowing_attachments') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_attachments' AND column_name = 'request_id')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_attachments' AND column_name = 'borrowing_request_id') THEN
            ALTER TABLE `borrowing_attachments` CHANGE COLUMN `request_id` `borrowing_request_id` INT(11) UNSIGNED NOT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_attachments' AND column_name = 'attachment_type') THEN
            ALTER TABLE `borrowing_attachments` ADD COLUMN `attachment_type` ENUM('usage_photos','event_documents','project_docs','others') NOT NULL DEFAULT 'others';
        END IF;
    END IF;

    -- History column harmonization
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'borrowing_history') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_history' AND column_name = 'request_id')
           AND NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_history' AND column_name = 'borrowing_request_id') THEN
            ALTER TABLE `borrowing_history` CHANGE COLUMN `request_id` `borrowing_request_id` INT(11) UNSIGNED NOT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_history' AND column_name = 'performed_by') THEN
            ALTER TABLE `borrowing_history` ADD COLUMN `performed_by` VARCHAR(36) NULL DEFAULT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_history' AND column_name = 'details') THEN
            ALTER TABLE `borrowing_history` ADD COLUMN `details` TEXT NULL DEFAULT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_history' AND column_name = 'previous_status') THEN
            ALTER TABLE `borrowing_history` ADD COLUMN `previous_status` VARCHAR(50) NULL DEFAULT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'borrowing_history' AND column_name = 'new_status') THEN
            ALTER TABLE `borrowing_history` ADD COLUMN `new_status` VARCHAR(50) NULL DEFAULT NULL;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 17. CATALOG MATERIALS INVENTORY UPGRADES (Available & Total Stock Tracking)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'catalog_materials') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'catalog_materials' AND column_name = 'quantity_available') THEN
            ALTER TABLE `catalog_materials` ADD COLUMN `quantity_available` INT(11) UNSIGNED NOT NULL DEFAULT 50 AFTER `default_price`;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'catalog_materials' AND column_name = 'quantity_total') THEN
            ALTER TABLE `catalog_materials` ADD COLUMN `quantity_total` INT(11) UNSIGNED NOT NULL DEFAULT 50 AFTER `quantity_available`;
        END IF;

        -- Ensure existing catalog materials without explicit stock values default to positive stock
        UPDATE `catalog_materials`
        SET `quantity_available` = 50, `quantity_total` = 50
        WHERE `quantity_available` IS NULL OR (`quantity_available` = 0 AND `quantity_total` = 0);

        IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = current_db AND table_name = 'catalog_materials' AND index_name = 'idx_catalog_quantities') THEN
            ALTER TABLE `catalog_materials` ADD INDEX `idx_catalog_quantities` (`quantity_available`, `quantity_total`);
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 18. INVENTORY ITEMS UPGRADES (Cross-Unit Tools & Equipment Harmonization)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'inventory_items') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'inventory_items' AND column_name = 'unit_id') THEN
            ALTER TABLE `inventory_items` ADD COLUMN `unit_id` INT(11) UNSIGNED NOT NULL DEFAULT 2 AFTER `id`;
        END IF;

        -- Harmonize category ENUM to support tools, equipment, plants, materials, and others
        ALTER TABLE `inventory_items` MODIFY COLUMN `category` ENUM('tools','equipment','plants','materials','others') NOT NULL DEFAULT 'tools';
    END IF;

    -- ------------------------------------------------------------------------
    -- 19. USER MFA CHALLENGES SECURITY HARDENING (Security Audit H8)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'user_mfa_challenges') THEN
        IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_mfa_challenges' AND column_name = 'otp_code') THEN
            ALTER TABLE `user_mfa_challenges` MODIFY COLUMN `otp_code` VARCHAR(128) NOT NULL;
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_mfa_challenges' AND column_name = 'purpose') THEN
            ALTER TABLE `user_mfa_challenges` ADD COLUMN `purpose` VARCHAR(32) NOT NULL DEFAULT 'login';
        END IF;

        IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_db AND table_name = 'user_mfa_challenges' AND column_name = 'resend_count') THEN
            ALTER TABLE `user_mfa_challenges` ADD COLUMN `resend_count` INT(10) UNSIGNED NOT NULL DEFAULT 0;
        END IF;
    END IF;

    -- ------------------------------------------------------------------------
    -- 20. SPECIAL HOLIDAYS LEGACY TYPE CLEANUP (Performance Audit B4)
    -- ------------------------------------------------------------------------
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = current_db AND table_name = 'special_holidays') THEN
        DELETE FROM `special_holidays` WHERE `type` IN ('regular', 'local_suspension');
    END IF;

END $$

DELIMITER ;

CALL `sp_gso_upgrade_schema`();
DROP PROCEDURE IF EXISTS `sp_gso_upgrade_schema`;

-- ============================================================================
-- PHASE 2: TABLE CREATIONS (CREATE TABLE IF NOT EXISTS)
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 1. CORE & REFERENCE ENTITIES
-- ----------------------------------------------------------------------------

-- Table structure for table `units`
CREATE TABLE IF NOT EXISTS `units` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` varchar(20) NOT NULL UNIQUE,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `units` (`id`, `code`, `name`, `description`) VALUES
(1, 'FGMU', 'Facilities and Grounds Management Unit', 'Manages structure, finishes, utilities, mechanical, electrical, carpentry repairs, janitorial sanitation, disinfection, cleaning/grubbing, and hauling services across campus.'),
(2, 'LEAU', 'Landscape and Environment Aesthetics Unit', 'Responsible for campus landscaping, grounds maintenance, mowing, trimming, plant care, event decoration, and equipment/plant borrowing services.'),
(3, 'SSU', 'Security Service Unit', 'Coordinates campus security personnel, incident response, investigation, and physical campus safety.');

-- Table structure for table `users`
CREATE TABLE IF NOT EXISTS `users` (
  `id` varchar(36) NOT NULL,
  `first_name` varchar(100) NOT NULL,
  `last_name` varchar(100) NOT NULL,
  `name_extension` varchar(20) DEFAULT NULL,
  `username` varchar(100) DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` text NOT NULL,
  `contact_number` varchar(30) DEFAULT NULL,
  `role` enum('student','employee','admin','staff','director','superadmin','worker') NOT NULL DEFAULT 'student',
  `unit_id` int(11) UNSIGNED DEFAULT NULL,
  `student_id_number` varchar(50) DEFAULT NULL,
  `student_type` varchar(50) DEFAULT NULL,
  `employee_type` varchar(100) DEFAULT NULL,
  `organization_name` varchar(150) DEFAULT NULL,
  `college` varchar(150) DEFAULT NULL,
  `id_card_image` text DEFAULT NULL,
  `id_selfie_image` text DEFAULT NULL,
  `avatar_path` varchar(255) DEFAULT NULL,
  `signature_path` varchar(255) DEFAULT NULL,
  `status` enum('Active','Pending','Rejected','Suspended','Archived') NOT NULL DEFAULT 'Active',
  `is_verified` tinyint(1) NOT NULL DEFAULT 1,
  `email_notifications_enabled` tinyint(1) UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Per-account opt-in for ticket/request email updates (SSU alerts, dispatch, etc.)',
  `is_mfa_enabled` tinyint(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Optional two-factor authentication via email OTP (0: disabled, 1: enabled)',
  `failed_login_attempts` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `lockout_until` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role` (`role`),
  KEY `idx_users_status` (`status`),
  KEY `idx_users_unit` (`unit_id`),
  KEY `idx_users_username` (`username`),
  KEY `idx_users_last_login` (`last_login_at`),
  CONSTRAINT `fk_users_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Institutional Seed Users (Default password: 'access') - INSERT IGNORE preserves existing user accounts
INSERT IGNORE INTO `users` (`id`, `first_name`, `last_name`, `email`, `password_hash`, `contact_number`, `role`, `unit_id`, `student_id_number`, `student_type`, `employee_type`, `organization_name`, `college`, `id_card_image`, `avatar_path`, `status`, `is_verified`, `failed_login_attempts`, `lockout_until`) VALUES
('a1b2c3d4-e5f6-4a5b-8c9d-0e1f2a3b4c5d', 'Super', 'Administrator', 'superadmin@email.com', '$2y$10$j3II5TwLDUVkrOcWOKoHPeJJx47imfwZnD6chpP1rByVbkgMnWDoi', '09123456789', 'superadmin', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Active', 1, 0, NULL),
('f12d1cfd-a338-41ca-88de-b29ea8e71f33', 'GSO', 'Director', 'director@email.com', '$2y$10$j3II5TwLDUVkrOcWOKoHPeJJx47imfwZnD6chpP1rByVbkgMnWDoi', NULL, 'director', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Active', 1, 0, NULL),
('cfcb614f-ebd4-43ee-afe8-39fb18516ad3', 'FGMU', 'Admin', 'fgmu-admin@email.com', '$2y$10$j3II5TwLDUVkrOcWOKoHPeJJx47imfwZnD6chpP1rByVbkgMnWDoi', NULL, 'admin', 1, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Active', 1, 0, NULL),
('5322c820-a591-452a-be5c-cedb24b45f71', 'LEAU', 'Admin', 'leau-admin@email.com', '$2y$10$j3II5TwLDUVkrOcWOKoHPeJJx47imfwZnD6chpP1rByVbkgMnWDoi', NULL, 'admin', 2, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Active', 1, 0, NULL),
('e6f927fb-aec7-4ab9-85a9-9af83f1d4dc9', 'SSU', 'Admin', 'ssu-admin@email.com', '$2y$10$j3II5TwLDUVkrOcWOKoHPeJJx47imfwZnD6chpP1rByVbkgMnWDoi', NULL, 'admin', 3, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Active', 1, 0, NULL),
('3a0adf0b-a3ee-4e4a-862e-3d9ca05be3e5', 'University', 'Requestor', 'enduser@email.com', '$2y$10$j3II5TwLDUVkrOcWOKoHPeJJx47imfwZnD6chpP1rByVbkgMnWDoi', '09171234567', 'employee', NULL, 'EMP-2301', NULL, 'Teaching Staff', NULL, 'College of Information Sciences (CIS)', NULL, NULL, 'Active', 1, 0, NULL);

-- Table structure for table `personnel`
CREATE TABLE IF NOT EXISTS `personnel` (
  `id` varchar(36) NOT NULL,
  `user_id` varchar(36) DEFAULT NULL,
  `unit_id` int(11) UNSIGNED NOT NULL,
  `name` varchar(255) NOT NULL,
  `specialty` varchar(100) NOT NULL,
  `status` enum('available','working','on_leave') NOT NULL DEFAULT 'available',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_personnel_user` (`user_id`),
  KEY `idx_personnel_unit_status` (`unit_id`,`status`),
  CONSTRAINT `fk_personnel_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `personnel_categories`
CREATE TABLE IF NOT EXISTS `personnel_categories` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `unit_id` int(11) UNSIGNED NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `supported_services` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_category_unit` (`unit_id`,`name`),
  CONSTRAINT `fk_categories_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `personnel_categories` (`id`, `unit_id`, `name`, `is_system`, `supported_services`) VALUES
(1, 1, 'Plumber', 1, '["Plumbing & Sanitary Works"]'),
(2, 1, 'Electrician', 1, '["Electrical Work", "Electronics & Communication Works"]'),
(3, 1, 'Carpenter', 1, '["Carpentry & Joinery"]'),
(4, 1, 'Mason', 1, '["Masonry Works", "Concrete Works"]'),
(5, 1, 'Painter', 1, '["Painting Works"]'),
(6, 1, 'Welder', 1, '["Welding & Tinsmith Works"]'),
(7, 1, 'Refrigeration & Aircon Technician', 1, '["Mechanical Works"]'),
(8, 2, 'Landscaper', 1, '["Planting/ Landscaping", "Borrowing of plants"]'),
(9, 2, 'Groundskeeper', 1, '["Mowing/ Weeding", "Pruning/ Cutting"]'),
(10, 1, 'Janitor', 1, '["Cleaning/ Grubbing", "Disinfection"]'),
(11, 1, 'Hauler / Logistics', 1, '["Hauling"]'),
(12, 2, 'Stage & Hall Decorator', 1, '["Stage & Hall Decoration"]'),
(13, 2, 'Tool & Equipment Custodian', 1, '["Borrowing of tools/ equipment", "Borrowing of plants"]');

-- ----------------------------------------------------------------------------
-- 2. BORROWING SYSTEM TABLES (LEAU)
-- ----------------------------------------------------------------------------

-- Table structure for table `inventory_items`
CREATE TABLE IF NOT EXISTS `inventory_items` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `unit_id` int(11) UNSIGNED NOT NULL DEFAULT 2,
  `name` varchar(255) NOT NULL,
  `model` varchar(255) DEFAULT NULL,
  `category` enum('tools','equipment','plants','materials','others') NOT NULL DEFAULT 'tools',
  `serial_number` varchar(150) DEFAULT NULL,
  `quantity_total` int(11) UNSIGNED NOT NULL DEFAULT 1,
  `quantity_available` int(11) UNSIGNED NOT NULL DEFAULT 1,
  `condition_status` enum('excellent','good','fair','needs_repair','retired') NOT NULL DEFAULT 'good',
  `location` varchar(255) DEFAULT NULL COMMENT 'Storage location within LEAU',
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` varchar(36) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_inventory_unit` (`unit_id`),
  KEY `idx_inventory_category` (`category`),
  KEY `idx_inventory_available` (`quantity_available`),
  CONSTRAINT `fk_inventory_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_inventory_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `borrowing_requests`
CREATE TABLE IF NOT EXISTS `borrowing_requests` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL UNIQUE,
  `borrower_name` varchar(255) NOT NULL,
  `borrower_id_number` varchar(50) NOT NULL DEFAULT '',
  `borrower_type` enum('student','faculty','staff') NOT NULL DEFAULT 'student',
  `department_major` varchar(150) DEFAULT NULL,
  `borrower_email` varchar(255) NOT NULL DEFAULT '',
  `borrower_contact` varchar(30) NOT NULL DEFAULT '',
  `item_name_requested` varchar(255) NOT NULL,
  `item_model_requested` varchar(255) DEFAULT NULL,
  `quantity_needed` int(11) UNSIGNED NOT NULL DEFAULT 1,
  `purpose_project` text NOT NULL,
  `date_needed` date NOT NULL,
  `expected_return_date` date NOT NULL,
  `terms_agreed` tinyint(1) NOT NULL DEFAULT 0,
  `terms_agreed_at` datetime DEFAULT NULL,
  `status` enum('pending_director','approved_director','declined_director','inventory_assigned','ready_for_pickup','picked_up','returned','overdue','cancelled') NOT NULL DEFAULT 'pending_director',
  `assigned_inventory_id` int(11) UNSIGNED DEFAULT NULL,
  `assigned_quantity` int(11) UNSIGNED DEFAULT NULL,
  `picked_up_at` datetime DEFAULT NULL,
  `picked_up_by` varchar(36) DEFAULT NULL,
  `returned_at` datetime DEFAULT NULL,
  `returned_by` varchar(36) DEFAULT NULL,
  `return_condition` enum('excellent','good','fair','damaged','lost') DEFAULT NULL,
  `return_notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_borrowing_ticket` (`ticket_id`),
  KEY `idx_borrowing_inventory` (`assigned_inventory_id`),
  KEY `idx_borrowing_status` (`status`),
  KEY `idx_borrowing_dates` (`date_needed`, `expected_return_date`),
  KEY `idx_borrowing_status_return` (`status`, `expected_return_date`),
  CONSTRAINT `fk_borrowing_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_borrowing_inventory` FOREIGN KEY (`assigned_inventory_id`) REFERENCES `inventory_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_borrowing_picked_by` FOREIGN KEY (`picked_up_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_borrowing_returned_by` FOREIGN KEY (`returned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `borrowing_attachments`
CREATE TABLE IF NOT EXISTS `borrowing_attachments` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `borrowing_request_id` int(11) UNSIGNED NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_type` varchar(100) DEFAULT NULL,
  `file_size_bytes` int(11) UNSIGNED DEFAULT NULL,
  `attachment_type` enum('usage_photos','event_documents','project_docs','others') NOT NULL DEFAULT 'others',
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_b_att_request` (`borrowing_request_id`),
  CONSTRAINT `fk_b_att_request` FOREIGN KEY (`borrowing_request_id`) REFERENCES `borrowing_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `borrowing_history`
CREATE TABLE IF NOT EXISTS `borrowing_history` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `borrowing_request_id` int(11) UNSIGNED NOT NULL,
  `action` varchar(100) NOT NULL,
  `performed_by` varchar(36) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `previous_status` varchar(50) DEFAULT NULL,
  `new_status` varchar(50) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_b_hist_request` (`borrowing_request_id`),
  KEY `idx_b_hist_user` (`performed_by`),
  CONSTRAINT `fk_b_hist_request` FOREIGN KEY (`borrowing_request_id`) REFERENCES `borrowing_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_b_hist_user` FOREIGN KEY (`performed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. TICKETING ENGINE & ATTACHMENTS
-- ----------------------------------------------------------------------------

-- Table structure for table `tickets`
CREATE TABLE IF NOT EXISTS `tickets` (
  `id` varchar(60) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `unit_id` int(11) UNSIGNED NOT NULL,
  `title` varchar(255) NOT NULL,
  `service_type` varchar(150) NOT NULL,
  `is_recategorized` tinyint(1) NOT NULL DEFAULT 0,
  `original_service_type` varchar(150) DEFAULT NULL,
  `recategorized_at` datetime DEFAULT NULL,
  `recategorized_by` varchar(36) DEFAULT NULL,
  `recategorization_reason` text DEFAULT NULL,
  `description` text NOT NULL,
  `status` enum('pending','approved','processing','resolved','closed','declined','cancelled') NOT NULL DEFAULT 'pending',
  `status_label` varchar(100) NOT NULL DEFAULT 'Pending Approval',
  `is_emergency` tinyint(1) NOT NULL DEFAULT 0,
  `is_under_inspection` tinyint(1) NOT NULL DEFAULT 0,
  `is_approval_delayed` tinyint(1) NOT NULL DEFAULT 0,
  `approval_delay_reason` text DEFAULT NULL,
  `approval_delayed_at` datetime DEFAULT NULL,
  `approval_delayed_by` varchar(36) DEFAULT NULL,
  `required_materials_status` varchar(30) NOT NULL DEFAULT 'none',
  `required_materials_notes` text DEFAULT NULL,
  `required_materials_requested_at` datetime DEFAULT NULL,
  `required_materials_requested_by` varchar(36) DEFAULT NULL,
  `required_materials_confirmed_at` datetime DEFAULT NULL,
  `required_materials_confirmed_by` varchar(36) DEFAULT NULL,
  `requestor_materials_note` text DEFAULT NULL,
  `is_escalated_to_director` tinyint(1) NOT NULL DEFAULT 0,
  `escalation_reason` text DEFAULT NULL,
  `escalated_at` datetime DEFAULT NULL,
  `escalated_by` varchar(36) DEFAULT NULL,
  `verification_status` enum('pending_report','pending_verification','verified_closed') NOT NULL DEFAULT 'pending_report',
  `accomplishment_report_path` varchar(255) DEFAULT NULL,
  `accomplishment_notes` text DEFAULT NULL,
  `verified_by_user_id` varchar(36) DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `decline_reason` text DEFAULT NULL,
  `current_step` int(1) NOT NULL DEFAULT 1,
  `eodb_tier` varchar(50) DEFAULT NULL,
  `eodb_days` int(11) DEFAULT 3,
  `target_completion_date` datetime DEFAULT NULL,
  `location` varchar(255) DEFAULT NULL,
  `office_room` varchar(100) DEFAULT NULL,
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `materials_logged` tinyint(1) NOT NULL DEFAULT 0,
  `is_labor_only` tinyint(1) NOT NULL DEFAULT 0,
  `materials_stage` varchar(20) NOT NULL DEFAULT 'none',
  `is_under_investigation` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'SSU only: 1 when flagged for active investigation',
  `ssu_notation` text DEFAULT NULL COMMENT 'SSU only: staff recommendation/notation communicated to reporter',
  `staff_notation` text DEFAULT NULL COMMENT 'Staff notation/update communicated to requester',
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` varchar(36) DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `is_project` tinyint(1) NOT NULL DEFAULT 0,
  `project_title` varchar(255) DEFAULT NULL,
  `project_target_duration` varchar(100) DEFAULT NULL,
  `project_target_date` date DEFAULT NULL,
  `project_manpower` varchar(255) DEFAULT NULL,
  `project_remarks` text DEFAULT NULL,
  `project_actual_start` date DEFAULT NULL,
  `project_actual_completion` date DEFAULT NULL,
  `project_working_days` int(11) DEFAULT NULL,
  `extension_days` int(11) NOT NULL DEFAULT 0,
  `extended_completion_date` date DEFAULT NULL,
  `extension_reason` text DEFAULT NULL,
  `overtime_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_tickets_user` (`user_id`),
  KEY `idx_tickets_unit_status` (`unit_id`,`status`),
  KEY `idx_tickets_archived` (`is_archived`),
  KEY `idx_tickets_investigating` (`unit_id`,`is_under_investigation`,`is_archived`),
  KEY `idx_tickets_is_under_inspection` (`is_under_inspection`),
  KEY `idx_tickets_inspection` (`unit_id`,`is_under_inspection`,`is_archived`),
  KEY `idx_tickets_approval_delayed` (`is_approval_delayed`),
  KEY `idx_tickets_escalated` (`is_escalated_to_director`),
  KEY `idx_tickets_verified_by` (`verified_by_user_id`),
  KEY `idx_tickets_submitted` (`submitted_at`),
  KEY `idx_tickets_project_status_sub` (`is_project`,`status`,`submitted_at`),
  KEY `idx_tickets_unit_arch_status` (`unit_id`,`is_archived`,`status`),
  KEY `idx_tickets_user_arch_sub` (`user_id`,`is_archived`,`submitted_at`),
  CONSTRAINT `fk_tickets_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tickets_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tickets_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tickets_verified_by` FOREIGN KEY (`verified_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_tickets_delayed_by` FOREIGN KEY (`approval_delayed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_tickets_escalated_by` FOREIGN KEY (`escalated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `ticket_attachments`
CREATE TABLE IF NOT EXISTS `ticket_attachments` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` text NOT NULL,
  `file_type` varchar(100) DEFAULT NULL,
  `file_size_bytes` bigint(20) UNSIGNED DEFAULT NULL,
  `is_encrypted` tinyint(1) NOT NULL DEFAULT 0,
  `encryption_iv` varchar(64) DEFAULT NULL,
  `encryption_tag` varchar(64) DEFAULT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_attachments_ticket` (`ticket_id`),
  CONSTRAINT `fk_attachments_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `fgmu_ticket_details`
CREATE TABLE IF NOT EXISTS `fgmu_ticket_details` (
  `ticket_id` varchar(60) NOT NULL,
  `college_building` varchar(255) NOT NULL DEFAULT '',
  `office_room` varchar(100) NOT NULL DEFAULT '',
  `source_of_fund` varchar(150) DEFAULT NULL,
  `jr_no` varchar(60) DEFAULT NULL,
  PRIMARY KEY (`ticket_id`),
  CONSTRAINT `fk_fgmu_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `leau_ticket_details`
CREATE TABLE IF NOT EXISTS `leau_ticket_details` (
  `ticket_id` varchar(60) NOT NULL,
  `college_building` varchar(255) NOT NULL DEFAULT '',
  `office_room` varchar(100) NOT NULL DEFAULT '',
  `source_of_fund` varchar(150) DEFAULT NULL,
  PRIMARY KEY (`ticket_id`),
  CONSTRAINT `fk_leau_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `ssu_incident_details`
CREATE TABLE IF NOT EXISTS `ssu_incident_details` (
  `ticket_id` varchar(60) NOT NULL,
  `other_incident` text DEFAULT NULL,
  `other_information` text DEFAULT NULL,
  `follow_up` tinyint(1) NOT NULL DEFAULT 0,
  `who_involved` text DEFAULT NULL,
  `where_occurred` text NOT NULL,
  `when_occurred` varchar(150) NOT NULL,
  `how_narrative` text NOT NULL,
  `reporter_name` varchar(255) NOT NULL,
  `reporter_signature` longtext DEFAULT NULL,
  PRIMARY KEY (`ticket_id`),
  CONSTRAINT `fk_ssu_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- SSU Lookups and Bridge Tables (Exact schema matching CI4 migrations)
-- ----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `ssu_incident_types` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `type_name` varchar(150) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ssu_incident_type_name` (`type_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ssu_incident_types` (`id`, `type_name`) VALUES
(1, 'Theft / Robbery'),
(2, 'Vandalism / Property Damage'),
(3, 'Physical Assault / Altercation'),
(4, 'Trespassing / Unauthorized Entry'),
(5, 'Road Accident / Vehicular Collision'),
(6, 'Medical Emergency / Injury'),
(7, 'Fire / Hazard Alert'),
(8, 'Other Security Concern');

CREATE TABLE IF NOT EXISTS `ssu_incident_type_items` (
  `ticket_id` varchar(60) NOT NULL,
  `incident_type_id` int(11) UNSIGNED NOT NULL,
  PRIMARY KEY (`ticket_id`, `incident_type_id`),
  KEY `idx_ssu_iti_type` (`incident_type_id`),
  CONSTRAINT `fk_ssu_iti_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `ssu_incident_details` (`ticket_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ssu_iti_type` FOREIGN KEY (`incident_type_id`) REFERENCES `ssu_incident_types` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ssu_incident_issues` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `issue_name` varchar(150) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ssu_incident_issue_name` (`issue_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ssu_incident_issues` (`id`, `issue_name`) VALUES
(1, 'Lost / Stolen Personal Belongings'),
(2, 'Damaged University Facilities / Equipment'),
(3, 'Safety Policy Violation'),
(4, 'Traffic Regulation Violation'),
(5, 'Suspicious Activity Observed');

CREATE TABLE IF NOT EXISTS `ssu_incident_issue_items` (
  `ticket_id` varchar(60) NOT NULL,
  `issue_id` int(11) UNSIGNED NOT NULL,
  PRIMARY KEY (`ticket_id`, `issue_id`),
  KEY `idx_ssu_iii_issue` (`issue_id`),
  CONSTRAINT `fk_ssu_iii_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `ssu_incident_details` (`ticket_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ssu_iii_issue` FOREIGN KEY (`issue_id`) REFERENCES `ssu_incident_issues` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ssu_incident_roles` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `role_name` varchar(150) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ssu_incident_role_name` (`role_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `ssu_incident_roles` (`id`, `role_name`) VALUES
(1, 'Victim / Complainant'),
(2, 'Eyewitness'),
(3, 'Security Officer on Duty'),
(4, 'Responding Personnel');

CREATE TABLE IF NOT EXISTS `ssu_incident_role_items` (
  `ticket_id` varchar(60) NOT NULL,
  `role_id` int(11) UNSIGNED NOT NULL,
  PRIMARY KEY (`ticket_id`, `role_id`),
  KEY `idx_ssu_iri_role` (`role_id`),
  CONSTRAINT `fk_ssu_iri_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `ssu_incident_details` (`ticket_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ssu_iri_role` FOREIGN KEY (`role_id`) REFERENCES `ssu_incident_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. DISPATCHING, ASSIGNMENTS & MATERIALS
-- ----------------------------------------------------------------------------

-- Table structure for table `ticket_collaborations`
CREATE TABLE IF NOT EXISTS `ticket_collaborations` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `requesting_unit_id` int(11) UNSIGNED NOT NULL,
  `collaborating_unit_id` int(11) UNSIGNED NOT NULL,
  `requested_by` varchar(36) DEFAULT NULL,
  `reason` text NOT NULL,
  `scope_of_work` text DEFAULT NULL,
  `status` enum('pending','accepted','declined','completed','cancelled') NOT NULL DEFAULT 'pending',
  `response_notes` text DEFAULT NULL,
  `responded_by` varchar(36) DEFAULT NULL,
  `responded_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_collab_ticket` (`ticket_id`),
  KEY `idx_collab_collab_unit` (`collaborating_unit_id`, `status`),
  KEY `idx_collab_req_unit` (`requesting_unit_id`, `status`),
  CONSTRAINT `fk_collab_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_collab_req_unit` FOREIGN KEY (`requesting_unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_collab_collab_unit` FOREIGN KEY (`collaborating_unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `ticket_assignments`
CREATE TABLE IF NOT EXISTS `ticket_assignments` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `personnel_id` varchar(36) NOT NULL,
  `implementation_date` varchar(100) DEFAULT NULL,
  `working_days` int(11) DEFAULT NULL,
  `overtime_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
  `is_reassigned` tinyint(1) NOT NULL DEFAULT 0,
  `reassigned_from_id` varchar(36) DEFAULT NULL,
  `reassigned_reason` text DEFAULT NULL,
  `dispatcher_notes` text DEFAULT NULL,
  `task_notes` varchar(255) DEFAULT NULL,
  `is_emergency` tinyint(1) NOT NULL DEFAULT 0,
  `queue_order` int(11) NOT NULL DEFAULT 1,
  `status` varchar(30) NOT NULL DEFAULT 'active',
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `dispatched_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_assignments_ticket` (`ticket_id`),
  KEY `idx_assignments_personnel` (`personnel_id`),
  KEY `idx_assignments_reassigned_from` (`reassigned_from_id`),
  KEY `idx_ta_personnel_completed` (`personnel_id`,`completed_at`),
  KEY `idx_ta_ticket_completed` (`ticket_id`,`completed_at`),
  CONSTRAINT `fk_assignment_personnel` FOREIGN KEY (`personnel_id`) REFERENCES `personnel` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignment_reassigned_from` FOREIGN KEY (`reassigned_from_id`) REFERENCES `personnel` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_assignment_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `ticket_materials`
CREATE TABLE IF NOT EXISTS `ticket_materials` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `assignment_id` int(11) UNSIGNED DEFAULT NULL,
  `material_name` varchar(255) NOT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT 1.00,
  `unit_measurement` varchar(50) DEFAULT NULL,
  `unit_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `stage` varchar(20) NOT NULL DEFAULT 'assessment',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_materials_ticket` (`ticket_id`),
  KEY `idx_materials_assignment` (`assignment_id`),
  CONSTRAINT `fk_materials_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_materials_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `ticket_assignments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `ticket_required_materials`
CREATE TABLE IF NOT EXISTS `ticket_required_materials` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `catalog_material_id` int(11) UNSIGNED DEFAULT NULL,
  `material_name` varchar(255) NOT NULL,
  `quantity` decimal(10,2) NOT NULL DEFAULT 1.00,
  `unit_measurement` varchar(50) NOT NULL DEFAULT 'pcs',
  `inventory_status` varchar(30) NOT NULL DEFAULT 'empty',
  `gso_available_qty` int(11) DEFAULT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `is_requestor_provided` tinyint(1) NOT NULL DEFAULT 0,
  `provided_confirmed_at` datetime DEFAULT NULL,
  `created_by` varchar(36) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_trm_ticket` (`ticket_id`),
  KEY `idx_trm_catalog` (`catalog_material_id`),
  CONSTRAINT `fk_trm_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. FEEDBACK, QUALITY ASSURANCE & AUDIT LOGS
-- ----------------------------------------------------------------------------

-- Table structure for table `ticket_feedbacks`
CREATE TABLE IF NOT EXISTS `ticket_feedbacks` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `completion_status` enum('early','on-time','beyond-time','not-completed') NOT NULL DEFAULT 'on-time',
  `courtesy_rating` tinyint(3) UNSIGNED NOT NULL DEFAULT 5,
  `quality_rating` tinyint(3) UNSIGNED NOT NULL DEFAULT 5,
  `efficiency_rating` tinyint(3) UNSIGNED NOT NULL DEFAULT 5,
  `timeliness_rating` tinyint(3) UNSIGNED NOT NULL DEFAULT 5,
  `cleanliness_rating` tinyint(3) UNSIGNED NOT NULL DEFAULT 5,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_feedback_ticket` (`ticket_id`),
  KEY `idx_feedbacks_user` (`user_id`),
  CONSTRAINT `fk_feedback_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_feedback_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `feedback_delay_reasons`
CREATE TABLE IF NOT EXISTS `feedback_delay_reasons` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `reason_code` varchar(60) NOT NULL,
  `reason_label` varchar(200) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_delay_reason_code` (`reason_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `feedback_delay_reasons` (`id`, `reason_code`, `reason_label`) VALUES
(1, 'personnelAbsent', 'Assigned personnel was absent or unavailable'),
(2, 'extendedBreak', 'Personnel took extended breaks during the repair/task'),
(3, 'additionalWork', 'Unexpected additional work or complications arose'),
(4, 'lackDays', 'Insufficient number of days allotted for the job scope'),
(5, 'lackMaterials', 'Delay due to lack of replacement parts or materials'),
(6, 'lackSkills', 'Required specialized tools or external expertise');

-- Table structure for table `ticket_feedback_delay_items`
CREATE TABLE IF NOT EXISTS `ticket_feedback_delay_items` (
  `feedback_id` int(11) UNSIGNED NOT NULL,
  `delay_reason_id` int(11) UNSIGNED NOT NULL,
  PRIMARY KEY (`feedback_id`, `delay_reason_id`),
  KEY `idx_tfdi_reason` (`delay_reason_id`),
  CONSTRAINT `fk_tfdi_feedback` FOREIGN KEY (`feedback_id`) REFERENCES `ticket_feedbacks` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tfdi_reason` FOREIGN KEY (`delay_reason_id`) REFERENCES `feedback_delay_reasons` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `ticket_logs`
CREATE TABLE IF NOT EXISTS `ticket_logs` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id` varchar(60) NOT NULL,
  `user_id` varchar(36) DEFAULT NULL,
  `action` varchar(100) NOT NULL,
  `details` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_logs_ticket` (`ticket_id`),
  KEY `idx_logs_user` (`user_id`),
  KEY `idx_tlogs_action_ticket_id` (`action`,`ticket_id`,`id`),
  KEY `idx_tlogs_created_at` (`created_at`),
  CONSTRAINT `fk_logs_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `account_activity_logs`
CREATE TABLE IF NOT EXISTS `account_activity_logs` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id` varchar(36) DEFAULT NULL,
  `target_user_id` varchar(36) DEFAULT NULL,
  `event_type` varchar(64) NOT NULL,
  `severity` enum('info','notice','warning','critical') NOT NULL DEFAULT 'info',
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `device_summary` varchar(128) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `metadata` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_aal_actor` (`actor_id`),
  KEY `idx_aal_target` (`target_user_id`),
  KEY `idx_aal_event` (`event_type`),
  KEY `idx_aal_severity` (`severity`),
  KEY `idx_aal_created` (`created_at`),
  CONSTRAINT `fk_aal_actor` FOREIGN KEY (`actor_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_aal_target` FOREIGN KEY (`target_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. SYSTEM, AUTHENTICATION & SECURITY
-- ----------------------------------------------------------------------------

-- Table structure for table `user_sessions`
CREATE TABLE IF NOT EXISTS `user_sessions` (
  `id` varchar(36) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `session_id` varchar(64) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_activity` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_sessions_user` (`user_id`),
  KEY `idx_user_sessions_sid` (`session_id`),
  CONSTRAINT `fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `notifications`
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` varchar(36) NOT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'info',
  `title` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `link` varchar(255) DEFAULT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user` (`user_id`),
  KEY `idx_notifications_user_read_id` (`user_id`,`is_read`,`id`),
  KEY `idx_notifications_user_id_desc` (`user_id`,`id`),
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `otp_codes`
CREATE TABLE IF NOT EXISTS `otp_codes` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `code` varchar(50) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `user_data` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_otp_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `system_settings`
CREATE TABLE IF NOT EXISTS `system_settings` (
  `key` varchar(100) NOT NULL,
  `value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed system configuration defaults - ON DUPLICATE KEY UPDATE protects live configured values
INSERT INTO `system_settings` (`key`, `value`, `description`) VALUES
('jwt_access_ttl', '3600', 'Access token lifetime in seconds (default: 1 hour)'),
('jwt_refresh_ttl', '604800', 'Refresh token lifetime in seconds (default: 7 days)'),
('resend_api_key', '', 'API Key for Resend email notification service'),
('resend_from_email', 'GSO E-Ticketing <onboarding@resend.dev>', 'Sender email address for outgoing system emails'),
('resend_notifications_enabled', '1', 'Global toggle for email notification dispatch (1 = active, 0 = paused)'),
('google_drive_folder_id', NULL, 'Target Google Drive folder ID for cloud database backups'),
('google_drive_credentials_json', NULL, 'Google Cloud Service Account JSON credentials'),
('maintenance_mode', '0', 'Emergency or scheduled maintenance mode switch (1 = active, 0 = inactive)'),
('maintenance_message', 'The GSO E-Ticketing System is currently undergoing maintenance and database synchronization. Please check back shortly.', 'Announcement message displayed to users during maintenance mode'),
('maintenance_countdown_seconds', '30', 'Countdown in seconds provided to active users before automated session logout'),
('maintenance_activated_at', NULL, 'Timestamp when maintenance mode was initiated')
ON DUPLICATE KEY UPDATE `description` = VALUES(`description`);

-- Table structure for table `password_resets`
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `token` varchar(128) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_password_resets_email` (`email`),
  KEY `idx_password_resets_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table structure for table `system_backups`
CREATE TABLE IF NOT EXISTS `system_backups` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size_bytes` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `backup_type` enum('manual','scheduled') NOT NULL DEFAULT 'manual',
  `backup_category` enum('database','media','full') NOT NULL DEFAULT 'database',
  `tables_included` text DEFAULT NULL,
  `google_drive_file_id` varchar(255) DEFAULT NULL,
  `google_drive_link` text DEFAULT NULL,
  `google_drive_status` enum('not_configured','pending','uploaded','failed') NOT NULL DEFAULT 'not_configured',
  `google_drive_error` text DEFAULT NULL,
  `status` enum('completed','in_progress','failed') NOT NULL DEFAULT 'completed',
  `notes` varchar(255) DEFAULT NULL,
  `created_by` varchar(36) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_backups_created` (`created_at`),
  KEY `idx_backups_status` (`status`),
  KEY `fk_backups_user` (`created_by`),
  CONSTRAINT `fk_backups_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- Table structure for table `catalog_materials` (Central Editing Hub)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `catalog_materials` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `unit_code` varchar(10) NOT NULL COMMENT 'Sub-unit identifier: FGMU or LEAU',
  `category` varchar(60) NOT NULL,
  `name` varchar(255) NOT NULL,
  `unit` varchar(50) NOT NULL DEFAULT 'pcs',
  `default_price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `quantity_available` int(11) UNSIGNED NOT NULL DEFAULT 50,
  `quantity_total` int(11) UNSIGNED NOT NULL DEFAULT 50,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_catalog_unit_active` (`unit_code`, `is_active`),
  KEY `idx_catalog_category` (`category`),
  KEY `idx_catalog_name` (`name`),
  KEY `idx_catalog_quantities` (`quantity_available`, `quantity_total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Baseline catalog materials seed with initial available quantities
INSERT IGNORE INTO `catalog_materials` (`id`, `unit_code`, `category`, `name`, `unit`, `default_price`, `quantity_available`, `quantity_total`, `is_active`) VALUES
(1, 'FGMU', 'Plumbing', 'PVC Pipe 1/2 inch', 'lengths', 120.00, 50, 50, 1),
(2, 'FGMU', 'Plumbing', 'PVC Pipe 3/4 inch', 'lengths', 165.00, 50, 50, 1),
(3, 'FGMU', 'Plumbing', 'PVC Pipe 1 inch', 'lengths', 220.00, 50, 50, 1),
(4, 'FGMU', 'Plumbing', 'PVC Elbow 1/2 inch', 'pcs', 15.00, 50, 50, 1),
(5, 'FGMU', 'Plumbing', 'PVC Elbow 3/4 inch', 'pcs', 20.00, 50, 50, 1),
(6, 'FGMU', 'Plumbing', 'PVC Tee 1/2 inch', 'pcs', 18.00, 50, 50, 1),
(7, 'FGMU', 'Plumbing', 'PVC Coupling 1/2 inch', 'pcs', 12.00, 50, 50, 1),
(8, 'FGMU', 'Plumbing', 'PVC Union 1/2 inch', 'pcs', 45.00, 50, 50, 1),
(9, 'FGMU', 'Plumbing', 'PVC Cement (Solvent)', 'cans', 85.00, 50, 50, 1),
(10, 'FGMU', 'Plumbing', 'Teflon Tape', 'rolls', 25.00, 50, 50, 1),
(11, 'FGMU', 'Plumbing', 'Gate Valve 1/2 inch', 'pcs', 280.00, 50, 50, 1),
(12, 'FGMU', 'Plumbing', 'Ball Valve 1/2 inch', 'pcs', 180.00, 50, 50, 1),
(13, 'FGMU', 'Plumbing', 'Faucet (Lavatory)', 'pcs', 350.00, 50, 50, 1),
(14, 'FGMU', 'Plumbing', 'Faucet (Kitchen Hose Bibb)', 'pcs', 220.00, 50, 50, 1),
(15, 'FGMU', 'Plumbing', 'Angle Valve 1/2 inch', 'pcs', 140.00, 50, 50, 1),
(16, 'FGMU', 'Plumbing', 'Flexible Hose 1/2 inch', 'pcs', 130.00, 50, 50, 1),
(17, 'FGMU', 'Plumbing', 'P-Trap (Lavatory)', 'pcs', 190.00, 50, 50, 1),
(18, 'FGMU', 'Plumbing', 'Floor Drain 4x4 Stainless', 'pcs', 160.00, 50, 50, 1),
(19, 'FGMU', 'Electrical', 'THHN Wire #12 (3.5mm²)', 'meters', 38.00, 50, 50, 1),
(20, 'FGMU', 'Electrical', 'THHN Wire #14 (2.0mm²)', 'meters', 28.00, 50, 50, 1),
(21, 'FGMU', 'Electrical', 'THHN Wire #10 (5.5mm²)', 'meters', 55.00, 50, 50, 1),
(22, 'FGMU', 'Electrical', 'PVC Conduit Pipe 1/2 inch', 'lengths', 95.00, 50, 50, 1),
(23, 'FGMU', 'Electrical', 'Junction Box 4x4', 'pcs', 35.00, 50, 50, 1),
(24, 'FGMU', 'Electrical', 'Utility Box 2x4', 'pcs', 25.00, 50, 50, 1),
(25, 'FGMU', 'Electrical', 'Switch (Single Pole)', 'pcs', 95.00, 50, 50, 1),
(26, 'FGMU', 'Electrical', 'Switch (3-Way)', 'pcs', 135.00, 50, 50, 1),
(27, 'FGMU', 'Electrical', 'Outlet (Duplex Grounded)', 'pcs', 160.00, 50, 50, 1),
(28, 'FGMU', 'Electrical', 'Circuit Breaker 20A Plug-in', 'pcs', 240.00, 50, 50, 1),
(29, 'FGMU', 'Electrical', 'Circuit Breaker 30A Plug-in', 'pcs', 260.00, 50, 50, 1),
(30, 'FGMU', 'Electrical', 'Electrical Tape (Big)', 'rolls', 45.00, 50, 50, 1),
(31, 'FGMU', 'Electrical', 'LED Bulb 9W Daylight', 'pcs', 110.00, 50, 50, 1),
(32, 'FGMU', 'Electrical', 'LED Bulb 18W Daylight', 'pcs', 180.00, 50, 50, 1),
(33, 'FGMU', 'Electrical', 'LED Tube 18W (T8)', 'pcs', 220.00, 50, 50, 1),
(34, 'FGMU', 'Electrical', 'LED Panel Light 18W Surface', 'pcs', 450.00, 50, 50, 1),
(35, 'FGMU', 'Carpentry', 'Marine Plywood 1/4 inch', 'sheets', 420.00, 50, 50, 1),
(36, 'FGMU', 'Carpentry', 'Marine Plywood 1/2 inch', 'sheets', 780.00, 50, 50, 1),
(37, 'FGMU', 'Carpentry', 'Marine Plywood 3/4 inch', 'sheets', 1250.00, 50, 50, 1),
(38, 'FGMU', 'Carpentry', 'Gypsum Board 1/2 inch', 'sheets', 390.00, 50, 50, 1),
(39, 'FGMU', 'Carpentry', 'Metal Stud 2x3', 'lengths', 160.00, 50, 50, 1),
(40, 'FGMU', 'Carpentry', 'Black Screw 1 inch', 'boxes', 180.00, 50, 50, 1),
(41, 'FGMU', 'Carpentry', 'Concrete Nail 2 inch', 'kg', 90.00, 50, 50, 1),
(42, 'FGMU', 'Carpentry', 'Common Nail 2 inch', 'kg', 75.00, 50, 50, 1),
(43, 'FGMU', 'Carpentry', 'Common Nail 3 inch', 'kg', 75.00, 50, 50, 1),
(44, 'FGMU', 'Carpentry', 'Door Knob (Heavy Duty Lockset)', 'pcs', 550.00, 50, 50, 1),
(45, 'FGMU', 'Carpentry', 'Door Hinge 3.5x3.5 Stainless', 'pairs', 140.00, 50, 50, 1),
(46, 'FGMU', 'Carpentry', 'Door Closer Pneumatic', 'pcs', 850.00, 50, 50, 1),
(47, 'FGMU', 'Carpentry', 'Padlock Heavy Duty 50mm', 'pcs', 280.00, 50, 50, 1),
(48, 'FGMU', 'Masonry', 'Portland Cement (Type 1)', 'bags', 250.00, 50, 50, 1),
(49, 'FGMU', 'Masonry', 'Washed Sand', 'cu.m.', 850.00, 50, 50, 1),
(50, 'FGMU', 'Masonry', 'Crushed Gravel 3/4', 'cu.m.', 950.00, 50, 50, 1),
(51, 'FGMU', 'Masonry', 'CHB 4 inch', 'pcs', 18.00, 50, 50, 1),
(52, 'FGMU', 'Masonry', 'Deformed Rebar 10mm', 'lengths', 195.00, 50, 50, 1),
(53, 'FGMU', 'Masonry', 'Tie Wire #16', 'kg', 85.00, 50, 50, 1),
(54, 'FGMU', 'Masonry', 'Tile Adhesive (25kg)', 'bags', 290.00, 50, 50, 1),
(55, 'FGMU', 'Masonry', 'Tile Grout (2kg)', 'bags', 95.00, 50, 50, 1),
(56, 'FGMU', 'Painting', 'Flat Latex Paint (White)', 'gallons', 620.00, 50, 50, 1),
(57, 'FGMU', 'Painting', 'Semi-Gloss Latex Paint (White)', 'gallons', 720.00, 50, 50, 1),
(58, 'FGMU', 'Painting', 'Quick Drying Enamel (White)', 'gallons', 780.00, 50, 50, 1),
(59, 'FGMU', 'Painting', 'Epoxy Primer with Catalyst', 'gallons', 850.00, 50, 50, 1),
(60, 'FGMU', 'Painting', 'Paint Thinner', 'gallons', 320.00, 50, 50, 1),
(61, 'FGMU', 'Painting', 'Paint Roller 7 inch with Handle', 'pcs', 95.00, 50, 50, 1),
(62, 'FGMU', 'Painting', 'Paint Brush 2 inch', 'pcs', 45.00, 50, 50, 1),
(63, 'FGMU', 'Painting', 'Paint Brush 3 inch', 'pcs', 65.00, 50, 50, 1),
(64, 'FGMU', 'Painting', 'Sandpaper #120', 'pcs', 18.00, 50, 50, 1),
(65, 'FGMU', 'Painting', 'Polyester Putty with Hardener', 'kg', 195.00, 50, 50, 1),
(66, 'FGMU', 'Aircon', 'Refrigerant R-410A (11.3kg)', 'kg', 480.00, 50, 50, 1),
(67, 'FGMU', 'Aircon', 'Refrigerant R-32', 'kg', 520.00, 50, 50, 1),
(68, 'FGMU', 'Aircon', 'Capacitor Dual 50+5 uF', 'pcs', 380.00, 50, 50, 1),
(69, 'FGMU', 'Aircon', 'Aircon Insulation Tape (Aerotape)', 'rolls', 160.00, 50, 50, 1),
(70, 'FGMU', 'Welding', 'Welding Rod 6013 (Special)', 'kg', 140.00, 50, 50, 1),
(71, 'FGMU', 'Welding', 'Cutting Disc 4 inch', 'pcs', 35.00, 50, 50, 1),
(72, 'FGMU', 'Welding', 'Grinding Disc 4 inch', 'pcs', 45.00, 50, 50, 1),
(73, 'FGMU', 'Welding', 'Angle Bar 1/4 x 1-1/2 x 1-1/2', 'lengths', 620.00, 50, 50, 1),
(74, 'FGMU', 'General', 'Silicone Sealant (Clear)', 'tubes', 165.00, 50, 50, 1),
(75, 'FGMU', 'General', 'Vulca Seal Sealant', 'liters', 240.00, 50, 50, 1),
(76, 'FGMU', 'General', 'Contact Cement (Rugby)', 'cans', 180.00, 50, 50, 1),
(77, 'FGMU', 'General', 'Tox & Screw #8 Set', 'boxes', 140.00, 50, 50, 1),
(78, 'LEAU', 'Grounds Maintenance', 'Nylon Trimmer Line 3.0mm (Grass Cutter)', 'rolls', 350.00, 50, 50, 1),
(79, 'LEAU', 'Grounds Maintenance', 'Grass Cutter Blade (Metal 2-Tooth)', 'pcs', 220.00, 50, 50, 1),
(80, 'LEAU', 'Grounds Maintenance', '2T Engine Oil for Brush Cutters', 'liters', 185.00, 50, 50, 1),
(81, 'LEAU', 'Grounds Maintenance', 'Regular Unleaded Gasoline (Equipment Fuel)', 'liters', 65.00, 50, 50, 1),
(82, 'LEAU', 'Grounds Maintenance', 'Heavy-Duty Garden Waste Sacks', 'pcs', 25.00, 50, 50, 1),
(83, 'LEAU', 'Grounds Maintenance', 'Rake Bamboo / Metal Teeth Replacement', 'pcs', 120.00, 50, 50, 1),
(84, 'LEAU', 'Seedlings & Plants', 'Carabao Grass Sod (Square Foot)', 'sq.ft.', 18.00, 50, 50, 1),
(85, 'LEAU', 'Seedlings & Plants', 'Bermuda Grass Turf Sod', 'sq.ft.', 25.00, 50, 50, 1),
(86, 'LEAU', 'Seedlings & Plants', 'Bougainvillea Potted Shrub', 'pcs', 150.00, 50, 50, 1),
(87, 'LEAU', 'Seedlings & Plants', 'San Francisco Plant (Codiaeum variegatum)', 'pcs', 120.00, 50, 50, 1),
(88, 'LEAU', 'Seedlings & Plants', 'Ficus Hedge Seedlings (Green Island)', 'pcs', 45.00, 50, 50, 1),
(89, 'LEAU', 'Seedlings & Plants', 'Palmera Palm Seedling (Areca)', 'pcs', 280.00, 50, 50, 1),
(90, 'LEAU', 'Seedlings & Plants', 'Yellow Bell Shrub Potted', 'pcs', 95.00, 50, 50, 1),
(91, 'LEAU', 'Seedlings & Plants', 'Ornamental Bamboo Cutting', 'pcs', 75.00, 50, 50, 1),
(92, 'LEAU', 'Soil & Fertilizers', 'Organic Garden Soil / Topsoil', 'bags', 85.00, 50, 50, 1),
(93, 'LEAU', 'Soil & Fertilizers', 'Vermicast Organic Fertilizer (50kg)', 'bags', 320.00, 50, 50, 1),
(94, 'LEAU', 'Soil & Fertilizers', 'Complete Fertilizer 14-14-14', 'kg', 60.00, 50, 50, 1),
(95, 'LEAU', 'Soil & Fertilizers', 'Urea Fertilizer 46-0-0', 'kg', 55.00, 50, 50, 1),
(96, 'LEAU', 'Soil & Fertilizers', 'Carbonized Rice Hull (CRH)', 'bags', 110.00, 50, 50, 1),
(97, 'LEAU', 'Soil & Fertilizers', 'Coco Coir Dust / Fiber', 'bags', 95.00, 50, 50, 1),
(98, 'LEAU', 'Soil & Fertilizers', 'Black Seedling Nursery Bags 4x6', 'packs', 80.00, 50, 50, 1),
(99, 'LEAU', 'Tree Care', 'Chainsaw Bar & Chain Oil', 'liters', 220.00, 50, 50, 1),
(100, 'LEAU', 'Tree Care', 'Tree Wound Pruning Sealant / Tar', 'cans', 290.00, 50, 50, 1),
(101, 'LEAU', 'Tree Care', 'Heavy-Duty Tree Climbing / Pulling Rope (16mm)', 'meters', 65.00, 50, 50, 1),
(102, 'LEAU', 'Tree Care', 'Heavy Duty Burlap Wrap', 'rolls', 380.00, 50, 50, 1),
(103, 'LEAU', 'Tree Care', 'Tree Stake Bamboo Posts 2-meter', 'pcs', 45.00, 50, 50, 1),
(104, 'LEAU', 'Irrigation', 'Garden Hose 3/4 inch Heavy-Duty (50m)', 'rolls', 1250.00, 50, 50, 1),
(105, 'LEAU', 'Irrigation', 'Brass Adjustable Spray Nozzle', 'pcs', 180.00, 50, 50, 1),
(106, 'LEAU', 'Irrigation', 'Impact Lawn Sprinkler Head', 'pcs', 250.00, 50, 50, 1),
(107, 'LEAU', 'Irrigation', 'Stainless Hose Clamp 3/4 inch', 'pcs', 25.00, 50, 50, 1),
(108, 'LEAU', 'Event Decoration', 'Floral Foam Brick (Oasis Wet)', 'boxes', 380.00, 50, 50, 1),
(109, 'LEAU', 'Event Decoration', 'Satin Table & Stage Skirting Fabric', 'meters', 85.00, 50, 50, 1),
(110, 'LEAU', 'Event Decoration', 'Artificial Palm Garland / Greenery Drapes', 'pcs', 210.00, 50, 50, 1),
(111, 'LEAU', 'Event Decoration', 'Pot Wrap Decorative Foil (Gold/Green)', 'rolls', 140.00, 50, 50, 1),
(112, 'LEAU', 'Event Decoration', 'Cable Ties Heavy Duty 12-inch', 'packs', 110.00, 50, 50, 1);

-- ----------------------------------------------------------------------------
-- Table structure for table `special_holidays` (Duration & SLA Counting)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `special_holidays` (
  `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
  `holiday_date` date NOT NULL,
  `name` varchar(255) NOT NULL,
  `type` varchar(50) NOT NULL DEFAULT 'special_non_working',
  `is_recurring` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `notes` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_special_holidays_date` (`holiday_date`, `is_active`),
  KEY `idx_special_holidays_recurring` (`is_recurring`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Working Hours defaults in system_settings
INSERT IGNORE INTO `system_settings` (`key`, `value`, `description`) VALUES
('work_start_time', '08:00', 'Daily operational starting time (HH:mm in 24-hr format)'),
('work_end_time', '17:00', 'Daily operational ending time (HH:mm in 24-hr format)'),
('lunch_start_time', '12:00', 'Daily lunch break window start time (HH:mm in 24-hr format)'),
('lunch_end_time', '13:00', 'Daily lunch break window end time (HH:mm in 24-hr format)'),
('standard_daily_hours', '8.0', 'Standard net operational working hours per business day');

-- ----------------------------------------------------------------------------
-- OPTIONAL MULTIFACTOR AUTHENTICATION (MFA with Email OTP)
-- ----------------------------------------------------------------------------
-- Table structure for table `user_mfa_challenges`
CREATE TABLE IF NOT EXISTS `user_mfa_challenges` (
  `id` varchar(36) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `temp_token` varchar(64) NOT NULL,
  `otp_code` varchar(128) NOT NULL,
  `purpose` varchar(32) NOT NULL DEFAULT 'login',
  `expires_at` datetime NOT NULL,
  `attempts` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `resend_count` int(10) UNSIGNED NOT NULL DEFAULT 0,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_mfa_temp_token` (`temp_token`),
  KEY `idx_mfa_user_id` (`user_id`),
  KEY `idx_mfa_expires_at` (`expires_at`),
  CONSTRAINT `fk_mfa_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- COMPLETION
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 1;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
