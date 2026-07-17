<?php

/**
 * Functions to support HL7 DFT^P03 (Post Detail Financial Transaction) message generation.
 *
 * Generates DFT^P03 messages when billing charges are created in OpenEMR via the
 * Fee Sheet, enabling automatic charge push to external billing systems (e.g., eCW
 * via Mirth/OIE) via MLLP.
 *
 * Message structure: MSH, EVN, PID, PV1, FT1 (one per charge line)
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

use OpenEMR\Common\Crypto\CryptoGen;

/**
 * Generate an HL7 DFT^P03 message for billing charges on an encounter.
 *
 * @param  int    $pid          Patient ID from the patient_data table.
 * @param  int    $encounter_id Encounter ID from form_encounter.
 * @param  int    $ppid         Procedure provider ID (DFT endpoint configuration).
 * @param  string &$out         Container for the generated HL7 text.
 * @return string               Error text, or empty string if no errors.
 */
function gen_hl7_dft($pid, $encounter_id, $ppid, &$out)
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

    // Load encounter data
    $encrow = sqlQuery(
        "SELECT encounter, date, provider_id, facility_id " .
        "FROM form_encounter WHERE pid = ? AND encounter = ?",
        array($pid, $encounter_id)
    );
    if (empty($encrow)) {
        return xl('Encounter not found') . ": $encounter_id";
    }

    // Load rendering provider (from encounter)
    $provider_id = $encrow['provider_id'] ?? 0;
    $urow = array('npi' => '', 'lname' => '', 'fname' => '');
    if (!empty($provider_id)) {
        $urow_result = sqlQuery(
            "SELECT npi, lname, fname FROM users WHERE id = ?",
            array($provider_id)
        );
        if (!empty($urow_result)) {
            $urow = $urow_result;
        }
    }

    // Load billing charges for this encounter (active only)
    $billing_rows = sqlStatement(
        "SELECT id, date, code_type, code, code_text, fee, units, modifier, justify, " .
        "provider_id, ndc_info, revenue_code " .
        "FROM billing WHERE pid = ? AND encounter = ? AND activity = 1 " .
        "AND code_type IN ('CPT4', 'HCPCS') " .
        "ORDER BY id ASC",
        array($pid, $encounter_id)
    );

    $charges = array();
    while ($brow = sqlFetchArray($billing_rows)) {
        $charges[] = $brow;
    }

    if (empty($charges)) {
        return xl('No active CPT4/HCPCS charges found for encounter') . ": $encounter_id";
    }

    // Load procedure provider (endpoint) configuration
    $pprow = sqlQuery(
        "SELECT * FROM procedure_providers WHERE ppid = ?",
        array($ppid)
    );
    if (empty($pprow)) {
        return xl('Procedure provider not found') . ": $ppid";
    }
    // Decrypt api_key_value for MSH-8 (stored encrypted in DB)
    if (!empty($pprow['api_key_value'])) {
        $ak_dec = (new CryptoGen())->decryptStandard($pprow['api_key_value']);
        if ($ak_dec !== false) {
            $pprow['api_key_value'] = $ak_dec;
        }
    }

    // Encounter date for FT1 service date
    $encounter_date = $encrow['date'] ?? date('Y-m-d');

    // ---- Template-based generation ----
    $template_body = load_hl7_template('DFT^P03', $GLOBALS['dft_push_template_id'] ?? null);
    if ($template_body !== false) {
        $placeholders = build_dft_placeholders($pdrow, $pprow, $encrow, $urow, $charges, $today);
        $out = resolve_hl7_template($template_body, $placeholders);
        return '';
    }

    // ---- Hardcoded fallback (no template found) ----
    $msgid = 'DFT' . str_pad((string)$encounter_id, 8, "0", STR_PAD_LEFT) . date('His', $today);

    // ---- MSH - Message Header ----
    $out .= "MSH" .
        $d1 . "$d2~\\&" .                         // MSH-2: Encoding Characters
        $d1 . $pprow['send_app_id'] .              // MSH-3: Sending Application
        $d1 . $pprow['send_fac_id'] .              // MSH-4: Sending Facility
        $d1 . $pprow['recv_app_id'] .              // MSH-5: Receiving Application
        $d1 . $pprow['recv_fac_id'] .              // MSH-6: Receiving Facility
        $d1 . date('YmdHis', $today) .             // MSH-7: Date/Time of Message
        $d1 . ($pprow['api_key_value'] ?? '') .    // MSH-8: Security (API Key)
        $d1 . 'DFT' . $d2 . 'P03' .               // MSH-9: Message Type (DFT^P03)
        $d1 . $msgid .                             // MSH-10: Message Control ID
        $d1 . $pprow['DorP'] .                     // MSH-11: Processing ID
        $d1 . '2.3' .                              // MSH-12: Version ID
        $d0;

    // ---- EVN - Event Type ----
    $out .= "EVN" .
        $d1 . 'P03' .                              // EVN-1: Event Type Code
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

    // ---- PV1 - Patient Visit ----
    $out .= "PV1" .
        $d1 . "1" .                                // PV1-1: Set ID
        $d1 . "O" .                                // PV1-2: Patient Class (O=Outpatient)
        $d1 .                                      // PV1-3: Assigned Patient Location
        $d1 .                                      // PV1-4: Admission Type
        $d1 .                                      // PV1-5: Preadmit Number
        $d1 .                                      // PV1-6: Prior Patient Location
        $d1 . hl7Text($urow['npi']) .
            $d2 . hl7Text($urow['lname']) .
            $d2 . hl7Text($urow['fname']) .        // PV1-7: Attending Doctor
        $d1 .                                      // PV1-8 through PV1-18
        $d1 . $d1 . $d1 . $d1 . $d1 . $d1 . $d1 . $d1 . $d1 . $d1 .
        $d1 . $encounter_id .                      // PV1-19: Visit Number (Encounter ID)
        $d0;

    // ---- FT1 - Financial Transaction (one per charge) ----
    $setId = 0;
    foreach ($charges as $charge) {
        $setId++;

        // Service date from encounter
        $svc_date = hl7Date($encounter_date);

        // Transaction posting date from billing row
        $posting_date = hl7Date($charge['date'] ?? $encounter_date);

        // CPT/HCPCS code and description
        $code = hl7Text($charge['code'] ?? '');
        $code_text = hl7Text($charge['code_text'] ?? '');

        // Fee amount
        $fee = number_format((float)($charge['fee'] ?? 0), 2, '.', '');

        // Units
        $units = (int)($charge['units'] ?? 1);
        if ($units < 1) {
            $units = 1;
        }

        // Modifier
        $modifier = hl7Text($charge['modifier'] ?? '');

        // Diagnosis codes (justify field contains colon-separated ICD codes)
        $justify_raw = $charge['justify'] ?? '';
        // Convert "ICD10:Z00.00:ICD10:J06.9:" format to "Z00.00^J06.9"
        $diag_codes = array();
        if (!empty($justify_raw)) {
            $parts = explode(':', $justify_raw);
            foreach ($parts as $part) {
                $part = trim($part);
                // Skip code type prefixes like "ICD10"
                if (!empty($part) && !preg_match('/^ICD\d+$/i', $part)) {
                    $diag_codes[] = hl7Text($part);
                }
            }
        }
        $diag_str = implode($d2, $diag_codes);

        $out .= "FT1" .
            $d1 . $setId .                         // FT1-1: Set ID
            $d1 . $svc_date .                      // FT1-2: Transaction Date
            $d1 . $posting_date .                  // FT1-3: Transaction Posting Date
            $d1 . "CG" .                           // FT1-4: Transaction Type (CG=Charge)
            $d1 . $code . $d2 . $code_text .       // FT1-5: Transaction Code (code^description)
            $d1 .                                  // FT1-6: Transaction Description
            $d1 . $fee .                           // FT1-7: Transaction Amount (Extended)
            $d1 . $units .                         // FT1-8: Transaction Quantity
            $d1 .                                  // FT1-9: Transaction Description - Alt
            $d1 .                                  // FT1-10: Transaction Group
            $d1 .                                  // FT1-11: Transaction ID
            $d1 .                                  // FT1-12: Date/Time - Stamp
            $d1 .                                  // FT1-13: Department Code
            $d1 .                                  // FT1-14: Insurance Plan ID
            $d1 .                                  // FT1-15: Insurance Amount
            $d1 . $modifier .                      // FT1-16: Procedure Code Modifier
            $d1 .                                  // FT1-17: Fee Schedule
            $d1 .                                  // FT1-18: Patient Type
            $d1 .                                  // FT1-19: Diagnosis Code - FT1
            $d1 . hl7Text($urow['npi']) .
                $d2 . hl7Text($urow['lname']) .
                $d2 . hl7Text($urow['fname']) .    // FT1-20: Performed By Code (Provider)
            $d1 .                                  // FT1-21: Ordered By Code
            $d1 .                                  // FT1-22: Unit Cost
            $d1 .                                  // FT1-23: Filler Order Number
            $d1 .                                  // FT1-24: Entered By Code
            $d1 . $diag_str .                      // FT1-25: Diagnosis Code (ICD codes)
            $d0;
    }

    return '';
}
