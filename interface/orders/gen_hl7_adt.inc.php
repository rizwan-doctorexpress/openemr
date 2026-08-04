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
        "pd.title, pd.suffix, pd.street_line_2, pd.deceased_date, " .
        "pd.sexual_orientation, pd.gender_identity, pd.county, " .
        "pd.guardiansname, pd.guardianrelationship, pd.guardiansex, " .
        "pd.guardianaddress, pd.guardiancity, pd.guardianstate, " .
        "pd.guardianpostalcode, pd.guardianphone, pd.guardianworkphone, " .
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
            $d2 . hl7Text($pdrow['mname'] ?? '') .
            $d2 . hl7Text($pdrow['suffix'] ?? '') .
            $d2 . hl7Text($pdrow['title'] ?? '') . // PID-5: Last^First^MI^Suffix^Prefix
        $d1 .                                      // PID-6: Mother's Maiden Name
        $d1 . hl7Date($pdrow['DOB']) .             // PID-7: Date of Birth (YYYYMMDD)
        $d1 . hl7Sex($pdrow['sex']) .              // PID-8: Sex (F/M/U)
        $d1 .                                      // PID-9: Patient Alias
        $d1 . hl7Text(hl7ListTitle('race', $pdrow['race'] ?? '')) . // PID-10: Race (display title)
        $d1 . hl7Text($pdrow['street'] ?? '') .
            $d2 . hl7Text($pdrow['street_line_2'] ?? '') .
            $d2 . hl7Text($pdrow['city'] ?? '') .
            $d2 . hl7Text($pdrow['state'] ?? '') .
            $d2 . hl7Zip($pdrow['postal_code'] ?? '') .  // PID-11: Addr1^Addr2^City^State^ZIP
        $d1 . hl7Text($pdrow['county'] ?? '') .      // PID-12: County Code
        $d1 . hl7PhoneDigits($pdrow['phone_home'] ?? '') .
            (!empty($pdrow['email']) ? $d2 . hl7Text($pdrow['email']) : '') . // PID-13: Phone^Email (digits only, no trailing ^ when no email)
        $d1 . hl7PhoneDigits($pdrow['phone_biz'] ?? '') . // PID-14: Phone Business (digits only per eCW)
        $d1 . hl7Text(hl7ListTitle('language', $pdrow['language'] ?? '')) . // PID-15: Primary Language (display title)
        $d1 . hl7MaritalCode($pdrow['status'] ?? '') . // PID-16: Marital Status (HL7 code: M/S/D/W/A/T)
        $d1 .                                      // PID-17: Religion — eCW: "Not supported"
        $d1 .                                      // PID-18: Patient Account Number
        $d1 . hl7SSNRaw($pdrow['ss'] ?? '') .      // PID-19: SSN (digits only, no dashes)
        $d1 .                                      // PID-20: Driver's License
        $d1 .                                      // PID-21: Mother's Identifier
        $d1 . hl7Text(hl7ListTitle('ethnicity', $pdrow['ethnicity'] ?? '')) . // PID-22: Ethnicity (display title)
        $d1 .                                      // PID-23: Birthplace
        $d1 .                                      // PID-24: Multiple Birth
        $d1 .                                      // PID-25: Birth Order
        $d1 .                                      // PID-26: Citizenship
        $d1 .                                      // PID-27: Veterans Military Status
        $d1 .                                      // PID-28: Nationality
        $d1 . hl7Date($pdrow['deceased_date'] ?? '') . // PID-29: Patient Death Date
        $d1 . (!empty($pdrow['deceased_date']) ? 'Y' : '') . // PID-30: Death Indicator
        str_repeat($d1, 9) .                       // PID-31 to PID-39 (empty)
        $d1 . hl7Text(str_replace('comment_OTH', 'OTH', $pdrow['sexual_orientation'] ?? '')) . // PID-40: Sexual Orientation
        $d1 . hl7Text(str_replace('comment_OTH', 'OTH', $pdrow['gender_identity'] ?? '')) .    // PID-41: Gender Identity
        $d0;

    // ---- PD1 - Patient Additional Demographics ----
    // Per eCW ADT Inbound spec: PD1-1 (Seq#), PD1-4 (PCP), PD1-5 (Student), PD1-6 (Provider Name), PD1-15 (Adv Directive)
    $pd1_provider = hl7Provider($pdrow, 'att');
    if (!empty($pd1_provider)) {
        // PD1-6: Provider full name (Last, First)
        $pd1_provider_name = '';
        if (!empty($pdrow['att_lname'])) {
            $pd1_provider_name = hl7Text($pdrow['att_lname']);
            if (!empty($pdrow['att_fname'])) {
                $pd1_provider_name .= ', ' . hl7Text($pdrow['att_fname']);
            }
        }
        $out .= "PD1" .
            $d1 . "1" .                        // PD1-1: Sequence Number
            $d1 .                              // PD1-2: Living Arrangement
            $d1 .                              // PD1-3: Primary Facility
            $d1 . $pd1_provider .              // PD1-4: Primary Care Provider (NPI^Last^First^MI)
            $d1 .                              // PD1-5: Student Indicator
            $d1 . $pd1_provider_name .         // PD1-6: Provider Full Name (Last, First)
            $d0;
    }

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

    // ---- GT1 - Guarantor ----
    // Use patient as self-guarantor (most common case)
    // Per eCW ADT Inbound spec: GT1-11 uses numeric code (1=Self per Appendix 2.3)
    // GT1-16/17: Employer name and address from employer_data table
    $empRow = sqlQuery(
        "SELECT name, street, street_line_2, city, state, postal_code " .
        "FROM employer_data WHERE pid = ? ORDER BY date DESC LIMIT 1",
        [$pid]
    ) ?: [];
    $out .= "GT1" .
        $d1 . "1" .                                // GT1-1: Set ID
        $d1 .                                      // GT1-2: Guarantor Number
        $d1 . hl7Text($pdrow['lname']) .
            $d2 . hl7Text($pdrow['fname']) .
            $d2 . hl7Text($pdrow['mname'] ?? '') . // GT1-3: Guarantor Name (Last^First^MI)
        $d1 .                                      // GT1-4: Guarantor Spouse Name (N)
        $d1 . hl7Text($pdrow['street'] ?? '') .
            $d2 . hl7Text($pdrow['street_line_2'] ?? '') .
            $d2 . hl7Text($pdrow['city'] ?? '') .
            $d2 . hl7Text($pdrow['state'] ?? '') .
            $d2 . hl7Zip($pdrow['postal_code'] ?? '') . // GT1-5: Guarantor Address (Add1^Add2^City^State^ZIP)
        $d1 . hl7PhoneDigits($pdrow['phone_home'] ?? '') . // GT1-6: Guarantor Phone Home
        $d1 .                                      // GT1-7: Guarantor Phone Biz (N — not supported)
        $d1 . hl7Date($pdrow['DOB']) .             // GT1-8: Guarantor DOB
        $d1 . hl7Sex($pdrow['sex']) .              // GT1-9: Guarantor Sex
        $d1 .                                      // GT1-10: Guarantor Type
        $d1 . '1' .                                // GT1-11: Guarantor Relationship (1=Self per Appendix 2.3)
        $d1 . hl7SSNRaw($pdrow['ss'] ?? '') .      // GT1-12: Guarantor SSN
        str_repeat($d1, 3) .                       // GT1-13, GT1-14, GT1-15 (empty)
        $d1 . hl7Text($empRow['name'] ?? '') .     // GT1-16: Guarantor Employer Name
        $d1 . hl7Text($empRow['street'] ?? '') .
            $d2 . hl7Text($empRow['street_line_2'] ?? '') .
            $d2 . hl7Text($empRow['city'] ?? '') .
            $d2 . hl7Text($empRow['state'] ?? '') .
            $d2 . hl7Zip($empRow['postal_code'] ?? '') . // GT1-17: Guarantor Employer Address (Add1^Add2^City^State^ZIP)
        $d0;

    // ---- NK1 - Next of Kin (Guardian) ----
    // Only generate if guardiansname is populated
    $guardian_name = trim($pdrow['guardiansname'] ?? '');
    if (!empty($guardian_name)) {
        // Split "First Last" into Last^First for HL7
        $name_parts = explode(' ', $guardian_name, 2);
        if (count($name_parts) === 2) {
            $nk1_fname = $name_parts[0];
            $nk1_lname = $name_parts[1];
        } else {
            $nk1_lname = $name_parts[0];
            $nk1_fname = '';
        }

        $out .= "NK1" .
            $d1 . "1" .                            // NK1-1: Set ID
            $d1 . hl7Text($nk1_lname) .
                $d2 . hl7Text($nk1_fname) .        // NK1-2: Name (Last^First)
            $d1 . hl7Text($pdrow['guardianrelationship'] ?? '') . // NK1-3: Relationship
            $d1 . hl7Text($pdrow['guardianaddress'] ?? '') .
                $d2 .
                $d2 . hl7Text($pdrow['guardiancity'] ?? '') .
                $d2 . hl7Text($pdrow['guardianstate'] ?? '') .
                $d2 . hl7Zip($pdrow['guardianpostalcode'] ?? '') . // NK1-4: Address
            $d1 . hl7PhoneDigits($pdrow['guardianphone'] ?? '') . // NK1-5: Phone Home
            $d1 . hl7PhoneDigits($pdrow['guardianworkphone'] ?? '') . // NK1-6: Phone Biz
            str_repeat($d1, 8) .                   // NK1-7 to NK1-14
            $d1 . hl7Sex($pdrow['guardiansex'] ?? '') . // NK1-15: Sex
            $d1 .                                  // NK1-16
            $d0;
    }

    // ---- IN1 - Insurance ----
    // Load insurance data using the same pattern as ORM order generation
    // Per eCW ADT Inbound spec: IN1-15 (Plan Type), IN1-17 (Relationship code), IN1-20/21 (Benefits/COB)
    $in1Built = false;
    try {
        $payers = loadPayerInfo($pid);
        $setid = 0;
        foreach ($payers as $payer) {
            if (empty($payer['data']['provider'])) {
                continue;
            }
            $payer_object = $payer['object'];
            $payer_address = $payer_object->get_address();
            // IN1-20: Map accept_assignment (TRUE -> Y, FALSE/empty -> empty)
            $acceptAssign = '';
            $rawAssign = $payer['data']['accept_assignment'] ?? '';
            if (strtoupper($rawAssign) === 'TRUE') {
                $acceptAssign = 'Y';
            } elseif (strtoupper($rawAssign) === 'FALSE') {
                $acceptAssign = 'N';
            }
            // IN1-16 is REQUIRED by eCW — fall back to the patient name when the policy
            // carries no subscriber name (normal for "self" policies).
            $insuredName = adt_in1_insured_name($payer['data'] ?? [], $pdrow, $d2);
            adt_in1_warn_missing_required(
                $pid,
                $payer['company']['name'] ?? '',
                $payer['data']['policy_number'] ?? '',
                $insuredName
            );
            $out .= "IN1" .
                $d1 . ++$setid .                                    // IN1-1: Set ID
                $d1 . hl7Text(adt_in1_external_ins_id($payer['company']['id'] ?? '')) . // IN1-2: Insurance Plan ID (eCW outbound uses this)
                $d1 . hl7Text(adt_in1_external_ins_id($payer['company']['id'] ?? '')) . // IN1-3: Insurance Company ID (eCW inbound validates this)
                $d1 . hl7Text($payer['company']['name']) .           // IN1-4: Insurance Company Name
                $d1 . hl7Text($payer_address->get_line1()) .         // IN1-5: Company Address (Add1^Add2^City^State^ZIP)
                    $d2 . hl7Text($payer_address->get_line2()) .
                    $d2 . hl7Text($payer_address->get_city()) .
                    $d2 . hl7Text($payer_address->get_state()) .
                    $d2 . hl7Zip($payer_address->get_zip()) .
                $d1 .                                                // IN1-6: Contact Person (N)
                $d1 . hl7PhoneDigits($payer_object->get_phone()) .   // IN1-7: Phone (digits only per eCW)
                $d1 . hl7Text($payer['data']['group_number'] ?? '') . // IN1-8: Group Number
                $d1 . hl7Text($payer['data']['plan_name'] ?? '') .   // IN1-9: Group/Plan Name
                $d1 . $d1 .                                          // IN1-10, IN1-11 (N)
                $d1 . hl7Date($payer['data']['date'] ?? '') .        // IN1-12: Effective Date
                $d1 . hl7Date($payer['data']['date_end'] ?? '') .    // IN1-13: Expiration Date
                $d1 .                                                // IN1-14: Authorization Info (N)
                $d1 . adt_in1_plan_type_code($payer['data']['policy_type'] ?? '') . // IN1-15: Plan Type (eCW code set)
                $d1 . $insuredName .                                 // IN1-16: Name of Insured (Last^First^MI)
                $d1 . hl7RelationCode($payer['data']['subscriber_relationship'] ?? '') . // IN1-17: Relationship (numeric per Appendix 2.3)
                $d1 . hl7Date($payer['data']['subscriber_DOB'] ?? '') . // IN1-18: Subscriber DOB
                $d1 . hl7Text($payer['data']['subscriber_street'] ?? '') . // IN1-19: Subscriber Address (Add1^Add2^City^State^ZIP)
                    $d2 .
                    $d2 . hl7Text($payer['data']['subscriber_city'] ?? '') .
                    $d2 . hl7Text($payer['data']['subscriber_state'] ?? '') .
                    $d2 . hl7Zip($payer['data']['subscriber_postal_code'] ?? '') .
                $d1 . $acceptAssign .                                // IN1-20: Assignment of Benefits (Y/N)
                $d1 . $setid .                                       // IN1-21: Coordination of Benefits (priority)
                str_repeat($d1, 14) .                                // IN1-22 to IN1-35 (empty)
                $d1 . hl7Text($payer['data']['policy_number'] ?? '') . // IN1-36: Policy Number
                str_repeat($d1, 6) .                                 // IN1-37 to IN1-42 (empty)
                $d1 . hl7Sex($payer['data']['subscriber_sex'] ?? '') . // IN1-43: Subscriber Sex
                $d0;
            $in1Built = true;
        }
    } catch (\Throwable $e) {
        (new \OpenEMR\Common\Logging\SystemLogger())->errorLogCaller(
            "ADT hardcoded IN1: loadPayerInfo failed, using SQL fallback",
            ['error' => $e->getMessage(), 'pid' => $pid]
        );
    }

    // Fallback: if loadPayerInfo produced no IN1 segments, try direct SQL
    if (!$in1Built && function_exists('adt_build_in1_from_sql')) {
        $out .= adt_build_in1_from_sql($pid, $d0, $d1, $d2);
    }

    return '';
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

