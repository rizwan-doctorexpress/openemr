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

-- ============================================================
-- PART 8: Seed eCW Insurance Companies & Employers
-- ============================================================
-- Seeds all insurance companies from the eCW Insurance Lookup
-- with cms_id = eCW payer ID (used in outbound IN1-3).
-- Also seeds eCW employers into employer_data (pid=0).
-- INSERT IGNORE ensures safe re-runs.
-- ============================================================

-- Insurance Companies (id = eCW ID, cms_id = eCW ID)

#IfNotRow insurance_companies id 2
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (2, 'BRITISH CAYMANIAN INSURANCE', '2', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 3
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (3, 'AETNA INTERNATIONAL', '3', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 4
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (4, 'BAF INSURANCE CAYMAN LTD', '4', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 5
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (5, 'GENERALI WORLDWIDE INSURANCE', '5', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 6
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (6, 'PAN AMERICAN LIFE INSURANCE', '6', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 7
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (7, 'CAYMAN FIRST INSURANCE COMPANY', '7', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 8
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (8, 'CAYMED PLUS', '8', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 9
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (9, 'GUARDIAN LIFE OF THE CARIBBEAN', '9', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 10
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (10, 'Vanguard Risk Solutions', '10', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 11
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (11, 'COLONIAL GROUP INTERNATIONAL', '11', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 12
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (12, 'CARIBBEAN UTILITIES COMPANY', '12', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 13
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (13, 'OCCIDENTAL LIFE INSURANCE', '13', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 14
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (14, 'AMERICO LIFE INSURANCE', '14', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 15
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (15, 'OGIER', '15', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 16
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (16, 'COLLAS CRILL', '16', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 17
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (17, 'ISLAND HERITAGE', '17', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 18
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (18, 'Mourant', '18', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 19
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (19, 'Dart Enterprises Ltd.', '19', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 20
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (20, 'JLM Foodservices', '20', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 21
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (21, 'United Healthcare Global', '21', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 22
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (22, 'Daggaro', '22', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 23
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (23, 'CINICO', '23', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 24
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (24, 'CIMA', '24', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 25
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (25, 'Customs and Border Control Services', '25', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 26
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (26, 'Jet Blue', '26', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 27
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (27, 'Royal Cayman Islands Police Services', '27', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 28
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (28, 'Smith''s Transport', '28', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 29
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (29, 'GMMI, Inc.', '29', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 30
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (30, 'Northview Services Ltd.', '30', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 31
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (31, 'CIAA Cayman Islands Airport Authority', '31', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 32
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (32, 'NOW Health Insurance Group', '32', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 34
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (34, 'CICSA Co-operative Credit Union', '34', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 35
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (35, 'Sagicor Life Insurance', '35', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 36
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (36, 'One Health', '36', '', 0, '', 0, 0);
#EndIf

#IfNotRow insurance_companies id 38
INSERT INTO `insurance_companies` (`id`, `name`, `cms_id`, `attn`, `ins_type_code`, `x12_receiver_id`, `x12_default_partner_id`, `inactive`) VALUES (38, 'World Medical Care', '38', '', 0, '', 0, 0);
#EndIf

-- Update cms_id on any existing entries created by inbound HL7 without it
#IfRow insurance_companies id 2
UPDATE `insurance_companies` SET `cms_id` = '2' WHERE `id` = 2 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 3
UPDATE `insurance_companies` SET `cms_id` = '3' WHERE `id` = 3 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 4
UPDATE `insurance_companies` SET `cms_id` = '4' WHERE `id` = 4 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 5
UPDATE `insurance_companies` SET `cms_id` = '5' WHERE `id` = 5 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 6
UPDATE `insurance_companies` SET `cms_id` = '6' WHERE `id` = 6 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 7
UPDATE `insurance_companies` SET `cms_id` = '7' WHERE `id` = 7 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 8
UPDATE `insurance_companies` SET `cms_id` = '8' WHERE `id` = 8 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 9
UPDATE `insurance_companies` SET `cms_id` = '9' WHERE `id` = 9 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 10
UPDATE `insurance_companies` SET `cms_id` = '10' WHERE `id` = 10 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 11
UPDATE `insurance_companies` SET `cms_id` = '11' WHERE `id` = 11 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 12
UPDATE `insurance_companies` SET `cms_id` = '12' WHERE `id` = 12 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 13
UPDATE `insurance_companies` SET `cms_id` = '13' WHERE `id` = 13 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 14
UPDATE `insurance_companies` SET `cms_id` = '14' WHERE `id` = 14 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 15
UPDATE `insurance_companies` SET `cms_id` = '15' WHERE `id` = 15 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 16
UPDATE `insurance_companies` SET `cms_id` = '16' WHERE `id` = 16 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 17
UPDATE `insurance_companies` SET `cms_id` = '17' WHERE `id` = 17 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 18
UPDATE `insurance_companies` SET `cms_id` = '18' WHERE `id` = 18 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 19
UPDATE `insurance_companies` SET `cms_id` = '19' WHERE `id` = 19 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 20
UPDATE `insurance_companies` SET `cms_id` = '20' WHERE `id` = 20 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 21
UPDATE `insurance_companies` SET `cms_id` = '21' WHERE `id` = 21 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 22
UPDATE `insurance_companies` SET `cms_id` = '22' WHERE `id` = 22 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 23
UPDATE `insurance_companies` SET `cms_id` = '23' WHERE `id` = 23 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 24
UPDATE `insurance_companies` SET `cms_id` = '24' WHERE `id` = 24 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 25
UPDATE `insurance_companies` SET `cms_id` = '25' WHERE `id` = 25 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 26
UPDATE `insurance_companies` SET `cms_id` = '26' WHERE `id` = 26 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 27
UPDATE `insurance_companies` SET `cms_id` = '27' WHERE `id` = 27 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 28
UPDATE `insurance_companies` SET `cms_id` = '28' WHERE `id` = 28 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 29
UPDATE `insurance_companies` SET `cms_id` = '29' WHERE `id` = 29 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 30
UPDATE `insurance_companies` SET `cms_id` = '30' WHERE `id` = 30 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 31
UPDATE `insurance_companies` SET `cms_id` = '31' WHERE `id` = 31 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 32
UPDATE `insurance_companies` SET `cms_id` = '32' WHERE `id` = 32 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 34
UPDATE `insurance_companies` SET `cms_id` = '34' WHERE `id` = 34 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 35
UPDATE `insurance_companies` SET `cms_id` = '35' WHERE `id` = 35 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 36
UPDATE `insurance_companies` SET `cms_id` = '36' WHERE `id` = 36 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

#IfRow insurance_companies id 38
UPDATE `insurance_companies` SET `cms_id` = '38' WHERE `id` = 38 AND (`cms_id` IS NULL OR `cms_id` = '');
#EndIf

-- Addresses for insurance companies (id = 90000 + company_id)

#IfNotRow addresses id 90002
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90002, 'PO BOX 74', '', 'George Town', '', '', 'Cayman Islands', 2);
#EndIf

#IfNotRow addresses id 90003
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90003, '2ND FLOOR, NORTH BUILDING', '', 'George Town', '', '', 'Cayman Islands', 3);
#EndIf

#IfNotRow addresses id 90004
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90004, 'PO BOX 10389', '', 'George Town', '', '', 'Cayman Islands', 4);
#EndIf

#IfNotRow addresses id 90005
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90005, 'PO BOX 10212', '', 'George Town', '', '', 'Cayman Islands', 5);
#EndIf

#IfNotRow addresses id 90006
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90006, 'UNIT 221 MIRCOCENTER NORTH', '', 'George Town', '', '', 'Cayman Islands', 6);
#EndIf

#IfNotRow addresses id 90007
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90007, '103 SOUTH CHURCH', '', 'George Town', '', '', 'Cayman Islands', 7);
#EndIf

#IfNotRow addresses id 90008
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90008, 'PO BOX 31473', '', 'George Town', '', '', 'Cayman Islands', 8);
#EndIf

#IfNotRow addresses id 90009
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90009, 'PO BOX 2174', '', 'George Town', '', '', 'Cayman Islands', 9);
#EndIf

#IfNotRow addresses id 90010
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90010, 'PO BOX 2174', '', 'George Town', '', '', 'Cayman Islands', 10);
#EndIf

#IfNotRow addresses id 90011
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90011, 'COLONIAL MEDICAL INSURANCE', '', 'HAMILTON', '', '', 'Bermuda', 11);
#EndIf

#IfNotRow addresses id 90012
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90012, '457 NORTH SOUND ROAD', '', 'George Town', 'KY', 'KY1-1101', 'Cayman Islands', 12);
#EndIf

#IfNotRow addresses id 90013
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90013, 'Suites A1-A5, Cayman Business Park', '', 'George Town', '', 'KY1-1001', 'Cayman Islands', 13);
#EndIf

#IfNotRow addresses id 90014
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90014, 'Suites A1-A5, Cayman Business Park', '', 'George Town', '', '', 'Cayman Islands', 14);
#EndIf

#IfNotRow addresses id 90015
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90015, '89 NEXUS WAY', '', 'Grand Cayman', '', 'KY1-9009', 'Cayman Islands', 15);
#EndIf

#IfNotRow addresses id 90016
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90016, 'Floor 2, Willow House', '', 'George Town', '', 'KY1-1107', 'Cayman Islands', 16);
#EndIf

#IfNotRow addresses id 90017
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90017, 'PO Box 2501', '', 'George Town', 'KY', 'KY1-1104', 'Cayman Islands', 17);
#EndIf

#IfNotRow addresses id 90018
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90018, '94 Solaris Avenue', '', 'George Town', 'KY', 'KY1-1108', 'Cayman Islands', 18);
#EndIf

#IfNotRow addresses id 90019
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90019, 'Suite 251, 10 Market Street', '', 'George Town', '', 'KY1-9006', 'Cayman Islands', 19);
#EndIf

#IfNotRow addresses id 90020
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90020, 'P.O. Box 11', '', 'George Town', '', '', 'Cayman Islands', 20);
#EndIf

#IfNotRow addresses id 90021
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90021, '9900 Bren Rd East', '', 'Minnetonka', 'MN', '55343', 'United States', 21);
#EndIf

#IfNotRow addresses id 90022
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90022, 'Landmark Sq, 64 Earth Close', '', '', '', 'KY1-9008', 'Cayman Islands', 22);
#EndIf

#IfNotRow addresses id 90023
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90023, 'Cayman Centre 1st Floor', '', 'George Town', '', '', 'Cayman Islands', 23);
#EndIf

#IfNotRow addresses id 90027
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90027, '69 A Elgin Ave.', '', '', '', '', 'Cayman Islands', 27);
#EndIf

#IfNotRow addresses id 90031
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90031, '103 SOUTH CHURCH', '', '', '', '', 'Cayman Islands', 31);
#EndIf

#IfNotRow addresses id 90034
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90034, '58 Huldah Avenue', '', 'George Town', 'KY', 'KY1-1110', 'Cayman Islands', 34);
#EndIf

#IfNotRow addresses id 90036
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90036, '53 Market Street, Suite 3201', '', 'George Town', '', '', 'Cayman Islands', 36);
#EndIf

#IfNotRow addresses id 90038
INSERT INTO `addresses` (`id`, `line1`, `line2`, `city`, `state`, `zip`, `country`, `foreign_id`) VALUES (90038, '800 SE Fourth Avenue', '', 'Hallandale Beach', 'FL', '33009', 'United States', 38);
#EndIf

-- Phone numbers for insurance companies (id = 80000 + company_id, type=2 work)

#IfNotRow phone_numbers id 80002
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80002, '1', '345', '949', '8411', 2, 2);
#EndIf

#IfNotRow phone_numbers id 80003
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80003, '1', '345', '623', '4689', 2, 3);
#EndIf

#IfNotRow phone_numbers id 80004
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80004, '1', '345', '949', '7457', 2, 4);
#EndIf

#IfNotRow phone_numbers id 80005
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80005, '1', '345', '747', '2000', 2, 5);
#EndIf

#IfNotRow phone_numbers id 80006
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80006, '1', '345', '949', '8304', 2, 6);
#EndIf

#IfNotRow phone_numbers id 80007
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80007, '1', '345', '949', '7457', 2, 7);
#EndIf

#IfNotRow phone_numbers id 80008
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80008, '1', '345', '946', '8464', 2, 8);
#EndIf

