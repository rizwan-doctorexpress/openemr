--
--  Comment Meta Language Constructs:
--
--  #IfNotTable
--    argument: table_name
--    behavior: if the table_name does not exist,  the block will be executed

--  #IfTable
--    argument: table_name
--    behavior: if the table_name does exist, the block will be executed

--  #IfMissingColumn
--    arguments: table_name colname
--    behavior:  if the colname in the table_name table does not exist,  the block will be executed

--  #IfNotColumnType
--    arguments: table_name colname value
--    behavior:  If the table table_name does not have a column colname with a data type equal to value, then the block will be executed

--  #IfNotRow
--    arguments: table_name colname value
--    behavior:  If the table table_name does not have a row where colname = value, the block will be executed.

--  #IfNotRow2D
--    arguments: table_name colname value colname2 value2
--    behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2, the block will be executed.

--  #IfNotRow3D
--    arguments: table_name colname value colname2 value2 colname3 value3
--    behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2 AND colname3 = value3, the block will be executed.

--  #IfNotRow4D
--    arguments: table_name colname value colname2 value2 colname3 value3 colname4 value4
--    behavior:  If the table table_name does not have a row where colname = value AND colname2 = value2 AND colname3 = value3 AND colname4 = value4, the block will be executed.

--  #IfNotRow2Dx2
--    desc:      This is a very specialized function to allow adding items to the list_options table to avoid both redundant option_id and title in each element.
--    arguments: table_name colname value colname2 value2 colname3 value3
--    behavior:  The block will be executed if both statements below are true:
--               1) The table table_name does not have a row where colname = value AND colname2 = value2.
--               2) The table table_name does not have a row where colname = value AND colname3 = value3.

--  #IfNotIndex
--    desc:      This function will allow adding of indexes/keys.
--    arguments: table_name colname
--    behavior:  If the index does not exist, it will be created

--  #EndIf
--    all blocks are terminated with and #EndIf statement.


#IfNotTable track_events
CREATE TABLE `track_events` (
    `id`                  INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_type`     TEXT,
    `event_label`    VARCHAR(255) DEFAULT NULL,
    `event_url`       TEXT,
    `event_target`  TEXT,
    `first_event`     DATETIME NULL,
    `last_event`     DATETIME NULL,
    `label_count`    INT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_event_label_target` (`event_label`, `event_url`(255), `event_target`(255))
) ENGINE = InnoDB COMMENT = 'Telemetry Event Data';
#EndIf

#IfMissingColumn product_registration auth_by_id
ALTER TABLE `product_registration` ADD `auth_by_id` INT(11) NULL;
#EndIf

#IfMissingColumn product_registration telemetry_disabled
ALTER TABLE `product_registration` ADD `telemetry_disabled` TINYINT(1) NULL COMMENT '1 disabled. NULL ask. 0 use option scopes';
#EndIf

#IfMissingColumn product_registration last_ask_date
ALTER TABLE `product_registration` ADD `last_ask_date` DATETIME NULL;
#EndIf

#IfMissingColumn product_registration last_ask_version
ALTER TABLE `product_registration` ADD `last_ask_version` TINYTEXT;
#EndIf

#IfMissingColumn product_registration options
ALTER TABLE `product_registration` ADD `options` TEXT COMMENT 'JSON array of scope options';
#EndIf

UPDATE `list_options`
SET `notes` = '{"form_title":{"presence": {"message": "Title Required"}}}'
WHERE `list_id` = 'page_validation' AND `option_id` = 'add_edit_event#theform_prov' AND `title` = '/interface/main/calendar/add_edit_event.php?prov=true' AND `notes` = '{}';

#IfIndex track_events unique_event_label
ALTER TABLE `track_events` DROP INDEX `unique_event_label`;
#EndIf

#IfIndex track_events unique_event_label_url
ALTER TABLE `track_events` DROP INDEX `unique_event_label_url`;
#EndIf

#IfNotIndex track_events unique_event_label_target
ALTER TABLE `track_events` ADD UNIQUE `unique_event_label_target` (`event_label`, `event_url`(255), `event_target`(255));
#EndIf

-- ============================================================================
-- SENAITE LIMS Integration - Procedure Types Migration
-- All 157 SENAITE AnalysisServices as procedure_types for lab order integration.
-- Result entry names MUST match SENAITE AnalysisService titles exactly
-- because SENAITE resolves analyses by display name text match.
-- ============================================================================

-- Step 1: Create SENAITE procedure provider if it does not already exist
#IfNotRow procedure_providers name SENAITE LIMS (NARALabs)
INSERT INTO procedure_providers (name, npi, send_app_id, send_fac_id, recv_app_id, recv_fac_id, protocol, remote_host, lab_director, active)
VALUES ('SENAITE LIMS (NARALabs)', '', 'OPENEMR', 'DOCTORS_EXPRESS', 'SENAITE', 'NARALABS', 'MLLP', 'host.docker.internal:6006', 0, 1);
#EndIf

