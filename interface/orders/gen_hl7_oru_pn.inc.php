<?php

/**
 * Functions to support HL7 ORU^R01 Progress Note message generation.
 *
 * Generates ORU^R01 messages with embedded PDF content for outbound
 * progress note push to eCW. The clinical note text is rendered to PDF
 * using dompdf and Base64-encoded into OBX.5 (ED data type).
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
if (empty($webserver_root)) {
    $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__, 2);
}

require_once("$webserver_root/interface/orders/gen_hl7_order.inc.php");

use Dompdf\Dompdf;
use Dompdf\Options;
use OpenEMR\Common\Crypto\CryptoGen;

/**
 * Generate an HL7 ORU^R01 message for progress notes (clinical notes).
 *
 * Collects all active clinical notes for the given encounter, renders them
 * to a PDF, and builds an ORU^R01 message per eCW specifications with the
 * Base64-encoded PDF embedded in OBX.5.
 *
 * @param  int    $pid          Patient ID.
 * @param  int    $encounter    Encounter ID.
 * @param  int    $ppid         Procedure provider ID (ORU endpoint config).
 * @param  string &$out         Container for the generated HL7 text.
 * @param  array  $notes        Array of clinical note records (loaded from DB if empty).
 * @return string               Error text, or empty string if no errors.
 */
