<?php
// phpcs:disable Generic.Files.LineLength.TooLong -- Legacy template markup stays behavior-identical during this style-only pass.
/**
 * Public invoice template.
 *
 * Variables available: $invoice (object row), $repo (InvoiceRepository).
 *
 * @var object                          $invoice
 * @var \PaySlate\Service\InvoiceRepository $repo
 */

defined('ABSPATH') || exit;

$payslate_inv        = \PaySlate\Model\Invoice::from_row($invoice);
$payslate_client     = (new \PaySlate\Service\ClientRepository())->find($payslate_inv->client_id);
$payslate_line_items = $payslate_inv->line_items();
$payslate_payments   = $payslate_inv->payments();
$payslate_subtotal   = $payslate_inv->subtotal();
$payslate_tax_total  = $payslate_inv->tax_total();
$payslate_total      = $payslate_inv->total();
$payslate_paid       = $payslate_inv->amount_paid();
$payslate_due        = $payslate_inv->amount_due();
$payslate_currency   = $payslate_inv->currency;
$payslate_status     = $payslate_inv->status;

$payslate_company_name    = get_option('payslate_company_name', get_bloginfo('name'));
$payslate_company_email   = get_option('payslate_company_email', get_bloginfo('admin_email'));
$payslate_company_address = get_option('payslate_company_address', '');
$payslate_company_phone   = get_option('payslate_company_phone', '');
$payslate_company_tax_id  = get_option('payslate_company_tax_id', '');
$payslate_company_zelle   = get_option('payslate_company_zelle', '');
$payslate_company_tagline = get_option('payslate_company_tagline', '');
$payslate_company_logo_id = (int) get_option('payslate_company_logo', 0);
if (!$payslate_company_logo_id) {
    $payslate_company_logo_id = (int) get_option('site_icon', 0);
}
$payslate_company_logo = $payslate_company_logo_id ? wp_get_attachment_url($payslate_company_logo_id) : '';

$payslate_paid_percent = (float) $payslate_total > 0
    ? min(100, (int) round(((float) $payslate_paid / (float) $payslate_total) * 100))
    : 0;

$payslate_has_deposit = !empty($payslate_inv->deposit_type) && !empty($payslate_inv->deposit_amount) && (float) $payslate_inv->deposit_amount > 0 && (float) $payslate_paid <= 0;
$payslate_deposit_remaining = $payslate_inv->deposit_remaining();

$payslate_statuses_labels = [
    'draft'     => __('Draft', 'payslate'),
    'sent'      => __('Sent', 'payslate'),
    'viewed'    => __('Viewed', 'payslate'),
    'partial'   => __('Partial Payment', 'payslate'),
    'paid'      => __('Paid', 'payslate'),
    'overdue'   => __('Overdue', 'payslate'),
    'cancelled' => __('Cancelled', 'payslate'),
];

$payslate_zero_total = (float) $payslate_total <= 0;
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex, nofollow" />
    <title><?php
        /* translators: 1: invoice number, 2: company name */
        echo esc_html(sprintf(__('Invoice %1$s — %2$s', 'payslate'), $payslate_inv->invoice_number, $payslate_company_name));
    ?></title>
    <?php wp_print_styles(array('payslate-public-invoice')); ?>
</head>
<?php
$payslate_payment_context = isset($payslate_payment_context) && is_array($payslate_payment_context)
    ? $payslate_payment_context
    : [];
$payslate_payment_gateway = isset($payslate_payment_context['gateway'])
    && is_string($payslate_payment_context['gateway'])
        ? $payslate_payment_context['gateway']
        : 'stripe';
/**
 * Recurring mandate for this invoice, when an extension owns one.
 *
 * Stripe and PayPal both require the payer's explicit permission and the
 * anticipated frequency before an instrument may be charged off-session, so the
 * exact sentence shown here is the sentence that gets recorded.
 *
 * @var array{text:string}|null $payslate_mandate
 */
// The raw invoice row is passed, not the presentation model, because the row
// carries the agreement linkage columns an extension needs.
$payslate_mandate = apply_filters('payslate_invoice_mandate', null, $invoice);
$payslate_mandate_text = is_array($payslate_mandate) && isset($payslate_mandate['text']) && is_string($payslate_mandate['text'])
    ? $payslate_mandate['text']
    : '';

