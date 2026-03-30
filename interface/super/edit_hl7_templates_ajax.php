<?php

/**
 * HL7 Message Template AJAX Handler
 *
 * Handles preview requests for the HL7 template editor.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;

header('Content-Type: application/json');

if (!AclMain::aclCheckCore('admin', 'super')) {
    echo json_encode(array('success' => false, 'error' => xl('Not Authorized')));
    exit;
}

if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '')) {
    echo json_encode(array('success' => false, 'error' => xl('CSRF token validation failed')));
    exit;
}

require_once("$srcdir/hl7_template_engine.inc.php");

$action = $_POST['action'] ?? '';

if ($action === 'preview') {
    $template_body = $_POST['template_body'] ?? '';

    if (empty($template_body)) {
        echo json_encode(array('success' => false, 'error' => xl('Template body is empty')));
        exit;
    }

    // Convert textarea newlines to \r for HL7
    $template_body = str_replace("\r\n", "\r", $template_body);
    $template_body = str_replace("\n", "\r", $template_body);

    // Use sample data for preview
    $placeholders = build_sample_placeholders();

    // Resolve the template
    $preview = resolve_hl7_template($template_body, $placeholders);

    echo json_encode(array('success' => true, 'preview' => $preview));
    exit;
}

echo json_encode(array('success' => false, 'error' => xl('Unknown action')));
