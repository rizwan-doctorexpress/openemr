#!/usr/bin/env php
<?php

/**
 * eCW Document Categories Migration Script
 *
 * Adds eCW document category folders and report codes to the OpenEMR categories table.
 * Safe to run multiple times - skips categories that already exist.
 *
 * Usage:
 *   From inside the OpenEMR container:
 *     php /var/www/localhost/htdocs/openemr/contrib/ecw_categories_migration.php
 *
 *   Or via docker exec:
 *     docker exec <openemr-container> php /var/www/localhost/htdocs/openemr/contrib/ecw_categories_migration.php
 *
 * @package   OpenEMR
 */

// Bootstrap OpenEMR
$_GET['site'] = 'default';
$ignoreAuth = true;

// Find the OpenEMR root
$openemrRoot = dirname(__DIR__);
require_once($openemrRoot . '/interface/globals.php');

echo "=== eCW Document Categories Migration ===\n\n";

// eCW categories with their report codes
$ecw_categories = [
    ['name' => 'KAP Forms',                     'code' => 'KF'],
    ['name' => 'Psych Notes',                    'code' => 'PSYCH'],
    ['name' => 'Requisition Forms',              'code' => 'RF'],
    ['name' => 'Correspondence',                 'code' => 'C'],
    ['name' => 'eCW Report Folder',              'code' => ''],
    ['name' => 'Power of Attorney',              'code' => 'POA'],
    ['name' => 'Patient Information Documents',  'code' => 'PID'],
    ['name' => 'Employer Authorisation Forms',   'code' => 'EAF'],
    ['name' => 'Medical Cannabis Forms',         'code' => 'MCF'],
    ['name' => 'Consent Forms',                  'code' => 'CF'],
    ['name' => 'Medical Release Forms',          'code' => 'MRF'],
    ['name' => 'ID and Insurance Card',          'code' => 'I&IC'],
    ['name' => 'Accident Forms',                 'code' => 'AF'],
    ['name' => 'Work Permit',                    'code' => 'WP'],
    ['name' => 'ECG',                            'code' => 'E'],
    ['name' => 'X-Ray Reports',                  'code' => 'XR'],
    ['name' => 'Referrals In',                   'code' => 'RIN'],
    ['name' => 'Referrals Out',                  'code' => 'ROUT'],
    ['name' => 'Lab Results',                    'code' => 'LR'],
    ['name' => 'Chart Documents',                'code' => 'CD'],
    ['name' => 'Consult Notes',                  'code' => 'CN'],
    ['name' => 'Life Insurance Docs',            'code' => 'LID'],
    ['name' => 'Immunization Forms',             'code' => 'IF'],
    ['name' => 'Procedure Documents',            'code' => 'PD'],
    ['name' => 'Ultrasound Reports',             'code' => 'UR'],
    ['name' => 'Controlled Drug PIL',            'code' => 'CDP'],
    ['name' => 'Misc.',                          'code' => 'M'],
    ['name' => 'Dermatology Drawing',            'code' => 'DD'],
];

$added = 0;
$updated = 0;
$skipped = 0;

// Fix AUTO_INCREMENT if it's out of sync (prevents "Duplicate entry '0' for key 'PRIMARY'")
$maxCatId = sqlQuery("SELECT MAX(id) as max_id FROM categories");
$nextCatId = (int)($maxCatId['max_id'] ?? 0) + 1;
sqlStatement("ALTER TABLE categories AUTO_INCREMENT = $nextCatId");
echo "  AUTO_INCREMENT set to $nextCatId\n\n";

