<?php

/**
 * MLLP Inbound Message Handlers
 *
 * Handler functions for inbound HL7 messages received via the MLLP listener.
 * Provides handlers for ADT (patient demographics), SIU (appointments), and
 * DFT (billing charges). ORU and MDM are handled by the existing
 * receive_hl7_results.inc.php.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\SystemLogger;
use OpenEMR\Common\Uuid\UuidRegistry;

/**
 * Parse an HL7 message into segments grouped by segment type.
 *
 * @param  string $hl7  Raw HL7 message
 * @return array  ['segments' => ['MSH' => [...], 'PID' => [...], ...], 'd1' => '|', 'd2' => '^']
 */
function parse_hl7_segments($hl7)
{
    $hl7 = str_replace(["\r\n", "\n"], "\r", $hl7);
    $d0 = "\r";
    $d1 = substr($hl7, 3, 1); // field delimiter (|)
    $d2 = substr($hl7, 4, 1); // component delimiter (^)
    $d3 = substr($hl7, 5, 1); // repetition delimiter (~)
    $d4 = substr($hl7, 6, 1); // escape character (\)

    $segs = explode($d0, $hl7);
    $parsed = [];
    foreach ($segs as $seg) {
        if (empty($seg) || $seg === chr(28)) {
            continue;
        }
        $fields = explode($d1, $seg);
        $seg_type = $fields[0];
        $parsed[$seg_type][] = $fields;
    }

    return ['segments' => $parsed, 'd1' => $d1, 'd2' => $d2, 'd3' => $d3, 'd4' => $d4];
}

/**
 * Decode HL7 escape sequences in a text field.
 *
 * @param  string $s  Raw HL7 field value
 * @return string     Decoded text
 */
function mllp_hl7_decode($s)
{
    $s = str_replace('\\S\\', '^', $s);
    $s = str_replace('\\F\\', '|', $s);
    $s = str_replace('\\R\\', '~', $s);
    $s = str_replace('\\T\\', '&', $s);
    $s = str_replace('\\E\\', '\\', $s);
    $s = str_replace('\\.br\\', "\n", $s);
    return trim($s);
}

// ══════════════════════════════════════════════════════════════════════════════
// ADT Handler — Patient Registration (A04/A28) / Demographics Update (A08/A31)
// ══════════════════════════════════════════════════════════════════════════════

/**
 * Process an inbound ADT message for patient create/update.
 *
 * Supported event types (per eCW ADT spec, Jul 2025):
 *   A04 = Register a patient (create if new, update if exists)
 *   A28 = Add Person Information — alias for A04 (eCW may send either)
 *   A08 = Update patient information
 *   A31 = Update Person Information — alias for A08 (eCW may send either)
 *
 * Patient matching priority:
 *   1. pubpid (PID-2 — eCW Account Number)
 *   2. SSN + name + DOB (via match_patient())
 *   3. PID-3 as internal pid (fallback)
 *
 * @param  string $hl7  Raw HL7 ADT message
 * @return string       Empty on success, error message on failure
 */
function receive_hl7_adt($hl7)
{
    $GLOBALS['_adt_receiving_in_progress'] = true;

    try {
        $parsed = parse_hl7_segments($hl7);
        $segments = $parsed['segments'];
        $d2 = $parsed['d2'];

        // Validate required segments
        if (empty($segments['MSH']) || empty($segments['PID'])) {
            return 'ADT message missing required MSH or PID segment';
        }

        $msh = $segments['MSH'][0];
        $pid = $segments['PID'][0];

        // Determine event type (A04, A08, A28, A31, etc.)
        $msg_type = $msh[8] ?? '';
        $event_type = '';
        if (!empty($segments['EVN'])) {
            $event_type = $segments['EVN'][0][1] ?? '';
        }
        if (empty($event_type)) {
            // Extract from MSH-9 (e.g., "ADT^A04" → "A04")
            $parts = explode($d2, $msg_type);
            $event_type = $parts[1] ?? 'A04';
        }

        // Normalize aliases: A28 → A04 (register), A31 → A08 (update)
        $normalized_event = $event_type;
        if ($event_type === 'A28') {
            $normalized_event = 'A04';
        } elseif ($event_type === 'A31') {
            $normalized_event = 'A08';
        }

        // Extract patient demographics from PID
        $patient = extract_pid_demographics($pid, $d2);

        if (empty($patient['lname'])) {
            return 'ADT message: PID-5 patient name is required';
        }

        // ── Patient Matching (pubpid-first, then SSN/name/DOB, then pid fallback) ──
        $match_pid = 0;

        // Priority 1: Match by pubpid (eCW Account Number from PID-2)
        if (!empty($patient['pubpid'])) {
            $pubpid_row = sqlQuery(
                "SELECT pid FROM patient_data WHERE pubpid = ? LIMIT 1",
                [$patient['pubpid']]
            );
            if (!empty($pubpid_row['pid'])) {
                $match_pid = (int)$pubpid_row['pid'];
            }
        }

        // Priority 2: Match by SSN + name + DOB (existing match_patient function)
        if ($match_pid === 0) {
            require_once($GLOBALS['srcdir'] . '/../interface/orders/receive_hl7_results.inc.php');
            $ptarr = [
                'ss'    => $patient['ss'],
                'fname' => $patient['fname'],
                'lname' => $patient['lname'],
                'DOB'   => $patient['DOB'],
                'sex'   => $patient['sex'],
            ];
            $match_pid = match_patient($ptarr);
        }

        // Priority 3: Try PID-3 as internal pid (fallback)
        if ($match_pid <= 0 && !empty($patient['ext_pid'])) {
            $ext_row = sqlQuery(
                "SELECT pid FROM patient_data WHERE pid = ? LIMIT 1",
                [$patient['ext_pid']]
            );
            if (!empty($ext_row['pid'])) {
                $match_pid = (int)$ext_row['pid'];
            }
        }

        // ── Determine action based on event type and match result ──
        // A04/A28: Register (create if new, update if exists)
        // A08/A31: Update (must find existing, create if not found)

        if ($match_pid > 0) {
            // Patient found — update demographics
            $updatable_fields = [
                'title', 'fname', 'lname', 'mname', 'DOB', 'sex',
                'street', 'street_line_2', 'city', 'state', 'postal_code', 'county',
                'phone_home', 'phone_biz', 'phone_cell', 'ss', 'pubpid',
                'email', 'race', 'ethnicity', 'language', 'status',
                'deceased_date', 'sexual_orientation', 'gender_identity',
            ];
            $update_fields = [];
            $update_binds = [];
            foreach ($updatable_fields as $field) {
                if (!empty($patient[$field])) {
                    $update_fields[] = "$field = ?";
                    $update_binds[] = $patient[$field];
                }
            }
            if (!empty($update_fields)) {
                $update_binds[] = $match_pid;
                sqlStatement(
                    "UPDATE patient_data SET " . implode(', ', $update_fields) . ", date = NOW() WHERE pid = ?",
                    $update_binds
                );
            }

            EventAuditLogger::instance()->newEvent(
                "mllp_adt_receive",
                "system",
                "",
                1,
                "ADT^$event_type received - Updated patient PID: $match_pid"
                . ($event_type !== $normalized_event ? " [alias for $normalized_event]" : "")
            );
        } elseif ($match_pid === 0 || $match_pid === -1) {
            // No match (0) or ambiguous match (-1) — create new patient
            $new_pid = create_patient_from_hl7($patient);
            if ($new_pid <= 0) {
                return 'ADT: Failed to create patient record';
            }

            $note = ($match_pid === -1)
                ? "Ambiguous match, created new PID: $new_pid. Manual review needed."
                : "Created patient PID: $new_pid";

            EventAuditLogger::instance()->newEvent(
                "mllp_adt_receive",
                "system",
                "",
                ($match_pid === -1) ? 0 : 1,
                "ADT^$event_type received - $note"
                . ($event_type !== $normalized_event ? " [alias for $normalized_event]" : "")
            );
        }

        // ── Process NK1, GT1, IN1 segments ──
        $patient_pid = $match_pid > 0 ? $match_pid : ($new_pid ?? 0);

        if ($patient_pid > 0) {
            // NK1 → Guardian + Emergency Contact
            if (!empty($segments['NK1'])) {
                $guardian = extract_nk1_data($segments['NK1'][0], $d2);
                if (!empty($guardian)) {
                    $g_fields = [];
                    $g_binds = [];
                    foreach ($guardian as $col => $val) {
                        $g_fields[] = "$col = ?";
                        $g_binds[] = $val;
                    }
                    $g_binds[] = $patient_pid;
                    sqlStatement(
                        "UPDATE patient_data SET " . implode(', ', $g_fields) . ", date = NOW() WHERE pid = ?",
                        $g_binds
                    );
                    EventAuditLogger::instance()->newEvent(
                        "mllp_adt_receive", "system", "", 1,
                        "ADT NK1 processed - Guardian/contact updated for PID: $patient_pid"
                    );
                }
            }

            // GT1 → Fallback Guardian (only if NK1 absent)
            if (empty($segments['NK1']) && !empty($segments['GT1'])) {
                $guardian = extract_gt1_data($segments['GT1'][0], $d2);
                if (!empty($guardian)) {
                    $g_fields = [];
                    $g_binds = [];
                    foreach ($guardian as $col => $val) {
                        $g_fields[] = "$col = ?";
                        $g_binds[] = $val;
                    }
                    $g_binds[] = $patient_pid;
                    sqlStatement(
                        "UPDATE patient_data SET " . implode(', ', $g_fields) . ", date = NOW() WHERE pid = ?",
                        $g_binds
                    );
                    EventAuditLogger::instance()->newEvent(
                        "mllp_adt_receive", "system", "", 1,
                        "ADT GT1 processed - Guardian updated for PID: $patient_pid"
                    );
                }
            }

            // IN1 → Insurance (supports multiple: primary/secondary/tertiary)
            if (!empty($segments['IN1'])) {
                foreach ($segments['IN1'] as $in1_seg) {
                    try {
                        $ins = extract_in1_insurance($in1_seg, $d2);
                        if (!empty($ins)) {
                            store_hl7_insurance($patient_pid, $ins);
                        }
                    } catch (\Throwable $e) {
                        // Log to AUDIT LOG (visible in Admin → Logs) so errors aren't invisible
                        EventAuditLogger::instance()->newEvent(
                            "mllp_adt_receive", "system", "", 0,
                            "ADT IN1 ERROR for PID $patient_pid: " . $e->getMessage()
                            . " | File: " . $e->getFile() . ":" . $e->getLine()
                        );
                    }
                }
            }

            // PD1 → Primary Care Provider assignment
            $pd1_data = [];
            if (!empty($segments['PD1'])) {
                $pd1_data = extract_pd1_data($segments['PD1'][0], $d2);
                if (!empty($pd1_data)) {
                    $pd1_fields = [];
                    $pd1_binds = [];
                    foreach ($pd1_data as $col => $val) {
                        $pd1_fields[] = "$col = ?";
                        $pd1_binds[] = $val;
                    }
                    $pd1_binds[] = $patient_pid;
                    sqlStatement(
                        "UPDATE patient_data SET " . implode(', ', $pd1_fields) . ", date = NOW() WHERE pid = ?",
                        $pd1_binds
                    );
                    EventAuditLogger::instance()->newEvent(
                        "mllp_adt_receive", "system", "", 1,
                        "ADT PD1 processed - Provider assigned for PID: $patient_pid"
                    );
                }
            }

            // PV1 → Attending/Referring provider + Facility assignment
            if (!empty($segments['PV1'])) {
                $pv1_updates = extract_pv1_provider_facility($segments['PV1'][0], $d2);
                if (!empty($pv1_updates)) {
                    // If PD1 already set providerID, don't overwrite with PV1 attending
                    if (!empty($pd1_data['providerID'])) {
                        unset($pv1_updates['providerID']);
                    }
                    if (!empty($pv1_updates)) {
                        $pv1_fields = [];
                        $pv1_binds = [];
                        foreach ($pv1_updates as $col => $val) {
                            $pv1_fields[] = "$col = ?";
                            $pv1_binds[] = $val;
                        }
                        $pv1_binds[] = $patient_pid;
                        sqlStatement(
                            "UPDATE patient_data SET " . implode(', ', $pv1_fields) . ", date = NOW() WHERE pid = ?",
                            $pv1_binds
                        );
                        $assigned = implode(', ', array_keys($pv1_updates));
                        EventAuditLogger::instance()->newEvent(
                            "mllp_adt_receive", "system", "", 1,
                            "ADT PV1 processed - Updated [$assigned] for PID: $patient_pid"
                        );
                    }
                }
            }
        }

        return '';
    } finally {
        $GLOBALS['_adt_receiving_in_progress'] = false;
    }
}

