import type { LateFeeSettings } from '../types';
import styles from '../pages/SettingsPage.module.css';

/**
 * The server rejects a bad field rather than coercing it, so each code it can
 * return is mapped to the control the operator has to fix.
 */
export const lateFeeErrorFields: Record<string, string> = {
  invalid_enabled: 'enabled',
  invalid_late_fee_basis: 'late_fee_basis',
  invalid_late_fee_amount: 'late_fee_amount',
  invalid_late_fee_grace_days: 'late_fee_grace_days',
  invalid_late_fee_recurrence: 'late_fee_recurrence',
  invalid_late_fee_max_count: 'late_fee_max_count',
  invalid_late_fee_label: 'late_fee_label',
};

function nextRunLabel(at: number): string {
  if (!at) return 'not scheduled';
  // Seconds are noise on a daily job.
  return new Date(at * 1000).toLocaleString(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short',
  });
}

export interface LateFeeSettingsPanelProps {
  value: LateFeeSettings;
  onChange: (next: LateFeeSettings) => void;
  /** Field the server refused, so the control can be marked. */
  invalidField: string;
}

export function LateFeeSettingsPanel({ value, onChange, invalidField }: LateFeeSettingsPanelProps) {
  const set = <K extends keyof LateFeeSettings>(key: K, next: LateFeeSettings[K]) => {
    onChange({ ...value, [key]: next });
  };

  const percent = value.late_fee_basis === 'percent';

  return (
    <div className={styles.card}>
      <div className={styles.field}>
        <label className={styles.checkboxLabel} htmlFor="late-fee-enabled">
          <input
            id="late-fee-enabled"
            type="checkbox"
            checked={value.enabled}
            onChange={event => set('enabled', event.target.checked)}
          />
          <span>Charge a fee on overdue invoices</span>
        </label>
        <p className={styles.hint}>
          A fee is only added to an invoice that is past its due date and still owes money.
          PaySlate checks once a day, next on {nextRunLabel(value.next_run)}.
        </p>
      </div>

      <div className={styles.fieldGrid}>
        <div className={styles.field}>
          <label htmlFor="late-fee-basis">Fee type</label>
          <select
            id="late-fee-basis"
            className={styles.input}
            value={value.late_fee_basis}
            aria-invalid={invalidField === 'late_fee_basis'}
            onChange={event => set('late_fee_basis', event.target.value as LateFeeSettings['late_fee_basis'])}
          >
            <option value="percent">Percentage of the outstanding balance</option>
            <option value="flat">Flat amount</option>
          </select>
        </div>

        <div className={styles.field}>
          <label htmlFor="late-fee-amount">{percent ? 'Percentage (%)' : 'Flat amount'}</label>
          <input
            id="late-fee-amount"
            type="number"
            className={styles.input}
            min="0"
            max={percent ? 100 : 100000}
            step="0.01"
            value={value.late_fee_amount}
            aria-invalid={invalidField === 'late_fee_amount'}
            onChange={event => set('late_fee_amount', event.target.value)}
          />
          <p className={styles.hint}>
            {percent
              ? 'Applied to whatever is still unpaid, rounded down to the cent.'
              : 'The same amount each time, in the invoice currency.'}
          </p>
        </div>

        <div className={styles.field}>
          <label htmlFor="late-fee-grace-days">Grace period (days)</label>
          <input
            id="late-fee-grace-days"
            type="number"
            className={styles.input}
            min="0"
            max="365"
            step="1"
            value={value.late_fee_grace_days}
            aria-invalid={invalidField === 'late_fee_grace_days'}
            onChange={event => set('late_fee_grace_days', Number(event.target.value))}
          />
          <p className={styles.hint}>How long after the due date before the first fee.</p>
        </div>

        <div className={styles.field}>
          <label htmlFor="late-fee-recurrence">How often</label>
          <select
            id="late-fee-recurrence"
            className={styles.input}
            value={value.late_fee_recurrence}
            aria-invalid={invalidField === 'late_fee_recurrence'}
            onChange={event => set('late_fee_recurrence', event.target.value as LateFeeSettings['late_fee_recurrence'])}
          >
            <option value="once">Once per invoice</option>
            <option value="monthly">Every month it stays unpaid</option>
          </select>
        </div>

        {value.late_fee_recurrence === 'monthly' && (
          <div className={styles.field}>
            <label htmlFor="late-fee-max-count">Maximum charges per invoice</label>
            <input
              id="late-fee-max-count"
              type="number"
              className={styles.input}
              min="1"
              max="60"
              step="1"
              value={value.late_fee_max_count}
              aria-invalid={invalidField === 'late_fee_max_count'}
              onChange={event => set('late_fee_max_count', Number(event.target.value))}
            />
            <p className={styles.hint}>A single invoice is never charged more times than this.</p>
          </div>
        )}

        <div className={styles.field}>
          <label htmlFor="late-fee-label">Invoice line label</label>
          <input
            id="late-fee-label"
            type="text"
            className={styles.input}
            maxLength={80}
            value={value.late_fee_label}
            aria-invalid={invalidField === 'late_fee_label'}
            onChange={event => set('late_fee_label', event.target.value)}
          />
          <p className={styles.hint}>What the customer sees on the invoice.</p>
        </div>
      </div>
    </div>
  );
}
