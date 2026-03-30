<?php

/**
 * HL7 Message Template Engine
 *
 * Provides functions to resolve HL7 message templates with placeholder tokens.
 * Used by gen_hl7_mdm.inc.php for MDM^T02 generation and by the template
 * editor admin page for preview rendering.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../interface/orders/gen_hl7_order.inc.php");

use OpenEMR\Common\Uuid\UuidRegistry;

/**
 * Build the placeholder map for an MDM^T02 message.
 *
 * @param  array    $pdrow       Patient data row from patient_data table.
 * @param  array    $pprow       Procedure provider row.
 * @param  Document $doc         Document object.
 * @param  array    $urow        User/provider row (fname, lname, npi).
 * @param  string   $cat_name    Document category name.
 * @param  string   $cat_code    Document category report code.
 * @param  int      $document_id Document ID.
 * @param  int      $today       Unix timestamp for the message.
 * @return array                 Associative array of {placeholder} => resolved value.
 */
function build_mdm_placeholders($pdrow, $pprow, $doc, $urow, $cat_name, $cat_code, $document_id, $today)
{
    $doc_npi   = $urow['npi'] ?? '';
    $doc_lname = $urow['lname'] ?? '';
    $doc_fname = $urow['fname'] ?? '';

    // Unique document ID
    $doc_uuid = $doc->get_uuid();
    if (!empty($doc_uuid)) {
        $unique_doc_id = UuidRegistry::uuidToString($doc_uuid);
    } else {
        $unique_doc_id = 'DOC-' . $document_id;
    }

    $msgid = 'MDM' . str_pad((string)$document_id, 8, "0", STR_PAD_LEFT);

    // Build OBX segment
    $obx_segment = build_mdm_obx_segment($doc);

    // Document filename for TXA-16
    $doc_filename = $doc->get_name();
    if (empty($doc_filename)) {
        // Fallback: construct from document ID + mimetype
        $ext = 'pdf';
        $mime = $doc->get_mimetype();
        if (strpos($mime, 'jpeg') !== false || strpos($mime, 'jpg') !== false) {
            $ext = 'jpg';
        } elseif (strpos($mime, 'png') !== false) {
            $ext = 'png';
        } elseif (strpos($mime, 'tiff') !== false) {
            $ext = 'tiff';
        } elseif (strpos($mime, 'rtf') !== false) {
            $ext = 'rtf';
        }
        $doc_filename = 'DOC-' . $document_id . '.' . $ext;
    }

    return array(
        // Patient
        '{patient.pid}'        => $pdrow['pid'],
        '{patient.pubpid}'     => $pdrow['pubpid'] ?? $pdrow['pid'],
        '{patient.fname}'      => hl7Text($pdrow['fname'] ?? ''),
        '{patient.lname}'      => hl7Text($pdrow['lname'] ?? ''),
        '{patient.mname}'      => hl7Text($pdrow['mname'] ?? ''),
        '{patient.dob}'        => hl7Date($pdrow['DOB'] ?? ''),
        '{patient.sex}'        => hl7Sex($pdrow['sex'] ?? ''),
        '{patient.street}'     => hl7Text($pdrow['street'] ?? ''),
        '{patient.city}'       => hl7Text($pdrow['city'] ?? ''),
        '{patient.state}'      => hl7Text($pdrow['state'] ?? ''),
        '{patient.zip}'        => hl7Zip($pdrow['postal_code'] ?? ''),
        '{patient.phone_home}' => hl7Phone($pdrow['phone_home'] ?? ''),
        '{patient.phone_biz}'  => hl7Phone($pdrow['phone_biz'] ?? ''),
        '{patient.ss}'         => hl7SSN($pdrow['ss'] ?? ''),

        // Provider
        '{provider.npi}'   => hl7Text($doc_npi),
        '{provider.fname}' => hl7Text($doc_fname),
        '{provider.lname}' => hl7Text($doc_lname),

        // Document
        '{doc.id}'            => $document_id,
        '{doc.uuid}'          => hl7Text($unique_doc_id),
        '{doc.unique_id}'     => hl7Text($unique_doc_id),
        '{doc.date}'          => hl7Time($doc->get_date()),
        '{doc.mimetype}'      => $doc->get_mimetype(),
        '{doc.category_name}' => hl7Text($cat_name),
        '{doc.category_code}' => hl7Text($cat_code),
        '{doc.filename}'      => hl7Text($doc_filename),
        '{doc.obx_segment}'   => $obx_segment,

        // Procedure provider / endpoint
        '{pp.send_app_id}' => $pprow['send_app_id'] ?? '',
        '{pp.send_fac_id}' => $pprow['send_fac_id'] ?? '',
        '{pp.recv_app_id}' => $pprow['recv_app_id'] ?? '',
        '{pp.recv_fac_id}' => $pprow['recv_fac_id'] ?? '',
        '{pp.DorP}'        => $pprow['DorP'] ?? 'P',

        // System
        '{sys.timestamp}' => date('YmdHis', $today),
        '{sys.msgid}'     => $msgid,
        '{sys.date}'      => date('Ymd', $today),
    );
}