#IfNotRow phone_numbers id 80009
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80009, '1', '345', '949', '5836', 2, 9);
#EndIf

#IfNotRow phone_numbers id 80010
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80010, '1', '345', '949', '7822', 2, 10);
#EndIf

#IfNotRow phone_numbers id 80011
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80011, '1', '800', '423', '9130', 2, 11);
#EndIf

#IfNotRow phone_numbers id 80014
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80014, '1', '345', '949', '4657', 2, 14);
#EndIf

#IfNotRow phone_numbers id 80016
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80016, '1', '345', '949', '4544', 2, 16);
#EndIf

#IfNotRow phone_numbers id 80017
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80017, '1', '345', '949', '7280', 2, 17);
#EndIf

#IfNotRow phone_numbers id 80018
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80018, '1', '345', '949', '4123', 2, 18);
#EndIf

#IfNotRow phone_numbers id 80019
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80019, '1', '345', '640', '3500', 2, 19);
#EndIf

#IfNotRow phone_numbers id 80020
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80020, '1', '345', '945', '1556', 2, 20);
#EndIf

#IfNotRow phone_numbers id 80022
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80022, '1', '345', '746', '4565', 2, 22);
#EndIf

#IfNotRow phone_numbers id 80023
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80023, '1', '345', '949', '8101', 2, 23);
#EndIf

