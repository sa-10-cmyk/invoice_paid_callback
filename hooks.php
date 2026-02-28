<?php
/**
 * WHMCS Invoice Paid Callback - Hook Registration
 *
 * This file is auto-loaded by WHMCS when the addon module is active.
 * It registers the InvoicePaid hook that raises support tickets
 * with separate handling for first order vs renewal invoices.
 *
 * @package    InvoicePaidCallback
 * @version    2.1.0
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

use WHMCS\Database\Capsule;

add_hook('InvoicePaid', 1, function ($vars) {

    $invoiceId = $vars['invoiceid'];

    try {
        // Check if module tables exist (module is active)
        if (!Capsule::schema()->hasTable('mod_invoice_callback_groups')) {
            return;
        }

        // Get module settings
        $settings = invoice_paid_callback_get_settings();
        if (!$settings) {
            return;
        }

        // Check if ticket creation is enabled
        if (empty($settings['enable_ticket']) || $settings['enable_ticket'] !== 'on') {
            return;
        }

        // Get active monitored groups
        $monitoredGroups = Capsule::table('mod_invoice_callback_groups')
            ->where('is_active', true)
            ->get();

        if ($monitoredGroups->isEmpty()) {
            return;
        }

        // Build a lookup: product_group_id => group config object
        $groupLookup = [];
        foreach ($monitoredGroups as $mg) {
            $groupLookup[$mg->product_group_id] = $mg;
        }

        // Fetch invoice details via local API
        $invoice = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
        if ($invoice['result'] !== 'success') {
            logActivity("InvoicePaidCallback: Failed to fetch invoice #{$invoiceId}");
            return;
        }

        $clientId = $invoice['userid'];

        // Fetch client details
        $client = localAPI('GetClientsDetails', ['clientid' => $clientId, 'stats' => true]);
        if ($client['result'] !== 'success') {
            logActivity("InvoicePaidCallback: Failed to fetch client #{$clientId}");
            return;
        }

        // Check each invoice line item for matching products
        $matchedItems = [];

        if (!empty($invoice['items']['item'])) {
            foreach ($invoice['items']['item'] as $item) {
                $relId = $item['relid'];
                $type  = $item['type'];

                if ($type === 'Hosting' && $relId > 0) {
                    $product = invoice_paid_callback_get_product($relId);
                    if ($product && isset($groupLookup[$product['group_id']])) {
                        $groupConfig = $groupLookup[$product['group_id']];

                        // Determine if this is a first order or renewal
                        $invoiceType = invoice_paid_callback_detect_type($relId, $invoiceId);

                        // Check if this type should trigger
                        if ($invoiceType === 'first' && !$groupConfig->trigger_on_first) {
                            continue;
                        }
                        if ($invoiceType === 'renewal' && !$groupConfig->trigger_on_renewal) {
                            continue;
                        }

                        $matchedItems[] = [
                            'item_description'  => $item['description'],
                            'item_amount'       => $item['amount'],
                            'product_name'      => $product['product_name'],
                            'product_group'     => $product['group_name'],
                            'product_group_id'  => $product['group_id'],
                            'domain'            => $product['domain'],
                            'hosting_id'        => $relId,
                            'invoice_type'      => $invoiceType,
                            'group_config'      => $groupConfig,
                        ];
                    }
                }
            }
        }

        if (empty($matchedItems)) {
            return;
        }

        logActivity("InvoicePaidCallback: Invoice #{$invoiceId} has " . count($matchedItems) . " monitored product(s). Raising ticket(s).");

        // Build base notification data
        $baseData = [
            'invoice_id'     => $invoiceId,
            'invoice_num'    => $invoice['invoicenum'] ?: $invoiceId,
            'invoice_date'   => $invoice['date'],
            'invoice_total'  => $invoice['total'],
            'payment_method' => $invoice['paymentmethod'],
            'client_id'      => $clientId,
            'client_name'    => $client['fullname'],
            'client_email'   => $client['email'],
            'client_company' => $client['companyname'],
        ];

        // Build ticket jobs: one ticket per department per matched item group
        // Each product group may have multiple departments selected
        $ticketJobs = [];
        foreach ($matchedItems as $matchedItem) {
            $gc = $matchedItem['group_config'];
            $isRenewal = ($matchedItem['invoice_type'] === 'renewal');

            // Get department IDs (JSON array) for this invoice type
            $deptIdsJson = $isRenewal ? $gc->renewal_department_ids : $gc->first_department_ids;
            $deptIds = $deptIdsJson ? json_decode($deptIdsJson, true) : [];

            // Fallback to default department if none selected
            if (empty($deptIds)) {
                $deptIds = [(int) ($settings['default_department_id'] ?: 1)];
            }

            $tplId = $isRenewal
                ? $gc->renewal_email_template_id
                : $gc->first_email_template_id;

            // Create a ticket job for each selected department
            foreach ($deptIds as $deptId) {
                $key = (int) $deptId . '_' . ($tplId ?: '0') . '_' . $matchedItem['invoice_type'];

                if (!isset($ticketJobs[$key])) {
                    $ticketJobs[$key] = [
                        'department_id'  => (int) $deptId,
                        'template_id'    => $tplId ? (int) $tplId : null,
                        'invoice_type'   => $matchedItem['invoice_type'],
                        'items'          => [],
                    ];
                }
                $ticketJobs[$key]['items'][] = $matchedItem;
            }
        }

        // Create one ticket per department job
        foreach ($ticketJobs as $job) {
            $ticketData = array_merge($baseData, [
                'matched_items' => $job['items'],
                'invoice_type'  => $job['invoice_type'],
            ]);

            invoice_paid_callback_create_ticket($ticketData, $settings, $job['department_id'], $job['template_id']);
        }

    } catch (\Exception $e) {
        logActivity("InvoicePaidCallback: Error processing invoice #{$invoiceId} - " . $e->getMessage());
    }
});

/**
 * Detect whether this is a first order or renewal invoice for the hosting service.
 *
 * Logic: If the service registration date matches the invoice date (same month/year),
 * or if no previous paid invoices exist for this service, it's a first order.
 * Otherwise it's a renewal.
 */