/**
 * Extract patient demographics from a PID segment.
 *
 * Supports eCW ADT format fields (Jul 2025 spec):
 *   PID-2:  eCW Account Number (pubpid)
 *   PID-3:  External Patient ID (Vendor MRN)
 *   PID-5:  Patient Name (Last^First^MI^Suffix^Prefix)
 *   PID-7:  Date of Birth (YYYYMMDD)
 *   PID-8:  Sex (M/F/U or Male/Female)
 *   PID-10: Race
 *   PID-11: Address (Street^^City^State^ZIP)
 *   PID-13: Home Phone^Email
 *   PID-14: Business Phone
 *   PID-15: Primary Language
 *   PID-16: Marital Status
 *   PID-19: SSN (digits only or with dashes)
 *   PID-22: Ethnicity
 *   PID-29: Patient Death Date/Time
 *   PID-30: Patient Death Indicator (Y/N)
 *   PID-40: Sexual Orientation (code^description)
 *   PID-41: Gender Identity (code^description)
 *
 * @param  array  $pid  PID segment fields
 * @param  string $d2   Component delimiter (^)
 * @return array        Patient data keyed by OpenEMR field names
 */
function extract_pid_demographics($pid, $d2)
{
    // PID-2: External Patient ID / eCW Account Number (pubpid)
    $pubpid = explode($d2, $pid[2] ?? '')[0];

    // PID-3: Patient ID (internal / Vendor MRN)
    $ext_pid = explode($d2, $pid[3] ?? '')[0];

    // PID-5: Patient Name (lname^fname^mname^suffix^prefix^degree)
    $name_parts = explode($d2, $pid[5] ?? '');
    $lname = mllp_hl7_decode($name_parts[0] ?? '');
    $fname = mllp_hl7_decode($name_parts[1] ?? '');
    $mname = mllp_hl7_decode($name_parts[2] ?? '');

    // PID-5.5: Prefix / Title (Mr., Mrs., Ms., Dr.)
    $prefix_raw = mllp_hl7_decode($name_parts[4] ?? '');
    $title = '';
    if (!empty($prefix_raw)) {
        // Normalize to match OpenEMR's titles list option_ids (Mr., Mrs., Ms., Dr.)
        $prefix_clean = rtrim($prefix_raw, '.');
        $title_map = [
            'mr'   => 'Mr.',
            'mrs'  => 'Mrs.',
            'ms'   => 'Ms.',
            'dr'   => 'Dr.',
            'miss' => 'Ms.',
        ];
        $title = $title_map[strtolower($prefix_clean)] ?? ($prefix_clean . '.');
    }

    // PID-7: Date of Birth (YYYYMMDD)
    $dob_raw = $pid[7] ?? '';
    $dob = '';
    if (strlen($dob_raw) >= 8) {
        $dob = substr($dob_raw, 0, 4) . '-' . substr($dob_raw, 4, 2) . '-' . substr($dob_raw, 6, 2);
    }

    // PID-8: Sex (M/F/U — eCW may send full words like "Male"/"Female")
    $sex_raw = strtoupper(trim($pid[8] ?? ''));
    $sex = 'Unassigned';
    if ($sex_raw === 'M' || $sex_raw === 'MALE') {
        $sex = 'Male';
    } elseif ($sex_raw === 'F' || $sex_raw === 'FEMALE') {
        $sex = 'Female';
    }

    // PID-10: Race
    $race = mllp_hl7_decode(explode($d2, $pid[10] ?? '')[0]);
    $race = ensureListOption('race', $race);

    // PID-11: Address (street^street2^city^state^zip)
    $addr_parts = explode($d2, $pid[11] ?? '');
    $street = mllp_hl7_decode($addr_parts[0] ?? '');
    $street_line_2 = mllp_hl7_decode($addr_parts[1] ?? '');
    $city = mllp_hl7_decode($addr_parts[2] ?? '');
    $state = mllp_hl7_decode($addr_parts[3] ?? '');
    $postal_code = mllp_hl7_decode($addr_parts[4] ?? '');

    // PID-12: County Code
    $county = mllp_hl7_decode($pid[12] ?? '');

    // PID-13: Home Phone^Email (eCW sends phone as digits or formatted)
    $pid13_parts = explode($d2, $pid[13] ?? '');
    $phone_home_raw = mllp_hl7_decode($pid13_parts[0] ?? '');
    $phone_home = adt_normalize_phone($phone_home_raw);
    $email = mllp_hl7_decode($pid13_parts[1] ?? '');

    // PID-14: Business Phone and Cell Phone
    // eCW sends PID-14 as "Business^Cell" — two phone numbers in components 1 and 2.
    $pid14_parts = explode($d2, $pid[14] ?? '');
    $pid14_comp1 = mllp_hl7_decode($pid14_parts[0] ?? '');
    $pid14_comp2 = mllp_hl7_decode($pid14_parts[1] ?? '');
    $phone_biz = '';
    $phone_cell = '';
    if (!empty($pid14_comp1)) {
        $phone_biz = adt_normalize_phone($pid14_comp1);
        // Component 2 is cell phone when component 1 has business phone
        if (!empty($pid14_comp2)) {
            $phone_cell = adt_normalize_phone($pid14_comp2);
        }
    } elseif (!empty($pid14_comp2)) {
        // Fallback: if component 1 empty, component 2 is business phone (legacy behavior)
        $phone_biz = adt_normalize_phone($pid14_comp2);
    }

    // PID-15: Primary Language
    $language = mllp_hl7_decode($pid[15] ?? '');
    $language = ensureListOption('language', $language);

    // PID-16: Marital Status (maps to patient_data.status)
    // eCW sends HL7 codes (M, S, D, W, L, T) or full text (Married, Single, etc.)
    // OpenEMR stores option_ids from the 'marital' list (married, single, divorced, etc.)
    $marital_raw = strtolower(trim(mllp_hl7_decode($pid[16] ?? '')));
    $marital_status = '';
    if (!empty($marital_raw)) {
        $marital_map = [
            'm' => 'married',    'married'          => 'married',
            's' => 'single',     'single'           => 'single',
            'd' => 'divorced',   'divorced'          => 'divorced',
            'w' => 'widowed',    'widowed'           => 'widowed',
            'l' => 'separated',  'separated'         => 'separated',
            't' => 'domestic partner', 'domestic partner' => 'domestic partner',
            'a' => 'single',     // HL7: Separated (some systems use A)
            'p' => 'domestic partner', // HL7: Domestic Partner alternate
        ];
        $marital_status = $marital_map[$marital_raw] ?? $marital_raw;
        $marital_status = ensureListOption('marital', $marital_status);
    }

    // PID-19: SSN (may arrive as digits-only "123456789" or with dashes "123-45-6789")
    $ss_raw = mllp_hl7_decode($pid[19] ?? '');
    $ss = adt_normalize_ssn($ss_raw);

    // PID-22: Ethnicity
    $ethnicity = mllp_hl7_decode(explode($d2, $pid[22] ?? '')[0]);
    $ethnicity = ensureListOption('ethnicity', $ethnicity);

    // PID-29: Patient Death Date/Time (YYYYMMDD or YYYYMMDDHHmmss)
    $deceased_date_raw = $pid[29] ?? '';
    $deceased_date = '';
    if (strlen($deceased_date_raw) >= 8 && ctype_digit(substr($deceased_date_raw, 0, 8))) {
        $deceased_date = substr($deceased_date_raw, 0, 4) . '-' . substr($deceased_date_raw, 4, 2) . '-' . substr($deceased_date_raw, 6, 2);
        if (strlen($deceased_date_raw) >= 14) {
            $deceased_date .= ' ' . substr($deceased_date_raw, 8, 2) . ':' . substr($deceased_date_raw, 10, 2) . ':' . substr($deceased_date_raw, 12, 2);
        }
    }

    // PID-30: Patient Death Indicator (Y/N) — fallback if no death date
    $deceased_indicator = strtoupper(trim($pid[30] ?? ''));
    if ($deceased_indicator === 'Y' && empty($deceased_date)) {
        $deceased_date = date('Y-m-d');
    }

    // PID-40: Sexual Orientation (code^description — store description if present)
    $pid40_parts = explode($d2, $pid[40] ?? '');
    $sexual_orientation = mllp_hl7_decode($pid40_parts[1] ?? '');
    if (empty($sexual_orientation)) {
        $sexual_orientation = mllp_hl7_decode($pid40_parts[0] ?? '');
    }
    $sexual_orientation = ensureListOption('sexual_orientation', $sexual_orientation);

    // PID-41: Gender Identity (code^description — store description if present)
    $pid41_parts = explode($d2, $pid[41] ?? '');
    $gender_identity = mllp_hl7_decode($pid41_parts[1] ?? '');
    if (empty($gender_identity)) {
        $gender_identity = mllp_hl7_decode($pid41_parts[0] ?? '');
    }
    $gender_identity = ensureListOption('gender_identity', $gender_identity);

    return [
        'ext_pid'       => $ext_pid,
        'pubpid'        => $pubpid,
        'title'         => $title,
        'fname'         => $fname,
        'lname'         => $lname,
        'mname'         => $mname,
        'DOB'           => $dob,
        'sex'           => $sex,
        'street'        => $street,
        'street_line_2' => $street_line_2,
        'city'          => $city,
        'state'         => $state,
        'postal_code'   => $postal_code,
        'county'        => $county,
        'phone_home'    => $phone_home,
        'phone_biz'     => $phone_biz,
        'phone_cell'    => $phone_cell,
        'ss'            => $ss,
        'email'         => $email,
        'race'          => $race,
        'ethnicity'     => $ethnicity,
        'language'          => $language,
        'status'            => $marital_status,
        'deceased_date'     => $deceased_date,
        'sexual_orientation' => $sexual_orientation,
        'gender_identity'   => $gender_identity,
    ];
}

/**
 * Normalize a phone number for storage.
 *
 * Accepts both eCW digit format (5551234567) and formatted ((555)123-4567).
 * Stores as formatted for OpenEMR display: (NNN) NNN-NNNN.
 *
 * @param  string $phone  Raw phone value
 * @return string         Formatted phone or original if not 10 digits
 */
