import { useCallback, useEffect, useState } from 'react';
import { ActionButton } from '../components/ActionButton';
import { ErrorState, LoadingState } from '../components/PageState';
import { proUrl } from '../pro-api';
import styles from './SettingsPage.module.css';

interface LicenseStatus {
  state: 'unlicensed' | 'invalid' | 'active' | string;
  message: string;
  key: string;
  checked_at: number;
  store: string;
  reachable?: boolean;
}

async function proRequest(path: string, options: RequestInit = {}): Promise<LicenseStatus> {
  const headers: Record<string, string> = {
    'X-WP-Nonce': window.payslateConfig.nonce,
    ...((options.headers as Record<string, string>) || {}),
  };
  if (typeof options.body === 'string') headers['Content-Type'] = 'application/json';
  const response = await fetch(proUrl(path), { ...options, headers, credentials: 'same-origin' });
  const body = await response.json().catch(() => null);
  if (!response.ok && body === null) {
    throw new Error(`HTTP ${response.status}`);
  }
  // The endpoints answer with the settled licence state on success and on
  // refusal alike, so the screen always shows what the server believes.
  return body as LicenseStatus;
}

const stateLabels: Record<string, string> = {
  active: 'Active',
  invalid: 'Not valid',
  unlicensed: 'Not activated',
};

function checkedLabel(at: number): string {
  if (!at) return 'never';
  return new Date(at * 1000).toLocaleString();
}

export function LicensePage() {
  const [status, setStatus] = useState<LicenseStatus | null>(null);
  const [key, setKey] = useState('');
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [loadFailed, setLoadFailed] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setLoadFailed('');
    try {
      setStatus(await proRequest('license'));
    } catch (caught) {
      setLoadFailed(
        caught instanceof Error
          ? 'PaySlate Pro is not active on this site, so there is no licence to manage.'
          : 'Unable to read the licence.',
      );
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const run = async (action: () => Promise<LicenseStatus>, success: string) => {
    setNotice('');
    setError('');
    try {
      const next = await action();
      setStatus(next);
      if (next.state === 'active') {
        setKey('');
        setNotice(next.message || success);
      } else {
        setError(next.message || 'The licence could not be verified.');
      }
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'The licence server could not be reached.');
    }
  };

  if (loading) return <LoadingState label="Loading licence…" />;
  if (loadFailed !== '') {
    return <ErrorState title="Licence unavailable" message={loadFailed} onRetry={() => void load()} />;
  }

  const active = status?.state === 'active';

  return (
    <div className={styles.container}>
      <div className={styles.headingRow}>
        <h1 tabIndex={-1} data-page-heading>License</h1>
      </div>

      <section id="license-status" className={styles.section}>
        <h2>Status</h2>
        <div className={styles.card}>
          <div className={styles.field}>
            <label>PaySlate Pro</label>
            <p className={styles.hint}>
              <strong>{stateLabels[status?.state ?? ''] ?? 'Unknown'}</strong>
              {status?.message ? ` — ${status.message}` : ''}
            </p>
          </div>
          {active && (
            <div className={styles.field}>
              <label>Licence key</label>
              <p className={styles.hint}>
                <code>{status?.key}</code> — last checked {checkedLabel(status?.checked_at ?? 0)}
              </p>
            </div>
          )}
          <div className={styles.field}>
            <label>Store</label>
            <p className={styles.hint}>{status?.store}</p>
          </div>
        </div>
      </section>

      <section id="license-key" className={styles.section}>
        <h2>{active ? 'Manage' : 'Activate'}</h2>
        <div className={styles.card}>
          {notice !== '' && <p className={styles.hint} role="status"><strong>{notice}</strong></p>}
          {error !== '' && <p className={styles.hint} role="alert"><strong>{error}</strong></p>}

          {!active && (
            <div className={styles.field}>
              <label htmlFor="license-key-input">Licence key</label>
              <input
                id="license-key-input"
                type="text"
                className={styles.input}
                value={key}
                autoComplete="off"
                spellCheck={false}
                onChange={(event) => setKey(event.target.value)}
              />
              <p className={styles.hint}>
                The key from your PaySlate Pro order. Activating uses one seat on this site.
              </p>
            </div>
          )}

          <div className={styles.field}>
            {!active ? (
              <ActionButton
                label="Activate"
                onClick={() =>
                  run(() => proRequest('license', { method: 'POST', body: JSON.stringify({ key }) }), 'Licence activated.')
                }
                disabled={key.trim() === ''}
              />
            ) : (
              <>
                <ActionButton
                  label="Check again"
                  variant="secondary"
                  onClick={() => run(() => proRequest('license/recheck', { method: 'POST' }), 'Licence is active.')}
                />
                <ActionButton
                  label="Deactivate this site"
                  variant="danger"
                  onClick={() => run(() => proRequest('license', { method: 'DELETE' }), 'Licence deactivated.')}
                />
              </>
            )}
          </div>
        </div>
      </section>
    </div>
  );
}
