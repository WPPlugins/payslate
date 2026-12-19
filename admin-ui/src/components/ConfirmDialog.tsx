import { useEffect, useRef } from 'react';
import styles from './ConfirmDialog.module.css';

interface ConfirmDialogProps {
  title: string;
  message: string;
  confirmLabel?: string;
  onConfirm?: () => void;
  onCancel: () => void;
  variant?: 'danger' | 'info';
}

export function ConfirmDialog({
  title,
  message,
  confirmLabel = 'Delete',
  onConfirm,
  onCancel,
  variant = 'danger',
}: ConfirmDialogProps) {
  const actionRef = useRef<HTMLButtonElement>(null);
  const titleId = `payslate-dialog-${title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-title`;
  const messageId = `${titleId}-message`;

  useEffect(() => {
    actionRef.current?.focus();

    const handleKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onCancel();
    };
    document.addEventListener('keydown', handleKey);
    return () => document.removeEventListener('keydown', handleKey);
  }, [onCancel]);

  return (
    <div className={styles.backdrop} onClick={onCancel}>
      <div className={styles.dialog} role="dialog" aria-modal="true" aria-labelledby={titleId} aria-describedby={messageId} onClick={(e) => e.stopPropagation()}>
        <h2 id={titleId} className={styles.title}>{title}</h2>
        <p id={messageId} className={styles.message}>{message}</p>
        <div className={styles.actions}>
          {onConfirm ? (
            <>
              <button type="button" className={styles.cancelBtn} onClick={onCancel}>Cancel</button>
              <button
                className={variant === 'danger' ? styles.confirmBtn : styles.infoBtn}
                type="button"
                ref={actionRef}
                onClick={onConfirm}
              >
                {confirmLabel}
              </button>
            </>
          ) : (
            <button type="button" className={styles.infoBtn} ref={actionRef} onClick={onCancel}>OK</button>
          )}
        </div>
      </div>
    </div>
  );
}
