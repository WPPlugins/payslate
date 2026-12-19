import { ReactNode, useEffect, useRef, useState } from 'react';
import styles from './DeleteRow.module.css';

export { styles as deleteRowStyles };

const TrashIcon = () => (
  <svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
    <path d="M2 4h12M5.33 4V2.67a1.33 1.33 0 011.34-1.34h2.66a1.33 1.33 0 011.34 1.34V4m2 0v9.33a1.33 1.33 0 01-1.34 1.34H4.67a1.33 1.33 0 01-1.34-1.34V4h9.34zM6.67 7.33v4M9.33 7.33v4" />
  </svg>
);

export function TrashButton({ onClick, label }: { onClick: () => void; label: string }) {
  return (
    <button type="button" className={styles.trashBtn} onClick={onClick} title={label} aria-label={label}>
      <span aria-hidden="true"><TrashIcon /></span>
    </button>
  );
}

export function RowActions({ onDelete, deleteLabel, menuLabel }: { onDelete: () => void; deleteLabel: string; menuLabel: string }) {
  const [open, setOpen] = useState(false);
  const containerRef = useRef<HTMLDivElement>(null);
  const triggerRef = useRef<HTMLButtonElement>(null);
  const deleteRef = useRef<HTMLButtonElement>(null);
  const restoreFocusRef = useRef(false);

  useEffect(() => {
    if (!open) {
      if (restoreFocusRef.current) {
        restoreFocusRef.current = false;
        triggerRef.current?.focus();
      }
      return;
    }
    deleteRef.current?.focus();
    const handlePointerDown = (event: MouseEvent) => {
      if (!containerRef.current?.contains(event.target as Node)) setOpen(false);
    };
    const handleKeyDown = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return;
      event.preventDefault();
      restoreFocusRef.current = true;
      setOpen(false);
    };
    document.addEventListener('mousedown', handlePointerDown);
    document.addEventListener('keydown', handleKeyDown);
    return () => {
      document.removeEventListener('mousedown', handlePointerDown);
      document.removeEventListener('keydown', handleKeyDown);
    };
  }, [open]);

  const closeAndRestoreFocus = () => {
    restoreFocusRef.current = true;
    setOpen(false);
  };

  return (
    <>
      <div className={styles.desktopActions}>
        <TrashButton label={deleteLabel} onClick={onDelete} />
      </div>
      <div
        className={styles.mobileActions}
        ref={containerRef}
        onKeyDown={(event) => {
          if (event.key === 'Escape' && open) {
            event.preventDefault();
            closeAndRestoreFocus();
          }
        }}
      >
        <button
          ref={triggerRef}
          type="button"
          className={styles.menuTrigger}
          aria-label={menuLabel}
          aria-haspopup="menu"
          aria-expanded={open}
          onClick={() => setOpen((current) => !current)}
        >
          <span aria-hidden="true">•••</span>
        </button>
        {open && (
          <div className={styles.actionMenu} role="menu">
            <button
              ref={deleteRef}
              type="button"
              role="menuitem"
              className={styles.menuDelete}
              onClick={() => { setOpen(false); onDelete(); }}
            >
              <span aria-hidden="true"><TrashIcon /></span>
              Delete
            </button>
          </div>
        )}
      </div>
    </>
  );
}

export function Cell({ children }: { children: ReactNode }) {
  return (
    <div className={styles.collapseWrap}>
      <div className={styles.collapseInner}>
        <div className={styles.cell}>{children}</div>
      </div>
    </div>
  );
}
