import { useEffect, useMemo, useRef, useState } from 'react';
import { ApiError } from '../api';
import { useSettings, useUpdateSettings } from '../hooks/useSettings';
import { ActionButton } from '../components/ActionButton';
import { FieldError, FormError, useFormErrors } from '../components/FormFeedback';
import { LateFeeSettingsPanel, lateFeeErrorFields } from '../components/LateFeeSettingsPanel';
import { ErrorState, LoadingState } from '../components/PageState';
import { proRequest } from '../pro-api';
import type { LateFeeSettings } from '../types';
import styles from './SettingsPage.module.css';

type SettingsForm = Record<string, string | number>;

const settingsSections = [
  ['settings-general', 'General'],
  ['settings-payments', 'Payment Gateways'],
  ['settings-late-fees', 'Late Fees'],
  ['settings-checkout', 'Checkout'],
  ['settings-notifications', 'Notifications'],
  ['settings-improve', 'Help Us Improve'],
  ['settings-data-removal', 'Data Removal'],
] as const;

type SettingsSectionId = typeof settingsSections[number][0];

const fieldIds: Record<string, string> = {
  company_name: 'settings-company-name',
  company_tagline: 'settings-company-tagline',
  company_email: 'settings-company-email',
  company_address: 'settings-company-address',
  company_phone: 'settings-company-phone',
  company_tax_id: 'settings-company-tax-id',
  company_zelle: 'settings-company-zelle',
  invoice_prefix: 'settings-invoice-prefix',
  default_currency: 'settings-default-currency',
  default_due_days: 'settings-default-due-days',
  accent_color: 'settings-accent-color',
  show_credit: 'settings-show-credit',
  payment_gateway: 'settings-gateway-stripe',
  stripe_publishable_key: 'settings-stripe-publishable-key',
  stripe_secret_key: 'settings-stripe-secret-key',
  stripe_webhook_secret: 'settings-stripe-webhook-secret',
  square_mode: 'settings-square-mode-sandbox',
  square_app_id: 'settings-square-app-id',
  square_location_id: 'settings-square-location-id',
  square_access_token: 'settings-square-access-token',
  square_webhook_secret: 'settings-square-webhook-secret',
  checkout_text: 'settings-checkout-text',
  terms_url: 'settings-terms-url',
  privacy_url: 'settings-privacy-url',
  email_from_name: 'settings-email-from-name',
  send_payment_receipts: 'settings-send-payment-receipts',
  send_overdue_reminders: 'settings-send-overdue-reminders',
  signal_sharing: 'settings-signal-sharing',
  auto_update: 'settings-auto-update',
  delete_data_on_uninstall: 'settings-delete-data',
};

/**
 * Which tab owns each field. Only one panel is on screen at a time, so a
 * refusal has to open the panel holding the field it refused, or the reader
 * is told to fix something they cannot see.
 */
const fieldSections: Record<string, SettingsSectionId> = {
  company_name: 'settings-general',
  company_tagline: 'settings-general',
  company_email: 'settings-general',
  company_address: 'settings-general',
  company_phone: 'settings-general',
  company_tax_id: 'settings-general',
  company_zelle: 'settings-general',
  invoice_prefix: 'settings-general',
  default_currency: 'settings-general',
  default_due_days: 'settings-general',
  accent_color: 'settings-general',
  show_credit: 'settings-general',
  checkout_text: 'settings-checkout',
  terms_url: 'settings-checkout',
  privacy_url: 'settings-checkout',
  email_from_name: 'settings-notifications',
  send_payment_receipts: 'settings-notifications',
  send_overdue_reminders: 'settings-notifications',
  signal_sharing: 'settings-improve',
  auto_update: 'settings-general',
  delete_data_on_uninstall: 'settings-data-removal',
};

/** Server codes that name a field instead of returning one. */
const codeFields: Record<string, string> = { invalid_accent_color: 'accent_color' };

/** The tab that has to open for this refusal, or null when it is page-wide. */
function sectionForError(error: unknown): SettingsSectionId | null {
  if (!(error instanceof ApiError)) return null;
  const field = Object.keys(error.fieldErrors)[0] ?? codeFields[error.code] ?? '';
  if (field === '') return null;
  // Gateway credentials are named per provider, so they are matched by shape
  // rather than listed one by one.
  if (/^(stripe|square)_|^provider__|^payment_gateway$/.test(field)) {
    return 'settings-payments';
  }
  return fieldSections[field] ?? null;
}