$payslate_boot = [
    'gateway'      => $payslate_payment_gateway,
    'mandate'      => $payslate_mandate_text,
    'provider'     => $payslate_payment_context['provider_status'] ?? 'unavailable',
    'capabilities' => $payslate_payment_context['capabilities'] ?? null,
    'status'       => $payslate_status,
    'currency'     => $payslate_currency,
    'amount'       => $payslate_has_deposit ? $payslate_deposit_remaining : $payslate_due,
];
?>
<body data-token="<?php echo esc_attr($payslate_inv->public_token); ?>" data-invoice-status="<?php echo esc_attr($payslate_status); ?>" data-gateway="<?php echo esc_attr($payslate_payment_gateway); ?>">
<script type="application/json" id="payslate-invoice-boot"><?php
echo wp_json_encode($payslate_boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?></script>
<script>
(function () {
    'use strict';
    var adapters = Object.create(null);
    window.PaySlatePayments = Object.freeze({
        register: function (id, adapter) {
            if (!/^[a-z][a-z0-9-]{1,63}$/.test(id) || adapters[id] || !adapter ||
                typeof adapter.mount !== 'function' || typeof adapter.submit !== 'function') {
                throw new Error('Invalid PaySlate payment adapter.');
            }
            adapters[id] = Object.freeze(adapter);
        },
        resolve: function (id) {
            return adapters[id] || null;
        },
        freeze: function () {
            Object.freeze(adapters);
        }
    });
}());
</script>

<div class="ps-invoice-page">
    <div class="ps-invoice-card">

        <!-- Header -->
        <header class="ps-header">
            <div class="ps-company">
                <?php if ($payslate_company_logo) : ?>
                    <img src="<?php echo esc_url($payslate_company_logo); ?>" alt="<?php echo esc_attr($payslate_company_name); ?>" class="ps-logo" />
                <?php endif; ?>
                <div class="ps-company-info">
                    <h2 class="ps-company-name"><?php echo esc_html($payslate_company_name); ?></h2>
                    <?php if ($payslate_company_tagline) : ?>
                        <p class="ps-company-tagline"><?php echo esc_html($payslate_company_tagline); ?></p>
                    <?php endif; ?>
                    <?php if ($payslate_company_address) : ?>
                        <p><?php echo nl2br(esc_html($payslate_company_address)); ?></p>
                    <?php endif; ?>
                    <?php
                    $payslate_zelle_is_email = $payslate_company_zelle && $payslate_company_email && strcasecmp($payslate_company_zelle, $payslate_company_email) === 0;
                    ?>
                    <?php if ($payslate_company_email) : ?>
                        <p><?php
                        if ($payslate_zelle_is_email) {
                            /* translators: %s: Zelle email or phone */
                            echo esc_html(sprintf(__('Zelle: %s', 'payslate'), $payslate_company_email));
                        } else {
                            echo esc_html($payslate_company_email);
                        }
                        ?></p>
                    <?php endif; ?>
                    <?php if ($payslate_company_phone) : ?>
                        <p><?php echo esc_html($payslate_company_phone); ?></p>
                    <?php endif; ?>
                    <?php if ($payslate_company_zelle && !$payslate_zelle_is_email) : ?>
                        <p><?php
                            /* translators: %s: Zelle email or phone */
                            echo esc_html(sprintf(__('Zelle: %s', 'payslate'), $payslate_company_zelle));
                        ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="ps-invoice-title">
                <span class="ps-invoice-number"><?php echo esc_html($payslate_inv->invoice_number); ?></span>
                <?php if ($payslate_company_tax_id) : ?>
                    <span class="ps-invoice-tax-id"><?php echo esc_html($payslate_company_tax_id); ?></span>
                <?php endif; ?>
            </div>
        </header>

        <!-- Bill To + Details -->
        <div class="ps-meta-grid">
            <div class="ps-bill-to">
                <h3><?php esc_html_e('Bill To', 'payslate'); ?></h3>
                <?php if ($payslate_client) : ?>
                    <p class="ps-client-name"><?php echo esc_html($payslate_client->display_name()); ?></p>
                    <?php
                    $payslate_client_names = $payslate_client->names();
                    $payslate_shown_name   = $payslate_client->display_name();
                    foreach ($payslate_client_names as $payslate_cname) :
                        if (empty($payslate_cname) || $payslate_cname === $payslate_shown_name) {
                            continue;
                        }
                        ?>
                        <p><?php echo esc_html($payslate_cname); ?></p>
                    <?php endforeach; ?>
                    <?php if ($payslate_client->email) : ?>
                        <p><?php echo esc_html($payslate_client->email); ?></p>
                    <?php endif; ?>
                    <?php
                    $payslate_client_phones = $payslate_client->phones();
                    foreach ($payslate_client_phones as $payslate_cphone) :
                        if (empty($payslate_cphone)) {
                            continue;
                        }
                        ?>
                        <p><?php echo esc_html($payslate_cphone); ?></p>
                    <?php endforeach; ?>
                    <?php
                    $payslate_addr = $payslate_client->full_address();
                    if ($payslate_addr) :
                        ?>
                        <p><?php echo nl2br(esc_html($payslate_addr)); ?></p>
                    <?php endif; ?>
                <?php else : ?>
                    <p>&mdash;</p>
                <?php endif; ?>
            </div>
            <div class="ps-details">
                <h3><?php esc_html_e('Details', 'payslate'); ?></h3>
                <?php
                // A zero date is truthy and formats as "November 30, -0001", so
                // an unusable value is treated as absent rather than shown.
                $payslate_issued_at = $payslate_inv->issued_date ? strtotime((string) $payslate_inv->issued_date) : false;
                ?>
                <?php if ($payslate_issued_at) : ?>
                    <p><span class="ps-label"><?php esc_html_e('Issued', 'payslate'); ?></span> <?php echo esc_html(wp_date(get_option('date_format'), $payslate_issued_at)); ?></p>
                <?php endif; ?>
                <?php if ($payslate_inv->due_date) : ?>
                    <p><span class="ps-label"><?php esc_html_e('Due', 'payslate'); ?></span> <?php echo esc_html(wp_date(get_option('date_format'), strtotime($payslate_inv->due_date))); ?></p>
                <?php endif; ?>
                <p>
                    <span class="ps-label"><?php esc_html_e('Status', 'payslate'); ?></span>
                    <span class="ps-status-badge ps-status-<?php echo esc_attr($payslate_status); ?>">
                        <?php echo esc_html($payslate_statuses_labels[$payslate_status] ?? $payslate_status); ?>
                    </span>
                </p>
            </div>
        </div>

        <!-- Line Items -->
        <div class="ps-line-items-section">
            <div class="ps-line-items-header">
                <span class="ps-lih-desc"><?php esc_html_e('Description', 'payslate'); ?></span>
                <span class="ps-lih-qty"><?php esc_html_e('Qty', 'payslate'); ?></span>
                <span class="ps-lih-price"><?php esc_html_e('Price', 'payslate'); ?></span>
                <span class="ps-lih-total"><?php esc_html_e('Total', 'payslate'); ?></span>
            </div>
            <?php foreach ($payslate_line_items as $payslate_item) :
                $payslate_desc = $payslate_item->description;
                $payslate_title = $payslate_desc;
                $payslate_body  = '';
                $payslate_colon_pos = strpos($payslate_desc, ':');
                if ($payslate_colon_pos !== false && $payslate_colon_pos < 60) {
                    $payslate_title = trim(substr($payslate_desc, 0, $payslate_colon_pos));
                    $payslate_body  = trim(substr($payslate_desc, $payslate_colon_pos + 1));
                }
                ?>
                <div class="ps-line-item">
                    <div class="ps-li-content">
                        <div class="ps-li-title"><?php echo esc_html($payslate_title); ?></div>
                        <?php if ($payslate_body) : ?>
                            <div class="ps-li-desc"><?php echo esc_html($payslate_body); ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="ps-li-qty"><?php echo esc_html(rtrim(rtrim($payslate_item->quantity, '0'), '.')); ?></div>
                    <div class="ps-li-price"><?php echo esc_html(number_format((float) $payslate_item->unit_price, 2)); ?></div>
                    <div class="ps-li-total"><?php echo esc_html(number_format((float) $payslate_item->line_total(), 2)); ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Totals -->
        <div class="ps-totals">
            <div class="ps-totals-row">
                <span><?php esc_html_e('Subtotal', 'payslate'); ?></span>
                <span><?php echo esc_html(number_format((float) $payslate_subtotal, 2)); ?></span>
            </div>
            <?php if ((float) $payslate_tax_total > 0) : ?>
                <div class="ps-totals-row">
                    <span><?php esc_html_e('Tax', 'payslate'); ?></span>
                    <span><?php echo esc_html(number_format((float) $payslate_tax_total, 2)); ?></span>
                </div>
            <?php endif; ?>
            <div class="ps-totals-row ps-totals-grand">
                <span><?php esc_html_e('Total', 'payslate'); ?> (<?php echo esc_html($payslate_currency); ?>)</span>
                <span><?php echo esc_html(number_format((float) $payslate_total, 2)); ?></span>
            </div>
            <?php if ((float) $payslate_paid > 0) : ?>
                <div class="ps-totals-row">
                    <span><?php esc_html_e('Paid', 'payslate'); ?></span>
                    <span>&minus;<?php echo esc_html(number_format((float) $payslate_paid, 2)); ?></span>
                </div>
            <?php endif; ?>
            <div class="ps-totals-row ps-totals-due">
                <span><?php esc_html_e('Amount Due', 'payslate'); ?></span>
                <span class="ps-amount-due"><?php echo esc_html(number_format((float) $payslate_due, 2)); ?></span>
            </div>
        </div>

        <!-- Notes -->
        <?php if (!empty($payslate_inv->notes)) : ?>
            <div class="ps-notes">
                <h3><?php esc_html_e('Notes', 'payslate'); ?></h3>
                <p><?php echo nl2br(esc_html($payslate_inv->notes)); ?></p>
            </div>
        <?php endif; ?>

        <!-- Payment Section -->
        <?php if ($payslate_status === 'paid') : ?>
            <div class="ps-payment-section ps-paid-section">
                <div class="ps-checkmark" aria-hidden="true">
                    <svg viewBox="0 0 52 52" class="ps-checkmark-svg">
                        <circle cx="26" cy="26" r="25" fill="none" class="ps-checkmark-circle" />
                        <path fill="none" d="M14.1 27.2l7.1 7.2 16.7-16.8" class="ps-checkmark-check" />
                    </svg>
                </div>
                <?php if ($payslate_zero_total) : ?>
                    <p class="ps-paid-text"><?php esc_html_e('No Payment Required', 'payslate'); ?></p>
                <?php else : ?>
                    <p class="ps-paid-text"><?php esc_html_e('Paid in Full', 'payslate'); ?></p>
                <?php endif; ?>
                <?php
                $payslate_last_payment = !empty($payslate_payments) ? $payslate_payments[0] : null;
                if ($payslate_last_payment && $payslate_last_payment->paid_at) :
                    ?>
                    <p class="ps-paid-date"><?php
                        /* translators: %s: payment date */
                        echo esc_html(sprintf(__('Payment received %s', 'payslate'), wp_date(get_option('date_format'), strtotime($payslate_last_payment->paid_at))));
                    ?></p>
                <?php endif; ?>
                <p class="ps-thank-you"><?php esc_html_e('Thank you!', 'payslate'); ?></p>
            </div>

        <?php elseif ($payslate_status === 'cancelled') : ?>
            <div class="ps-payment-section ps-cancelled-section">
                <p class="ps-cancelled-text"><?php esc_html_e('This invoice has been cancelled.', 'payslate'); ?></p>
                <p class="ps-cancelled-sub"><?php esc_html_e('Contact us if you have questions.', 'payslate'); ?></p>
            </div>

        <?php elseif ($payslate_inv->can_accept_payment()) : ?>
            <!-- Progress bar for partial payments -->
            <?php if ($payslate_paid_percent > 0 && $payslate_paid_percent < 100) : ?>
                <div class="ps-progress-section">
                    <div class="ps-progress-info">
                        <?php
                        echo esc_html(sprintf(
                            /* translators: 1: paid amount, 2: total amount, 3: percentage */
                            __('Paid %1$s of %2$s (%3$d%%)', 'payslate'),
                            $payslate_currency . ' ' . number_format((float) $payslate_paid, 2),
                            $payslate_currency . ' ' . number_format((float) $payslate_total, 2),
                            $payslate_paid_percent
                        ));
                        ?>
                    </div>
                    <div class="ps-progress-bar">
                        <div class="ps-progress-fill" style="width: <?php echo esc_attr((string) $payslate_paid_percent); ?>%;"></div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="ps-payment-section ps-pay-section">
                <div class="ps-payment-unavailable" id="ps-payment-unavailable" role="alert" tabindex="-1" hidden>
                    <div class="ps-payment-unavailable-icon" aria-hidden="true">!</div>
                    <h3><?php esc_html_e('Payments are temporarily unavailable', 'payslate'); ?></h3>
                    <p><?php esc_html_e('Your invoice is still available to review or print. Please retry secure checkout in a moment.', 'payslate'); ?></p>
                    <button type="button" class="ps-retry-btn" id="ps-retry-payment">
                        <?php esc_html_e('Retry payment', 'payslate'); ?>
                    </button>
                </div>

                <!-- Success overlay (hidden by default, shown via JS) -->
                <div class="ps-success-overlay" id="ps-success-overlay" style="display:none;">
                    <div class="ps-checkmark" aria-hidden="true">
                        <svg viewBox="0 0 52 52" class="ps-checkmark-svg ps-animate">
                            <circle cx="26" cy="26" r="25" fill="none" class="ps-checkmark-circle" />
                            <path fill="none" d="M14.1 27.2l7.1 7.2 16.7-16.8" class="ps-checkmark-check" />
                        </svg>
                    </div>
                    <p class="ps-paid-text"><?php esc_html_e('Payment Successful', 'payslate'); ?></p>
                </div>

                <!-- Processing overlay -->
                <div class="ps-processing-overlay" id="ps-processing-overlay" style="display:none;">
                    <div class="ps-spinner" aria-hidden="true"></div>
                    <p><?php esc_html_e('Processing payment...', 'payslate'); ?></p>
                </div>

                <!-- Amount selection -->
                <div id="ps-payment-buttons" data-max-amount="<?php echo esc_attr($payslate_due); ?>" data-currency="<?php echo esc_attr($payslate_currency); ?>">
                    <p class="ps-choose-text"><?php esc_html_e('Payment amount', 'payslate'); ?></p>
                    <div class="ps-amount-options">
                        <?php if ($payslate_has_deposit) : ?>
                            <button type="button" class="ps-amount-btn ps-amount-active" data-amount="<?php echo esc_attr($payslate_deposit_remaining); ?>">
                                <?php echo esc_html($payslate_currency . ' ' . number_format((float) $payslate_deposit_remaining, 2)); ?>
                                <span class="ps-pay-sub"><?php esc_html_e('Deposit', 'payslate'); ?></span>
                            </button>
                        <?php endif; ?>
                        <button type="button" class="ps-amount-btn<?php echo $payslate_has_deposit ? '' : ' ps-amount-active'; ?>" data-amount="<?php echo esc_attr($payslate_due); ?>">
                            <?php echo esc_html($payslate_currency . ' ' . number_format((float) $payslate_due, 2)); ?>
                            <span class="ps-pay-sub"><?php esc_html_e('Full balance', 'payslate'); ?></span>
                        </button>
                        <button type="button" class="ps-amount-btn ps-amount-custom-btn" data-amount="custom">
                            <span class="ps-pay-sub"><?php esc_html_e('Custom', 'payslate'); ?></span>
                        </button>
                    </div>

                    <!-- Custom amount input (hidden by default) -->
                    <div class="ps-custom-amount" id="ps-custom-amount" style="display:none;">
                        <label for="ps-custom-input"><?php esc_html_e('Enter amount', 'payslate'); ?></label>
                        <div class="ps-custom-input-wrap">
                            <span class="ps-currency-symbol"><?php echo esc_html($payslate_currency); ?></span>
                            <input type="number" id="ps-custom-input" min="1" max="<?php echo esc_attr($payslate_due); ?>" step="0.01" placeholder="0.00" />
                        </div>
                        <p class="ps-custom-hint">
                            <?php
                            /* translators: %s: maximum amount */
                            echo esc_html(sprintf(__('Min $1.00 — Max %s', 'payslate'), $payslate_currency . ' ' . number_format((float) $payslate_due, 2)));
                            ?>
                        </p>
                    </div>

                    <!-- Stripe Payment Element mounts here -->
                    <div id="ps-payment-element" data-amount="<?php echo esc_attr($payslate_has_deposit ? $payslate_deposit_remaining : $payslate_due); ?>"></div>

                    <!-- Error message -->
                    <div class="ps-error-message" id="ps-error-message" style="display:none;"></div>

                    <?php if ($payslate_mandate_text !== '') : ?>
                    <div class="ps-mandate" id="ps-mandate">
                        <label class="ps-mandate-label" for="ps-mandate-consent">
                            <input type="checkbox" id="ps-mandate-consent">
                            <span><?php echo esc_html($payslate_mandate_text); ?></span>
                        </label>
                    </div>
                    <?php endif; ?>

                    <!-- Pay button -->
                    <button type="button" class="ps-pay-btn ps-pay-primary" id="ps-submit-btn" disabled>
                        <?php
                        $payslate_btn_amount = $payslate_has_deposit ? $payslate_deposit_remaining : $payslate_due;
                        /* translators: %s: payment amount */
                        echo esc_html(sprintf(__('Pay %s', 'payslate'), $payslate_currency . ' ' . number_format((float) $payslate_btn_amount, 2)));
                        ?>
                    </button>

                    <?php
                    $payslate_checkout_text = get_option('payslate_checkout_text', '');
                    $payslate_terms_url     = get_option('payslate_terms_url', '');
                    $payslate_privacy_url   = get_option('payslate_privacy_url', '');

                    if (!empty($payslate_checkout_text) && (!empty($payslate_terms_url) || !empty($payslate_privacy_url))) :
                        $payslate_checkout_html = esc_html($payslate_checkout_text);

                        if (!empty($payslate_terms_url)) {
                            $payslate_checkout_html = str_replace(
                                '%terms%',
                                '<a href="' . esc_url($payslate_terms_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Terms of Service', 'payslate') . '</a>',
                                $payslate_checkout_html
                            );
                        }

                        if (!empty($payslate_privacy_url)) {
                            $payslate_checkout_html = str_replace(
                                '%privacy%',
                                '<a href="' . esc_url($payslate_privacy_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Privacy Policy', 'payslate') . '</a>',
                                $payslate_checkout_html
                            );
                        }
                        ?>
                        <p class="ps-checkout-legal"><?php echo wp_kses($payslate_checkout_html, ['a' => ['href' => [], 'target' => [], 'rel' => []]]); ?></p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

    </div><!-- .ps-invoice-card -->

    <!-- Footer -->
    <footer class="ps-footer">
        <button type="button" class="ps-print-btn" onclick="window.print();">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18.75 9H5.25" /></svg>
            <?php esc_html_e('Print / Save PDF', 'payslate'); ?>
        </button>
        <?php if (get_option('payslate_show_credit', '0') === '1') : ?>
        <a href="https://payslate.app" target="_blank" rel="noopener noreferrer" class="ps-powered" title="<?php esc_attr_e('PaySlate Invoicing Plugin', 'payslate'); ?>">
            <?php
            echo wp_kses_post(sprintf(
                /* translators: %s: PaySlate link text */
                __('Powered by %s', 'payslate'),
                '<span itemprop="name">PaySlate</span>'
            ));
            ?>
        </a>
        <?php endif; ?>
    </footer>
</div>

<?php wp_print_scripts(array('payslate-public-invoice')); ?>
</body>
</html>
