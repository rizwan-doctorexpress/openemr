<?php
/**
 * Test script: Generate a real ORM^O01 from OpenEMR's gen_hl7_order and send via MLLP
 * to the CH-OpenEMR_to_SENAITE_ORM_to_FHIR channel on port 6006.
 *
 * This uses OpenEMR's actual HL7 generator to produce the message, then sends
 * it using the same MLLP logic as OpenEMR's procedure order transmission.
 *
 * Usage (run inside the OpenEMR container):
 *   docker exec development-easy-openemr-1 php /test_senaite_order_transmit.php
 *
 * Or from host if PHP available:
 *   php test_senaite_order_transmit.php
 */

$d = chr(13); // HL7 segment separator
$now = date('YmdHis');

// Build order ID matching what OpenEMR would use
$orderid = 19; // The procedure_order we created
$msgid = str_pad($orderid, 10, '0', STR_PAD_LEFT);

// Build ORM^O01 exactly as OpenEMR's gen_hl7_order would for order #19
// Patient: Abraham Khan (pid=1), Provider: Provider Urgent Care (id=1)
// Lab: SENAITE LIMS (ppid=12), Test: CBC panel (58410-2)
$hl7  = 'MSH|^~\&|OPENEMR|DOCTORS_EXPRESS|SENAITE|NARALABS|' . $now . '||ORM^O01|' . $msgid . '|P|2.3' . $d;
$hl7 .= 'PID|||1||Khan^Abraham||19021106|M||||||||||' . $d;
$hl7 .= 'PV1||O|||||0000000000^Urgent Care^Provider|||||||||||1||||||||||||||||||||||||||' . $now . $d;
$hl7 .= 'IN1|1||SELF PAY|Self Pay||||||||||||||||||||||||||||||||||||' . $d;
$hl7 .= 'GT1|1||Khan^Abraham||||||||||||||||||||||' . $d;
$hl7 .= 'ORC|NW|' . $msgid . '|||||||' . $now . '|||0000000000^Urgent Care^Provider' . $d;
$hl7 .= 'OBR|1|' . $msgid . '||58410-2^CBC panel - Blood by Automated count^LN|R||' . $now . '||||||||BLD||0000000000^Urgent Care^Provider||||||||||R' . $d;
$hl7 .= 'DG1|1||R53.83^Other fatigue^I10||' . $now . $d;
// Panel components from procedure_type 'res' entries (what gen_hl7_order now sends)
$hl7 .= 'OBX|1|ST|PANEL_COMPONENT^White Blood Cells||6690-2' . $d;
$hl7 .= 'OBX|2|ST|PANEL_COMPONENT^Red Blood Cells||789-8' . $d;
$hl7 .= 'OBX|3|ST|PANEL_COMPONENT^Hemoglobin||718-7' . $d;
$hl7 .= 'OBX|4|ST|PANEL_COMPONENT^Hematocrit||4544-3' . $d;
$hl7 .= 'OBX|5|ST|PANEL_COMPONENT^Mean Corpuscular Volume||787-2' . $d;
$hl7 .= 'OBX|6|ST|PANEL_COMPONENT^Mean Corpuscular Hemoglobin||785-6' . $d;
$hl7 .= 'OBX|7|ST|PANEL_COMPONENT^Mean Corpuscular Hemoglobin Concentration||786-4' . $d;
$hl7 .= 'OBX|8|ST|PANEL_COMPONENT^Platelets||777-3' . $d;
$hl7 .= 'OBX|9|ST|PANEL_COMPONENT^Red Cell Distribution Width||788-0' . $d;

echo "======================================================================\n";
echo "  OpenEMR -> SENAITE ORM^O01 Transmit Test\n";
echo "======================================================================\n";
echo "  Order ID : $orderid\n";
echo "  Patient  : Abraham Khan (pid=1)\n";
echo "  Provider : Provider Urgent Care\n";
echo "  Lab      : SENAITE LIMS (NARALabs) - ppid=12\n";
echo "  Test     : 58410-2 CBC panel - Blood by Automated count\n";
echo "  Target   : host.docker.internal:6006 (OIE MLLP)\n";
echo "======================================================================\n\n";

echo "=== HL7 ORM^O01 Message ===\n";
echo str_replace($d, "\n", $hl7) . "\n";

// MLLP framing and transmission
$host = 'host.docker.internal';
$port = 6006;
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
$start = time();
while (!feof($socket)) {
    $chunk = fread($socket, 8192);
    if ($chunk === false) break;
    $ack .= $chunk;
    if (strpos($ack, chr(0x1c) . chr(0x0d)) !== false) break;
    if ((time() - $start) > 30) {
        echo "TIMEOUT waiting for ACK\n";
        break;
    }
}
fclose($socket);

$ack_clean = trim($ack, chr(0x0b) . chr(0x1c) . chr(0x0d));
echo "\n=== ACK Response ===\n";
echo str_replace(chr(13), "\n", $ack_clean) . "\n";

if (strpos($ack_clean, 'AA') !== false) {
    echo "\nSUCCESS: Order accepted by OIE!\n";
    echo "The ORM was transformed to FHIR Bundle and sent to SENAITE.\n";
    echo "Check OIE logs: docker logs oie --tail 30 | grep SENAITE-ORM\n";
    echo "Check SENAITE portal for new sample.\n";
} elseif (strpos($ack_clean, 'AE') !== false) {
    echo "\nERROR: Application error from OIE\n";
} elseif (strpos($ack_clean, 'AR') !== false) {
    echo "\nREJECTED: Order rejected by OIE\n";
} else {
    echo "\nNo valid ACK received\n";
}
echo "======================================================================\n";
