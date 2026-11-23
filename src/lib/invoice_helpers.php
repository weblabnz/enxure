<?php
// Pure invoice/email helper functions — no $mysqli, no session, no globals.
// Functions that touch the database or PHPMailer state (processInvoice,
// generateInvoiceNumber, notifyChannel, sendOverdueReminders, etc.) live in
// enxure.php instead.

// Curated color choices offered in Settings > Branding (and reused for the
// app's own Accent Color picker in Preferences) so a new install can pick a
// coherent look in one click instead of hand-tuning a hex value.
function enxureBrandPresets(): array
{
    return [
        'enXure Blue' => '#4a90e2',
        'Slate' => '#475569',
        'Emerald' => '#10b981',
        'Violet' => '#8b5cf6',
        'Amber' => '#d97706',
        'Rose' => '#e11d48',
        'Teal' => '#0d9488',
        'Charcoal' => '#1f2937',
    ];
}

// Darkens ($percent < 0) or lightens ($percent > 0, 0..1 range either way) a
// hex color, e.g. for a button's hover state derived from the one brand color
// setting stores.
function enxureShadeColor(string $hex, float $percent): string
{
    $hex = ltrim($hex, '#');
    if (strlen($hex) === 3) {
        $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
        return '#4a90e2';
    }
    $channels = sscanf($hex, "%02x%02x%02x");
    $adjust = function (int $c) use ($percent): int {
        $delta = $percent < 0 ? $c : (255 - $c);
        return (int) max(0, min(255, round($c + $delta * $percent)));
    };
    return sprintf('#%02x%02x%02x', $adjust($channels[0]), $adjust($channels[1]), $adjust($channels[2]));
}

// Prefers the configured Settings > Payments "Public URL" over the current
// request's Host header, since Pay Now links and Stripe/PayPal redirect URLs
// are often built by the cron container, whose internal hostname ("nginx")
// isn't reachable by a browser. Returns null when neither is available, so
// callers can omit the Pay Now button instead of emitting a dead link.
function enxurePublicBaseUrl(array $settings): ?string
{
    $configured = trim($settings['public_url'] ?? '');
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host !== '' && $host !== 'nginx') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $host;
    }
    return null;
}

// Standalone message page shared by the Pay Now / payment return routes for
// non-happy-path cases (invoice not found, already paid, gateway error,
// cancelled). $message may contain pre-escaped HTML, not raw user input.
function enxureSimplePage(string $title, string $heading, string $message): string
{
    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . htmlspecialchars($title) . '</title><meta name="robots" content="noindex, nofollow"><style>*{box-sizing:border-box;}body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Inter,Roboto,sans-serif;background:#0a0f1c;color:#f7f9fc;margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:2rem 1.25rem;}.box{max-width:440px;text-align:center;}h1{font-size:1.3rem;margin:0 0 0.75rem;}p{color:#90a0bb;font-size:0.92rem;line-height:1.5;}a{color:#4f7cff;}</style></head><body><div class="box"><h1>' . htmlspecialchars($heading) . '</h1><p>' . $message . '</p></div></body></html>';
}

// Inverse of stripeAmountToMinorUnits() — converts a Checkout Session/webhook's
// amount_total (always an integer in the currency's smallest unit) back into
// a normal decimal amount for recordInvoicePayment().
function stripeAmountFromMinorUnits(int $minorUnits, string $currencyCode): float
{
    $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    if (in_array(strtoupper($currencyCode), $zeroDecimal, true)) {
        return (float) $minorUnits;
    }
    return round($minorUnits / 100, 2);
}

function invoiceWatermarkFingerprint(array $settings): string
{
    $key = trim($settings['license_key'] ?? '');
    if ($key === '') {
        return '';
    }
    return substr(hash('sha256', $key), 0, 10);
}

function enxureResolveCurrency(?string $recordCurrency, array $settings): string
{
    $recordCurrency = trim((string) $recordCurrency);
    if ($recordCurrency !== '') {
        return strtoupper($recordCurrency);
    }
    return strtoupper($settings['currency'] ?? (getenv('APP_CURRENCY') ?: 'USD'));
}

function enxureNormalizeCurrencyCode(string $raw): string
{
    return substr(strtoupper(preg_replace('/[^A-Za-z]/', '', $raw)), 0, 3);
}

function enxureGroupAmountsByCurrency(array $rows, string $amountKey, array $settings): array
{
    $out = [];
    foreach ($rows as $row) {
        $ccy = enxureResolveCurrency($row['currency'] ?? '', $settings);
        $out[$ccy] = ($out[$ccy] ?? 0) + (float) ($row[$amountKey] ?? 0);
    }
    return $out;
}

function enxureFormatMoneyByCurrency(array $byCcy): string
{
    if (empty($byCcy)) {
        return '$0.00';
    }
    $parts = [];
    foreach ($byCcy as $ccy => $amount) {
        $parts[] = htmlspecialchars($ccy) . ' $' . number_format($amount, 2);
    }
    return implode(' + ', $parts);
}

// Like enxureGroupAmountsByCurrency() but merges several summed columns from
// an already currency-grouped SQL result (SELECT currency, SUM(...) AS foo,
// SUM(...) AS bar ... GROUP BY currency) into one array per resolved
// currency, so e.g. a raw '' row and an explicit 'USD' row both fold into
// the same 'USD' bucket instead of staying split.
function enxureGroupRowsByCurrency(array $rows, array $sumKeys, array $settings): array
{
    $out = [];
    foreach ($rows as $row) {
        $ccy = enxureResolveCurrency($row['currency'] ?? '', $settings);
        if (!isset($out[$ccy])) {
            $out[$ccy] = array_fill_keys($sumKeys, 0.0);
        }
        foreach ($sumKeys as $key) {
            $out[$ccy][$key] += (float) ($row[$key] ?? 0);
        }
    }
    return $out;
}

// For the CSV/IIF export preview banners, which show a single number: stay a
// plain float in the common single-currency case (unchanged look), fall back
// to the "CCY $x + CCY $y" grouped string only once a second currency shows up.
function enxureStatDisplay(array $byCcy)
{
    if (count($byCcy) <= 1) {
        return round(array_sum($byCcy), 2);
    }
    return enxureFormatMoneyByCurrency($byCcy);
}

// The one place a string that might carry a thousands-separator comma (a
// number_format()'d amount fed back in, a pasted "$1,200.00", an Excel-
// exported CSV cell) gets turned into a float — (float)/floatval() alone
// stop at the first non-digit, silently truncating "1,200.00" to 1.0.
function enxureParseAmount($raw): float
{
    return (float) str_replace(',', '', trim((string) $raw));
}

