<?php
// Test script: Build MDM^T02 and send via MLLP to OIE MDM channel
// Usage: php test_mllp_mdm_send.php [host] [port]
//
// This sends a sample MDM^T02 message with a Base64-encoded PDF document
// to test the OIE MDM channel independently of the OpenEMR UI.

$host = $argv[1] ?? 'host.docker.internal';
$port = (int)($argv[2] ?? 6671);

$d = chr(13); // HL7 segment separator
$msgid = 'MDM' . str_pad('100001', 8, '0', STR_PAD_LEFT);
$now = date('YmdHis');

// Sample PDF content for testing (minimal valid-looking content)
$sample_content = "This is a sample lab report document for testing MDM^T02 push.\n"
    . "Patient: Abraham Khan\n"
    . "Date: " . date('Y-m-d') . "\n"
    . "Result: Normal findings.\n";
$b64_content = base64_encode($sample_content);

// Build MDM^T02 message
$hl7  = 'MSH|^~\&|OpenEMR|DoctorsExpress|OIE|eCW|' . $now . '||MDM^T02|' . $msgid . '|P|2.3' . $d;
$hl7 .= 'EVN|T02|' . $now . $d;
$hl7 .= 'PID|1|1|1||Khan^Abraham||19021106|M|||123 Main St^^Springfield^IL^62704|||||||' . $d;
$hl7 .= 'PV1|1|O|||||1234567890^Administrator^Admin' . $d;
$hl7 .= 'TXA|1|Lab Report|AP|' . $now . '|1234567890^Administrator^Admin||||||DOC-TEST-UUID-001|||||AU' . $d;
$hl7 .= 'OBX|1|ED|DOC001^Document Content||Application^PDF^Base64^' . $b64_content . $d;

echo "=== HL7 MDM^T02 Message ===\n";
echo str_replace($d, "\n", $hl7) . "\n";
echo "Message size: " . strlen($hl7) . " bytes\n";
echo "Document content (Base64): " . strlen($b64_content) . " bytes\n\n";

// MLLP framing: VT (0x0B) + message + FS (0x1C) + CR (0x0D)
$mllp_message = chr(0x0b) . $hl7 . chr(0x1c) . chr(0x0d);

echo "Connecting to $host:$port via MLLP...\n";
$socket = @stream_socket_client("tcp://$host:$port", $errno, $errstr, 30);
if (!$socket) {
    echo "FAILED: $errstr ($errno)\n";
    exit(1);
}
echo "Connected!\n";

stream_set_timeout($socket, 30);
$written = fwrite($socket, $mllp_message);
echo "Sent $written bytes\n";

// Read ACK
$ack = '';
while (!feof($socket)) {
    $chunk = fread($socket, 8192);
    if ($chunk === false) break;
    $ack .= $chunk;
    if (strpos($ack, chr(0x1c) . chr(0x0d)) !== false) break;
}
fclose($socket);

$ack_clean = trim($ack, chr(0x0b) . chr(0x1c) . chr(0x0d));
echo "\n=== ACK Response ===\n";
echo str_replace(chr(13), "\n", $ack_clean) . "\n";

if (strpos($ack_clean, 'AA') !== false) {
    echo "\nSUCCESS: MDM^T02 accepted by OIE channel!\n";
} elseif (strpos($ack_clean, 'AE') !== false) {
    echo "\nERROR: Application error\n";
} elseif (strpos($ack_clean, 'AR') !== false) {
    echo "\nREJECTED: Application reject\n";
} else {
    echo "\nACK received\n";
}
