--
-- HL7 Message Templates table
-- Stores configurable HL7 message templates with placeholder support.
--

CREATE TABLE IF NOT EXISTS `hl7_message_templates` (
  `id`            int(11)      NOT NULL AUTO_INCREMENT,
  `template_name` varchar(127) NOT NULL,
  `message_type`  varchar(31)  NOT NULL DEFAULT 'MDM^T02' COMMENT 'HL7 message type this template generates',
  `template_body` text         NOT NULL COMMENT 'Template text with {placeholder} tokens',
  `description`   varchar(255) NOT NULL DEFAULT '',
  `is_default`    tinyint(1)   NOT NULL DEFAULT 0 COMMENT '1 if this is the system default template for its message_type',
  `active`        tinyint(1)   NOT NULL DEFAULT 1,
  `created_by`    bigint(20)   DEFAULT NULL,
  `date_created`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_updated`  datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_message_type` (`message_type`, `is_default`)
) ENGINE=InnoDB;

--
-- Seed default MDM^T02 template (matches current hardcoded output)
--
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`)
VALUES (
  'Default MDM^T02 (eCW-compatible)',
  'MDM^T02',
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}|{pp.api_key_value}|MDM^T02|{sys.msgid}|{pp.DorP}|2.3\rEVN|T02|{sys.timestamp}\rPID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}\rTXA|1|{doc.category_code}^{doc.category_name}|AP|{doc.date}|{provider.npi}^{provider.lname}^{provider.fname}|{doc.date}||||||{doc.unique_id}||||{doc.filename}|AU\r{doc.obx_segment}',
  'Default template matching eCW-compatible MDM^T02 output with Report Code and Name in TXA-2',
  1
);
