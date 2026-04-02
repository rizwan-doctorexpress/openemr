<?php

/**
 * Functions to support HL7 MDM (Medical Document Management) message generation.
 *
 * Uses the HL7 Message Template Engine to generate configurable MDM messages:
 *   - MDM^T02: Original document notification (new upload)
 *   - MDM^T10: Document replacement notification (file replaced)
 *
 * Templates are managed via Admin > System > HL7 Message Templates.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Ensure $webserver_root is set (needed by gen_hl7_order.inc.php)
if (empty($webserver_root)) {
    $webserver_root = $GLOBALS['webserver_root'] ?? dirname(__DIR__, 2);
}

// Load the template engine (which also loads gen_hl7_order.inc.php for HL7 helpers)
require_once(dirname(__DIR__, 2) . "/library/hl7_template_engine.inc.php");

/**
 * Generate an HL7 MDM message for a patient document.
 *
 * @param  int    $document_id  Document ID from the documents table.
 * @param  int    $ppid         Procedure provider ID (MDM endpoint configuration).
 * @param  string &$out         Container for the generated HL7 text.
 * @param  string $message_type HL7 message type: 'MDM^T02' (new) or 'MDM^T10' (replace).
 * @return string               Error text, or empty string if no errors.
 */
function gen_hl7_mdm($document_id, $ppid, &$out, $message_type = 'MDM^T02')
{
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

    // Load category name and report code for TXA-2 document type
    // If a global override is set, use that (format: "CODE^Name" or just "Name")
    $txa2_override = trim($GLOBALS['mdm_push_txa2_override'] ?? '');
    if (!empty($txa2_override)) {
        if (strpos($txa2_override, '^') !== false) {
            $parts = explode('^', $txa2_override, 2);
            $cat_code = $parts[0];
            $cat_name = $parts[1];
        } else {
            $cat_code = '';
            $cat_name = $txa2_override;
        }
    } else {
        $catrow = sqlQuery(
            "SELECT c.name, c.codes FROM categories c " .
            "JOIN categories_to_documents ctd ON ctd.category_id = c.id " .
            "WHERE ctd.document_id = ?",
            array($document_id)
        );
        $cat_name = $catrow['name'] ?? 'Clinical Document';
        $cat_code = $catrow['codes'] ?? '';
    }

    // Get the document owner/provider info
    $owner_id = $doc->get_owner() ?: ($_SESSION['authUserID'] ?? 0);
    $urow = sqlQuery(
        "SELECT fname, lname, npi FROM users WHERE id = ?",
        array($owner_id)
    );

    // Load message template (T02 or T10 depending on message type)
    if ($message_type === 'MDM^T10') {
        $template_id = (int)($GLOBALS['mdm_push_template_id_t10'] ?? 0);
    } else {
        $template_id = (int)($GLOBALS['mdm_push_template_id'] ?? 0);
    }
    $template = load_hl7_template($message_type, $template_id);
    if ($template === false) {
        return xl('No active MDM message template found. Configure one at Admin > System > HL7 Message Templates.') . " ($message_type)";
    }

    // Build placeholder map and resolve template
    $placeholders = build_mdm_placeholders($pdrow, $pprow, $doc, $urow, $cat_name, $cat_code, $document_id, $today);
    $out = resolve_hl7_template($template, $placeholders);

    return '';
}