// Best-effort reconstruction of an invoice/quote's line items from its
// stored HTML, for rows saved before line_items_json existed — powers
// Duplicate on older invoices. Only recognizes the default/compact
// template's plain (no class attribute) row shape; returns [] rather than
// guessing for anything else, including a custom template, so the caller
// can fall back to one blank line item instead of a wrong one.
function enxureExtractLineItemsFromHtml(string $html): array
{
    if (!preg_match_all('/<tr><td>(.*?)<\/td><td>(.*?)<\/td><td>(.*?)<\/td><\/tr>/s', $html, $matches, PREG_SET_ORDER)) {
        return [];
    }
    $items = [];
    foreach ($matches as $m) {
        if (!preg_match('/([\d,]+\.\d{2})\s*$/', $m[3], $amountMatch)) {
            continue;
        }
        $items[] = [
            'code' => html_entity_decode($m[1], ENT_QUOTES),
            'desc' => html_entity_decode($m[2], ENT_QUOTES),
            'amount' => number_format(enxureParseAmount($amountMatch[1]), 2),
        ];
    }
    return $items;
}

// Computes subtotal/discount/tax/total from line items and a single
// invoice-level discount % and tax % (not per line item). Discount is taken
// off the subtotal first, then tax applied to what's left. Mutates
// $lineItems in place only to normalize 'amount' to a formatted string.
function computeInvoiceTotals(array &$lineItems, float $discountPct, float $taxRate): array
{
    $discountPct = max(0, min(100, $discountPct));
    $taxRate = max(0, min(100, $taxRate));
    $subtotal = 0.0;
    foreach ($lineItems as &$li) {
        $raw = (float) ($li['amount'] ?? 0);
        $li['amount'] = number_format($raw, 2);
        $subtotal += $raw;
    }
    unset($li);
    $discount = $subtotal * $discountPct / 100;
    $net = $subtotal - $discount;
    $tax = $net * $taxRate / 100;
    return [
        'subtotal' => round($subtotal, 2),
        'discount_pct' => $discountPct,
        'discount' => round($discount, 2),
        'tax_rate' => $taxRate,
        'tax' => round($tax, 2),
        'total' => round($net + $tax, 2),
    ];
}

function enxureNormalizeRecurringItems($raw): array
{
    $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    $items = [];
    foreach ($decoded as $li) {
        if (!is_array($li)) {
            continue;
        }
        $desc = trim((string) ($li['desc'] ?? ''));
        $amount = round((float) ($li['amount'] ?? 0), 2);
        if ($desc === '' || $amount == 0.0) {
            continue;
        }
        $code = trim((string) ($li['code'] ?? ''));
        $items[] = ['code' => mb_substr($code !== '' ? $code : 'WEB01', 0, 20), 'desc' => mb_substr($desc, 0, 255), 'amount' => $amount];
    }
    return $items;
}

function enxureRecurringLineItems(array $client): array
{
    $items = enxureNormalizeRecurringItems($client['recurring_items_json'] ?? null);
    if ($items) {
        return $items;
    }
    return [['code' => 'WEB01', 'desc' => 'Website management', 'amount' => (float) ($client['monthly_rate'] ?? 0)]];
}

function enxureMarkExpensesBilled($mysqli, array $expenseIds, int $clientId, int $invoiceId): void
{
    $expenseIds = array_values(array_unique(array_filter(array_map('intval', $expenseIds))));
    if (empty($expenseIds) || $clientId <= 0 || $invoiceId <= 0) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($expenseIds), '?'));
    $types = 'ii' . str_repeat('i', count($expenseIds));
    $stmt = $mysqli->prepare("UPDATE enxure_expenses SET billed_invoice_id = ? WHERE billable_client_id = ? AND billed_invoice_id IS NULL AND id IN ($placeholders)");
    $stmt->bind_param($types, $invoiceId, $clientId, ...$expenseIds);
    $stmt->execute();
}

// Formats a percentage for display without a trailing ".00" (7.5% not 7.50%,
// but 10% not 10.).
function formatPct(float $pct): string
{
    return rtrim(rtrim(number_format($pct, 2), '0'), '.') . '%';
}

// Fixed whitelist of expense categories, used to validate save_expense/import
// input and to label the Category select and accounting export mapping (see
// buildAccountingJournal()).
function expenseCategories(): array
{
    return [
        'home_office' => 'Home office',
        'communication' => 'Communication',
        'repairs_maintenance' => 'Repairs and maintenance',
        'motor_vehicle' => 'Motor vehicle',
        'acc_levies' => 'Accident compensation levies',
        'stationery' => 'Stationery',
        'subscriptions' => 'Subscriptions',
        'replacement_equipment' => 'Replacement Equipment',
        'software' => 'Software',
        'depreciation' => 'Depreciation',
        'other' => 'Other',
    ];
}

