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
        // Strip hyphens from UUID to stay within eCW's 35-char TXA.12 limit (32 chars vs 36 with hyphens)
        $unique_doc_id = str_replace('-', '', UuidRegistry::uuidToString($doc_uuid));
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
        '{pp.DorP}'          => $pprow['DorP'] ?? 'P',
        '{pp.api_key_name}'  => $pprow['api_key_name'] ?? '',
        '{pp.api_key_value}' => $pprow['api_key_value'] ?? '',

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
        '{patient.title}'          => 'Mr.',
        '{patient.suffix}'         => 'Jr.',
        '{patient.street_line_2}'  => 'Suite 200',
        '{patient.county}'         => 'Los Angeles',
        '{patient.deceased_date}'  => '',
        '{patient.death_indicator}' => '',
        '{patient.marital_status_cap}' => 'M',
        '{patient.sexual_orientation}' => '20430005',
        '{patient.gender_identity}'    => '446151000124109',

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
        '{pp.DorP}'          => 'P',
        '{pp.api_key_name}'  => 'X-API-Key',
        '{pp.api_key_value}' => 'sample-api-key-12345',

        '{sys.timestamp}' => date('YmdHis', $now),
        '{sys.msgid}'     => 'MDM00000099',
        '{sys.date}'      => date('Ymd', $now),

        // Event Data
        '{event.type}' => 'A04',

        // Appointment Data (SIU)
        '{appointment.eid}'            => '5001',
        '{appointment.reason}'         => 'Annual Physical',
        '{appointment.category_id}'    => '5',
        '{appointment.category_name}'  => 'Office Visit',
        '{appointment.duration}'       => '30',
        '{appointment.start_datetime}' => date('YmdHis', $now),
        '{appointment.end_datetime}'   => date('YmdHis', $now + 1800),
        '{appointment.status}'         => '-',

        // Facility Data
        '{facility.name}' => 'Main Clinic',

        // Encounter Data (DFT)
        '{encounter.id}'   => '10001',
        '{encounter.date}' => date('Ymd', $now),

        // Charge Data (DFT)
        '{charge.ft1_segments}' => 'FT1|1|' . date('Ymd', $now) . '|' . date('Ymd', $now) . '|CG|99213^Office Visit Est||150.00|1|||||||||25|||1234567890^SMITH^JANE|||||Z00.00',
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
            '{patient.phone_home}' => 'Home Phone (formatted)',
            '{patient.phone_biz}'  => 'Business Phone (formatted)',
            '{patient.phone_home_raw}' => 'Home Phone (10 digits only for eCW)',
            '{patient.phone_biz_raw}'  => 'Business Phone (10 digits only for eCW)',
            '{patient.phone_email}'    => 'Home Phone^Email composite (no trailing ^ if no email)',
            '{patient.email}'      => 'Email Address',
            '{patient.ss}'         => 'SSN (formatted)',
            '{patient.ss_raw}'     => 'SSN (9 digits only for eCW)',
            '{patient.race}'       => 'Race (display title from list_options)',
            '{patient.ethnicity}'  => 'Ethnicity (display title from list_options)',
            '{patient.language}'   => 'Primary Language (display title from list_options)',
            '{patient.marital_status}' => 'Marital Status',
            '{patient.title}'          => 'Title/Prefix (Mr., Mrs., etc.)',
            '{patient.suffix}'         => 'Name Suffix (Jr., Sr., etc.)',
            '{patient.street_line_2}'  => 'Street Address Line 2',
            '{patient.county}'         => 'County Code (PID-12)',
            '{patient.deceased_date}'  => 'Deceased Date (YYYYMMDD)',
            '{patient.death_indicator}' => 'Death Indicator (Y or empty)',
            '{patient.marital_status_cap}' => 'Marital Status (HL7 code: M/S/D/W/A/T)',
            '{patient.sexual_orientation}' => 'Sexual Orientation (SNOMED code per eCW Appendix 2.7)',
            '{patient.gender_identity}'    => 'Gender Identity (SNOMED code per eCW Appendix 2.8)',
        ),
        'ADT Segments (Pre-built)' => array(
            '{adt.pd1_segment}'  => 'PD1 segment with primary care provider (or empty)',
            '{adt.gt1_segment}'  => 'GT1 segment with self-guarantor data',
            '{adt.nk1_segment}'  => 'NK1 segment with guardian data (or empty)',
            '{adt.in1_segments}' => 'IN1 segment(s) for all active insurance (or empty)',
        ),
        'Provider Data (MDM/SIU/DFT)' => array(
            '{provider.npi}'   => 'NPI Number',
            '{provider.fname}' => 'First Name',
            '{provider.lname}' => 'Last Name',
        ),
        'Provider Data (ADT — Attending)' => array(
            '{provider.att_npi}'   => 'Attending NPI',
            '{provider.att_fname}' => 'Attending First Name',
            '{provider.att_lname}' => 'Attending Last Name',
            '{provider.att_mname}' => 'Attending Middle Name',
            '{provider.att_full}'  => 'Attending: NPI^Last^First^MI (empty if none)',
        ),
        'Provider Data (ADT — Referring)' => array(
            '{provider.ref_npi}'   => 'Referring NPI',
            '{provider.ref_fname}' => 'Referring First Name',
            '{provider.ref_lname}' => 'Referring Last Name',
            '{provider.ref_mname}' => 'Referring Middle Name',
            '{provider.ref_full}'  => 'Referring: NPI^Last^First^MI (empty if none)',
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
            '{pp.DorP}'          => 'MSH-11: Processing ID (D/P)',
            '{pp.api_key_name}'  => 'API Key Name (HTTP header name)',
            '{pp.api_key_value}' => 'API Key Value (MSH-8 / HTTP header value)',
        ),
        'Event Data' => array(
            '{event.type}' => 'Event Type Code (e.g., A04, S12, P03)',
        ),
        'Appointment Data (SIU)' => array(
            '{appointment.eid}'            => 'Appointment Event ID',
            '{appointment.reason}'         => 'Appointment Reason',
            '{appointment.category_id}'    => 'Category ID',
            '{appointment.category_name}'  => 'Category Name',
            '{appointment.duration}'       => 'Duration (minutes)',
            '{appointment.start_datetime}' => 'Start DateTime (YYYYMMDDHHmmss)',
            '{appointment.end_datetime}'   => 'End DateTime (YYYYMMDDHHmmss)',
            '{appointment.status}'         => 'Appointment Status Code',
        ),
        'Encounter Data (DFT)' => array(
            '{encounter.id}'   => 'Encounter ID (Visit Number)',
            '{encounter.date}' => 'Encounter Date (YYYYMMDD)',
        ),
        'Charge Data (DFT)' => array(
            '{charge.ft1_segments}' => 'All FT1 segments (pre-built charge lines)',
        ),
        'Facility Data' => array(
            '{facility.name}' => 'Facility Name',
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
 * Load an active HL7 template from the database by message type.
 *
 * @param  string   $message_type  HL7 message type (e.g., 'MDM^T02', 'ADT^A04', 'SIU^S12', 'DFT^P03').
 * @param  int|null $template_id   Specific template ID, or null to use default.
 * @return string|false            Template body, or false if not found.
 */
function load_hl7_template($message_type, $template_id = null)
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

    // Fall back to default template for the given message type
    $tplrow = sqlQuery(
        "SELECT template_body FROM hl7_message_templates WHERE message_type = ? AND is_default = 1 AND active = 1",
        array($message_type)
    );

    return $tplrow['template_body'] ?? false;
}