function adt_normalize_phone($phone)
{
    $digits = preg_replace('/\D/', '', $phone);
    // Handle 11-digit numbers starting with 1 (country code)
    if (strlen($digits) === 11 && $digits[0] === '1') {
        $digits = substr($digits, 1);
    }
    if (strlen($digits) === 10) {
        return '(' . substr($digits, 0, 3) . ') ' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
    }
    return $phone; // Return original if not a standard 10-digit US phone
}

/**
 * Normalize SSN for storage.
 *
 * Accepts both digit-only (123456789) and dashed (123-45-6789) format.
 * Stores with dashes for OpenEMR: NNN-NN-NNNN.
 *
 * @param  string $ss  Raw SSN value
 * @return string      Formatted SSN or original if not 9 digits
 */
function adt_normalize_ssn($ss)
{
    $digits = preg_replace('/\D/', '', $ss);
    if (strlen($digits) === 9) {
        return substr($digits, 0, 3) . '-' . substr($digits, 3, 2) . '-' . substr($digits, 5, 4);
    }
    return $ss;
}

/**
 * Ensure a value exists in the list_options table for a given list.
 *
 * Lookup priority:
 *   1. Exact option_id match
 *   2. Case-insensitive option_id match
 *   3. Case-insensitive title match (returns the existing option_id)
 *   4. Not found → auto-INSERT with sanitized option_id and original title
 *
 * @param  string $list_id  The list identifier (e.g. 'race', 'ethnicity')
 * @param  string $value    The raw value from HL7
 * @return string           The option_id to store in patient_data
 */
function ensureListOption($list_id, $value)
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    // 1. Exact option_id match
    $row = sqlQuery(
        "SELECT option_id FROM list_options WHERE list_id = ? AND option_id = ? LIMIT 1",
        [$list_id, $value]
    );
    if (!empty($row['option_id'])) {
        return $row['option_id'];
    }

    // 2. Case-insensitive option_id match
    $row = sqlQuery(
        "SELECT option_id FROM list_options WHERE list_id = ? AND LOWER(option_id) = LOWER(?) LIMIT 1",
        [$list_id, $value]
    );
    if (!empty($row['option_id'])) {
        return $row['option_id'];
    }

    // 3. Case-insensitive title match
    $row = sqlQuery(
        "SELECT option_id FROM list_options WHERE list_id = ? AND LOWER(title) = LOWER(?) LIMIT 1",
        [$list_id, $value]
    );
    if (!empty($row['option_id'])) {
        return $row['option_id'];
    }

    // 4. Not found — auto-create
    $option_id = strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $value));
    $option_id = substr($option_id, 0, 100);

    // Check for option_id collision (different list or prior sanitization clash)
    $collision = sqlQuery(
        "SELECT option_id FROM list_options WHERE list_id = ? AND option_id = ? LIMIT 1",
        [$list_id, $option_id]
    );
    if (!empty($collision['option_id'])) {
        $option_id = substr($option_id, 0, 92) . '_' . substr(md5($value), 0, 7);
    }

    // Get next sequence number
    $seqRow = sqlQuery(
        "SELECT MAX(seq) AS max_seq FROM list_options WHERE list_id = ?",
        [$list_id]
    );
    $seq = ((int)($seqRow['max_seq'] ?? 0)) + 10;

    sqlStatement(
        "INSERT INTO list_options (list_id, option_id, title, seq, activity) VALUES (?, ?, ?, ?, 1)",
        [$list_id, $option_id, $value, $seq]
    );

    EventAuditLogger::instance()->newEvent(
        "mllp_auto_create",
        "system",
        "",
        1,
        "Auto-created list option: list_id='$list_id', option_id='$option_id', title='$value'"
    );

    return $option_id;
}

/**
 * Ensure a provider exists in the users table, creating if necessary.
 *
 * Lookup priority:
 *   1. NPI match (active users only)
 *   2. Case-insensitive name match (lname exact + fname LIKE prefix)
 *   3. Not found → auto-INSERT with NPI, name, authorized=1, active=1
 *
 * @param  string $npi    Provider NPI (may be empty)
 * @param  string $lname  Last name (may be empty)
 * @param  string $fname  First name (may be empty)
 * @param  string $mname  Middle name (optional)
 * @return int            The users.id, or 0 if no identifying info provided
 */
function ensureProviderExists($npi, $lname = '', $fname = '', $mname = '')
{
    $npi = trim($npi);
    $lname = trim($lname);
    $fname = trim($fname);
    $mname = trim($mname);

    if (empty($npi) && empty($lname)) {
        return 0;
    }

    // 1. NPI lookup
    if (!empty($npi)) {
        $row = sqlQuery(
            "SELECT id FROM users WHERE npi = ? AND active = 1 LIMIT 1",
            [$npi]
        );
        if (!empty($row['id'])) {
            return (int)$row['id'];
        }
    }

    // 2. Name lookup (case-insensitive)
    if (!empty($lname)) {
        $row = [];
        if (!empty($fname)) {
            $row = sqlQuery(
                "SELECT id FROM users WHERE LOWER(lname) = LOWER(?) AND LOWER(fname) LIKE LOWER(?) AND active = 1 LIMIT 1",
                [$lname, $fname . '%']
            );
        }
        if (empty($row['id'])) {
            $row = sqlQuery(
                "SELECT id FROM users WHERE LOWER(lname) = LOWER(?) AND active = 1 LIMIT 1",
                [$lname]
            );
        }
        if (!empty($row['id'])) {
            return (int)$row['id'];
        }
    }

    // 3. Not found — auto-create
    $uuid = (new UuidRegistry(['table_name' => 'users']))->createUuid();
    $info = "Auto-created from HL7 on " . date('Y-m-d');

    $new_id = sqlInsert(
        "INSERT INTO users SET uuid = ?, fname = ?, lname = ?, mname = ?, npi = ?, " .
        "authorized = 1, active = 1, calendar = 1, info = ?",
        [$uuid, $fname, $lname, $mname, $npi, $info]
    );

    $prov_display = trim("$fname $lname");
    EventAuditLogger::instance()->newEvent(
        "mllp_auto_create",
        "system",
        "",
        1,
        "Auto-created provider: id=$new_id, name='$prov_display'" .
        (!empty($npi) ? ", npi=$npi" : "")
    );

    return (int)$new_id;
}

/**
 * Ensure a facility exists in the facility table, creating if necessary.
 *
 * @param  string $name  Facility name from HL7
 * @return int           The facility.id, or 0 if name is empty
 */
function ensureFacilityExists($name)
{
    $name = trim($name);
    if (empty($name)) {
        return 0;
    }

    // Lookup by name (case-insensitive)
    $row = sqlQuery(
        "SELECT id FROM facility WHERE LOWER(name) = LOWER(?) LIMIT 1",
        [$name]
    );
    if (!empty($row['id'])) {
        return (int)$row['id'];
    }

    // Not found — auto-create
    $uuid = (new UuidRegistry(['table_name' => 'facility']))->createUuid();
    $info = "Auto-created from HL7 on " . date('Y-m-d');

    $new_id = sqlInsert(
        "INSERT INTO facility SET uuid = ?, name = ?, service_location = 1, " .
        "billing_location = 0, info = ?",
        [$uuid, $name, $info]
    );

    EventAuditLogger::instance()->newEvent(
        "mllp_auto_create",
        "system",
        "",
        1,
        "Auto-created facility: id=$new_id, name='$name'"
    );

    return (int)$new_id;
}

/**
 * Create a new patient record from HL7 demographics.
 *
 * Stores all eCW ADT fields including email, race, ethnicity, language,
 * and marital status (patient_data.status).
 *
 * @param  array $patient  Patient data from extract_pid_demographics()
 * @return int             New patient PID, or 0 on failure
 */
function create_patient_from_hl7($patient)
{
    // Get next PID
    $pidrow = sqlQuery("SELECT MAX(pid) + 1 AS next_pid FROM patient_data");
    $new_pid = max((int)($pidrow['next_pid'] ?? 1), 1);

    $uuid = (new UuidRegistry(['table_name' => 'patient_data']))->createUuid();

    $sql = "INSERT INTO patient_data SET " .
        "pid = ?, uuid = ?, pubpid = ?, title = ?, " .
        "fname = ?, lname = ?, mname = ?, " .
        "DOB = ?, sex = ?, " .
        "street = ?, street_line_2 = ?, city = ?, state = ?, postal_code = ?, county = ?, " .
        "phone_home = ?, phone_biz = ?, phone_cell = ?, ss = ?, " .
        "email = ?, race = ?, ethnicity = ?, language = ?, status = ?, " .
        "deceased_date = ?, sexual_orientation = ?, gender_identity = ?, " .
        "date = NOW(), regdate = NOW()";

    sqlInsert($sql, [
        $new_pid,
        $uuid,
        !empty($patient['pubpid']) ? $patient['pubpid'] : $new_pid,
        $patient['title'] ?? '',
        $patient['fname'],
        $patient['lname'],
        $patient['mname'],
        $patient['DOB'],
        $patient['sex'],
        $patient['street'],
        $patient['street_line_2'] ?? '',
        $patient['city'],
        $patient['state'],
        $patient['postal_code'],
        $patient['county'] ?? '',
        $patient['phone_home'],
        $patient['phone_biz'],
        $patient['phone_cell'] ?? '',
        $patient['ss'],
        $patient['email'] ?? '',
        $patient['race'] ?? '',
        $patient['ethnicity'] ?? '',
        $patient['language'] ?? '',
        $patient['status'] ?? '',
        !empty($patient['deceased_date']) ? $patient['deceased_date'] : null,
        $patient['sexual_orientation'] ?? '',
        $patient['gender_identity'] ?? '',
    ]);

    return $new_pid;
}

// ══════════════════════════════════════════════════════════════════════════════
// NK1 / GT1 / IN1 Segment Parsers (eCW ADT)
// ══════════════════════════════════════════════════════════════════════════════

/**
 * Extract guardian and emergency contact data from an NK1 segment.
 *
 * eCW sends NK1 in a non-standard layout — address fields are spread across
 * NK1-3 through NK1-7 instead of using the standard XAD composite in NK1-4:
 *   NK1-3: Name^Name^Street  (components 1=last, 2=first, 3=street)
 *   NK1-4: Street line 2
 *   NK1-5: City
 *   NK1-6: State
 *   NK1-7: Postal code
 *   NK1-8: Home phone
 *   NK1-9: Work phone
 *   NK1-12: Relationship text
 *   NK1-15: Administrative Sex (M/F)
 *
 * @param  array  $nk1  NK1 segment fields
 * @param  string $d2   Component delimiter (^)
 * @return array        Guardian/contact data keyed by patient_data column names
 */