-- Step 2: Create full procedure_type hierarchy for SENAITE LIMS
-- Guard: only run if the Hematology category does not exist yet
#IfNotRow2D procedure_type procedure_code HEMA procedure_type rec
SET @lab_id = (SELECT ppid FROM procedure_providers WHERE name = 'SENAITE LIMS (NARALabs)' LIMIT 1);

DELETE FROM procedure_type WHERE lab_id = @lab_id;

-- TOP-LEVEL GROUP
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (0, 'SENAITE LIMS', @lab_id, '', 'grp', 'SENAITE LIMS - NARALabs Laboratory Services', 1, 1);
SET @grp_senaite = LAST_INSERT_ID();

-- CATEGORY: HEMATOLOGY
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Hematology', @lab_id, 'HEMA', 'rec', 'Complete blood counts, differentials, and related tests', 1, 10);
SET @cat_hema = LAST_INSERT_ID();

-- Panel: CBC (Complete Blood Count)
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_hema, 'CBC panel - Blood by Automated count', @lab_id, '58410-2', 'ord', 'Complete Blood Count panel', 1, 1);
SET @ord_cbc = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_cbc, 'White Blood Cells', @lab_id, '6690-2', 'res', 1, 1),
(@ord_cbc, 'Red Blood Cells', @lab_id, '789-8', 'res', 1, 2),
(@ord_cbc, 'Hemoglobin', @lab_id, '718-7', 'res', 1, 3),
(@ord_cbc, 'Hematocrit', @lab_id, '4544-3', 'res', 1, 4),
(@ord_cbc, 'Mean Corpuscular Volume', @lab_id, '787-2', 'res', 1, 5),
(@ord_cbc, 'Mean Corpuscular Hemoglobin', @lab_id, '785-6', 'res', 1, 6),
(@ord_cbc, 'Mean Corpuscular Hemoglobin Concentration', @lab_id, '786-4', 'res', 1, 7),
(@ord_cbc, 'Platelets', @lab_id, '777-3', 'res', 1, 8),
(@ord_cbc, 'Red Cell Distribution Width', @lab_id, '788-0', 'res', 1, 9);

-- Panel: CBC with Differential
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_hema, 'CBC with Differential', @lab_id, '57021-8', 'ord', 'CBC with white cell differential', 1, 2);
SET @ord_cbcdiff = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_cbcdiff, 'White Blood Cells', @lab_id, '6690-2', 'res', 1, 1),
(@ord_cbcdiff, 'Red Blood Cells', @lab_id, '789-8', 'res', 1, 2),
(@ord_cbcdiff, 'Hemoglobin', @lab_id, '718-7', 'res', 1, 3),
(@ord_cbcdiff, 'Hematocrit', @lab_id, '4544-3', 'res', 1, 4),
(@ord_cbcdiff, 'Mean Corpuscular Volume', @lab_id, '787-2', 'res', 1, 5),
(@ord_cbcdiff, 'Mean Corpuscular Hemoglobin', @lab_id, '785-6', 'res', 1, 6),
(@ord_cbcdiff, 'Mean Corpuscular Hemoglobin Concentration', @lab_id, '786-4', 'res', 1, 7),
(@ord_cbcdiff, 'Platelets', @lab_id, '777-3', 'res', 1, 8),
(@ord_cbcdiff, 'Red Cell Distribution Width', @lab_id, '788-0', 'res', 1, 9),
(@ord_cbcdiff, 'Neutrophils', @lab_id, '751-8', 'res', 1, 10),
(@ord_cbcdiff, 'Neutrophils %', @lab_id, '770-8', 'res', 1, 11),
(@ord_cbcdiff, 'Lymphocytes', @lab_id, '731-0', 'res', 1, 12),
(@ord_cbcdiff, 'Lymphocytes %', @lab_id, '736-9', 'res', 1, 13),
(@ord_cbcdiff, 'Monocytes', @lab_id, '742-7', 'res', 1, 14),
(@ord_cbcdiff, 'Monocytes %', @lab_id, '5905-5', 'res', 1, 15),
(@ord_cbcdiff, 'Eosinophils', @lab_id, '711-2', 'res', 1, 16),
(@ord_cbcdiff, 'Eosinophils %', @lab_id, '713-8', 'res', 1, 17),
(@ord_cbcdiff, 'Basophils', @lab_id, '704-7', 'res', 1, 18),
(@ord_cbcdiff, 'Basophils %', @lab_id, '706-2', 'res', 1, 19);

-- Individual: Erythrocyte Sedimentation Rate
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_hema, 'Erythrocyte Sedimentation Rate', @lab_id, '30341-2', 'ord', 'ESR', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Erythrocyte Sedimentation Rate', @lab_id, '30341-2', 'res', 1, 1);

-- Individual: D-Dimer
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_hema, 'D-Dimer', @lab_id, '48065-7', 'ord', 'D-Dimer', 1, 4);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'D-Dimer', @lab_id, '48065-7', 'res', 1, 1);