/**
 * Load the active MDM template from the database.
 * Backward-compatible wrapper around load_hl7_template().
 *
 * @param  int|null $template_id  Specific template ID, or null to use default.
 * @return string|false           Template body, or false if not found.
 */
function load_mdm_template($template_id = null)
{
    return load_hl7_template('MDM^T02', $template_id);
}

/**
 * Build the placeholder map for an ADT message.
 *
 * @param  array  $pdrow       Patient data row from patient_data table.
 * @param  array  $pprow       Procedure provider row.
 * @param  string $event_type  ADT event code (A04, A08, A11).
 * @param  int    $today       Unix timestamp for the message.
 * @return array               Associative array of {placeholder} => resolved value.
 */
function build_adt_placeholders($pdrow, $pprow, $event_type, $today)
{
    $msgid = str_pad((string)($pdrow['pid'] ?? '0'), 7, "0", STR_PAD_LEFT) . date('His', $today);
    $msgid = substr($msgid, 0, 11); // eCW max 11 chars

    // SSN digits only for eCW
    $ssRaw = function_exists('hl7SSNRaw')
        ? hl7SSNRaw($pdrow['ss'] ?? '')
        : preg_replace('/\D/', '', $pdrow['ss'] ?? '');

    // Phone digits only for eCW (10 digits, no formatting)
    $phoneHomeRaw = function_exists('hl7PhoneDigits')
        ? hl7PhoneDigits($pdrow['phone_home'] ?? '')
        : preg_replace('/\D/', '', $pdrow['phone_home'] ?? '');
    $phoneBizRaw = function_exists('hl7PhoneDigits')
        ? hl7PhoneDigits($pdrow['phone_biz'] ?? '')
        : preg_replace('/\D/', '', $pdrow['phone_biz'] ?? '');

    // Composite phone^email (no trailing ^ when email is empty)
    $email = hl7Text($pdrow['email'] ?? '');
    $phoneEmail = $phoneHomeRaw . (!empty($email) ? '^' . $email : '');

    // Composite provider strings (NPI^Last^First^MI or empty)
    $attFull = function_exists('hl7Provider')
        ? hl7Provider($pdrow, 'att')
        : '';
    $refFull = function_exists('hl7Provider')
        ? hl7Provider($pdrow, 'ref')
        : '';

    // PID-2 / PID-4: eCW account number (pubpid, or pid before eCW syncs back)
    $pid2 = $pdrow['pubpid'] ?: $pdrow['pid'];

    // ---- Pre-built segments for template use ----
    $d1 = '|';
    $d2 = '^';
    $d0 = "\r";

    // PD1 segment (only if provider assigned)
    // Per eCW ADT Inbound spec: PD1-1 (Seq#), PD1-4 (PCP), PD1-5 (Student), PD1-6 (Provider Name)
    $pd1Segment = '';
    $pd1ProviderName = '';
    if (!empty($attFull)) {
        if (!empty($pdrow['att_lname'])) {
            $pd1ProviderName = hl7Text($pdrow['att_lname']);
            if (!empty($pdrow['att_fname'])) {
                $pd1ProviderName .= ', ' . hl7Text($pdrow['att_fname']);
            }
        }
        $pd1Segment = "PD1{$d1}1{$d1}{$d1}{$d1}{$attFull}{$d1}{$d1}{$pd1ProviderName}{$d0}";
    }

    // GT1 segment (patient as self-guarantor)
    // Per eCW ADT Inbound spec: GT1-5 has Add2, GT1-7 is N, GT1-11 uses numeric code (1=Self)
    // GT1-16/17: Employer name and address from employer_data table
    $empRow = sqlQuery(
        "SELECT name, street, street_line_2, city, state, postal_code " .
        "FROM employer_data WHERE pid = ? ORDER BY date DESC LIMIT 1",
        [$pdrow['pid'] ?? 0]
    ) ?: [];
    $gt1Segment = "GT1{$d1}1{$d1}{$d1}" .
        hl7Text($pdrow['lname'] ?? '') . $d2 . hl7Text($pdrow['fname'] ?? '') . $d2 . hl7Text($pdrow['mname'] ?? '') .
        "{$d1}{$d1}" .
        hl7Text($pdrow['street'] ?? '') . $d2 . hl7Text($pdrow['street_line_2'] ?? '') . $d2 . hl7Text($pdrow['city'] ?? '') . $d2 . hl7Text($pdrow['state'] ?? '') . $d2 . hl7Zip($pdrow['postal_code'] ?? '') .
        $d1 . (function_exists('hl7PhoneDigits') ? hl7PhoneDigits($pdrow['phone_home'] ?? '') : $phoneHomeRaw) .
        $d1 .
        $d1 . hl7Date($pdrow['DOB'] ?? '') .
        $d1 . hl7Sex($pdrow['sex'] ?? '') .
        "{$d1}{$d1}1{$d1}" . $ssRaw .
        str_repeat($d1, 3) .
        $d1 . hl7Text($empRow['name'] ?? '') .
        $d1 . hl7Text($empRow['street'] ?? '') . $d2 . hl7Text($empRow['street_line_2'] ?? '') . $d2 . hl7Text($empRow['city'] ?? '') . $d2 . hl7Text($empRow['state'] ?? '') . $d2 . hl7Zip($empRow['postal_code'] ?? '') .
        $d0;

    // NK1 segment (only if guardian data exists)
    $nk1Segment = '';
    $guardianName = trim($pdrow['guardiansname'] ?? '');
    if (!empty($guardianName)) {
        $nameParts = explode(' ', $guardianName, 2);
        if (count($nameParts) === 2) {
            $nk1Fname = $nameParts[0];
            $nk1Lname = $nameParts[1];
        } else {
            $nk1Lname = $nameParts[0];
            $nk1Fname = '';
        }
        $nk1Segment = "NK1{$d1}1{$d1}" .
            hl7Text($nk1Lname) . $d2 . hl7Text($nk1Fname) .
            $d1 . hl7Text($pdrow['guardianrelationship'] ?? '') .
            $d1 . hl7Text($pdrow['guardianaddress'] ?? '') . $d2 . $d2 .
                hl7Text($pdrow['guardiancity'] ?? '') . $d2 .
                hl7Text($pdrow['guardianstate'] ?? '') . $d2 .
                hl7Zip($pdrow['guardianpostalcode'] ?? '') .
            $d1 . (function_exists('hl7PhoneDigits') ? hl7PhoneDigits($pdrow['guardianphone'] ?? '') : '') .
            $d1 . (function_exists('hl7PhoneDigits') ? hl7PhoneDigits($pdrow['guardianworkphone'] ?? '') : '') .
            str_repeat($d1, 8) .
            $d1 . hl7Sex($pdrow['guardiansex'] ?? '') .
            "{$d1}{$d0}";
    }

    // IN1 segments (repeating — primary/secondary/tertiary)
    // Per eCW ADT Inbound spec: IN1-7 digits only, IN1-15 plan type, IN1-17 numeric code,
    // IN1-20 accept assignment (Y/N), IN1-21 COB priority
    $in1Segments = '';
    $pidVal = $pdrow['pid'] ?? 0;
    if (!empty($pidVal)) {
        // Ensure dependencies are loaded — patient.inc.php provides getEffectiveInsurances(),
        // gen_hl7_order.inc.php provides loadPayerInfo(). These may already be loaded but
        // require_once is safe to call redundantly.
        if (!function_exists('getEffectiveInsurances')) {
            require_once($GLOBALS['srcdir'] . '/patient.inc.php');
        }

        try {
            if (function_exists('loadPayerInfo')) {
                $payers = loadPayerInfo($pidVal);
                $setid = 0;
                foreach ($payers as $payer) {
                    if (empty($payer['data']['provider'])) {
                        continue;
                    }
                    $payerObj = $payer['object'];
                    $payerAddr = $payerObj->get_address();
                    // IN1-20: Map accept_assignment (TRUE → Y, FALSE → N)
                    $acceptAssign = '';
                    $rawAssign = $payer['data']['accept_assignment'] ?? '';
                    if (strtoupper($rawAssign) === 'TRUE') {
                        $acceptAssign = 'Y';
                    } elseif (strtoupper($rawAssign) === 'FALSE') {
                        $acceptAssign = 'N';
                    }
                    // IN1-17: Numeric relationship code per eCW Appendix 2.3
                    $relCode = function_exists('hl7RelationCode')
                        ? hl7RelationCode($payer['data']['subscriber_relationship'] ?? '')
                        : '1';
                    // IN1-16 is REQUIRED by eCW — fall back to the patient name when the
                    // policy carries no subscriber name (normal for "self" policies).
                    $insuredName = adt_in1_insured_name($payer['data'] ?? [], $pdrow, $d2);
                    adt_in1_warn_missing_required(
                        $pidVal,
                        $payer['company']['name'] ?? '',
                        $payer['data']['policy_number'] ?? '',
                        $insuredName
                    );
                    $in1Segments .= "IN1" .
                        $d1 . ++$setid .
                        $d1 . hl7Text(adt_in1_external_ins_id($payer['company']['id'] ?? '')) .
                        $d1 . hl7Text(adt_in1_external_ins_id($payer['company']['id'] ?? '')) .
                        $d1 . hl7Text($payer['company']['name']) .
                        $d1 . hl7Text($payerAddr->get_line1()) .
                            $d2 . hl7Text($payerAddr->get_line2()) .
                            $d2 . hl7Text($payerAddr->get_city()) .
                            $d2 . hl7Text($payerAddr->get_state()) .
                            $d2 . hl7Zip($payerAddr->get_zip()) .
                        $d1 .
                        $d1 . (function_exists('hl7PhoneDigits') ? hl7PhoneDigits($payerObj->get_phone()) : '') .
                        $d1 . hl7Text($payer['data']['group_number'] ?? '') .
                        $d1 . hl7Text($payer['data']['plan_name'] ?? '') .
                        $d1 . $d1 .
                        $d1 . hl7Date($payer['data']['date'] ?? '') .
                        $d1 . hl7Date($payer['data']['date_end'] ?? '') .
                        $d1 .
                        $d1 . adt_in1_plan_type_code($payer['data']['policy_type'] ?? '') .
                        $d1 . $insuredName .
                        $d1 . $relCode .
                        $d1 . hl7Date($payer['data']['subscriber_DOB'] ?? '') .
                        $d1 . hl7Text($payer['data']['subscriber_street'] ?? '') .
                            $d2 . $d2 . hl7Text($payer['data']['subscriber_city'] ?? '') .
                            $d2 . hl7Text($payer['data']['subscriber_state'] ?? '') .
                            $d2 . hl7Zip($payer['data']['subscriber_postal_code'] ?? '') .
                        $d1 . $acceptAssign .
                        $d1 . $setid .
                        str_repeat($d1, 14) .
                        $d1 . hl7Text($payer['data']['policy_number'] ?? '') .
                        str_repeat($d1, 6) .
                        $d1 . hl7Sex($payer['data']['subscriber_sex'] ?? '') .
                        $d0;
                }
            }
        } catch (\Throwable $e) {
            // loadPayerInfo or InsuranceCompany failed — log and fall through to direct SQL
            (new \OpenEMR\Common\Logging\SystemLogger())->errorLogCaller(
                "ADT IN1 build: loadPayerInfo failed, falling back to direct SQL",
                ['error' => $e->getMessage(), 'pid' => $pidVal]
            );
            $in1Segments = '';
        }

        // Fallback: if loadPayerInfo() returned no IN1 segments (function missing,
        // class error, empty result, or include issue), build IN1 from raw SQL data.
        if (empty($in1Segments)) {
            $in1Segments = adt_build_in1_from_sql($pidVal, $d0, $d1, $d2);
        }
    }

    return array(
        // Patient
        // PID-3 (EXT MRN): OpenEMR pid — always required for all event types
        // eCW rejects blank EXT MRN on A04 when PID-2 is not a known eCW account
        '{patient.pid}'        => $pdrow['pid'],
        '{patient.pubpid}'     => $pid2,
        // PID-4 (Alternate ID): same as PID-2 per eCW spec Appendix 3 samples
        '{patient.alt_id}'     => $pid2,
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
        '{patient.phone_home_raw}' => $phoneHomeRaw,
        '{patient.phone_biz_raw}'  => $phoneBizRaw,
        // Composite: phone^email (no trailing ^ when email is empty)
        '{patient.phone_email}'    => $phoneEmail,
        '{patient.ss}'         => hl7SSN($pdrow['ss'] ?? ''),
        '{patient.ss_raw}'     => $ssRaw,
        '{patient.email}'      => hl7Text($pdrow['email'] ?? ''),
        '{patient.race}'       => hl7Text(function_exists('hl7ListTitle') ? hl7ListTitle('race', $pdrow['race'] ?? '') : ($pdrow['race'] ?? '')),
        '{patient.ethnicity}'  => hl7Text(function_exists('hl7ListTitle') ? hl7ListTitle('ethnicity', $pdrow['ethnicity'] ?? '') : ($pdrow['ethnicity'] ?? '')),
        '{patient.language}'   => hl7Text(function_exists('hl7ListTitle') ? hl7ListTitle('language', $pdrow['language'] ?? '') : ($pdrow['language'] ?? '')),
        '{patient.marital_status}' => function_exists('hl7MaritalCode') ? hl7MaritalCode($pdrow['status'] ?? '') : hl7Text($pdrow['status'] ?? ''),
        '{patient.title}'          => hl7Text($pdrow['title'] ?? ''),
        '{patient.suffix}'         => hl7Text($pdrow['suffix'] ?? ''),
        '{patient.street_line_2}'  => hl7Text($pdrow['street_line_2'] ?? ''),
        '{patient.county}'         => hl7Text($pdrow['county'] ?? ''),
        '{patient.deceased_date}'  => hl7Date($pdrow['deceased_date'] ?? ''),
        '{patient.death_indicator}' => !empty($pdrow['deceased_date']) ? 'Y' : '',
        '{patient.marital_status_cap}' => function_exists('hl7MaritalCode') ? hl7MaritalCode($pdrow['status'] ?? '') : ucwords($pdrow['status'] ?? ''),
        '{patient.sexual_orientation}' => hl7Text(str_replace('comment_OTH', 'OTH', $pdrow['sexual_orientation'] ?? '')),
        '{patient.gender_identity}'    => hl7Text(str_replace('comment_OTH', 'OTH', $pdrow['gender_identity'] ?? '')),

        // Pre-built segments (include segment terminator, empty if not applicable)
        '{adt.pd1_segment}'  => $pd1Segment,
        '{adt.gt1_segment}'  => $gt1Segment,
        '{adt.nk1_segment}'  => $nk1Segment,
        '{adt.in1_segments}' => $in1Segments,

        // Attending provider (individual components)
        '{provider.att_npi}'   => hl7Text($pdrow['att_npi'] ?? ''),
        '{provider.att_lname}' => hl7Text($pdrow['att_lname'] ?? ''),
        '{provider.att_fname}' => hl7Text($pdrow['att_fname'] ?? ''),
        '{provider.att_mname}' => hl7Text($pdrow['att_mname'] ?? ''),
        // Composite: NPI^Last^First^MI or empty when no provider
        '{provider.att_full}'  => $attFull,

        // Referring provider (individual components)
        '{provider.ref_npi}'   => hl7Text($pdrow['ref_npi'] ?? ''),
        '{provider.ref_lname}' => hl7Text($pdrow['ref_lname'] ?? ''),
        '{provider.ref_fname}' => hl7Text($pdrow['ref_fname'] ?? ''),
        '{provider.ref_mname}' => hl7Text($pdrow['ref_mname'] ?? ''),
        // Composite: NPI^Last^First^MI or empty when no provider
        '{provider.ref_full}'  => $refFull,

        // Event
        '{event.type}' => $event_type,

        // Procedure provider / endpoint
        '{pp.send_app_id}' => $pprow['send_app_id'] ?? '',
        '{pp.send_fac_id}' => $pprow['send_fac_id'] ?? '',
        '{pp.recv_app_id}' => $pprow['recv_app_id'] ?? '',
        '{pp.recv_fac_id}' => $pprow['recv_fac_id'] ?? '',
        '{pp.DorP}'          => $pprow['DorP'] ?? 'P',
        '{pp.api_key_name}'  => $pprow['api_key_name'] ?? '',
        '{pp.api_key_value}' => $pprow['api_key_value'] ?? '',

        // System
        '{sys.timestamp}' => date('YmdHis', $today),
        '{sys.msgid}'     => $msgid,
        '{sys.date}'      => date('Ymd', $today),
    );
}