function extract_nk1_data($nk1, $d2)
{
    $name_parts = explode($d2, $nk1[3] ?? '');
    $last_name  = mllp_hl7_decode($name_parts[0] ?? '');
    $first_name = mllp_hl7_decode($name_parts[1] ?? '');
    $street     = mllp_hl7_decode($name_parts[2] ?? '');

    if (empty($last_name) && empty($first_name)) {
        return [];
    }

    $street_line_2 = mllp_hl7_decode($nk1[4] ?? '');
    $city          = mllp_hl7_decode($nk1[5] ?? '');
    $state         = mllp_hl7_decode($nk1[6] ?? '');
    $postal_code   = mllp_hl7_decode($nk1[7] ?? '');
    $phone_home    = adt_normalize_phone(mllp_hl7_decode($nk1[8] ?? ''));
    $phone_work    = adt_normalize_phone(mllp_hl7_decode($nk1[9] ?? ''));
    $relationship  = mllp_hl7_decode($nk1[12] ?? '');

    // NK1-15: Administrative Sex (M/F)
    $sex_raw = strtoupper(trim($nk1[15] ?? ''));
    $nk1_sex = '';
    if ($sex_raw === 'M' || $sex_raw === 'MALE') {
        $nk1_sex = 'Male';
    } elseif ($sex_raw === 'F' || $sex_raw === 'FEMALE') {
        $nk1_sex = 'Female';
    }

    // Combine street + street_line_2 into guardianaddress
    $full_address = $street;
    if (!empty($street_line_2)) {
        $full_address .= (!empty($full_address) ? ', ' : '') . $street_line_2;
    }

    // Build guardian name as "First Last"
    $guardian_name = trim("$first_name $last_name");

    $data = [];
    if (!empty($guardian_name)) {
        $data['guardiansname'] = $guardian_name;
    }
    if (!empty($relationship)) {
        $data['guardianrelationship'] = $relationship;
        $data['contact_relationship'] = $relationship;
    }
    if (!empty($full_address)) {
        $data['guardianaddress'] = $full_address;
    }
    if (!empty($city)) {
        $data['guardiancity'] = $city;
    }
    if (!empty($state)) {
        $data['guardianstate'] = $state;
    }
    if (!empty($postal_code)) {
        $data['guardianpostalcode'] = $postal_code;
    }
    if (!empty($phone_home)) {
        $data['guardianphone'] = $phone_home;
        $data['phone_contact'] = $phone_home;
    }
    if (!empty($phone_work)) {
        $data['guardianworkphone'] = $phone_work;
    }
    if (!empty($nk1_sex)) {
        $data['guardiansex'] = $nk1_sex;
    }

    return $data;
}

/**
 * Extract fallback guardian data from a GT1 (Guarantor) segment.
 *
 * Only used when NK1 is absent. If GT1-11 is "Self", the patient is their
 * own guarantor and no separate guardian record is needed — returns empty array.
 *
 * GT1 layout (eCW format):
 *   GT1-3:  Guarantor Name (Last^First)
 *   GT1-5:  Address (Street^^City^State^ZIP) — standard XAD composite
 *   GT1-6:  Home phone
 *   GT1-7:  Business phone
 *   GT1-9:  Sex (M/F)
 *   GT1-11: Relationship (e.g. "Self", "Parent")
 *
 * @param  array  $gt1  GT1 segment fields
 * @param  string $d2   Component delimiter (^)
 * @return array        Guardian data keyed by patient_data column names, empty if "Self"
 */
function extract_gt1_data($gt1, $d2)
{
    // GT1-11: Relationship — if "Self", skip
    $relationship = mllp_hl7_decode($gt1[11] ?? '');
    if (strcasecmp($relationship, 'Self') === 0) {
        return [];
    }

    // GT1-3: Guarantor Name (Last^First)
    $name_parts = explode($d2, $gt1[3] ?? '');
    $last_name  = mllp_hl7_decode($name_parts[0] ?? '');
    $first_name = mllp_hl7_decode($name_parts[1] ?? '');

    if (empty($last_name) && empty($first_name)) {
        return [];
    }

    // GT1-5: Address (Street^^City^State^ZIP)
    $addr_parts  = explode($d2, $gt1[5] ?? '');
    $street      = mllp_hl7_decode($addr_parts[0] ?? '');
    $city        = mllp_hl7_decode($addr_parts[2] ?? '');
    $state       = mllp_hl7_decode($addr_parts[3] ?? '');
    $postal_code = mllp_hl7_decode($addr_parts[4] ?? '');

    // GT1-6: Home phone
    $phone = adt_normalize_phone(mllp_hl7_decode($gt1[6] ?? ''));

    // GT1-7: Business phone
    $phone_work = adt_normalize_phone(mllp_hl7_decode($gt1[7] ?? ''));

    // GT1-9: Sex
    $sex_raw = strtoupper(trim($gt1[9] ?? ''));
    $sex = '';
    if ($sex_raw === 'M' || $sex_raw === 'MALE') {
        $sex = 'Male';
    } elseif ($sex_raw === 'F' || $sex_raw === 'FEMALE') {
        $sex = 'Female';
    }

    $guardian_name = trim("$first_name $last_name");

    $data = [];
    if (!empty($guardian_name)) {
        $data['guardiansname'] = $guardian_name;
    }
    if (!empty($relationship)) {
        $data['guardianrelationship'] = $relationship;
        $data['contact_relationship'] = $relationship;
    }
    if (!empty($street)) {
        $data['guardianaddress'] = $street;
    }
    if (!empty($city)) {
        $data['guardiancity'] = $city;
    }
    if (!empty($state)) {
        $data['guardianstate'] = $state;
    }
    if (!empty($postal_code)) {
        $data['guardianpostalcode'] = $postal_code;
    }
    if (!empty($phone)) {
        $data['guardianphone'] = $phone;
        $data['phone_contact'] = $phone;
    }
    if (!empty($phone_work)) {
        $data['guardianworkphone'] = $phone_work;
    }
    if (!empty($sex)) {
        $data['guardiansex'] = $sex;
    }

    return $data;
}

/**
 * Extract insurance data from an IN1 segment.
 *
 * IN1 layout (eCW format):
 *   IN1-1:  Set ID (1=primary, 2=secondary, 3=tertiary)
 *   IN1-4:  Insurance company name
 *   IN1-5:  Company address (Street^Street2^City^State^ZIP)
 *   IN1-8:  Group number
 *   IN1-9:  Group name / Plan name
 *   IN1-12: Plan effective date (YYYYMMDD or MM/DD/YYYY)
 *   IN1-13: Plan expiration date (YYYYMMDD or MM/DD/YYYY)
 *   IN1-16: Subscriber name (Last^First^Middle)
 *   IN1-17: Subscriber relationship to patient
 *   IN1-18: Subscriber DOB (MM/DD/YYYY or YYYYMMDD)
 *   IN1-19: Subscriber address (Street^Street2^City^State^ZIP)
 *   IN1-36: Policy number
 *   IN1-43: Subscriber sex (M/F)
 *
 * @param  array  $in1  IN1 segment fields
 * @param  string $d2   Component delimiter (^)
 * @return array        Insurance data with 'set_id', 'company_*', 'subscriber_*', 'policy_number'
 */
function extract_in1_insurance($in1, $d2)
{
    $set_id = (int)($in1[1] ?? 0);
    if ($set_id < 1 || $set_id > 3) {
        return [];
    }

    // IN1-3: Insurance Company ID (eCW's external insurance mnemonic)
    $ecw_company_id = trim(mllp_hl7_decode($in1[3] ?? ''));

    // IN1-4: Insurance company name
    $company_name = mllp_hl7_decode(explode($d2, $in1[4] ?? '')[0]);
    if (empty($company_name)) {
        return [];
    }

    // IN1-5: Company address
    $co_addr = explode($d2, $in1[5] ?? '');
    $company_street  = mllp_hl7_decode($co_addr[0] ?? '');
    $company_street2 = mllp_hl7_decode($co_addr[1] ?? '');
    $company_city    = mllp_hl7_decode($co_addr[2] ?? '');
    $company_state   = mllp_hl7_decode($co_addr[3] ?? '');
    $company_zip     = mllp_hl7_decode($co_addr[4] ?? '');

    // Combine company street lines
    $company_address = $company_street;
    if (!empty($company_street2)) {
        $company_address .= (!empty($company_address) ? ', ' : '') . $company_street2;
    }

    // IN1-8: Group Number
    $group_number = mllp_hl7_decode($in1[8] ?? '');

    // IN1-9: Group Name → plan_name
    $plan_name = mllp_hl7_decode($in1[9] ?? '');

    // IN1-12: Plan Effective Date (YYYYMMDD or MM/DD/YYYY)
    $eff_date_raw = mllp_hl7_decode($in1[12] ?? '');
    $effective_date = '';
    if (!empty($eff_date_raw)) {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $eff_date_raw, $m)) {
            $effective_date = $m[3] . '-' . $m[1] . '-' . $m[2];
        } elseif (strlen($eff_date_raw) >= 8 && ctype_digit(substr($eff_date_raw, 0, 8))) {
            $effective_date = substr($eff_date_raw, 0, 4) . '-' . substr($eff_date_raw, 4, 2) . '-' . substr($eff_date_raw, 6, 2);
        }
    }

    // IN1-13: Plan Expiration Date (YYYYMMDD or MM/DD/YYYY)
    $exp_date_raw = mllp_hl7_decode($in1[13] ?? '');
    $effective_date_end = '';
    if (!empty($exp_date_raw)) {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $exp_date_raw, $m)) {
            $effective_date_end = $m[3] . '-' . $m[1] . '-' . $m[2];
        } elseif (strlen($exp_date_raw) >= 8 && ctype_digit(substr($exp_date_raw, 0, 8))) {
            $effective_date_end = substr($exp_date_raw, 0, 4) . '-' . substr($exp_date_raw, 4, 2) . '-' . substr($exp_date_raw, 6, 2);
        }
    }

    // IN1-16: Subscriber name (Last^First^Middle)
    $sub_name = explode($d2, $in1[16] ?? '');
    $subscriber_lname = mllp_hl7_decode($sub_name[0] ?? '');
    $subscriber_fname = mllp_hl7_decode($sub_name[1] ?? '');
    $subscriber_mname = mllp_hl7_decode($sub_name[2] ?? '');

    // IN1-17: Subscriber relationship
    // eCW sends text values ("Self", "Spouse", etc.) but OpenEMR's sub_relation
    // list expects lowercase option_ids: "self", "spouse", "child", "other".
    $sub_rel_raw = strtolower(trim(mllp_hl7_decode($in1[17] ?? '')));
    $relationship_map = [
        'self'    => 'self',
        'spouse'  => 'spouse',
        'child'   => 'child',
        'mother'  => 'other',
        'father'  => 'other',
        'parent'  => 'other',
        'sibling' => 'other',
        'other'   => 'other',
        ''        => '',
    ];
    $subscriber_relationship = $relationship_map[$sub_rel_raw] ?? 'other';

    // IN1-18: Subscriber DOB (may be MM/DD/YYYY or YYYYMMDD)
    $sub_dob_raw = mllp_hl7_decode($in1[18] ?? '');
    $subscriber_DOB = '';
    if (!empty($sub_dob_raw)) {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $sub_dob_raw, $m)) {
            $subscriber_DOB = $m[3] . '-' . $m[1] . '-' . $m[2];
        } elseif (strlen($sub_dob_raw) >= 8 && ctype_digit(substr($sub_dob_raw, 0, 8))) {
            $subscriber_DOB = substr($sub_dob_raw, 0, 4) . '-' . substr($sub_dob_raw, 4, 2) . '-' . substr($sub_dob_raw, 6, 2);
        }
    }

    // IN1-19: Subscriber address
    $sub_addr = explode($d2, $in1[19] ?? '');
    $subscriber_street      = mllp_hl7_decode($sub_addr[0] ?? '');
    $subscriber_street2     = mllp_hl7_decode($sub_addr[1] ?? '');
    $subscriber_city        = mllp_hl7_decode($sub_addr[2] ?? '');
    $subscriber_state       = mllp_hl7_decode($sub_addr[3] ?? '');
    $subscriber_postal_code = mllp_hl7_decode($sub_addr[4] ?? '');

    // IN1-15: eCW Plan Type (CI=Commercial, HM=HMO, MB=Medicare Part B, MC=Medicaid, ...).
    // OpenEMR's insurance_data.policy_type is a DIFFERENT code set — the 837p Medicare
    // secondary-payer codes ('', '12'..'47') listed in OpenEMR\Billing\InsurancePolicyTypes.
    // Storing eCW's code (or a text label like "commercial") makes the value unresolvable in
    // the insurance UI and sends garbage back out on the next ADT, so only map the eCW plan
    // types that have a genuine OpenEMR equivalent and leave the rest blank.
    $plan_type_raw = strtoupper(trim($in1[15] ?? ''));
    $policy_type_map = [
        'WC' => '15',   // Workers' Compensation
        'OF' => '16',   // Public Health Service or other federal agency
        'VA' => '42',   // Veteran's Administration
    ];
    $policy_type = $policy_type_map[$plan_type_raw] ?? '';

    // IN1-36: Policy number
    $policy_number = mllp_hl7_decode($in1[36] ?? '');

    // IN1-43: Insured's Administrative Sex (M/F)
    $sub_sex_raw = strtoupper(trim($in1[43] ?? ''));
    $subscriber_sex = '';
    if ($sub_sex_raw === 'M' || $sub_sex_raw === 'MALE') {
        $subscriber_sex = 'Male';
    } elseif ($sub_sex_raw === 'F' || $sub_sex_raw === 'FEMALE') {
        $subscriber_sex = 'Female';
    }

    return [
        'set_id'                    => $set_id,
        'ecw_company_id'            => $ecw_company_id,
        'company_name'              => $company_name,
        'company_address'           => $company_address,
        'company_city'              => $company_city,
        'company_state'             => $company_state,
        'company_zip'               => $company_zip,
        'group_number'              => $group_number,
        'plan_name'                 => $plan_name,
        'effective_date'            => $effective_date,
        'effective_date_end'        => $effective_date_end,
        'subscriber_lname'          => $subscriber_lname,
        'subscriber_mname'          => $subscriber_mname,
        'subscriber_fname'          => $subscriber_fname,
        'subscriber_relationship'   => $subscriber_relationship,
        'subscriber_DOB'            => $subscriber_DOB,
        'subscriber_street'         => $subscriber_street,
        'subscriber_street_line_2'  => $subscriber_street2,
        'subscriber_city'           => $subscriber_city,
        'subscriber_state'          => $subscriber_state,
        'subscriber_postal_code'    => $subscriber_postal_code,
        'subscriber_sex'            => $subscriber_sex,
        'policy_number'             => $policy_number,
        'policy_type'               => $policy_type,
    ];
}