-- CATEGORY: CHEMISTRY
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Chemistry', @lab_id, 'CHEM', 'rec', 'Metabolic panels, liver, kidney, and general chemistry', 1, 20);
SET @cat_chem = LAST_INSERT_ID();

-- Panel: Electrolyte Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_chem, 'Electrolyte panel - Serum or Plasma', @lab_id, '55231-5', 'ord', 'Basic electrolytes', 1, 1);
SET @ord_lytes = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_lytes, 'Sodium', @lab_id, '2951-2', 'res', 1, 1),
(@ord_lytes, 'Potassium', @lab_id, '2823-3', 'res', 1, 2),
(@ord_lytes, 'Chloride', @lab_id, '2075-0', 'res', 1, 3);

-- Panel: Basic Metabolic Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_chem, 'Basic Metabolic Panel', @lab_id, '51990-0', 'ord', 'BMP', 1, 2);
SET @ord_bmp = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_bmp, 'Glucose', @lab_id, '2345-7', 'res', 1, 1),
(@ord_bmp, 'Urea Nitrogen', @lab_id, '3094-0', 'res', 1, 2),
(@ord_bmp, 'Creatinine', @lab_id, '2160-0', 'res', 1, 3),
(@ord_bmp, 'Sodium', @lab_id, '2951-2', 'res', 1, 4),
(@ord_bmp, 'Potassium', @lab_id, '2823-3', 'res', 1, 5),
(@ord_bmp, 'Chloride', @lab_id, '2075-0', 'res', 1, 6),
(@ord_bmp, 'Calcium', @lab_id, '17861-6', 'res', 1, 7);

-- Panel: Comprehensive Metabolic Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_chem, 'Comprehensive Metabolic Panel', @lab_id, '24323-8', 'ord', 'CMP', 1, 3);
SET @ord_cmp = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_cmp, 'Glucose', @lab_id, '2345-7', 'res', 1, 1),
(@ord_cmp, 'Urea Nitrogen', @lab_id, '3094-0', 'res', 1, 2),
(@ord_cmp, 'Creatinine', @lab_id, '2160-0', 'res', 1, 3),
(@ord_cmp, 'Sodium', @lab_id, '2951-2', 'res', 1, 4),
(@ord_cmp, 'Potassium', @lab_id, '2823-3', 'res', 1, 5),
(@ord_cmp, 'Chloride', @lab_id, '2075-0', 'res', 1, 6),
(@ord_cmp, 'Calcium', @lab_id, '17861-6', 'res', 1, 7),
(@ord_cmp, 'Albumin', @lab_id, '1751-7', 'res', 1, 8),
(@ord_cmp, 'Total Protein', @lab_id, '2885-2', 'res', 1, 9),
(@ord_cmp, 'Bilirubin', @lab_id, '1975-2', 'res', 1, 10),
(@ord_cmp, 'Alanine aminotransferase', @lab_id, '1742-6', 'res', 1, 11),
(@ord_cmp, 'Aspartate aminotransferase', @lab_id, '1920-8', 'res', 1, 12),
(@ord_cmp, 'Alkaline Phosphatase', @lab_id, '6768-6', 'res', 1, 13);

-- Panel: Hepatic Function Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_chem, 'Hepatic Function Panel', @lab_id, '24325-3', 'ord', 'Liver function tests', 1, 4);
SET @ord_lft = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_lft, 'Alanine aminotransferase', @lab_id, '1742-6', 'res', 1, 1),
(@ord_lft, 'Aspartate aminotransferase', @lab_id, '1920-8', 'res', 1, 2),
(@ord_lft, 'Alkaline Phosphatase', @lab_id, '6768-6', 'res', 1, 3),
(@ord_lft, 'Bilirubin', @lab_id, '1975-2', 'res', 1, 4),
(@ord_lft, 'Albumin', @lab_id, '1751-7', 'res', 1, 5),
(@ord_lft, 'Total Protein', @lab_id, '2885-2', 'res', 1, 6),
(@ord_lft, 'Gamma-glutamyl Transferase', @lab_id, '2324-2', 'res', 1, 7);

-- Panel: Renal Function Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_chem, 'Renal Function Panel', @lab_id, '24362-6', 'ord', 'Kidney function tests', 1, 5);
SET @ord_renal = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_renal, 'Urea Nitrogen', @lab_id, '3094-0', 'res', 1, 1),
(@ord_renal, 'Creatinine', @lab_id, '2160-0', 'res', 1, 2),
(@ord_renal, 'Uric Acid', @lab_id, '3084-1', 'res', 1, 3),
(@ord_renal, 'Sodium', @lab_id, '2951-2', 'res', 1, 4),
(@ord_renal, 'Potassium', @lab_id, '2823-3', 'res', 1, 5),
(@ord_renal, 'Chloride', @lab_id, '2075-0', 'res', 1, 6),
(@ord_renal, 'Calcium', @lab_id, '17861-6', 'res', 1, 7),
(@ord_renal, 'Phosphorus', @lab_id, '2777-1', 'res', 1, 8),
(@ord_renal, 'Magnesium', @lab_id, '19123-9', 'res', 1, 9),
(@ord_renal, 'Albumin', @lab_id, '1751-7', 'res', 1, 10);

