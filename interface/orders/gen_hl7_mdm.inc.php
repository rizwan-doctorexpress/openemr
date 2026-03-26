<?php

/**
 * Functions to support HL7 MDM^T02 (Medical Document Management) message generation.
 *
 * Generates an MDM^T02 message when a document is uploaded to a patient record,
 * enabling automatic document push to external systems (e.g., OIE/eCW) via MLLP or WHTTP.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
if (empty($webserver_root)) {
    $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__, 2);
}

// Reuse HL7 helper functions (hl7Text, hl7Date, hl7Time, hl7Sex, hl7Phone, hl7Zip)
require_once(__DIR__ . "/gen_hl7_order.inc.php");

use OpenEMR\Common\Uuid\UuidRegistry;

/**
 * Generate an HL7 MDM^T02 message for a patient document.
 *
 * @param  int    $document_id  Document ID from the documents table.
 * @param  int    $ppid         Procedure provider ID (MDM endpoint configuration).
 * @param  string &$out         Container for the generated HL7 text.
 * @return string               Error text, or empty string if no errors.
 */
function gen_hl7_mdm($document_id, $ppid, &$out)
{
    $d0 = "\r";       // segment terminator
    $d1 = '|';        // field separator
    $d2 = '^';        // component separator

    $today = time();
    $out = '';

    // Load the document record
    $doc = new Document($document_id);
    if (empty($doc->get_id())) {
        return xl('Document not found') . ": $document_id";
    }

    $patient_id = $doc->get_foreign_id();
    if (empty($patient_id)) {
        return xl('Document has no associated patient');
    }

    // Load patient data
    $pdrow = sqlQuery(
        "SELECT pid, pubpid, fname, lname, mname, DOB, ss, " .
        "phone_home, phone_biz, sex, street, city, state, postal_code " .
        "FROM patient_data WHERE pid = ?",
        array($patient_id)
    );
    if (empty($pdrow)) {
        return xl('Patient not found for document');
    }

    // Load procedure provider (endpoint) configuration
    $pprow = sqlQuery(
        "SELECT * FROM procedure_providers WHERE ppid = ?",
        array($ppid)
    );
    if (empty($pprow)) {
        return xl('Procedure provider not found') . ": $ppid";
    }

    // Load category name for TXA document type
    $catrow = sqlQuery(
        "SELECT c.name FROM categories c " .
        "JOIN categories_to_documents ctd ON ctd.category_id = c.id " .
        "WHERE ctd.document_id = ?",
        array($document_id)
    );
    $doc_type_name = $catrow['name'] ?? 'Clinical Document';

    // Get the document owner/provider info
    $owner_id = $doc->get_owner() ?: ($_SESSION['authUserID'] ?? 0);
    $urow = sqlQuery(
        "SELECT fname, lname, npi FROM users WHERE id = ?",
        array($owner_id)
    );
    $doc_npi = $urow['npi'] ?? '';
    $doc_lname = $urow['lname'] ?? '';
    $doc_fname = $urow['fname'] ?? '';

    // Unique document ID for TXA-12
    $doc_uuid = $doc->get_uuid();
    if (!empty($doc_uuid)) {
        $unique_doc_id = UuidRegistry::uuidToString($doc_uuid);
    } else {
        $unique_doc_id = 'DOC-' . $document_id;
    }

    $msgid = 'MDM' . str_pad((string)$document_id, 8, "0", STR_PAD_LEFT);

    // ---- MSH - Message Header ----
    $out .= "MSH" .
        $d1 . "$d2~\\&" .                         // MSH-2: Encoding Characters
        $d1 . $pprow['send_app_id'] .              // MSH-3: Sending Application
        $d1 . $pprow['send_fac_id'] .              // MSH-4: Sending Facility
        $d1 . $pprow['recv_app_id'] .              // MSH-5: Receiving Application
        $d1 . $pprow['recv_fac_id'] .              // MSH-6: Receiving Facility
        $d1 . date('YmdHis', $today) .             // MSH-7: Date/Time of Message
        $d1 .                                      // MSH-8: Security
        $d1 . 'MDM' . $d2 . 'T02' .               // MSH-9: Message Type (MDM^T02)
        $d1 . $msgid .                             // MSH-10: Message Control ID
        $d1 . $pprow['DorP'] .                     // MSH-11: Processing ID
        $d1 . '2.3' .                              // MSH-12: Version ID
        $d0;

    // ---- EVN - Event Type ----
    $out .= "EVN" .
        $d1 . "T02" .                              // EVN-1: Event Type Code
        $d1 . date('YmdHis', $today) .             // EVN-2: Recorded Date/Time
        $d0;

    // ---- PID - Patient Identification ----
    $out .= "PID" .
        $d1 . "1" .                                // PID-1: Set ID
        $d1 . $pdrow['pid'] .                      // PID-2: Patient ID (External)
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
        $d0;

    // ---- PV1 - Patient Visit (minimal) ----
    $out .= "PV1" .
        $d1 . "1" .                                // PV1-1: Set ID
        $d1 . "O" .                                // PV1-2: Patient Class (O=Outpatient)
        $d1 .                                      // PV1-3: Assigned Patient Location
        $d1 .                                      // PV1-4: Admission Type
        $d1 .                                      // PV1-5: Preadmit Number
        $d1 .                                      // PV1-6: Prior Patient Location
        $d1 . hl7Text($doc_npi) .
            $d2 . hl7Text($doc_lname) .
            $d2 . hl7Text($doc_fname) .            // PV1-7: Attending Doctor
        $d0;

    // ---- TXA - Transcription Document Header ----
    $out .= "TXA" .
        $d1 . "1" .                                // TXA-1: Set ID
        $d1 . hl7Text($doc_type_name) .            // TXA-2: Document Type
        $d1 . "AP" .                               // TXA-3: Document Content Presentation (AP=Application)
        $d1 . hl7Time($doc->get_date()) .          // TXA-4: Activity Date/Time
        $d1 . hl7Text($doc_npi) .
            $d2 . hl7Text($doc_lname) .
            $d2 . hl7Text($doc_fname) .            // TXA-5: Primary Activity Provider
        $d1 .                                      // TXA-6: Origination Date/Time
        $d1 .                                      // TXA-7: Transcription Date/Time
        $d1 .                                      // TXA-8: Edit Date/Time
        $d1 .                                      // TXA-9: Originator Code/Name
        $d1 .                                      // TXA-10: Assigned Document Authenticator
        $d1 .                                      // TXA-11: Transcriptionist Code/Name
        $d1 . hl7Text($unique_doc_id) .            // TXA-12: Unique Document Number
        $d1 .                                      // TXA-13: Parent Document Number
        $d1 .                                      // TXA-14: Placer Order Number
        $d1 .                                      // TXA-15: Filler Order Number
        $d1 .                                      // TXA-16: Unique Document File Name
        $d1 . "AU" .                               // TXA-17: Document Completion Status (AU=Authenticated)
        $d0;

    // ---- OBX - Observation (Document Content) ----
    $mimetype = $doc->get_mimetype();
    $doc_data = $doc->get_data();
    if ($doc_data === false || $doc_data === '') {
        return xl('Unable to retrieve document content');
    }

    if (strpos($mimetype, 'text/') === 0) {
        // Text document - use TX (Text) data type
        $out .= "OBX" .
            $d1 . "1" .                            // OBX-1: Set ID
            $d1 . "TX" .                           // OBX-2: Value Type (Text)
            $d1 . "DOC001" . $d2 . "Document Content" . // OBX-3: Observation Identifier
            $d1 .                                  // OBX-4: Observation Sub-ID
            $d1 . hl7Text($doc_data) .             // OBX-5: Observation Value
            $d0;
    } else {
        // Binary document (PDF, images, etc.) - use ED (Encapsulated Data) with Base64
        $b64data = base64_encode($doc_data);

        // Determine subtype from mimetype
        $subtype = 'PDF';
        if (strpos($mimetype, 'pdf') !== false) {
            $subtype = 'PDF';
        } elseif (strpos($mimetype, 'image/jpeg') !== false) {
            $subtype = 'JPEG';
        } elseif (strpos($mimetype, 'image/png') !== false) {
            $subtype = 'PNG';
        } elseif (strpos($mimetype, 'image/tiff') !== false) {
            $subtype = 'TIFF';
        } elseif (strpos($mimetype, 'rtf') !== false) {
            $subtype = 'RTF';
        }

        // OBX-5 for ED type: source^type^encoding^data
        $out .= "OBX" .
            $d1 . "1" .                            // OBX-1: Set ID
            $d1 . "ED" .                           // OBX-2: Value Type (Encapsulated Data)
            $d1 . "DOC001" . $d2 . "Document Content" . // OBX-3: Observation Identifier
            $d1 .                                  // OBX-4: Observation Sub-ID
            $d1 . "Application" .
                $d2 . $subtype .
                $d2 . "Base64" .
                $d2 . $b64data .                   // OBX-5: Observation Value (source^type^encoding^data)
            $d0;
    }

    return '';
}