/**
 * Store parsed IN1 insurance data for a patient.
 *
 * Looks up or creates the insurance company, then creates or updates the
 * insurance_data record using OpenEMR's built-in functions from patient.inc.php.
 *
 * @param  int   $pid       Patient PID
 * @param  array $ins_data  Insurance data from extract_in1_insurance()
 */
function store_hl7_insurance($pid, $ins_data)
{
    // Map set ID → type string
    $type_map = [1 => 'primary', 2 => 'secondary', 3 => 'tertiary'];
    $type = $type_map[$ins_data['set_id']] ?? 'primary';

    // ── Step 1: Look up or create insurance company ──
    // insurance_companies.id is NOT auto-increment — must use generate_id()
    $company_id = 0;
    $co_row = sqlQuery(
        "SELECT id FROM insurance_companies WHERE LOWER(name) = LOWER(?) AND inactive != 1 LIMIT 1",
        [$ins_data['company_name']]
    );
    $ecw_cms_id = $ins_data['ecw_company_id'] ?? '';

    if ($co_row !== false && $co_row['id'] !== null) {
        $company_id = (int)$co_row['id'];
        // Update cms_id from eCW if we received one and company doesn't already have it
        if (!empty($ecw_cms_id)) {
            sqlStatement(
                "UPDATE insurance_companies SET cms_id = ? WHERE id = ? AND (cms_id IS NULL OR cms_id = '')",
                [$ecw_cms_id, $company_id]
            );
        }
    } else {
        $company_id = generate_id();
        sqlStatement(
            "INSERT INTO insurance_companies SET id = ?, name = ?, attn = '', cms_id = ?, " .
            "ins_type_code = 0, x12_receiver_id = '', x12_default_partner_id = 0, " .
            "inactive = 0",
            [$company_id, $ins_data['company_name'], $ecw_cms_id]
        );

        if (!empty($ins_data['company_address']) || !empty($ins_data['company_city'])) {
            sqlStatement(
                "INSERT INTO addresses SET line1 = ?, city = ?, state = ?, zip = ?, foreign_id = ?",
                [
                    $ins_data['company_address'],
                    $ins_data['company_city'],
                    $ins_data['company_state'],
                    $ins_data['company_zip'],
                    $company_id,
                ]
            );
        }
    }

    // ── Step 2: Check for existing insurance record ──
    $existing = sqlQuery(
        "SELECT id FROM insurance_data WHERE pid = ? AND type = ? ORDER BY date DESC LIMIT 1",
        [$pid, $type]
    );

    if (!empty($existing['id'])) {
        // ── Step 3a: Update existing record ──
        // Use direct SQL to avoid any column-validation issues with updateInsuranceData()
        $sets = [];
        $binds = [];
        $field_map = [
            'provider'                 => $company_id,
            'policy_number'            => $ins_data['policy_number'],
            'subscriber_lname'         => $ins_data['subscriber_lname'],
            'subscriber_fname'         => $ins_data['subscriber_fname'],
            'subscriber_relationship'  => $ins_data['subscriber_relationship'],
            'subscriber_street'        => $ins_data['subscriber_street'],
            'subscriber_city'          => $ins_data['subscriber_city'],
            'subscriber_state'         => $ins_data['subscriber_state'],
            'subscriber_postal_code'   => $ins_data['subscriber_postal_code'],
            'policy_type'              => $ins_data['policy_type'],
        ];
        if (!empty($ins_data['subscriber_DOB'])) {
            $field_map['subscriber_DOB'] = $ins_data['subscriber_DOB'];
        }
        if (!empty($ins_data['effective_date'])) {
            $field_map['date'] = $ins_data['effective_date'];
        }
        // Only include columns that actually exist in the table
        $existing_cols = sqlListFields('insurance_data');
        foreach ($field_map as $col => $val) {
            if ($val !== '' && $val !== null && in_array($col, $existing_cols)) {
                $sets[] = "`$col` = ?";
                $binds[] = $val;
            }
        }
        // These columns may or may not exist depending on SQL patches
        $optional_fields = [
            'group_number'            => $ins_data['group_number'],
            'plan_name'               => $ins_data['plan_name'],
            'subscriber_mname'        => $ins_data['subscriber_mname'],
            'subscriber_sex'          => $ins_data['subscriber_sex'],
            'subscriber_street_line_2' => $ins_data['subscriber_street_line_2'],
            'date_end'                => !empty($ins_data['effective_date_end']) ? $ins_data['effective_date_end'] : null,
        ];
        foreach ($optional_fields as $col => $val) {
            if ($val !== '' && $val !== null && in_array($col, $existing_cols)) {
                $sets[] = "`$col` = ?";
                $binds[] = $val;
            }
        }
        if (!empty($sets)) {
            $binds[] = $existing['id'];
            sqlStatement(
                "UPDATE insurance_data SET " . implode(', ', $sets) . " WHERE id = ?",
                $binds
            );
        }
    } else {
        // ── Step 3b: Insert new record ──
        // Use direct SQL INSERT with only columns that exist in the table
        $existing_cols = sqlListFields('insurance_data');
        $cols = [];
        $placeholders = [];
        $binds = [];

        $core_fields = [
            'type'                     => $type,
            'provider'                 => $company_id,
            'pid'                      => $pid,
            'policy_number'            => $ins_data['policy_number'],
            'subscriber_lname'         => $ins_data['subscriber_lname'],
            'subscriber_fname'         => $ins_data['subscriber_fname'],
            'subscriber_relationship'  => $ins_data['subscriber_relationship'],
            'subscriber_ss'            => '',
            'subscriber_DOB'           => !empty($ins_data['subscriber_DOB']) ? $ins_data['subscriber_DOB'] : null,
            'subscriber_street'        => $ins_data['subscriber_street'],
            'subscriber_postal_code'   => $ins_data['subscriber_postal_code'],
            'subscriber_city'          => $ins_data['subscriber_city'],
            'subscriber_state'         => $ins_data['subscriber_state'],
            'subscriber_country'       => '',
            'subscriber_phone'         => '',
            'subscriber_employer'      => '',
            'copay'                    => '',
            'date'                     => !empty($ins_data['effective_date']) ? $ins_data['effective_date'] : null,
            'accept_assignment'        => 'TRUE',
            'policy_type'              => $ins_data['policy_type'] ?? '',
            'group_number'             => $ins_data['group_number'],
            'plan_name'                => $ins_data['plan_name'],
            'subscriber_mname'         => $ins_data['subscriber_mname'],
            'subscriber_sex'           => $ins_data['subscriber_sex'],
            'subscriber_street_line_2' => $ins_data['subscriber_street_line_2'],
            'date_end'                 => !empty($ins_data['effective_date_end']) ? $ins_data['effective_date_end'] : null,
        ];

        foreach ($core_fields as $col => $val) {
            if (in_array($col, $existing_cols)) {
                $cols[] = "`$col`";
                $placeholders[] = '?';
                $binds[] = $val;
            }
        }

        if (!empty($cols)) {
            sqlInsert(
                "INSERT INTO insurance_data (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $placeholders) . ")",
                $binds
            );
        }
    }

    EventAuditLogger::instance()->newEvent(
        "mllp_adt_receive",
        "system",
        "",
        1,
        "ADT IN1 stored - $type insurance for PID: $pid, company: {$ins_data['company_name']}" .
        (!empty($ins_data['policy_number']) ? ", policy: {$ins_data['policy_number']}" : "")
    );
}

/**
 * Extract primary care provider from a PD1 segment.
 *
 * PD1 layout (eCW format):
 *   PD1-4: Primary Care Provider (NPI^Last^First^MI^Prefix^Suffix^Degree)
 *
 * Looks up the provider by NPI in the users table and returns the internal
 * provider ID for storing in patient_data.providerID.
 *
 * @param  array  $pd1  PD1 segment fields
 * @param  string $d2   Component delimiter (^)
 * @return array        ['providerID' => int] or empty array if no match
 */
function extract_pd1_data($pd1, $d2)
{
    // PD1-4: Primary Care Provider Name & ID (NPI^Last^First^MI^Prefix^Suffix^Degree)
    $prov_parts = explode($d2, $pd1[4] ?? '');
    $prov_npi   = trim($prov_parts[0] ?? '');
    $prov_lname = trim($prov_parts[1] ?? '');
    $prov_fname = trim($prov_parts[2] ?? '');
    $prov_mname = trim($prov_parts[3] ?? '');

    $provrow_id = ensureProviderExists($prov_npi, $prov_lname, $prov_fname, $prov_mname);
    if ($provrow_id > 0) {
        return ['providerID' => $provrow_id];
    }

    return [];
}