-- Individual: Amylase
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_chem, 'Amylase', @lab_id, '1798-8', 'ord', 1, 10);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Amylase', @lab_id, '1798-8', 'res', 1, 1);

-- Individual: Uric Acid
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_chem, 'Uric Acid', @lab_id, '3084-1', 'ord', 1, 11);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Uric Acid', @lab_id, '3084-1', 'res', 1, 1);

-- Individual: Magnesium
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_chem, 'Magnesium', @lab_id, '19123-9', 'ord', 1, 12);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Magnesium', @lab_id, '19123-9', 'res', 1, 1);

-- Individual: Phosphorus
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_chem, 'Phosphorus', @lab_id, '2777-1', 'ord', 1, 13);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Phosphorus', @lab_id, '2777-1', 'res', 1, 1);

-- CATEGORY: LIPIDS
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Lipids', @lab_id, 'LIPID', 'rec', 'Cholesterol and lipid studies', 1, 30);
SET @cat_lipid = LAST_INSERT_ID();

-- Panel: Lipid Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_lipid, 'Lipid Panel', @lab_id, '57698-3', 'ord', 'Standard lipid panel', 1, 1);
SET @ord_lipid = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_lipid, 'Cholesterol', @lab_id, '2093-3', 'res', 1, 1),
(@ord_lipid, 'Tryglicerides', @lab_id, '2571-8', 'res', 1, 2),
(@ord_lipid, 'High-Density Lipoprotein (HDL)', @lab_id, '2085-9', 'res', 1, 3),
(@ord_lipid, 'Low-Density Lipoprotein (LDL)', @lab_id, '13457-7', 'res', 1, 4),
(@ord_lipid, 'Very-Low-Density Lipoprotein (VLDL)', @lab_id, '13458-5', 'res', 1, 5);

-- CATEGORY: CARDIAC MARKERS
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Cardiac Markers', @lab_id, 'CARD', 'rec', 'Cardiac enzymes and biomarkers', 1, 40);
SET @cat_card = LAST_INSERT_ID();

-- Panel: Cardiac Enzymes Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_card, 'Cardiac Enzymes Panel', @lab_id, '34534-8', 'ord', 'Cardiac enzymes panel', 1, 1);
SET @ord_cardiac = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_cardiac, 'Troponin I', @lab_id, '10839-9', 'res', 1, 1),
(@ord_cardiac, 'Creatine Kinase', @lab_id, '2157-6', 'res', 1, 2),
(@ord_cardiac, 'Creatine Kinase MB', @lab_id, '13969-1', 'res', 1, 3),
(@ord_cardiac, 'Creatine Kinase MB Elph', @lab_id, '12187-1', 'res', 1, 4),
(@ord_cardiac, 'Lactate dehydrogenase', @lab_id, '2532-0', 'res', 1, 5),
(@ord_cardiac, 'B-Type Natriuretic Peptide', @lab_id, '30934-4', 'res', 1, 6);

-- Individual: Troponin I
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_card, 'Troponin I', @lab_id, '10839-9', 'ord', 1, 2);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Troponin I', @lab_id, '10839-9', 'res', 1, 1);

-- Individual: B-Type Natriuretic Peptide
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_card, 'B-Type Natriuretic Peptide', @lab_id, '30934-4', 'ord', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'B-Type Natriuretic Peptide', @lab_id, '30934-4', 'res', 1, 1);

-- CATEGORY: DIABETES & GLUCOSE
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Diabetes & Glucose', @lab_id, 'DIAB', 'rec', 'Glucose and diabetes monitoring tests', 1, 50);
SET @cat_diab = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_diab, 'Glucose', @lab_id, '2345-7', 'ord', 1, 1);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Glucose', @lab_id, '2345-7', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_diab, 'Fasting Blood Glucose', @lab_id, '1558-6', 'ord', 1, 2);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Fasting Blood Glucose', @lab_id, '1558-6', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_diab, 'HBA1c', @lab_id, '4548-4', 'ord', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'HBA1c', @lab_id, '4548-4', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_diab, 'Two-Hour Postprandial Glucose', @lab_id, '1521-4', 'ord', 1, 4);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Two-Hour Postprandial Glucose', @lab_id, '1521-4', 'res', 1, 1);

-- CATEGORY: ENDOCRINE / HORMONES
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Endocrine & Hormones', @lab_id, 'ENDO', 'rec', 'Thyroid, reproductive, and other hormones', 1, 60);
SET @cat_endo = LAST_INSERT_ID();