// $template selects the layout CSS only; every other element (line items,
// summary rows, footer, watermark) is shared between templates. 'compact' is
// a terser layout for invoices with many line items; 'detailed' is the
// default; 'custom' renders $customTemplate through enxureRenderTemplate()
// instead of the built-in markup below.
function generateInvoiceHTML($recipient, $date, $dueDate, $invoiceNumber, $amount, $accountName, $accountNumber, $senderEmail, $lineItems = [], $brandColor = '#4a90e2', $footerText = '', $currencyCode = 'USD', $licenseFingerprint = '', $discountPct = 0.0, $taxRate = 0.0, $template = 'detailed', ?string $payUrl = null, bool $showPoweredBy = true, string $vatNumber = '', string $recipientPhone = '', string $recipientAddress = '', ?string $customTemplate = null, string $businessName = '', string $documentType = 'Invoice', ?string $quoteExpiresAt = null, string $recipientContactName = '', string $clientReference = '')
{
    $watermarkComment = $licenseFingerprint !== '' ? "<!-- lic:{$licenseFingerprint} -->" : '';
    $watermarkSpan = $licenseFingerprint !== '' ? "<span style=\"font-size:1px;color:#f9f9f8;user-select:none;\">{$licenseFingerprint}</span>" : '';

    if ($template === 'custom' && $customTemplate !== null && trim($customTemplate) !== '') {
        $subtotal = array_sum(array_map('enxureParseAmount', array_column($lineItems, 'amount')));
        $discountAmt = $subtotal * $discountPct / 100;
        $taxAmt = ($subtotal - $discountAmt) * $taxRate / 100;
        return $watermarkComment . enxureRenderTemplate($customTemplate, [
            'business_name' => $businessName,
            'document_type' => $documentType,
            'vat_number' => $vatNumber,
            'recipient' => $recipient,
            'recipient_phone' => $recipientPhone,
            'recipient_address' => $recipientAddress,
            'recipient_contact_name' => $recipientContactName,
            'date' => $date,
            'due_date' => $dueDate,
            'quote_expires_at' => $quoteExpiresAt ?? '',
            'invoice_number' => $invoiceNumber,
            'client_reference' => $clientReference,
            'has_client_reference' => $clientReference !== '',
            'amount' => $amount,
            'currency_code' => $currencyCode,
            'account_name' => $accountName,
            'account_number' => $accountNumber,
            'sender_email' => $senderEmail,
            'brand_color' => $brandColor,
            'footer_text' => $footerText,
            'line_items' => array_map(fn($li) => ['code' => $li['code'] ?? '', 'desc' => $li['desc'] ?? '', 'amount' => $li['amount'] ?? '0.00'], $lineItems),
            'subtotal' => number_format($subtotal, 2),
            'discount_pct' => formatPct($discountPct),
            'discount' => number_format($discountAmt, 2),
            'tax_rate' => formatPct($taxRate),
            'tax' => number_format($taxAmt, 2),
            'has_discount' => $discountPct > 0,
            'has_tax' => $taxRate > 0,
            'pay_url' => $payUrl ?? '',
            'has_pay_url' => $payUrl !== null,
            'show_powered_by' => $showPoweredBy,
            'logo_tag' => '<img src="cid:logo_cid" alt="Logo" />',
        ]) . $watermarkSpan;
    }

    $linesHtml = "";
    foreach ($lineItems as $item) {
        $linesHtml .= "<tr><td>" . htmlspecialchars($item['code']) . "</td><td>" . htmlspecialchars($item['desc']) . "</td><td>" . htmlspecialchars($currencyCode) . " \${$item['amount']}</td></tr>";
    }

    // Subtotal/Discount/Tax rows only appear when actually used; a plain
    // invoice just shows line items and a Total row.
    $summaryRowsHtml = "";
    if ($discountPct > 0 || $taxRate > 0) {
        $subtotal = array_sum(array_map('enxureParseAmount', array_column($lineItems, 'amount')));
        $discountAmt = $subtotal * $discountPct / 100;
        $taxAmt = ($subtotal - $discountAmt) * $taxRate / 100;
        $summaryRowsHtml .= "<tr class=\"summary-row\"><td colspan=\"2\">Subtotal</td><td>{$currencyCode} \$" . number_format($subtotal, 2) . "</td></tr>";
        if ($discountPct > 0) {
            $summaryRowsHtml .= "<tr class=\"summary-row\"><td colspan=\"2\">Discount (" . htmlspecialchars(formatPct($discountPct)) . ")</td><td>-{$currencyCode} \$" . number_format($discountAmt, 2) . "</td></tr>";
        }
        if ($taxRate > 0) {
            $summaryRowsHtml .= "<tr class=\"summary-row\"><td colspan=\"2\">Tax (" . htmlspecialchars(formatPct($taxRate)) . ")</td><td>{$currencyCode} \$" . number_format($taxAmt, 2) . "</td></tr>";
        }
    }

    $footerHtml = "";
    if ($footerText) {
        $footerHtml = "<p>" . nl2br(htmlspecialchars($footerText)) . "</p>";
    } else {
        $footerHtml = "<ul><li><strong>Account Name:</strong> " . htmlspecialchars($accountName) . "</li><li><strong>Account Number:</strong> " . htmlspecialchars($accountNumber) . "</li></ul>";
    }

    $recipient = htmlspecialchars($recipient);
    $date = htmlspecialchars($date);
    $dueDate = htmlspecialchars($dueDate);
    $invoiceNumber = htmlspecialchars($invoiceNumber);
    $senderEmail = htmlspecialchars($senderEmail);
    $currencyCode = htmlspecialchars($currencyCode);

    $recipientDetailsHtml = '';
    if ($recipientContactName !== '') {
        $recipientDetailsHtml .= "<p><strong>Attn:</strong> " . htmlspecialchars($recipientContactName) . "</p>";
    }
    if ($recipientAddress !== '') {
        $recipientDetailsHtml .= "<p>" . nl2br(htmlspecialchars($recipientAddress)) . "</p>";
    }
    if ($recipientPhone !== '') {
        $recipientDetailsHtml .= "<p>" . htmlspecialchars($recipientPhone) . "</p>";
    }
    $vatHtml = $vatNumber !== '' ? "<p><strong>GST / VAT Number:</strong> " . htmlspecialchars($vatNumber) . "</p>" : '';
    $quoteExpiryHtml = ($documentType === 'Quote' && $quoteExpiresAt) ? "<p><strong>Valid Until:</strong> " . htmlspecialchars($quoteExpiresAt) . "</p>" : '';
    $clientReferenceHtml = $clientReference !== '' ? "<p><strong>Reference:</strong> " . htmlspecialchars($clientReference) . "</p>" : '';

    // $payUrl is null when no gateway is enabled, or no Public URL is
    // configured to build one from (see enxurePublicBaseUrl()) — omitted
    // rather than rendering a broken link.
    $payButtonHtml = $payUrl !== null
        ? "<p style=\"margin-top:16px;\"><a href=\"" . htmlspecialchars($payUrl) . "\" style=\"display:inline-block;background:{$brandColor};color:#fff;text-decoration:none;padding:10px 20px;border-radius:6px;font-weight:600;\">Pay Now</a></p>"
        : '';

    // Hidden only for a licensed install with the Settings > Branding toggle
    // on; shown otherwise.
    $poweredByHtml = $showPoweredBy
        ? "<p style=\"margin-top:24px;font-size:11px;color:#999;\">Powered by enXure — free, open source invoicing.</p>"
        : '';

    $style = $template === 'compact'
        ? "body {font-family: \"Segoe UI\", Tahoma, Geneva, Verdana, sans-serif; margin: 20px 40px; font-size: 13px; color: #333;} .header {width: 100%; border-collapse: collapse; margin: 0 0 20px; background: none; box-shadow: none; border-bottom: 1px solid {$brandColor};} .header td {padding: 0 0 6px; border: 0; vertical-align: middle;} .header tr:hover {background: none;} .header h2 {margin: 0; font-size: 22px; font-weight: 700; color: #2c3e50; text-align: left;} .header img {width: 100px; height: auto; display: block; margin-left: auto;} .invoice-meta p, .footer p {margin: 2px 0; font-size: 13px; color: #555;} h3 {color: {$brandColor}; margin-top: 20px; font-weight: 600; font-size: 14px;} table {width: 100%; border-collapse: collapse; margin-top: 8px;} th, td {border: 1px solid #ddd; padding: 5px 8px; text-align: left; font-size: 13px;} th {background: {$brandColor}; color: #fff; font-weight: 600; text-transform: uppercase; font-size: 11px;} .summary-row td {background: #fff;} .total-row td {font-weight: 700; font-size: 14px; border-top: 2px solid {$brandColor};} .footer {margin-top: 20px; font-size: 12px; color: #555;} .footer h3 {margin-bottom: 4px; color: #2c3e50; font-size: 13px;} .footer ul {list-style: disc; margin-left: 16px; color: #555;}"
        : "body {font-family: \"Segoe UI\", Tahoma, Geneva, Verdana, sans-serif; margin: 40px 80px; font-size: 16px; color: #333; background: #f9f9f9;} .header {width: 100%; border-collapse: collapse; margin: 0 0 40px; background: none; box-shadow: none; border-bottom: 2px solid {$brandColor};} .header td {padding: 0 0 10px; border: 0; vertical-align: bottom;} .header tr:hover {background: none;} .header h2 {margin: 0; padding-top: 35px; font-size: 36px; font-weight: 700; color: #2c3e50; text-align: left;} .header img {width: 160px; height: auto; display: block; margin-left: auto;} .invoice-meta p, .footer p {margin: 5px 0; font-size: 16px; color: #555;} h3 {color: {$brandColor}; margin-top: 40px; font-weight: 600; letter-spacing: 0.03em;} table {width: 100%; border-collapse: collapse; margin-top: 15px; background: #fff; box-shadow: 0 0 10px #ddd;} th, td {border: 1px solid #ddd; padding: 12px 15px; text-align: left;} th {background: {$brandColor}; color: #fff; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em;} tr:nth-child(even) {background: #f4f9ff;} tr:hover {background: #dceffb;} .summary-row td {background: #fff;} .total-row td {font-weight: 700; font-size: 18px; border-top: 2px solid {$brandColor};} .footer {margin-top: 40px; font-size: 14px; color: #555;} .footer h3 {margin-bottom: 8px; color: #2c3e50;} .footer ul {list-style: disc; margin-left: 20px; color: #555;}";

    $documentType = htmlspecialchars($documentType);

    return <<<HTML
{$watermarkComment}<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><title>{$documentType}</title>
<style>{$style}</style></head>
<body><table class="header"><tr><td><h2>{$documentType}</h2></td><td style="width: 1%; white-space: nowrap;"><img src="cid:logo_cid" alt="Logo" /></td></tr></table><div class="invoice-meta"><p><strong>Invoice To:</strong> {$recipient}</p>{$recipientDetailsHtml}<p><strong>Invoice Date:</strong> {$date}</p><p><strong>Invoice Due:</strong> {$dueDate}</p><p><strong>Invoice Number:</strong> {$invoiceNumber}</p>{$clientReferenceHtml}<p><strong>Amount Due:</strong> {$currencyCode} \${$amount}</p>{$quoteExpiryHtml}{$payButtonHtml}</div><h3>Invoice Details</h3><table><thead><tr><th>Code</th><th>Description</th><th>Amount</th></tr></thead><tbody>{$linesHtml}{$summaryRowsHtml}<tr class="total-row"><td colspan="2">Total</td><td>{$currencyCode} \${$amount}</td></tr></tbody></table><div class="footer"><h3>Payment Instructions</h3>{$footerHtml}<h3>For Any Inquiries</h3><p>Email: {$senderEmail}</p>{$vatHtml}{$poweredByHtml}</div>{$watermarkSpan}</body></html>
HTML;
}