foreach ($ecw_categories as $cat) {
    // Check if category already exists
    $existing = sqlQuery("SELECT id, codes FROM categories WHERE name = ?", [$cat['name']]);

    if (!empty($existing['id'])) {
        // Category exists - update report code if missing
        if (empty($existing['codes']) && !empty($cat['code'])) {
            sqlStatement("UPDATE categories SET codes = ? WHERE id = ?", [$cat['code'], $existing['id']]);
            echo "  UPDATED: '{$cat['name']}' - added report code '{$cat['code']}'\n";
            $updated++;
        } else {
            echo "  SKIP:    '{$cat['name']}' - already exists (id={$existing['id']})\n";
            $skipped++;
        }
        continue;
    }

    // Get the root category's current rght value
    $root = sqlQuery("SELECT id, rght FROM categories WHERE parent = 0 AND name = 'Categories'");
    if (empty($root)) {
        echo "  ERROR: Root 'Categories' node not found!\n";
        exit(1);
    }

    $newLft = $root['rght'];
    $newRght = $newLft + 1;

    // Expand root node to make room (2 slots)
    sqlStatement("UPDATE categories SET rght = rght + 2 WHERE rght >= ?", [$newLft]);
    sqlStatement("UPDATE categories SET lft = lft + 2 WHERE lft > ?", [$newLft]);

    // Insert the new category
    $newId = sqlInsert(
        "INSERT INTO categories (name, value, parent, lft, rght, aco_spec, codes) VALUES (?, '', 1, ?, ?, 'patients|docs', ?)",
        [$cat['name'], $newLft, $newRght, $cat['code']]
    );

    // Update sequence
    sqlStatement("UPDATE categories_seq SET id = GREATEST(id, ?)", [$newId]);

    echo "  ADDED:   '{$cat['name']}' (id={$newId}, code='{$cat['code']}')\n";
    $added++;
}

echo "\n=== Categories Migration Complete ===\n";
echo "  Added:   $added\n";
echo "  Updated: $updated\n";
echo "  Skipped: $skipped\n";
echo "  Total:   " . ($added + $updated + $skipped) . "\n";

// ============================================
// PART 2: HL7 Message Templates table
// ============================================
echo "\n=== HL7 Message Templates Setup ===\n\n";

// Create table if not exists
sqlStatement("CREATE TABLE IF NOT EXISTS `hl7_message_templates` (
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
) ENGINE=InnoDB");
echo "  Table 'hl7_message_templates' ensured.\n";

// Seed default MDM^T02 template if none exists
$existing_tpl = sqlQuery("SELECT id FROM hl7_message_templates WHERE message_type = 'MDM^T02' AND is_default = 1");
if (empty($existing_tpl['id'])) {
    $default_template = "MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||MDM^T02|{sys.msgid}|{pp.DorP}|2.3\rEVN|T02|{sys.timestamp}\rPID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}\rTXA|1|{doc.category_code}^{doc.category_name}|AP|{doc.date}|{provider.npi}^{provider.lname}^{provider.fname}|{doc.date}||||||{doc.unique_id}||||{doc.filename}|AU\r{doc.obx_segment}";

    sqlInsert(
        "INSERT INTO hl7_message_templates (template_name, message_type, template_body, description, is_default) VALUES (?, ?, ?, ?, 1)",
        [
            'Default MDM^T02 (eCW-compatible)',
            'MDM^T02',
            $default_template,
            'Default template matching eCW-compatible MDM^T02 output with Report Code and Name in TXA-2'
        ]
    );
    echo "  ADDED:   Default MDM^T02 template seeded.\n";
} else {
    echo "  SKIP:    Default MDM^T02 template already exists (id={$existing_tpl['id']}).\n";
}

// Seed default MDM^T10 template (document replacement)
$existing_t10 = sqlQuery("SELECT id FROM hl7_message_templates WHERE message_type = 'MDM^T10' AND is_default = 1");
if (empty($existing_t10['id'])) {
    $t10_template = "MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||MDM^T10|{sys.msgid}|{pp.DorP}|2.3\rEVN|T10|{sys.timestamp}\rPID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}\rTXA|1|{doc.category_code}^{doc.category_name}|AP|{doc.date}|{provider.npi}^{provider.lname}^{provider.fname}|{doc.date}||||||{doc.unique_id}||||{doc.filename}|AU\r{doc.obx_segment}";

    sqlInsert(
        "INSERT INTO hl7_message_templates (template_name, message_type, template_body, description, is_default) VALUES (?, ?, ?, ?, 1)",
        [
            'Default MDM^T10 (eCW-compatible)',
            'MDM^T10',
            $t10_template,
            'Default template for MDM^T10 document replacement. Same UUID in TXA-12 replaces original T02 document in eCW.'
        ]
    );
    echo "  ADDED:   Default MDM^T10 template seeded.\n";
} else {
    echo "  SKIP:    Default MDM^T10 template already exists (id={$existing_t10['id']}).\n";
}