-- Panel: Thyroid Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_endo, 'Thyroid Panel', @lab_id, '34528-0', 'ord', 'TSH, Free T3, Free T4', 1, 1);
SET @ord_thyroid = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_thyroid, 'Thyrotropin', @lab_id, '3016-3', 'res', 1, 1),
(@ord_thyroid, 'Thyroxine, Free (T4 Free)', @lab_id, '3024-7', 'res', 1, 2),
(@ord_thyroid, 'Triiodothyronine, Free (Free T3)', @lab_id, '3051-0', 'res', 1, 3);

-- Individual hormones
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'Thyrotropin', @lab_id, '3016-3', 'ord', 1, 2);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Thyrotropin', @lab_id, '3016-3', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'Estradiol', @lab_id, '2243-4', 'ord', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Estradiol', @lab_id, '2243-4', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'Progesterone', @lab_id, '2839-9', 'ord', 1, 4);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Progesterone', @lab_id, '2839-9', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'Prolactin', @lab_id, '2842-3', 'ord', 1, 5);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Prolactin', @lab_id, '2842-3', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'Follitropin', @lab_id, '15067-2', 'ord', 1, 6);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Follitropin', @lab_id, '15067-2', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'Lutropin', @lab_id, '10501-5', 'ord', 1, 7);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Lutropin', @lab_id, '10501-5', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_endo, 'hCG, Total, Quantitative', @lab_id, '21198-7', 'ord', 1, 8);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'hCG, Total, Quantitative', @lab_id, '21198-7', 'res', 1, 1);

-- CATEGORY: IRON & VITAMINS
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Iron & Vitamins', @lab_id, 'VITM', 'rec', 'Iron studies, vitamins, and nutritional markers', 1, 70);
SET @cat_vit = LAST_INSERT_ID();

-- Panel: Iron Studies
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_vit, 'Iron Studies Panel', @lab_id, '34532-2', 'ord', 'Iron, TIBC, Ferritin, Transferrin, Saturation', 1, 1);
SET @ord_iron = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_iron, 'Iron', @lab_id, '2498-4', 'res', 1, 1),
(@ord_iron, 'Iron binding capacity', @lab_id, '2500-7', 'res', 1, 2),
(@ord_iron, 'Iron saturation', @lab_id, '2502-3', 'res', 1, 3),
(@ord_iron, 'Ferritin', @lab_id, '2276-4', 'res', 1, 4),
(@ord_iron, 'Transferrin', @lab_id, '3034-6', 'res', 1, 5);

-- Individual vitamins
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_vit, 'Vitamin B12', @lab_id, '2132-9', 'ord', 1, 2);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Vitamin B12', @lab_id, '2132-9', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_vit, 'Vitamin D, 25-Hydroxy', @lab_id, '1989-3', 'ord', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Vitamin D, 25-Hydroxy', @lab_id, '1989-3', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_vit, 'Folate', @lab_id, '2284-8', 'ord', 1, 4);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Folate', @lab_id, '2284-8', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_vit, 'Ferritin', @lab_id, '2276-4', 'ord', 1, 5);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Ferritin', @lab_id, '2276-4', 'res', 1, 1);

-- CATEGORY: INFLAMMATORY MARKERS
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Inflammatory Markers', @lab_id, 'INFL', 'rec', 'CRP, ESR, and autoimmune markers', 1, 80);
SET @cat_infl = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_infl, 'C Reactive Protein', @lab_id, '1988-5', 'ord', 1, 1);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'C Reactive Protein', @lab_id, '1988-5', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_infl, 'C-Reactive Protein, High Sensitivity', @lab_id, '30522-7', 'ord', 1, 2);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'C-Reactive Protein, High Sensitivity', @lab_id, '30522-7', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_infl, 'Rheumatoid factor', @lab_id, '11572-5', 'ord', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Rheumatoid factor', @lab_id, '11572-5', 'res', 1, 1);

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_infl, 'Nuclear antibody', @lab_id, '8061-4', 'ord', 1, 4);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Nuclear antibody', @lab_id, '8061-4', 'res', 1, 1);

-- CATEGORY: SEROLOGY & INFECTIOUS DISEASE
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Serology & Infectious Disease', @lab_id, 'SERO', 'rec', 'HIV, Hepatitis, STI, and viral panels', 1, 90);
SET @cat_sero = LAST_INSERT_ID();

-- Panel: Hepatitis Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_sero, 'Hepatitis Panel', @lab_id, '24360-0', 'ord', 'Hepatitis A, B, C screening', 1, 1);
SET @ord_hep = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_hep, 'Hepatitis A virus (HAV) antibody', @lab_id, '20575-7', 'res', 1, 1),
(@ord_hep, 'Hepatitis A virus (HAV) IgM antibody', @lab_id, '22314-9', 'res', 1, 2),
(@ord_hep, 'Hepatitis B virus (HBV) Surface antigen', @lab_id, '5196-1', 'res', 1, 3),
(@ord_hep, 'Hepatitis B virus (HBV) Core IgM antibody', @lab_id, '31204-1', 'res', 1, 4),
(@ord_hep, 'Hepatitis C virus (HCV) antibody', @lab_id, '16128-1', 'res', 1, 5);