/**
 * Build the OBX segment for document content (binary or text).
 *
 * ED data type subcomponents (OBX.5):
 *   1 = Source application / Filename (eCW reads this as the document filename)
 *   2 = Type of data (e.g., "Application")
 *   3 = Data subtype (e.g., "PDF")
 *   4 = Encoding (e.g., "Base64")
 *   5 = Data (base64-encoded content)
 *
 * @param  Document $doc  Document object.
 * @return string         Complete OBX segment string (without segment terminator).
 */
function build_mdm_obx_segment($doc)
{
    $d1 = '|';
    $d2 = '^';

    $mimetype = $doc->get_mimetype();
    $doc_data = $doc->get_data();
    if ($doc_data === false || $doc_data === '') {
        return "OBX{$d1}1{$d1}TX{$d1}DOC001{$d2}Document Content{$d1}{$d1}ERROR: Unable to retrieve document content";
    }

    if (strpos($mimetype, 'text/') === 0) {
        return "OBX{$d1}1{$d1}TX{$d1}DOC001{$d2}Document Content{$d1}{$d1}" . hl7Text($doc_data);
    }

    // Binary document (PDF, images, etc.)
    $b64data = base64_encode($doc_data);

    // Document filename for OBX.5.1 (required by eCW)
    $filename = $doc->get_name();
    if (empty($filename)) {
        $filename = 'document.pdf';
    }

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

    return "OBX{$d1}1{$d1}ED{$d1}DOC001{$d2}Document Content{$d1}{$d1}{$filename}{$d2}Application{$d2}{$subtype}{$d2}Base64{$d2}{$b64data}";
}

/**
 * Build sample/dummy placeholders for template preview.
 *
 * @return array Associative array of {placeholder} => sample value.
 */
function build_sample_placeholders()
{
    $now = time();
    return array(
        '{patient.pid}'        => '12345',
        '{patient.pubpid}'     => '12345',
        '{patient.fname}'      => 'JOHN',
        '{patient.lname}'      => 'DOE',
        '{patient.mname}'      => 'M',
        '{patient.dob}'        => '19800115',
        '{patient.sex}'        => 'M',
        '{patient.street}'     => '123 Main St',
        '{patient.city}'       => 'Anytown',
        '{patient.state}'      => 'CA',
        '{patient.zip}'        => '90210',
        '{patient.phone_home}' => '(555)123-4567',
        '{patient.phone_biz}'  => '(555)987-6543',
        '{patient.ss}'         => '123-45-6789',

        '{provider.npi}'   => '1234567890',
        '{provider.fname}' => 'JANE',
        '{provider.lname}' => 'SMITH',

        '{doc.id}'            => '99',
        '{doc.uuid}'          => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        '{doc.unique_id}'     => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
        '{doc.date}'          => date('YmdHis', $now),
        '{doc.mimetype}'      => 'application/pdf',
        '{doc.category_name}' => 'Power of Attorney',
        '{doc.category_code}' => 'POA',
        '{doc.filename}'      => 'patient_document.pdf',
        '{doc.obx_segment}'   => 'OBX|1|ED|DOC001^Document Content||Application^PDF^Base64^JVBERi0xLjQKMS...[SAMPLE DATA TRUNCATED]',

        '{pp.send_app_id}' => 'OPENEMR',
        '{pp.send_fac_id}' => 'FACILITY',
        '{pp.recv_app_id}' => 'RECEIVER',
        '{pp.recv_fac_id}' => 'RECV_FAC',
        '{pp.DorP}'        => 'P',

        '{sys.timestamp}' => date('YmdHis', $now),
        '{sys.msgid}'     => 'MDM00000099',
        '{sys.date}'      => date('Ymd', $now),
    );
}

