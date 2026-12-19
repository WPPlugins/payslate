import { useState, useCallback } from 'react';
import { Link } from 'react-router-dom';
import { useClients, useDeleteClient } from '../hooks/useClients';
import { useRowDelete } from '../hooks/useRowDelete';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { Cell, RowActions } from '../components/DeleteRow';
import { ErrorState, LoadingState } from '../components/PageState';
import styles from './ClientList.module.css';

export function ClientList() {
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [deleteTarget, setDeleteTarget] = useState<{ id: number; name: string } | null>(null);
  const [errorMsg, setErrorMsg] = useState<string | null>(null);

  const { data, isLoading, isError, error, refetch } = useClients({ search, page, per_page: 20 });
  const deleteMut = useDeleteClient();

  const doDelete = useCallback((id: number) => {
    deleteMut.mutate(id, {
      onError: (err) => setErrorMsg(err.message),
    });
  }, [deleteMut]);

  const { trigger: animateDelete, rowClassName } = useRowDelete(doDelete);

  const handleDelete = (id: number, name: string) => {
    setDeleteTarget({ id, name });
  };

  const confirmDelete = () => {
    if (!deleteTarget) return;
    setDeleteTarget(null);
    animateDelete(deleteTarget.id);
  };

  if (isLoading && !data) return <LoadingState label="Loading clients…" />;
  if (isError && !data) return <ErrorState title="Clients could not be loaded" message={error instanceof Error ? error.message : 'Please try again.'} onRetry={() => { void refetch(); }} />;

  return (
    <div>
      <div className={styles.header}>
        <h1 tabIndex={-1} data-page-heading>Clients</h1>
        <Link to="/clients/new" className={styles.createBtn}>Add Client</Link>
      </div>

      <div className={styles.toolbar}>
        <label className={styles.srOnly} htmlFor="client-search">Search clients</label>
        <input
          id="client-search"
          type="text"
          placeholder="Search clients…"
          value={search}
          onChange={(e) => { setSearch(e.target.value); setPage(1); }}
          className={styles.search}
        />
      </div>

      {isLoading ? (
        <p className={styles.loading}>Loading…</p>
      ) : (
        <>
          <table className={styles.table}>
            <thead>
              <tr>
                <th>Name</th>
                <th>Company</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Payments</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {data?.items.map((c) => (
                <tr key={c.id} className={rowClassName(c.id)}>
                  <td data-label="Name">
                    <Cell>
                      <Link to={`/clients/${c.id}`} className={styles.link}>{c.name}</Link>
                      {c.invoice_count > 0 && (
                        <span className={styles.badge}>{c.invoice_count}</span>
                      )}
                    </Cell>
                  </td>
                  <td data-label="Company"><Cell>{c.company || '—'}</Cell></td>
                  <td data-label="Email"><Cell>{c.email || '—'}</Cell></td>
                  <td data-label="Phone"><Cell>{c.phone || '—'}</Cell></td>
                  <td data-label="Payments"><Cell><span className={c.payment_count > 0 ? styles.payCount : styles.muted}>{c.payment_count > 0 ? c.payment_count : '—'}</span></Cell></td>
                  <td className={styles.rowActions}><Cell><RowActions menuLabel={`More actions for client ${c.name}`} deleteLabel={`Delete client ${c.name}`} onDelete={() => handleDelete(c.id, c.name)} /></Cell></td>
                </tr>
              ))}
              {data?.items.length === 0 && (
                <tr><td colSpan={6} className={styles.empty}>No clients found.</td></tr>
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
          title="Delete client"
          message={`Are you sure you want to delete "${deleteTarget.name}"? This action cannot be undone.`}
          confirmLabel="Delete"
          onConfirm={confirmDelete}
          onCancel={() => setDeleteTarget(null)}
        />
      )}

      {errorMsg && (
        <ConfirmDialog
          title="Cannot delete client"
          message={errorMsg}
          onCancel={() => setErrorMsg(null)}
        />
      )}
    </div>
  );
}
