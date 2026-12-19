import type { InvoiceStatus } from '../types';
import styles from './StatusBadge.module.css';

const labels: Record<InvoiceStatus, string> = {
  draft: 'Draft',
  sent: 'Sent',
  viewed: 'Viewed',
  partial: 'Partial',
  paid: 'Paid',
  overdue: 'Overdue',
  cancelled: 'Cancelled',
};

export function StatusBadge({ status }: { status: InvoiceStatus }) {
  return (
    <span className={`${styles.badge} ${styles[status] ?? ''}`}>
      {labels[status]}
    </span>
  );
}
