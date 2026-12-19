<?php

declare(strict_types=1);

namespace PaySlate\Payment;

use PaySlate\Payment\Provider\SquareProvider;
use PaySlate\Payment\Provider\StripeProvider;
use PaySlate\Service\ClientRepository;
use PaySlate\Service\EmailNotifier;
use PaySlate\Service\InvoiceRepository;
use PaySlate\Service\InvoiceTotals;
use PaySlate\Service\PaymentRecorder;
use PaySlate\Service\SquareCheckout;
use PaySlate\Service\StripeCheckout;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class PaymentKernel
{
    private static ?self $instance = null;
    private GatewayRegistry $gateways;
    private CredentialStore $credentials;
    private AdapterAssetRegistry $adapters;

    private function __construct(
        GatewayRegistry $gateways,
        CredentialStore $credentials,
        AdapterAssetRegistry $adapters
    ) {
        $this->gateways = $gateways;
        $this->credentials = $credentials;
        $this->adapters = $adapters;
    }

    public static function build(): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }
        $credentials = new CredentialStore();
        $invoices    = new InvoiceRepository();
        $clients     = new ClientRepository();
        $notifier    = new EmailNotifier($clients);
        $recorder    = new PaymentRecorder($invoices, new InvoiceTotals($invoices), $notifier);
        $registry    = new GatewayRegistry();
        $registry->register(new StripeProvider(new StripeCheckout($invoices, $clients), $credentials));
        $registry->register(new SquareProvider(new SquareCheckout($invoices, $recorder), $credentials));
        do_action('payslate_register_payment_gateways', $registry, $credentials);
        $registry->freeze();
        $version = defined('PAYSLATE_VERSION') ? (string) PAYSLATE_VERSION : null;
        $adapters = new AdapterAssetRegistry();
        $adapters->register(new AdapterAsset(
            'stripe',
            'stripe-elements',
            'payslate-stripe-sdk',
            trailingslashit('https://js.stripe.com/v3'),
            [],
            null
        ));
        $square_mode = get_option('payslate_square_mode', 'sandbox');
        $square_url = $square_mode === 'production'
            ? 'https://web.squarecdn.com/v1/square.js'
            : 'https://sandbox.web.squarecdn.com/v1/square.js';
        $adapters->register(new AdapterAsset(
            'square',
            'square-tokenized',
            'payslate-square-sdk',
            $square_url,
            [],
            null
        ));
        do_action('payslate_register_payment_adapters', $adapters);
        $adapters->freeze();
        self::$instance = new self($registry, $credentials, $adapters);
        return self::$instance;
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            throw new \LogicException('Payment kernel is not built.');
        }
        return self::$instance;
    }

    public static function is_built(): bool
    {
        return self::$instance !== null;
    }

    public function gateways(): GatewayRegistry
    {
        return $this->gateways;
    }

    public function credentials(): CredentialStore
    {
        return $this->credentials;
    }

    public function adapters(): AdapterAssetRegistry
    {
        return $this->adapters;
    }
}
