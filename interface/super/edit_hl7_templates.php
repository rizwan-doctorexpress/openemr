<?php

/**
 * HL7 Message Template Editor
 *
 * Admin page for managing HL7 message templates with placeholder support.
 * Allows creating, editing, previewing, and deleting templates.
 *
 * @package   OpenEMR
 * @link      http://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Core\Header;

if (!AclMain::aclCheckCore('admin', 'super')) {
    echo xlt('Not Authorized');
    exit;
}

require_once("$srcdir/hl7_template_engine.inc.php");

// Handle form submissions
$action = $_POST['action'] ?? '';
$msg = '';

if (!empty($action) && !CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '')) {
    CsrfUtils::csrfNotVerified();
}

if ($action === 'save') {
    $id = (int)($_POST['template_id'] ?? 0);
    $name = trim($_POST['template_name'] ?? '');
    $body = $_POST['template_body'] ?? '';
    $desc = trim($_POST['description'] ?? '');
    $is_default = (int)($_POST['is_default'] ?? 0);
    $message_type = trim($_POST['message_type'] ?? 'MDM^T02');

    // Convert textarea newlines to \r for HL7 segment terminators
    $body = str_replace("\r\n", "\r", $body);
    $body = str_replace("\n", "\r", $body);

    if (empty($name)) {
        $msg = xlt('Template name is required.');
    } else {
        if ($is_default) {
            // Clear default flag on other templates of same type
            sqlStatement(
                "UPDATE hl7_message_templates SET is_default = 0 WHERE message_type = ? AND id != ?",
                array($message_type, $id)
            );
        }

        if ($id > 0) {
            sqlStatement(
                "UPDATE hl7_message_templates SET template_name = ?, template_body = ?, description = ?, is_default = ?, message_type = ?, last_updated = NOW() WHERE id = ?",
                array($name, $body, $desc, $is_default, $message_type, $id)
            );
            $msg = xlt('Template saved successfully.');
        } else {
            $id = sqlInsert(
                "INSERT INTO hl7_message_templates (template_name, message_type, template_body, description, is_default, created_by) VALUES (?, ?, ?, ?, ?, ?)",
                array($name, $message_type, $body, $desc, $is_default, $_SESSION['authUserID'] ?? 0)
            );
            $msg = xlt('Template created successfully.');
        }
    }
} elseif ($action === 'delete') {
    $id = (int)($_POST['template_id'] ?? 0);
    if ($id > 0) {
        sqlStatement("DELETE FROM hl7_message_templates WHERE id = ?", array($id));
        $msg = xlt('Template deleted.');
        $id = 0;
    }
}

// Load all templates for the dropdown
$templates = array();
$res = sqlStatement("SELECT id, template_name, message_type, is_default FROM hl7_message_templates WHERE active = 1 ORDER BY message_type, template_name");
while ($row = sqlFetchArray($res)) {
    $templates[] = $row;
}

// Load selected template
$selected_id = (int)($_GET['id'] ?? $_POST['template_id'] ?? 0);
if (empty($selected_id) && !empty($templates)) {
    $selected_id = $templates[0]['id'];
}

$current = array('id' => 0, 'template_name' => '', 'message_type' => 'MDM^T02', 'template_body' => '', 'description' => '', 'is_default' => 0);
if ($selected_id > 0) {
    $row = sqlQuery("SELECT * FROM hl7_message_templates WHERE id = ?", array($selected_id));
    if (!empty($row)) {
        $current = $row;
        // Convert \r to \n for textarea display
        $current['template_body'] = str_replace("\r", "\n", $current['template_body']);
    }
}

// Get placeholder reference
$placeholder_groups = get_placeholder_reference();
?>

<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(['common']); ?>
    <title><?php echo xlt('HL7 Message Templates'); ?></title>
    <style>
        .template-editor {
            font-family: 'Courier New', Courier, monospace;
            font-size: 13px;
            line-height: 1.5;
            resize: vertical;
            min-height: 300px;
            white-space: pre;
            tab-size: 4;
        }
        .placeholder-ref {
            max-height: 500px;
            overflow-y: auto;
            font-size: 12px;
        }
        .placeholder-item {
            cursor: pointer;
            padding: 2px 6px;
            border-radius: 3px;
            margin: 1px 0;
            display: flex;
            justify-content: space-between;
        }
        .placeholder-item:hover {
            background-color: #e8f4fd;
        }
        .placeholder-item code {
            color: #0056b3;
            font-weight: bold;
            font-size: 11px;
        }
        .placeholder-item .desc {
            color: #666;
            font-size: 11px;
            margin-left: 8px;
        }
        .preview-output {
            font-family: 'Courier New', Courier, monospace;
            font-size: 12px;
            line-height: 1.4;
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            padding: 10px;
            max-height: 350px;
            overflow: auto;
            white-space: pre-wrap;
            word-break: break-all;
        }
        .preview-output .unresolved {
            color: #dc3545;
            font-weight: bold;
        }
        .group-header {
            background: #f0f0f0;
            padding: 4px 8px;
            font-weight: bold;
            font-size: 12px;
            margin-top: 8px;
            border-radius: 3px;
        }
        .msg-bar {
            display: <?php echo !empty($msg) ? 'block' : 'none'; ?>;
        }
    </style>
</head>
<body class="body_top">
    <div class="container-fluid mt-3">
        <h4><?php echo xlt('HL7 Message Templates'); ?></h4>

        <?php if (!empty($msg)) : ?>
        <div class="alert alert-info alert-dismissible msg-bar" role="alert">
            <?php echo text($msg); ?>
            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
        </div>
        <?php endif; ?>

        <form method="post" id="templateForm">
            <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken()); ?>">
            <input type="hidden" name="action" id="formAction" value="save">
            <input type="hidden" name="template_id" id="templateId" value="<?php echo attr($current['id']); ?>">

            <!-- Top bar: template selector + buttons -->
            <div class="row mb-3">
                <div class="col-md-4">
                    <div class="input-group">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><?php echo xlt('Template'); ?></span>
                        </div>
                        <select class="form-control" id="templateSelect" onchange="loadTemplate(this.value)">
                            <?php foreach ($templates as $t) : ?>
                            <option value="<?php echo attr($t['id']); ?>" <?php echo ($t['id'] == $selected_id) ? 'selected' : ''; ?>>
                                <?php echo text($t['template_name']); ?>
                                <?php echo $t['is_default'] ? ' *' : ''; ?>
                                (<?php echo text($t['message_type']); ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="col-md-8">
                    <button type="submit" class="btn btn-primary" onclick="$('#formAction').val('save')">
                        <i class="fa fa-save"></i> <?php echo xlt('Save'); ?>
                    </button>
                    <button type="button" class="btn btn-info" onclick="previewTemplate()">
                        <i class="fa fa-eye"></i> <?php echo xlt('Preview'); ?>
                    </button>
                    <button type="button" class="btn btn-success" onclick="newTemplate()">
                        <i class="fa fa-plus"></i> <?php echo xlt('New'); ?>
                    </button>
                    <button type="button" class="btn btn-secondary" onclick="copyTemplate()">
                        <i class="fa fa-copy"></i> <?php echo xlt('Copy'); ?>
                    </button>
                    <button type="button" class="btn btn-danger" onclick="deleteTemplate()">
                        <i class="fa fa-trash"></i> <?php echo xlt('Delete'); ?>
                    </button>
                </div>
            </div>

            <div class="row">
                <!-- Left panel: Editor -->
                <div class="col-md-8">
                    <div class="form-group row mb-2">
                        <label class="col-sm-2 col-form-label col-form-label-sm"><?php echo xlt('Name'); ?></label>
                        <div class="col-sm-6">
                            <input type="text" class="form-control form-control-sm" name="template_name" value="<?php echo attr($current['template_name']); ?>">
                        </div>
                        <label class="col-sm-1 col-form-label col-form-label-sm"><?php echo xlt('Type'); ?></label>
                        <div class="col-sm-3">
                            <input type="text" class="form-control form-control-sm" name="message_type" value="<?php echo attr($current['message_type']); ?>">
                        </div>
                    </div>
                    <div class="form-group row mb-2">
                        <label class="col-sm-2 col-form-label col-form-label-sm"><?php echo xlt('Description'); ?></label>
                        <div class="col-sm-8">
                            <input type="text" class="form-control form-control-sm" name="description" value="<?php echo attr($current['description']); ?>">
                        </div>
                        <div class="col-sm-2">
                            <div class="form-check mt-1">
                                <input type="checkbox" class="form-check-input" name="is_default" value="1" id="isDefault"
                                    <?php echo ($current['is_default'] ? 'checked' : ''); ?>>
                                <label class="form-check-label" for="isDefault"><?php echo xlt('Default'); ?></label>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="font-weight-bold"><?php echo xlt('Template Body'); ?></label>
                        <textarea class="form-control template-editor" name="template_body" id="templateBody" rows="18"><?php echo text($current['template_body']); ?></textarea>
                        <small class="text-muted"><?php echo xlt('Each line is an HL7 segment. Use {placeholder} tokens for dynamic values. Click a placeholder on the right to insert it.'); ?></small>
                    </div>

                    <!-- Preview panel -->
                    <div class="form-group">
                        <label class="font-weight-bold"><?php echo xlt('Preview Output'); ?></label>
                        <div class="preview-output" id="previewOutput">
                            <span class="text-muted"><?php echo xlt('Click "Preview" to generate a sample HL7 message from the template.'); ?></span>
                        </div>
                    </div>
                </div>

                <!-- Right panel: Placeholder reference -->
                <div class="col-md-4">
                    <label class="font-weight-bold"><?php echo xlt('Placeholder Reference'); ?></label>
                    <small class="text-muted d-block mb-2"><?php echo xlt('Click a placeholder to insert it at cursor position.'); ?></small>
                    <div class="placeholder-ref border rounded p-2">
                        <?php foreach ($placeholder_groups as $group => $items) : ?>
                        <div class="group-header"><?php echo text($group); ?></div>
                        <?php foreach ($items as $ph => $desc) : ?>
                        <div class="placeholder-item" onclick="insertPlaceholder('<?php echo attr($ph); ?>')">
                            <code><?php echo text($ph); ?></code>
                            <span class="desc"><?php echo text($desc); ?></span>
                        </div>
                        <?php endforeach; ?>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <script>
        function loadTemplate(id) {
            top.restoreSession();
            window.location.href = 'edit_hl7_templates.php?id=' + encodeURIComponent(id);
        }

        function insertPlaceholder(ph) {
            var ta = document.getElementById('templateBody');
            var start = ta.selectionStart;
            var end = ta.selectionEnd;
            var text = ta.value;
            ta.value = text.substring(0, start) + ph + text.substring(end);
            ta.selectionStart = ta.selectionEnd = start + ph.length;
            ta.focus();
        }

        function newTemplate() {
            document.getElementById('templateId').value = '0';
            document.querySelector('[name="template_name"]').value = 'New Template';
            document.querySelector('[name="description"]').value = '';
            document.getElementById('templateBody').value = '';
            document.getElementById('isDefault').checked = false;
        }

        function copyTemplate() {
            document.getElementById('templateId').value = '0';
            var nameField = document.querySelector('[name="template_name"]');
            nameField.value = nameField.value + ' (Copy)';
            document.getElementById('isDefault').checked = false;
        }

        function deleteTemplate() {
            var id = document.getElementById('templateId').value;
            if (id === '0') return;
            if (!confirm(<?php echo xlj('Are you sure you want to delete this template?'); ?>)) return;
            document.getElementById('formAction').value = 'delete';
            document.getElementById('templateForm').submit();
        }

        function previewTemplate() {
            top.restoreSession();
            var body = document.getElementById('templateBody').value;
            var csrfToken = document.querySelector('[name="csrf_token_form"]').value;

            $.ajax({
                url: 'edit_hl7_templates_ajax.php',
                method: 'POST',
                data: {
                    csrf_token_form: csrfToken,
                    action: 'preview',
                    template_body: body
                },
                dataType: 'json',
                success: function(resp) {
                    if (resp.success) {
                        // Replace \r with newlines for display
                        var formatted = resp.preview.replace(/\r/g, '\n');
                        // Highlight unresolved placeholders
                        formatted = formatted.replace(
                            /\{[a-z]+\.[a-z_]+\}/g,
                            '<span class="unresolved">$&</span>'
                        );
                        document.getElementById('previewOutput').innerHTML = formatted;
                    } else {
                        document.getElementById('previewOutput').innerHTML =
                            '<span class="text-danger">' + (resp.error || 'Preview failed') + '</span>';
                    }
                },
                error: function() {
                    document.getElementById('previewOutput').innerHTML =
                        '<span class="text-danger">' + <?php echo xlj('AJAX request failed'); ?> + '</span>';
                }
            });
        }
    </script>
</body>
</html>
