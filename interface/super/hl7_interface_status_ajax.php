<?php

/**
 * HL7 Interface Status Dashboard AJAX Handler
 *
 * Provides data for the HL7 Interface Status dashboard:
 * - overview: per-interface last activity and endpoint info
 * - counters: today + 7-day message counts by event type
 * - activity_log: recent HL7 log entries with decoded comments
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Crypto\CryptoGen;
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

// Event-to-interface mapping
// Note: proc_order_xmit is excluded to avoid double-counting successful outbound pushes
$EVENT_MAP = [
    'adt_patient_push'  => ['ADT', 'out'],
    'siu_appt_push'     => ['SIU', 'out'],
    'dft_charge_push'   => ['DFT', 'out'],
    'mdm_doc_push'      => ['MDM', 'out'],
    'pn_push'           => ['PN',  'out'],
    'mllp_receive'      => ['HL7', 'in'],
    'mllp_adt_receive'  => ['ADT', 'in'],
    'mllp_siu_receive'  => ['SIU', 'in'],
    'mllp_dft_receive'  => ['DFT', 'in'],
    'mllp_listener'     => ['SYS', 'sys'],
];

$ALL_EVENTS = array_keys($EVENT_MAP);

/**
 * Decode a log comment, handling encryption and base64 encoding.
 * Pattern from interface/logview/logview.php:321-380
 */
function decodeLogComment($comments, $encrypt, $version, $cryptoGen)
{
    if (empty($comments)) {
        return '';
    }

    if ($encrypt === 'Yes') {
        if ($version >= 3) {
            if (extension_loaded('openssl')) {
                $decoded = $cryptoGen->decryptStandard($comments);
                return ($decoded !== false) ? $decoded : '[encrypted]';
            }
            return '[openssl not available]';
        } elseif ($version == 2) {
            if (extension_loaded('openssl')) {
                $decoded = $cryptoGen->aes256DecryptTwo($comments);
                return ($decoded !== false) ? $decoded : '[encrypted]';
            }
            return '[openssl not available]';
        } elseif ($version == 1) {
            if (extension_loaded('openssl')) {
                return $cryptoGen->aes256DecryptOne($comments);
            }
            return '[openssl not available]';
        } else {
            if (extension_loaded('mcrypt')) {
                return $cryptoGen->aes256Decrypt_mycrypt($comments);
            }
            return '[mcrypt not available]';
        }
    }

    // base64 decode for OpenEMR 6.0.0+ (version >= 4) when not encrypted
    if ($version >= 4) {
        return base64_decode($comments);
    }

    return $comments;
}

/**
 * Build a SQL IN clause placeholder string and flat param array for events.
 */
function buildEventInClause($events)
{
    $placeholders = implode(',', array_fill(0, count($events), '?'));
    return $placeholders;
}

$action = $_POST['action'] ?? '';

switch ($action) {
    case 'overview':
        handleOverview();
        break;
    case 'counters':
        handleCounters();
        break;
    case 'activity_log':
        handleActivityLog();
        break;
    default:
        echo json_encode(array('success' => false, 'error' => xl('Unknown action')));
        break;
}

/**
 * Overview: per-interface last activity timestamp + endpoint info
 */
function handleOverview()
{
    global $EVENT_MAP;

    $interfaces = [];

    // Group events by interface type + direction
    $ifaceEvents = [];
    foreach ($EVENT_MAP as $event => $info) {
        $key = $info[0] . '_' . $info[1];
        if (!isset($ifaceEvents[$key])) {
            $ifaceEvents[$key] = [
                'type' => $info[0],
                'direction' => $info[1],
                'events' => [],
            ];
        }
        $ifaceEvents[$key]['events'][] = $event;
    }

    foreach ($ifaceEvents as $key => $iface) {
        $placeholders = buildEventInClause($iface['events']);
        $sql = "SELECT `date` FROM `log` WHERE `event` IN ($placeholders) ORDER BY `date` DESC LIMIT 1";
        $row = sqlQuery($sql, $iface['events']);
        $lastActivity = $row['date'] ?? null;

        $interfaces[$key] = [
            'type' => $iface['type'],
            'direction' => $iface['direction'],
            'last_activity' => $lastActivity,
        ];
    }

    echo json_encode(['success' => true, 'interfaces' => $interfaces]);
}

/**
 * Counters: today + 7-day counts grouped by event type and success status
 */
