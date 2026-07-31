<?php

/**
 * Functions to support HL7 SIU (Scheduling Information Unsolicited) message generation.
 *
 * Generates SIU^S12 (New Appointment), SIU^S14 (Modified), and SIU^S15 (Cancelled)
 * messages when appointments are created, updated, or deleted in OpenEMR, enabling
 * automatic scheduling push to external systems (e.g., eCW via Mirth) via MLLP.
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
 * Generate an HL7 SIU message by loading appointment data from the database.
 *
 * @param  int    $eid         Appointment event ID (pc_eid).
 * @param  int    $ppid        Procedure provider ID (SIU endpoint configuration).
 * @param  string $event_type  The SIU event code: 'S12' (New), 'S14' (Modify), or 'S15' (Cancel).
 * @param  string &$out        Container for the generated HL7 text.
 * @return string              Error text, or empty string if no errors.
 */
function gen_hl7_siu($eid, $ppid, $event_type, &$out)
{
    // Load appointment + patient + provider + facility + category data via JOIN
    $row = sqlQuery(
        "SELECT e.pc_eid, e.pc_pid, e.pc_aid, e.pc_catid, e.pc_eventDate, " .
        "e.pc_startTime, e.pc_endTime, e.pc_duration, e.pc_apptstatus, " .
        "e.pc_title, e.pc_hometext, e.pc_apptreason, e.pc_facility, " .
        "pd.pid, pd.pubpid, pd.fname, pd.lname, pd.mname, pd.DOB, pd.ss, " .
        "pd.phone_home, pd.phone_biz, pd.sex, pd.street, pd.city, pd.state, pd.postal_code, " .
        "u.npi AS provider_npi, u.lname AS provider_lname, u.fname AS provider_fname, " .
        "f.name AS facility_name, f.facility_code AS facility_code, " .
        "cat.pc_catname AS category_name " .
        "FROM openemr_postcalendar_events e " .
        "LEFT JOIN patient_data pd ON pd.pid = e.pc_pid " .
        "LEFT JOIN users u ON u.id = e.pc_aid " .
        "LEFT JOIN facility f ON f.id = e.pc_facility " .
        "LEFT JOIN openemr_postcalendar_categories cat ON cat.pc_catid = e.pc_catid " .
        "WHERE e.pc_eid = ?",
        array($eid)
    );
    if (empty($row)) {
        return xl('Appointment not found') . ": $eid";
    }

    return gen_hl7_siu_from_data($row, $ppid, $event_type, $out);
}

/**
 * Generate an HL7 SIU message from a pre-loaded appointment data array.
 *
 * This function is used by the delete listener when the appointment record
 * no longer exists in the database (data was captured before deletion).
 *
 * @param  array  $row         Appointment data array (includes patient, provider, facility fields).
 * @param  int    $ppid        Procedure provider ID (SIU endpoint configuration).
 * @param  string $event_type  The SIU event code: 'S12', 'S13', or 'S15'.
 * @param  string &$out        Container for the generated HL7 text.
 * @return string              Error text, or empty string if no errors.
 */