/**
 * Build the placeholder map for an SIU message.
 *
 * @param  array  $row         Appointment data row (includes patient, provider, facility fields from JOIN).
 * @param  array  $pprow       Procedure provider row.
 * @param  string $event_type  SIU event code (S12, S13, S15).
 * @param  int    $today       Unix timestamp for the message.
 * @return array               Associative array of {placeholder} => resolved value.
 */
function build_siu_placeholders($row, $pprow, $event_type, $today)
{
    $pc_eid = $row['pc_eid'] ?? 0;
    $msgid = 'SIU' . str_pad((string)$pc_eid, 8, "0", STR_PAD_LEFT) . date('His', $today);

    // Calculate start/end datetimes
    $eventDate = $row['pc_eventDate'] ?? date('Y-m-d');
    $startTime = $row['pc_startTime'] ?? '00:00:00';
    $endTime = $row['pc_endTime'] ?? '00:00:00';
    $start_datetime = date('YmdHis', strtotime($eventDate . ' ' . $startTime));
    $end_datetime = date('YmdHis', strtotime($eventDate . ' ' . $endTime));
    $duration_minutes = intval(($row['pc_duration'] ?? 0) / 60);

    $pid = $row['pid'] ?? $row['pc_pid'] ?? '';

    $pubpid = $row['pubpid'] ?? $pid;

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

    // Extract eCW appointment ID from hometext "[eCW:12345] ..." for SCH-2 (Filler ID).
    // eCW needs its own appointment ID to identify which appointment to cancel/modify.
    $ecw_filler_id = $pc_eid; // fallback to our eid
    $hometext = $row['pc_hometext'] ?? '';
    if (preg_match('/\[eCW:(\d+)\]/', $hometext, $m)) {
        $ecw_filler_id = $m[1];
    }

    // Clean reason: strip [eCW:...] prefix and \F\ metadata for outbound messages
    $clean_reason = $hometext;
    $clean_reason = preg_replace('/\[eCW:\d+\]\s*/', '', $clean_reason);
    $clean_reason = preg_replace('/\s*\\\\F\\\\.*$/', '', $clean_reason);
    $clean_reason = trim($clean_reason);

    return array(
        // Patient
        // PID-3: empty per eCW SIU Inbound spec samples (PID-2=eCW account, PID-3=empty, PID-4=account)
        '{patient.pid}'          => '',
        '{patient.pubpid}'       => $pubpid,
        '{patient.fname}'        => hl7Text($row['fname'] ?? ''),
        '{patient.lname}'        => hl7Text($row['lname'] ?? ''),
        '{patient.mname}'        => hl7Text($row['mname'] ?? ''),
        '{patient.dob}'          => hl7Date($row['DOB'] ?? ''),
        '{patient.sex}'          => hl7Sex($row['sex'] ?? ''),
        '{patient.street}'       => hl7Text($row['street'] ?? ''),
        '{patient.city}'         => hl7Text($row['city'] ?? ''),
        '{patient.state}'        => hl7Text($row['state'] ?? ''),
        '{patient.zip}'          => hl7Zip($row['postal_code'] ?? ''),
        '{patient.phone_home}'   => hl7PhoneDigits($row['phone_home'] ?? ''), // digits only per eCW spec
        '{patient.phone_biz}'    => hl7PhoneDigits($row['phone_biz'] ?? ''),  // digits only per eCW spec
        '{patient.ss}'           => hl7SSN($row['ss'] ?? ''),

        // Provider
        '{provider.npi}'   => hl7Text($row['provider_npi'] ?? ''),
        '{provider.fname}' => hl7Text($row['provider_fname'] ?? ''),
        '{provider.lname}' => hl7Text($row['provider_lname'] ?? ''),

        // Event
        '{event.type}' => $event_type,

        // Appointment
        '{appointment.eid}'            => $pc_eid,
        '{appointment.filler_id}'      => $ecw_filler_id,
        '{appointment.reason}'         => hl7Text($row['pc_apptreason'] ?? $clean_reason),
        '{appointment.category_id}'    => $row['pc_catid'] ?? '',
        '{appointment.category_name}'  => hl7Text($row['category_name'] ?? $row['pc_title'] ?? ''),
        '{appointment.duration}'       => $duration_minutes,
        '{appointment.start_datetime}' => $start_datetime,
        '{appointment.end_datetime}'   => $end_datetime,
        '{appointment.status}'         => $ecwStatus,

        // Facility
        '{facility.name}' => hl7Text($row['facility_name'] ?? ''),
        '{facility.code}' => hl7Text($row['facility_code'] ?? ''),

        // Procedure provider / endpoint
        '{pp.send_app_id}' => $pprow['send_app_id'] ?? '',
        '{pp.send_fac_id}' => $pprow['send_fac_id'] ?? '',
        '{pp.recv_app_id}' => $pprow['recv_app_id'] ?? '',
        '{pp.recv_fac_id}' => $pprow['recv_fac_id'] ?? '',
        '{pp.DorP}'          => $pprow['DorP'] ?? 'P',
        '{pp.api_key_name}'  => $pprow['api_key_name'] ?? '',
        '{pp.api_key_value}' => $pprow['api_key_value'] ?? '',

        // System
        '{sys.timestamp}' => date('YmdHis', $today),
        '{sys.msgid}'     => $msgid,
        '{sys.date}'      => date('Ymd', $today),
    );
}