function enxureSampleInvoiceHtml(string $template, string $customHtml, array $settings, bool $licenseValid): string
{
    $lineItems = [
        ['code' => 'WEB01', 'desc' => 'Website design & development', 'amount' => '950.00'],
        ['code' => 'HOST01', 'desc' => 'Hosting — 1 year', 'amount' => '150.00'],
    ];
    $totals = computeInvoiceTotals($lineItems, 10.0, 8.0);
    return generateInvoiceHTML(
        'Jane Smith - Acme Web Co',
        date('Y-m-d'),
        date('Y-m-d', strtotime('+21 days')),
        'INV-SAMPLE-001',
        number_format($totals['total'], 2),
        $settings['default_account_name'] ?? 'Sample Business Account',
        $settings['default_account_number'] ?? '00-0000-0000000-00',
        getenv('SMTP_FROM_EMAIL') ?: 'billing@example.com',
        $lineItems,
        $settings['brand_color'] ?? '#4a90e2',
        $settings['footer_text'] ?? '',
        $settings['currency'] ?? 'USD',
        '',
        $totals['discount_pct'],
        $totals['tax_rate'],
        $template,
        null,
        !($licenseValid && ($settings['hide_powered_by'] ?? '0') === '1'),
        vatNumber: $settings['vat_number'] ?? '',
        recipientPhone: '+1 555 123 4567',
        recipientAddress: "123 Sample Street\nSpringfield, ST 00000",
        customTemplate: $template === 'custom' ? $customHtml : null,
        businessName: $settings['business_name'] ?? ''
    );
}

function enxureTemplateGetVar(array $vars, string $path)
{
    $cur = $vars;
    foreach (explode('.', trim($path)) as $part) {
        if (is_array($cur) && array_key_exists($part, $cur)) {
            $cur = $cur[$part];
        } else {
            return null;
        }
    }
    return $cur;
}

function enxureTemplateTruthy($val): bool
{
    if (is_array($val))
        return count($val) > 0;
    if (is_string($val))
        return $val !== '';
    if ($val === null)
        return false;
    return (bool) $val;
}

function enxureTokenizeTemplate(string $tpl): array
{
    $tokens = [];
    $pos = 0;
    if (preg_match_all('/\{\{\s*(.*?)\s*\}\}|\{%\s*(.*?)\s*%\}/s', $tpl, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $i => $m) {
            $offset = $m[1];
            if ($offset > $pos) {
                $tokens[] = ['type' => 'text', 'value' => substr($tpl, $pos, $offset - $pos)];
            }
            if ($matches[1][$i][0] !== '') {
                $tokens[] = ['type' => 'var', 'value' => $matches[1][$i][0]];
            } else {
                $tokens[] = ['type' => 'tag', 'value' => $matches[2][$i][0]];
            }
            $pos = $offset + strlen($m[0]);
        }
    }
    if ($pos < strlen($tpl)) {
        $tokens[] = ['type' => 'text', 'value' => substr($tpl, $pos)];
    }
    return $tokens;
}

function enxureParseTemplateBlock(array $tokens, int $i, array $stopTags): array
{
    $nodes = [];
    $n = count($tokens);
    while ($i < $n) {
        $tok = $tokens[$i];
        if ($tok['type'] === 'text') {
            $nodes[] = ['type' => 'text', 'value' => $tok['value']];
            $i++;
            continue;
        }
        if ($tok['type'] === 'var') {
            $nodes[] = ['type' => 'var', 'expr' => $tok['value']];
            $i++;
            continue;
        }
        $tag = trim($tok['value']);
        if (in_array($tag, $stopTags, true)) {
            return [$nodes, $i];
        }
        if (preg_match('/^if\s+(.+)$/s', $tag, $m)) {
            [$ifBody, $i] = enxureParseTemplateBlock($tokens, $i + 1, ['else', 'endif']);
            $elseBody = [];
            if ($i < $n && trim($tokens[$i]['value']) === 'else') {
                [$elseBody, $i] = enxureParseTemplateBlock($tokens, $i + 1, ['endif']);
            }
            $i++;
            $nodes[] = ['type' => 'if', 'cond' => trim($m[1]), 'if' => $ifBody, 'else' => $elseBody];
            continue;
        }
        if (preg_match('/^for\s+(\w+)\s+in\s+(.+)$/s', $tag, $m)) {
            [$body, $i] = enxureParseTemplateBlock($tokens, $i + 1, ['endfor']);
            $i++;
            $nodes[] = ['type' => 'for', 'item' => $m[1], 'list' => trim($m[2]), 'body' => $body];
            continue;
        }
        $i++;
    }
    return [$nodes, $i];
}