/**
 * Extract provider and facility from a PV1 segment for ADT processing.
 *
 * PV1 layout (eCW format):
 *   PV1-3:  Assigned Patient Location (id^name — facility)
 *   PV1-7:  Attending Doctor (NPI^Last^First^MI^Prefix^Suffix^Degree)
 *   PV1-8:  Referring Doctor (NPI^Last^First^MI^Prefix^Suffix^Degree)
 *
 * Returns column→value pairs for patient_data:
 *   providerID     → from PV1-7 (attending doctor)
 *   ref_providerID → from PV1-8 (referring doctor)
 *   care_team_facility → from PV1-3 (facility)
 *
 * Auto-creates providers/facilities via ensureProviderExists/ensureFacilityExists
 * if they don't exist in the database.
 *
 * @param  array  $pv1  PV1 segment fields
 * @param  string $d2   Component delimiter (^)
 * @return array        Column→value pairs for patient_data update, or empty
 */
function extract_pv1_provider_facility($pv1, $d2)
{
    $updates = [];

    // PV1-7: Attending Doctor → patient_data.providerID
    $att_parts = explode($d2, $pv1[7] ?? '');
    $att_npi   = trim($att_parts[0] ?? '');
    $att_lname = trim($att_parts[1] ?? '');
    $att_fname = trim($att_parts[2] ?? '');
    $att_mname = trim($att_parts[3] ?? '');
    if (!empty($att_npi) || !empty($att_lname)) {
        $att_id = ensureProviderExists($att_npi, $att_lname, $att_fname, $att_mname);
        if ($att_id > 0) {
            $updates['providerID'] = $att_id;
        }
    }

    // PV1-8: Referring Doctor → patient_data.ref_providerID
    $ref_parts = explode($d2, $pv1[8] ?? '');
    $ref_npi   = trim($ref_parts[0] ?? '');
    $ref_lname = trim($ref_parts[1] ?? '');
    $ref_fname = trim($ref_parts[2] ?? '');
    $ref_mname = trim($ref_parts[3] ?? '');
    if (!empty($ref_npi) || !empty($ref_lname)) {
        $ref_id = ensureProviderExists($ref_npi, $ref_lname, $ref_fname, $ref_mname);
        if ($ref_id > 0) {
            $updates['ref_providerID'] = $ref_id;
        }
    }

    // PV1-3: Assigned Patient Location → patient_data.care_team_facility
    // eCW format: id^name — stored as pipe-separated facility IDs in patient_data
    $loc_parts     = explode($d2, $pv1[3] ?? '');
    $facility_name = trim($loc_parts[1] ?? '');
    if (empty($facility_name)) {
        // Some systems put the name in the first component
        $facility_name = trim($loc_parts[0] ?? '');
    }
    if (!empty($facility_name)) {
        $fac_id = ensureFacilityExists($facility_name);
        if ($fac_id > 0) {
            $updates['care_team_facility'] = (string)$fac_id;
        }
    }

    return $updates;
}

// ══════════════════════════════════════════════════════════════════════════════
// SIU Handler — Appointment Scheduling (S12/S13/S15)
// ══════════════════════════════════════════════════════════════════════════════

/**
 * Process an inbound SIU^S12/S13/S15 message.
 *
 * S12 = New appointment
 * S13 = Modify appointment
 * S15 = Cancel appointment
 *
 * @param  string $hl7  Raw HL7 SIU message
 * @return string       Empty on success, error message on failure
 */
function receive_hl7_siu($hl7)
{
    $GLOBALS['_siu_receiving_in_progress'] = true;

    try {
        $parsed = parse_hl7_segments($hl7);
        $segments = $parsed['segments'];
        $d2 = $parsed['d2'];

        if (empty($segments['MSH']) || empty($segments['PID'])) {
            return 'SIU message missing required MSH or PID segment';
        }

        $msh = $segments['MSH'][0];

        // Determine event type (S12, S13, S15)
        $msg_type = $msh[8] ?? '';
        $event_type = '';
        if (!empty($segments['SCH'])) {
            // SCH segment present
        }
        $parts = explode($d2, $msg_type);
        $event_type = $parts[1] ?? 'S12';

        // Extract patient from PID
        $pid_seg = $segments['PID'][0];
        $patient = extract_pid_demographics($pid_seg, $d2);

        // ── Patient Matching (pubpid-first, then SSN/name/DOB/sex, then pid fallback) ──
        $patient_id = 0;

        // Priority 1: Match by pubpid (eCW Account Number from PID-2)
        if (!empty($patient['pubpid'])) {
            $pubpid_row = sqlQuery(
                "SELECT pid FROM patient_data WHERE pubpid = ? LIMIT 1",
                [$patient['pubpid']]
            );
            if (!empty($pubpid_row['pid'])) {
                $patient_id = (int)$pubpid_row['pid'];
            }
        }

        // Priority 2: Match by SSN + name + DOB + sex (existing match_patient function)
        if ($patient_id === 0) {
            require_once($GLOBALS['srcdir'] . '/../interface/orders/receive_hl7_results.inc.php');
            $ptarr = [
                'ss'    => $patient['ss'],
                'fname' => $patient['fname'],
                'lname' => $patient['lname'],
                'DOB'   => $patient['DOB'],
                'sex'   => $patient['sex'],
            ];
            $patient_id = match_patient($ptarr);
        }

        // Priority 3: Try PID-3 as internal pid (fallback)
        if ($patient_id <= 0 && !empty($patient['ext_pid'])) {
            $ext_row = sqlQuery(
                "SELECT pid FROM patient_data WHERE pid = ? LIMIT 1",
                [$patient['ext_pid']]
            );
            if (!empty($ext_row['pid'])) {
                $patient_id = (int)$ext_row['pid'];
            }
        }

        if ($patient_id <= 0) {
            return "SIU: Cannot find matching patient ({$patient['lname']}, {$patient['fname']})";
        }

        // Extract appointment data from SCH segment
        $sch = $segments['SCH'][0] ?? null;
        $ecw_appt_id = '';
        $reason = '';
        $duration_sec = 900; // default 15 min
        $event_date = date('Y-m-d');
        $start_time = '09:00:00';
        $end_time = '09:15:00';
        $appt_status = '-'; // default: pending

        $appt_reason = '';
        if ($sch) {
            // SCH-1: Placer Appointment ID — extract first component only (e.g. "257424^^" → "257424")
            $ecw_appt_id = explode($d2, $sch[1] ?? '')[0];

            // SCH-7: Appointment Reason (e.g. "1 month f/u") — separate from visit type
            $appt_reason = trim(mllp_hl7_decode($sch[7] ?? ''));

            // SCH-8: Appointment Type / Visit Type (e.g. "Follow-up", "**New Pt").
            // Extract first component only (before ^). Prefixes (**, *, ., _) are part
            // of the actual visit type code and must be preserved for category matching.
            $appt_type_raw = explode($d2, $sch[8] ?? '')[0];
            $reason        = trim(mllp_hl7_decode($appt_type_raw));

            // SCH-11: Timing — eCW sends compact startDT^endDT (YYYYMMDDHHMMSS^YYYYMMDDHHMMSS)
            // Original code read SCH[11] correctly but parsed wrong format (standard HL7 TQ
            // uses ^^duration^start^end; eCW sends just start^end at components [0] and [1]).
            $timing_parts = explode($d2, $sch[11] ?? '');
            $start_dt = $timing_parts[0] ?? '';
            $end_dt   = $timing_parts[1] ?? '';
            if (!empty($start_dt) && strlen($start_dt) >= 8) {
                $event_date = substr($start_dt, 0, 4) . '-' . substr($start_dt, 4, 2) . '-' . substr($start_dt, 6, 2);
                if (strlen($start_dt) >= 12) {
                    $start_time = substr($start_dt, 8, 2) . ':' . substr($start_dt, 10, 2) . ':00';
                }
            }
            if (!empty($end_dt) && strlen($end_dt) >= 12) {
                $end_time = substr($end_dt, 8, 2) . ':' . substr($end_dt, 10, 2) . ':00';
                $end_ts   = strtotime($event_date . ' ' . $end_time);
                $start_ts = strtotime($event_date . ' ' . $start_time);
                if ($end_ts > $start_ts) {
                    $duration_sec = $end_ts - $start_ts;
                }
            } else {
                $end_ts   = strtotime($event_date . ' ' . $start_time) + $duration_sec;
                $end_time = date('H:i:s', $end_ts);
            }

            // Status is the last meaningful field in SCH — position varies by eCW message type,
            // so scan backward from the end to find the last non-empty value.
            for ($i = count($sch) - 1; $i > 10; $i--) {
                if (($sch[$i] ?? '') !== '') {
                    $appt_status = mllp_hl7_decode($sch[$i]);
                    break;
                }
            }

            // Map eCW multi-char status codes to OpenEMR single-char apptstat codes.
            // OpenEMR stores status as a single option_id from the 'apptstat' list_options list.
            // Unmapped/unknown codes default to '-' (None) to avoid UI rendering garbage HTML.
            $ecw_status_map = [
                'PEN'        => '-',  // Pending → None (default)
                'PEND'       => '-',
                'PENDING'    => '-',
                'ARR'        => '@',  // Arrived
                'ARRIVED'    => '@',
                'CHECK'      => '@',  // Checked In
                'CHK'        => '>',  // Check Out → Checked Out (eCW spec Appendix 2.5)
                'CHECKOUT'   => '>',
                'CHECK OUT'  => '>',
                'COMP'       => '>',  // Completed / Checked out
                'COM'        => '>',
                'COMPLETED'  => '>',
                'CNL'        => 'x',  // Cancelled
                'CANCEL'     => 'x',
                'CANCELLED'  => 'x',
                'CAN'        => 'x',
                'CANC'       => 'x',  // eCW spec Appendix 2.5
                'NS'         => '?',  // No Show
                'NSH'        => '?',
                'NOSHOW'     => '?',
                'NO SHOW'    => '?',
                'N/S'        => '?',  // eCW spec Appendix 2.5
                'R/S'        => '-',  // Rescheduled → Pending
                'RESCHEDULED' => '-',
            ];
            // Check if the raw eCW code exists directly in this OpenEMR instance's apptstat
            // list_options (e.g. a custom PEN/ARR list). If so, use it as-is so the status
            // round-trips correctly. Otherwise fall back to the symbol mapping above.
            $raw_upper = strtoupper($appt_status);
            $optCheck  = sqlQuery(
                "SELECT option_id FROM list_options WHERE list_id = 'apptstat' AND option_id = ? LIMIT 1",
                [$raw_upper]
            );
            if (!empty($optCheck['option_id'])) {
                $appt_status = $optCheck['option_id'];
            } elseif (isset($ecw_status_map[$raw_upper])) {
                $appt_status = $ecw_status_map[$raw_upper];
            } elseif (strlen($appt_status) > 1) {
                $appt_status = '-';
            }
        }

        // Match provider: AIG-3 (NPI^name), then AIP-3 (NPI^lname^fname), then PV1-7 (NPI^lname^fname).
        // eCW often sends an empty NPI component (^Buys^Philip), so fall back to name matching.
        $prov_npi    = '';
        $prov_lname  = '';
        $prov_fname  = '';

        if (!empty($segments['AIG'])) {
            $aig_parts = explode($d2, $segments['AIG'][0][3] ?? '');
            $prov_npi  = trim($aig_parts[0] ?? '');
        }
        if (!empty($segments['AIP'])) {
            $aip_parts = explode($d2, $segments['AIP'][0][3] ?? '');
            if (empty($prov_npi)) {
                $prov_npi = trim($aip_parts[0] ?? '');
            }
            $prov_lname = trim($aip_parts[1] ?? '');
            $prov_fname = trim($aip_parts[2] ?? '');
        }
        if (empty($prov_lname) && !empty($segments['PV1'])) {
            $pv1_prov = explode($d2, $segments['PV1'][0][7] ?? '');
            if (empty($prov_npi)) {
                $prov_npi = trim($pv1_prov[0] ?? '');
            }
            $prov_lname = trim($pv1_prov[1] ?? '');
            $prov_fname = trim($pv1_prov[2] ?? '');
        }

        $provider_id = ensureProviderExists($prov_npi, $prov_lname, $prov_fname);

        // Match facility from AIL-3 or PV1-3: format is "id^name" — match by name in facility table.
        $facility_id   = 0;
        $facility_name = '';
        if (!empty($segments['AIL'])) {
            $ail_loc       = explode($d2, $segments['AIL'][0][3] ?? '');
            $facility_name = trim($ail_loc[1] ?? '');
        }
        if (empty($facility_name) && !empty($segments['PV1'])) {
            $pv1_loc       = explode($d2, $segments['PV1'][0][3] ?? '');
            $facility_name = trim($pv1_loc[1] ?? '');
        }
        if (!empty($facility_name)) {
            $facility_id = ensureFacilityExists($facility_name);
        }
        if ($facility_id === 0) {
            // Fall back to default facility if no name was provided at all
            $defFac      = sqlQuery("SELECT id FROM facility ORDER BY billing_location DESC, id ASC LIMIT 1");
            $facility_id = (int)($defFac['id'] ?? 1);
        }

        // Billing facility — use the facility flagged billing_location = 1; fall back to
        // the appointment facility so pc_billing_location is never left empty.
        $billingFac          = sqlQuery("SELECT id FROM facility WHERE billing_location = 1 ORDER BY id ASC LIMIT 1");
        $billing_facility_id = !empty($billingFac['id']) ? (int)$billingFac['id'] : $facility_id;

        // Look up appointment category by name; fall back to catid=5 (Office Visit).
        $pc_catid = 5;
        if (!empty($reason)) {
            $catrow = sqlQuery(
                "SELECT pc_catid FROM openemr_postcalendar_categories WHERE LOWER(pc_catname) = LOWER(?) LIMIT 1",
                [$reason]
            );
            if (!empty($catrow['pc_catid'])) {
                $pc_catid = (int)$catrow['pc_catid'];
            }
        }
        $pc_title = !empty($reason) ? $reason : 'Office Visit';

        // Build raw eCW metadata string to preserve in hometext.
        // Provider/facility FK lookups are best-effort — original names from eCW are always
        // stored in hometext so data is never silently discarded, and the outbound SIU
        // handler can use pc_title (appointment type) to round-trip the correct value back.
        $ecw_meta_parts = [];
        $ecw_prov_display = trim("$prov_fname $prov_lname");
        if (!empty($ecw_prov_display)) {
            $ecw_meta_parts[] = $ecw_prov_display;
        }
        if (!empty($facility_name)) {
            $ecw_meta_parts[] = $facility_name;
        }
        $ecw_raw = implode(' | ', $ecw_meta_parts);

        // Handle based on event type
        if ($event_type === 'S15' || $event_type === 'S22') {
            // Cancel appointment — S22 is eCW's cancel event (alias for standard S15)
            return siu_cancel_appointment($ecw_appt_id, $patient_id);
        } elseif ($event_type === 'S13' || $event_type === 'S14') {
            // Modify — try to find and update existing appointment (S14 is eCW's alias for S13)
            return siu_update_appointment($ecw_appt_id, $patient_id, $event_date, $start_time, $end_time, $duration_sec, $reason, $provider_id, $appt_status, $pc_catid, $pc_title, $facility_id, $ecw_raw, $billing_facility_id, $appt_reason);
        } else {
            // S12 — New appointment, but check for duplicates first.
            // eCW sends a confirmation S12 back after processing our outbound S12,
            // which would create a duplicate if we blindly insert.
            // Match by eCW appointment ID or by patient + date + start time.
            $dup = null;
            if (!empty($ecw_appt_id)) {
                $dup = sqlQuery(
                    "SELECT pc_eid FROM openemr_postcalendar_events WHERE pc_pid = ? AND pc_hometext LIKE ? AND pc_apptstatus != 'x' ORDER BY pc_eid DESC LIMIT 1",
                    [$patient_id, "%[eCW:$ecw_appt_id]%"]
                );
            }
            if (empty($dup['pc_eid'])) {
                // Fallback: match by patient + date + start time, but ONLY if the
                // appointment has no eCW ID yet (i.e., it was created by OpenEMR
                // outbound and hasn't been confirmed). This prevents false matches
                // when the same patient has multiple appointments at the same time.
                $dup = sqlQuery(
                    "SELECT pc_eid FROM openemr_postcalendar_events " .
                    "WHERE pc_pid = ? AND pc_eventDate = ? AND pc_startTime = ? " .
                    "AND pc_apptstatus != 'x' AND pc_hometext NOT LIKE '%[eCW:%' " .
                    "ORDER BY pc_eid DESC LIMIT 1",
                    [$patient_id, $event_date, $start_time]
                );
            }

            if (!empty($dup['pc_eid'])) {
                // Existing appointment found — update with eCW data (confirmation of our outbound S12)
                return siu_update_appointment($ecw_appt_id, $patient_id, $event_date, $start_time, $end_time, $duration_sec, $reason, $provider_id, $appt_status, $pc_catid, $pc_title, $facility_id, $ecw_raw, $billing_facility_id, $appt_reason);
            }

            // Genuinely new appointment from eCW
            return siu_create_appointment($ecw_appt_id, $patient_id, $event_date, $start_time, $end_time, $duration_sec, $reason, $provider_id, $appt_status, $pc_catid, $pc_title, $facility_id, $ecw_raw, $billing_facility_id, $appt_reason);
        }
    } finally {
        $GLOBALS['_siu_receiving_in_progress'] = false;
    }
}

