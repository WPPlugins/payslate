import { useState, useEffect, useRef } from 'react';
import styles from './ActionButton.module.css';

type Variant = 'primary' | 'secondary' | 'danger';

interface ActionButtonProps {
  label: string;
  savingLabel?: string;
  savedLabel?: string;
  onClick: () => Promise<void>;
  disabled?: boolean;
  variant?: Variant;
  className?: string;
  style?: React.CSSProperties;
}

export function ActionButton({
  label,
  savingLabel = 'Saving...',
  savedLabel = 'Saved',
  onClick,
  disabled = false,
  variant = 'primary',
  className,
  style,
}: ActionButtonProps) {
  const [state, setState] = useState<'idle' | 'saving' | 'saved'>('idle');
  const timeoutRef = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);

  useEffect(() => {
    return () => {
      if (timeoutRef.current) clearTimeout(timeoutRef.current);
    };
  }, []);

  const handleClick = async () => {
    if (state === 'saving' || disabled) return;
    setState('saving');
    try {
      await onClick();
      setState('saved');
      timeoutRef.current = setTimeout(() => setState('idle'), 2000);
    } catch (_) {
      setState('idle');
    }
  };

  const variantClass = styles[variant];
  const stateClass = state !== 'idle' ? styles[state] : '';

  return (
    <button
      type="button"
      className={`${variantClass} ${stateClass} ${className ?? ''}`.trim()}
      onClick={handleClick}
      disabled={disabled || state === 'saving'}
      style={style}
      aria-live="polite"
    >
      {state === 'saving' && <span className={styles.spinner} />}
      {state === 'saved' && <span className={styles.check}>✓</span>}
      {state === 'idle' && label}
      {state === 'saving' && savingLabel}
      {state === 'saved' && savedLabel}
    </button>
  );
}
