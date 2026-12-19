import { useState, useCallback } from 'react';
import { Link } from 'react-router-dom';
import { useInvoices, useInvoiceStats, useDeleteInvoice } from '../hooks/useInvoices';
import { useRowDelete } from '../hooks/useRowDelete';
import { StatusBadge } from '../components/StatusBadge';
import { StatCard } from '../components/StatCard';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { Cell, RowActions } from '../components/DeleteRow';
import { ErrorState, InlineError, LoadingState } from '../components/PageState';
import type { InvoiceStatus } from '../types';
import styles from './InvoiceList.module.css';

const fmt = (amount: string, currency: string) =>
  `${currency} ${parseFloat(amount).toLocaleString(undefined, { minimumFractionDigits: 2 })}`;

export function InvoiceList() {
  const [status, setStatus] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [deleteTarget, setDeleteTarget] = useState<{ id: number; num: string } | null>(null);
  const [deleteError, setDeleteError] = useState('');

  const { data: stats, isError: statsError, refetch: refetchStats } = useInvoiceStats();
  const { data, isLoading, isError, error, refetch } = useInvoices({ status, search, page, per_page: 20 });
  const deleteMutation = useDeleteInvoice();

  const currency = window.payslateConfig.currency;

  const doDelete = useCallback((id: number) => {
    deleteMutation.mutate(id, { onError: (deleteFailure) => setDeleteError(deleteFailure.message) });
  }, [deleteMutation]);

  const { trigger: animateDelete, rowClassName } = useRowDelete(doDelete);

  const handleDelete = (id: number, num: string) => {
    setDeleteTarget({ id, num });
  };

  const confirmDelete = () => {
    if (!deleteTarget) return;
    setDeleteTarget(null);
    animateDelete(deleteTarget.id);
  };

  if (isLoading && !data) return <LoadingState label="Loading invoices…" />;
  if (isError && !data) return <ErrorState title="Invoices could not be loaded" message={error instanceof Error ? error.message : 'Please try again.'} onRetry={() => { void refetch(); }} />;

  return (
    <div>
      <div className={styles.header}>
        <h1 tabIndex={-1} data-page-heading>Invoices</h1>
        <Link to="/invoices/new" className={styles.createBtn}>Create Invoice</Link>
      </div>

      {stats && (
        <div className={styles.stats}>
          <StatCard label="Total Revenue" value={fmt(stats.total_revenue, currency)} />
          <StatCard label="Outstanding" value={fmt(stats.outstanding, currency)} sub={`${stats.sent_count} sent`} />
          <StatCard label="Overdue" value={fmt(stats.overdue, currency)} sub={`${stats.overdue_count} invoices`} />
          <StatCard label="Draft" value={String(stats.draft_count)} />
        </div>
      )}
      {statsError && <InlineError message="Invoice totals could not be loaded." onRetry={() => { void refetchStats(); }} />}

      <div className={styles.toolbar}>
        <label className={styles.srOnly} htmlFor="invoice-search">Search invoices</label>
        <input
          id="invoice-search"
          type="text"
          placeholder="Search invoices…"
          value={search}
          onChange={(e) => { setSearch(e.target.value); setPage(1); }}
          className={styles.search}
        />
        <label className={styles.srOnly} htmlFor="invoice-status-filter">Filter invoices by status</label>
        <select id="invoice-status-filter" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }} className={styles.filter}>
          <option value="">All Statuses</option>
          <option value="draft">Draft</option>
          <option value="sent">Sent</option>
          <option value="viewed">Viewed</option>
          <option value="partial">Partial</option>
          <option value="paid">Paid</option>
          <option value="overdue">Overdue</option>
          <option value="cancelled">Cancelled</option>
        </select>
      </div>

      {isLoading ? (
        <p className={styles.loading}>Loading…</p>
      ) : (
        <>
          <table className={styles.table}>
            <thead>
              <tr>
                <th>Invoice #</th>
                <th>Client</th>
                <th>Total</th>
                <th>Status</th>
                <th>Payments</th>
                <th>Due Date</th>
                <th>Created</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {data?.items.map((inv) => (
                <tr key={inv.id} className={rowClassName(inv.id)}>
                  <td data-label="Invoice"><Cell><Link to={`/invoices/${inv.id}`} className={styles.link}>{inv.invoice_number}</Link></Cell></td>
                  <td data-label="Client"><Cell>
                    {inv.client_name || '—'}
                    {inv.client_invoice_count > 0 && (
                      <span className={styles.badge}>{inv.client_invoice_count}</span>
                    )}
                  </Cell></td>
                  <td data-label="Total"><Cell>{fmt(inv.total, inv.currency)}</Cell></td>
                  <td data-label="Status"><Cell><StatusBadge status={inv.status as InvoiceStatus} /></Cell></td>
                  <td data-label="Payments"><Cell><span className={inv.payment_count > 0 ? styles.payCount : styles.muted}>{inv.payment_count > 0 ? inv.payment_count : '—'}</span></Cell></td>
                  <td data-label="Due date"><Cell>{inv.due_date || '—'}</Cell></td>
                  <td data-label="Created"><Cell>{inv.created_at?.split(' ')[0] || '—'}</Cell></td>
                  <td className={styles.rowActions}><Cell><RowActions menuLabel={`More actions for invoice ${inv.invoice_number}`} deleteLabel={`Delete invoice ${inv.invoice_number}`} onDelete={() => handleDelete(inv.id, inv.invoice_number)} /></Cell></td>
                </tr>
              ))}
              {data?.items.length === 0 && (
                <tr><td colSpan={8} className={styles.empty}>No invoices found.</td></tr>
              )}
            </tbody>
          </table>

          {data && data.pages > 1 && (
            <div className={styles.pagination}>
              <button disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
              <span>Page {page} of {data.pages}</span>
              <button disabled={page >= data.pages} onClick={() => setPage(page + 1)}>Next</button>
            </div>
          )}
        </>
      )}

      {deleteTarget && (
        <ConfirmDialog
          title="Delete invoice"
          message={`Are you sure you want to delete invoice ${deleteTarget.num}? This action cannot be undone.`}
          confirmLabel="Delete"
          onConfirm={confirmDelete}
          onCancel={() => setDeleteTarget(null)}
        />
      )}
      {deleteError && (
        <ConfirmDialog title="Invoice could not be deleted" message={deleteError} onCancel={() => setDeleteError('')} variant="info" />
      )}
    </div>
  );
}