-- Panel: STI Panel
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_sero, 'STI Screening Panel', @lab_id, 'STI-PANEL', 'ord', 'Sexually transmitted infections screening', 1, 2);
SET @ord_sti = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_sti, 'Chlamydia trachomatis', @lab_id, '21613-5', 'res', 1, 1),
(@ord_sti, 'Neisseria gonorrhoeae', @lab_id, '21415-5', 'res', 1, 2),
(@ord_sti, 'Treponema pallidum (VDRL)', @lab_id, '5292-8', 'res', 1, 3),
(@ord_sti, 'Herpes simplex virus 1 (HSV 1)', @lab_id, '8039-0', 'res', 1, 4),
(@ord_sti, 'Herpes simplex virus 2 (HSV 2)', @lab_id, '8040-8', 'res', 1, 5),
(@ord_sti, 'Trichomonas vaginalis', @lab_id, '699-9', 'res', 1, 6),
(@ord_sti, 'Mycoplasma genitalium', @lab_id, '49899-8', 'res', 1, 7),
(@ord_sti, 'Mycoplasma hominis', @lab_id, '688-2', 'res', 1, 8),
(@ord_sti, 'Ureaplasma urealyticum', @lab_id, '698-1', 'res', 1, 9);

-- Individual: HIV
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_sero, 'HIV 1+2 antibody', @lab_id, '56888-1', 'ord', 1, 3);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'HIV 1+2 antibody', @lab_id, '56888-1', 'res', 1, 1);

-- Panel: Influenza
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_sero, 'Influenza Panel', @lab_id, 'FLU-PANEL', 'ord', 'Influenza A and B antigen', 1, 4);
SET @ord_flu = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_flu, 'Influenza virus A Ag', @lab_id, '6440-2', 'res', 1, 1),
(@ord_flu, 'Influenza virus B Ag', @lab_id, '6441-0', 'res', 1, 2);

-- Panel: Cardiolipin Antibodies
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_sero, 'Cardiolipin Antibodies Panel', @lab_id, 'CARD-AB', 'ord', 'Antiphospholipid panel', 1, 5);
SET @ord_cardab = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_cardab, 'Cardiolipin IgA Ab', @lab_id, '8036-6', 'res', 1, 1),
(@ord_cardab, 'Cardiolipin IgG Ab', @lab_id, '3182-3', 'res', 1, 2),
(@ord_cardab, 'Cardiolipin IgM Ab', @lab_id, '3184-9', 'res', 1, 3);

-- CATEGORY: URINALYSIS
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Urinalysis', @lab_id, 'UA', 'rec', 'Complete urinalysis and urine chemistry', 1, 100);
SET @cat_ua = LAST_INSERT_ID();

-- Panel: Complete Urinalysis
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_ua, 'Complete Urinalysis', @lab_id, '24356-8', 'ord', 'Dipstick and microscopy', 1, 1);
SET @ord_ua = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_ua, 'Urine Color', @lab_id, '5778-6', 'res', 1, 1),
(@ord_ua, 'Urine Clarity', @lab_id, '32167-9', 'res', 1, 2),
(@ord_ua, 'Specific Gravity in Urine', @lab_id, '5811-5', 'res', 1, 3),
(@ord_ua, 'Urine pH', @lab_id, '5803-2', 'res', 1, 4),
(@ord_ua, 'Protein in Urine by test strip', @lab_id, '20454-5', 'res', 1, 5),
(@ord_ua, 'Glucose in Urine', @lab_id, '5792-7', 'res', 1, 6),
(@ord_ua, 'Ketones in Urine', @lab_id, '2514-8', 'res', 1, 7),
(@ord_ua, 'Bilirubin in Urine', @lab_id, '1977-8', 'res', 1, 8),
(@ord_ua, 'Urobilinogen in Urine', @lab_id, '20405-7', 'res', 1, 9),
(@ord_ua, 'Blood in Urine', @lab_id, '5794-3', 'res', 1, 10),
(@ord_ua, 'Nitrites in Urine', @lab_id, '5802-4', 'res', 1, 11),
(@ord_ua, 'Leukocytes in Urine', @lab_id, '5799-2', 'res', 1, 12),
(@ord_ua, 'Red Blood Cells (RBC) in Urine', @lab_id, '13945-1', 'res', 1, 13),
(@ord_ua, 'White Blood Cells (WBC) in Urine', @lab_id, '5821-4', 'res', 1, 14),
(@ord_ua, 'Bacteria in Urine', @lab_id, '25145-4', 'res', 1, 15),
(@ord_ua, 'Casts in Urine', @lab_id, '24124-0', 'res', 1, 16),
(@ord_ua, 'Crystals in Urine', @lab_id, '5783-6', 'res', 1, 17),
(@ord_ua, 'Squamous epithelial cells in Urine', @lab_id, '13653-1', 'res', 1, 18),
(@ord_ua, 'Transitional epithelial cells in Urine', @lab_id, '26027-3', 'res', 1, 19),
(@ord_ua, 'Renal epithelial cells in Urine', @lab_id, '26028-1', 'res', 1, 20),
(@ord_ua, 'Mucus in Urine', @lab_id, '8247-9', 'res', 1, 21),
(@ord_ua, 'Amorphous sediment in Urine', @lab_id, '12258-0', 'res', 1, 22),
(@ord_ua, 'Yeast in Urine', @lab_id, '5798-4', 'res', 1, 23),
(@ord_ua, 'Spermatozoa in Urine', @lab_id, '49317-1', 'res', 1, 24),
(@ord_ua, 'Thricomonas vaginalis in Urine', @lab_id, '32766-8', 'res', 1, 25),
(@ord_ua, 'Appearance of Urine', @lab_id, '5767-9', 'res', 1, 26);