#IfNotRow phone_numbers id 80024
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80024, '1', '345', '623', '4689', 2, 24);
#EndIf

#IfNotRow phone_numbers id 80026
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80026, '1', '345', '623', '4689', 2, 26);
#EndIf

#IfNotRow phone_numbers id 80027
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80027, '1', '345', '244', '2932', 2, 27);
#EndIf

#IfNotRow phone_numbers id 80029
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80029, '1', '954', '370', '6404', 2, 29);
#EndIf

#IfNotRow phone_numbers id 80034
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80034, '1', '345', '949', '8910', 2, 34);
#EndIf

#IfNotRow phone_numbers id 80036
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80036, '1', '345', '745', '5050', 2, 36);
#EndIf

#IfNotRow phone_numbers id 80038
INSERT INTO `phone_numbers` (`id`, `country_code`, `area_code`, `prefix`, `number`, `type`, `foreign_id`) VALUES (80038, '1', '305', '692', '9009', 2, 38);
#EndIf

-- Employers (global templates, pid=0)

#IfNotRow2D employer_data pid 0 name CAYMAN ISLANDS AIRPORTS AUTHORITY
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CAYMAN ISLANDS AIRPORTS AUTHORITY', '298 Owen Roberts Drive', 'P.O. Box 10098', 'George Town', '', '', 'Cayman Islands', 0, NOW());
#EndIf