/**
 * Create a new appointment from SIU^S12 data.
 */
function siu_create_appointment($ecw_appt_id, $patient_id, $event_date, $start_time, $end_time, $duration_sec, $reason, $provider_id, $status, $pc_catid = 5, $pc_title = 'Office Visit', $facility_id = 0, $ecw_raw = '', $billing_facility_id = 0, $appt_reason = '')
{
    $uuid = (new UuidRegistry(['table_name' => 'openemr_postcalendar_events']))->createUuid();

    // Store eCW appointment ID, type, and raw eCW provider/facility names in hometext.
    // Raw names are preserved here even when FK lookups fail, so no eCW data is silently lost.
    $hometext = $reason;
    if (!empty($ecw_appt_id)) {
        $hometext = "[eCW:$ecw_appt_id] " . $reason;
    }
    if (!empty($ecw_raw)) {
        $hometext .= ' | ' . $ecw_raw;
    }

    if ($facility_id <= 0) {
        $defFac      = sqlQuery("SELECT id FROM facility ORDER BY billing_location DESC, id ASC LIMIT 1");
        $facility_id = (int)($defFac['id'] ?? 1);
    }
    if ($billing_facility_id <= 0) {
        $billing_facility_id = $facility_id;
    }

    $pc_eid = sqlInsert(
        "INSERT INTO openemr_postcalendar_events SET " .
        "uuid = ?, pc_pid = ?, pc_catid = ?, pc_title = ?, " .
        "pc_hometext = ?, pc_apptreason = ?, pc_eventDate = ?, pc_startTime = ?, pc_endTime = ?, " .
        "pc_duration = ?, pc_apptstatus = ?, pc_aid = ?, pc_facility = ?, pc_billing_location = ?, " .
        "pc_informant = 1, pc_eventstatus = 1, pc_sharing = 1",
        [
            $uuid, $patient_id, $pc_catid, $pc_title, $hometext, $appt_reason, $event_date,
            $start_time, $end_time, $duration_sec,
            $status, $provider_id, $facility_id, $billing_facility_id
        ]
    );

    EventAuditLogger::instance()->newEvent(
        "mllp_siu_receive",
        "system",
        "",
        1,
        "SIU^S12 received - Created appointment pc_eid=$pc_eid, patient=$patient_id, date=$event_date $start_time" .
        (!empty($ecw_appt_id) ? ", eCW ID=$ecw_appt_id" : "")
    );

    return '';
}

/**
 * Update an existing appointment from SIU^S13 data.
 */
function siu_update_appointment($ecw_appt_id, $patient_id, $event_date, $start_time, $end_time, $duration_sec, $reason, $provider_id, $status, $pc_catid = 5, $pc_title = 'Office Visit', $facility_id = 0, $ecw_raw = '', $billing_facility_id = 0, $appt_reason = '')
{
    $existing = null;

    // Try to find by eCW appointment ID in hometext
    if (!empty($ecw_appt_id)) {
        $existing = sqlQuery(
            "SELECT pc_eid, pc_apptstatus FROM openemr_postcalendar_events WHERE pc_pid = ? AND pc_hometext LIKE ? ORDER BY pc_eid DESC LIMIT 1",
            [$patient_id, "%[eCW:$ecw_appt_id]%"]
        );
    }

    // Fallback: find by patient + date
    if (empty($existing['pc_eid'])) {
        $existing = sqlQuery(
            "SELECT pc_eid, pc_apptstatus FROM openemr_postcalendar_events WHERE pc_pid = ? AND pc_eventDate = ? AND pc_apptstatus != 'x' ORDER BY pc_eid DESC LIMIT 1",
            [$patient_id, $event_date]
        );
    }

    if (empty($existing['pc_eid'])) {
        // No existing appointment found — create instead
        return siu_create_appointment($ecw_appt_id, $patient_id, $event_date, $start_time, $end_time, $duration_sec, $reason, $provider_id, $status, $pc_catid, $pc_title, $facility_id, $ecw_raw, $billing_facility_id, $appt_reason);
    }

    $pc_eid = $existing['pc_eid'];

    // If the appointment is cancelled locally, don't let eCW's confirmation
    // S14 (which echoes the pre-cancel state with status PEN) undo the cancel.
    if (($existing['pc_apptstatus'] ?? '') === 'x' && $status !== 'x') {
        EventAuditLogger::instance()->newEvent(
            "mllp_siu_receive",
            "system",
            "",
            1,
            "SIU^S14 received - Skipped update for cancelled appointment pc_eid=$pc_eid, patient=$patient_id" .
            (!empty($ecw_appt_id) ? ", eCW ID=$ecw_appt_id" : "")
        );
        return '';
    }
    $hometext = $reason;
    if (!empty($ecw_appt_id)) {
        $hometext = "[eCW:$ecw_appt_id] " . $reason;
    }
    if (!empty($ecw_raw)) {
        $hometext .= ' | ' . $ecw_raw;
    }

    if ($facility_id <= 0) {
        $defFac      = sqlQuery("SELECT id FROM facility ORDER BY billing_location DESC, id ASC LIMIT 1");
        $facility_id = (int)($defFac['id'] ?? 1);
    }
    if ($billing_facility_id <= 0) {
        $billing_facility_id = $facility_id;
    }

    sqlStatement(
        "UPDATE openemr_postcalendar_events SET " .
        "pc_catid = ?, pc_title = ?, pc_facility = ?, pc_billing_location = ?, " .
        "pc_eventDate = ?, pc_startTime = ?, pc_endTime = ?, pc_duration = ?, " .
        "pc_hometext = ?, pc_apptreason = ?, pc_apptstatus = ?, pc_aid = ? " .
        "WHERE pc_eid = ?",
        [$pc_catid, $pc_title, $facility_id, $billing_facility_id, $event_date, $start_time, $end_time, $duration_sec, $hometext, $appt_reason, $status, $provider_id, $pc_eid]
    );

    EventAuditLogger::instance()->newEvent(
        "mllp_siu_receive",
        "system",
        "",
        1,
        "SIU^S13 received - Updated appointment pc_eid=$pc_eid, patient=$patient_id" .
        (!empty($ecw_appt_id) ? ", eCW ID=$ecw_appt_id" : "")
    );

    return '';
}

