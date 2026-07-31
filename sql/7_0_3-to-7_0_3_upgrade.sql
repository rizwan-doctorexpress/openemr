--
--  Comment Meta Language Constructs:
--
--  #IfNotRow
--    arguments: table_name colname value
--    behavior:  If the table does not have a row where colname = value, the block will be executed.
--
--  #EndIf
--    behavior:  Ends the most recent #If block.
--
-- ============================================================
-- eCW Calendar Data for OpenEMR
-- ============================================================
-- Adds eCW appointment categories and facilities to OpenEMR
-- so that SIU inbound/outbound sync works correctly.
--
-- Safe to run multiple times — #IfNotRow skips rows that
-- already exist.
--
-- How to run:
--   Navigate to <your-openemr-url>/sql_upgrade.php
--   Select "7.0.3" from the dropdown → click "Upgrade Database"
-- ============================================================


-- ============================================================
-- PART 1: Appointment Categories
-- Names match exactly what eCW uses as visit type codes, including
-- the display-order prefixes (**, *, ., _) which ARE part of the code.
-- Colors approximate eCW's calendar colour squares.
-- Duration default: 900 seconds (15 min).
-- ============================================================

#IfNotRow openemr_postcalendar_categories pc_catname **New Chld
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('**New Chld', 'New Urgent Care (Child)', '#FF69B4', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname **New Pt
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('**New Pt', 'New Urgent Care (Adult)', '#003399', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname *Est Child
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('*Est Child', 'Established Urgent Care (Child)', '#FF6EC7', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname *Lab Visit
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('*Lab Visit', 'Lab work', '#8B0000', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname *Medicals
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('*Medicals', 'Medicals', '#ADD8E6', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname *Pharmacy
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('*Pharmacy', 'Pharmacy', '#2E7D32', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname *Walk In
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('*Walk In', 'Kiosk Walk In', '#003399', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname *X-ray
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('*X-ray', 'X-ray only', '#B2EBF2', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Flu Vax
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Flu Vax', 'Flu Vaccine', '#FF8C00', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname .MC NEW
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('.MC NEW', 'New MC Visit', '#FFD1DC', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname .Procedure
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('.Procedure', 'Planned procedure', '#8B0000', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname _MC review
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('_MC review', 'MC Follow-up', '#F5F5F5', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname EST Adult
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('EST Adult', 'Established Urgent Care (Adult)', '#003399', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Follow-up
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Follow-up', 'Follow-up appointment', '#00BCD4', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname IV Wellnss
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('IV Wellnss', 'IV Wellness', '#FF69B4', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname LFT
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('LFT', 'Lateral Flow Testing', '#003399', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Nurse
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Nurse', 'Nurse Visit', '#FFD1DC', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Televisit
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Televisit', 'Televisit', '#8B0000', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Ultrasound
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Ultrasound', 'Ultrasound', '#003399', 0, 1, 900);
#EndIf


-- ============================================================
-- PART 2: Facilities
-- Names match exactly what eCW sends in AIL-3 / PV1-3
-- (second component of the "id^name" pair).
-- ============================================================

#IfNotRow facility name A Step Ahead Physiotherapy
INSERT INTO `facility` (`name`) VALUES ('A Step Ahead Physiotherapy');
#EndIf

#IfNotRow facility name Align
INSERT INTO `facility` (`name`) VALUES ('Align');
#EndIf

#IfNotRow facility name Aspire
INSERT INTO `facility` (`name`) VALUES ('Aspire');
#EndIf

#IfNotRow facility name Cayman Brain & Spine
INSERT INTO `facility` (`name`) VALUES ('Cayman Brain & Spine');
#EndIf

#IfNotRow facility name Cayman ENT Associates
INSERT INTO `facility` (`name`) VALUES ('Cayman ENT Associates');
#EndIf

#IfNotRow facility name Cayman Nutrition Ltd.
INSERT INTO `facility` (`name`) VALUES ('Cayman Nutrition Ltd.');
#EndIf

#IfNotRow facility name Cayman Orthopaedic Group
INSERT INTO `facility` (`name`) VALUES ('Cayman Orthopaedic Group');
#EndIf

#IfNotRow facility name Cayman Physiotherapy Ltd.
INSERT INTO `facility` (`name`) VALUES ('Cayman Physiotherapy Ltd.');
#EndIf

#IfNotRow facility name Cayman Rehab Services
INSERT INTO `facility` (`name`) VALUES ('Cayman Rehab Services');
#EndIf

#IfNotRow facility name Celimar Central Clinic
INSERT INTO `facility` (`name`) VALUES ('Celimar Central Clinic');
#EndIf

#IfNotRow facility name CTMH | Doctors Hospital
INSERT INTO `facility` (`name`) VALUES ('CTMH | Doctors Hospital');
#EndIf

#IfNotRow facility name Da Vinci Wellness Centre
INSERT INTO `facility` (`name`) VALUES ('Da Vinci Wellness Centre');
#EndIf

#IfNotRow facility name Doctors Express
INSERT INTO `facility` (`name`) VALUES ('Doctors Express');
#EndIf

-- Apostrophe in name cannot be used in #IfNotRow — use WHERE NOT EXISTS instead
#IfTable facility
INSERT INTO `facility` (`name`) SELECT "Dr. Foley's Eye Clinic" FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `facility` WHERE `name` = "Dr. Foley's Eye Clinic");
#EndIf

#IfNotRow facility name ENT in Cayman
INSERT INTO `facility` (`name`) VALUES ('ENT in Cayman');
#EndIf

#IfNotRow facility name Grand Pavilion Centre
INSERT INTO `facility` (`name`) VALUES ('Grand Pavilion Centre');
#EndIf

#IfNotRow facility name Health City Cayman Islands
INSERT INTO `facility` (`name`) VALUES ('Health City Cayman Islands');
#EndIf

#IfNotRow facility name Health Services Authority
INSERT INTO `facility` (`name`) VALUES ('Health Services Authority');
#EndIf

#IfNotRow facility name Helix Healthcare
INSERT INTO `facility` (`name`) VALUES ('Helix Healthcare');
#EndIf

#IfNotRow facility name Infinite Mind Care
INSERT INTO `facility` (`name`) VALUES ('Infinite Mind Care');
#EndIf

#IfNotRow facility name Infinity Health
INSERT INTO `facility` (`name`) VALUES ('Infinity Health');
#EndIf

#IfNotRow facility name Integra Healthcare Ltd.
INSERT INTO `facility` (`name`) VALUES ('Integra Healthcare Ltd.');
#EndIf

#IfNotRow facility name Island Medical Specialists Cayman Ltd.
INSERT INTO `facility` (`name`) VALUES ('Island Medical Specialists Cayman Ltd.');
#EndIf

#IfNotRow facility name Novo Clinic Cayman
INSERT INTO `facility` (`name`) VALUES ('Novo Clinic Cayman');
#EndIf

#IfNotRow facility name Ocean Med
INSERT INTO `facility` (`name`) VALUES ('Ocean Med');
#EndIf

#IfNotRow facility name Palm Road Medical Ltd.
INSERT INTO `facility` (`name`) VALUES ('Palm Road Medical Ltd.');
#EndIf

#IfNotRow facility name Royale Medical & Wellness Center
INSERT INTO `facility` (`name`) VALUES ('Royale Medical & Wellness Center');
#EndIf

#IfNotRow facility name Sedano Medical Group
INSERT INTO `facility` (`name`) VALUES ('Sedano Medical Group');
#EndIf

#IfNotRow facility name Synergy Chiropractic & Physiotherapy
INSERT INTO `facility` (`name`) VALUES ('Synergy Chiropractic & Physiotherapy');
#EndIf

-- Apostrophe in name cannot be used in #IfNotRow — use WHERE NOT EXISTS instead
#IfTable facility
INSERT INTO `facility` (`name`) SELECT "The Children's Clinic Cayman" FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `facility` WHERE `name` = "The Children's Clinic Cayman");
#EndIf


-- ============================================================
-- PART 3: eCW Providers
-- Insert providers if they do not already exist, then ensure
-- authorized = 1 so they appear in the scheduling dropdown.
-- username pattern: firstname.lastname (no login access —
-- password is set to NoLongerUsed).
-- ============================================================

#IfNotRow users lname Buys
INSERT INTO `users` (`uuid`, `username`, `password`, `fname`, `lname`, `authorized`, `active`, `calendar`, `facility_id`, `npi`, `cal_ui`, `taxonomy`, `main_menu_role`, `patient_menu_role`, `email_direct`)
VALUES (UNHEX(REPLACE(UUID(),'-','')), 'philip.buys', 'NoLongerUsed', 'Philip W', 'Buys', 1, 1, 1, 0, '', 3, '207Q00000X', 'standard', 'standard', '');
#EndIf

#IfNotRow users lname Cervera Serrano
INSERT INTO `users` (`uuid`, `username`, `password`, `fname`, `lname`, `authorized`, `active`, `calendar`, `facility_id`, `npi`, `cal_ui`, `taxonomy`, `main_menu_role`, `patient_menu_role`, `email_direct`)
VALUES (UNHEX(REPLACE(UUID(),'-','')), 'juan.cervera', 'NoLongerUsed', 'Juan', 'Cervera Serrano', 1, 1, 1, 0, '', 3, '207Q00000X', 'standard', 'standard', '');
#EndIf

#IfNotRow users lname Eccles
INSERT INTO `users` (`uuid`, `username`, `password`, `fname`, `lname`, `authorized`, `active`, `calendar`, `facility_id`, `npi`, `cal_ui`, `taxonomy`, `main_menu_role`, `patient_menu_role`, `email_direct`)
VALUES (UNHEX(REPLACE(UUID(),'-','')), 'lydon.eccles', 'NoLongerUsed', 'Lydon', 'Eccles', 1, 1, 1, 0, '', 3, '207Q00000X', 'standard', 'standard', '');
#EndIf

#IfNotRow users lname Johnson
INSERT INTO `users` (`uuid`, `username`, `password`, `fname`, `lname`, `authorized`, `active`, `calendar`, `facility_id`, `npi`, `cal_ui`, `taxonomy`, `main_menu_role`, `patient_menu_role`, `email_direct`)
VALUES (UNHEX(REPLACE(UUID(),'-','')), 'carole.johnson', 'NoLongerUsed', 'Carole Ann', 'Johnson', 1, 1, 1, 0, '', 3, '207Q00000X', 'standard', 'standard', '');
#EndIf

#IfNotRow users lname Mallick
INSERT INTO `users` (`uuid`, `username`, `password`, `fname`, `lname`, `authorized`, `active`, `calendar`, `facility_id`, `npi`, `cal_ui`, `taxonomy`, `main_menu_role`, `patient_menu_role`, `email_direct`)
VALUES (UNHEX(REPLACE(UUID(),'-','')), 'pragya.mallick', 'NoLongerUsed', 'Pragya', 'Mallick', 1, 1, 1, 0, '', 3, '207Q00000X', 'standard', 'standard', '');
#EndIf

#IfNotRow users lname Pliego Cosano
INSERT INTO `users` (`uuid`, `username`, `password`, `fname`, `lname`, `authorized`, `active`, `calendar`, `facility_id`, `npi`, `cal_ui`, `taxonomy`, `main_menu_role`, `patient_menu_role`, `email_direct`)
VALUES (UNHEX(REPLACE(UUID(),'-','')), 'raul.pliego', 'NoLongerUsed', 'Raul', 'Pliego Cosano', 1, 1, 1, 0, '', 3, '207Q00000X', 'standard', 'standard', '');
#EndIf

-- If providers already existed but were not authorized, ensure they are now
#IfTable users
UPDATE `users` SET `authorized` = 1, `calendar` = 1 WHERE `lname` IN ('Buys','Eccles','Mallick','Johnson') AND `active` = 1;
UPDATE `users` SET `authorized` = 1, `calendar` = 1 WHERE `lname` = 'Cervera Serrano' AND `active` = 1;
UPDATE `users` SET `authorized` = 1, `calendar` = 1 WHERE `lname` = 'Pliego Cosano' AND `active` = 1;
#EndIf


-- ============================================================
-- PART 4: eCW Appointment Status Codes
-- Add eCW's multi-char status codes to OpenEMR's apptstat
-- list so the status field round-trips correctly from eCW HL7.
-- ============================================================

#IfNotRow2D list_options list_id apptstat option_id PEN
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `activity`)
VALUES ('apptstat', 'PEN', 'Pending', 100, 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id apptstat option_id ARR
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `activity`)
VALUES ('apptstat', 'ARR', 'Arrived', 110, 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id apptstat option_id COM
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `activity`)
VALUES ('apptstat', 'COM', 'Completed', 120, 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id apptstat option_id CNL
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `activity`)
VALUES ('apptstat', 'CNL', 'Cancelled', 130, 0, 0, 1);
#EndIf

#IfNotRow2D list_options list_id apptstat option_id NS
INSERT INTO `list_options` (`list_id`, `option_id`, `title`, `seq`, `is_default`, `option_value`, `activity`)
VALUES ('apptstat', 'NS', 'No Show', 140, 0, 0, 1);
#EndIf

-- ============================================================
-- Fix: Add PV1-19 (Visit Number) to SIU HL7 message templates
-- ============================================================
-- eCW requires a non-blank Visit Number in PV1-19 to process
-- inbound SIU messages. Updates any active default SIU template
-- that has PV1|1|O without PV1-19.
-- Safe to run multiple times — no match after first run.
UPDATE `hl7_message_templates`
SET `template_body` = REPLACE(
    `template_body`,
    CONCAT('PV1|1|O', CHAR(13)),
    CONCAT('PV1|1|O|||||||||||||||||{appointment.eid}', CHAR(13))
)
WHERE `message_type` LIKE 'SIU^%'
  AND `active` = 1
  AND `template_body` LIKE CONCAT('%PV1|1|O', CHAR(13), '%');

-- ============================================================
-- Fix: Rebuild SIU HL7 templates to match eCW SIU Inbound spec (Jul 2025)
-- ============================================================
-- Changes per spec:
--   PID: PID-2=pubpid, PID-3=empty, PID-4=pubpid (per spec samples)
--   PV1: PV1-2=empty, PV1-3=location, PV1-7=attending doctor (Required), PV1-19=visit number
--   AIG: add start datetime (AIG-8), duration (AIG-11), units "m" (AIG-12)
--   AIL: AIL-3 as FacilityCode^FacilityName
--   AIP: added (Required per spec, was missing entirely)
-- Replaces all active default SIU^* templates with the corrected body.
-- Safe to run multiple times (idempotent via full body replace).

-- S12 template: SCH-2 = eid (no eCW filler ID yet for new appointments)
SET @siu_s12_body = CONCAT(
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3', CHAR(13),
  'SCH|{appointment.eid}|{appointment.eid}|||||{appointment.reason}|{appointment.category_name}|||^^^{appointment.start_datetime}^{appointment.end_datetime}||||||||||||||{appointment.status}', CHAR(13),
  'PID|1|{patient.pubpid}||{patient.pubpid}|{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}', CHAR(13),
  'PV1|1||{facility.code}^{facility.name}||||{provider.npi}^{provider.lname}^{provider.fname}||||||||||||{appointment.eid}', CHAR(13),
  'AIG|1||{provider.npi}^{provider.lname}^{provider.fname}|||||{appointment.start_datetime}|||{appointment.duration}|m', CHAR(13),
  'AIL|1||{facility.code}^{facility.name}', CHAR(13),
  'AIP|1||{provider.npi}^{provider.lname}^{provider.fname}|||{appointment.start_datetime}'
);

-- S14/S15 template: SCH-2 = filler_id (eCW appointment ID so eCW can find the appointment)
SET @siu_filler_body = CONCAT(
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3', CHAR(13),
  'SCH|{appointment.eid}|{appointment.filler_id}|||||{appointment.reason}|{appointment.category_name}|||^^^{appointment.start_datetime}^{appointment.end_datetime}||||||||||||||{appointment.status}', CHAR(13),
  'PID|1|{patient.pubpid}||{patient.pubpid}|{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}', CHAR(13),
  'PV1|1||{facility.code}^{facility.name}||||{provider.npi}^{provider.lname}^{provider.fname}||||||||||||{appointment.eid}', CHAR(13),
  'AIG|1||{provider.npi}^{provider.lname}^{provider.fname}|||||{appointment.start_datetime}|||{appointment.duration}|m', CHAR(13),
  'AIL|1||{facility.code}^{facility.name}', CHAR(13),
  'AIP|1||{provider.npi}^{provider.lname}^{provider.fname}|||{appointment.start_datetime}'
);

UPDATE `hl7_message_templates`
SET `template_body` = @siu_s12_body
WHERE `message_type` = 'SIU^S12'
  AND `is_default` = 1
  AND `active` = 1;

-- Update S14 and S15 templates to use filler_id in SCH-2
UPDATE `hl7_message_templates`
SET `template_body` = @siu_filler_body
WHERE `message_type` IN ('SIU^S14', 'SIU^S15')
  AND `is_default` = 1
  AND `active` = 1;

-- Seed S14 (modify) if it doesn't exist
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default SIU^S14 (eCW-compatible)',
  'SIU^S14',
  @siu_filler_body,
  'Default template for SIU^S14 appointment modification push',
  1, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates` WHERE `message_type` = 'SIU^S14' AND `is_default` = 1
);

-- Seed S15 (cancel) if it doesn't exist
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default SIU^S15 (eCW-compatible)',
  'SIU^S15',
  @siu_filler_body,
  'Default template for SIU^S15 appointment cancellation push',
  1, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates` WHERE `message_type` = 'SIU^S15' AND `is_default` = 1
);

-- ============================================================
-- Fix: Rebuild ADT HL7 templates to match eCW ADT Inbound spec (Jul 2025)
-- ============================================================
-- Changes per spec (Appendix 3 sample messages):
--   PID-2 = eCW Account Number (pubpid, or pid before sync-back)
--   PID-3 = External MRN: empty on A04 (new patient), OpenEMR pid on A08/A11
--   PID-4 = Alternate Patient ID = same as PID-2 (was missing entirely)
--   PV1-2 = empty (Not supported per spec)
--   PV1-7 = Attending Doctor NPI^Last^First^MI (Optional)
--   PV1-8 = Referring Doctor NPI^Last^First^MI (Optional)
-- The same template body works for A04/A08/A11 — {patient.pid} resolves
-- to empty for A04 and to the OpenEMR pid for A08/A11 at runtime.
-- Safe to run multiple times (idempotent via full body replace).
-- ============================================================

SET @adt_body = CONCAT(
  'MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.4', CHAR(13),
  'EVN|{event.type}|{sys.timestamp}', CHAR(13),
  'PID|1|{patient.pubpid}|{patient.pid}|{patient.alt_id}|{patient.lname}^{patient.fname}^{patient.mname}^{patient.suffix}^{patient.title}||{patient.dob}|{patient.sex}||{patient.race}|{patient.street}^{patient.street_line_2}^{patient.city}^{patient.state}^{patient.zip}|{patient.county}|{patient.phone_email}|{patient.phone_biz_raw}|{patient.language}|{patient.marital_status_cap}|||{patient.ss_raw}|||{patient.ethnicity}||||||||{patient.deceased_date}|{patient.death_indicator}|||||||||{patient.sexual_orientation}|{patient.gender_identity}', CHAR(13),
  '{adt.pd1_segment}',
  'PV1|1||||||{provider.att_full}|{provider.ref_full}||', CHAR(13),
  '{adt.gt1_segment}',
  '{adt.nk1_segment}',
  '{adt.in1_segments}'
);

-- Update all existing active ADT templates
UPDATE `hl7_message_templates`
SET `template_body` = @adt_body
WHERE `message_type` IN ('ADT^A04', 'ADT^A08', 'ADT^A11')
  AND `is_default` = 1
  AND `active` = 1;

-- Seed A04 if it doesn't exist
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default ADT^A04 (eCW-compatible)',
  'ADT^A04',
  @adt_body,
  'Default template for ADT^A04 new patient registration push to eCW',
  1, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates` WHERE `message_type` = 'ADT^A04' AND `is_default` = 1
);

-- Seed A08 if it doesn't exist
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default ADT^A08 (eCW-compatible)',
  'ADT^A08',
  @adt_body,
  'Default template for ADT^A08 patient update push to eCW',
  1, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates` WHERE `message_type` = 'ADT^A08' AND `is_default` = 1
);

-- Seed A11 if it doesn't exist
INSERT INTO `hl7_message_templates`
  (`template_name`, `message_type`, `template_body`, `description`, `is_default`, `active`)
SELECT
  'Default ADT^A11 (eCW-compatible)',
  'ADT^A11',
  @adt_body,
  'Default template for ADT^A11 patient cancel registration push to eCW',
  1, 1
FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `hl7_message_templates` WHERE `message_type` = 'ADT^A11' AND `is_default` = 1
);

-- ============================================================
-- PART 6: Fix eCW visit type category names
-- ============================================================
-- eCW's visit type prefixes (**, *, ., _) are part of the actual
-- visit type code sent in SCH-8. Without these prefixes, eCW rejects
-- with "Visit Type is blank". This renames categories that were
-- previously inserted without prefixes.
-- Safe to run multiple times — WHERE clause prevents double-prefixing.

#IfRow openemr_postcalendar_categories pc_catname New Chld
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '**New Chld' WHERE `pc_catname` = 'New Chld';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname New Pt
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '**New Pt' WHERE `pc_catname` = 'New Pt';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname Est Child
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Est Child' WHERE `pc_catname` = 'Est Child';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname Lab Visit
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Lab Visit' WHERE `pc_catname` = 'Lab Visit';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname Medicals
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Medicals' WHERE `pc_catname` = 'Medicals';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname Pharmacy
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Pharmacy' WHERE `pc_catname` = 'Pharmacy';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname Walk In
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*Walk In' WHERE `pc_catname` = 'Walk In';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname X-ray
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '*X-ray' WHERE `pc_catname` = 'X-ray';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname MC NEW
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '.MC NEW' WHERE `pc_catname` = 'MC NEW';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname Procedure
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '.Procedure' WHERE `pc_catname` = 'Procedure';
#EndIf

#IfRow openemr_postcalendar_categories pc_catname MC review
UPDATE `openemr_postcalendar_categories` SET `pc_catname` = '_MC review' WHERE `pc_catname` = 'MC review';
#EndIf

-- ============================================================
-- PART 7: Add Appointment Reason field
-- ============================================================
-- SCH-7 (Appointment Reason) from eCW is separate from the visit type
-- (SCH-8 → pc_title/category). This column stores it independently
-- so it round-trips correctly on SIU inbound/outbound.

#IfMissingColumn openemr_postcalendar_events pc_apptreason
ALTER TABLE `openemr_postcalendar_events` ADD COLUMN `pc_apptreason` text AFTER `pc_hometext`;
#EndIf