/**
 * Get the list of all available placeholders with descriptions, grouped by namespace.
 *
 * @return array Grouped placeholder definitions.
 */
function get_placeholder_reference()
{
    return array(
        'Patient Data' => array(
            '{patient.pid}'        => 'Internal Patient ID',
            '{patient.pubpid}'     => 'Public Patient ID',
            '{patient.fname}'      => 'First Name',
            '{patient.lname}'      => 'Last Name',
            '{patient.mname}'      => 'Middle Name',
            '{patient.dob}'        => 'Date of Birth (YYYYMMDD)',
            '{patient.sex}'        => 'Sex (M/F/U)',
            '{patient.street}'     => 'Street Address',
            '{patient.city}'       => 'City',
            '{patient.state}'      => 'State',
            '{patient.zip}'        => 'Postal Code',
            '{patient.phone_home}' => 'Home Phone',
            '{patient.phone_biz}'  => 'Business Phone',
            '{patient.ss}'         => 'SSN',
        ),
        'Provider Data' => array(
            '{provider.npi}'   => 'NPI Number',
            '{provider.fname}' => 'First Name',
            '{provider.lname}' => 'Last Name',
        ),
        'Document Data' => array(
            '{doc.id}'            => 'Document ID',
            '{doc.uuid}'         => 'Document UUID',
            '{doc.unique_id}'     => 'Unique ID (UUID or DOC-ID)',
            '{doc.date}'          => 'Document Date (YYYYMMDDHHmmss)',
            '{doc.mimetype}'      => 'MIME Type',
            '{doc.category_name}' => 'Category Name (Report Name)',
            '{doc.category_code}' => 'Category Code (Report Code)',
            '{doc.filename}'      => 'Document Filename (TXA-16)',
            '{doc.obx_segment}'   => 'Full OBX Segment (with document content)',
        ),
        'Endpoint (Procedure Provider)' => array(
            '{pp.send_app_id}' => 'MSH-3: Sending Application',
            '{pp.send_fac_id}' => 'MSH-4: Sending Facility',
            '{pp.recv_app_id}' => 'MSH-5: Receiving Application',
            '{pp.recv_fac_id}' => 'MSH-6: Receiving Facility',
            '{pp.DorP}'        => 'MSH-11: Processing ID (D/P)',
        ),
        'System' => array(
            '{sys.timestamp}' => 'Current Timestamp (YYYYMMDDHHmmss)',
            '{sys.msgid}'     => 'Message Control ID',
            '{sys.date}'      => 'Current Date (YYYYMMDD)',
        ),
    );
}

/**
 * Resolve a template by replacing all placeholders with their values.
 *
 * @param  string $template_body The template text with {placeholder} tokens.
 * @param  array  $placeholders  Associative array of {placeholder} => resolved value.
 * @return string                The resolved HL7 message.
 */
function resolve_hl7_template($template_body, $placeholders)
{
    $out = str_replace(array_keys($placeholders), array_values($placeholders), $template_body);
    // Normalize line endings: template may have \n from textarea, convert to \r for HL7
    $out = str_replace("\n", "\r", $out);
    // Remove any double \r that might result from \r\n
    $out = str_replace("\r\r", "\r", $out);
    return $out;
}

/**
 * Load the active MDM template from the database.
 *
 * @param  int|null $template_id  Specific template ID, or null to use default.
 * @return string|false           Template body, or false if not found.
 */
function load_mdm_template($template_id = null)
{
    if (!empty($template_id)) {
        $tplrow = sqlQuery(
            "SELECT template_body FROM hl7_message_templates WHERE id = ? AND active = 1",
            array($template_id)
        );
        if (!empty($tplrow['template_body'])) {
            return $tplrow['template_body'];
        }
    }

    // Fall back to default template for MDM^T02
    $tplrow = sqlQuery(
        "SELECT template_body FROM hl7_message_templates WHERE message_type = 'MDM^T02' AND is_default = 1 AND active = 1"
    );

    return $tplrow['template_body'] ?? false;
}
