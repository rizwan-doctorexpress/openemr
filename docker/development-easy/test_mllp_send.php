<?php
// Test script: Build ORM^O01 and send via MLLP to OIE channel on port 6670

$d = chr(13); // HL7 segment separator
$msgid = str_pad('100001', 10, '0', STR_PAD_LEFT);
$now = date('YmdHis');

$hl7  = 'MSH|^~\&|OpenEMR|DoctorsExpress|OIE|DataInnovations|' . $now . '||ORM^O01|' . $msgid . '|P|2.3' . $d;
$hl7 .= 'PID|||1||Khan^Abraham||19021106|M||||||||||' . $d;
$hl7 .= 'PV1||O|||||1234567890^Administrator^Admin|||||||||||1||||||||||||||||||||||||||' . $now . $d;
$hl7 .= 'IN1|1||SELF PAY|Self Pay||||||||||||||||||||||||||||||||||||' . $d;
$hl7 .= 'GT1|1||Khan^Abraham||||||||||||||||||||||' . $d;
$hl7 .= 'ORC|NW|' . $msgid . '|||||||' . $now . '|||1234567890^Administrator^Admin' . $d;
$hl7 .= 'OBR||' . $msgid . '||80053^Comprehensive Metabolic Panel^L|||' . $now . '||||||||1234567890^Administrator^Admin||||||||||R' . $d;
$hl7 .= 'DG1|1||E11.9^Type 2 diabetes mellitus without complications^I10||' . $now . $d;

echo "=== HL7 ORM^O01 Message ===\n";
echo str_replace($d, "\n", $hl7) . "\n";

// MLLP framing
$host = 'host.docker.internal';
$port = 6670;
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
    echo "\nSUCCESS: Order accepted by OIE channel!\n";
} elseif (strpos($ack_clean, 'AE') !== false) {
    echo "\nERROR: Application error\n";
} else {
    echo "\nACK received\n";
}
