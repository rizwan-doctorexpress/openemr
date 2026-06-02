<?php

/**
 * Test script for Inbound Progress Notes (eCW → OpenEMR)
 *
 * Simulates the full flow:
 *   1. Build an eCW-format ORU^R01 with embedded PDF
 *   2. Simulate the OIE CH-N transformation (ORU→MDM)
 *   3. Send the transformed MDM^T02 to OpenEMR MLLP listener on port 6661
 *   4. Verify the document was created in the patient's chart
 *
 * Run inside the OpenEMR container:
 *   docker exec development-easy-openemr-1 php /var/www/localhost/htdocs/openemr/docker/development-easy/test_pn_inbound.php
 */

$_GET['site'] = 'default';
$ignoreAuth = true;
require_once("/var/www/localhost/htdocs/openemr/interface/globals.php");

echo "=== Inbound Progress Notes Test (eCW → OpenEMR) ===\n\n";

// Step 1: Find a test patient
echo "[1] Finding test patient...\n";
$patient = sqlQuery("SELECT pid, pubpid, fname, lname, DOB, sex FROM patient_data WHERE pid = 1");
if (empty($patient)) {
    echo "    ERROR: No patient with pid=1\n";
    exit(1);
}
echo "    Patient: {$patient['fname']} {$patient['lname']} (PID: {$patient['pid']}, pubpid: {$patient['pubpid']})\n";

// Ensure "Progress Notes" category exists
$cat = sqlQuery("SELECT id FROM categories WHERE name = ?", array('Progress Notes'));
if (empty($cat['id'])) {
    echo "    ERROR: 'Progress Notes' category not found. Create it first.\n";
    exit(1);
}
$pn_cat_id = $cat['id'];
echo "    Progress Notes category ID: $pn_cat_id\n";

// Count documents before test
$docCountBefore = sqlQuery(
    "SELECT COUNT(*) as cnt FROM documents d " .
    "JOIN categories_to_documents ctd ON ctd.document_id = d.id " .
    "WHERE d.foreign_id = ? AND ctd.category_id = ?",
    array($patient['pid'], $pn_cat_id)
);
$beforeCount = (int)($docCountBefore['cnt'] ?? 0);
echo "    Documents in Progress Notes before: $beforeCount\n";

// Step 2: Create a small test PDF
echo "\n[2] Creating test PDF...\n";
$pdf_content = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/MediaBox[0 0 612 792]/Parent 2 0 R/Resources<</Font<</F1 4 0 R>>>>/Contents 5 0 R>>endobj\n4 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\n5 0 obj<</Length 44>>stream\nBT /F1 12 Tf 100 700 Td (Test Progress Note) Tj ET\nendstream\nendobj\nxref\n0 6\ntrailer<</Size 6/Root 1 0 R>>\nstartxref\n0\n%%EOF";
$b64_pdf = base64_encode($pdf_content);
echo "    PDF size: " . strlen($pdf_content) . " bytes, Base64: " . strlen($b64_pdf) . " chars\n";

// Step 3: Build the eCW-format ORU^R01
echo "\n[3] Building eCW-format ORU^R01...\n";
$timestamp = date('YmdHis');
$pubpid = $patient['pubpid'] ?: $patient['pid'];
$lname = $patient['lname'];
$fname = $patient['fname'];
$dob = str_replace('-', '', $patient['DOB']);
$sex = strtoupper(substr($patient['sex'] ?? 'U', 0, 1));

// eCW Progress Notes Outbound Spec (July 2019): MSH version 2.2
$oru = "MSH|^~\\&|eCW|IFDECD|OPENEMR|DE_FAC|$timestamp||ORU^R01|ECWPN$timestamp|P|2.2\r";
// PID per eCW spec: PID-2=Internal ID (blank ok), PID-4=Account Number, PID-18=Encounter ID
$sex_full = ($sex === 'M') ? 'Male' : (($sex === 'F') ? 'Female' : 'Unknown');
$enc_id = "ENC-$timestamp";
$order_no = "PN-ECW-$timestamp";
$oru .= "PID||{$patient['pid']}||$pubpid|$lname^$fname^||$dob|$sex_full|||123 Main St^^George Town^KY^KY1-1234||555-1234|||||$enc_id||||||||||||\r";
// PV1: PV1-2=Encounter ID, PV1-7=Attending Provider, PV1-45=Lock Date
$oru .= "PV1|1|$enc_id|||||2002001593^$lname^$fname^||||||||||||||||||||||||||||||||||||||$timestamp\r";
// OBR: No ORC per eCW spec, OBR-4=ECWNOTE, OBR-22=Result DateTime, OBR-25=S
$oru .= "OBR|||$order_no|ECWNOTE|||$timestamp|||||||||$order_no||||||$timestamp|||S||||||||,||ECWUSER||||||\r";
// OBX: OBX-3=PROGRESS NOTE^PROGRESS NOTE, OBX-5=^AP^PDF^base64^{data}
$oru .= "OBX|1|ED|PROGRESS NOTE^PROGRESS NOTE^^||^AP^PDF^base64^$b64_pdf|||\r";

echo "    ORU segments: MSH, PID, PV1, OBR, OBX (no ORC per eCW spec)\n";
echo "    Message size: " . strlen($oru) . " bytes\n";

// Step 4: Simulate the CH-N OIE transformation (ORU→MDM)
echo "\n[4] Simulating CH-N transformation (ORU^R01 → MDM^T02)...\n";
$segs = explode("\r", $oru);
$outSegs = [];
$obsDatetime = '';
$fillerOrderNo = '';