/**
 * Cancel an appointment from SIU^S15 data.
 */
function siu_cancel_appointment($ecw_appt_id, $patient_id)
{
    if (empty($ecw_appt_id)) {
        EventAuditLogger::instance()->newEvent(
            "mllp_siu_receive",
            "system",
            "",
            0,
            "SIU^S15 received - No eCW appointment ID found, cannot cancel for patient=$patient_id"
        );
        return '';
    }

    // Cancel ALL matching appointments (handles duplicates from prior S14 bug)
    $result = sqlStatement(
        "UPDATE openemr_postcalendar_events SET pc_apptstatus = 'x' WHERE pc_pid = ? AND pc_hometext LIKE ? AND pc_apptstatus != 'x'",
        [$patient_id, "%[eCW:$ecw_appt_id]%"]
    );
    $rows_affected = sqlAffectedRows();

    if ($rows_affected === 0) {
        EventAuditLogger::instance()->newEvent(
            "mllp_siu_receive",
            "system",
            "",
            0,
            "SIU^S15 received - No matching appointment to cancel for patient=$patient_id, eCW ID=$ecw_appt_id"
        );
        return ''; // Not fatal — appointment may already be cancelled
    }

    EventAuditLogger::instance()->newEvent(
        "mllp_siu_receive",
        "system",
        "",
        1,
        "SIU^S15 received - Cancelled $rows_affected appointment(s) for patient=$patient_id, eCW ID=$ecw_appt_id"
    );

    return '';
}

// ══════════════════════════════════════════════════════════════════════════════
// DFT Handler — Billing / Charges (P03)
// ══════════════════════════════════════════════════════════════════════════════

/**
 * Process an inbound DFT^P03 message.
 *
 * @param  string $hl7  Raw HL7 DFT message
 * @return string       Empty on success, error message on failure
 */
function receive_hl7_dft($hl7)
{
    $GLOBALS['_dft_receiving_in_progress'] = true;

    try {
        $parsed = parse_hl7_segments($hl7);
        $segments = $parsed['segments'];
        $d2 = $parsed['d2'];

        if (empty($segments['MSH']) || empty($segments['PID'])) {
            return 'DFT message missing required MSH or PID segment';
        }

        // Extract patient from PID
        $pid_seg = $segments['PID'][0];
        $patient = extract_pid_demographics($pid_seg, $d2);

        // Match patient
        require_once($GLOBALS['srcdir'] . '/../interface/orders/receive_hl7_results.inc.php');
        $ptarr = [
            'ss'    => $patient['ss'],
            'fname' => $patient['fname'],
            'lname' => $patient['lname'],
            'DOB'   => $patient['DOB'],
            'sex'   => $patient['sex'],
        ];
        $patient_id = match_patient($ptarr);

        if ($patient_id <= 0) {
            // Try to match by external PID from PID-2 (pubpid)
            $ext_pubpid = $pid_seg[2] ?? '';
            if (!empty($ext_pubpid)) {
                $pidrow = sqlQuery("SELECT pid FROM patient_data WHERE pubpid = ?", [$ext_pubpid]);
                if (!empty($pidrow['pid'])) {
                    $patient_id = (int)$pidrow['pid'];
                }
            }
        }

        if ($patient_id <= 0) {
            // Fallback: try PID-3 as internal pid
            $ext_pid = $pid_seg[3] ?? '';
            if (!empty($ext_pid)) {
                $pidrow = sqlQuery("SELECT pid FROM patient_data WHERE pid = ?", [$ext_pid]);
                if (!empty($pidrow['pid'])) {
                    $patient_id = (int)$pidrow['pid'];
                }
            }
        }

        if ($patient_id <= 0) {
            return "DFT: Cannot find matching patient ({$patient['lname']}, {$patient['fname']})";
        }

        // Get encounter from PV1-19
        $encounter_id = 0;
        if (!empty($segments['PV1'])) {
            $pv1 = $segments['PV1'][0];
            $encounter_id = (int)($pv1[19] ?? 0);
        }

        // Match provider from PV1-7 (NPI^lname^fname)
        $provider_id = 0;
        if (!empty($segments['PV1'])) {
            $pv1 = $segments['PV1'][0];
            $prov_parts = explode($d2, $pv1[7] ?? '');
            $prov_npi   = trim($prov_parts[0] ?? '');
            $prov_lname = trim($prov_parts[1] ?? '');
            $prov_fname = trim($prov_parts[2] ?? '');
            $provider_id = ensureProviderExists($prov_npi, $prov_lname, $prov_fname);
        }

        // Find or create encounter
        if ($encounter_id > 0) {
            $encrow = sqlQuery("SELECT encounter FROM form_encounter WHERE encounter = ? AND pid = ?", [$encounter_id, $patient_id]);
            if (empty($encrow['encounter'])) {
                // Encounter doesn't exist — create it
                $encounter_id = create_encounter_for_dft($patient_id, $provider_id, $encounter_id);
            }
        } else {
            // No encounter specified — create a new one
            $encounter_id = create_encounter_for_dft($patient_id, $provider_id);
        }

        if ($encounter_id <= 0) {
            return 'DFT: Failed to create or find encounter';
        }

        // Process FT1 segments (billing charges)
        $ft1_count = 0;
        if (!empty($segments['FT1'])) {
            foreach ($segments['FT1'] as $ft1) {
                $err = process_ft1_charge($ft1, $d2, $patient_id, $encounter_id, $provider_id);
                if (empty($err)) {
                    $ft1_count++;
                }
            }
        }

        EventAuditLogger::instance()->newEvent(
            "mllp_dft_receive",
            "system",
            "",
            1,
            "DFT^P03 received - Patient=$patient_id, Encounter=$encounter_id, Charges=$ft1_count"
        );

        return '';
    } finally {
        $GLOBALS['_dft_receiving_in_progress'] = false;
    }
}

/**
 * Create an encounter for an inbound DFT charge.
 *
 * @param  int      $patient_id   Patient PID
 * @param  int      $provider_id  Provider users.id
 * @param  int|null $encounter_id Specific encounter ID to use, or null for auto-generate
 * @return int                    Encounter ID
 */
function create_encounter_for_dft($patient_id, $provider_id, $encounter_id = null)
{
    if (empty($encounter_id)) {
        $max_enc = sqlQuery("SELECT MAX(encounter) + 1 AS next_enc FROM form_encounter");
        $encounter_id = max((int)($max_enc['next_enc'] ?? 1), 1);
    }

    $uuid = (new UuidRegistry(['table_name' => 'form_encounter']))->createUuid();
    $facility_row = sqlQuery("SELECT id FROM facility ORDER BY billing_location DESC, id ASC LIMIT 1");
    $facility_id = $facility_row['id'] ?? 0;

    sqlInsert(
        "INSERT INTO form_encounter SET " .
        "uuid = ?, date = NOW(), reason = 'HL7 DFT Charge', " .
        "facility = ?, facility_id = ?, sensitivity = 'normal', " .
        "pc_catid = 5, provider_id = ?, pid = ?, encounter = ?",
        [$uuid, $facility_id, $facility_id, $provider_id, $patient_id, $encounter_id]
    );

    // Register in forms table
    sqlInsert(
        "INSERT INTO forms SET " .
        "date = NOW(), encounter = ?, form_name = 'New Patient Encounter', " .
        "form_id = ?, pid = ?, user = 'system', groupname = 'Default', " .
        "authorized = 1, formdir = 'newpatient'",
        [$encounter_id, $encounter_id, $patient_id]
    );

    return $encounter_id;
}

/**
 * Process a single FT1 segment into a billing entry.
 *
 * FT1 field layout (HL7 v2.3):
 *   1 = Set ID
 *   4 = Transaction Date
 *   6 = Transaction Type (CG = charge)
 *   7 = Transaction Code (code^description)
 *  10 = Transaction Quantity (fee)
 *  11 = Transaction Amount Extended
 *  13 = Department Code
 *  19 = Diagnosis Code
 *  20 = Performed By (NPI^lname^fname)
 *  25 = Procedure Code (code^description) — alternate location
 *
 * @param  array  $ft1          FT1 segment fields
 * @param  string $d2           Component delimiter
 * @param  int    $patient_id   Patient PID
 * @param  int    $encounter_id Encounter ID
 * @param  int    $provider_id  Provider users.id
 * @return string               Empty on success, error on failure
 */
function process_ft1_charge($ft1, $d2, $patient_id, $encounter_id, $provider_id)
{
    // FT1-7: Transaction Code (code^description)
    $code_parts = explode($d2, $ft1[7] ?? '');
    $code = $code_parts[0] ?? '';
    $code_text = mllp_hl7_decode($code_parts[1] ?? '');

    if (empty($code)) {
        // Try FT1-25 as alternate code location
        $code_parts = explode($d2, $ft1[25] ?? '');
        $code = $code_parts[0] ?? '';
        $code_text = mllp_hl7_decode($code_parts[1] ?? '');
    }

    if (empty($code)) {
        return 'FT1: No procedure code found';
    }

    // FT1-10: Fee
    $fee = (float)($ft1[10] ?? 0);
    if ($fee == 0) {
        $fee = (float)($ft1[11] ?? 0); // Try extended amount
    }

    // FT1-8: Units
    $units = (int)($ft1[8] ?? 1);
    if ($units < 1) {
        $units = 1;
    }

    // FT1-16: Modifier
    $modifier = mllp_hl7_decode($ft1[16] ?? '');

    // FT1-19 or FT1-25: Diagnosis codes (^-separated)
    $justify_raw = $ft1[25] ?? $ft1[19] ?? '';
    $diag_parts = explode($d2, $justify_raw);
    $justify = '';
    foreach ($diag_parts as $diag) {
        $diag = trim($diag);
        if (!empty($diag) && preg_match('/^[A-Z]\d/', $diag)) {
            $justify .= $diag . ':';
        }
    }

    // Determine code type (CPT4 for 5-digit numeric, HCPCS for alphanumeric)
    $code_type = 'CPT4';
    if (preg_match('/^[A-Z]/', $code)) {
        $code_type = 'HCPCS';
    }

    // Insert billing entry
    sqlInsert(
        "INSERT INTO billing SET " .
        "date = NOW(), encounter = ?, code_type = ?, code = ?, code_text = ?, " .
        "pid = ?, authorized = 1, user = 'system', groupname = 'Default', " .
        "activity = 1, billed = 0, provider_id = ?, " .
        "modifier = ?, units = ?, fee = ?, justify = ?",
        [
            $encounter_id, $code_type, $code, $code_text,
            $patient_id, $provider_id,
            $modifier, $units, $fee, $justify
        ]
    );

    return '';
}
