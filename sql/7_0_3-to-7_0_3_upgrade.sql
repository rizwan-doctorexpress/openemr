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
-- Names match exactly what eCW sends in SCH-8 after stripping
-- its display-order prefixes (**, *, ., _).
-- Colors approximate eCW's calendar colour squares.
-- Duration default: 900 seconds (15 min).
-- ============================================================

#IfNotRow openemr_postcalendar_categories pc_catname New Chld
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('New Chld', 'New Urgent Care (Child)', '#FF69B4', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname New Pt
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('New Pt', 'New Urgent Care (Adult)', '#003399', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Est Child
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Est Child', 'Established Urgent Care (Child)', '#FF6EC7', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Lab Visit
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Lab Visit', 'Lab work', '#8B0000', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Medicals
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Medicals', 'Medicals', '#ADD8E6', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Pharmacy
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Pharmacy', 'Pharmacy', '#2E7D32', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Walk In
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Walk In', 'Kiosk Walk In', '#003399', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname X-ray
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('X-ray', 'X-ray only', '#B2EBF2', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Flu Vax
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Flu Vax', 'Flu Vaccine', '#FF8C00', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname MC NEW
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('MC NEW', 'New MC Visit', '#FFD1DC', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname Procedure
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('Procedure', 'Planned procedure', '#8B0000', 0, 1, 900);
#EndIf

#IfNotRow openemr_postcalendar_categories pc_catname MC review
INSERT INTO `openemr_postcalendar_categories` (`pc_catname`, `pc_catdesc`, `pc_catcolor`, `pc_cattype`, `pc_active`, `pc_duration`)
VALUES ('MC review', 'MC Follow-up', '#F5F5F5', 0, 1, 900);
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
INSERT INTO `facility` (`name`, `active`) VALUES ('A Step Ahead Physiotherapy', 1);
#EndIf

#IfNotRow facility name Align
INSERT INTO `facility` (`name`, `active`) VALUES ('Align', 1);
#EndIf

#IfNotRow facility name Aspire
INSERT INTO `facility` (`name`, `active`) VALUES ('Aspire', 1);
#EndIf

#IfNotRow facility name Cayman Brain & Spine
INSERT INTO `facility` (`name`, `active`) VALUES ('Cayman Brain & Spine', 1);
#EndIf

#IfNotRow facility name Cayman ENT Associates
INSERT INTO `facility` (`name`, `active`) VALUES ('Cayman ENT Associates', 1);
#EndIf

#IfNotRow facility name Cayman Nutrition Ltd.
INSERT INTO `facility` (`name`, `active`) VALUES ('Cayman Nutrition Ltd.', 1);
#EndIf

#IfNotRow facility name Cayman Orthopaedic Group
INSERT INTO `facility` (`name`, `active`) VALUES ('Cayman Orthopaedic Group', 1);
#EndIf

#IfNotRow facility name Cayman Physiotherapy Ltd.
INSERT INTO `facility` (`name`, `active`) VALUES ('Cayman Physiotherapy Ltd.', 1);
#EndIf

#IfNotRow facility name Cayman Rehab Services
INSERT INTO `facility` (`name`, `active`) VALUES ('Cayman Rehab Services', 1);
#EndIf

#IfNotRow facility name Celimar Central Clinic
INSERT INTO `facility` (`name`, `active`) VALUES ('Celimar Central Clinic', 1);
#EndIf

#IfNotRow facility name CTMH | Doctors Hospital
INSERT INTO `facility` (`name`, `active`) VALUES ('CTMH | Doctors Hospital', 1);
#EndIf

#IfNotRow facility name Da Vinci Wellness Centre
INSERT INTO `facility` (`name`, `active`) VALUES ('Da Vinci Wellness Centre', 1);
#EndIf

#IfNotRow facility name Doctors Express
INSERT INTO `facility` (`name`, `active`) VALUES ('Doctors Express', 1);
#EndIf

#IfNotRow facility name Dr. Foley's Eye Clinic
INSERT INTO `facility` (`name`, `active`) VALUES ("Dr. Foley's Eye Clinic", 1);
#EndIf

#IfNotRow facility name ENT in Cayman
INSERT INTO `facility` (`name`, `active`) VALUES ('ENT in Cayman', 1);
#EndIf

#IfNotRow facility name Grand Pavilion Centre
INSERT INTO `facility` (`name`, `active`) VALUES ('Grand Pavilion Centre', 1);
#EndIf

#IfNotRow facility name Health City Cayman Islands
INSERT INTO `facility` (`name`, `active`) VALUES ('Health City Cayman Islands', 1);
#EndIf

#IfNotRow facility name Health Services Authority
INSERT INTO `facility` (`name`, `active`) VALUES ('Health Services Authority', 1);
#EndIf

#IfNotRow facility name Helix Healthcare
INSERT INTO `facility` (`name`, `active`) VALUES ('Helix Healthcare', 1);
#EndIf

#IfNotRow facility name Infinite Mind Care
INSERT INTO `facility` (`name`, `active`) VALUES ('Infinite Mind Care', 1);
#EndIf

#IfNotRow facility name Infinity Health
INSERT INTO `facility` (`name`, `active`) VALUES ('Infinity Health', 1);
#EndIf

#IfNotRow facility name Integra Healthcare Ltd.
INSERT INTO `facility` (`name`, `active`) VALUES ('Integra Healthcare Ltd.', 1);
#EndIf

#IfNotRow facility name Island Medical Specialists Cayman Ltd.
INSERT INTO `facility` (`name`, `active`) VALUES ('Island Medical Specialists Cayman Ltd.', 1);
#EndIf

#IfNotRow facility name Novo Clinic Cayman
INSERT INTO `facility` (`name`, `active`) VALUES ('Novo Clinic Cayman', 1);
#EndIf

#IfNotRow facility name Ocean Med
INSERT INTO `facility` (`name`, `active`) VALUES ('Ocean Med', 1);
#EndIf

#IfNotRow facility name Palm Road Medical Ltd.
INSERT INTO `facility` (`name`, `active`) VALUES ('Palm Road Medical Ltd.', 1);
#EndIf

#IfNotRow facility name Royale Medical & Wellness Center
INSERT INTO `facility` (`name`, `active`) VALUES ('Royale Medical & Wellness Center', 1);
#EndIf

#IfNotRow facility name Sedano Medical Group
INSERT INTO `facility` (`name`, `active`) VALUES ('Sedano Medical Group', 1);
#EndIf

#IfNotRow facility name Synergy Chiropractic & Physiotherapy
INSERT INTO `facility` (`name`, `active`) VALUES ('Synergy Chiropractic & Physiotherapy', 1);
#EndIf

#IfNotRow facility name The Children's Clinic Cayman
INSERT INTO `facility` (`name`, `active`) VALUES ("The Children's Clinic Cayman", 1);
#EndIf