function invoice_paid_callback_detect_type($hostingId, $currentInvoiceId)
{
    try {
        $hosting = Capsule::table('tblhosting')->where('id', $hostingId)->first();
        if (!$hosting) {
            return 'first';
        }

        // Count how many PAID invoices exist for this hosting service BEFORE this one
        $previousPaidInvoices = Capsule::table('tblinvoiceitems')
            ->join('tblinvoices', 'tblinvoices.id', '=', 'tblinvoiceitems.invoiceid')
            ->where('tblinvoiceitems.relid', $hostingId)
            ->where('tblinvoiceitems.type', 'Hosting')
            ->where('tblinvoices.status', 'Paid')
            ->where('tblinvoices.id', '!=', $currentInvoiceId)
            ->count();

        return ($previousPaidInvoices > 0) ? 'renewal' : 'first';
    } catch (\Exception $e) {
        logActivity("InvoicePaidCallback: Error detecting invoice type for hosting #{$hostingId} - " . $e->getMessage());
        return 'first';
    }
}

/**
 * Get addon module settings from WHMCS.
 */
function invoice_paid_callback_get_settings()
{
    try {
        $settings = Capsule::table('tbladdonmodules')
            ->where('module', 'invoice_paid_callback')
            ->pluck('value', 'setting');

        return $settings->toArray();
    } catch (\Exception $e) {
        return null;
    }
}

/**
 * Get product details for a hosting/service record.
 */
function invoice_paid_callback_get_product($hostingId)
{
    try {
        $hosting = Capsule::table('tblhosting')->where('id', $hostingId)->first();
        if (!$hosting) {
            return null;
        }

        $product = Capsule::table('tblproducts')->where('id', $hosting->packageid)->first();
        if (!$product) {
            return null;
        }

        $group = Capsule::table('tblproductgroups')->where('id', $product->gid)->first();

        return [
            'product_name' => $product->name,
            'group_name'   => $group ? $group->name : 'Unknown',
            'group_id'     => $product->gid,
            'domain'       => $hosting->domain,
        ];
    } catch (\Exception $e) {
        return null;
    }
}

/**
 * Build ticket subject and message content from a WHMCS email template.
 *
 * Fetches the template, resolves ALL WHMCS-standard merge fields for
 * client, service/hosting, invoice, and product data so that templates
 * created in Setup > Email Templates work exactly as expected.
 *
 * Returns ['subject' => ..., 'message' => ...].
 * Falls back to a default message if no template is selected.
 */