function handleCounters()
{
    global $ALL_EVENTS;

    $today = date('Y-m-d') . ' 00:00:00';
    $sevenDaysAgo = date('Y-m-d', strtotime('-7 days')) . ' 00:00:00';

    $placeholders = buildEventInClause($ALL_EVENTS);

    // Today counts
    $sqlToday = "SELECT `event`, `success`, COUNT(*) as cnt FROM `log` WHERE `date` >= ? AND `event` IN ($placeholders) GROUP BY `event`, `success`";
    $paramsToday = array_merge([$today], $ALL_EVENTS);
    $resToday = sqlStatement($sqlToday, $paramsToday);
    $todayCounts = [];
    while ($row = sqlFetchArray($resToday)) {
        $todayCounts[] = [
            'event' => $row['event'],
            'success' => (int)$row['success'],
            'count' => (int)$row['cnt'],
        ];
    }

    // 7-day counts
    $sql7d = "SELECT `event`, `success`, COUNT(*) as cnt FROM `log` WHERE `date` >= ? AND `event` IN ($placeholders) GROUP BY `event`, `success`";
    $params7d = array_merge([$sevenDaysAgo], $ALL_EVENTS);
    $res7d = sqlStatement($sql7d, $params7d);
    $weekCounts = [];
    while ($row = sqlFetchArray($res7d)) {
        $weekCounts[] = [
            'event' => $row['event'],
            'success' => (int)$row['success'],
            'count' => (int)$row['cnt'],
        ];
    }

    echo json_encode([
        'success' => true,
        'today' => $todayCounts,
        'week' => $weekCounts,
    ]);
}

/**
 * Activity log: recent HL7 log entries with decoded comments
 */
function handleActivityLog()
{
    global $EVENT_MAP, $ALL_EVENTS;

    $filterType = $_POST['filter_type'] ?? '';
    $filterDirection = $_POST['filter_direction'] ?? '';
    $filterDateStart = $_POST['filter_date_start'] ?? '';
    $filterDateEnd = $_POST['filter_date_end'] ?? '';

    // Build filtered event list
    $filteredEvents = $ALL_EVENTS;
    if (!empty($filterType) || !empty($filterDirection)) {
        $filteredEvents = [];
        foreach ($EVENT_MAP as $event => $info) {
            $matchType = empty($filterType) || $info[0] === $filterType;
            $matchDir = empty($filterDirection) || $info[1] === $filterDirection;
            if ($matchType && $matchDir) {
                $filteredEvents[] = $event;
            }
        }
    }

    if (empty($filteredEvents)) {
        echo json_encode(['success' => true, 'entries' => []]);
        return;
    }

    $placeholders = buildEventInClause($filteredEvents);
    $params = $filteredEvents;
    $whereClauses = ["`l`.`event` IN ($placeholders)"];

    if (!empty($filterDateStart)) {
        $whereClauses[] = "`l`.`date` >= ?";
        $params[] = $filterDateStart . ' 00:00:00';
    }
    if (!empty($filterDateEnd)) {
        $whereClauses[] = "`l`.`date` <= ?";
        $params[] = $filterDateEnd . ' 23:59:59';
    }

    $where = implode(' AND ', $whereClauses);

    $sql = "SELECT `l`.`id`, `l`.`date`, `l`.`event`, `l`.`success`, `l`.`comments`, `l`.`user`,
                   `el`.`encrypt`, `el`.`version`
            FROM `log` `l`
            LEFT JOIN `log_comment_encrypt` `el` ON `el`.`log_id` = `l`.`id`
            WHERE $where
            ORDER BY `l`.`date` DESC
            LIMIT 200";

    $res = sqlStatement($sql, $params);
    $cryptoGen = new CryptoGen();
    $entries = [];

    while ($row = sqlFetchArray($res)) {
        $encrypt = $row['encrypt'] ?? 'No';
        $version = (int)($row['version'] ?? 0);
        $decodedComment = decodeLogComment($row['comments'], $encrypt, $version, $cryptoGen);
        // Clean binary artifacts from decoded comment
        $decodedComment = mb_convert_encoding($decodedComment, 'UTF-8', 'UTF-8');

        $eventInfo = $EVENT_MAP[$row['event']] ?? ['UNK', '?'];

        $entries[] = [
            'id' => (int)$row['id'],
            'date' => $row['date'],
            'event' => $row['event'],
            'type' => $eventInfo[0],
            'direction' => $eventInfo[1],
            'success' => (int)$row['success'],
            'user' => $row['user'] ?? '',
            'details' => $decodedComment,
        ];
    }

    echo json_encode(['success' => true, 'entries' => $entries]);
}