/**
 * Build FT1 segments for DFT messages.
 *
 * @param  array  $charges        Array of billing charge rows.
 * @param  string $encounter_date Encounter date (Y-m-d format).
 * @param  array  $urow           Provider row (npi, lname, fname).
 * @return string                 All FT1 lines joined by \r (no trailing \r).
 */
function build_dft_ft1_segments($charges, $encounter_date, $urow)
{
    $d1 = '|';
    $d2 = '^';
    $ft1_lines = array();
    $setId = 0;

    foreach ($charges as $charge) {
        $setId++;

        $svc_date = hl7Date($encounter_date);
        $posting_date = hl7Date($charge['date'] ?? $encounter_date);
        $code = hl7Text($charge['code'] ?? '');
        $code_text = hl7Text($charge['code_text'] ?? '');
        $fee = number_format((float)($charge['fee'] ?? 0), 2, '.', '');
        $units = (int)($charge['units'] ?? 1);
        if ($units < 1) {
            $units = 1;
        }
        $modifier = hl7Text($charge['modifier'] ?? '');

        // Diagnosis codes (justify field contains colon-separated ICD codes)
        $justify_raw = $charge['justify'] ?? '';
        $diag_codes = array();
        if (!empty($justify_raw)) {
            $parts = explode(':', $justify_raw);
            foreach ($parts as $part) {
                $part = trim($part);
                if (!empty($part) && !preg_match('/^ICD\d+$/i', $part)) {
                    $diag_codes[] = hl7Text($part);
                }
            }
        }
        $diag_str = implode($d2, $diag_codes);

        $ft1_lines[] = "FT1" .
            $d1 . $setId .
            $d1 . $svc_date .
            $d1 . $posting_date .
            $d1 . "CG" .
            $d1 . $code . $d2 . $code_text .
            $d1 .
            $d1 . $fee .
            $d1 . $units .
            $d1 .
            $d1 .
            $d1 .
            $d1 .
            $d1 .
            $d1 .
            $d1 .
            $d1 . $modifier .
            $d1 .
            $d1 .
            $d1 .
            $d1 . hl7Text($urow['npi'] ?? '') .
                $d2 . hl7Text($urow['lname'] ?? '') .
                $d2 . hl7Text($urow['fname'] ?? '') .
            $d1 .
            $d1 .
            $d1 .
            $d1 .
            $d1 . $diag_str;
    }

    return implode("\r", $ft1_lines);
}

