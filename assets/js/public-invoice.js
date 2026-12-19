'use strict';

(function () {
    var body = document.body;
    var bootElement = document.getElementById('payslate-invoice-boot');
    var boot = {};
    try {
        boot = bootElement ? JSON.parse(bootElement.textContent || '{}') : {};
    } catch (error) {
        boot = {};
    }
    if (window.PaySlatePayments) {
        window.PaySlatePayments.freeze();
    }
    var token = body.dataset.token;
    var serverStatus = body.dataset.invoiceStatus;

    if (!token) {
        return;
    }

    var apiBase = (function () {
        var link = document.querySelector('link[rel="stylesheet"][href*="payslate"]');
        if (link) {
            var href = link.getAttribute('href');
            var idx = href.indexOf('/wp-content/');
            if (idx > -1) {
                return href.substring(0, idx) + '/wp-json/payslate/v1/';
            }
        }
        return '/wp-json/payslate/v1/';
    })();

    var gateway = typeof boot.gateway === 'string' ? boot.gateway : (body.dataset.gateway || 'stripe');

    var paymentElementDiv = document.getElementById('ps-payment-element');
    var submitBtn = document.getElementById('ps-submit-btn');
    var mandateBox = document.getElementById('ps-mandate-consent');

    // A stored payment method may only be taken with recorded consent, so the
    // pay button stays disabled until the payer ticks the mandate.
    var payReady = false;
    function mandateGiven() {
        return !mandateBox || mandateBox.checked === true;
    }
    function mandateBlocked() {
        return !mandateGiven();
    }
    function setPayReady(ready) {
        payReady = ready === true;
        if (submitBtn) { submitBtn.disabled = !payReady || mandateBlocked(); }
    }
    if (mandateBox) {
        mandateBox.addEventListener('change', function () {
            setPayReady(payReady);
        });
    }
    var errorEl = document.getElementById('ps-error-message');
    var paymentButtons = document.getElementById('ps-payment-buttons');
    var successOverlay = document.getElementById('ps-success-overlay');
    var processingOverlay = document.getElementById('ps-processing-overlay');
    var unavailablePanel = document.getElementById('ps-payment-unavailable');
    var retryPaymentBtn = document.getElementById('ps-retry-payment');

    var stripe = null;
    var elements = null;
    var currentAmount = paymentElementDiv ? paymentElementDiv.dataset.amount : '';
    var fullAmount = paymentButtons ? String(paymentButtons.dataset.maxAmount || '') : String(boot.amount || '');
    var currentAmountKind = currentAmount === fullAmount ? 'full' : 'preset';
    var isSubmitting = false;

    var urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('status') === 'success') {
        handleSuccessReturn();
        if (window.history.replaceState) {
            window.history.replaceState({}, document.title, window.location.pathname);
        }
        return;
    }

    if (!paymentElementDiv || !submitBtn) {
        return;
    }

    if (retryPaymentBtn) {
        retryPaymentBtn.addEventListener('click', function () {
            retryPaymentBtn.disabled = true;
            retryPaymentBtn.textContent = 'Retrying...';
            window.location.reload();
        });
    }

    if (boot.provider === 'unavailable' || boot.provider === 'invalid' || boot.provider === 'unconfigured') {
        showPaymentsUnavailable();
        return;
    }

    var amountController = createAmountController();
    var customAdapter = window.PaySlatePayments && window.PaySlatePayments.resolve(gateway);
    if (customAdapter) {
        var adapterContext = Object.freeze({
            gateway: gateway,
            token: token,
            boot: Object.freeze(boot),
            element: paymentElementDiv,
            amount: amountController.amount,
            request: function (payload) {
                return fetch(apiBase + 'checkout', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(Object.assign({
                        token: token,
                        amount: amountController.amount(),
                        amount_kind: amountController.kind()
                    }, payload || {}))
                }).then(function (response) {
                    return response.text().then(function (bodyText) {
                        if (bodyText.length > 65536) {
                            throw new Error('Checkout response is too large.');
                        }
                        var data;
                        try {
                            data = JSON.parse(bodyText);
                        } catch (error) {
                            throw new Error('Checkout returned an invalid response.');
                        }
                        return { ok: response.ok, status: response.status, data: data };
                    });
                });
            },
            showError: showError,
            showUnavailable: showPaymentsUnavailable,
            showProcessing: showProcessing,
            showSuccess: showSuccess,
            pollStatus: pollStatus,
            redirect: function (url) {
                var parsed;
                try {
                    parsed = new URL(url);
                } catch (error) {
                    throw new Error('Unsafe checkout redirect URL.');
                }
                if (parsed.protocol !== 'https:') {
                    throw new Error('Unsafe checkout redirect URL.');
                }
                window.location.assign(parsed.href);
            }
        });
        customAdapter.mount(adapterContext);
        amountController.subscribe(function (amount) {
            setPayReady(amount !== '');
        });
        setPayReady(amountController.amount() !== '');
        submitBtn.addEventListener('click', function () {
            submitBtn.disabled = true;
            Promise.resolve(customAdapter.submit(adapterContext)).catch(function () {
                showError('Payment failed. Please try again.');
            }).finally(function () {
                setPayReady(true);
            });
        });
        return;
    }

    function createAmountController() {
        var amountBtns = document.querySelectorAll('.ps-amount-btn');
        var customAmountWrap = document.getElementById('ps-custom-amount');
        var customInput = document.getElementById('ps-custom-input');
        var maxAmount = paymentButtons ? parseFloat(paymentButtons.dataset.maxAmount) : 0;
        var capabilities = boot.capabilities || {};
        var supportsPartial = capabilities.supports_partial !== false;
        var supportsCustom = capabilities.supports_custom !== false;
        var subscribers = [];
        var customDebounce = null;

        function notify() {
            subscribers.forEach(function (subscriber) {
                subscriber(currentAmount, currentAmountKind);
            });
        }

        amountBtns.forEach(function (btn) {
            var buttonAmount = btn.dataset.amount;
            if ((buttonAmount === 'custom' && !supportsCustom) ||
                (buttonAmount !== 'custom' && buttonAmount !== fullAmount && !supportsPartial)) {
                btn.hidden = true;
                return;
            }
            btn.addEventListener('click', function () {
                amountBtns.forEach(function (item) { item.classList.remove('ps-amount-active'); });
                btn.classList.add('ps-amount-active');
                if (buttonAmount === 'custom') {
                    currentAmount = '';
                    currentAmountKind = 'custom';
                    if (customAmountWrap) { customAmountWrap.style.display = 'block'; }
                    if (customInput) { customInput.value = ''; customInput.focus(); }
                    setPayReady(false);
                    notify();
                    return;
                }
                currentAmount = buttonAmount || '';
                currentAmountKind = currentAmount === fullAmount ? 'full' : 'preset';
                if (customAmountWrap) { customAmountWrap.style.display = 'none'; }
                setPayReady(currentAmount !== '');
                notify();
            });
        });
        if (customInput && supportsCustom) {
            customInput.addEventListener('input', function () {
                clearTimeout(customDebounce);
                hideError();
                var value = parseFloat(customInput.value);
                if (isNaN(value) || value < 1) {
                    currentAmount = '';
                    setPayReady(false);
                    notify();
                    return;
                }
                if (value > maxAmount) {
                    currentAmount = '';
                    showError('Maximum amount is ' + maxAmount.toFixed(2));
                    setPayReady(false);
                    notify();
                    return;
                }
                currentAmount = value.toFixed(2);
                currentAmountKind = 'custom';
                setPayReady(true);
                customDebounce = setTimeout(notify, 600);
            });
        }
        return Object.freeze({
            amount: function () { return currentAmount; },
            kind: function () { return currentAmountKind; },
            subscribe: function (subscriber) {
                subscribers.push(subscriber);
            }
        });
    }

    // ── Square gateway ──────────────────────────────────────
    if (gateway === 'square') {
        initSquare();
        return;
    }

    // ── Stripe gateway (existing code follows unchanged) ────
    amountController.subscribe(function (amount) {
        if (isSubmitting) { return; }
        hideError();
        if (amount === '') {
            paymentElementDiv.innerHTML = '';
            updateButtonLabel();
            return;
        }
        initPaymentElement();
    });

    initPaymentElement();

    submitBtn.addEventListener('click', function () {
        if (mandateBlocked()) {
            showError('Please agree to the recurring charge before paying.');
            return;
        }
        if (isSubmitting || submitBtn.disabled || !stripe || !elements) {
            return;
        }

        isSubmitting = true;
        submitBtn.disabled = true;
        submitBtn.classList.add('ps-loading');
        var origText = submitBtn.textContent;
        submitBtn.textContent = 'Processing...';
        hideError();

        stripe.confirmPayment({
            elements: elements,
            confirmParams: {
                return_url: window.location.origin + window.location.pathname + '?status=success'
            },
            redirect: 'if_required'
        }).then(function (result) {
            if (result.error) {
                showError(result.error.message);
                setPayReady(true);
                submitBtn.classList.remove('ps-loading');
                submitBtn.textContent = origText;
                isSubmitting = false;
            } else if (result.paymentIntent) {
                if (result.paymentIntent.status === 'succeeded') {
                    showSuccess();
                } else if (result.paymentIntent.status === 'processing') {
                    showProcessing();
                }
            }
        }).catch(function () {
            showError('Payment failed. Please try again.');
            setPayReady(true);
            submitBtn.classList.remove('ps-loading');
            submitBtn.textContent = origText;
            isSubmitting = false;
        });
    });

    function initPaymentElement() {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Loading...';
        hideError();
        paymentElementDiv.innerHTML = '';

        fetch(apiBase + 'checkout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token: token, amount: currentAmount, amount_kind: currentAmountKind })
        })
            .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
            .then(function (result) {
                if (!result.ok) {
                    showPaymentsUnavailable();
                    return;
                }

                if (result.data.status === 'paid') {
                    window.location.reload();
                    return;
                }

                var clientSecret = result.data.client_secret;
                var publishableKey = result.data.publishable_key;

                if (!clientSecret || !publishableKey) {
                    showPaymentsUnavailable();
                    return;
                }

                stripe = Stripe(publishableKey);

                elements = stripe.elements({
                    clientSecret: clientSecret,
                    appearance: {
                        theme: 'stripe',
                        variables: {
                            colorPrimary: '#635bff',
                            colorBackground: '#ffffff',
                            colorText: '#1a1a2e',
                            colorDanger: '#dc2626',
                            fontFamily: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
                            spacingUnit: '4px',
                            borderRadius: '8px',
                            fontSizeBase: '15px'
                        },
                        rules: {
                            '.Input': {
                                border: '1.5px solid #e2e8f0',
                                boxShadow: 'none',
                                padding: '12px'
                            },
                            '.Input:focus': {
                                border: '1.5px solid #635bff',
                                boxShadow: '0 0 0 3px rgba(99, 91, 255, 0.15)'
                            },
                            '.Label': {
                                fontWeight: '500',
                                fontSize: '13px',
                                marginBottom: '6px'
                            }
                        }
                    }
                });

                var pe = elements.create('payment', { layout: 'tabs' });
                pe.mount('#ps-payment-element');

                pe.on('ready', function () {
                    setPayReady(true);
                    updateButtonLabel();
                });

                pe.on('change', function (event) {
                    if (event.complete) {
                        hideError();
                    } else if (event.error) {
                        showError(event.error.message);
                    }
                });
            })
            .catch(function () {
                showPaymentsUnavailable();
            });
    }

    function updateButtonLabel() {
        var val = parseFloat(currentAmount);
        if (isNaN(val) || val <= 0) {
            submitBtn.textContent = 'Enter amount';
            return;
        }
        submitBtn.textContent = 'Pay $' + val.toFixed(2);
    }

    function showSuccess() {
        if (paymentButtons) { paymentButtons.style.display = 'none'; }
        if (processingOverlay) { processingOverlay.style.display = 'none'; }
        if (successOverlay) { successOverlay.style.display = 'flex'; }
    }

    function showProcessing() {
        if (paymentButtons) { paymentButtons.style.display = 'none'; }
        if (processingOverlay) { processingOverlay.style.display = 'flex'; }
        pollStatus();
    }

    function pollStatus() {
        var attempts = 0;
        var maxAttempts = 10;

        var poll = setInterval(function () {
            attempts++;
            fetch(apiBase + 'invoice-status?token=' + encodeURIComponent(token))
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.status === 'paid' || data.status === 'partial') {
                        clearInterval(poll);
                        showSuccess();
                    } else if (attempts >= maxAttempts) {
                        clearInterval(poll);
                        showSuccess();
                    }
                })
                .catch(function () {
                    if (attempts >= maxAttempts) {
                        clearInterval(poll);
                        showSuccess();
                    }
                });
        }, 3000);
    }

    function showError(msg) {
        if (errorEl) {
            errorEl.textContent = msg;
            errorEl.style.display = 'block';
        }
    }

    function hideError() {
        if (errorEl) {
            errorEl.style.display = 'none';
        }
    }

    function showPaymentsUnavailable() {
        submitBtn.disabled = true;
        submitBtn.classList.remove('ps-loading');
        submitBtn.textContent = 'Payment unavailable';
        if (paymentButtons) { paymentButtons.style.display = 'none'; }
        if (unavailablePanel) {
            unavailablePanel.hidden = false;
            unavailablePanel.focus();
        }
    }

    function handleSuccessReturn() {
        if (serverStatus === 'paid' || serverStatus === 'partial') {
            if (paymentButtons) { paymentButtons.style.display = 'none'; }
            if (successOverlay) { successOverlay.style.display = 'flex'; }
        } else {
            if (paymentButtons) { paymentButtons.style.display = 'none'; }
            if (processingOverlay) { processingOverlay.style.display = 'flex'; }
            pollStatus();
        }
    }

    // ════════════════════════════════════════════════════════
    // Square Payment Flow
    // ════════════════════════════════════════════════════════

    function initSquare() {
        var squareCard = null;

        currentAmount = paymentElementDiv ? paymentElementDiv.dataset.amount : '';
        amountController.subscribe(function (amount) {
            if (isSubmitting) { return; }
            hideError();
            updateSquareButtonLabel();
            submitBtn.disabled = amount === '' || !squareCard;
        });

        // Phase 1: Get Square config from server.
        submitBtn.disabled = true;
        submitBtn.textContent = 'Loading...';

        fetch(apiBase + 'checkout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token: token, amount: currentAmount, amount_kind: currentAmountKind })
        })
            .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
            .then(function (result) {
                if (!result.ok) {
                    showPaymentsUnavailable();
                    return;
                }

                if (result.data.status === 'paid') {
                    window.location.reload();
                    return;
                }

                var appId = result.data.application_id;
                var locId = result.data.location_id;

                if (!appId || !locId || typeof window.Square === 'undefined') {
                    showPaymentsUnavailable();
                    return;
                }

                // Square Web Payments SDK: payments() returns a Payments object.
                var payments = window.Square.payments(appId, locId);
                payments.card().then(function (card) {
                    squareCard = card;
                    card.attach('#ps-payment-element');
                    setPayReady(true);
                    updateSquareButtonLabel();
                }).catch(function () {
                    showPaymentsUnavailable();
                });
            })
            .catch(function () {
                showPaymentsUnavailable();
            });

        // Submit handler for Square.
        submitBtn.addEventListener('click', function () {
            if (isSubmitting || submitBtn.disabled || !squareCard) { return; }

            var amt = parseFloat(currentAmount);
            if (isNaN(amt) || amt <= 0) {
                showError('Please select a payment amount.');
                return;
            }

            isSubmitting = true;
            submitBtn.disabled = true;
            submitBtn.classList.add('ps-loading');
            var origText = submitBtn.textContent;
            submitBtn.textContent = 'Processing...';
            hideError();

            squareCard.tokenize().then(function (tokenResult) {
                if (tokenResult.status !== 'OK') {
                    var errMsg = (tokenResult.errors && tokenResult.errors[0])
                        ? tokenResult.errors[0].message
                        : 'Card tokenization failed.';
                    showError(errMsg);
                    setPayReady(true);
                    submitBtn.classList.remove('ps-loading');
                    submitBtn.textContent = origText;
                    isSubmitting = false;
                    return;
                }

                // Phase 2: Send token to server to charge.
                return fetch(apiBase + 'checkout', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        token: token,
                        amount: currentAmount,
                        amount_kind: currentAmountKind,
                        source_id: tokenResult.token
                    })
                })
                    .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, status: r.status, data: data }; }); })
                    .then(function (result) {
                        var outcome = result.data && (result.data.type || result.data.status);
                        if (!result.ok || outcome === 'failed') {
                            showError((result.data && result.data.message) || 'Payment failed. Please try again.');
                            setPayReady(true);
                            submitBtn.classList.remove('ps-loading');
                            submitBtn.textContent = origText;
                            isSubmitting = false;
                            return;
                        }

                        if (result.status === 202 || outcome === 'processing' || outcome === 'prepared' || outcome === 'initializing') {
                            // Non-COMPLETED payment — show processing overlay and poll.
                            showProcessing();
                            return;
                        }

                        // Payment completed server-side.
                        showSuccess();
                    });
            }).catch(function () {
                showError('Payment failed. Please try again.');
                setPayReady(true);
                submitBtn.classList.remove('ps-loading');
                submitBtn.textContent = origText;
                isSubmitting = false;
            });
        });

        function updateSquareButtonLabel() {
            var val = parseFloat(currentAmount);
            if (isNaN(val) || val <= 0) {
                submitBtn.textContent = 'Enter amount';
                return;
            }
            submitBtn.textContent = 'Pay $' + val.toFixed(2);
        }
    }
})();