// Seed default ADT^A04 template
$existing_adt = sqlQuery("SELECT id FROM hl7_message_templates WHERE message_type = 'ADT^A04' AND is_default = 1");
if (empty($existing_adt['id'])) {
    $adt_template = "MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||ADT^{event.type}|{sys.msgid}|{pp.DorP}|2.3\rEVN|{event.type}|{sys.timestamp}\rPID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}|||||{patient.ss}\rPV1|1|O";

    sqlInsert(
        "INSERT INTO hl7_message_templates (template_name, message_type, template_body, description, is_default) VALUES (?, ?, ?, ?, 1)",
        [
            'Default ADT^A04 (eCW-compatible)',
            'ADT^A04',
            $adt_template,
            'Default template for ADT patient demographic push (A04/A08/A11)'
        ]
    );
    echo "  ADDED:   Default ADT^A04 template seeded.\n";
} else {
    echo "  SKIP:    Default ADT^A04 template already exists (id={$existing_adt['id']}).\n";
}

// Seed default SIU^S12 template
$existing_siu = sqlQuery("SELECT id FROM hl7_message_templates WHERE message_type = 'SIU^S12' AND is_default = 1");
if (empty($existing_siu['id'])) {
    $siu_template = "MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||SIU^{event.type}|{sys.msgid}|{pp.DorP}|2.3\rSCH|{appointment.eid}||||||{appointment.reason}|{appointment.category_id}^{appointment.category_name}|{appointment.duration}^min|min|^^{appointment.duration}^{appointment.start_datetime}^{appointment.end_datetime}|{provider.npi}^{provider.lname}^{provider.fname}||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||{appointment.status}\rPID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}\rPV1|1|O\rAIG|1||{provider.npi}^{provider.lname}^{provider.fname}\rAIL|1||{facility.name}";

    sqlInsert(
        "INSERT INTO hl7_message_templates (template_name, message_type, template_body, description, is_default) VALUES (?, ?, ?, ?, 1)",
        [
            'Default SIU^S12 (eCW-compatible)',
            'SIU^S12',
            $siu_template,
            'Default template for SIU appointment scheduling push (S12/S13/S15)'
        ]
    );
    echo "  ADDED:   Default SIU^S12 template seeded.\n";
} else {
    echo "  SKIP:    Default SIU^S12 template already exists (id={$existing_siu['id']}).\n";
}

// Seed default DFT^P03 template
$existing_dft = sqlQuery("SELECT id FROM hl7_message_templates WHERE message_type = 'DFT^P03' AND is_default = 1");
if (empty($existing_dft['id'])) {
    $dft_template = "MSH|^~\\&|{pp.send_app_id}|{pp.send_fac_id}|{pp.recv_app_id}|{pp.recv_fac_id}|{sys.timestamp}||DFT^P03|{sys.msgid}|{pp.DorP}|2.3\rEVN|P03|{sys.timestamp}\rPID|1|{patient.pid}|{patient.pid}||{patient.lname}^{patient.fname}^{patient.mname}||{patient.dob}|{patient.sex}|||{patient.street}^^{patient.city}^{patient.state}^{patient.zip}||{patient.phone_home}|{patient.phone_biz}|||||{patient.ss}\rPV1|1|O|||||{provider.npi}^{provider.lname}^{provider.fname}|||||||||||{encounter.id}\r{charge.ft1_segments}";

    sqlInsert(
        "INSERT INTO hl7_message_templates (template_name, message_type, template_body, description, is_default) VALUES (?, ?, ?, ?, 1)",
        [
            'Default DFT^P03 (eCW-compatible)',
            'DFT^P03',
            $dft_template,
            'Default template for DFT^P03 billing charge push with FT1 segments'
        ]
    );
    echo "  ADDED:   Default DFT^P03 template seeded.\n";
} else {
    echo "  SKIP:    Default DFT^P03 template already exists (id={$existing_dft['id']}).\n";
}

echo "\n=== All Migrations Complete ===\n";