/**
 * Build the placeholder map for a DFT^P03 message.
 *
 * @param  array  $pdrow   Patient data row from patient_data table.
 * @param  array  $pprow   Procedure provider row.
 * @param  array  $encrow  Encounter row (encounter, date, provider_id).
 * @param  array  $urow    Provider row (npi, lname, fname).
 * @param  array  $charges Array of billing charge rows.
 * @param  int    $today   Unix timestamp for the message.
 * @return array           Associative array of {placeholder} => resolved value.
 */
function build_dft_placeholders($pdrow, $pprow, $encrow, $urow, $charges, $today)
{
    $encounter_id = $encrow['encounter'] ?? 0;
    $msgid = 'DFT' . str_pad((string)$encounter_id, 8, "0", STR_PAD_LEFT) . date('His', $today);
    $encounter_date = $encrow['date'] ?? date('Y-m-d');

    // Build FT1 segments
    $ft1_segments = build_dft_ft1_segments($charges, $encounter_date, $urow);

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
        '{provider.npi}'   => hl7Text($urow['npi'] ?? ''),
        '{provider.fname}' => hl7Text($urow['fname'] ?? ''),
        '{provider.lname}' => hl7Text($urow['lname'] ?? ''),

        // Event
        '{event.type}' => 'P03',

        // Encounter
        '{encounter.id}'   => $encounter_id,
        '{encounter.date}' => hl7Date($encounter_date),

        // Charges (pre-built FT1 segments)
        '{charge.ft1_segments}' => $ft1_segments,

        // Procedure provider / endpoint
        '{pp.send_app_id}' => $pprow['send_app_id'] ?? '',
        '{pp.send_fac_id}' => $pprow['send_fac_id'] ?? '',
        '{pp.recv_app_id}' => $pprow['recv_app_id'] ?? '',
        '{pp.recv_fac_id}' => $pprow['recv_fac_id'] ?? '',
        '{pp.DorP}'          => $pprow['DorP'] ?? 'P',
        '{pp.api_key_name}'  => $pprow['api_key_name'] ?? '',
        '{pp.api_key_value}' => $pprow['api_key_value'] ?? '',

        // System
        '{sys.timestamp}' => date('YmdHis', $today),
        '{sys.msgid}'     => $msgid,
        '{sys.date}'      => date('Ymd', $today),
    );
}

