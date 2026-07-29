<?php

/**
 * Functions to support HL7 ADT (Admit/Discharge/Transfer) message generation.
 *
 * Generates ADT^A04 (Register), ADT^A08 (Update), and ADT^A11 (Cancel) messages
 * when patients are created, updated, or deactivated in OpenEMR, enabling automatic
 * patient demographic push to external systems (e.g., eCW via Mirth) via MLLP.
 *
 * Message format aligned with eCW HL7 ADT Inbound Specifications (Jul 2025).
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

    // Load patient data (expanded for eCW ADT Inbound spec compliance)
    $pdrow = sqlQuery(
        "SELECT pd.pid, pd.pubpid, pd.fname, pd.lname, pd.mname, pd.DOB, pd.ss, " .
        "pd.phone_home, pd.phone_biz, pd.sex, pd.street, pd.city, pd.state, pd.postal_code, " .
        "pd.race, pd.ethnicity, pd.email, pd.language, pd.status, " .
        "pd.providerID, pd.ref_providerID, " .
        "u_att.npi AS att_npi, u_att.lname AS att_lname, u_att.fname AS att_fname, u_att.mname AS att_mname, " .
        "u_ref.npi AS ref_npi, u_ref.lname AS ref_lname, u_ref.fname AS ref_fname, u_ref.mname AS ref_mname " .
        "FROM patient_data pd " .
        "LEFT JOIN users u_att ON u_att.id = pd.providerID " .
        "LEFT JOIN users u_ref ON u_ref.id = pd.ref_providerID " .
        "WHERE pd.pid = ?",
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
    // Message Control ID: max 11 chars per eCW spec
    $msgid = str_pad((string)$pid, 7, "0", STR_PAD_LEFT) . date('His', $today);
    // Trim to 11 chars max
    $msgid = substr($msgid, 0, 11);

    // ---- MSH - Message Header ----
    // Aligned with eCW ADT Inbound spec (Jul 2025)
    $out .= "MSH" .
        $d1 . "$d2~\\&" .                         // MSH-2: Encoding Characters
        $d1 . $pprow['send_app_id'] .              // MSH-3: Sending Application
        $d1 . $pprow['send_fac_id'] .              // MSH-4: Sending Facility
        $d1 . $pprow['recv_app_id'] .              // MSH-5: Receiving Application
        $d1 . ($pprow['recv_fac_id'] ?? '') .      // MSH-6: Receiving Facility
        $d1 . date('YmdHis', $today) .             // MSH-7: Date/Time of Message
        $d1 .                                      // MSH-8: Security — eCW: "Not supported"
        $d1 . 'ADT' . $d2 . $event_type .         // MSH-9: Message Type (ADT^A04/A08/A11)
        $d1 . $msgid .                             // MSH-10: Message Control ID (max 11)
        $d1 . ($pprow['DorP'] ?? 'P') .            // MSH-11: Processing ID (P=Production, T=Test)
        $d1 . '2.4' .                              // MSH-12: Version ID (eCW supports 2.3/2.4/2.5)
        $d0;

    // ---- EVN - Event Type ----
    $out .= "EVN" .
        $d1 . $event_type .                        // EVN-1: Event Type Code
        $d1 . date('YmdHis', $today) .             // EVN-2: Recorded Date/Time
        $d0;

    // ---- PID - Patient Identification ----
    // eCW field mapping:
    //   PID-2 = eCW Account Number (pubpid, or our pid before eCW syncs back)
    //   PID-3 = External/Vendor MRN = OpenEMR pid — always required for all event types
    //           (eCW rejects blank EXT MRN even on A04 when PID-2 is not a known eCW account)
    //   PID-4 = Alternate Patient ID = same as PID-2, per eCW spec Appendix 3 samples
    $pid2 = $pdrow['pubpid'] ?: $pdrow['pid'];
    $out .= "PID" .
        $d1 . "1" .                                // PID-1: Set ID
        $d1 . $pid2 .                              // PID-2: eCW Account Number
        $d1 . $pdrow['pid'] .                      // PID-3: External MRN (OpenEMR pid) — always required
        $d1 . $pid2 .                              // PID-4: Alternate Patient ID (= PID-2, per eCW spec samples)
        $d1 . hl7Text($pdrow['lname']) .
            $d2 . hl7Text($pdrow['fname']) .
            $d2 . hl7Text($pdrow['mname'] ?? '') . // PID-5: Last^First^MI (always 3 components)
        $d1 .                                      // PID-6: Mother's Maiden Name
        $d1 . hl7Date($pdrow['DOB']) .             // PID-7: Date of Birth (YYYYMMDD)
        $d1 . hl7Sex($pdrow['sex']) .              // PID-8: Sex (F/M/U)
        $d1 .                                      // PID-9: Patient Alias
        $d1 . hl7Text($pdrow['race'] ?? '') .      // PID-10: Race
        $d1 . hl7Text($pdrow['street'] ?? '') .
            $d2 .
            $d2 . hl7Text($pdrow['city'] ?? '') .
            $d2 . hl7Text($pdrow['state'] ?? '') .
            $d2 . hl7Zip($pdrow['postal_code'] ?? '') .  // PID-11: Addr1^Addr2^City^State^ZIP
        $d1 .                                      // PID-12: County Code
        $d1 . hl7PhoneDigits($pdrow['phone_home'] ?? '') .
            (!empty($pdrow['email']) ? $d2 . hl7Text($pdrow['email']) : '') . // PID-13: Phone^Email (digits only, no trailing ^ when no email)
        $d1 . hl7PhoneDigits($pdrow['phone_biz'] ?? '') . // PID-14: Phone Business (digits only per eCW)
        $d1 . hl7Text($pdrow['language'] ?? '') .  // PID-15: Primary Language
        $d1 . hl7Text($pdrow['status'] ?? '') .    // PID-16: Marital Status
        $d1 .                                      // PID-17: Religion — eCW: "Not supported"
        $d1 .                                      // PID-18: Patient Account Number
        $d1 . hl7SSNRaw($pdrow['ss'] ?? '') .      // PID-19: SSN (digits only, no dashes)
        $d1 .                                      // PID-20: Driver's License
        $d1 .                                      // PID-21: Mother's Identifier
        $d1 . hl7Text($pdrow['ethnicity'] ?? '') . // PID-22: Ethnicity
        $d0;

    // ---- PV1 - Patient Visit ----
    // PV1-7: Attending Provider (NPI^Last^First^MI)
    // PV1-8: Referring Provider (NPI^Last^First^MI)
    $out .= "PV1" .
        $d1 . "1" .                                // PV1-1: Set ID
        $d1 .                                      // PV1-2: Patient Class — eCW: "Not supported"
        $d1 .                                      // PV1-3: Assigned Patient Location
        $d1 .                                      // PV1-4: Admission Type
        $d1 .                                      // PV1-5: Preadmit Number
        $d1 .                                      // PV1-6: Prior Patient Location
        $d1 . hl7Provider($pdrow, 'att') .         // PV1-7: Attending Doctor (NPI^Last^First^MI)
        $d1 . hl7Provider($pdrow, 'ref') .         // PV1-8: Referring Doctor (NPI^Last^First^MI)
        $d1 .                                      // PV1-9: Consulting Doctor
        $d0;

    return '';
}

/**
 * Format SSN as digits only (no dashes) for eCW.
 * eCW sample: 999999999 (not 999-99-9999)
 *
 * @param  string $s Raw SSN value.
 * @return string    SSN with only digits, or empty string.
 */
