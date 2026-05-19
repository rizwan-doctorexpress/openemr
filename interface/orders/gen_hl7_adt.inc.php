<?php

/**
 * Functions to support HL7 ADT (Admit/Discharge/Transfer) message generation.
 *
 * Generates ADT^A04 (Register), ADT^A08 (Update), and ADT^A11 (Cancel) messages
 * when patients are created, updated, or deactivated in OpenEMR, enabling automatic
 * patient demographic push to external systems (e.g., eCW via Mirth) via MLLP.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
if (empty($webserver_root)) {
    $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__, 2);
}

// Reuse HL7 helper functions (hl7Text, hl7Date, hl7Time, hl7Sex, hl7Phone, hl7Zip, hl7SSN)
require_once(__DIR__ . "/gen_hl7_order.inc.php");

// Template engine for configurable message generation
require_once(__DIR__ . "/../../library/hl7_template_engine.inc.php");

/**
 * Generate an HL7 ADT message for a patient event.
 *
 * @param  int    $pid         Patient ID from the patient_data table.
 * @param  int    $ppid        Procedure provider ID (ADT endpoint configuration).
 * @param  string $event_type  The ADT event code: 'A04' (Register), 'A08' (Update), or 'A11' (Cancel).
 * @param  string &$out        Container for the generated HL7 text.
 * @return string              Error text, or empty string if no errors.
 */
function gen_hl7_adt($pid, $ppid, $event_type, &$out)
{
    $d0 = "\r";       // segment terminator
    $d1 = '|';        // field separator
    $d2 = '^';        // component separator

    $today = time();
    $out = '';

    // Load patient data
    $pdrow = sqlQuery(
        "SELECT pid, pubpid, fname, lname, mname, DOB, ss, " .
        "phone_home, phone_biz, sex, street, city, state, postal_code " .
        "FROM patient_data WHERE pid = ?",
        array($pid)
    );
    if (empty($pdrow)) {
        return xl('Patient not found') . ": $pid";
    }

    // Load procedure provider (endpoint) configuration
    $pprow = sqlQuery(
        "SELECT * FROM procedure_providers WHERE ppid = ?",
        array($ppid)
    );
    if (empty($pprow)) {
        return xl('Procedure provider not found') . ": $ppid";
    }

    // ---- Template-based generation ----
    $template_body = load_hl7_template('ADT^' . $event_type, $GLOBALS['adt_push_template_id'] ?? null);
    if ($template_body !== false) {
        $placeholders = build_adt_placeholders($pdrow, $pprow, $event_type, $today);
        $out = resolve_hl7_template($template_body, $placeholders);
        return '';
    }

    // ---- Hardcoded fallback (no template found) ----
    $msgid = 'ADT' . str_pad((string)$pid, 8, "0", STR_PAD_LEFT) . date('His', $today);

    // ---- MSH - Message Header ----
    $out .= "MSH" .
        $d1 . "$d2~\\&" .                         // MSH-2: Encoding Characters
        $d1 . $pprow['send_app_id'] .              // MSH-3: Sending Application
        $d1 . $pprow['send_fac_id'] .              // MSH-4: Sending Facility
        $d1 . $pprow['recv_app_id'] .              // MSH-5: Receiving Application
        $d1 . $pprow['recv_fac_id'] .              // MSH-6: Receiving Facility
        $d1 . date('YmdHis', $today) .             // MSH-7: Date/Time of Message
        $d1 . ($pprow['api_key_value'] ?? '') .    // MSH-8: Security (API Key)
        $d1 . 'ADT' . $d2 . $event_type .         // MSH-9: Message Type (ADT^A04/A08/A11)
        $d1 . $msgid .                             // MSH-10: Message Control ID
        $d1 . $pprow['DorP'] .                     // MSH-11: Processing ID
        $d1 . '2.3' .                              // MSH-12: Version ID
        $d0;

    // ---- EVN - Event Type ----
    $out .= "EVN" .
        $d1 . $event_type .                        // EVN-1: Event Type Code
        $d1 . date('YmdHis', $today) .             // EVN-2: Recorded Date/Time
        $d0;

    // ---- PID - Patient Identification ----
    $out .= "PID" .
        $d1 . "1" .                                // PID-1: Set ID
        $d1 . ($pdrow['pubpid'] ?: $pdrow['pid']) .   // PID-2: Patient ID (External)
        $d1 . $pdrow['pid'] .                      // PID-3: Patient ID (Internal)
        $d1 .                                      // PID-4: Alternate Patient ID
        $d1 . hl7Text($pdrow['lname']) .
            $d2 . hl7Text($pdrow['fname']);         // PID-5: Patient Name
    if (!empty($pdrow['mname'])) {
        $out .= $d2 . hl7Text($pdrow['mname']);
    }
    $out .=
        $d1 .                                      // PID-6: Mother's Maiden Name
        $d1 . hl7Date($pdrow['DOB']) .             // PID-7: Date of Birth
        $d1 . hl7Sex($pdrow['sex']) .              // PID-8: Sex
        $d1 .                                      // PID-9: Patient Alias
        $d1 .                                      // PID-10: Race
        $d1 . hl7Text($pdrow['street']) .
            $d2 .
            $d2 . hl7Text($pdrow['city']) .
            $d2 . hl7Text($pdrow['state']) .
            $d2 . hl7Zip($pdrow['postal_code']) .  // PID-11: Patient Address
        $d1 .                                      // PID-12: County Code
        $d1 . hl7Phone($pdrow['phone_home']) .     // PID-13: Phone Home
        $d1 . hl7Phone($pdrow['phone_biz']) .      // PID-14: Phone Business
        $d1 .                                      // PID-15: Primary Language
        $d1 .                                      // PID-16: Marital Status
        $d1 .                                      // PID-17: Religion
        $d1 .                                      // PID-18: Patient Account Number
        $d1 . hl7SSN($pdrow['ss']) .               // PID-19: SSN
        $d0;

    // ---- PV1 - Patient Visit (minimal) ----
    $out .= "PV1" .
        $d1 . "1" .                                // PV1-1: Set ID
        $d1 . "O" .                                // PV1-2: Patient Class (O=Outpatient)
        $d0;

    return '';
}
