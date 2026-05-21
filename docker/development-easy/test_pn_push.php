<?php

/**
 * Test script for Progress Notes ORU^R01 Push
 *
 * Run inside the OpenEMR container:
 *   docker exec development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/docker/development-easy/test_pn_push.php
 */

// Bootstrap OpenEMR
$_GET['site'] = 'default';
$ignoreAuth = true;
require_once("/var/www/localhost/htdocs/openemr/interface/globals.php");

echo "=== Progress Notes ORU^R01 Push Test ===\n\n";

// Step 1: Find a test patient with clinical notes
echo "[1] Looking for a patient with clinical notes...\n";
$testNote = sqlQuery(
    "SELECT cn.*, pd.fname, pd.lname, pd.pid " .
    "FROM form_clinical_notes cn " .
    "JOIN patient_data pd ON pd.pid = cn.pid " .
    "WHERE cn.activity = 1 AND cn.description IS NOT NULL AND cn.description != '' " .
    "ORDER BY cn.id DESC LIMIT 1"
);

if (empty($testNote)) {
    echo "    No clinical notes found. Creating test data...\n";

    // Find any patient
    $patient = sqlQuery("SELECT pid, fname, lname FROM patient_data LIMIT 1");
    if (empty($patient)) {
        echo "    ERROR: No patients in database. Cannot test.\n";
        exit(1);
    }
    echo "    Using patient: {$patient['fname']} {$patient['lname']} (PID: {$patient['pid']})\n";

    // Find or create an encounter
    $enc = sqlQuery(
        "SELECT encounter FROM form_encounter WHERE pid = ? ORDER BY id DESC LIMIT 1",
        array($patient['pid'])
    );
    if (empty($enc)) {
        echo "    ERROR: No encounters for this patient. Cannot test.\n";
        exit(1);
    }
    $encounter = $enc['encounter'];
    echo "    Using encounter: $encounter\n";

    // Create a test clinical note
    $noteId = sqlInsert(
        "INSERT INTO form_clinical_notes (form_id, pid, encounter, user, date, " .
        "clinical_notes_type, clinical_notes_category, description, code, codetext, activity) " .
        "VALUES (0, ?, ?, 'admin', NOW(), 'progress_note', 'Progress Note', " .
        "'Patient presents with mild headache, no fever. Vitals stable. Assessment: Tension headache. Plan: OTC analgesics, follow up in 2 weeks if symptoms persist.', " .
        "'11506-3', 'Progress Note', 1)",
        array($patient['pid'], $encounter)
    );
    echo "    Created test clinical note ID: $noteId\n";

    $testPid = $patient['pid'];
    $testEncounter = $encounter;
} else {
    $testPid = $testNote['pid'];
    $testEncounter = $testNote['encounter'];
    echo "    Found clinical note for: {$testNote['fname']} {$testNote['lname']} (PID: $testPid, Enc: $testEncounter)\n";
    echo "    Note preview: " . substr($testNote['description'], 0, 100) . "...\n";
}

// Step 2: Load all active notes for this encounter
echo "\n[2] Loading clinical notes for encounter $testEncounter...\n";
$notes = array();
$res = sqlStatement(
    "SELECT * FROM form_clinical_notes WHERE pid = ? AND encounter = ? AND activity = 1 ORDER BY date ASC",
    array($testPid, $testEncounter)
);
while ($row = sqlFetchArray($res)) {
    $notes[] = $row;
}
echo "    Found " . count($notes) . " active clinical note(s)\n";

// Step 3: Test HL7 generation (without a real procedure provider)
echo "\n[3] Testing HL7 ORU^R01 generation...\n";

// Create a fake procedure provider for testing
$existingPp = sqlQuery("SELECT ppid FROM procedure_providers LIMIT 1");
if (empty($existingPp)) {
    echo "    No procedure providers found. Creating test provider...\n";
    $ppid = sqlInsert(
        "INSERT INTO procedure_providers (name, send_app_id, send_fac_id, recv_app_id, recv_fac_id, " .
        "DorP, protocol, remote_host) VALUES " .
        "('Test PN Push Endpoint', 'OPENEMR', 'DE_FAC', 'ECW', 'IFDECD', 'P', 'MLLP', 'host.docker.internal:6675')"
    );
    echo "    Created test procedure provider (ppid: $ppid)\n";
} else {
    $ppid = $existingPp['ppid'];
    echo "    Using existing procedure provider (ppid: $ppid)\n";
}

