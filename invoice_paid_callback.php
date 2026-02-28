<?php
/**
 * WHMCS Invoice Paid Callback - Addon Module
 *
 * Monitors invoices for specific product categories and raises
 * support tickets in multiple selected departments when paid.
 * Supports separate configuration for first order vs renewal invoices.
 *
 * @package    InvoicePaidCallback
 * @author     Pritam Jangid
 * @version    2.1.0
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

/**
 * Module metadata.
 */
function invoice_paid_callback_config()
{
    return [
        'name'        => 'Invoice Paid Callback',
        'description' => 'Monitors invoices for SSL Certificates, Google Workspace & Business Email Solutions. Raises support tickets in multiple selected departments with configurable email templates for first order and renewal invoices separately.',
        'version'     => '2.1.0',
        'author'      => 'Pritam Jangid',
        'fields'      => [
            'enable_ticket' => [
                'FriendlyName' => 'Enable Ticket Creation',
                'Type'         => 'yesno',
                'Description'  => 'Automatically open support tickets when a monitored invoice is paid.',
                'Default'      => 'on',
            ],
            'ticket_priority' => [
                'FriendlyName' => 'Ticket Priority',
                'Type'         => 'dropdown',
                'Options'      => 'Low,Medium,High,Urgent',
                'Description'  => 'Priority for auto-created tickets.',
                'Default'      => 'Medium',
            ],
            'default_department_id' => [
                'FriendlyName' => 'Default Ticket Department ID',
                'Type'         => 'text',
                'Size'         => '5',
                'Description'  => 'Fallback department ID if no departments are selected for a group. Find IDs under Support > Departments.',
                'Default'      => '1',
            ],
        ],
    ];
}

/**
 * Activate the module — create database tables.
 */