-- Individual: Urine Culture
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@cat_ua, 'Bacteria in Urine by Culture', @lab_id, '630-4', 'ord', 1, 2);
SET @t = LAST_INSERT_ID();
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq)
VALUES (@t, 'Bacteria in Urine by Culture', @lab_id, '630-4', 'res', 1, 1);

-- Panel: Urine Protein Studies
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_ua, 'Urine Protein Studies', @lab_id, 'UA-PROT', 'ord', 'Albumin, protein ratios in urine', 1, 3);
SET @ord_uprot = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_uprot, 'Protein in Urine', @lab_id, '2888-6', 'res', 1, 1),
(@ord_uprot, 'Albumin in Urine', @lab_id, '1754-1', 'res', 1, 2),
(@ord_uprot, 'Creatinine in Urine', @lab_id, '2161-8', 'res', 1, 3),
(@ord_uprot, 'Albumin/Creatinine in Urine', @lab_id, '9318-7', 'res', 1, 4),
(@ord_uprot, 'Albumin/Protein total in Urine', @lab_id, '32294-1', 'res', 1, 5),
(@ord_uprot, 'Microalbumin/Creatinine in 24h Urine', @lab_id, '14959-1', 'res', 1, 6),
(@ord_uprot, 'Protein monoclonal/Protein total in Urine', @lab_id, '13437-9', 'res', 1, 7);

-- CATEGORY: DRUG SCREEN
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Drug Screen', @lab_id, 'DRUG', 'rec', 'Urine and serum drug screening', 1, 110);
SET @cat_drug = LAST_INSERT_ID();

-- Panel: Urine Drug Screen (10-panel)
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_drug, 'Urine Drug Screen Panel', @lab_id, '8283-4', 'ord', '10-panel urine drug screen', 1, 1);
SET @ord_uds = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_uds, 'Amphetamines', @lab_id, '8150-5', 'res', 1, 1),
(@ord_uds, 'Barbiturates', @lab_id, '3377-9', 'res', 1, 2),
(@ord_uds, 'Benzodiazepines', @lab_id, '3390-2', 'res', 1, 3),
(@ord_uds, 'Buprenorphines', @lab_id, '3432-2', 'res', 1, 4),
(@ord_uds, 'Cocaine', @lab_id, '3397-7', 'res', 1, 5),
(@ord_uds, 'Methadone', @lab_id, '3773-9', 'res', 1, 6),
(@ord_uds, 'Methamphetamine', @lab_id, '19570-1', 'res', 1, 7),
(@ord_uds, 'Methylenedioxymethamphetamine', @lab_id, '42689-2', 'res', 1, 8),
(@ord_uds, 'Opiates', @lab_id, '19295-5', 'res', 1, 9),
(@ord_uds, 'oxyCODONE', @lab_id, '59299-9', 'res', 1, 10),
(@ord_uds, 'Phencyclidine', @lab_id, '3926-3', 'res', 1, 11),
(@ord_uds, 'Tetrahydrocannabinol', @lab_id, '3426-4', 'res', 1, 12);

-- CATEGORY: BLOOD BANKING
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Blood Banking', @lab_id, 'BBNK', 'rec', 'ABO and Rh typing', 1, 120);
SET @cat_bbnk = LAST_INSERT_ID();

-- Panel: Blood Type
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_bbnk, 'Blood Type and Screen', @lab_id, '34532-8', 'ord', 'ABO group and Rh type', 1, 1);
SET @ord_btype = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_btype, 'ABO group', @lab_id, '882-1', 'res', 1, 1),
(@ord_btype, 'Rh Type', @lab_id, '10331-7', 'res', 1, 2);

-- CATEGORY: PROTEIN STUDIES
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@grp_senaite, 'Protein Studies', @lab_id, 'PROT', 'rec', 'Serum protein electrophoresis and immunofixation', 1, 130);
SET @cat_prot = LAST_INSERT_ID();

