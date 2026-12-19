import { useCallback, useEffect, useMemo, useState } from 'react';
import { ActionButton } from '../components/ActionButton';
import { ErrorState, LoadingState } from '../components/PageState';
import { proRequest, proUrl } from '../pro-api';
import type { ExportCatalogue } from '../types';
import styles from './SettingsPage.module.css';

const datasetLabels: Record<string, string> = {
  invoices: 'Invoices',
  payments: 'Payments',
};

function isoDate(at: Date): string {
  return at.toISOString().slice(0, 10);
}

/** The server's own default window, so an untouched form matches it. */
function defaultRange(): { from: string; to: string } {
  const now = new Date();
  const year = new Date(now);
  year.setFullYear(year.getFullYear() - 1);
  return { from: isoDate(year), to: isoDate(now) };
}

/**
 * The filename the server chose. It encodes the profile, dataset and range, so
 * a saved file is still identifiable months later.
 */
function filenameFrom(disposition: string | null, fallback: string): string {
  const match = disposition?.match(/filename="?([^";]+)"?/i);
  return match ? match[1] : fallback;
}

export function ExportsPage() {
  const [catalogue, setCatalogue] = useState<ExportCatalogue | null>(null);
  const [profile, setProfile] = useState('');
  const [dataset, setDataset] = useState('');
  const [range, setRange] = useState(defaultRange);
  const [loading, setLoading] = useState(true);
  const [loadFailed, setLoadFailed] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setLoadFailed('');
    try {
      const loaded = await proRequest<ExportCatalogue>('exports');
      setCatalogue(loaded);
      const first = loaded.profiles[0];
      if (first) {
        setProfile(first.id);
        setDataset(first.datasets[0] ?? '');
      }
    } catch {
      setLoadFailed('PaySlate Pro is not active on this site, so there is nothing to export.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const selected = useMemo(
    () => catalogue?.profiles.find(candidate => candidate.id === profile) ?? null,
    [catalogue, profile],
  );

  const chooseProfile = (id: string) => {
    setProfile(id);
    setError('');
    // A format that cannot lay out the current dataset would fail on download,
    // so move to one it does support.
    const next = catalogue?.profiles.find(candidate => candidate.id === id);
    if (next && !next.datasets.includes(dataset)) {
      setDataset(next.datasets[0] ?? '');
    }
  };

  const rangeValid = range.from !== '' && range.to !== '' && range.from <= range.to;

  const download = async () => {
    setBusy(true);
    setError('');
    try {
      const query = new URLSearchParams({
        profile,
        dataset,
        from: range.from,
        to: range.to,
        _wpnonce: window.payslateConfig.nonce,
      });
      // Fetched rather than navigated to, so a refusal surfaces on this screen
      // instead of replacing it with a page of JSON.
      const response = await fetch(`${proUrl('exports/download')}?${query.toString()}`, {
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': window.payslateConfig.nonce },
      });
      if (!response.ok) {
        const body = await response.json().catch(() => null);
        throw new Error(body?.message || body?.code || `HTTP ${response.status}`);
      }

      const blob = await response.blob();
      const href = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = href;
      link.download = filenameFrom(
        response.headers.get('Content-Disposition'),
        `payslate-${dataset}-${range.from}-${range.to}.csv`,
      );
      document.body.appendChild(link);
      link.click();
      link.remove();
      URL.revokeObjectURL(href);
    } catch (caught) {
      setError(caught instanceof Error ? caught.message : 'The export could not be generated.');
    } finally {
      setBusy(false);
    }
  };

  if (loading) return <LoadingState label="Loading export formats…" />;
  if (loadFailed !== '') {
    return <ErrorState title="Exports unavailable" message={loadFailed} onRetry={() => void load()} />;
  }

  return (
    <div className={styles.container}>
      <div className={styles.headingRow}>
        <h1 tabIndex={-1} data-page-heading>Exports</h1>
      </div>

      <section id="exports-download" className={styles.section}>
        <h2>Accounting export</h2>
        <div className={styles.card}>
          {error !== '' && <p className={styles.hint} role="alert"><strong>{error}</strong></p>}

          <div className={styles.field}>
            <label htmlFor="export-profile">Format</label>
            <select
              id="export-profile"
              className={styles.input}
              value={profile}
              onChange={event => chooseProfile(event.target.value)}
            >
              {catalogue?.profiles.map(option => (
                <option key={option.id} value={option.id}>{option.label}</option>
              ))}
            </select>
          </div>

          <div className={styles.field}>
            <label htmlFor="export-dataset">Records</label>
            <select
              id="export-dataset"
              className={styles.input}
              value={dataset}
              onChange={event => { setDataset(event.target.value); setError(''); }}
            >
              {(selected?.datasets ?? []).map(option => (
                <option key={option} value={option}>{datasetLabels[option] ?? option}</option>
              ))}
            </select>
          </div>

          <div className={styles.field}>
            <label htmlFor="export-from">From</label>
            <input
              id="export-from"
              type="date"
              className={styles.input}
              value={range.from}
              max={range.to || undefined}
              onChange={event => { setRange(current => ({ ...current, from: event.target.value })); setError(''); }}
            />
          </div>

          <div className={styles.field}>
            <label htmlFor="export-to">To</label>
            <input
              id="export-to"
              type="date"
              className={styles.input}
              value={range.to}
              min={range.from || undefined}
              onChange={event => { setRange(current => ({ ...current, to: event.target.value })); setError(''); }}
            />
            {!rangeValid && <p className={styles.hint}>The start date has to fall on or before the end date.</p>}
          </div>

          <div className={styles.field}>
            <ActionButton
              label={busy ? 'Preparing…' : 'Download CSV'}
              onClick={download}
              disabled={busy || profile === '' || dataset === '' || !rangeValid}
            />
            <p className={styles.hint}>
              The file is generated on request and streamed straight to you. Nothing is written to
              your uploads folder, so an export never becomes a public URL.
            </p>
          </div>
        </div>
      </section>
    </div>
  );
}
