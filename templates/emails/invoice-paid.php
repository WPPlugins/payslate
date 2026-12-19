<?php
// phpcs:disable Generic.Files.LineLength.TooLong -- Legacy email markup stays behavior-identical during this style-only pass.
/**
 * Payment received email template.
 *
 * @var object $invoice
 * @var object $payment
 * @var string $company_name
 * @var string $invoice_url
 * @var string $invoice_total
 */
defined('ABSPATH') || exit;

$payslate_amount   = $payment->amount ?? '0.00';
$payslate_currency = $payment->currency ?? ($invoice->currency ?? 'USD');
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
    <!-- Checkmark -->
    <div style="text-align:center;margin-bottom:24px;">
        <div style="display:inline-block;width:48px;height:48px;background:#059669;border-radius:50%;line-height:48px;font-size:24px;color:#fff;">&#10003;</div>
    </div>

    <h2 style="text-align:center;font-size:20px;font-weight:700;color:#059669;margin:0 0 16px;">
        <?php esc_html_e('Payment Received', 'payslate'); ?>
    </h2>

    <table width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0;background:#f0fdf4;border-radius:8px;">
    <tr>
    <td style="padding:20px 24px;">
        <table width="100%" cellpadding="0" cellspacing="0">
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Invoice', 'payslate'); ?></td>
            <td style="font-size:15px;font-weight:600;text-align:right;padding:4px 0;"><?php echo esc_html($invoice->invoice_number); ?></td>
        </tr>
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Amount Paid', 'payslate'); ?></td>
            <td style="font-size:15px;font-weight:600;text-align:right;padding:4px 0;color:#059669;"><?php echo esc_html($payslate_currency . ' ' . number_format((float) $payslate_amount, 2)); ?></td>
        </tr>
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Invoice Total', 'payslate'); ?></td>
            <td style="font-size:15px;font-weight:600;text-align:right;padding:4px 0;"><?php echo esc_html(($invoice->currency ?? 'USD') . ' ' . number_format((float) $invoice_total, 2)); ?></td>
        </tr>
        <tr>
            <td style="font-size:13px;color:#6b7280;padding:4px 0;"><?php esc_html_e('Method', 'payslate'); ?></td>
            <td style="font-size:15px;text-align:right;padding:4px 0;"><?php echo esc_html(ucfirst($payment->method ?? 'stripe')); ?></td>
        </tr>
        </table>
    </td>
    </tr>
    </table>

    <table width="100%" cellpadding="0" cellspacing="0">
    <tr>
    <td align="center" style="padding:16px 0 8px;">
        <a href="<?php echo esc_url($invoice_url); ?>"
           style="display:inline-block;padding:12px 32px;background:#f3f4f6;color:#374151;font-size:14px;font-weight:600;text-decoration:none;border-radius:8px;">
            <?php esc_html_e('View Invoice', 'payslate'); ?>
        </a>
    </td>
    </tr>
    </table>

    <p style="text-align:center;font-size:15px;color:#374151;margin:24px 0 0;">
        <?php esc_html_e('Thank you for your payment!', 'payslate'); ?>
    </p>
</td>
</tr>

<!-- Footer -->
<tr>
<td style="padding:24px 40px;border-top:1px solid #f3f4f6;text-align:center;">
    <p style="margin:0;font-size:13px;color:#9ca3af;"><?php echo esc_html($company_name); ?></p>
</td>
</tr>

</table>
</td></tr>
</table>
</body>
</html>
