import { useCallback, useState } from 'react';
import { ApiError } from '../api';
import styles from './FormFeedback.module.css';

type FieldIds = Record<string, string>;
type CodeFields = Record<string, string>;

export function useFormErrors(fieldIds: FieldIds, codeFields: CodeFields = {}) {
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState('');

  const clearError = useCallback((field: string) => {
    setFieldErrors(current => {
      if (!current[field]) return current;
      const next = { ...current };
      delete next[field];
      return next;
    });
    setFormError('');
  }, []);

  const clearErrors = useCallback(() => {
    setFieldErrors({});
    setFormError('');
  }, []);

  const reportError = useCallback((error: unknown) => {
    const apiError = error instanceof ApiError ? error : null;
    const next = apiError ? { ...apiError.fieldErrors } : {};
    const mappedField = apiError ? codeFields[apiError.code] : undefined;

    if (mappedField && Object.keys(next).length === 0) {
      next[mappedField] = apiError?.message || 'Please check this field.';
    }

    setFieldErrors(next);
    setFormError(Object.keys(next).length === 0
      ? (error instanceof Error ? error.message : 'Something went wrong. Please try again.')
      : '');

    const firstField = Object.keys(next)[0];
    const firstId = firstField ? fieldIds[firstField] : undefined;
    window.requestAnimationFrame(() => {
      if (firstId) {
        document.getElementById(firstId)?.focus();
      }
    });
  }, [codeFields, fieldIds]);

  return { fieldErrors, formError, clearError, clearErrors, reportError };
}

export function FieldError({ id, message }: { id: string; message?: string }) {
  if (!message) return null;
  return <p id={id} className={styles.fieldError} role="alert">{message}</p>;
}

export function FormError({ message }: { message?: string }) {
  if (!message) return null;
  return <div className={styles.formError} role="alert">{message}</div>;
}