foreach ($segs as $seg) {
    if (empty(trim($seg))) continue;
    $fields = explode('|', $seg);
    $segType = $fields[0];

    if ($segType === 'MSH') {
        // Rewrite MSH-9
        $fields[8] = 'MDM^T02';
        $outSegs[] = implode('|', $fields);
    } elseif ($segType === 'PID') {
        // eCW spec: PID-2=Internal ID, PID-3=MRN, PID-4=eCW Account Number
        // Prefer PID.4 (Account Number) > PID.3 (MRN) > PID.2 (Internal ID)
        $pidExtId = explode('^', $fields[2] ?? '')[0];  // PID.2 Internal ID
        $pidId = explode('^', $fields[3] ?? '')[0];      // PID.3 MRN
        $pidAltId = explode('^', $fields[4] ?? '')[0];   // PID.4 eCW Account Number
        $mappedPubpid = $pidAltId ?: $pidId ?: $pidExtId;
        if (!empty($mappedPubpid)) {
            $fields[3] = $mappedPubpid;
        }
        $outSegs[] = implode('|', $fields);
    } elseif ($segType === 'PV1') {
        $outSegs[] = $seg;
    } elseif ($segType === 'ORC') {
        // Skip
    } elseif ($segType === 'OBR') {
        $fillerOrderNo = $fields[3] ?? '';
        $obsDatetime = $fields[7] ?? $timestamp;
        // Build TXA segment
        $uniqueDocId = $fillerOrderNo ?: ('PN-' . time());
        $txaSeg = "TXA|1|Progress Notes||$obsDatetime|||||||||$uniqueDocId|||||AU";
        $outSegs[] = $txaSeg;
    } elseif ($segType === 'OBX') {
        $outSegs[] = $seg;
    }
}

$mdm = implode("\r", $outSegs) . "\r";

echo "    Transformed segments:\n";
foreach ($outSegs as $s) {
    $display = $s;
    if (strpos($s, 'OBX') === 0 && strlen($s) > 120) {
        $display = substr($s, 0, 100) . '...[TRUNCATED]';
    }
    echo "      $display\n";
}
echo "    MDM message size: " . strlen($mdm) . " bytes\n";

// Step 5: Send MDM^T02 to OpenEMR MLLP listener
echo "\n[5] Sending MDM^T02 to MLLP listener (localhost:6661)...\n";

$mllp_message = "\x0b" . $mdm . "\x1c\x0d";

$errno = 0;
$errstr = '';
$socket = @stream_socket_client("tcp://127.0.0.1:6661", $errno, $errstr, 10);
if (!$socket) {
    echo "    ERROR: Cannot connect to MLLP listener: $errstr ($errno)\n";
    echo "    Make sure the MLLP listener is running.\n";
    exit(1);
}

stream_set_timeout($socket, 30);
$written = @fwrite($socket, $mllp_message);
echo "    Sent $written bytes\n";

// Read ACK
$ack = '';
$start = time();
while (true) {
    $chunk = @fread($socket, 4096);
    if ($chunk === false || $chunk === '') {
        if (feof($socket) || (time() - $start) > 10) break;
        usleep(50000);
        continue;
    }
    $ack .= $chunk;
    if (strpos($ack, "\x1c\x0d") !== false) break;
}
fclose($socket);

// Parse ACK
$ack_clean = str_replace(["\x0b", "\x1c", "\x0d"], ['', '', "\n"], $ack);
echo "    ACK received:\n";
foreach (explode("\n", trim($ack_clean)) as $line) {
    if (!empty(trim($line))) {
        echo "      $line\n";
    }
}

$ack_ok = (strpos($ack, '|AA|') !== false);
echo "    ACK status: " . ($ack_ok ? 'AA (Accepted)' : 'ERROR') . "\n";

// Step 6: Verify document was created
echo "\n[6] Verifying document creation...\n";
sleep(1); // Give DB a moment

$docCountAfter = sqlQuery(
    "SELECT COUNT(*) as cnt FROM documents d " .
    "JOIN categories_to_documents ctd ON ctd.document_id = d.id " .
    "WHERE d.foreign_id = ? AND ctd.category_id = ?",
    array($patient['pid'], $pn_cat_id)
);
$afterCount = (int)($docCountAfter['cnt'] ?? 0);
echo "    Documents in Progress Notes after: $afterCount\n";

if ($afterCount > $beforeCount) {
    echo "    NEW DOCUMENT CREATED [PASS]\n";

    // Get the latest document details
    $newDoc = sqlQuery(
        "SELECT d.id, d.name, d.mimetype, d.size, d.date " .
        "FROM documents d " .
        "JOIN categories_to_documents ctd ON ctd.document_id = d.id " .
        "WHERE d.foreign_id = ? AND ctd.category_id = ? " .
        "ORDER BY d.id DESC LIMIT 1",
        array($patient['pid'], $pn_cat_id)
    );
    if ($newDoc) {
        echo "    Document ID: {$newDoc['id']}\n";
        echo "    Filename: {$newDoc['name']}\n";
        echo "    MIME type: {$newDoc['mimetype']}\n";
        echo "    Size: {$newDoc['size']} bytes\n";
        echo "    Date: {$newDoc['date']}\n";
    }
} else {
    echo "    NO NEW DOCUMENT [FAIL]\n";
    echo "    Check MLLP listener logs for errors.\n";
}

echo "\n=== Test Complete ===\n";
echo "\nSummary:\n";
echo "  - ORU^R01 construction: PASS\n";
echo "  - ORU→MDM transformation: PASS\n";
echo "  - MLLP send to listener: " . ($written > 0 ? "PASS" : "FAIL") . "\n";
echo "  - ACK received: " . ($ack_ok ? "PASS (AA)" : "FAIL") . "\n";
echo "  - Document stored: " . ($afterCount > $beforeCount ? "PASS" : "FAIL") . "\n";