function enxureRenderTemplateAst(array $nodes, array $vars): string
{
    $out = '';
    foreach ($nodes as $node) {
        if ($node['type'] === 'text') {
            $out .= $node['value'];
        } elseif ($node['type'] === 'var') {
            $expr = $node['expr'];
            $raw = false;
            if (preg_match('/^(.*?)\|\s*raw$/', $expr, $m)) {
                $expr = trim($m[1]);
                $raw = true;
            }
            $val = enxureTemplateGetVar($vars, $expr);
            $str = is_array($val) ? '' : (string) $val;
            $out .= $raw ? $str : htmlspecialchars($str);
        } elseif ($node['type'] === 'if') {
            $cond = $node['cond'];
            $negate = false;
            if (preg_match('/^not\s+(.+)$/', $cond, $m)) {
                $negate = true;
                $cond = trim($m[1]);
            }
            $truthy = enxureTemplateTruthy(enxureTemplateGetVar($vars, $cond));
            if ($negate) {
                $truthy = !$truthy;
            }
            $out .= enxureRenderTemplateAst($truthy ? $node['if'] : $node['else'], $vars);
        } elseif ($node['type'] === 'for') {
            $list = enxureTemplateGetVar($vars, $node['list']);
            if (is_array($list)) {
                foreach ($list as $item) {
                    $loopVars = $vars;
                    $loopVars[$node['item']] = $item;
                    $out .= enxureRenderTemplateAst($node['body'], $loopVars);
                }
            }
        }
    }
    return $out;
}

function enxureRenderTemplate(string $tpl, array $vars): string
{
    $tokens = enxureTokenizeTemplate($tpl);
    $parsed = enxureParseTemplateBlock($tokens, 0, []);
    return enxureRenderTemplateAst($parsed[0], $vars);
}