-- Panel: Serum Protein Electrophoresis
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_prot, 'Serum Protein Electrophoresis', @lab_id, '13978-2', 'ord', 'SPEP with fractions', 1, 1);
SET @ord_spep = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_spep, 'Total Protein', @lab_id, '2885-2', 'res', 1, 1),
(@ord_spep, 'Albumin', @lab_id, '1751-7', 'res', 1, 2),
(@ord_spep, 'Alpha 1 globulin', @lab_id, '2864-7', 'res', 1, 3),
(@ord_spep, 'Alpha 2 globulin', @lab_id, '2868-8', 'res', 1, 4),
(@ord_spep, 'Beta 1 globulin', @lab_id, '32729-6', 'res', 1, 5),
(@ord_spep, 'Beta 2 globulin', @lab_id, '32730-4', 'res', 1, 6),
(@ord_spep, 'Gamma globulin', @lab_id, '2872-0', 'res', 1, 7),
(@ord_spep, 'Protein Fractions Interpretation', @lab_id, '49298-3', 'res', 1, 8),
(@ord_spep, 'Immunofixation', @lab_id, '11052-8', 'res', 1, 9),
(@ord_spep, 'Kappa light chains', @lab_id, '11050-2', 'res', 1, 10),
(@ord_spep, 'Lambda light chains', @lab_id, '11051-0', 'res', 1, 11),
(@ord_spep, 'Kappa/Lambda light chains', @lab_id, '11053-6', 'res', 1, 12);

-- Panel: Urine Protein Electrophoresis
INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, description, activity, seq)
VALUES (@cat_prot, 'Urine Protein Electrophoresis', @lab_id, '13981-6', 'ord', 'UPEP', 1, 2);
SET @ord_upep = LAST_INSERT_ID();

INSERT INTO procedure_type (parent, name, lab_id, procedure_code, procedure_type, activity, seq) VALUES
(@ord_upep, 'Alpha 1 globulin/Protein total in Urine', @lab_id, '13983-2', 'res', 1, 1),
(@ord_upep, 'Alpha 2 globulin/Protein total in 24h Urine', @lab_id, '13984-0', 'res', 1, 2),
(@ord_upep, 'Beta globulin/Protein total in 24h Urine', @lab_id, '13985-7', 'res', 1, 3),
(@ord_upep, 'Gamma globulin/Protein total in 24h Urine', @lab_id, '13986-5', 'res', 1, 4);

#EndIf

-- Step 3: Auto-populate lims_push_provider_id global with the SENAITE provider ppid
#IfNotRow globals gl_name lims_push_provider_id
INSERT INTO `globals` (gl_name, gl_index, gl_value)
SELECT 'lims_push_provider_id', 0, ppid FROM procedure_providers WHERE name = 'SENAITE LIMS (NARALabs)' LIMIT 1;
#EndIf

-- Step 4: Create "SENAITE Diagnostic Reports" document category for lab result PDFs
-- Note: #IfNotRow2D cannot handle values with spaces, so we use conditional SQL instead
SET @senaite_cat_exists = (SELECT COUNT(*) FROM categories WHERE name = 'SENAITE Diagnostic Reports' AND parent = 1);
SET @next_cat_id = IF(@senaite_cat_exists = 0, (SELECT MAX(id) + 1 FROM categories), NULL);
SET @max_rght = IF(@senaite_cat_exists = 0, (SELECT MAX(rght) FROM categories), NULL);
UPDATE categories SET rght = rght + 2 WHERE @senaite_cat_exists = 0 AND rght >= @max_rght;
UPDATE categories SET lft = lft + 2 WHERE @senaite_cat_exists = 0 AND lft > @max_rght;
INSERT INTO categories (id, name, value, parent, lft, rght, aco_spec, codes)
SELECT @next_cat_id, 'SENAITE Diagnostic Reports', '', 1, @max_rght, @max_rght + 1, 'patients|docs', ''
FROM DUAL WHERE @senaite_cat_exists = 0;
UPDATE categories SET rght = @max_rght + 2 WHERE @senaite_cat_exists = 0 AND id = 1;

-- ============================================================================
-- eCW ADT Inbound Enhancements (July 30, 2026)
--
-- Ensures all columns required by the enhanced eCW ADT inbound handler
-- (mllp_inbound_handlers.inc.php) exist in the database.
-- Fields added: PID-29/30 (deceased), PID-40/41 (sexual orientation,
-- gender identity), NK1-15 (guardian sex), GT1-7 (guardian work phone),
-- PD1-4 (providerID), IN1-8/9/12/13/16.3/43 (insurance enhancements).
-- ============================================================================

-- ── patient_data: PID enhancements ──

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

-- ── patient_data: Guardian / emergency contact fields ──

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

-- ── patient_data: Provider assignment (PD1) ──

#IfMissingColumn patient_data providerID
ALTER TABLE `patient_data` ADD `providerID` int(11) DEFAULT NULL;
#EndIf

-- ── insurance_data: IN1 enhancements ──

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
