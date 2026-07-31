-- =============================================
-- Patch: eCW ADT Inbound Enhancements (July 30, 2026)
--
-- Ensures all database columns required by the enhanced eCW ADT inbound
-- handler exist. These columns should already be present in standard
-- OpenEMR 7.x installations, but this patch provides safety guards
-- for older or partially-migrated schemas.
--
-- Changes supported by mllp_inbound_handlers.inc.php:
--   PID-29/30: Patient deceased date/indicator
--   PID-40:    Sexual orientation
--   PID-41:    Gender identity
--   PID-12:    County code
--   PID-11.2:  Street line 2
--   NK1-15:    Guardian sex (from Next of Kin)
--   GT1-7:     Guardian work phone (from Guarantor)
--   PD1-4:     Primary care provider (NPI lookup → providerID)
--   IN1-8:     Group number
--   IN1-9:     Plan name / group name
--   IN1-12:    Plan effective date
--   IN1-13:    Plan expiration date
--   IN1-16.3:  Subscriber middle name
--   IN1-43:    Subscriber sex
--
-- Run via: Administration > Files > SQL Patch (paste contents)
--   or via CLI: mysql -u root -p openemr < patch_ecw_adt_enhancements.sql
-- =============================================

-- ── patient_data table: PID enhancements ──

#IfMissingColumn patient_data deceased_date
ALTER TABLE `patient_data` ADD `deceased_date` datetime DEFAULT NULL;
#EndIf

#IfMissingColumn patient_data deceased_reason
ALTER TABLE `patient_data` ADD `deceased_reason` varchar(255) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn patient_data sexual_orientation
ALTER TABLE `patient_data` ADD `sexual_orientation` TEXT;
#EndIf

#IfMissingColumn patient_data gender_identity
ALTER TABLE `patient_data` ADD `gender_identity` TEXT;
#EndIf

#IfMissingColumn patient_data county
ALTER TABLE `patient_data` ADD `county` varchar(40) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn patient_data street_line_2
ALTER TABLE `patient_data` ADD `street_line_2` varchar(255) NOT NULL DEFAULT '';
#EndIf

-- ── patient_data table: Guardian/emergency contact fields ──

#IfMissingColumn patient_data guardiansname
ALTER TABLE `patient_data` ADD `guardiansname` TEXT;
#EndIf

#IfMissingColumn patient_data guardianrelationship
ALTER TABLE `patient_data` ADD `guardianrelationship` TEXT;
#EndIf

#IfMissingColumn patient_data guardiansex
ALTER TABLE `patient_data` ADD `guardiansex` TEXT;
#EndIf

#IfMissingColumn patient_data guardianaddress
ALTER TABLE `patient_data` ADD `guardianaddress` TEXT;
#EndIf

#IfMissingColumn patient_data guardiancity
ALTER TABLE `patient_data` ADD `guardiancity` TEXT;
#EndIf

#IfMissingColumn patient_data guardianstate
ALTER TABLE `patient_data` ADD `guardianstate` TEXT;
#EndIf

#IfMissingColumn patient_data guardianpostalcode
ALTER TABLE `patient_data` ADD `guardianpostalcode` TEXT;
#EndIf

#IfMissingColumn patient_data guardianphone
ALTER TABLE `patient_data` ADD `guardianphone` TEXT;
#EndIf

#IfMissingColumn patient_data guardianworkphone
ALTER TABLE `patient_data` ADD `guardianworkphone` TEXT;
#EndIf

#IfMissingColumn patient_data contact_relationship
ALTER TABLE `patient_data` ADD `contact_relationship` varchar(100) NOT NULL DEFAULT '';
#EndIf

#IfMissingColumn patient_data phone_contact
ALTER TABLE `patient_data` ADD `phone_contact` varchar(255) NOT NULL DEFAULT '';
#EndIf

-- ── patient_data table: Provider assignment (PD1) ──

#IfMissingColumn patient_data providerID
ALTER TABLE `patient_data` ADD `providerID` int(11) DEFAULT NULL;
#EndIf

-- ── insurance_data table: IN1 enhancements ──

#IfMissingColumn insurance_data group_number
ALTER TABLE `insurance_data` ADD `group_number` varchar(255) DEFAULT NULL;
#EndIf

#IfMissingColumn insurance_data plan_name
ALTER TABLE `insurance_data` ADD `plan_name` varchar(255) DEFAULT NULL;
#EndIf

#IfMissingColumn insurance_data subscriber_mname
ALTER TABLE `insurance_data` ADD `subscriber_mname` varchar(255) DEFAULT NULL;
#EndIf

#IfMissingColumn insurance_data subscriber_sex
ALTER TABLE `insurance_data` ADD `subscriber_sex` varchar(25) DEFAULT NULL;
#EndIf

#IfMissingColumn insurance_data date_end
ALTER TABLE `insurance_data` ADD `date_end` date DEFAULT NULL;
#EndIf