#IfNotRow2D employer_data pid 0 name CICSA Co-operative Credit Union Ltd.
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CICSA Co-operative Credit Union Ltd.', '58 Huldah Avenue', 'P.O.Box 1450', 'Grand Cayman', '', '', 'Cayman Islands', 0, NOW());
#EndIf

#IfNotRow2D employer_data pid 0 name CIMA
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CIMA', 'SIX, Cricket Square', 'Elgin Avenue', 'George Town', '', '', 'Cayman Islands', 0, NOW());
#EndIf

#IfNotRow2D employer_data pid 0 name CUC Cayman
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('CUC Cayman', '457 North Sound Road', 'P.O Box 38', 'George Town', '', '', 'Cayman Islands', 0, NOW());
#EndIf

#IfNotRow2D employer_data pid 0 name Flowers Group
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('Flowers Group', '', '', '', '', '', 'Cayman Islands', 0, NOW());
#EndIf

#IfNotRow2D employer_data pid 0 name JLM Foodservices Ltd
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('JLM Foodservices Ltd', 'George Town', '', 'Grand Cayman', '', '', 'Cayman Islands', 0, NOW());
#EndIf

#IfNotRow2D employer_data pid 0 name Ocean Med
INSERT INTO `employer_data` (`name`, `street`, `street_line_2`, `city`, `state`, `postal_code`, `country`, `pid`, `date`) VALUES ('Ocean Med', 'Ocean Med', '', '', '', '', 'Cayman Islands', 0, NOW());
#EndIf