/**
 * Map OpenEMR marital status option_id to HL7 Table 0002 single-letter code.
 *
 * eCW expects single-letter codes (M, S, D, W, A, T) in PID-16.
 *
 * @param  string $s  Marital status option_id from OpenEMR (e.g., 'married', 'single').
 * @return string     Single-letter HL7 code, or empty if blank.
 */
function hl7MaritalCode($s)
{
    $tmp = strtolower(trim($s));
    switch ($tmp) {
        case 'married':
            return 'M';
        case 'single':
            return 'S';
        case 'divorced':
            return 'D';
        case 'widowed':
            return 'W';
        case 'separated':
            return 'A';
        case 'domestic partner':
            return 'T';
        case '':
            return '';
        default:
            return 'U';
    }
}

/**
 * Look up the display title for an option_id in list_options.
 *
 * Used to resolve race, ethnicity, and language option_ids to their
 * human-readable titles (e.g., 'afghanistani' → 'Afghanistani').
 *
 * @param  string $list_id   The list identifier (e.g., 'race', 'ethnicity', 'language').
 * @param  string $option_id The option identifier stored in patient_data.
 * @return string            Display title, or the original option_id if not found.
 */
function hl7ListTitle($list_id, $option_id)
{
    $option_id = trim($option_id);
    if (empty($option_id)) {
        return '';
    }
    $row = sqlQuery(
        "SELECT title FROM list_options WHERE list_id = ? AND option_id = ? LIMIT 1",
        array($list_id, $option_id)
    );
    return $row['title'] ?? $option_id;
}

/**
 * Map subscriber/guarantor relationship to eCW numeric code.
 *
 * eCW ADT Inbound spec Appendix 2.3 defines numeric codes for GT1-11 and IN1-17:
 *   1=Self, 2=Spouse, 3=Natural Child, 18=Parent, 99=Other
 *
 * @param  string $s  Relationship text from OpenEMR (e.g., 'self', 'spouse', 'child', 'other').
 * @return string     Numeric code string per eCW Appendix 2.3.
 */
function hl7RelationCode($s)
{
    $tmp = strtolower(trim($s));
    switch ($tmp) {
        case 'self':
        case '':
            return '1';
        case 'spouse':
            return '2';
        case 'child':
            return '3';
        case 'parent':
            return '18';
        default:
            return '99';
    }
}