function gen_hl7_siu_from_data($row, $ppid, $event_type, &$out)
{
    $d0 = "\r";       // segment terminator
    $d1 = '|';        // field separator
    $d2 = '^';        // component separator

    $today = time();
    $out = '';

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

    // ---- Template-based generation ----
    $template_body = load_hl7_template('SIU^' . $event_type, $GLOBALS['siu_push_template_id'] ?? null);
    if ($template_body !== false) {
        $placeholders = build_siu_placeholders($row, $pprow, $event_type, $today);
        $out = resolve_hl7_template($template_body, $placeholders);
        return '';
    }

    // ---- Hardcoded fallback (no template found) ----
    $pc_eid = $row['pc_eid'] ?? 0;
    $msgid = 'SIU' . str_pad((string)$pc_eid, 8, "0", STR_PAD_LEFT) . date('His', $today);

    // Calculate start/end datetimes
    $eventDate = $row['pc_eventDate'] ?? date('Y-m-d');
    $startTime = $row['pc_startTime'] ?? '00:00:00';
    $endTime = $row['pc_endTime'] ?? '00:00:00';
    $start_datetime = date('YmdHis', strtotime($eventDate . ' ' . $startTime));
    $end_datetime = date('YmdHis', strtotime($eventDate . ' ' . $endTime));
    $duration_minutes = intval(($row['pc_duration'] ?? 0) / 60);

    // Map OpenEMR appointment status codes to eCW status codes (per eCW SIU Inbound spec Jul 2025)
    static $siuStatusMap = [
        '-'  => 'PEN',  // None / Default     → Pending
        '@'  => 'ARR',  // Arrived            → Arrived
        '#'  => 'CHK',  // Completed/CheckOut → Check Out
        '~'  => 'N/S',  // No Show            → No Show
        '!'  => 'CANC', // Cancelled          → Cancelled
        '<'  => 'ARR',  // Late               → Arrived
        '>'  => 'PEN',  // Pending payment    → Pending
    ];
    $rawStatus = $row['pc_apptstatus'] ?? '-';
    $ecwStatus = $siuStatusMap[$rawStatus] ?? 'PEN';

    // For S15 (cancel), force status to CANC regardless of pre-deletion status
    if ($event_type === 'S15') {
        $ecwStatus = 'CANC';
    }

    // Extract eCW appointment ID from hometext "[eCW:12345] ..." for SCH-2 (Filler ID)
    $ecw_filler_id = '';
    $hometext_raw = $row['pc_hometext'] ?? '';
    if (preg_match('/\[eCW:(\d+)\]/', $hometext_raw, $m)) {
        $ecw_filler_id = $m[1];
    }

    // Clean reason: strip [eCW:...] prefix and \F\ metadata
    $clean_reason = preg_replace('/\[eCW:\d+\]\s*/', '', $hometext_raw);
    $clean_reason = preg_replace('/\s*\\\\F\\\\.*$/', '', $clean_reason);
    $clean_reason = trim($clean_reason);

    // ---- MSH - Message Header ----
    $out .= "MSH" .
        $d1 . "$d2~\\&" .                         // MSH-2: Encoding Characters
        $d1 . $pprow['send_app_id'] .              // MSH-3: Sending Application
        $d1 . $pprow['send_fac_id'] .              // MSH-4: Sending Facility
        $d1 . $pprow['recv_app_id'] .              // MSH-5: Receiving Application
        $d1 . $pprow['recv_fac_id'] .              // MSH-6: Receiving Facility
        $d1 . date('YmdHis', $today) .             // MSH-7: Date/Time of Message
        $d1 . ($pprow['api_key_value'] ?? '') .    // MSH-8: Security (API Key)
        $d1 . 'SIU' . $d2 . $event_type .         // MSH-9: Message Type (SIU^S12/S13/S15)
        $d1 . $msgid .                             // MSH-10: Message Control ID
        $d1 . $pprow['DorP'] .                     // MSH-11: Processing ID
        $d1 . '2.3' .                              // MSH-12: Version ID
        $d0;

    // ---- SCH - Scheduling Activity Information ----
    $out .= "SCH" .
        $d1 . $pc_eid .                            // SCH-1: Placer Appointment ID
        $d1 . ($ecw_filler_id ?: $pc_eid) .        // SCH-2: Filler Appointment ID (eCW ID if available)
        $d1 .                                      // SCH-3: Occurrence Number
        $d1 .                                      // SCH-4: Placer Group Number
        $d1 .                                      // SCH-5: Schedule ID
        $d1 .                                      // SCH-6: Event Reason
        $d1 . hl7Text($row['pc_apptreason'] ?? $clean_reason) . // SCH-7: Appointment Reason
        $d1 . hl7Text($row['category_name'] ?? $row['pc_title'] ?? '') . // SCH-8: Appointment Type (name as code — eCW rejects numeric catid)
        $d1 . $duration_minutes . $d2 . 'min' .    // SCH-9: Appointment Duration
        $d1 . 'min' .                              // SCH-10: Duration Units
        $d1 . $d2 . $d2 . $duration_minutes .
            $d2 . $start_datetime .
            $d2 . $end_datetime .                  // SCH-11: Appointment Timing Quantity
        $d1 . hl7Text($row['provider_npi'] ?? '') .
            $d2 . hl7Text($row['provider_lname'] ?? '') .
            $d2 . hl7Text($row['provider_fname'] ?? '') . // SCH-12: Placer Contact Person
        $d1 .                                      // SCH-13: Placer Contact Phone Number
        $d1 .                                      // SCH-14: Placer Contact Address
        $d1 .                                      // SCH-15: Placer Contact Location
        $d1 . hl7Text($row['provider_npi'] ?? '') .
            $d2 . hl7Text($row['provider_lname'] ?? '') .
            $d2 . hl7Text($row['provider_fname'] ?? '') . // SCH-16: Filler Contact Person
        $d1 .                                      // SCH-17: Filler Contact Phone Number
        $d1 .                                      // SCH-18: Filler Contact Address
        $d1 .                                      // SCH-19: Filler Contact Location
        $d1 .                                      // SCH-20: Entered By Person
        $d1 .                                      // SCH-21: Entered By Phone Number
        $d1 .                                      // SCH-22: Entered By Location
        $d1 .                                      // SCH-23: Parent Placer Appointment ID
        $d1 .                                      // SCH-24: Parent Filler Appointment ID
        $d1 . $ecwStatus .                            // SCH-25: Filler Status Code (mapped to eCW code)
        $d0;

    // ---- PID - Patient Identification ----
    // eCW SIU Inbound spec: PID-2=eCW account (pubpid), PID-3=empty, PID-4=pubpid (per spec samples)
    $pid = $row['pid'] ?? $row['pc_pid'] ?? '';
    $pubpid = $row['pubpid'] ?? $pid;
    $out .= "PID" .
        $d1 . "1" .                                // PID-1: Set ID
        $d1 . $pubpid .                            // PID-2: eCW Account Number (pubpid)
        $d1 .                                      // PID-3: empty (per spec sample — not OpenEMR internal pid)
        $d1 . $pubpid .                            // PID-4: Alternate Patient ID (same as PID-2 per spec)
        $d1 . hl7Text($row['lname'] ?? '') .
            $d2 . hl7Text($row['fname'] ?? '');     // PID-5: Patient Name (Last^First)
    if (!empty($row['mname'])) {
        $out .= $d2 . hl7Text($row['mname']);
    }
    $out .=
        $d1 .                                      // PID-6: Mother's Maiden Name
        $d1 . hl7Date($row['DOB'] ?? '') .         // PID-7: Date of Birth
        $d1 . hl7Sex($row['sex'] ?? '') .          // PID-8: Sex
        $d1 .                                      // PID-9: Patient Alias
        $d1 .                                      // PID-10: Race
        $d1 . hl7Text($row['street'] ?? '') .
            $d2 .
            $d2 . hl7Text($row['city'] ?? '') .
            $d2 . hl7Text($row['state'] ?? '') .
            $d2 . hl7Zip($row['postal_code'] ?? '') . // PID-11: Patient Address
        $d1 .                                      // PID-12: County Code
        $d1 . hl7PhoneDigits($row['phone_home'] ?? '') . // PID-13: Phone Home (digits only per eCW spec)
        $d1 . hl7PhoneDigits($row['phone_biz'] ?? '') .  // PID-14: Phone Business (digits only per eCW spec)
        $d0;

    // ---- PV1 - Patient Visit ----
    // eCW SIU spec: PV1-2 not supported (empty), PV1-3=Location, PV1-7=Attending (Required), PV1-19=Visit Number (Required)
    $facility_code = $row['facility_code'] ?? '';
    $facility_loc  = hl7Text($facility_code) . $d2 . hl7Text($row['facility_name'] ?? '');
    $out .= "PV1" .
        $d1 . "1" .                                // PV1-1: Set ID
        $d1 .                                      // PV1-2: Patient Class (not supported per eCW spec)
        $d1 . $facility_loc .                      // PV1-3: Location (FacilityCode^FacilityName)
        $d1 .                                      // PV1-4: Admission Type
        $d1 .                                      // PV1-5: Preadmit Number
        $d1 .                                      // PV1-6: Prior Patient Location
        $d1 . hl7Text($row['provider_npi'] ?? '') .
            $d2 . hl7Text($row['provider_lname'] ?? '') .
            $d2 . hl7Text($row['provider_fname'] ?? '') . // PV1-7: Attending Doctor (NPI^Last^First) — Required
        $d1 .                                      // PV1-8: Referring Doctor
        $d1 .                                      // PV1-9: Consulting Doctor
        $d1 .                                      // PV1-10: Hospital Service
        $d1 .                                      // PV1-11: Temporary Location
        $d1 .                                      // PV1-12: Preadmit Test Indicator
        $d1 .                                      // PV1-13: Re-admission Indicator
        $d1 .                                      // PV1-14: Admit Source
        $d1 .                                      // PV1-15: Ambulatory Status
        $d1 .                                      // PV1-16: VIP Indicator
        $d1 .                                      // PV1-17: Admitting Doctor
        $d1 .                                      // PV1-18: Patient Type
        $d1 . $pc_eid .                            // PV1-19: Visit Number (pc_eid — Required by eCW)
        $d0;

    // ---- AIG - Appointment Information - General Resource (Provider) ----
    $out .= "AIG" .
        $d1 . "1" .                                // AIG-1: Set ID
        $d1 .                                      // AIG-2: Segment Action Code
        $d1 . hl7Text($row['provider_npi'] ?? '') .
            $d2 . hl7Text($row['provider_lname'] ?? '') .
            $d2 . hl7Text($row['provider_fname'] ?? '') . // AIG-3: Resource ID (NPI^Last^First)
        $d1 .                                      // AIG-4
        $d1 .                                      // AIG-5
        $d1 .                                      // AIG-6
        $d1 .                                      // AIG-7
        $d1 . $start_datetime .                    // AIG-8: Start Date/Time
        $d1 .                                      // AIG-9
        $d1 .                                      // AIG-10
        $d1 . $duration_minutes .                  // AIG-11: Duration
        $d1 . 'm' .                                // AIG-12: Duration Units (m=minutes)
        $d0;

    // ---- AIL - Appointment Information - Location Resource ----
    $out .= "AIL" .
        $d1 . "1" .                                // AIL-1: Set ID
        $d1 .                                      // AIL-2: Segment Action Code
        $d1 . $facility_loc .                      // AIL-3: Location Resource ID (FacilityCode^FacilityName)
        $d0;

    // ---- AIP - Appointment Information - Personnel Resource ----
    // Required by eCW SIU Inbound spec
    $out .= "AIP" .
        $d1 . "1" .                                // AIP-1: Set ID
        $d1 .                                      // AIP-2: Segment Action Code
        $d1 . hl7Text($row['provider_npi'] ?? '') .
            $d2 . hl7Text($row['provider_lname'] ?? '') .
            $d2 . hl7Text($row['provider_fname'] ?? '') . // AIP-3: Personnel Resource ID (NPI^Last^First)
        $d1 .                                      // AIP-4: Resource Role
        $d1 .                                      // AIP-5
        $d1 . $start_datetime .                    // AIP-6: Start Date/Time
        $d0;

    return '';
}