/**
 * IN1-16 (Name of Insured) — "Last^First^MI".
 *
 * Per the eCW ADT Inbound spec IN1.16 is REQUIRED, and eCW silently discards the entire
 * IN1 segment when it arrives blank (the insurance never appears on the eCW patient).
 * OpenEMR routinely leaves subscriber_lname/subscriber_fname empty — for a "self" policy
 * the subscriber *is* the patient — so fall back to the patient's own name rather than
 * emitting an empty "^^".
 *
 * @param  array  $ins    Insurance row (subscriber_lname / _fname / _mname)
 * @param  array  $pdrow  Patient row (lname / fname / mname)
 * @param  string $d2     Component separator (^)
 * @return string         Last^First^MI
 */
function adt_in1_insured_name(array $ins, array $pdrow, $d2)
{
    $lname = trim((string)($ins['subscriber_lname'] ?? ''));
    $fname = trim((string)($ins['subscriber_fname'] ?? ''));
    $mname = trim((string)($ins['subscriber_mname'] ?? ''));

    if ($lname === '' && $fname === '') {
        $lname = (string)($pdrow['lname'] ?? '');
        $fname = (string)($pdrow['fname'] ?? '');
        $mname = (string)($pdrow['mname'] ?? '');
    }

    return hl7Text($lname) . $d2 . hl7Text($fname) . $d2 . hl7Text($mname);
}

