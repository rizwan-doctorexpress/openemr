--
-- MDM Document Push - Database Migration
--
-- This script adds the required database objects for the MDM document push feature:
--   1. API key columns on procedure_providers (for MLLP authentication via MSH-8)
--   2. hl7_message_templates table (for configurable HL7 message generation)
--   3. Default MDM^T02 template with API key placeholder
--
-- Safe to run multiple times (uses IF NOT EXISTS / INSERT ... WHERE NOT EXISTS).
--

-- =============================================
-- 1. Add API key columns to procedure_providers
-- =============================================
ALTER TABLE `procedure_providers`
  ADD COLUMN IF NOT EXISTS `api_key_name` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'API key header name (e.g. X-API-Key)',
  ADD COLUMN IF NOT EXISTS `api_key_value` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'API key value sent in MSH-8 for MLLP or as HTTP header';

-- =============================================
-- 2. Create hl7_message_templates table
-- =============================================
CREATE TABLE IF NOT EXISTS `hl7_message_templates` (
  `id`            INT(11)      NOT NULL AUTO_INCREMENT,
  `template_name` VARCHAR(127) NOT NULL,
  `message_type`  VARCHAR(31)  NOT NULL DEFAULT 'MDM^T02' COMMENT 'HL7 message type this template generates',
  `template_body` TEXT         NOT NULL COMMENT 'Template text with {placeholder} tokens',
  `description`   VARCHAR(255) NOT NULL DEFAULT '',
  `is_default`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 if this is the system default template for its message_type',
  `active`        TINYINT(1)   NOT NULL DEFAULT 1,
  `created_by`    BIGINT(20)   DEFAULT NULL,
  `date_created`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_updated`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_message_type` (`message_type`, `is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- =============================================
-- 3. Insert default MDM^T02 template (with API key in MSH-8)
-- =============================================
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default MDM^T02 (eCW-compatible)',
  'MDM^T02',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}|{pp.api_key_value}|MDM^T02|{sys.msgid}|{pp.DorP}|2.3\rEVN|T02|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}\rTXA|1|{doc.category_code}^{doc.category_name}|AP|{doc.date}|{provider.npi}^{provider.lname}^{provider.fname}|{doc.date}||||||{doc.unique_id}||||{doc.filename}|AU\r{doc.obx_segment}',
  'Default template matching eCW-compatible MDM^T02 output with API key in MSH-8 and Report Code/Name in TXA-2',
  1,
  1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates`
  WHERE `message_type` = 'MDM^T02' AND `is_default` = 1
);

-- =============================================
-- 4. Insert default MDM^T10 template (kept for reference, uses T02 approach now)
-- =============================================
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default MDM^T10 (eCW-compatible)',
  'MDM^T10',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}|{pp.api_key_value}|MDM^T10|{sys.msgid}|{pp.DorP}|2.3\rEVN|T10|{sys.timestamp}\rPID|1|{patient.pubpid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}\rTXA|1|{doc.category_code}^{doc.category_name}|AP|{doc.date}|{provider.npi}^{provider.lname}^{provider.fname}|{doc.date}||||||{doc.unique_id}||||{doc.filename}|AU\r{doc.obx_segment}',
  'Default template for MDM^T10 document replacement. Same UUID in TXA-12 replaces original document in eCW.',
  1,
  1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates`
  WHERE `message_type` = 'MDM^T10' AND `is_default` = 1
);

-- =============================================
-- 5. Fix PID-2 in existing templates (pubpid instead of pid)
--    For databases where the old templates were already inserted.
-- =============================================
UPDATE `hl7_message_templates`
SET `template_body` = REPLACE(`template_body`, 'PID|1|{patient.pid}|{patient.pid}|', 'PID|1|{patient.pubpid}|{patient.pid}|')
WHERE `message_type` IN ('MDM^T02', 'MDM^T10')
  AND `is_default` = 1
  AND `template_body` LIKE '%PID|1|{patient.pid}|{patient.pid}|%';

-- =============================================
-- DONE. After running this script:
--   1. Go to Procedures > Providers > edit your MDM provider
--   2. Set API Key Name: X-API-Key
--   3. Set API Key Value: pmp-fhir-xK9mNqR7sLwJ4hYcB3n
--   4. Set Remote Host: 195.26.240.104:6671
--   5. Save
-- =============================================
