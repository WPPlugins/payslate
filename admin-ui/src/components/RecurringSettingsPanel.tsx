import { useState } from 'react';
import { ActionButton } from './ActionButton';
import type { DunningRule, RecurringSettings } from '../types';
import styles from './SettingsPanel.module.css';

const MAX_RULES = 10;
const MAX_HOURS = 720;

/**
 * The server rejects a bad field rather than coercing it, so each code it can
 * return is mapped to the control the operator has to fix.
 */
const errorFields: Record<string, string> = {
  invalid_enabled: 'enabled',
  invalid_dunning_rules: 'dunning_rules',
  invalid_terminal_status: 'dunning_terminal',
  invalid_pre_dunning_days: 'pre_dunning_days',
  invalid_trial_policy: 'trial_policy',
  invalid_paused: 'paused',
};

const errorMessages: Record<string, string> = {
  enabled: 'Recurring billing could not be switched. Reload and try again.',
  dunning_rules: `Each retry needs a delay between 1 and ${MAX_HOURS} hours.`,
  dunning_terminal: 'Choose what happens after the last retry.',
  pre_dunning_days: 'Enter a whole number of days between 0 and 90.',
  trial_policy: 'Choose how a trial affects the first billing period.',
  paused: 'Automatic charging could not be switched. Reload and try again.',
};

function ruleKey(index: number): string {
  return `dunning-rule-${index}`;
}

export interface RecurringSettingsPanelProps {
  settings: RecurringSettings;
  /** Sends the changed fields and resolves with the server's own read-back. */
  onSave: (changes: Record<string, unknown>) => Promise<RecurringSettings>;
}