/**
 * IN1-2 (Insurance Plan ID) — the payer's *external* id.
 *
 * eCW places the insurance company id in IN1-2 (not IN1-3). Their inbound parser
 * resolves the policy against its own insurance master with it. OpenEMR's
 * internal insurance_companies.id is meaningless to eCW, so prefer the payer id an admin
 * has recorded (cms_id, then the X12 receiver id) and only fall back to the internal id so
 * the required field is never empty.
 *
 * @param  int|string $companyId  insurance_companies.id
 * @return string                 External payer id, or the internal id as a last resort
 */
function adt_in1_external_ins_id($companyId)
{
    if (empty($companyId)) {
        return '';
    }

    $row = sqlQuery(
        "SELECT cms_id, x12_receiver_id FROM insurance_companies WHERE id = ?",
        [$companyId]
    );
    foreach (['cms_id', 'x12_receiver_id'] as $col) {
        $val = trim((string)($row[$col] ?? ''));
        if ($val !== '') {
            return $val;
        }
    }

    return (string)$companyId;
}

/**
 * IN1-15 (Plan Type) — eCW "plan type or source of payment" code.
 *
 * eCW expects its own code set (CI, HM, PP, MB, MC, WC, ...). OpenEMR's
 * insurance_data.policy_type is a *different* code set — the 837p Medicare
 * secondary-payer codes ('', '12'..'47') — so passing it through verbatim sends eCW a
 * value it cannot interpret. Emit a value only when it is already an eCW code, when it
 * maps cleanly from OpenEMR's code set, or when it is one of the legacy text values that
 * an earlier build of the inbound parser wrote into this column.
 *
 * @param  string $policyType  insurance_data.policy_type
 * @return string              eCW plan type code, or '' when not expressible
 */
function adt_in1_plan_type_code($policyType)
{
    $val = strtoupper(trim((string)$policyType));
    if ($val === '') {
        return '';
    }

    // Already an eCW plan type code — pass through.
    if (in_array($val, ['CI', 'HM', 'PP', 'MB', 'MA', 'MC', 'CH', 'VA', 'WC', 'OF', 'TV'], true)) {
        return $val;
    }

    $map = [
        // OpenEMR 837p Medicare secondary-payer codes with an eCW equivalent
        '15'           => 'WC',   // Workers' Compensation
        '42'           => 'VA',   // Veteran's Administration
        '16'           => 'OF',   // Public Health Service / other federal agency
        // Legacy text values written by earlier inbound IN1 parsing
        'COMMERCIAL'   => 'CI',
        'HMO'          => 'HM',
        'PPO'          => 'PP',
        'MEDICARE'     => 'MB',
        'MEDICAID'     => 'MC',
        'CHAMPUS'      => 'CH',
        'VA'           => 'VA',
        'WORKERS_COMP' => 'WC',
        'OTHER_FECA'   => 'OF',
        'FECA'         => 'TV',
    ];

    return $map[$val] ?? '';
}

/**
 * Log the eCW-REQUIRED IN1 fields that we are about to send empty.
 *
 * eCW drops the insurance without reporting an error, so without this the only symptom is
 * "Insurance (0)" on the eCW patient with a Success status on our side.
 *
 * @param  int    $pid           Patient ID
 * @param  string $companyName   Insurance company name (IN1-4)
 * @param  string $policyNumber  Policy / subscriber number (IN1-36)
 * @param  string $insuredName   Assembled IN1-16 value (Last^First^MI)
 */
function adt_in1_warn_missing_required($pid, $companyName, $policyNumber, $insuredName)
{
    $missing = [];
    if (trim((string)$policyNumber) === '') {
        $missing[] = 'IN1-36 policy/subscriber number';
    }
    if (trim(str_replace('^', '', (string)$insuredName)) === '') {
        $missing[] = 'IN1-16 name of insured';
    }
    if (empty($missing)) {
        return;
    }

    (new \OpenEMR\Common\Logging\SystemLogger())->warning(
        "ADT IN1: required field(s) empty — eCW will discard this insurance: " . implode(', ', $missing),
        ['pid' => $pid, 'company' => $companyName]
    );
}