// Load the generator
global $webserver_root;
$webserver_root = "/var/www/localhost/htdocs/openemr";
require_once("$webserver_root/interface/orders/gen_hl7_oru_pn.inc.php");

$hl7_out = '';
$err = gen_hl7_oru_pn($testPid, $testEncounter, $ppid, $hl7_out, $notes);

if (!empty($err)) {
    echo "    ERROR: $err\n";
    exit(1);
}

echo "    SUCCESS: HL7 message generated (" . strlen($hl7_out) . " bytes)\n\n";

// Step 4: Parse and display the HL7 message (without the base64 data)
echo "[4] Generated HL7 message segments:\n";
echo "    " . str_repeat('-', 60) . "\n";

$segments = explode("\r", $hl7_out);
foreach ($segments as $seg) {
    $seg = trim($seg);
    if (empty($seg)) continue;

    $segType = substr($seg, 0, 3);
    if ($segType === 'OBX') {
        // Truncate OBX data for display
        $fields = explode('|', $seg);
        if (isset($fields[5]) && strlen($fields[5]) > 100) {
            $fields[5] = substr($fields[5], 0, 80) . '...[BASE64 DATA TRUNCATED, ' . strlen($fields[5]) . ' chars total]';
        }
        echo "    " . implode('|', $fields) . "\n";
    } else {
        echo "    $seg\n";
    }
}
echo "    " . str_repeat('-', 60) . "\n";

// Step 5: Validate HL7 structure
echo "\n[5] Validating HL7 structure...\n";
$segTypes = array_map(function($s) { return substr(trim($s), 0, 3); }, array_filter($segments));
$expected = ['MSH', 'PID', 'PV1', 'ORC', 'OBR', 'OBX'];
$missing = array_diff($expected, $segTypes);
if (empty($missing)) {
    echo "    All required segments present: " . implode(', ', $expected) . "\n";
} else {
    echo "    WARNING: Missing segments: " . implode(', ', $missing) . "\n";
}

// Check MSH-9 = ORU^R01
$mshFields = explode('|', $segments[0]);
$msgType = $mshFields[8] ?? '';
echo "    MSH-9 (Message Type): $msgType " . ($msgType === 'ORU^R01' ? '[OK]' : '[WRONG]') . "\n";

// Check MSH-12 = 2.3
$version = $mshFields[11] ?? '';
echo "    MSH-12 (HL7 Version): $version " . ($version === '2.3' ? '[OK]' : '[CHECK]') . "\n";

// Check OBX-2 = ED
foreach ($segments as $seg) {
    if (strpos($seg, 'OBX') === 0) {
        $obxFields = explode('|', $seg);
        $obxType = $obxFields[2] ?? '';
        echo "    OBX-2 (Value Type): $obxType " . ($obxType === 'ED' ? '[OK]' : '[CHECK]') . "\n";

        // Check OBX.5 has Base64 encoding marker
        $obx5 = $obxFields[5] ?? '';
        $hasBase64 = (strpos($obx5, 'Base64') !== false);
        echo "    OBX-5 (Base64 PDF): " . ($hasBase64 ? 'Present [OK]' : 'Missing [WRONG]') . "\n";

        // Validate Base64 data is valid
        $obx5Parts = explode('^', $obx5);
        if (count($obx5Parts) >= 5) {
            $b64data = $obx5Parts[4];
            $decoded = base64_decode($b64data, true);
            if ($decoded !== false) {
                echo "    Base64 decodes to " . strlen($decoded) . " bytes";
                // Check PDF magic bytes
                if (substr($decoded, 0, 4) === '%PDF') {
                    echo " (valid PDF) [OK]\n";
                } else {
                    echo " (not a PDF header?) [CHECK]\n";
                }
            } else {
                echo "    Base64 decode FAILED [ERROR]\n";
            }
        }
        break;
    }
}

echo "\n=== Test Complete ===\n";