function hl7SSNRaw($s)
{
    $digits = preg_replace('/\D/', '', $s);
    return (strlen($digits) === 9) ? $digits : '';
}

/**
 * Format phone number as 10 digits only for eCW.
 * eCW sample: 5085085085 (not (508)508-5085)
 *
 * @param  string $s Raw phone value with any formatting.
 * @return string    10 digits only, or empty string if not a valid US phone.
 */
function hl7PhoneDigits($s)
{
    $digits = preg_replace('/\D/', '', $s);
    // Handle 11-digit numbers starting with 1 (country code)
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    return (strlen($digits) === 10) ? $digits : '';
}

/**
 * Format a provider for HL7 PV1 segment: NPI^Last^First^MI
 *
 * @param  array  $pdrow  Patient data row with joined provider columns.
 * @param  string $prefix Column prefix: 'att' for attending, 'ref' for referring.
 * @return string         Formatted provider string, or empty if no provider.
 */
function hl7Provider($pdrow, $prefix)
{
    $npi   = $pdrow[$prefix . '_npi'] ?? '';
    $lname = $pdrow[$prefix . '_lname'] ?? '';
    $fname = $pdrow[$prefix . '_fname'] ?? '';
    $mname = $pdrow[$prefix . '_mname'] ?? '';

    if (empty($npi) && empty($lname)) {
        return '';
    }

    return hl7Text($npi) . '^' . hl7Text($lname) . '^' . hl7Text($fname) . '^' . hl7Text($mname);
}
