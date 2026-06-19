<?php

/**
 * HL7 Interface Connection Test AJAX Handler
 *
 * Tests TCP connectivity to a procedure provider's MLLP endpoint.
 * Does NOT send HL7 data — only verifies that the host:port is reachable.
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

$ppid = intval($_POST['ppid'] ?? 0);
if ($ppid <= 0) {
    echo json_encode(array('success' => false, 'error' => xl('Invalid provider ID')));
    exit;
}

// Look up the procedure provider
$provider = sqlQuery("SELECT name, remote_host FROM procedure_providers WHERE ppid = ?", array($ppid));
if (empty($provider)) {
    echo json_encode(array('success' => false, 'error' => xl('Provider not found')));
    exit;
}

$remoteHost = trim($provider['remote_host'] ?? '');
if (empty($remoteHost)) {
    echo json_encode(array('success' => false, 'error' => xl('No remote host configured for this provider')));
    exit;
}

// Parse host:port
$parts = explode(':', $remoteHost);
$host = $parts[0];
$port = isset($parts[1]) ? intval($parts[1]) : 0;

if (empty($host) || $port <= 0) {
    echo json_encode(array('success' => false, 'error' => xl('Invalid host:port format') . ': ' . text($remoteHost)));
    exit;
}

// Attempt TCP socket connection with 5-second timeout
$errno = 0;
$errstr = '';
$conn = @stream_socket_client(
    "tcp://{$host}:{$port}",
    $errno,
    $errstr,
    5 // timeout in seconds
);

if ($conn) {
    fclose($conn);
    echo json_encode(array(
        'success' => true,
        'message' => xl('Connected to') . ' ' . text($host) . ':' . text($port)
    ));
} else {
    echo json_encode(array(
        'success' => false,
        'error' => xl('Connection failed') . ': ' . text($errstr) . ' (' . text($host) . ':' . text($port) . ')'
    ));
}