function invoice_paid_callback_activate()
{
    try {
        if (!Capsule::schema()->hasTable('mod_invoice_callback_groups')) {
            Capsule::schema()->create('mod_invoice_callback_groups', function ($table) {
                $table->increments('id');
                $table->integer('product_group_id')->unsigned();
                $table->string('product_group_name', 255);
                $table->boolean('is_active')->default(true);
                $table->boolean('trigger_on_first')->default(true);
                $table->boolean('trigger_on_renewal')->default(true);
                $table->text('first_department_ids')->nullable();       // JSON array of dept IDs
                $table->text('renewal_department_ids')->nullable();     // JSON array of dept IDs
                $table->integer('first_email_template_id')->unsigned()->nullable();
                $table->integer('renewal_email_template_id')->unsigned()->nullable();
                $table->timestamps();
                $table->unique('product_group_id');
            });
        }

        if (!Capsule::schema()->hasTable('mod_invoice_callback_log')) {
            Capsule::schema()->create('mod_invoice_callback_log', function ($table) {
                $table->increments('id');
                $table->integer('invoice_id')->unsigned();
                $table->integer('client_id')->unsigned();
                $table->string('client_name', 255);
                $table->string('product_group', 255);
                $table->string('product_name', 255);
                $table->string('invoice_type', 20);
                $table->string('notification_type', 20);
                $table->string('status', 20);
                $table->text('details')->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        return ['status' => 'success', 'description' => 'Module activated. Go to Addons > Invoice Paid Callback to configure monitored product groups.'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Activation failed: ' . $e->getMessage()];
    }
}

/**
 * Deactivate the module — drop database tables.
 */
function invoice_paid_callback_deactivate()
{
    try {
        Capsule::schema()->dropIfExists('mod_invoice_callback_log');
        Capsule::schema()->dropIfExists('mod_invoice_callback_groups');

        return ['status' => 'success', 'description' => 'Module deactivated and tables removed.'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Deactivation failed: ' . $e->getMessage()];
    }
}

/**
 * Upgrade function — handles schema migration between versions.
 */
function invoice_paid_callback_upgrade($vars)
{
    $currentVersion = $vars['version'];
    $schema = Capsule::schema();

    // Migrate from v2.0.x to v2.1.0 (single dept → multi dept)
    if (version_compare($currentVersion, '2.1.0', '<')) {
        try {
            if ($schema->hasTable('mod_invoice_callback_groups')) {
                // Convert single department columns to JSON arrays
                if ($schema->hasColumn('mod_invoice_callback_groups', 'first_department_id')) {
                    // Read existing data
                    $rows = Capsule::table('mod_invoice_callback_groups')->get();

                    // Add new columns
                    if (!$schema->hasColumn('mod_invoice_callback_groups', 'first_department_ids')) {
                        $schema->table('mod_invoice_callback_groups', function ($table) {
                            $table->text('first_department_ids')->nullable()->after('trigger_on_renewal');
                            $table->text('renewal_department_ids')->nullable()->after('first_department_ids');
                        });
                    }

                    // Migrate data: single ID → JSON array
                    foreach ($rows as $row) {
                        $firstIds = $row->first_department_id ? json_encode([(int) $row->first_department_id]) : null;
                        $renewalIds = $row->renewal_department_id ? json_encode([(int) $row->renewal_department_id]) : null;

                        Capsule::table('mod_invoice_callback_groups')
                            ->where('id', $row->id)
                            ->update([
                                'first_department_ids'   => $firstIds,
                                'renewal_department_ids' => $renewalIds,
                            ]);
                    }

                    // Drop old columns
                    $schema->table('mod_invoice_callback_groups', function ($table) {
                        $table->dropColumn(['first_department_id', 'renewal_department_id']);
                    });
                }
            }

            // Add invoice_type column to log table if missing (from v1.x)
            if ($schema->hasTable('mod_invoice_callback_log')) {
                if (!$schema->hasColumn('mod_invoice_callback_log', 'invoice_type')) {
                    $schema->table('mod_invoice_callback_log', function ($table) {
                        $table->string('invoice_type', 20)->default('first')->after('product_name');
                    });
                }
            }
        } catch (\Exception $e) {
            logActivity("InvoicePaidCallback: Upgrade to v2.1.0 failed - " . $e->getMessage());
        }
    }
}

/**
 * Admin area output — the main addon page.
 */
function invoice_paid_callback_output($vars)
{
    $modulelink = $vars['modulelink'];
    $action = isset($_REQUEST['action']) ? $_REQUEST['action'] : 'dashboard';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        invoice_paid_callback_handle_post($vars);
    }

    echo '<ul class="nav nav-tabs" role="tablist">
        <li' . ($action === 'dashboard' ? ' class="active"' : '') . '><a href="' . $modulelink . '&action=dashboard">Dashboard</a></li>
        <li' . ($action === 'groups' ? ' class="active"' : '') . '><a href="' . $modulelink . '&action=groups">Product Groups</a></li>
        <li' . ($action === 'logs' ? ' class="active"' : '') . '><a href="' . $modulelink . '&action=logs">Ticket Log</a></li>
    </ul>
    <div style="padding-top: 15px;">';

    switch ($action) {
        case 'groups':
            invoice_paid_callback_page_groups($vars);
            break;
        case 'logs':
            invoice_paid_callback_page_logs($vars);
            break;
        default:
            invoice_paid_callback_page_dashboard($vars);
            break;
    }

    echo '</div>';
}

/**
 * Dashboard page.
 */
function invoice_paid_callback_page_dashboard($vars)
{
    $totalMonitored = Capsule::table('mod_invoice_callback_groups')->where('is_active', true)->count();
    $totalTickets = Capsule::table('mod_invoice_callback_log')->where('status', 'sent')->count();
    $totalFailed = Capsule::table('mod_invoice_callback_log')->where('status', 'failed')->count();
    $totalFirst = Capsule::table('mod_invoice_callback_log')->where('invoice_type', 'first')->where('status', 'sent')->count();
    $totalRenewal = Capsule::table('mod_invoice_callback_log')->where('invoice_type', 'renewal')->where('status', 'sent')->count();

    $recentLogs = Capsule::table('mod_invoice_callback_log')
        ->orderBy('created_at', 'desc')
        ->limit(10)
        ->get();

    echo '
    <div class="row">
        <div class="col-sm-2">
            <div class="panel panel-primary">
                <div class="panel-heading"><h3 class="panel-title">Monitored Groups</h3></div>
                <div class="panel-body text-center"><h2>' . $totalMonitored . '</h2></div>
            </div>
        </div>
        <div class="col-sm-3">
            <div class="panel panel-success">
                <div class="panel-heading"><h3 class="panel-title">Tickets Created</h3></div>
                <div class="panel-body text-center"><h2>' . $totalTickets . '</h2></div>
            </div>
        </div>
        <div class="col-sm-3">
            <div class="panel panel-info">
                <div class="panel-heading"><h3 class="panel-title">First Order / Renewal</h3></div>
                <div class="panel-body text-center"><h2>' . $totalFirst . ' / ' . $totalRenewal . '</h2></div>
            </div>
        </div>
        <div class="col-sm-2">
            <div class="panel panel-danger">
                <div class="panel-heading"><h3 class="panel-title">Failed</h3></div>
                <div class="panel-body text-center"><h2>' . $totalFailed . '</h2></div>
            </div>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading"><h3 class="panel-title">Recent Tickets</h3></div>
        <div class="panel-body">
            <table class="table table-striped table-bordered">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Invoice</th>
                        <th>Client</th>
                        <th>Product</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>';

    if (count($recentLogs) > 0) {
        foreach ($recentLogs as $log) {
            $statusClass = $log->status === 'sent' ? 'success' : 'danger';
            $typeLabel = $log->invoice_type === 'renewal' ? 'Renewal' : 'First Order';
            $typeClass = $log->invoice_type === 'renewal' ? 'warning' : 'primary';
            echo '<tr>
                <td>' . htmlspecialchars($log->created_at) . '</td>
                <td><a href="invoices.php?action=edit&id=' . $log->invoice_id . '">#' . $log->invoice_id . '</a></td>
                <td><a href="clientssummary.php?userid=' . $log->client_id . '">' . htmlspecialchars($log->client_name) . '</a></td>
                <td>' . htmlspecialchars($log->product_name) . ' <small class="text-muted">(' . htmlspecialchars($log->product_group) . ')</small></td>
                <td><span class="label label-' . $typeClass . '">' . $typeLabel . '</span></td>
                <td><span class="label label-' . $statusClass . '">' . ucfirst($log->status) . '</span></td>
                <td><small>' . htmlspecialchars($log->details ?: '-') . '</small></td>
            </tr>';
        }
    } else {
        echo '<tr><td colspan="7" class="text-center text-muted">No tickets yet.</td></tr>';
    }

    echo '      </tbody>
            </table>
        </div>
    </div>';
}

/**
 * Product Groups page — manage which groups to monitor.
 */
function invoice_paid_callback_page_groups($vars)
{
    $modulelink = $vars['modulelink'];

    $allGroups = Capsule::table('tblproductgroups')->orderBy('name')->get();
    $monitoredGroups = Capsule::table('mod_invoice_callback_groups')->get()->keyBy('product_group_id');
    $departments = Capsule::table('tblticketdepartments')->orderBy('name')->get();
    $emailTemplates = Capsule::table('tblemailtemplates')
        ->whereIn('type', ['general', 'product', 'support'])
        ->where('language', '')
        ->orderBy('name')
        ->get();

    echo '
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title">Configure Monitored Product Groups</h3>
        </div>
        <div class="panel-body">
            <p class="text-muted">Select which product groups to monitor. For each group, choose which departments should receive tickets (multiple allowed) and which email template to use as ticket content.</p>

            <form method="POST" action="' . $modulelink . '&action=groups">
                <input type="hidden" name="form_action" value="save_groups">';

    foreach ($allGroups as $group) {
        $isMonitored = isset($monitoredGroups[$group->id]);
        $mg = $isMonitored ? $monitoredGroups[$group->id] : null;

        $checked = $isMonitored && $mg->is_active ? 'checked' : '';
        $firstChecked = $isMonitored ? ($mg->trigger_on_first ? 'checked' : '') : 'checked';
        $renewalChecked = $isMonitored ? ($mg->trigger_on_renewal ? 'checked' : '') : 'checked';

        $firstDeptIds = ($isMonitored && $mg->first_department_ids) ? json_decode($mg->first_department_ids, true) : [];
        $renewalDeptIds = ($isMonitored && $mg->renewal_department_ids) ? json_decode($mg->renewal_department_ids, true) : [];
        $firstTpl = $isMonitored ? $mg->first_email_template_id : '';
        $renewalTpl = $isMonitored ? $mg->renewal_email_template_id : '';

        $productCount = Capsule::table('tblproducts')->where('gid', $group->id)->count();

        echo '
                <div class="panel panel-' . ($checked ? 'info' : 'default') . '" style="margin-bottom: 15px;">
                    <div class="panel-heading">
                        <label style="margin-bottom: 0; font-weight: 600; cursor: pointer;">
                            <input type="checkbox" name="groups[' . $group->id . '][active]" value="1" ' . $checked . ' style="margin-right: 8px;">
                            ' . htmlspecialchars($group->name) . '
                        </label>
                        <span class="badge pull-right">' . $productCount . ' product(s)</span>
                    </div>
                    <div class="panel-body">
                        <div class="row">
                            <div class="col-sm-12" style="margin-bottom: 12px;">
                                <strong>Trigger On:</strong>
                                <label style="margin-left: 15px; font-weight: normal; cursor: pointer;">
                                    <input type="checkbox" name="groups[' . $group->id . '][trigger_first]" value="1" ' . $firstChecked . '>
                                    First Order Invoice
                                </label>
                                <label style="margin-left: 15px; font-weight: normal; cursor: pointer;">
                                    <input type="checkbox" name="groups[' . $group->id . '][trigger_renewal]" value="1" ' . $renewalChecked . '>
                                    Renewal Invoice
                                </label>
                            </div>
                        </div>
                        <div class="row">
                            <!-- First Order Settings -->
                            <div class="col-sm-6">
                                <div class="panel panel-default">
                                    <div class="panel-heading"><strong>First Order Settings</strong></div>
                                    <div class="panel-body">
                                        <div class="form-group">
                                            <label>Departments <small class="text-muted">(ticket raised in each selected department)</small></label>
                                            <div style="max-height: 150px; overflow-y: auto; border: 1px solid #ddd; border-radius: 4px; padding: 8px;">';

        foreach ($departments as $dept) {
            $deptChecked = in_array($dept->id, $firstDeptIds) ? 'checked' : '';
            echo '                                  <div class="checkbox" style="margin: 2px 0;">
                                                    <label style="font-weight: normal;">
                                                        <input type="checkbox" name="groups[' . $group->id . '][first_depts][]" value="' . $dept->id . '" ' . $deptChecked . '>
                                                        ' . htmlspecialchars($dept->name) . '
                                                    </label>
                                                </div>';
        }

        echo '                                  </div>
                                        </div>
                                        <div class="form-group" style="margin-bottom: 0;">
                                            <label>Email Template (Ticket Content)</label>
                                            <select name="groups[' . $group->id . '][first_tpl]" class="form-control input-sm">
                                                <option value="">-- Default Template --</option>';

        foreach ($emailTemplates as $tpl) {
            $sel = ($firstTpl == $tpl->id) ? 'selected' : '';
            echo '<option value="' . $tpl->id . '" ' . $sel . '>' . htmlspecialchars($tpl->name) . ' (' . $tpl->type . ')</option>';
        }

        echo '                              </select>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <!-- Renewal Settings -->
                            <div class="col-sm-6">
                                <div class="panel panel-default">
                                    <div class="panel-heading"><strong>Renewal Settings</strong></div>
                                    <div class="panel-body">
                                        <div class="form-group">
                                            <label>Departments <small class="text-muted">(ticket raised in each selected department)</small></label>
                                            <div style="max-height: 150px; overflow-y: auto; border: 1px solid #ddd; border-radius: 4px; padding: 8px;">';

        foreach ($departments as $dept) {
            $deptChecked = in_array($dept->id, $renewalDeptIds) ? 'checked' : '';
            echo '                                  <div class="checkbox" style="margin: 2px 0;">
                                                    <label style="font-weight: normal;">
                                                        <input type="checkbox" name="groups[' . $group->id . '][renewal_depts][]" value="' . $dept->id . '" ' . $deptChecked . '>
                                                        ' . htmlspecialchars($dept->name) . '
                                                    </label>
                                                </div>';
        }

        echo '                                  </div>
                                        </div>
                                        <div class="form-group" style="margin-bottom: 0;">
                                            <label>Email Template (Ticket Content)</label>
                                            <select name="groups[' . $group->id . '][renewal_tpl]" class="form-control input-sm">
                                                <option value="">-- Default Template --</option>';

        foreach ($emailTemplates as $tpl) {
            $sel = ($renewalTpl == $tpl->id) ? 'selected' : '';
            echo '<option value="' . $tpl->id . '" ' . $sel . '>' . htmlspecialchars($tpl->name) . ' (' . $tpl->type . ')</option>';
        }

        echo '                              </select>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>';
    }

    echo '          <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save Configuration</button>
            </form>
        </div>
    </div>';
}

/**
 * Ticket Log page.
 */
function invoice_paid_callback_page_logs($vars)
{
    $modulelink = $vars['modulelink'];
    $page = isset($_REQUEST['p']) ? max(1, (int) $_REQUEST['p']) : 1;
    $perPage = 25;
    $offset = ($page - 1) * $perPage;

    $filterStatus = isset($_REQUEST['filter_status']) ? $_REQUEST['filter_status'] : '';
    $filterType = isset($_REQUEST['filter_type']) ? $_REQUEST['filter_type'] : '';

    $query = Capsule::table('mod_invoice_callback_log');

    if ($filterStatus) {
        $query->where('status', $filterStatus);
    }
    if ($filterType) {
        $query->where('invoice_type', $filterType);
    }

    $totalRecords = $query->count();
    $totalPages = max(1, ceil($totalRecords / $perPage));

    $logs = $query->orderBy('created_at', 'desc')
        ->offset($offset)
        ->limit($perPage)
        ->get();

    echo '
    <div class="panel panel-default">
        <div class="panel-heading">
            <h3 class="panel-title">Ticket Log</h3>
        </div>
        <div class="panel-body">
            <form method="GET" class="form-inline" style="margin-bottom: 15px;">
                <input type="hidden" name="module" value="invoice_paid_callback">
                <input type="hidden" name="action" value="logs">
                <div class="form-group">
                    <label>Invoice Type:</label>
                    <select name="filter_type" class="form-control input-sm">
                        <option value="">All</option>
                        <option value="first"' . ($filterType === 'first' ? ' selected' : '') . '>First Order</option>
                        <option value="renewal"' . ($filterType === 'renewal' ? ' selected' : '') . '>Renewal</option>
                    </select>
                </div>
                <div class="form-group" style="margin-left: 10px;">
                    <label>Status:</label>
                    <select name="filter_status" class="form-control input-sm">
                        <option value="">All</option>
                        <option value="sent"' . ($filterStatus === 'sent' ? ' selected' : '') . '>Created</option>
                        <option value="failed"' . ($filterStatus === 'failed' ? ' selected' : '') . '>Failed</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-sm btn-default" style="margin-left: 10px;">Filter</button>
                <a href="' . $modulelink . '&action=logs" class="btn btn-sm btn-link">Reset</a>
                <span class="pull-right text-muted">' . $totalRecords . ' total record(s)</span>
            </form>

            <table class="table table-striped table-bordered table-condensed">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Date</th>
                        <th>Invoice</th>
                        <th>Client</th>
                        <th>Product Group</th>
                        <th>Product</th>
                        <th>Invoice Type</th>
                        <th>Status</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>';

    if (count($logs) > 0) {
        foreach ($logs as $log) {
            $statusClass = $log->status === 'sent' ? 'success' : 'danger';
            $statusLabel = $log->status === 'sent' ? 'Created' : 'Failed';
            $typeLabel = $log->invoice_type === 'renewal' ? 'Renewal' : 'First Order';
            $typeClass = $log->invoice_type === 'renewal' ? 'warning' : 'primary';
            echo '<tr>
                <td>' . $log->id . '</td>
                <td>' . htmlspecialchars($log->created_at) . '</td>
                <td><a href="invoices.php?action=edit&id=' . $log->invoice_id . '">#' . $log->invoice_id . '</a></td>
                <td><a href="clientssummary.php?userid=' . $log->client_id . '">' . htmlspecialchars($log->client_name) . '</a></td>
                <td>' . htmlspecialchars($log->product_group) . '</td>
                <td>' . htmlspecialchars($log->product_name) . '</td>
                <td><span class="label label-' . $typeClass . '">' . $typeLabel . '</span></td>
                <td><span class="label label-' . $statusClass . '">' . $statusLabel . '</span></td>
                <td><small>' . htmlspecialchars($log->details ?: '-') . '</small></td>
            </tr>';
        }
    } else {
        echo '<tr><td colspan="9" class="text-center text-muted">No ticket log records found.</td></tr>';
    }

    echo '      </tbody>
            </table>';

    if ($totalPages > 1) {
        echo '<nav class="text-center"><ul class="pagination">';
        for ($i = 1; $i <= $totalPages; $i++) {
            $activeClass = ($i === $page) ? ' class="active"' : '';
            echo '<li' . $activeClass . '><a href="' . $modulelink . '&action=logs&p=' . $i . '&filter_status=' . urlencode($filterStatus) . '&filter_type=' . urlencode($filterType) . '">' . $i . '</a></li>';
        }
        echo '</ul></nav>';
    }

    echo '  </div>
    </div>';
}

/**
 * Handle POST form submissions.
 */
function invoice_paid_callback_handle_post($vars)
{
    $formAction = isset($_POST['form_action']) ? $_POST['form_action'] : '';

    if ($formAction === 'save_groups') {
        $groups = isset($_POST['groups']) ? $_POST['groups'] : [];

        Capsule::table('mod_invoice_callback_groups')->truncate();

        foreach ($groups as $groupId => $settings) {
            $group = Capsule::table('tblproductgroups')->where('id', $groupId)->first();
            if (!$group) {
                continue;
            }

            $isActive = isset($settings['active']) ? true : false;

            // Collect selected department IDs as arrays
            $firstDepts = isset($settings['first_depts']) ? array_map('intval', $settings['first_depts']) : [];
            $renewalDepts = isset($settings['renewal_depts']) ? array_map('intval', $settings['renewal_depts']) : [];

            Capsule::table('mod_invoice_callback_groups')->insert([
                'product_group_id'          => $groupId,
                'product_group_name'        => $group->name,
                'is_active'                 => $isActive,
                'trigger_on_first'          => isset($settings['trigger_first']) ? true : false,
                'trigger_on_renewal'        => isset($settings['trigger_renewal']) ? true : false,
                'first_department_ids'      => !empty($firstDepts) ? json_encode($firstDepts) : null,
                'renewal_department_ids'    => !empty($renewalDepts) ? json_encode($renewalDepts) : null,
                'first_email_template_id'   => !empty($settings['first_tpl']) ? (int) $settings['first_tpl'] : null,
                'renewal_email_template_id' => !empty($settings['renewal_tpl']) ? (int) $settings['renewal_tpl'] : null,
                'created_at'                => date('Y-m-d H:i:s'),
                'updated_at'                => date('Y-m-d H:i:s'),
            ]);
        }

        echo '<div class="alert alert-success"><strong>Saved!</strong> Product group configuration updated successfully.</div>';
    }
}