/**
 * Fallback: build IN1 segments directly from SQL when loadPayerInfo() is
 * unavailable or returns no data.  Queries insurance_data and insurance_companies
 * tables directly, bypassing the InsuranceCompany ORM object chain.
 *
 * @param  int    $pid  Patient ID
 * @param  string $d0   Segment terminator (\r)
 * @param  string $d1   Field separator (|)
 * @param  string $d2   Component separator (^)
 * @return string       IN1 segment(s) or empty string
 */
function adt_build_in1_from_sql($pid, $d0, $d1, $d2)
{
    $in1 = '';
    $setid = 0;

    // Patient name backs the REQUIRED IN1-16 when the policy has no subscriber name
    $pdrow = sqlQuery("SELECT lname, fname, mname FROM patient_data WHERE pid = ?", [$pid]) ?: [];

    // Query all insurance_data for this patient (no date filter — get everything)
    $insRows = sqlStatement(
        "SELECT id.*, ic.name AS company_name, ic.cms_id, " .
        "a.line1, a.line2, a.city, a.state, a.zip " .
        "FROM insurance_data id " .
        "LEFT JOIN insurance_companies ic ON ic.id = id.provider " .
        "LEFT JOIN addresses a ON a.foreign_id = ic.id " .
        "WHERE id.pid = ? AND id.provider IS NOT NULL AND id.provider != '' AND id.provider != '0' " .
        "ORDER BY FIELD(id.type, 'primary', 'secondary', 'tertiary'), id.date DESC",
        [$pid]
    );

    // Track which types we've already emitted (only emit the latest per type)
    $emitted = [];
    while ($row = sqlFetchArray($insRows)) {
        $type = $row['type'] ?? '';
        if (isset($emitted[$type])) {
            continue;
        }
        $emitted[$type] = true;

        // IN1-20: Map accept_assignment (TRUE -> Y, FALSE -> N)
        $acceptAssign = '';
        $rawAssign = $row['accept_assignment'] ?? '';
        if (strtoupper($rawAssign) === 'TRUE') {
            $acceptAssign = 'Y';
        } elseif (strtoupper($rawAssign) === 'FALSE') {
            $acceptAssign = 'N';
        }

        // IN1-17: Relationship code
        $relCode = function_exists('hl7RelationCode')
            ? hl7RelationCode($row['subscriber_relationship'] ?? '')
            : '1';

        // Phone digits from insurance_companies phone_numbers table
        $companyPhone = '';
        if (!empty($row['provider'])) {
            $phoneRow = sqlQuery(
                "SELECT CONCAT(area_code, prefix, number) AS phone FROM phone_numbers " .
                "WHERE foreign_id = ? AND type = 2 LIMIT 1",
                [$row['provider']]
            );
            $companyPhone = $phoneRow['phone'] ?? '';
        }

        // IN1-16 is REQUIRED by eCW — fall back to the patient name when the policy
        // carries no subscriber name (normal for "self" policies).
        $insuredName = adt_in1_insured_name($row, $pdrow, $d2);
        adt_in1_warn_missing_required(
            $pid,
            $row['company_name'] ?? '',
            $row['policy_number'] ?? '',
            $insuredName
        );

        $in1 .= "IN1" .
            $d1 . ++$setid .
            $d1 . hl7Text(adt_in1_external_ins_id($row['provider'] ?? '')) .
            $d1 . hl7Text(adt_in1_external_ins_id($row['provider'] ?? '')) .
            $d1 . hl7Text($row['company_name'] ?? '') .
            $d1 . hl7Text($row['line1'] ?? '') .
                $d2 . hl7Text($row['line2'] ?? '') .
                $d2 . hl7Text($row['city'] ?? '') .
                $d2 . hl7Text($row['state'] ?? '') .
                $d2 . hl7Zip($row['zip'] ?? '') .
            $d1 .
            $d1 . (function_exists('hl7PhoneDigits') ? hl7PhoneDigits($companyPhone) : $companyPhone) .
            $d1 . hl7Text($row['group_number'] ?? '') .
            $d1 . hl7Text($row['plan_name'] ?? '') .
            $d1 . $d1 .
            $d1 . hl7Date($row['date'] ?? '') .
            $d1 . hl7Date($row['date_end'] ?? '') .
            $d1 .
            $d1 . adt_in1_plan_type_code($row['policy_type'] ?? '') .
            $d1 . $insuredName .
            $d1 . $relCode .
            $d1 . hl7Date($row['subscriber_DOB'] ?? '') .
            $d1 . hl7Text($row['subscriber_street'] ?? '') .
                $d2 . $d2 . hl7Text($row['subscriber_city'] ?? '') .
                $d2 . hl7Text($row['subscriber_state'] ?? '') .
                $d2 . hl7Zip($row['subscriber_postal_code'] ?? '') .
            $d1 . $acceptAssign .
            $d1 . $setid .
            str_repeat($d1, 14) .
            $d1 . hl7Text($row['policy_number'] ?? '') .
            str_repeat($d1, 6) .
            $d1 . hl7Sex($row['subscriber_sex'] ?? '') .
            $d0;
    }

    if (!empty($in1)) {
        (new \OpenEMR\Common\Logging\SystemLogger())->debug(
            "ADT IN1 build: fallback SQL produced " . count($emitted) . " IN1 segment(s)",
            ['pid' => $pid, 'types' => array_keys($emitted)]
        );
    }

    return $in1;
}
