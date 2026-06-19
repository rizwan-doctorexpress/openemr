<?php

/**
 * Partner Activity Report
 *
 * Shows document and appointment counts grouped by partner_id and case_id
 * for multi-partner tenancy visibility.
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
    $twig = new TwigContainer(null, $GLOBALS['kernel']);
    echo $twig->getTwig()->render('core/unauthorized.html.twig', ['pageTitle' => xl("Partner Activity Report")]);
    exit;
}

if (!empty($_POST)) {
    if (!CsrfUtils::verifyCsrfToken($_POST["csrf_token_form"])) {
        CsrfUtils::csrfNotVerified();
    }
}

$form_from_date = $_POST['form_from_date'] ?? '';
$form_to_date = $_POST['form_to_date'] ?? '';

// Check which columns actually exist (migration may not have run yet)
$docHasPartner = false;
$docHasCase = false;
$apptHasCase = false;

$docCols = sqlStatement("SHOW COLUMNS FROM documents");
while ($col = sqlFetchArray($docCols)) {
    if ($col['Field'] === 'partner_id') {
        $docHasPartner = true;
    }
    if ($col['Field'] === 'case_id') {
        $docHasCase = true;
    }
}

$apptCols = sqlStatement("SHOW COLUMNS FROM openemr_postcalendar_events");
while ($col = sqlFetchArray($apptCols)) {
    if ($col['Field'] === 'case_id') {
        $apptHasCase = true;
    }
}

$migrationNeeded = (!$docHasPartner || !$docHasCase || !$apptHasCase);

// Build document query (only if columns exist)
$docResults = array();
$docTotal = 0;
if ($docHasPartner || $docHasCase) {
    $docParams = array();
    $docDateWhere = '';
    if (!empty($form_from_date)) {
        $docDateWhere .= " AND d.date >= ?";
        $docParams[] = $form_from_date . ' 00:00:00';
    }
    if (!empty($form_to_date)) {
        $docDateWhere .= " AND d.date <= ?";
        $docParams[] = $form_to_date . ' 23:59:59';
    }

    $partnerCol = $docHasPartner ? "COALESCE(NULLIF(d.partner_id, ''), '(none)')" : "'(n/a)'";
    $caseCol = $docHasCase ? "COALESCE(NULLIF(d.case_id, ''), '(none)')" : "'(n/a)'";
    $groupBy = [];
    if ($docHasPartner) {
        $groupBy[] = 'd.partner_id';
    }
    if ($docHasCase) {
        $groupBy[] = 'd.case_id';
    }
    $groupByStr = implode(', ', $groupBy);

    $docSql = "SELECT
        {$partnerCol} as partner_id,
        {$caseCol} as case_id,
        COUNT(*) as doc_count,
        MIN(d.date) as earliest,
        MAX(d.date) as latest
    FROM documents d
    WHERE d.deleted = 0 {$docDateWhere}
    GROUP BY {$groupByStr}
    ORDER BY {$groupByStr}";

    $res = sqlStatement($docSql, $docParams);
    while ($row = sqlFetchArray($res)) {
        $docResults[] = $row;
        $docTotal += $row['doc_count'];
    }
}

// Build appointment query (only if case_id column exists)
$apptResults = array();
$apptTotal = 0;
if ($apptHasCase) {
    $apptParams = array();
    $apptDateWhere = '';
    if (!empty($form_from_date)) {
        $apptDateWhere .= " AND e.pc_eventDate >= ?";
        $apptParams[] = $form_from_date;
    }
    if (!empty($form_to_date)) {
        $apptDateWhere .= " AND e.pc_eventDate <= ?";
        $apptParams[] = $form_to_date;
    }

    $apptSql = "SELECT
        COALESCE(NULLIF(e.case_id, ''), '(none)') as case_id,
        COUNT(*) as appt_count,
        MIN(e.pc_eventDate) as earliest,
        MAX(e.pc_eventDate) as latest
    FROM openemr_postcalendar_events e
    WHERE e.pc_eventstatus != 0 {$apptDateWhere}
    GROUP BY e.case_id
    ORDER BY e.case_id";

    $res = sqlStatement($apptSql, $apptParams);
    while ($row = sqlFetchArray($res)) {
        $apptResults[] = $row;
        $apptTotal += $row['appt_count'];
    }
}
?>
<html>
<head>
    <title><?php echo xlt('Partner Activity Report'); ?></title>

    <?php Header::setupHeader(['common', 'datatables', 'datatables-bs', 'datetime-picker']); ?>

    <style>
    @media print {
        #report_parameters {
            visibility: hidden;
            display: none;
        }
    }
    </style>
</head>

<body class="body_top">

<span class='title'><?php echo xlt('Report'); ?> - <?php echo xlt('Partner Activity'); ?></span>

<?php if ($migrationNeeded) : ?>
<div class="alert alert-warning mt-3">
    <i class="fa fa-exclamation-triangle"></i>
    <?php echo xlt('Some partner/case columns have not been created yet. Run the database upgrade (Administration > System > Patch Database) to add the partner_id and case_id columns.'); ?>
    <br>
    <small class="text-muted">
        <?php
        $missing = [];
        if (!$docHasPartner) {
            $missing[] = 'documents.partner_id';
        }
        if (!$docHasCase) {
            $missing[] = 'documents.case_id';
        }
        if (!$apptHasCase) {
            $missing[] = 'openemr_postcalendar_events.case_id';
        }
        echo xlt('Missing columns') . ': ' . text(implode(', ', $missing));
        ?>
    </small>
</div>
<?php endif; ?>

<div id="report_parameters">
    <form method='post' name='theform' id='theform' action='partner_activity_report.php' onsubmit='return top.restoreSession()'>
        <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken()); ?>" />
        <table class='table'>
            <tr>
                <td class='col-form-label'>
                    <?php echo xlt('From'); ?>:
                    <input type='text' class='datepicker form-control form-control-sm d-inline-block' style='width:150px'
                           name='form_from_date' id='form_from_date'
                           value='<?php echo attr($form_from_date); ?>' />
                </td>
                <td class='col-form-label'>
                    <?php echo xlt('To'); ?>:
                    <input type='text' class='datepicker form-control form-control-sm d-inline-block' style='width:150px'
                           name='form_to_date' id='form_to_date'
                           value='<?php echo attr($form_to_date); ?>' />
                </td>
                <td>
                    <button type='submit' class='btn btn-sm btn-primary btn-search' name='form_submit' value='Submit'>
                        <?php echo xlt('Submit'); ?>
                    </button>
                </td>
            </tr>
        </table>
    </form>
</div>

<div id="report_results" class="mt-3">
    <h5><?php echo xlt('Documents by Partner'); ?></h5>
    <?php if ($docHasPartner || $docHasCase) : ?>
    <table class='table table-striped table-sm' id='doc_table'>
        <thead>
            <tr>
                <th><?php echo xlt('Partner ID'); ?></th>
                <th><?php echo xlt('Case ID'); ?></th>
                <th><?php echo xlt('Document Count'); ?></th>
                <th><?php echo xlt('Earliest'); ?></th>
                <th><?php echo xlt('Latest'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($docResults as $row) : ?>
            <tr>
                <td><?php echo text($row['partner_id']); ?></td>
                <td><?php echo text($row['case_id']); ?></td>
                <td><?php echo text($row['doc_count']); ?></td>
                <td><?php echo text(oeFormatShortDate($row['earliest'])); ?></td>
                <td><?php echo text(oeFormatShortDate($row['latest'])); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class='font-weight-bold'>
                <td colspan='2'><?php echo xlt('Total'); ?></td>
                <td><?php echo text($docTotal); ?></td>
                <td colspan='2'></td>
            </tr>
        </tfoot>
    </table>
    <?php else : ?>
    <p class="text-muted"><?php echo xlt('Document partner/case columns not available. Run database upgrade first.'); ?></p>
    <?php endif; ?>

    <h5 class="mt-4"><?php echo xlt('Appointments by Case'); ?></h5>
    <?php if ($apptHasCase) : ?>
    <table class='table table-striped table-sm' id='appt_table'>
        <thead>
            <tr>
                <th><?php echo xlt('Case ID'); ?></th>
                <th><?php echo xlt('Appointment Count'); ?></th>
                <th><?php echo xlt('Earliest'); ?></th>
                <th><?php echo xlt('Latest'); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($apptResults as $row) : ?>
            <tr>
                <td><?php echo text($row['case_id']); ?></td>
                <td><?php echo text($row['appt_count']); ?></td>
                <td><?php echo text(oeFormatShortDate($row['earliest'])); ?></td>
                <td><?php echo text(oeFormatShortDate($row['latest'])); ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class='font-weight-bold'>
                <td><?php echo xlt('Total'); ?></td>
                <td><?php echo text($apptTotal); ?></td>
                <td colspan='2'></td>
            </tr>
        </tfoot>
    </table>
    <?php else : ?>
    <p class="text-muted"><?php echo xlt('Appointment case_id column not available. Run database upgrade first.'); ?></p>
    <?php endif; ?>
</div>

<script>
$(function () {
    $('.datepicker').datetimepicker({
        <?php $datefmt = $GLOBALS['date_display_format']; ?>
        <?php if ($datefmt == 1) { ?>
        format: 'YYYY-MM-DD',
        <?php } elseif ($datefmt == 2) { ?>
        format: 'DD/MM/YYYY',
        <?php } ?>
        useCurrent: false
    });
    if (typeof $.fn.DataTable === 'function') {
        if ($('#doc_table').length) {
            $('#doc_table').DataTable({
                paging: true,
                searching: true,
                ordering: true,
                pageLength: 25
            });
        }
        if ($('#appt_table').length) {
            $('#appt_table').DataTable({
                paging: true,
                searching: true,
                ordering: true,
                pageLength: 25
            });
        }
    }
});
</script>

</body>
</html>
