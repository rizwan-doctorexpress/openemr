<?php

/**
 * HL7 Interface Status Dashboard
 *
 * Provides operational visibility into all HL7 interfaces:
 * - Interface overview cards with status indicators
 * - Message counters (today and 7-day)
 * - Recent activity log with filtering
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Core\Header;

if (!AclMain::aclCheckCore('admin', 'super')) {
    echo (new TwigContainer(null, $GLOBALS['kernel']))->getTwig()->render('core/unauthorized.html.twig', ['pageTitle' => xl("HL7 Interface Status")]);
    exit;
}

// Gather interface configuration from globals
$interfaces = [
    'ADT' => [
        'label' => xl('ADT Patient Push'),
        'direction' => 'out',
        'enabled' => !empty($GLOBALS['adt_push_enabled']),
        'provider_id' => $GLOBALS['adt_push_provider_id'] ?? '',
    ],
    'SIU' => [
        'label' => xl('SIU Appointment Push'),
        'direction' => 'out',
        'enabled' => !empty($GLOBALS['siu_push_enabled']),
        'provider_id' => $GLOBALS['siu_push_provider_id'] ?? '',
    ],
    'DFT' => [
        'label' => xl('DFT Billing Push'),
        'direction' => 'out',
        'enabled' => !empty($GLOBALS['dft_push_enabled']),
        'provider_id' => $GLOBALS['dft_push_provider_id'] ?? '',
    ],
    'MDM' => [
        'label' => xl('MDM Document Push'),
        'direction' => 'out',
        'enabled' => !empty($GLOBALS['mdm_push_enabled']),
        'provider_id' => $GLOBALS['mdm_push_provider_id'] ?? '',
    ],
    'PN' => [
        'label' => xl('Progress Notes Push'),
        'direction' => 'out',
        'enabled' => !empty($GLOBALS['pn_push_enabled']),
        'provider_id' => $GLOBALS['pn_push_provider_id'] ?? '',
    ],
    'MLLP' => [
        'label' => xl('MLLP Listener'),
        'direction' => 'in',
        'enabled' => !empty($GLOBALS['mllp_listener_enabled']),
        'provider_id' => '',
        'port' => $GLOBALS['mllp_listener_port'] ?? '6661',
    ],
];

// Look up endpoint info from procedure_providers for outbound interfaces
foreach ($interfaces as $key => &$iface) {
    $iface['endpoint'] = '';
    if ($iface['direction'] === 'out' && !empty($iface['provider_id'])) {
        $ppRow = sqlQuery(
            "SELECT `name`, `remote_host`, `protocol` FROM `procedure_providers` WHERE `ppid` = ?",
            [$iface['provider_id']]
        );
        if (!empty($ppRow)) {
            $iface['endpoint'] = $ppRow['remote_host'] ?? '';
            $iface['provider_name'] = $ppRow['name'] ?? '';
        }
    } elseif ($key === 'MLLP') {
        $iface['endpoint'] = '0.0.0.0:' . ($iface['port'] ?? '6661');
    }
}
unset($iface);

$csrfToken = CsrfUtils::collectCsrfToken();
?>
<html>
<head>
    <title><?php echo xlt('HL7 Interface Status'); ?></title>
    <?php Header::setupHeader(['common', 'datatables', 'datatables-bs']); ?>
    <style>
        .status-dot {
            display: inline-block;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            margin-right: 6px;
        }
        .status-green { background-color: #28a745; }
        .status-amber { background-color: #ffc107; }
        .status-red { background-color: #dc3545; }
        .status-gray { background-color: #6c757d; }
        .iface-card {
            min-height: 160px;
        }
        .iface-card .card-body {
            padding: 0.75rem;
        }
        .iface-card .card-title {
            font-size: 0.95rem;
            font-weight: 600;
            margin-bottom: 0.25rem;
        }
        .iface-card .iface-detail {
            font-size: 0.8rem;
            color: #6c757d;
            margin-bottom: 2px;
        }
        .iface-card .last-activity {
            font-size: 0.75rem;
            color: #888;
            margin-top: 4px;
        }
        .counter-table th, .counter-table td {
            text-align: center;
            padding: 0.4rem 0.6rem;
        }
        .counter-table th:first-child, .counter-table td:first-child {
            text-align: left;
        }
        .badge-out { background-color: #007bff; color: #fff; }
        .badge-in { background-color: #28a745; color: #fff; }
        .badge-sys { background-color: #6c757d; color: #fff; }
    </style>
</head>
<body class="body_top">
    <div class="container-fluid mt-3">
        <div class="row mb-3">
            <div class="col-12">
                <h4><?php echo xlt('HL7 Interface Status'); ?></h4>
            </div>
        </div>

        <!-- Section A: Interface Overview Cards -->
        <div class="row mb-4" id="interface-cards">
            <?php foreach ($interfaces as $key => $iface) :
                // Determine initial status dot color
                if (empty($iface['provider_id']) && $key !== 'MLLP') {
                    $dotClass = 'status-gray';
                    $statusText = xl('Not configured');
                } elseif (!$iface['enabled']) {
                    $dotClass = 'status-red';
                    $statusText = xl('Disabled');
                } else {
                    // Will be updated via AJAX; default to amber until we know
                    $dotClass = 'status-amber';
                    $statusText = xl('Enabled');
                }
            ?>
            <div class="col-lg-2 col-md-4 col-sm-6 mb-3">
                <div class="card iface-card" id="card-<?php echo attr($key); ?>">
                    <div class="card-body">
                        <div class="card-title">
                            <span class="status-dot <?php echo attr($dotClass); ?>" id="dot-<?php echo attr($key); ?>"></span>
                            <?php echo text($key); ?>
                        </div>
                        <div class="iface-detail"><?php echo text($iface['label']); ?></div>
                        <div>
                            <?php if ($iface['enabled']) : ?>
                                <span class="badge badge-success"><?php echo xlt('Enabled'); ?></span>
                            <?php elseif (!empty($iface['provider_id']) || $key === 'MLLP') : ?>
                                <span class="badge badge-danger"><?php echo xlt('Disabled'); ?></span>
                            <?php else : ?>
                                <span class="badge badge-secondary"><?php echo xlt('Not Configured'); ?></span>
                            <?php endif; ?>
                            <span class="badge <?php echo ($iface['direction'] === 'out') ? 'badge-out' : 'badge-in'; ?>">
                                <?php echo ($iface['direction'] === 'out') ? xlt('Outbound') : xlt('Inbound'); ?>
                            </span>
                        </div>
                        <?php if (!empty($iface['endpoint'])) : ?>
                            <div class="iface-detail mt-1">
                                <i class="fa fa-server"></i> <?php echo text($iface['endpoint']); ?>
                            </div>
                        <?php endif; ?>
                        <div class="last-activity" id="activity-<?php echo attr($key); ?>">
                            <?php echo xlt('Loading...'); ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <!-- Section B: Message Counters -->
        <div class="row mb-4">
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header font-weight-bold"><?php echo xlt('Today'); ?></div>
                    <div class="card-body p-0">
                        <table class="table table-sm table-striped counter-table mb-0" id="counters-today">
                            <thead>
                                <tr>
                                    <th><?php echo xlt('Type'); ?></th>
                                    <th><?php echo xlt('Inbound'); ?></th>
                                    <th><?php echo xlt('Outbound'); ?></th>
                                    <th><?php echo xlt('Errors'); ?></th>
                                    <th><?php echo xlt('Total'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td colspan="5" class="text-center text-muted"><?php echo xlt('Loading...'); ?></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card">
                    <div class="card-header font-weight-bold"><?php echo xlt('Last 7 Days'); ?></div>
                    <div class="card-body p-0">
                        <table class="table table-sm table-striped counter-table mb-0" id="counters-week">
                            <thead>
                                <tr>
                                    <th><?php echo xlt('Type'); ?></th>
                                    <th><?php echo xlt('Inbound'); ?></th>
                                    <th><?php echo xlt('Outbound'); ?></th>
                                    <th><?php echo xlt('Errors'); ?></th>
                                    <th><?php echo xlt('Total'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td colspan="5" class="text-center text-muted"><?php echo xlt('Loading...'); ?></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Section C: Recent Activity Log -->
        <div class="card mb-4">
            <div class="card-header">
                <div class="row align-items-center">
                    <div class="col-md-8">
                        <span class="font-weight-bold"><?php echo xlt('Recent Activity'); ?></span>
                    </div>
                    <div class="col-md-4 text-right">
                        <div class="custom-control custom-checkbox d-inline-block">
                            <input type="checkbox" class="custom-control-input" id="auto-refresh" checked>
                            <label class="custom-control-label" for="auto-refresh"><?php echo xlt('Auto-refresh (30s)'); ?></label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <!-- Filter bar -->
                <div class="row mb-3">
                    <div class="col-md-2">
                        <select class="form-control form-control-sm" id="filter-type">
                            <option value=""><?php echo xlt('All Types'); ?></option>
                            <option value="ADT">ADT</option>
                            <option value="SIU">SIU</option>
                            <option value="DFT">DFT</option>
                            <option value="MDM">MDM</option>
                            <option value="PN">PN</option>
                            <option value="HL7">HL7</option>
                            <option value="SYS">SYS</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <select class="form-control form-control-sm" id="filter-direction">
                            <option value=""><?php echo xlt('All Directions'); ?></option>
                            <option value="out"><?php echo xlt('Outbound'); ?></option>
                            <option value="in"><?php echo xlt('Inbound'); ?></option>
                            <option value="sys"><?php echo xlt('System'); ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <input type="date" class="form-control form-control-sm" id="filter-date-start" placeholder="<?php echo xla('Start Date'); ?>">
                    </div>
                    <div class="col-md-2">
                        <input type="date" class="form-control form-control-sm" id="filter-date-end" placeholder="<?php echo xla('End Date'); ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="button" class="btn btn-sm btn-primary" id="btn-filter">
                            <i class="fa fa-filter"></i> <?php echo xlt('Filter'); ?>
                        </button>
                        <button type="button" class="btn btn-sm btn-secondary" id="btn-reset">
                            <i class="fa fa-undo"></i> <?php echo xlt('Reset'); ?>
                        </button>
                    </div>
                </div>

                <!-- Activity log table -->
                <table class="table table-sm table-striped" id="activity-table" width="100%">
                    <thead>
                        <tr>
                            <th><?php echo xlt('Timestamp'); ?></th>
                            <th><?php echo xlt('Direction'); ?></th>
                            <th><?php echo xlt('Type'); ?></th>
                            <th><?php echo xlt('User'); ?></th>
                            <th><?php echo xlt('Status'); ?></th>
                            <th><?php echo xlt('Details'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Known limitations note -->
        <div class="alert alert-info small mb-4">
            <i class="fa fa-info-circle"></i>
            <?php echo xlt('Note: Outbound push failures are logged to PHP error_log only and are not visible in this dashboard. The MLLP listener status is based on log events and may not reflect the actual process state if it crashed without logging.'); ?>
        </div>
    </div>

    <script>
        // Event-to-interface mapping (mirrors PHP constants)
        const EVENT_MAP = {
            'adt_patient_push':  ['ADT', 'out'],
            'siu_appt_push':    ['SIU', 'out'],
            'dft_charge_push':  ['DFT', 'out'],
            'mdm_doc_push':     ['MDM', 'out'],
            'pn_push':          ['PN',  'out'],
            'mllp_receive':     ['HL7', 'in'],
            'mllp_adt_receive': ['ADT', 'in'],
            'mllp_siu_receive': ['SIU', 'in'],
            'mllp_dft_receive': ['DFT', 'in'],
            'mllp_listener':    ['SYS', 'sys'],
        };

        // Interface enabled status from PHP
        const IFACE_ENABLED = <?php echo json_encode(array_map(function($i) { return $i['enabled']; }, $interfaces)); ?>;
        const IFACE_CONFIGURED = <?php echo json_encode(array_map(function($i) use ($interfaces) {
            // MLLP is always "configured" if present
            return !empty($i['provider_id']) || (!empty($i['port']));
        }, $interfaces)); ?>;

        const csrfToken = <?php echo js_escape($csrfToken); ?>;
        const ajaxUrl = <?php echo js_escape($GLOBALS['webroot'] . '/interface/super/hl7_interface_status_ajax.php'); ?>;

        let activityDataTable = null;
        let refreshTimer = null;

        $(function() {
            initDataTable();
            loadDashboard();
            setupAutoRefresh();

            $('#btn-filter').on('click', function() {
                refreshActivityLog();
            });

            $('#btn-reset').on('click', function() {
                $('#filter-type').val('');
                $('#filter-direction').val('');
                $('#filter-date-start').val('');
                $('#filter-date-end').val('');
                refreshActivityLog();
            });

            $('#auto-refresh').on('change', function() {
                setupAutoRefresh();
            });
        });

        function initDataTable() {
            activityDataTable = $('#activity-table').DataTable({
                data: [],
                columns: [
                    { data: 'date' },
                    {
                        data: 'direction',
                        render: function(data) {
                            if (data === 'out') return '<span class="badge badge-out">' + jsText(<?php echo xlj('OUT'); ?>) + '</span>';
                            if (data === 'in') return '<span class="badge badge-in">' + jsText(<?php echo xlj('IN'); ?>) + '</span>';
                            return '<span class="badge badge-sys">' + jsText(<?php echo xlj('SYS'); ?>) + '</span>';
                        }
                    },
                    { data: 'type' },
                    { data: 'user' },
                    {
                        data: 'success',
                        render: function(data) {
                            if (data === 1) return '<i class="fa fa-check-circle text-success"></i>';
                            return '<i class="fa fa-times-circle text-danger"></i>';
                        }
                    },
                    {
                        data: 'details',
                        render: function(data) {
                            const escaped = $('<span>').text(data || '').html();
                            // Truncate long details in the table
                            if (escaped.length > 120) {
                                return '<span title="' + escaped.replace(/"/g, '&quot;') + '">' + escaped.substring(0, 120) + '...</span>';
                            }
                            return escaped;
                        }
                    }
                ],
                order: [[0, 'desc']],
                pageLength: 25,
                lengthMenu: [10, 25, 50, 100],
                <?php require($GLOBALS['srcdir'] . '/js/xl/datatables-net.js.php'); ?>
            });
        }

        function loadDashboard() {
            top.restoreSession();

            // Load overview
            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: { action: 'overview', csrf_token_form: csrfToken },
                success: function(resp) {
                    if (resp.success) {
                        updateOverviewCards(resp.interfaces);
                    }
                }
            });

            // Load counters
            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: { action: 'counters', csrf_token_form: csrfToken },
                success: function(resp) {
                    if (resp.success) {
                        updateCounters(resp.today, resp.week);
                    }
                }
            });

            // Load activity log
            refreshActivityLog();
        }

        function refreshActivityLog() {
            top.restoreSession();

            var data = {
                action: 'activity_log',
                csrf_token_form: csrfToken,
                filter_type: $('#filter-type').val(),
                filter_direction: $('#filter-direction').val(),
                filter_date_start: $('#filter-date-start').val(),
                filter_date_end: $('#filter-date-end').val()
            };

            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                dataType: 'json',
                data: data,
                success: function(resp) {
                    if (resp.success && activityDataTable) {
                        activityDataTable.clear();
                        activityDataTable.rows.add(resp.entries);
                        activityDataTable.draw();
                    }
                }
            });
        }

        function updateOverviewCards(ifaceData) {
            // Map AJAX keys to card keys
            var keyMap = {
                'ADT_out': 'ADT',
                'SIU_out': 'SIU',
                'DFT_out': 'DFT',
                'MDM_out': 'MDM',
                'PN_out':  'PN',
                'HL7_in':  'MLLP',
                'ADT_in':  null, // covered by MLLP
                'SIU_in':  null,
                'DFT_in':  null,
                'SYS_sys': null, // MLLP system events
            };

            // For MLLP card, collect the most recent activity across all inbound events
            var mllpLastActivity = null;
            $.each(ifaceData, function(ajaxKey, info) {
                if (['HL7_in', 'ADT_in', 'SIU_in', 'DFT_in', 'SYS_sys'].indexOf(ajaxKey) !== -1) {
                    if (info.last_activity) {
                        if (!mllpLastActivity || info.last_activity > mllpLastActivity) {
                            mllpLastActivity = info.last_activity;
                        }
                    }
                }
            });

            // Update outbound cards
            $.each(ifaceData, function(ajaxKey, info) {
                var cardKey = keyMap[ajaxKey];
                if (cardKey === null || cardKey === undefined) return;

                var lastActivity = info.last_activity;
                if (cardKey === 'MLLP') {
                    lastActivity = mllpLastActivity;
                }

                updateCardActivity(cardKey, lastActivity);
            });

            // If MLLP wasn't in the ifaceData keys, still update it
            if ($('#activity-MLLP').length) {
                updateCardActivity('MLLP', mllpLastActivity);
            }
        }

        function updateCardActivity(cardKey, lastActivity) {
            var $dot = $('#dot-' + cardKey);
            var $activityEl = $('#activity-' + cardKey);
            var enabled = IFACE_ENABLED[cardKey] || false;
            var configured = IFACE_CONFIGURED[cardKey] || false;

            if (!configured) {
                $dot.attr('class', 'status-dot status-gray');
                $activityEl.text(<?php echo xlj('No activity'); ?>);
                return;
            }

            if (!enabled) {
                $dot.attr('class', 'status-dot status-red');
                if (lastActivity) {
                    $activityEl.text(<?php echo xlj('Last'); ?> + ': ' + timeAgo(lastActivity));
                } else {
                    $activityEl.text(<?php echo xlj('No activity'); ?>);
                }
                return;
            }

            // Enabled — check if activity within 24h
            if (lastActivity) {
                var actDate = new Date(lastActivity.replace(' ', 'T'));
                var hoursAgo = (Date.now() - actDate.getTime()) / (1000 * 60 * 60);
                if (hoursAgo <= 24) {
                    $dot.attr('class', 'status-dot status-green');
                } else {
                    $dot.attr('class', 'status-dot status-amber');
                }
                $activityEl.text(<?php echo xlj('Last'); ?> + ': ' + timeAgo(lastActivity));
            } else {
                $dot.attr('class', 'status-dot status-amber');
                $activityEl.text(<?php echo xlj('No activity'); ?>);
            }
        }

        function updateCounters(todayData, weekData) {
            renderCounterTable('#counters-today', todayData);
            renderCounterTable('#counters-week', weekData);
        }

        function renderCounterTable(selector, data) {
            // Aggregate by interface type
            var types = ['ADT', 'SIU', 'DFT', 'MDM', 'PN'];
            var agg = {};
            types.forEach(function(t) {
                agg[t] = { inbound: 0, outbound: 0, errors: 0, total: 0 };
            });

            data.forEach(function(row) {
                var info = EVENT_MAP[row.event];
                if (!info) return;
                var type = info[0];
                var dir = info[1];

                // Map inbound types to their parent type
                if (type === 'HL7' || type === 'SYS') return; // Skip generic/system events for counters

                if (!agg[type]) {
                    agg[type] = { inbound: 0, outbound: 0, errors: 0, total: 0 };
                }

                if (row.success === 1) {
                    if (dir === 'in') {
                        agg[type].inbound += row.count;
                    } else if (dir === 'out') {
                        agg[type].outbound += row.count;
                    }
                } else {
                    agg[type].errors += row.count;
                }
                agg[type].total += row.count;
            });

            var html = '';
            var grandIn = 0, grandOut = 0, grandErr = 0, grandTotal = 0;
            types.forEach(function(t) {
                var r = agg[t];
                grandIn += r.inbound;
                grandOut += r.outbound;
                grandErr += r.errors;
                grandTotal += r.total;
                html += '<tr>';
                html += '<td><strong>' + jsText(t) + '</strong></td>';
                html += '<td>' + r.inbound + '</td>';
                html += '<td>' + r.outbound + '</td>';
                html += '<td>' + (r.errors > 0 ? '<span class="text-danger">' + r.errors + '</span>' : '0') + '</td>';
                html += '<td>' + r.total + '</td>';
                html += '</tr>';
            });
            html += '<tr class="font-weight-bold">';
            html += '<td>' + jsText(<?php echo xlj('Total'); ?>) + '</td>';
            html += '<td>' + grandIn + '</td>';
            html += '<td>' + grandOut + '</td>';
            html += '<td>' + (grandErr > 0 ? '<span class="text-danger">' + grandErr + '</span>' : '0') + '</td>';
            html += '<td>' + grandTotal + '</td>';
            html += '</tr>';

            $(selector + ' tbody').html(html);
        }

        function timeAgo(dateStr) {
            if (!dateStr) return <?php echo xlj('Never'); ?>;
            var date = new Date(dateStr.replace(' ', 'T'));
            var now = new Date();
            var diffMs = now - date;
            var diffSec = Math.floor(diffMs / 1000);
            var diffMin = Math.floor(diffSec / 60);
            var diffHr = Math.floor(diffMin / 60);
            var diffDay = Math.floor(diffHr / 24);

            if (diffDay > 0) return diffDay + ' ' + (diffDay === 1 ? <?php echo xlj('day ago'); ?> : <?php echo xlj('days ago'); ?>);
            if (diffHr > 0) return diffHr + ' ' + (diffHr === 1 ? <?php echo xlj('hour ago'); ?> : <?php echo xlj('hours ago'); ?>);
            if (diffMin > 0) return diffMin + ' ' + (diffMin === 1 ? <?php echo xlj('min ago'); ?> : <?php echo xlj('mins ago'); ?>);
            return <?php echo xlj('Just now'); ?>;
        }

        function setupAutoRefresh() {
            if (refreshTimer) {
                clearInterval(refreshTimer);
                refreshTimer = null;
            }

            if ($('#auto-refresh').is(':checked')) {
                refreshTimer = setInterval(function() {
                    loadDashboard();
                }, 30000);
            }
        }
    </script>
</body>
</html>
