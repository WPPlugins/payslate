import { useState, useCallback, useRef } from 'react';
import { deleteRowStyles } from '../components/DeleteRow';

type Phase = 'idle' | 'deleting' | 'collapsing';

export function useRowDelete(onDelete: (id: number) => void) {
  const [animatingId, setAnimatingId] = useState<number | null>(null);
  const phaseRef = useRef<Phase>('idle');

  const trigger = useCallback((id: number) => {
    if (phaseRef.current !== 'idle') return;
    setAnimatingId(id);
    phaseRef.current = 'deleting';

    // Phase 2: collapse after fade/slide
    setTimeout(() => {
      phaseRef.current = 'collapsing';
      setAnimatingId((prev) => (prev === id ? -id : prev)); // force re-render with negative as signal
    }, 400);

    // Phase 3: fire the actual delete
    setTimeout(() => {
      phaseRef.current = 'idle';
      setAnimatingId(null);
      onDelete(id);
    }, 750);
  }, [onDelete]);

  const rowClassName = useCallback((id: number): string => {
    if (animatingId === id) return deleteRowStyles.deleting;
    if (animatingId === -id) return `${deleteRowStyles.deleting} ${deleteRowStyles.collapsing}`;
    return '';
  }, [animatingId]);

  return { trigger, rowClassName, isAnimating: animatingId !== null };
}