const labels: Record<string, string> = {
  company_name: 'Company Name',
  company_tagline: 'Company Tagline',
  company_email: 'Company Email',
  company_address: 'Company Address',
  company_phone: 'Company Phone',
  company_tax_id: 'Company Tax ID',
  company_zelle: 'Company Zelle',
  invoice_prefix: 'Invoice Prefix',
  default_currency: 'Default Currency',
};

const snapshot = (form: SettingsForm, deleteData: boolean, showCreditFlag: boolean) =>
  JSON.stringify({ form, deleteData, showCredit: showCreditFlag });

export function SettingsPage() {
  const { data: settings, isLoading, isError, error: loadError, refetch } = useSettings();
  const updateMut = useUpdateSettings();
  const [form, setForm] = useState<SettingsForm>({});
  const [deleteDataOnUninstall, setDeleteDataOnUninstall] = useState(false);
  const [showCredit, setShowCredit] = useState(false);
  const [lateFees, setLateFees] = useState<LateFeeSettings | null>(null);
  const [lateFeeField, setLateFeeField] = useState('');
  const lateFeeBaseline = useRef('');
  const [activeSection, setActiveSection] = useState<SettingsSectionId>('settings-general');
  const [saveNotice, setSaveNotice] = useState<'idle' | 'saved'>('idle');
  const baseline = useRef('');
  const populated = useRef(false);
  const warningRef = useRef<HTMLDivElement>(null);
  const sectionNavRef = useRef<HTMLDivElement>(null);
  const saveNoticeTimer = useRef<number | undefined>(undefined);
  const { fieldErrors, formError, clearError, clearErrors, reportError } = useFormErrors(fieldIds, codeFields);

  useEffect(() => {
    if (!settings || populated.current) return;
    populated.current = true;
    const initial: SettingsForm = {
      company_name: settings.company_name,
      company_email: settings.company_email,
      company_address: settings.company_address,
      company_phone: settings.company_phone,
      company_tax_id: settings.company_tax_id,
      company_zelle: settings.company_zelle,
      company_tagline: settings.company_tagline,
      accent_color: settings.accent_color,
      invoice_prefix: settings.invoice_prefix,
      default_currency: settings.default_currency,
      default_due_days: settings.default_due_days,
      payment_gateway: settings.payment_gateway,
      stripe_publishable_key: settings.stripe_publishable_key,
      stripe_secret_key: '',
      stripe_webhook_secret: '',
      square_app_id: settings.square_app_id,
      square_location_id: settings.square_location_id,
      square_mode: settings.square_mode,
      square_access_token: '',
      square_webhook_secret: '',
      checkout_text: settings.checkout_text,
      terms_url: settings.terms_url,
      privacy_url: settings.privacy_url,
      email_from_name: settings.email_from_name,
      send_payment_receipts: settings.send_payment_receipts ? 1 : 0,
      send_overdue_reminders: settings.send_overdue_reminders ? 1 : 0,
      signal_sharing: settings.signal_sharing ? 1 : 0,
      auto_update: settings.auto_update ? 1 : 0,
    };
    for (const provider of settings.payment_providers) {
      if (provider.id === 'stripe' || provider.id === 'square') continue;
      for (const field of provider.fields) {
        initial[`provider__${provider.id}__${field.key}`] = field.secret ? '' : field.value;
      }
    }
    setForm(initial);
    setDeleteDataOnUninstall(settings.delete_data_on_uninstall);
    setShowCredit(settings.show_credit);
    baseline.current = snapshot(initial, settings.delete_data_on_uninstall, settings.show_credit);
  }, [settings]);

  // Late fees are served by PaySlate Pro. Without Pro the endpoint is absent,
  // and the section is left out rather than shown as something to buy.
  useEffect(() => {
    let cancelled = false;
    proRequest<LateFeeSettings>('late-fee-settings')
      .then(loaded => {
        if (cancelled) return;
        setLateFees(loaded);
        lateFeeBaseline.current = JSON.stringify(loaded);
      })
      .catch(() => undefined);
    return () => { cancelled = true; };
  }, []);

  const visibleSections = useMemo(
    () => settingsSections.filter(([id]) => id !== 'settings-late-fees' || lateFees !== null),
    [lateFees],
  );

  // A tab can disappear underneath the reader, if Pro is deactivated in
  // another window while this screen is open. Fall back rather than show an
  // empty panel with no way back.
  useEffect(() => {
    if (!visibleSections.some(([id]) => id === activeSection)) {
      setActiveSection(visibleSections[0][0]);
    }
  }, [activeSection, visibleSections]);

  // The focus reportError asks for can run while the owning panel is still
  // hidden, and a hidden field cannot take focus. Once the tab has actually
  // switched, put the cursor in the field that has to change.
  useEffect(() => {
    const field = Object.keys(fieldErrors)[0];
    const id = field ? fieldIds[field] : undefined;
    if (id === undefined) return;
    const element = document.getElementById(id);
    if (element !== null && document.activeElement !== element) {
      element.focus();
    }
  }, [fieldErrors, activeSection]);

  useEffect(() => () => {
    if (saveNoticeTimer.current !== undefined) window.clearTimeout(saveNoticeTimer.current);
  }, []);

  const clearSaveNotice = () => {
    if (saveNoticeTimer.current !== undefined) window.clearTimeout(saveNoticeTimer.current);
    saveNoticeTimer.current = undefined;
    setSaveNotice('idle');
  };

  const set = (key: string, value: string | number) => {
    clearError(key);
    clearSaveNotice();
    setForm(current => ({ ...current, [key]: value }));
  };

  const selectTab = (id: SettingsSectionId) => {
    setActiveSection(id);
    // A tall panel can leave the reader scrolled past the tabs, and the next
    // panel is often shorter, so bring the tab strip back into view.
    if (sectionNavRef.current && sectionNavRef.current.getBoundingClientRect().top < 0) {
      sectionNavRef.current.scrollIntoView({ block: 'start' });
    }
  };

  /** Arrow keys move between tabs, which is what a tablist is expected to do. */
  const onTabKeys = (event: React.KeyboardEvent<HTMLDivElement>) => {
    const keys: Record<string, number> = { ArrowRight: 1, ArrowLeft: -1 };
    const current = visibleSections.findIndex(([id]) => id === activeSection);
    let next = -1;
    if (event.key in keys) {
      next = (current + keys[event.key] + visibleSections.length) % visibleSections.length;
    } else if (event.key === 'Home') {
      next = 0;
    } else if (event.key === 'End') {
      next = visibleSections.length - 1;
    }
    if (next < 0) return;
    event.preventDefault();
    const [id] = visibleSections[next];
    selectTab(id);
    document.getElementById(`tab-${id}`)?.focus();
  };

  const activeGateway = (form.payment_gateway as string) || 'stripe';
  const activeProvider = settings?.payment_providers.find(provider => provider.id === activeGateway);
  const missingGatewayFields = useMemo(() => {
    if (!settings) return [];
    const provider = settings.payment_providers.find(candidate => candidate.id === activeGateway);
    if (!provider) return [];
    return provider.fields.filter(field => {
      if (!field.required) return false;
      const squareKeys: Record<string, string> = {
        mode: 'square_mode',
        application_id: 'square_app_id',
        location_id: 'square_location_id',
        access_token: 'square_access_token',
        webhook_secret: 'square_webhook_secret',
      };
      const legacyKey = provider.id === 'stripe'
        ? `stripe_${field.key}`
        : provider.id === 'square'
          ? squareKeys[field.key]
          : `provider__${provider.id}__${field.key}`;
      return field.missing && !String(form[legacyKey] || '').trim();
    }).map(field => field.label);
  }, [activeGateway, form, settings]);

  const lateFeesDirty = lateFees !== null && JSON.stringify(lateFees) !== lateFeeBaseline.current;
  const isDirty = (populated.current && snapshot(form, deleteDataOnUninstall, showCredit) !== baseline.current)
    || lateFeesDirty;

  const handleSave = async () => {
    clearErrors();
    setLateFeeField('');

    // Late fees go first: one endpoint that takes the whole policy or refuses
    // it. On a refusal nothing else is sent, so the screen still matches what
    // is stored.
    if (lateFees !== null && lateFeesDirty) {
      try {
        const saved = await proRequest<LateFeeSettings>('late-fee-settings', {
          method: 'PUT',
          body: JSON.stringify(lateFees),
        });
        setLateFees(saved);
        lateFeeBaseline.current = JSON.stringify(saved);
      } catch (caught) {
        const failure = caught as Error & { code?: string };
        setActiveSection('settings-late-fees');
        setLateFeeField(lateFeeErrorFields[failure.code ?? ''] ?? '');
        reportError(failure);
        throw failure;
      }
    }

    const payload: Record<string, unknown> = {
      ...form,
      revision: settings?.revision,
      delete_data_on_uninstall: deleteDataOnUninstall,
      show_credit: showCredit,
    };
    const providerSettings: Record<string, Record<string, string | number>> = {};
    for (const [key, value] of Object.entries(form)) {
      if (!key.startsWith('provider__')) continue;
      const [, provider, field] = key.split('__');
      if (!provider || !field || value === '') continue;
      providerSettings[provider] ??= {};
      providerSettings[provider][field] = value;
      delete payload[key];
    }
    payload.provider_settings = providerSettings;
    if (!payload.stripe_secret_key) delete payload.stripe_secret_key;
    if (!payload.stripe_webhook_secret) delete payload.stripe_webhook_secret;
    if (!payload.square_access_token) delete payload.square_access_token;
    if (!payload.square_webhook_secret) delete payload.square_webhook_secret;

    try {
      await updateMut.mutateAsync(payload);
      const clean = {
        ...form,
        stripe_secret_key: '',
        stripe_webhook_secret: '',
        square_access_token: '',
        square_webhook_secret: '',
      };
      setForm(clean);
      baseline.current = snapshot(clean, deleteDataOnUninstall, showCredit);
      setSaveNotice('saved');
      saveNoticeTimer.current = window.setTimeout(() => {
        setSaveNotice('idle');
        saveNoticeTimer.current = undefined;
      }, 3000);
      if (missingGatewayFields.length > 0) {
        window.requestAnimationFrame(() => warningRef.current?.focus());
      }
    } catch (error) {
      // Open the owning tab before reporting, so the field this focuses is on
      // screen by the time the focus runs.
      const owner = sectionForError(error);
      if (owner !== null) setActiveSection(owner);
      reportError(error);
      throw error;
    }
  };

  if (isLoading) return <LoadingState label="Loading settings…" />;
  if (isError) return <ErrorState title="Settings could not be loaded" message={loadError instanceof Error ? loadError.message : 'Please try again.'} onRetry={() => { void refetch(); }} />;

  const statusText = isDirty ? 'Unsaved changes' : saveNotice === 'saved' ? 'Saved' : '';

  /** Everything a tab panel needs, so the eight of them cannot drift apart. */
  const panel = (id: SettingsSectionId) => ({
    id,
    role: 'tabpanel',
    'aria-labelledby': `tab-${id}`,
    hidden: activeSection !== id,
    tabIndex: -1,
    className: styles.section,
  });

  const textField = (key: string) => (
    <div key={key} className={styles.field}>
      <label htmlFor={fieldIds[key]}>{labels[key]}</label>
      <input
        id={fieldIds[key]}
        type="text"
        value={form[key] ?? ''}
        onChange={event => set(key, event.target.value)}
        className={styles.input}
        aria-invalid={Boolean(fieldErrors[key])}
        aria-describedby={fieldErrors[key] ? `${fieldIds[key]}-error` : undefined}
      />
      <FieldError id={`${fieldIds[key]}-error`} message={fieldErrors[key]} />
    </div>
  );

  return (
    <div className={styles.container}>
      <div className={styles.headingRow}>
        <h1 tabIndex={-1} data-page-heading>Settings</h1>
      </div>

      <div
        ref={sectionNavRef}
        className={styles.sectionNav}
        role="tablist"
        aria-label="Settings sections"
        onKeyDown={onTabKeys}
      >
        {visibleSections.map(([id, label]) => (
          <button
            key={id}
            id={`tab-${id}`}
            type="button"
            role="tab"
            className={activeSection === id ? styles.sectionNavActive : undefined}
            aria-selected={activeSection === id}
            aria-controls={id}
            // Roving focus: the strip is one stop, arrows move within it.
            tabIndex={activeSection === id ? 0 : -1}
            onClick={() => selectTab(id)}
          >
            {label}
          </button>
        ))}
      </div>

      <FormError message={formError} />

      <section {...panel('settings-general')}>
        <h2>General</h2>
        <div className={styles.card}>
          <div className={styles.fieldGrid}>
            {['company_name', 'company_tagline', 'company_email', 'company_address', 'company_phone', 'company_tax_id', 'company_zelle', 'invoice_prefix', 'default_currency'].map(textField)}
            <div className={styles.field}>
              <label htmlFor="settings-default-due-days">Default Due Days</label>
              <input id="settings-default-due-days" type="number" value={form.default_due_days ?? 30} onChange={event => set('default_due_days', parseInt(event.target.value, 10) || 0)} className={styles.input} min="0" aria-invalid={Boolean(fieldErrors.default_due_days)} aria-describedby={fieldErrors.default_due_days ? 'settings-default-due-days-error' : undefined} />
              <FieldError id="settings-default-due-days-error" message={fieldErrors.default_due_days} />
            </div>
            <div className={styles.field}>
              <label htmlFor="settings-accent-color">Invoice Accent Color</label>
              <input id="settings-accent-color" type="color" value={(form.accent_color as string) ?? '#059669'} onChange={event => { clearSaveNotice(); set('accent_color', event.target.value); clearError('accent_color'); }} className={styles.colorInput} aria-invalid={Boolean(fieldErrors.accent_color)} aria-describedby={fieldErrors.accent_color ? 'settings-accent-color-error' : undefined} />
              <p className={styles.hint}>Used for accents on the public invoice page.</p>
              <FieldError id="settings-accent-color-error" message={fieldErrors.accent_color} />
            </div>
          </div>
          <div className={styles.field}>
            <label className={styles.checkboxLabel} htmlFor="settings-auto-update">
              <input
                id="settings-auto-update"
                type="checkbox"
                checked={Boolean(form.auto_update)}
                disabled={Boolean(settings?.auto_update_blocked)}
                onChange={event => { clearSaveNotice(); set('auto_update', event.target.checked ? 1 : 0); }}
              />
              <span>Keep PaySlate up to date automatically</span>
            </label>
            <p className={styles.hint}>
              {settings?.auto_update_blocked
                ? settings.auto_update_blocked
                : 'Updates install on their own, including security fixes, without waiting for someone to notice. This overrides the per-plugin switch on the Plugins screen.'}
            </p>
          </div>

          <div className={styles.field}>
            <label className={styles.checkboxLabel} htmlFor="settings-show-credit">
              <input id="settings-show-credit" type="checkbox" checked={showCredit} onChange={event => { clearSaveNotice(); setShowCredit(event.target.checked); }} />
              <span>Show a "Powered by PaySlate" link on public invoices</span>
            </label>
            <p className={styles.hint}>Off by default. Only shown when you enable it.</p>
          </div>
        </div>
      </section>

      <section {...panel('settings-payments')}>
        <h2>Payment Gateways</h2>
        <div className={styles.card}>
          <fieldset className={styles.fieldset} aria-describedby={fieldErrors.payment_gateway ? 'settings-payment-gateway-error' : undefined}>
            <legend>Active gateway</legend>
            <div className={styles.gatewayToggle}>
              {(settings?.payment_providers ?? []).map(provider => (
                <label key={provider.id} className={`${styles.gatewayBtn} ${activeGateway === provider.id ? styles.gatewayActive : ''}`}>
                  <input id={`settings-gateway-${provider.id}`} type="radio" name="payment_gateway" value={provider.id} checked={activeGateway === provider.id} onChange={() => set('payment_gateway', provider.id)} disabled={provider.status === 'invalid' || provider.status === 'unavailable'} />
                  <span>{provider.label}</span>
                </label>
              ))}
            </div>
            <FieldError id="settings-payment-gateway-error" message={fieldErrors.payment_gateway} />
          </fieldset>

          {missingGatewayFields.length > 0 && (
            <div ref={warningRef} className={styles.warning} role="alert" tabIndex={-1}>
              <strong>{activeProvider?.label ?? activeGateway} checkout is not ready.</strong>
              <span>Missing: {missingGatewayFields.join(', ')}. Public invoices will show payments as temporarily unavailable until these fields are configured.</span>
            </div>
          )}

          {activeGateway === 'stripe' && (
            <>
              <div className={styles.fieldGrid}>
              <div className={styles.field}>
                <label htmlFor="settings-stripe-publishable-key">Stripe Publishable Key</label>
                <input id="settings-stripe-publishable-key" type="text" value={form.stripe_publishable_key ?? ''} onChange={event => set('stripe_publishable_key', event.target.value)} className={styles.input} placeholder="pk_live_..." autoComplete="off" aria-invalid={Boolean(fieldErrors.stripe_publishable_key)} aria-describedby={fieldErrors.stripe_publishable_key ? 'settings-stripe-publishable-key-error' : undefined} />
                <FieldError id="settings-stripe-publishable-key-error" message={fieldErrors.stripe_publishable_key} />
              </div>
              <div className={styles.field}>
                <label htmlFor="settings-stripe-secret-key">Stripe Secret Key</label>
                <input id="settings-stripe-secret-key" type="password" value={form.stripe_secret_key ?? ''} onChange={event => set('stripe_secret_key', event.target.value)} className={styles.input} placeholder={settings?.stripe_key_set ? `sk_****${settings.stripe_key_last4} (leave blank to keep)` : 'sk_live_...'} autoComplete="off" aria-invalid={Boolean(fieldErrors.stripe_secret_key)} aria-describedby={fieldErrors.stripe_secret_key ? 'settings-stripe-secret-key-error' : undefined} />
                <FieldError id="settings-stripe-secret-key-error" message={fieldErrors.stripe_secret_key} />
              </div>
              <div className={styles.field}>
                <label htmlFor="settings-stripe-webhook-secret">Webhook Signing Secret <span className={styles.optional}>(recommended)</span></label>
                <input id="settings-stripe-webhook-secret" type="password" value={form.stripe_webhook_secret ?? ''} onChange={event => set('stripe_webhook_secret', event.target.value)} className={styles.input} placeholder={settings?.webhook_secret_set ? '✓ Saved securely — leave blank to keep' : 'whsec_...'} autoComplete="off" aria-invalid={Boolean(fieldErrors.stripe_webhook_secret)} aria-describedby={fieldErrors.stripe_webhook_secret ? 'settings-stripe-webhook-secret-error' : undefined} />
                <FieldError id="settings-stripe-webhook-secret-error" message={fieldErrors.stripe_webhook_secret} />
              </div>
              </div>
              <p className={styles.hint}>
                Webhook URL: <code>{window.payslateConfig.restUrl}webhooks/stripe</code>
                {' '}
                <a href="https://payslate.app/help/stripe-webhooks-cloudflare" target="_blank" rel="noopener noreferrer">
                  Cloudflare blocking webhooks?
                </a>
              </p>
            </>
          )}

          {activeGateway === 'square' && (
            <>
              <fieldset className={styles.fieldset}>
                <legend>Mode</legend>
                <div className={styles.gatewayToggle}>
                  {(['sandbox', 'production'] as const).map(mode => (
                    <label key={mode} className={`${styles.gatewayBtn} ${form.square_mode === mode ? styles.gatewayActive : ''}`}>
                      <input id={`settings-square-mode-${mode}`} type="radio" name="square_mode" value={mode} checked={form.square_mode === mode} onChange={() => set('square_mode', mode)} />
                      <span>{mode === 'sandbox' ? 'Sandbox' : 'Production'}</span>
                    </label>
                  ))}
                </div>
              </fieldset>
              <div className={styles.fieldGrid}>
              {[
                ['square_app_id', 'Application ID', 'text', 'sandbox-sq0idb-...'],
                ['square_location_id', 'Location ID', 'text', 'L...'],
                ['square_access_token', 'Access Token', 'password', settings?.square_token_set ? '✓ Saved securely — leave blank to keep' : 'EAAAl...'],
                ['square_webhook_secret', 'Webhook Signature Key', 'password', settings?.square_webhook_secret_set ? '✓ Saved securely — leave blank to keep' : 'Paste from Square Developer Dashboard'],
              ].map(([key, label, type, placeholder]) => (
                <div key={key} className={styles.field}>
                  <label htmlFor={fieldIds[key]}>{label}</label>
                  <input id={fieldIds[key]} type={type} value={form[key] ?? ''} onChange={event => set(key, event.target.value)} className={styles.input} placeholder={placeholder} autoComplete="off" aria-invalid={Boolean(fieldErrors[key])} aria-describedby={fieldErrors[key] ? `${fieldIds[key]}-error` : undefined} />
                  <FieldError id={`${fieldIds[key]}-error`} message={fieldErrors[key]} />
                </div>
              ))}
              </div>
              <p className={styles.hint}>
                Webhook URL: <code>{window.payslateConfig.restUrl}webhooks/square</code>
              </p>
            </>
          )}

          <div className={styles.fieldGrid}>
          {!['stripe', 'square'].includes(activeGateway) && settings?.payment_providers
            .filter(provider => provider.id === activeGateway)
            .flatMap(provider => provider.fields.map(field => {
              const key = `provider__${provider.id}__${field.key}`;
              const id = `settings-${provider.id}-${field.key.replace(/_/g, '-')}`;
              if (field.type === 'select') {
                return (
                  <div key={key} className={styles.field}>
                    <label htmlFor={id}>{field.label}</label>
                    <select id={id} value={form[key] ?? ''} onChange={event => set(key, event.target.value)} className={styles.input} required={field.required}>
                      {Object.entries(field.choices).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    </select>
                    {field.description && <p className={styles.hint}>{field.description}</p>}
                  </div>
                );
              }
              return (
                <div key={key} className={styles.field}>
                  <label htmlFor={id}>{field.label}</label>
                  <input id={id} type={field.type} value={form[key] ?? ''} onChange={event => set(key, event.target.value)} className={styles.input} required={field.required && !field.set} autoComplete="off" placeholder={field.secret && field.set ? 'Saved securely, leave blank to keep' : ''} />
                  {field.description && <p className={styles.hint}>{field.description}</p>}
                </div>
              );
            }))}
          </div>
          {!['stripe', 'square'].includes(activeGateway) && activeProvider?.webhook_url && (
            <p className={styles.hint}>Webhook URL: <code>{activeProvider.webhook_url}</code></p>
          )}
        </div>
      </section>

      {lateFees && (
        <section {...panel('settings-late-fees')}>
          <h2>Late Fees</h2>
          <LateFeeSettingsPanel
            value={lateFees}
            onChange={next => { clearSaveNotice(); setLateFeeField(''); setLateFees(next); }}
            invalidField={lateFeeField}
          />
        </section>
      )}

      <section {...panel('settings-checkout')}>
        <h2>Checkout</h2>
        <div className={styles.card}>
          <div className={styles.field}>
            <label htmlFor="settings-checkout-text">Checkout Footer Text</label>
            <input id="settings-checkout-text" type="text" value={form.checkout_text ?? ''} onChange={event => set('checkout_text', event.target.value)} className={styles.input} aria-invalid={Boolean(fieldErrors.checkout_text)} aria-describedby={fieldErrors.checkout_text ? 'settings-checkout-text-error' : undefined} />
            <FieldError id="settings-checkout-text-error" message={fieldErrors.checkout_text} />
            <p className={styles.hint}>Use %terms% and %privacy% as placeholders.</p>
          </div>
          <div className={styles.field}>
            <label htmlFor="settings-terms-url">Terms of Service URL</label>
            <input id="settings-terms-url" type="url" value={form.terms_url ?? ''} onChange={event => set('terms_url', event.target.value)} className={styles.input} aria-invalid={Boolean(fieldErrors.terms_url)} aria-describedby={`settings-terms-url-help${fieldErrors.terms_url ? ' settings-terms-url-error' : ''}`} />
            <p id="settings-terms-url-help" className={styles.help}>Allowed schemes: https, http, or mailto.</p>
            <FieldError id="settings-terms-url-error" message={fieldErrors.terms_url} />
          </div>
          <div className={styles.field}>
            <label htmlFor="settings-privacy-url">Privacy Policy URL</label>
            <input id="settings-privacy-url" type="url" value={form.privacy_url ?? ''} onChange={event => set('privacy_url', event.target.value)} className={styles.input} aria-invalid={Boolean(fieldErrors.privacy_url)} aria-describedby={`settings-privacy-url-help${fieldErrors.privacy_url ? ' settings-privacy-url-error' : ''}`} />
            <p id="settings-privacy-url-help" className={styles.help}>Allowed schemes: https, http, or mailto.</p>
            <FieldError id="settings-privacy-url-error" message={fieldErrors.privacy_url} />
          </div>
        </div>
      </section>

      <section {...panel('settings-notifications')}>
        <h2>Notifications</h2>
        <div className={styles.card}>
          <div className={styles.field}>
            <label htmlFor="settings-email-from-name">Email From Name</label>
            <input id="settings-email-from-name" type="text" value={form.email_from_name ?? ''} onChange={event => set('email_from_name', event.target.value)} className={styles.input} />
          </div>
          <div className={styles.field}>
            <label className={styles.checkboxLabel} htmlFor="settings-send-payment-receipts">
              <input id="settings-send-payment-receipts" type="checkbox" checked={Boolean(form.send_payment_receipts)} onChange={event => set('send_payment_receipts', event.target.checked ? 1 : 0)} />
              <span>Send payment receipt emails</span>
            </label>
            <p className={styles.hint}>Send customers a receipt after a payment is recorded.</p>
          </div>
          <div className={styles.field}>
            <label className={styles.checkboxLabel} htmlFor="settings-send-overdue-reminders">
              <input id="settings-send-overdue-reminders" type="checkbox" checked={Boolean(form.send_overdue_reminders)} onChange={event => set('send_overdue_reminders', event.target.checked ? 1 : 0)} />
              <span>Send overdue invoice reminders</span>
            </label>
            <p className={styles.hint}>Send customers a reminder when an invoice becomes overdue.</p>
          </div>
        </div>
      </section>

      <section {...panel('settings-improve')}>
        <h2>Help Us Improve</h2>
        <div className={styles.card}>
          <div className={styles.field}>
            <label className={styles.checkboxLabel} htmlFor="settings-signal-sharing">
              <input id="settings-signal-sharing" type="checkbox" checked={Boolean(form.signal_sharing)} onChange={event => set('signal_sharing', event.target.checked ? 1 : 0)} />
              <span>Help us improve PaySlate.</span>
            </label>
            {' '}
            <a
              href="https://github.com/signls-dev/signls/blob/main/reference/wordpress-signls-sdk-v1.md"
              target="_blank"
              rel="noreferrer noopener"
            >
              Learn about it
            </a>
          </div>
        </div>
      </section>

      <section {...panel('settings-data-removal')}>
        <h2>Data Removal</h2>
        <div className={styles.card}>
          <div className={styles.field}>
            <label className={styles.checkboxLabel} htmlFor="settings-delete-data">
              <input id="settings-delete-data" type="checkbox" checked={deleteDataOnUninstall} onChange={event => { clearSaveNotice(); setDeleteDataOnUninstall(event.target.checked); clearError('delete_data_on_uninstall'); }} aria-invalid={Boolean(fieldErrors.delete_data_on_uninstall)} aria-describedby={fieldErrors.delete_data_on_uninstall ? 'settings-delete-data-error' : undefined} />
              <span>Delete all PaySlate data when the plugin is uninstalled</span>
            </label>
            <p className={styles.hint}>This permanently removes invoices, clients, payments, and settings during uninstall.</p>
            <FieldError id="settings-delete-data-error" message={fieldErrors.delete_data_on_uninstall} />
          </div>
        </div>
      </section>

      <div className={styles.saveBar}>
        <div className={styles.statusRegion} data-settings-status aria-live="polite">
          {statusText && <strong>{statusText}</strong>}
          {isDirty && <span>Review gateway warnings before saving.</span>}
          {saveNotice === 'saved' && !isDirty && <span>Your changes were saved.</span>}
        </div>
        <ActionButton label="Save Settings" savedLabel="Saved" onClick={handleSave} disabled={!isDirty} />
      </div>
    </div>
  );
}