function defaultCustomInvoiceTemplate(): string
{
    return <<<'TPL'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>{{ document_type }}</title>
<style>
body { font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; margin: 40px 80px; font-size: 16px; color: #333; }
.header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 40px; border-bottom: 2px solid {{ brand_color }}; padding-bottom: 10px; }
.header h2 { margin: 0; font-size: 36px; font-weight: 700; color: #2c3e50; }
.header img { height: 100px; object-fit: contain; }
h3 { color: {{ brand_color }}; margin-top: 40px; }
table { width: 100%; border-collapse: collapse; margin-top: 15px; }
th, td { border: 1px solid #ddd; padding: 12px 15px; text-align: left; }
th { background: {{ brand_color }}; color: #fff; }
.total-row td { font-weight: 700; font-size: 18px; border-top: 2px solid {{ brand_color }}; }
</style>
</head>
<body>
<div class="header"><h2>{{ document_type }}</h2>{{ logo_tag|raw }}</div>
<p><strong>{{ business_name }}</strong>{% if vat_number %}<br>GST / VAT: {{ vat_number }}{% endif %}</p>
<p><strong>Invoice To:</strong> {{ recipient }}{% if recipient_address %}<br>{{ recipient_address }}{% endif %}{% if recipient_phone %}<br>{{ recipient_phone }}{% endif %}</p>
<p><strong>Invoice Date:</strong> {{ date }} &nbsp; <strong>Due:</strong> {{ due_date }} &nbsp; <strong>Invoice #:</strong> {{ invoice_number }}</p>
{% if quote_expires_at %}<p><strong>Valid Until:</strong> {{ quote_expires_at }}</p>{% endif %}
{% if has_pay_url %}<p><a href="{{ pay_url }}" style="display:inline-block;background:{{ brand_color }};color:#fff;text-decoration:none;padding:10px 20px;border-radius:6px;">Pay Now</a></p>{% endif %}
<h3>Invoice Details</h3>
<table>
<thead><tr><th>Code</th><th>Description</th><th>Amount</th></tr></thead>
<tbody>
{% for item in line_items %}<tr><td>{{ item.code }}</td><td>{{ item.desc }}</td><td>{{ currency_code }} {{ item.amount }}</td></tr>{% endfor %}
{% if has_discount %}<tr><td colspan="2">Discount ({{ discount_pct }})</td><td>-{{ currency_code }} {{ discount }}</td></tr>{% endif %}
{% if has_tax %}<tr><td colspan="2">Tax ({{ tax_rate }})</td><td>{{ currency_code }} {{ tax }}</td></tr>{% endif %}
<tr class="total-row"><td colspan="2">Total</td><td>{{ currency_code }} {{ amount }}</td></tr>
</tbody>
</table>
<h3>Payment Instructions</h3>
<p>{{ footer_text }}</p>
<h3>For Any Inquiries</h3>
<p>Email: {{ sender_email }}</p>
{% if show_powered_by %}<p style="margin-top:24px;font-size:11px;color:#999;">Powered by enXure — free, open source invoicing.</p>{% endif %}
</body>
</html>
TPL;
}

// Renders invoice/quote HTML (from generateInvoiceHTML()) to a PDF byte
// string via dompdf (src/lib/dompdf), used for both the "Download PDF"
// button and email attachments. Embeds the logo as a base64 data: URI rather
// than a filesystem path, avoiding dompdf's local-file resolution (URL
// parsing, protocol allowlist, chroot validation).
function generateInvoicePdf(string $htmlContent): string
{
    require_once PDF_AUTOLOAD;

    // A freshly-generated invoice carries the cid: placeholder (for email
    // inlining); one reconstructed from the on-disk static file (Sync >
    // Import Missing) already has it swapped for the public INVOICES_URL
    // path. Handle both forms.
    $logoSrcCandidates = ['src="cid:logo_cid"', 'src="' . INVOICES_URL . LOGO_FILENAME . '"'];

    $logoPath = INVOICES_DIR . LOGO_FILENAME;
    $logoInfo = is_readable($logoPath) ? @getimagesize($logoPath) : false;
    if ($logoInfo !== false) {
        $logoData = 'data:' . $logoInfo['mime'] . ';base64,' . base64_encode(file_get_contents($logoPath));
        $html = str_replace($logoSrcCandidates, 'src="' . $logoData . '"', $htmlContent);
    } else {
        // No logo uploaded, or it's unreadable/corrupt — drop the <img> tag
        // rather than leave a dead reference that would render as literal alt text.
        $html = $htmlContent;
        foreach ($logoSrcCandidates as $src) {
            $html = preg_replace('/<img ' . preg_quote($src, '/') . '[^>]*>/', '', $html);
        }
    }

    $options = new Dompdf\Options();
    $options->setIsRemoteEnabled(false);
    $options->setIsPhpEnabled(false);

    $dompdf = new Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('a4', 'portrait');
    $dompdf->render();
    return $dompdf->output();
}

// Accepts a Y-m-d string from a form's optional due-date override; returns it
// only if it's actually a valid calendar date in that exact format, otherwise
// null so callers fall back to the client's default payment-terms calculation.
function validDateOverride(?string $str): ?string
{
    if (empty($str))
        return null;
    $d = DateTime::createFromFormat('Y-m-d', $str);
    return ($d && $d->format('Y-m-d') === $str) ? $str : null;
}

// Pushes a Y-m-d date forward to the following Monday if it lands on a
// Saturday or Sunday. Only meant for auto-computed due dates (invoice_date +
// payment_terms_days) — an explicit due-date override from a form or CSV
// import is left exactly as entered.
function enxureRollToBusinessDay(string $date): string
{
    $ts = strtotime($date);
    $dow = (int) date('N', $ts); // 1=Monday .. 7=Sunday
    if ($dow === 6)
        $ts = strtotime('+2 days', $ts);
    elseif ($dow === 7)
        $ts = strtotime('+1 day', $ts);
    return date('Y-m-d', $ts);
}

// True if today is the $nth occurrence of ISO weekday $isoWeekday (1=Monday..7=Sunday)
// in the current month — $nth is 1-4, or -1 for "last". Backs the "Nth weekday of
// month" recurring billing schedule (e.g. "first Monday"), which plain cron syntax
// can't express on its own (busybox crond has no '#'/'L' nth-weekday extension).
function enxureIsNthWeekdayOfMonth(int $nth, int $isoWeekday, ?string $today = null): bool
{
    $ts = $today ? strtotime($today) : time();
    if ((int) date('N', $ts) !== $isoWeekday)
        return false;
    $day = (int) date('j', $ts);
    if ($nth === -1)
        return $day > ((int) date('t', $ts)) - 7;
    return $day > ($nth - 1) * 7 && $day <= $nth * 7;
}

function enxureRecurringExpenseDueDate(string $frequency, ?string $startDate, string $today): ?string
{
    $todayTs = strtotime($today);
    if ($startDate === null || $startDate === '') {
        return $today;
    }
    $startTs = strtotime($startDate);
    $year = (int) date('Y', $todayTs);
    $month = (int) date('n', $todayTs);
    $startDay = (int) date('j', $startTs);
    $startMonth = (int) date('n', $startTs);
    if ($frequency === 'weekly') {
        $back = ((int) date('N', $todayTs) - (int) date('N', $startTs) + 7) % 7;
        $dueTs = strtotime("-{$back} days", $todayTs);
    } else {
        if ($frequency === 'quarterly') {
            $month = (int) (floor(($month - 1) / 3) * 3 + 1 + (($startMonth - 1) % 3));
        } elseif ($frequency === 'annually') {
            $month = $startMonth;
        }
        $lastDay = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
        $dueTs = mktime(0, 0, 0, $month, min($startDay, $lastDay), $year);
    }
    if ($dueTs > $todayTs || $dueTs < $startTs) {
        return null;
    }
    return date('Y-m-d', $dueTs);
}

function enxureLogDueRecurringExpenses(mysqli $mysqli, array $settings, bool $bypassGuard): array
{
    $logged = 0;
    $skipped = 0;
    $errors = 0;
    $today = date('Y-m-d');
    $alreadySql = [
        'weekly' => "SELECT COUNT(*) AS c FROM enxure_expenses WHERE recurring_expense_id = ? AND YEARWEEK(expense_date, 3) = YEARWEEK(?, 3)",
        'monthly' => "SELECT COUNT(*) AS c FROM enxure_expenses WHERE recurring_expense_id = ? AND DATE_FORMAT(expense_date, '%Y-%m') = DATE_FORMAT(?, '%Y-%m')",
        'quarterly' => "SELECT COUNT(*) AS c FROM enxure_expenses WHERE recurring_expense_id = ? AND YEAR(expense_date) = YEAR(?) AND QUARTER(expense_date) = QUARTER(?)",
        'annually' => "SELECT COUNT(*) AS c FROM enxure_expenses WHERE recurring_expense_id = ? AND YEAR(expense_date) = YEAR(?)",
    ];
    $insertStmt = $mysqli->prepare("INSERT INTO enxure_expenses (expense_date, vendor, category, amount, description, recurring_expense_id, billable_client_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $taxYear = getTaxYear((int) ($settings['tax_year_start_month'] ?? 1));
    $templates = $mysqli->prepare("SELECT * FROM enxure_recurring_expenses WHERE is_active = 1 AND tax_year = ?");
    $templates->bind_param("i", $taxYear);
    $templates->execute();
    $rows = $templates->get_result();
    while ($re = $rows->fetch_assoc()) {
        $frequency = $re['frequency'] ?? 'monthly';
        $dueDate = enxureRecurringExpenseDueDate($frequency, $re['start_date'] ?? null, $today);
        if ($dueDate === null) {
            continue;
        }
        if (!$bypassGuard) {
            $alreadyStmt = $mysqli->prepare($alreadySql[$frequency] ?? $alreadySql['monthly']);
            $id = (int) $re['id'];
            if ($frequency === 'quarterly') {
                $alreadyStmt->bind_param("iss", $id, $dueDate, $dueDate);
            } else {
                $alreadyStmt->bind_param("is", $id, $dueDate);
            }
            $alreadyStmt->execute();
            $already = (int) $alreadyStmt->get_result()->fetch_assoc()['c'];
            $alreadyStmt->close();
            if ($already > 0) {
                $skipped++;
                continue;
            }
        }
        $amount = (float) $re['amount'];
        $billableClientId = $re['billable_client_id'] !== null ? (int) $re['billable_client_id'] : null;
        $recurId = (int) $re['id'];
        $insertStmt->bind_param("sssdsii", $dueDate, $re['vendor'], $re['category'], $amount, $re['description'], $recurId, $billableClientId);
        if ($insertStmt->execute()) {
            $logged++;
            enxureLogAction($mysqli, null, '', 'expense_added', "{$re['vendor']} — " . number_format($amount, 2) . " (auto-logged from recurring template)");
        } else {
            $errors++;
        }
    }
    return ['logged' => $logged, 'skipped' => $skipped, 'errors' => $errors];
}

// Substitutes plain {token} placeholders in editable email templates (Settings >
// Email Templates) — deliberately not full templating (no conditionals/loops),
// just a straight key/value swap so client-facing text stays simple to edit.
function renderEmailTemplate(string $template, array $vars): string
{
    $replacements = [];
    foreach ($vars as $key => $value) {
        $replacements['{' . $key . '}'] = (string) $value;
    }
    return strtr($template, $replacements);
}

// Posts a message to a Telegram chat via the Bot API using a stream-context
// POST (avoids a cURL dependency). Returns success/error rather than
// throwing, so a bad/missing bot token never blocks the triggering action.
function sendTelegramNotification(string $botToken, string $chatId, string $message): array
{
    if ($botToken === '' || $chatId === '') {
        return ['success' => false, 'error' => 'Telegram bot token/chat ID not configured'];
    }
    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode(['chat_id' => $chatId, 'text' => $message]),
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);
    $result = @file_get_contents($url, false, $context);
    if ($result === false) {
        return ['success' => false, 'error' => 'Could not reach the Telegram API'];
    }
    $decoded = json_decode($result, true);
    if (!is_array($decoded) || empty($decoded['ok'])) {
        return ['success' => false, 'error' => $decoded['description'] ?? 'Telegram API rejected the message'];
    }
    return ['success' => true, 'error' => ''];
}

// Posts a message to a Slack channel via an Incoming Webhook
// (https://api.slack.com/messaging/webhooks). Same stream-context POST
// approach and error handling as sendTelegramNotification().
function sendSlackNotification(string $webhookUrl, string $message): array
{
    if ($webhookUrl === '') {
        return ['success' => false, 'error' => 'Slack webhook URL not configured'];
    }
    if (!preg_match('#^https://hooks\.slack\.com/services/#', $webhookUrl)) {
        return ['success' => false, 'error' => 'That doesn\'t look like a Slack webhook URL (should start with https://hooks.slack.com/services/)'];
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode(['text' => $message]),
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);
    $result = @file_get_contents($webhookUrl, false, $context);
    if ($result === false) {
        return ['success' => false, 'error' => 'Could not reach Slack'];
    }
    if (trim($result) !== 'ok') {
        return ['success' => false, 'error' => trim($result) ?: 'Slack rejected the message'];
    }
    return ['success' => true, 'error' => ''];
}

// Posts to any plain webhook URL — ntfy, Discord, a homelab shell script,
// anything that isn't Slack or Telegram specifically. $format picks the body
// shape: 'plain' (raw text, what ntfy expects), 'discord' ({"content": ...}),
// or the default 'json_text' ({"text": ...}, the same shape Slack/Mattermost
// use). Unlike Slack/Telegram there's no single expected response body across
// receivers, so success is just "reachable and not an HTTP error status".
function sendWebhookNotification(string $webhookUrl, string $message, string $format = 'json_text'): array
{
    if ($webhookUrl === '') {
        return ['success' => false, 'error' => 'Webhook URL not configured'];
    }
    if (!preg_match('#^https?://#i', $webhookUrl)) {
        return ['success' => false, 'error' => 'Webhook URL must start with http:// or https://'];
    }
    if ($format === 'plain') {
        $contentType = 'text/plain';
        $body = $message;
    } elseif ($format === 'discord') {
        $contentType = 'application/json';
        $body = json_encode(['content' => $message]);
    } else {
        $contentType = 'application/json';
        $body = json_encode(['text' => $message]);
    }
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: {$contentType}\r\n",
            'content' => $body,
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);
    $result = @file_get_contents($webhookUrl, false, $context);
    if ($result === false) {
        return ['success' => false, 'error' => 'Could not reach the webhook URL'];
    }
    $statusLine = $http_response_header[0] ?? '';
    if (preg_match('#HTTP/\S+\s+(\d{3})#', $statusLine, $m) && ((int) $m[1]) >= 300) {
        return ['success' => false, 'error' => "Webhook returned HTTP {$m[1]}"];
    }
    return ['success' => true, 'error' => ''];
}

// ── Payment gateways (Stripe / PayPal) ───────────────────────────────────────
// Raw REST calls via stream contexts rather than the official SDKs (which
// need Composer) or cURL (an extension this app otherwise avoids).

// Generic HTTPS JSON/form request. Returns the decoded body regardless of
// status code (ignore_errors) so callers can read e.g. Stripe/PayPal's own
// {"error": {...}} payload on a 4xx instead of just seeing a bare failure.
function httpApiRequest(string $url, string $method, array $headers, ?string $body): array
{
    $headerStr = '';
    foreach ($headers as $k => $v) {
        $headerStr .= "{$k}: {$v}\r\n";
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => $headerStr,
            'content' => $body ?? '',
            'timeout' => 20,
            'ignore_errors' => true,
        ],
    ]);
    $result = @file_get_contents($url, false, $context);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#^HTTP/\S+\s+(\d+)#', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }
    if ($result === false) {
        return ['success' => false, 'status' => 0, 'body' => null, 'raw' => ''];
    }
    return ['success' => $status >= 200 && $status < 300, 'status' => $status, 'body' => json_decode($result, true), 'raw' => $result];
}

