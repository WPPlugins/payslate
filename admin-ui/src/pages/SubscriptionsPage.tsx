import { useCallback, useEffect, useState } from 'react';
import { ActionButton } from '../components/ActionButton';
import { InlineError, LoadingState } from '../components/PageState';
import { RecurringSettingsPanel } from '../components/RecurringSettingsPanel';
import { proRequest } from '../pro-api';
import type { Agreement, RecurringSettings } from '../types';
import styles from './SubscriptionsPage.module.css';

const statusLabels: Record<string, string> = {
  draft: 'Draft',
  pending: 'Pending',
  trialing: 'Trial',
  active: 'Active',
  past_due: 'Past due',
  paused: 'Paused',
  pending_cancel: 'Ending',
  cancelled: 'Cancelled',
  expired: 'Finished',
};

function AgreementBadge({ status }: { status: string }) {
  return (
    <span className={`${styles.badge} ${styles[status] ?? ''}`}>
      {statusLabels[status] ?? status}
    </span>
  );
}

export function SubscriptionsPage() {
  const [agreements, setAgreements] = useState<Agreement[]>([]);
  const [settings, setSettings] = useState<RecurringSettings | null>(null);
  const [selected, setSelected] = useState<Agreement | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(0);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [list, config] = await Promise.all([
        proRequest<{ agreements: Agreement[] }>('agreements'),
        proRequest<RecurringSettings>('recurring-settings'),
      ]);
      setAgreements(list.agreements);
      setSettings(config);
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'Unable to load subscriptions.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const act = async (agreement: Agreement, action: string) => {
    setBusy(agreement.id);
    setError('');
    try {
      await proRequest(`agreements/${agreement.id}/${action}`, { method: 'POST' });
      await load();
      if (selected && selected.id === agreement.id) {
        setSelected(null);
      }
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'That action is not allowed right now.');
    } finally {
      setBusy(0);
    }
  };

  const open = async (agreement: Agreement) => {
    try {
      setSelected(await proRequest<Agreement>(`agreements/${agreement.id}`));
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'Unable to open that subscription.');
    }
  };

  if (loading) {
    return <LoadingState label="Loading subscriptions" />;
  }

  const guard = settings?.clone_guard;
  const cloneWarning = guard && (!guard.matches || guard.paused);

  return (
    <div className={styles.page}>
      <div className={styles.header}>
        <h1>Subscriptions</h1>
        <span className={styles.muted}>
          {settings?.enabled ? 'Recurring billing is on' : 'Recurring billing is off'}
        </span>
      </div>

      {cloneWarning && (
        <div className={styles.guard} role="alert">
          <strong>Automatic charging is paused</strong>
          {guard.matches
            ? 'Recurring billing was paused manually. Turn it back on in Settings once you are ready.'
            : 'This site address does not match the one that owns these subscriptions, so no customer has been charged. This normally means the site was copied or restored.'}
        </div>
      )}

      {error !== '' && <InlineError message={error} onRetry={() => void load()} />}

      {settings && (
        <RecurringSettingsPanel
          settings={settings}
          onSave={async (changes) => {
            // The endpoint answers with the stored state, so the panel shows
            // what was actually saved rather than what was typed.
            const saved = await proRequest<RecurringSettings>('recurring-settings', {
              method: 'PUT',
              body: JSON.stringify(changes),
            });
            setSettings(saved);
            return saved;
          }}
        />
      )}

      {agreements.length === 0 ? (
        <p className={styles.muted}>No subscriptions yet.</p>
      ) : (
        <div className={styles.scroller}>
          <table className={styles.table}>
            <thead>
              <tr>
                <th scope="col">Customer</th>
                <th scope="col">Billing</th>
                <th scope="col">Status</th>
                <th scope="col">Next payment</th>
                <th scope="col" className={styles.numeric}>Amount</th>
                <th scope="col">Payment method</th>
                <th scope="col">Actions</th>
              </tr>
            </thead>
            <tbody>
              {agreements.map((agreement) => (
                <tr key={agreement.id}>
                  <td>
                    <button type="button" className="link" onClick={() => void open(agreement)}>
                      {agreement.client_name || `Client #${agreement.client_id}`}
                    </button>
                  </td>
                  <td>
                    {agreement.schedule_label}
                    <div className={styles.muted}>
                      {agreement.collection_method === 'automatic' ? 'Charged automatically' : 'Invoice emailed'}
                    </div>
                  </td>
                  <td><AgreementBadge status={agreement.status} /></td>
                  <td>{agreement.next_payment_at ? agreement.next_payment_at.slice(0, 10) : '—'}</td>
                  <td className={styles.numeric}>
                    {agreement.currency} {agreement.amount}
                  </td>
                  <td>{agreement.payment_method_label || <span className={styles.muted}>Not saved</span>}</td>
                  <td>
                    <div className={styles.actions}>
                      {agreement.status === 'active' && (
                        <ActionButton
                          label="Pause"
                          variant="secondary"
                          onClick={() => act(agreement, 'pause')}
                          disabled={busy === agreement.id}
                        />
                      )}
                      {agreement.status === 'paused' && (
                        <ActionButton
                          label="Resume"
                          variant="secondary"
                          onClick={() => act(agreement, 'resume')}
                          disabled={busy === agreement.id}
                        />
                      )}
                      {agreement.status !== 'cancelled' && agreement.status !== 'expired' && (
                        <ActionButton
                          label="Cancel"
                          variant="danger"
                          onClick={() => act(agreement, 'cancel')}
                          disabled={busy === agreement.id}
                        />
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {selected && (
        <div className={styles.detail}>
          <div className={styles.header}>
            <h2>{selected.client_name || `Client #${selected.client_id}`}</h2>
            <ActionButton
              label="Close"
              variant="secondary"
              onClick={async () => {
                setSelected(null);
              }}
            />
          </div>
          <div className={styles.row}><span>Billing</span><strong>{selected.schedule_label}</strong></div>
          <div className={styles.row}><span>Status</span><AgreementBadge status={selected.status} /></div>
          <div className={styles.row}>
            <span>Next payment</span>
            <strong>{selected.next_payment_at ? selected.next_payment_at.slice(0, 10) : '—'}</strong>
          </div>
          <div className={styles.row}>
            <span>Payment method</span>
            <strong>{selected.payment_method_label || 'Not saved'}</strong>
          </div>
          {selected.failure_count > 0 && (
            <div className={styles.row}>
              <span>Failed attempts</span>
              <strong>{selected.failure_count}</strong>
            </div>
          )}
          <h3>Renewal history</h3>
          {selected.invoices && selected.invoices.length > 0 ? (
            <div className={styles.scroller}>
              <table className={styles.table}>
                <thead>
                  <tr>
                    <th scope="col">#</th>
                    <th scope="col">Invoice</th>
                    <th scope="col">Period</th>
                    <th scope="col">Status</th>
                  </tr>
                </thead>
                <tbody>
                  {selected.invoices.map((invoice) => (
                    <tr key={invoice.id}>
                      <td>{invoice.renewal_sequence}</td>
                      <td>{invoice.invoice_number}</td>
                      <td>{invoice.billing_period_start} to {invoice.billing_period_end}</td>
                      <td>{invoice.status}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className={styles.muted}>No renewals yet.</p>
          )}
        </div>
      )}
    </div>
  );
}