function invoice_paid_callback_build_ticket_content($data, $templateId)
{
    // Build the full set of WHMCS merge field replacements
    $replacements = invoice_paid_callback_build_merge_fields($data);

    // If a WHMCS email template is selected, use its subject + message
    if ($templateId) {
        try {
            $template = Capsule::table('tblemailtemplates')->where('id', $templateId)->first();
            if ($template) {
                $subject = str_replace(array_keys($replacements), array_values($replacements), $template->subject);
                $message = str_replace(array_keys($replacements), array_values($replacements), $template->message);

                // WHMCS stores email templates as HTML. Convert to clean
                // plain text so the ticket body doesn't show raw <div> tags.
                $message = strtr($message, [
                    '</div>' => "\n",
                    '<br>'   => "\n",
                    '<br/>'  => "\n",
                    '<br />' => "\n",
                    '</p>'   => "\n\n",
                ]);
                $message = strip_tags($message);
                // Clean up excessive blank lines and trailing whitespace
                $message = preg_replace("/[ \t]+$/m", '', $message);
                $message = preg_replace("/\n{3,}/", "\n\n", $message);
                $message = trim($message);

                return ['subject' => $subject, 'message' => $message];
            }
        } catch (\Exception $e) {
            logActivity("InvoicePaidCallback: Failed to load email template #{$templateId} - " . $e->getMessage());
        }
    }

    // Default fallback
    $invoiceType = ucfirst($data['invoice_type']);
    $subject = "{$invoiceType} - Invoice #{$data['invoice_id']} Paid - {$data['client_name']}";

    $message = "{$invoiceType} invoice has been marked as PAID and requires action.\n\n";
    $message .= "========================================\n";
    $message .= " INVOICE DETAILS\n";
    $message .= "========================================\n";
    $message .= "Invoice ID:      #{$data['invoice_num']}\n";
    $message .= "Invoice Date:    {$data['invoice_date']}\n";
    $message .= "Total Amount:    {$data['invoice_total']}\n";
    $message .= "Payment Method:  {$data['payment_method']}\n";
    $message .= "Invoice Type:    {$invoiceType}\n\n";

    $message .= "========================================\n";
    $message .= " CLIENT DETAILS\n";
    $message .= "========================================\n";
    $message .= "Client Name:     {$data['client_name']}\n";
    $message .= "Client Email:    {$data['client_email']}\n";
    if (!empty($data['client_company'])) {
        $message .= "Company:         {$data['client_company']}\n";
    }
    $message .= "Client ID:       #{$data['client_id']}\n\n";

    $message .= "========================================\n";
    $message .= " PRODUCTS REQUIRING ACTION\n";
    $message .= "========================================\n";
    foreach ($data['matched_items'] as $i => $item) {
        $message .= "\n" . ($i + 1) . ". " . $item['product_name'] . "\n";
        $message .= "   Category:    " . $item['product_group'] . "\n";
        $message .= "   Domain:      " . ($item['domain'] ?: 'N/A') . "\n";
        $message .= "   Amount:      " . $item['item_amount'] . "\n";
        $message .= "   Service ID:  #" . $item['hosting_id'] . "\n";
    }

    $message .= "\n========================================\n";
    $message .= "This ticket was automatically created by the Invoice Paid Callback module.\n";

    return ['subject' => $subject, 'message' => $message];
}

/**
 * Build all WHMCS-standard merge field replacements from invoice, client, and service data.
 *
 * Covers: {$client_name}, {$client_email}, {$service_product_name},
 * {$service_domain}, {$service_next_due_date}, {$service_recurring_amount},
 * and many more standard WHMCS fields.
 */