// Stripe wants amounts in the currency's smallest unit (cents for USD) except
// for a documented list of zero-decimal currencies, where the amount is used
// as-is. https://docs.stripe.com/currencies#zero-decimal
function stripeAmountToMinorUnits(float $amount, string $currencyCode): int
{
    $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    if (in_array(strtoupper($currencyCode), $zeroDecimal, true)) {
        return (int) round($amount);
    }
    return (int) round($amount * 100);
}

// Creates a Stripe Checkout Session and returns its hosted payment page URL.
// https://docs.stripe.com/api/checkout/sessions/create — the bracketed keys
// below are Stripe's documented form-encoding for nested/array params.
function stripeCreateCheckoutSession(string $secretKey, string $invoiceNumber, float $amount, string $currencyCode, string $description, string $successUrl, string $cancelUrl): array
{
    $params = [
        'mode' => 'payment',
        'success_url' => $successUrl,
        'cancel_url' => $cancelUrl,
        'client_reference_id' => $invoiceNumber,
        'line_items[0][quantity]' => '1',
        'line_items[0][price_data][currency]' => strtolower($currencyCode),
        'line_items[0][price_data][unit_amount]' => (string) stripeAmountToMinorUnits($amount, $currencyCode),
        'line_items[0][price_data][product_data][name]' => $description,
        'metadata[invoice_number]' => $invoiceNumber,
        // Stripe copies PaymentIntent metadata onto the resulting Charge, which
        // is what a later charge.refunded webhook carries — lets
        // recordInvoiceRefund() find the right invoice on refund.
        'payment_intent_data[metadata][invoice_number]' => $invoiceNumber,
    ];
    $res = httpApiRequest('https://api.stripe.com/v1/checkout/sessions', 'POST', [
        'Authorization' => 'Bearer ' . $secretKey,
        'Content-Type' => 'application/x-www-form-urlencoded',
    ], http_build_query($params));
    if (!$res['success']) {
        return ['success' => false, 'error' => $res['body']['error']['message'] ?? 'Stripe API error (could not reach Stripe or bad response)'];
    }
    return ['success' => true, 'session_id' => $res['body']['id'], 'url' => $res['body']['url']];
}

// Used on the success return-URL for an immediate "Paid!" confirmation; the
// webhook remains the authoritative path for crediting the invoice (see
// recordInvoicePayment()'s idempotency key, which lets both race safely).
function stripeRetrieveCheckoutSession(string $secretKey, string $sessionId): array
{
    $res = httpApiRequest('https://api.stripe.com/v1/checkout/sessions/' . rawurlencode($sessionId), 'GET', [
        'Authorization' => 'Bearer ' . $secretKey,
    ], null);
    if (!$res['success']) {
        return ['success' => false, 'error' => $res['body']['error']['message'] ?? 'Stripe API error'];
    }
    return ['success' => true, 'session' => $res['body']];
}

// Verifies a Stripe webhook's Stripe-Signature header per Stripe's documented
// algorithm (HMAC-SHA256 over "{timestamp}.{raw body}", constant-time compare,
// reject stale timestamps to block replay). https://docs.stripe.com/webhooks/signatures
// — implemented locally rather than via stripe-php since that SDK needs
// Composer, which this app doesn't use anywhere else.
function stripeVerifyWebhookSignature(string $payload, string $sigHeader, string $webhookSecret, int $toleranceSeconds = 300): bool
{
    $parts = [];
    foreach (explode(',', $sigHeader) as $pair) {
        $kv = explode('=', $pair, 2);
        if (count($kv) === 2) {
            $parts[$kv[0]][] = $kv[1];
        }
    }
    $timestamp = isset($parts['t'][0]) ? (int) $parts['t'][0] : 0;
    $signatures = $parts['v1'] ?? [];
    if ($timestamp === 0 || empty($signatures) || abs(time() - $timestamp) > $toleranceSeconds) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $webhookSecret);
    foreach ($signatures as $sig) {
        if (hash_equals($expected, $sig)) {
            return true;
        }
    }
    return false;
}