export function RecurringSettingsPanel({ settings, onSave }: RecurringSettingsPanelProps) {
  const [form, setForm] = useState<RecurringSettings>(settings);
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState('');
  const [failed, setFailed] = useState('');
  const [field, setField] = useState('');

  const guard = form.clone_guard;
  const set = <K extends keyof RecurringSettings>(key: K, value: RecurringSettings[K]) => {
    setForm((current) => ({ ...current, [key]: value }));
    setNotice('');
    setFailed('');
    setField('');
  };

  const setRule = (index: number, patch: Partial<DunningRule>) => {
    set(
      'dunning_rules',
      form.dunning_rules.map((rule, position) => (position === index ? { ...rule, ...patch } : rule)),
    );
  };

  const addRule = () => {
    if (form.dunning_rules.length >= MAX_RULES) return;
    const last = form.dunning_rules[form.dunning_rules.length - 1];
    set('dunning_rules', [
      ...form.dunning_rules,
      { after_hours: Math.min(MAX_HOURS, (last?.after_hours ?? 12) * 2), notify_customer: false, status: 'past_due' },
    ]);
  };

  const removeRule = (index: number) => {
    if (form.dunning_rules.length <= 1) return;
    set('dunning_rules', form.dunning_rules.filter((_, position) => position !== index));
  };

  const save = async () => {
    setSaving(true);
    setNotice('');
    setFailed('');
    setField('');
    try {
      const saved = await onSave({
        enabled: form.enabled,
        dunning_rules: form.dunning_rules,
        dunning_terminal: form.dunning_terminal,
        pre_dunning_days: form.pre_dunning_days,
        trial_policy: form.trial_policy,
        paused: guard.paused,
      });
      // Show what was actually stored, not what was typed.
      setForm(saved);
      setNotice('Saved.');
    } catch (caught) {
      const failure = caught as Error & { code?: string };
      const target = errorFields[failure.code ?? ''] ?? '';
      setField(target);
      // Prefer the server's own wording: it knows which bound was broken.
      setFailed(
        failure.message ||
          (target !== '' ? errorMessages[target] : '') ||
          'Those settings were not saved. Nothing was changed.',
      );
    } finally {
      setSaving(false);
    }
  };

  return (
    <section className={styles.panel} aria-labelledby="recurring-settings-heading">
      <div className={styles.header}>
        <h2 id="recurring-settings-heading">Recurring billing settings</h2>
        {notice !== '' && <span className={styles.saved} role="status">{notice}</span>}
      </div>

      {failed !== '' && (
        <p className={styles.error} role="alert">
          {failed}
        </p>
      )}

      <div className={styles.grid}>
        <div className={styles.field}>
          <label className={styles.checkboxLabel} htmlFor="recurring-enabled">
            <input
              id="recurring-enabled"
              type="checkbox"
              checked={form.enabled}
              onChange={(event) => set('enabled', event.target.checked)}
            />
            <span>Renew subscriptions automatically</span>
          </label>
          <p className={styles.hint}>
            When this is off, no subscription is renewed and no customer is charged. Existing
            subscriptions keep their schedule and resume when you switch it back on.
          </p>
        </div>

        <div className={styles.field}>
          <label htmlFor="recurring-trial-policy">When a subscription has a trial</label>
          <select
            id="recurring-trial-policy"
            value={form.trial_policy}
            aria-invalid={field === 'trial_policy'}
            onChange={(event) => set('trial_policy', event.target.value as RecurringSettings['trial_policy'])}
          >
            <option value="extend">Start billing after the trial ends</option>
            <option value="concurrent">Bill from the start date, trial runs alongside</option>
          </select>
        </div>

        <div className={styles.field}>
          <label htmlFor="recurring-pre-dunning">Warn the customer this many days before a renewal</label>
          <input
            id="recurring-pre-dunning"
            type="number"
            min={0}
            max={90}
            step={1}
            value={form.pre_dunning_days}
            aria-invalid={field === 'pre_dunning_days'}
            onChange={(event) => set('pre_dunning_days', Number(event.target.value))}
          />
          <p className={styles.hint}>Set to 0 to send no advance notice.</p>
        </div>

        <div className={styles.field}>
          <label htmlFor="recurring-terminal">After the last retry fails</label>
          <select
            id="recurring-terminal"
            value={form.dunning_terminal}
            aria-invalid={field === 'dunning_terminal'}
            onChange={(event) =>
              set('dunning_terminal', event.target.value as RecurringSettings['dunning_terminal'])
            }
          >
            <option value="cancelled">Cancel the subscription</option>
            <option value="expired">Mark the subscription finished</option>
          </select>
        </div>
      </div>

      <h3>Retry a failed payment</h3>
      <p className={styles.hint}>
        Each row is one retry, counted in hours from the moment the payment first failed. Up to{' '}
        {MAX_RULES} retries.
      </p>
      <div className={styles.scroller}>
        <table className={styles.table} aria-invalid={field === 'dunning_rules'}>
          <thead>
            <tr>
              <th scope="col">Retry</th>
              <th scope="col">Hours after the failure</th>
              <th scope="col">Email the customer</th>
              <th scope="col">Status while retrying</th>
              <th scope="col"><span className={styles.visuallyHidden}>Remove</span></th>
            </tr>
          </thead>
          <tbody>
            {form.dunning_rules.map((rule, index) => (
              <tr key={ruleKey(index)}>
                <td>{index + 1}</td>
                <td>
                  <input
                    type="number"
                    min={1}
                    max={MAX_HOURS}
                    step={1}
                    aria-label={`Hours before retry ${index + 1}`}
                    value={rule.after_hours}
                    onChange={(event) => setRule(index, { after_hours: Number(event.target.value) })}
                  />
                </td>
                <td>
                  <input
                    type="checkbox"
                    aria-label={`Email the customer on retry ${index + 1}`}
                    checked={rule.notify_customer}
                    onChange={(event) => setRule(index, { notify_customer: event.target.checked })}
                  />
                </td>
                <td>
                  <select
                    aria-label={`Status during retry ${index + 1}`}
                    value={rule.status}
                    onChange={(event) => setRule(index, { status: event.target.value })}
                  >
                    <option value="past_due">Past due</option>
                    <option value="active">Active</option>
                  </select>
                </td>
                <td>
                  <ActionButton
                    label="Remove"
                    variant="secondary"
                    disabled={form.dunning_rules.length <= 1}
                    onClick={async () => removeRule(index)}
                  />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <ActionButton
        label="Add a retry"
        variant="secondary"
        disabled={form.dunning_rules.length >= MAX_RULES}
        onClick={async () => addRule()}
      />

      <h3>Copied-site protection</h3>
      <div className={`${styles.guard} ${guard.matches ? '' : styles.guardAlert}`}>
        <p>
          {guard.matches
            ? 'This site is the one that owns these subscriptions.'
            : 'This site address does not match the one that owns these subscriptions. Automatic charging is held until you confirm, so nobody has been charged twice.'}
        </p>
        <dl className={styles.fingerprints}>
          <div>
            <dt>Site that owns them</dt>
            <dd><code>{guard.recorded || 'not recorded yet'}</code></dd>
          </div>
          <div>
            <dt>This site</dt>
            <dd><code>{guard.current}</code></dd>
          </div>
        </dl>
        <label className={styles.checkboxLabel} htmlFor="recurring-paused">
          <input
            id="recurring-paused"
            type="checkbox"
            checked={guard.paused}
            aria-invalid={field === 'paused'}
            onChange={(event) =>
              set('clone_guard', { ...guard, paused: event.target.checked })
            }
          />
          <span>Hold all automatic charging</span>
        </label>
        <p className={styles.hint}>
          Clearing this tells PaySlate that this copy of the site is the real one, and charging
          resumes from here. Do not clear it on a staging or backup copy.
        </p>
      </div>

      <div className={styles.footer}>
        <ActionButton label={saving ? 'Saving…' : 'Save settings'} onClick={save} disabled={saving} />
      </div>
    </section>
  );
}