function invoice_paid_callback_build_merge_fields($data)
{
    $replacements = [];

    // --- Client fields ---
    $replacements['{$client_name}']      = $data['client_name'] ?? '';
    $replacements['{$client_email}']     = $data['client_email'] ?? '';
    $replacements['{$client_company}']   = $data['client_company'] ?? '';
    $replacements['{$client_id}']        = $data['client_id'] ?? '';

    // Also support WHMCS-native client merge fields
    try {
        $clientRow = Capsule::table('tblclients')->where('id', $data['client_id'])->first();
        if ($clientRow) {
            $replacements['{$client_first_name}'] = $clientRow->firstname;
            $replacements['{$client_last_name}']  = $clientRow->lastname;
            $replacements['{$client_address1}']   = $clientRow->address1;
            $replacements['{$client_address2}']   = $clientRow->address2;
            $replacements['{$client_city}']       = $clientRow->city;
            $replacements['{$client_state}']      = $clientRow->state;
            $replacements['{$client_postcode}']   = $clientRow->postcode;
            $replacements['{$client_country}']    = $clientRow->country;
            $replacements['{$client_phonenumber}'] = $clientRow->phonenumber;
        }
    } catch (\Exception $e) {
        // Non-critical, continue
    }

    // --- Invoice fields ---
    $replacements['{$invoice_id}']       = $data['invoice_id'] ?? '';
    $replacements['{$invoice_num}']      = $data['invoice_num'] ?? '';
    $replacements['{$invoice_date}']     = $data['invoice_date'] ?? '';
    $replacements['{$invoice_total}']    = $data['invoice_total'] ?? '';
    $replacements['{$payment_method}']   = $data['payment_method'] ?? '';
    $replacements['{$invoice_type}']     = ucfirst($data['invoice_type'] ?? 'first');

    // --- Service/Hosting fields (from the first matched item) ---
    if (!empty($data['matched_items'])) {
        $firstItem = $data['matched_items'][0];
        $hostingId = $firstItem['hosting_id'] ?? null;

        if ($hostingId) {
            try {
                $hosting = Capsule::table('tblhosting')->where('id', $hostingId)->first();
                if ($hosting) {
                    $product = Capsule::table('tblproducts')->where('id', $hosting->packageid)->first();
                    $productName = $product ? $product->name : '';

                    // Standard WHMCS service merge fields
                    $replacements['{$service_product_name}']    = $productName;
                    $replacements['{$service_domain}']          = $hosting->domain;
                    $replacements['{$service_next_due_date}']   = $hosting->nextduedate;
                    $replacements['{$service_recurring_amount}'] = $hosting->amount;
                    $replacements['{$service_billing_cycle}']   = $hosting->billingcycle;
                    $replacements['{$service_signup_date}']     = $hosting->regdate;
                    $replacements['{$service_dedicated_ip}']    = $hosting->dedicatedip;
                    $replacements['{$service_assigned_ips}']    = $hosting->assignedips;
                    $replacements['{$service_username}']        = $hosting->username;
                    $replacements['{$service_server_name}']     = '';
                    $replacements['{$service_server_hostname}'] = '';
                    $replacements['{$service_server_ip}']       = '';

                    // Try to get server details
                    if ($hosting->server) {
                        $server = Capsule::table('tblservers')->where('id', $hosting->server)->first();
                        if ($server) {
                            $replacements['{$service_server_name}']     = $server->name;
                            $replacements['{$service_server_hostname}'] = $server->hostname;
                            $replacements['{$service_server_ip}']       = $server->ipaddress;
                        }
                    }
                }
            } catch (\Exception $e) {
                logActivity("InvoicePaidCallback: Error loading service data for hosting #{$hostingId} - " . $e->getMessage());
            }
        }

        // Build product list for {$product_list} merge field
        $productList = '';
        foreach ($data['matched_items'] as $i => $item) {
            $productList .= ($i + 1) . ". " . $item['product_name']
                . " (" . $item['product_group'] . ")"
                . " - Domain: " . ($item['domain'] ?: 'N/A')
                . " - Amount: " . $item['item_amount']
                . " - Service ID: #" . $item['hosting_id'] . "\n";
        }
        $replacements['{$product_list}'] = $productList;
    }

    return $replacements;
}

/**
 * Create a support ticket for the paid invoice.
 */
function invoice_paid_callback_create_ticket($data, $settings, $departmentId, $templateId)
{
    $content = invoice_paid_callback_build_ticket_content($data, $templateId);
    $subject = $content['subject'];
    $ticketMessage = $content['message'];

    $invoiceType = ucfirst($data['invoice_type']);
    $priority = !empty($settings['ticket_priority']) ? $settings['ticket_priority'] : 'Medium';

    $ticketData = [
        'deptid'   => $departmentId,
        'subject'  => $subject,
        'message'  => $ticketMessage,
        'clientid' => $data['client_id'],
        'priority' => $priority,
        'admin'    => true,
        'noemail'  => true,
    ];

    $result = localAPI('OpenTicket', $ticketData);

    $status = ($result['result'] === 'success') ? 'sent' : 'failed';
    $details = ($result['result'] === 'success')
        ? "Ticket #{$result['tid']} created in dept #{$departmentId}" . ($templateId ? " using template #{$templateId}" : " (default template)")
        : "Failed: " . ($result['message'] ?? 'Unknown error');

    // Log for each matched item
    foreach ($data['matched_items'] as $item) {
        invoice_paid_callback_log(
            $data['invoice_id'],
            $data['client_id'],
            $data['client_name'],
            $item['product_group'],
            $item['product_name'],
            $data['invoice_type'],
            'ticket',
            $status,
            $details
        );
    }

    if ($result['result'] === 'success') {
        logActivity("InvoicePaidCallback: [{$invoiceType}] Ticket #{$result['tid']} created for invoice #{$data['invoice_id']}");
    } else {
        logActivity("InvoicePaidCallback: [{$invoiceType}] Ticket creation FAILED for invoice #{$data['invoice_id']} - " . ($result['message'] ?? ''));
    }
}

/**
 * Insert a record into the ticket log table.
 */
function invoice_paid_callback_log($invoiceId, $clientId, $clientName, $group, $product, $invoiceType, $notifType, $status, $details = '')
{
    try {
        Capsule::table('mod_invoice_callback_log')->insert([
            'invoice_id'        => $invoiceId,
            'client_id'         => $clientId,
            'client_name'       => $clientName,
            'product_group'     => $group,
            'product_name'      => $product,
            'invoice_type'      => $invoiceType,
            'notification_type' => $notifType,
            'status'            => $status,
            'details'           => $details,
            'created_at'        => date('Y-m-d H:i:s'),
        ]);
    } catch (\Exception $e) {
        logActivity("InvoicePaidCallback: Failed to write log - " . $e->getMessage());
    }
}
