<?php
// phpcs:disable Generic.Files.LineLength.TooLong -- Legacy email markup stays behavior-identical during this style-only pass.
/**
 * Invoice sent email template.
 *
 * @var object $invoice
 * @var string $company_name
 * @var string $invoice_url
 * @var string $invoice_total
 */
defined('ABSPATH') || exit;
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title><?php echo esc_html($company_name); ?></title>
</head>
<body style="margin:0;padding:0;background:#f8f9fa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',system-ui,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f8f9fa;padding:40px 20px;">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,0.08);">

<!-- Header -->
<tr>
<td style="padding:32px 40px;border-bottom:1px solid #f3f4f6;">
    <h1 style="margin:0;font-size:22px;font-weight:700;color:#1a1a2e;"><?php echo esc_html($company_name); ?></h1>
</td>
</tr>

<!-- Body -->
<tr>
<td style="padding:32px 40px;">
    <p style="font-size:16px;color:#374151;margin:0 0 16px;">
        <?php esc_html_e('You have a new invoice.', 'payslate'); ?>
    </p>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0;background:#f9fafb;border-radius:8px;">
    <tr>
    <td style="padding:20px 24px;">
        <table width="100%" cellpadding="0" cellspacing="0">
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Invoice', 'payslate'); ?></td>
            <td style="font-size:15px;font-weight:600;text-align:right;padding:4px 0;"><?php echo esc_html($invoice->invoice_number); ?></td>
        </tr>
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Total', 'payslate'); ?></td>
            <td style="font-size:15px;font-weight:600;text-align:right;padding:4px 0;"><?php echo esc_html(($invoice->currency ?? 'USD') . ' ' . number_format((float) $invoice_total, 2)); ?></td>
        </tr>
        <?php if (!empty($invoice->due_date)) : ?>
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Due Date', 'payslate'); ?></td>
            <td style="font-size:15px;text-align:right;padding:4px 0;"><?php echo esc_html(wp_date(get_option('date_format'), strtotime($invoice->due_date))); ?></td>
        </tr>
        <?php endif; ?>
        </table>
    </td>
    </tr>
    </table>

    <!-- CTA Button -->
    <table width="100%" cellpadding="0" cellspacing="0">
    <tr>
    <td align="center" style="padding:16px 0 8px;">
        <a href="<?php echo esc_url($invoice_url); ?>"
           style="display:inline-block;padding:14px 40px;background:linear-gradient(135deg,#4f46e5,#6366f1);color:#fff;font-size:16px;font-weight:600;text-decoration:none;border-radius:8px;">
            <?php esc_html_e('View & Pay Invoice', 'payslate'); ?>
        </a>
    </td>
    </tr>
    </table>

    <p style="font-size:13px;color:#9ca3af;margin:24px 0 0;text-align:center;">
        <?php esc_html_e('You can also copy and paste this link:', 'payslate'); ?><br />
        <a href="<?php echo esc_url($invoice_url); ?>" style="color:#4f46e5;word-break:break-all;"><?php echo esc_html($invoice_url); ?></a>
    </p>
</td>
</tr>

<!-- Footer -->
<tr>
<td style="padding:24px 40px;border-top:1px solid #f3f4f6;text-align:center;">
    <p style="margin:0;font-size:13px;color:#9ca3af;">
        <?php echo esc_html($company_name); ?>
    </p>
</td>
</tr>

</table>
</td></tr>
</table>
</body>
</html>