function paypalApiBase(string $environment): string
{
    return $environment === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
}

// OAuth2 client_credentials grant — not cached; tokens are short-lived
// (~9hrs) and these calls are infrequent enough to just re-fetch each time.
// https://developer.paypal.com/api/rest/authentication/
function paypalGetAccessToken(string $clientId, string $clientSecret, string $environment): array
{
    $res = httpApiRequest(paypalApiBase($environment) . '/v1/oauth2/token', 'POST', [
        'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
        'Content-Type' => 'application/x-www-form-urlencoded',
    ], 'grant_type=client_credentials');
    if (!$res['success']) {
        return ['success' => false, 'error' => $res['body']['error_description'] ?? 'PayPal authentication failed — check the Client ID/Secret'];
    }
    return ['success' => true, 'access_token' => $res['body']['access_token']];
}

// Creates an Order (intent=CAPTURE) and returns the "approve" link to redirect
// the payer to. https://developer.paypal.com/docs/api/orders/v2/#orders_create
function paypalCreateOrder(string $accessToken, string $environment, string $invoiceNumber, float $amount, string $currencyCode, string $description, string $returnUrl, string $cancelUrl): array
{
    $body = json_encode([
        'intent' => 'CAPTURE',
        'purchase_units' => [[
            'reference_id' => $invoiceNumber,
            'custom_id' => $invoiceNumber,
            'description' => substr($description, 0, 127),
            'amount' => ['currency_code' => strtoupper($currencyCode), 'value' => number_format($amount, 2, '.', '')],
        ]],
        'application_context' => [
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
            'user_action' => 'PAY_NOW',
        ],
    ]);
    $res = httpApiRequest(paypalApiBase($environment) . '/v2/checkout/orders', 'POST', [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
    ], $body);
    if (!$res['success']) {
        return ['success' => false, 'error' => $res['body']['message'] ?? 'PayPal order creation failed'];
    }
    $approveUrl = null;
    foreach ($res['body']['links'] ?? [] as $link) {
        if (($link['rel'] ?? '') === 'approve') {
            $approveUrl = $link['href'];
            break;
        }
    }
    if (!$approveUrl) {
        return ['success' => false, 'error' => 'PayPal did not return an approval link'];
    }
    return ['success' => true, 'order_id' => $res['body']['id'], 'approve_url' => $approveUrl];
}

// Captures a previously-approved Order — PayPal does not auto-capture on
// approval. PayPal-Request-Id is PayPal's idempotency header, so a repeated
// return-URL hit (e.g. a page refresh) returns the original capture instead
// of charging twice.
// https://developer.paypal.com/docs/api/orders/v2/#orders_capture
function paypalCaptureOrder(string $accessToken, string $environment, string $orderId): array
{
    $res = httpApiRequest(paypalApiBase($environment) . '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', 'POST', [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
        'PayPal-Request-Id' => $orderId,
    ], '{}');
    $capture = $res['body']['purchase_units'][0]['payments']['captures'][0] ?? null;
    if (!$res['success'] || !$capture || ($capture['status'] ?? '') !== 'COMPLETED') {
        return ['success' => false, 'error' => $res['body']['message'] ?? 'PayPal capture did not complete'];
    }
    return [
        'success' => true,
        'capture_id' => $capture['id'],
        'amount' => (float) ($capture['amount']['value'] ?? 0),
        'currency' => $capture['amount']['currency_code'] ?? '',
        'custom_id' => $capture['custom_id'] ?? ($res['body']['purchase_units'][0]['custom_id'] ?? null),
    ];
}

// Unlike Stripe, PayPal doesn't support local HMAC verification of webhooks —
// you send the received headers + body + your webhook id back to PayPal and it
// tells you whether the signature is genuine.
// https://developer.paypal.com/api/rest/webhooks/rest/#link-verifywebhooksignature
function paypalVerifyWebhookSignature(string $accessToken, string $environment, array $headers, string $rawBody, string $webhookId): bool
{
    $body = json_encode([
        'auth_algo' => $headers['paypal-auth-algo'] ?? '',
        'cert_url' => $headers['paypal-cert-url'] ?? '',
        'transmission_id' => $headers['paypal-transmission-id'] ?? '',
        'transmission_sig' => $headers['paypal-transmission-sig'] ?? '',
        'transmission_time' => $headers['paypal-transmission-time'] ?? '',
        'webhook_id' => $webhookId,
        'webhook_event' => json_decode($rawBody, true),
    ]);
    $res = httpApiRequest(paypalApiBase($environment) . '/v1/notifications/verify-webhook-signature', 'POST', [
        'Authorization' => 'Bearer ' . $accessToken,
        'Content-Type' => 'application/json',
    ], $body);
    return $res['success'] && (($res['body']['verification_status'] ?? '') === 'SUCCESS');
}

// Best-effort vendor/amount extraction from raw Tesseract OCR text of a
// receipt photo — used to prefill (not auto-submit) the Add Expense form.
// Vendor: first line with enough letters in it to be a name rather than a
// barcode/date/price row. Amount: the number next to a line with "total" as
// its own word (\b...\b — a plain /total/i match would also fire on
// "SUBTOTAL", which sits above the real total on most receipts and would win
// by appearing first), or failing that the largest dollar-looking number on
// the receipt, since the grand total is almost always the biggest figure
// printed. 'confident' tells the caller (used when more than one file is
// attached — see ocr_expense_receipt) whether the amount came from an actual
// total label or just the largest-number guess.
function parseReceiptOcrText(string $text): array
{
    $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn($l) => $l !== ''));

    $vendor = '';
    foreach ($lines as $line) {
        if (strlen(preg_replace('/[^A-Za-z]/', '', $line)) >= 3) {
            $vendor = mb_substr(preg_replace('/^[^A-Za-z0-9]+/', '', $line), 0, 100);
            break;
        }
    }

    $amount = null;
    $confident = false;
    foreach ($lines as $line) {
        if (preg_match('/\btotal\b/i', $line) && preg_match('/(\d[\d,]*\.\d{2})/', $line, $m)) {
            $amount = enxureParseAmount($m[1]);
            $confident = true;
            break;
        }
    }
    if ($amount === null && preg_match_all('/(\d[\d,]*\.\d{2})/', $text, $m) && !empty($m[1])) {
        $amount = max(array_map('enxureParseAmount', $m[1]));
    }

    return ['vendor' => $vendor, 'amount' => $amount, 'confident' => $confident];
}

function enxureDirSize(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $size = 0;
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $size += $file->getSize();
    }
    return $size;
}

function enxureFormatBytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $value = $bytes / 1024;
    foreach ($units as $unit) {
        if ($value < 1024 || $unit === end($units)) {
            return number_format($value, 1) . ' ' . $unit;
        }
        $value /= 1024;
    }
    return number_format($value, 1) . ' TB';
}