function gen_hl7_oru_pn($pid, $encounter, $ppid, &$out, $notes = array())
{
    $today = time();
    $out = '';
    $d1 = '|';
    $d2 = '^';

    if (empty($pid)) {
        return xl('Patient ID is required');
    }
    if (empty($encounter)) {
        return xl('Encounter ID is required');
    }

    // Load patient data
    $pdrow = sqlQuery(
        "SELECT pid, pubpid, fname, lname, mname, DOB, ss, " .
        "phone_home, phone_biz, sex, street, city, state, postal_code " .
        "FROM patient_data WHERE pid = ?",
        array($pid)
    );
    if (empty($pdrow)) {
        return xl('Patient not found');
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

    // If no notes provided, load all active clinical notes for this encounter
    if (empty($notes)) {
        $notes = array();
        $res = sqlStatement(
            "SELECT * FROM form_clinical_notes " .
            "WHERE pid = ? AND encounter = ? AND activity = 1 " .
            "ORDER BY date ASC",
            array($pid, $encounter)
        );
        while ($row = sqlFetchArray($res)) {
            $notes[] = $row;
        }
    }

    if (empty($notes)) {
        return xl('No clinical notes found for this encounter');
    }

    // Get encounter info and provider
    $encrow = sqlQuery(
        "SELECT fe.date, fe.provider_id, u.fname, u.lname, u.npi " .
        "FROM form_encounter fe " .
        "LEFT JOIN users u ON u.id = fe.provider_id " .
        "WHERE fe.encounter = ? AND fe.pid = ?",
        array($encounter, $pid)
    );
    $provider_npi   = $encrow['npi'] ?? '';
    $provider_lname = $encrow['lname'] ?? '';
    $provider_fname = $encrow['fname'] ?? '';

    // Generate PDF from clinical note content
    $pdf_data = generate_pn_pdf($pdrow, $notes, $encrow);
    if ($pdf_data === false) {
        return xl('Failed to generate PDF from clinical notes');
    }

    $b64_pdf = base64_encode($pdf_data);

    // Build message identifiers
    $msgid    = 'ORU' . str_pad((string)$encounter, 8, "0", STR_PAD_LEFT) . date('His', $today);
    $timestamp = date('YmdHis', $today);
    $order_no = 'PN-' . $encounter . '-' . date('YmdHis', $today);

    // Observation date from encounter or now
    $obs_datetime = $timestamp;
    if (!empty($encrow['date'])) {
        $obs_datetime = date('YmdHis', strtotime($encrow['date']));
    }

    // ---- MSH ----
    $out .= "MSH" . $d1 . "^~\\&";
    $out .= $d1 . hl7Text($pprow['send_app_id'] ?? 'OPENEMR');   // MSH.3
    $out .= $d1 . hl7Text($pprow['send_fac_id'] ?? '');           // MSH.4
    $out .= $d1 . hl7Text($pprow['recv_app_id'] ?? 'ECW');        // MSH.5
    $out .= $d1 . hl7Text($pprow['recv_fac_id'] ?? '');           // MSH.6
    $out .= $d1 . $timestamp;                                      // MSH.7
    $out .= $d1 . hl7Text($pprow['api_key_value'] ?? '');          // MSH.8 security/API key
    $out .= $d1 . "ORU" . $d2 . "R01";                            // MSH.9
    $out .= $d1 . hl7Text($msgid);                                 // MSH.10
    $out .= $d1 . ($pprow['DorP'] ?? 'P');                         // MSH.11
    $out .= $d1 . "2.3";                                           // MSH.12
    $out .= "\r";

    // ---- PID ----
    $out .= "PID";
    $out .= $d1 . "1";                                             // PID.1 set ID
    $out .= $d1 . hl7Text($pdrow['pubpid'] ?? $pdrow['pid']);      // PID.2 external patient ID
    $out .= $d1;                                                    // PID.3
    $out .= $d1 . $pdrow['pid'];                                   // PID.4 alternate patient ID
    $out .= $d1 . hl7Text($pdrow['lname'] ?? '') . $d2 .
                   hl7Text($pdrow['fname'] ?? '') . $d2 .
                   hl7Text($pdrow['mname'] ?? '');                  // PID.5
    $out .= $d1;                                                    // PID.6
    $out .= $d1 . hl7Date($pdrow['DOB'] ?? '');                    // PID.7
    $out .= $d1 . hl7Sex($pdrow['sex'] ?? '');                     // PID.8
    $out .= $d1;                                                    // PID.9
    $out .= $d1;                                                    // PID.10
    $out .= $d1 . hl7Text($pdrow['street'] ?? '') . $d2 . $d2 .
                   hl7Text($pdrow['city'] ?? '') . $d2 .
                   hl7Text($pdrow['state'] ?? '') . $d2 .
                   hl7Zip($pdrow['postal_code'] ?? '');             // PID.11
    $out .= $d1;                                                    // PID.12
    $out .= $d1 . hl7Phone($pdrow['phone_home'] ?? '');            // PID.13
    $out .= $d1;                                                    // PID.14
    $out .= $d1;                                                    // PID.15
    $out .= $d1;                                                    // PID.16
    $out .= $d1;                                                    // PID.17
    $out .= $d1;                                                    // PID.18
    $out .= $d1 . hl7SSN($pdrow['ss'] ?? '');                      // PID.19
    $out .= "\r";

    // ---- PV1 ----
    $out .= "PV1";
    $out .= $d1 . "1";                                             // PV1.1
    $out .= $d1 . "O";                                             // PV1.2 patient class (outpatient)
    $out .= $d1;                                                    // PV1.3
    $out .= $d1;                                                    // PV1.4
    $out .= $d1;                                                    // PV1.5
    $out .= $d1;                                                    // PV1.6
    $out .= $d1 . hl7Text($provider_npi) . $d2 .
                   hl7Text($provider_lname) . $d2 .
                   hl7Text($provider_fname);                        // PV1.7 attending physician
    $out .= str_repeat($d1, 11);                                    // PV1.8-18 empty
    $out .= $d1 . $encounter;                                      // PV1.19 visit number
    $out .= "\r";

    // ---- ORC ----
    $out .= "ORC";
    $out .= $d1 . "RE";                                            // ORC.1 order control (results)
    $out .= $d1;                                                    // ORC.2
    $out .= $d1 . hl7Text($order_no);                              // ORC.3 filler order number
    $out .= "\r";

    // ---- OBR ----
    $out .= "OBR";
    $out .= $d1 . "1";                                             // OBR.1
    $out .= $d1;                                                    // OBR.2 placer order
    $out .= $d1 . hl7Text($order_no);                              // OBR.3 filler order
    $out .= $d1 . "11506-3" . $d2 . "Progress Note";              // OBR.4 universal service ID (LOINC)
    $out .= $d1;                                                    // OBR.5
    $out .= $d1;                                                    // OBR.6
    $out .= $d1 . $obs_datetime;                                   // OBR.7 observation date/time
    $out .= "\r";

    // ---- OBX ---- (embedded PDF)
    $out .= "OBX";
    $out .= $d1 . "1";                                             // OBX.1 set ID
    $out .= $d1 . "ED";                                            // OBX.2 value type (encapsulated data)
    $out .= $d1 . "11506-3" . $d2 . "Progress Note";              // OBX.3 observation identifier
    $out .= $d1;                                                    // OBX.4 sub-ID
    // OBX.5: source^type^subtype^encoding^data (per eCW ED format)
    $out .= $d1 . $d2 . "Application" . $d2 . "PDF" . $d2 . "Base64" . $d2 . $b64_pdf;
    $out .= "\r";

    return '';
}

/**
 * Generate a PDF from clinical note records using dompdf.
 *
 * @param  array $pdrow  Patient data row.
 * @param  array $notes  Array of clinical note records.
 * @param  array $encrow Encounter row (date, provider info).
 * @return string|false  PDF binary data, or false on failure.
 */
function generate_pn_pdf($pdrow, $notes, $encrow)
{
    try {
        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');

        $dompdf = new Dompdf($options);

        $patient_name = ($pdrow['lname'] ?? '') . ', ' . ($pdrow['fname'] ?? '') . ' ' . ($pdrow['mname'] ?? '');
        $patient_dob = $pdrow['DOB'] ?? '';
        $patient_id = $pdrow['pid'] ?? '';
        $encounter_date = !empty($encrow['date'])
            ? date('m/d/Y', strtotime($encrow['date']))
            : date('m/d/Y');
        $provider_name = trim(($encrow['lname'] ?? '') . ', ' . ($encrow['fname'] ?? ''), ', ');

        $html = '<html><head><style>'
            . 'body { font-family: Helvetica, Arial, sans-serif; font-size: 11pt; margin: 20px; }'
            . 'h1 { font-size: 16pt; border-bottom: 2px solid #333; padding-bottom: 5px; }'
            . '.header { margin-bottom: 15px; }'
            . '.header td { padding: 2px 10px 2px 0; font-size: 10pt; }'
            . '.note { margin-bottom: 15px; padding: 10px; border: 1px solid #ccc; }'
            . '.note-header { font-weight: bold; margin-bottom: 5px; color: #333; }'
            . '.note-body { white-space: pre-wrap; }'
            . '.footer { margin-top: 20px; font-size: 9pt; color: #666; border-top: 1px solid #ccc; padding-top: 5px; }'
            . '</style></head><body>';

        $html .= '<h1>Progress Notes</h1>';
        $html .= '<table class="header">';
        $html .= '<tr><td><b>Patient:</b></td><td>' . htmlspecialchars($patient_name) . '</td>'
            . '<td><b>DOB:</b></td><td>' . htmlspecialchars($patient_dob) . '</td></tr>';
        $html .= '<tr><td><b>MRN:</b></td><td>' . htmlspecialchars($patient_id) . '</td>'
            . '<td><b>Date:</b></td><td>' . htmlspecialchars($encounter_date) . '</td></tr>';
        $html .= '<tr><td><b>Provider:</b></td><td>' . htmlspecialchars($provider_name) . '</td></tr>';
        $html .= '</table>';

        foreach ($notes as $note) {
            $html .= '<div class="note">';
            $note_type     = $note['clinical_notes_type'] ?? '';
            $note_category = $note['clinical_notes_category'] ?? '';
            $note_date     = !empty($note['date']) ? date('m/d/Y H:i', strtotime($note['date'])) : '';
            $note_code     = $note['code'] ?? '';
            $note_text     = $note['description'] ?? '';

            $header_parts = array();
            if (!empty($note_type)) {
                $header_parts[] = $note_type;
            }
            if (!empty($note_category)) {
                $header_parts[] = $note_category;
            }
            if (!empty($note_code)) {
                $header_parts[] = '[' . $note_code . ']';
            }
            if (!empty($note_date)) {
                $header_parts[] = $note_date;
            }

            $html .= '<div class="note-header">' . htmlspecialchars(implode(' - ', $header_parts)) . '</div>';
            $html .= '<div class="note-body">' . nl2br(htmlspecialchars($note_text)) . '</div>';
            $html .= '</div>';
        }

        $html .= '<div class="footer">Generated from OpenEMR on ' . date('m/d/Y H:i:s') . '</div>';
        $html .= '</body></html>';

        $dompdf->loadHtml($html);
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    } catch (\Exception $e) {
        error_log("generate_pn_pdf error: " . $e->getMessage());
        return false;
    }
}
