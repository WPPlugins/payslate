import { useState, useEffect, useRef } from 'react';
import { useParams } from 'react-router-dom';
import { useInvoice, useCreateInvoice, useUpdateInvoice, useSendInvoice, useCancelInvoice, useRecordPayment } from '../hooks/useInvoices';
import { useClients } from '../hooks/useClients';
import { useSettings } from '../hooks/useSettings';
import { StatusBadge } from '../components/StatusBadge';
import { ActionButton } from '../components/ActionButton';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { FieldError, FormError, useFormErrors } from '../components/FormFeedback';
import { ErrorState, InlineError, LoadingState } from '../components/PageState';
import { ApiError } from '../api';
import type { LineItem, InvoiceStatus } from '../types';
import styles from './InvoiceEditor.module.css';

const emptyLine = (): LineItem => ({
  description: '', quantity: '1.00', unit_price: '0.00', discount: '0.00', tax_rate: '0.00',
});

const invoiceFieldIds: Record<string, string> = {
  client_id: 'invoice-client',
  issued_date: 'invoice-issued-date',
  due_date: 'invoice-due-date',
  currency: 'invoice-currency',
  notes: 'invoice-notes',
  deposit_type: 'invoice-deposit-type',
  deposit_amount: 'invoice-deposit-amount',
  line_items: 'invoice-line-description-0',
  amount: 'invoice-payment-amount',
  note: 'invoice-payment-note',
};

const lineTotal = (l: LineItem) => {
  const sub = parseFloat(l.quantity) * parseFloat(l.unit_price) - parseFloat(l.discount);
  const tax = sub * parseFloat(l.tax_rate) / 100;
  return sub + tax;
};

export function InvoiceEditor() {
  const { id: paramId } = useParams();
  const [localId, setLocalId] = useState<number | undefined>(undefined);
  const invoiceId = localId ?? (paramId ? parseInt(paramId, 10) : undefined);

  const { data: invoice, isLoading, isError, error: loadError, refetch: refetchInvoice } = useInvoice(invoiceId);
  const createMut = useCreateInvoice();
  const updateMut = useUpdateInvoice();
  const sendMut = useSendInvoice();
  const cancelMut = useCancelInvoice();
  const paymentMut = useRecordPayment();
  const { fieldErrors, formError, clearError, clearErrors, reportError } = useFormErrors(invoiceFieldIds);

  const [clientId, setClientId] = useState(0);
  const [clientSearch, setClientSearch] = useState('');
  const [showClientDropdown, setShowClientDropdown] = useState(false);
  const clientSearchRef = useRef<HTMLDivElement>(null);
  const [issuedDate, setIssuedDate] = useState('');
  const [dueDate, setDueDate] = useState('');
  const [currency, setCurrency] = useState(window.payslateConfig.currency);
  const [notes, setNotes] = useState('');
  const [depositType, setDepositType] = useState('');
  const [depositAmount, setDepositAmount] = useState('');
  const [lines, setLines] = useState<LineItem[]>([emptyLine()]);
  const [payAmount, setPayAmount] = useState('');
  const [payNote, setPayNote] = useState('');
  const [showCancelConfirm, setShowCancelConfirm] = useState(false);
  const [localStatus, setLocalStatus] = useState<string | undefined>(undefined);
  const [emailDeliveryFailed, setEmailDeliveryFailed] = useState(false);

  const { data: clientsData, isError: clientsError, refetch: refetchClients } = useClients({ search: clientSearch, per_page: 10 });
  const { data: settings } = useSettings();

  // Default dates for new invoices.
  const defaultsApplied = useRef(false);
  useEffect(() => {
    if (!invoiceId && settings && !defaultsApplied.current) {
      defaultsApplied.current = true;
      const today = new Date();
      const yyyy = (d: Date) => d.toISOString().split('T')[0];
      setIssuedDate(yyyy(today));
      const due = new Date(today);
      due.setDate(due.getDate() + (settings.default_due_days || 30));
      setDueDate(yyyy(due));
    }
  }, [invoiceId, settings]);

  // V4 FIX: useRef guard — only populate form state once from server data.
  // Prevents TanStack Query refetches from overwriting unsaved edits.
  const populated = useRef(false);
  useEffect(() => {
    if (invoice && !populated.current) {
      populated.current = true;
      setClientId(invoice.client_id);
      setClientSearch(invoice.client_name);
      setIssuedDate(invoice.issued_date || '');
      setDueDate(invoice.due_date || '');
      setCurrency(invoice.currency);
      setNotes(invoice.notes || '');
      setDepositType(invoice.deposit_type || '');
      setDepositAmount(invoice.deposit_amount || '');
      setLines(invoice.line_items.length > 0 ? invoice.line_items : [emptyLine()]);
      setLocalStatus(invoice.status);
    }
  }, [invoice]);

  // V4 FIX: Close client dropdown when clicking outside
  useEffect(() => {
    const handleMouseDown = (e: MouseEvent) => {
      if (clientSearchRef.current && !clientSearchRef.current.contains(e.target as Node)) {
        setShowClientDropdown(false);
      }
    };
    document.addEventListener('mousedown', handleMouseDown);
    return () => document.removeEventListener('mousedown', handleMouseDown);
  }, []);

  const subtotal = lines.reduce((sum, l) =>
    sum + (parseFloat(l.quantity) * parseFloat(l.unit_price) - parseFloat(l.discount)), 0);
  const tax = lines.reduce((sum, l) => {
    const sub = parseFloat(l.quantity) * parseFloat(l.unit_price) - parseFloat(l.discount);
    return sum + sub * parseFloat(l.tax_rate) / 100;
  }, 0);
  const total = subtotal + tax;

  const buildPayload = () => ({
    client_id: clientId,
    issued_date: issuedDate,
    due_date: dueDate,
    currency,
    notes,
    deposit_type: depositType,
    deposit_amount: depositAmount || '0.00',
    line_items: lines.filter(l => l.description.trim() !== ''),
  });

  const persistInvoice = async () => {
    const payload = buildPayload();
    if (invoiceId) {
      await updateMut.mutateAsync({ id: invoiceId, ...payload });
    } else {
      const result = await createMut.mutateAsync(payload);
      populated.current = true;
      setLocalId(result.id);
      setLocalStatus('draft');
      window.history.replaceState(null, '', `#/invoices/${result.id}`);
    }
  };

  const handleSave = async () => {
    clearErrors();
    try {
      await persistInvoice();
    } catch (error) {
      reportError(error);
      throw error;
    }
  };

  const handleSend = async () => {
    if (!invoiceId) return;
    clearErrors();
    try {
      await persistInvoice();
      const result = await sendMut.mutateAsync(invoiceId);
      setLocalStatus(result.status ?? 'sent');
      setEmailDeliveryFailed(false);
    } catch (error) {
      if (error instanceof ApiError && error.code === 'invoice_email_delivery_failed') {
        setEmailDeliveryFailed(true);
        setLocalStatus(error.invoiceStatus ?? 'sent');
        throw error;
      }
      reportError(error);
      throw error;
    }
  };

  const handleCopyInvoiceLink = async () => {
    if (!invoice?.public_url) return;

    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(invoice.public_url);
      return;
    }

    const textArea = document.createElement('textarea');
    textArea.value = invoice.public_url;
    textArea.setAttribute('readonly', '');
    textArea.style.position = 'fixed';
    textArea.style.opacity = '0';
    document.body.appendChild(textArea);
    textArea.select();
    const copied = document.execCommand('copy');
    textArea.remove();

    if (!copied) {
      throw new Error('The invoice link could not be copied.');
    }
  };

  const handleCancel = async () => {
    if (!invoiceId) return;
    setShowCancelConfirm(true);
  };

  const confirmCancel = async () => {
    if (!invoiceId) return;
    setShowCancelConfirm(false);
    try {
      const result = await cancelMut.mutateAsync(invoiceId);
      setLocalStatus(result.status ?? 'cancelled');
    } catch (error) {
      reportError(error);
      throw error;
    }
  };

  const handlePayment = async () => {
    if (!invoiceId || !payAmount) return;
    clearErrors();
    try {
      const result = await paymentMut.mutateAsync({ id: invoiceId, amount: payAmount, note: payNote });
      setLocalStatus(result.new_status ?? localStatus);
      setPayAmount('');
      setPayNote('');
    } catch (error) {
      reportError(error);
      throw error;
    }
  };

  const updateLine = (idx: number, field: keyof LineItem, value: string) => {
    setLines(prev => prev.map((l, i) => i === idx ? { ...l, [field]: value } : l));
  };

  const removeLine = (idx: number) => {
    setLines(prev => prev.length > 1 ? prev.filter((_, i) => i !== idx) : prev);
  };

  if (invoiceId && !localId && !invoice) {
    if (isError) return <ErrorState title="Invoice could not be loaded" message={loadError instanceof Error ? loadError.message : 'Please try again.'} onRetry={() => { void refetchInvoice(); }} />;
    return <LoadingState label={isLoading ? 'Loading invoice…' : 'Preparing invoice…'} />;
  }

  const status = (localStatus ?? invoice?.status) as InvoiceStatus | undefined;
  const isEditable = !status || status === 'draft';
  const canSend = invoiceId && (isEditable || (status && ['sent', 'viewed', 'partial', 'overdue'].includes(status)));
  const canCancel = status && ['sent', 'viewed', 'partial', 'overdue'].includes(status);
  const canPay = status && ['sent', 'viewed', 'partial', 'overdue'].includes(status);

  return (
    <div className={styles.container}>
      <div className={styles.header}>
        <h1 tabIndex={-1} data-page-heading>{invoiceId ? `Edit ${invoice?.invoice_number || ''}` : 'Create Invoice'}</h1>
        {status && <StatusBadge status={status} />}
      </div>

      <FormError message={formError} />

      <div className={styles.grid}>
        <div className={styles.mainCol}>
          {/* Client */}
          <div className={styles.card}>
            <h3>Client</h3>
            <div className={styles.clientSearch} ref={clientSearchRef}>
              <label className={styles.srOnly} htmlFor="invoice-client">Client</label>
              <input
                id="invoice-client"
                type="text"
                value={clientSearch}
                onChange={(e) => { setClientSearch(e.target.value); setShowClientDropdown(true); clearError('client_id'); }}
                onFocus={() => setShowClientDropdown(true)}
                placeholder="Search clients…"
                className={styles.input}
                aria-invalid={Boolean(fieldErrors.client_id)}
                aria-describedby={fieldErrors.client_id ? 'invoice-client-error' : undefined}
              />
              <FieldError id="invoice-client-error" message={fieldErrors.client_id} />
              {showClientDropdown && clientsData && clientsData.items.length > 0 && (
                <div className={styles.dropdown}>
                  {clientsData.items.map(c => (
                    <button
                      key={c.id}
                      type="button"
                      className={styles.dropdownItem}
                      onClick={() => {
                        setClientId(c.id);
                        setClientSearch(c.company || c.name);
                        setShowClientDropdown(false);
                        clearError('client_id');
                      }}
                    >
                      <strong>{c.company || c.name}</strong>
                      {c.email && <span>{c.email}</span>}
                    </button>
                  ))}
                </div>
              )}
              {clientsError && <InlineError message="Clients could not be loaded." onRetry={() => { void refetchClients(); }} />}
            </div>
          </div>

          {/* Line Items */}
          <div className={styles.card}>
            <h3>Line Items</h3>
            <table className={styles.lineTable}>
              <thead>
                <tr>
                  <th>Description</th>
                  <th>Qty</th>
                  <th>Price</th>
                  <th>Discount</th>
                  <th>Tax %</th>
                  <th>Total</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                {lines.map((l, i) => (
                  <tr key={i}>
                    <td data-label="Description"><input id={`invoice-line-description-${i}`} aria-label={`Line ${i + 1} description`} type="text" value={l.description} onChange={e => { updateLine(i, 'description', e.target.value); clearError('line_items'); }} className={styles.inputSm} aria-invalid={Boolean(fieldErrors.line_items)} /></td>
                    <td data-label="Quantity"><input aria-label={`Line ${i + 1} quantity`} type="number" value={l.quantity} onChange={e => { updateLine(i, 'quantity', e.target.value); clearError('line_items'); }} step="0.01" min="0" className={styles.inputNum} aria-invalid={Boolean(fieldErrors.line_items)} /></td>
                    <td data-label="Unit price"><input aria-label={`Line ${i + 1} unit price`} type="number" value={l.unit_price} onChange={e => { updateLine(i, 'unit_price', e.target.value); clearError('line_items'); }} step="0.01" min="0" className={styles.inputNum} aria-invalid={Boolean(fieldErrors.line_items)} /></td>
                    <td data-label="Discount"><input aria-label={`Line ${i + 1} discount`} type="number" value={l.discount} onChange={e => { updateLine(i, 'discount', e.target.value); clearError('line_items'); }} step="0.01" min="0" className={styles.inputNum} aria-invalid={Boolean(fieldErrors.line_items)} /></td>
                    <td data-label="Tax percentage"><input aria-label={`Line ${i + 1} tax percentage`} type="number" value={l.tax_rate} onChange={e => { updateLine(i, 'tax_rate', e.target.value); clearError('line_items'); }} step="0.01" min="0" className={styles.inputNum} aria-invalid={Boolean(fieldErrors.line_items)} /></td>
                    <td data-label="Line total" className={styles.lineTotal}>{lineTotal(l).toFixed(2)}</td>
                    <td className={styles.lineActions}><button type="button" aria-label={`Remove line ${i + 1}`} className={styles.removeBtn} onClick={() => removeLine(i)}>&times;</button></td>
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr><td colSpan={5} className={styles.totalLabel}>Subtotal</td><td>{subtotal.toFixed(2)}</td><td></td></tr>
                <tr><td colSpan={5} className={styles.totalLabel}>Tax</td><td>{tax.toFixed(2)}</td><td></td></tr>
                <tr className={styles.grandTotal}><td colSpan={5} className={styles.totalLabel}><strong>Total ({currency})</strong></td><td><strong>{total.toFixed(2)}</strong></td><td></td></tr>
              </tfoot>
            </table>
            <FieldError id="invoice-line-items-error" message={fieldErrors.line_items} />
            <button type="button" className={styles.addLineBtn} onClick={() => setLines([...lines, emptyLine()])}>+ Add Line</button>
          </div>

          {/* Dates */}
          <div className={styles.card}>
            <h3>Dates</h3>
            <div className={styles.fieldRow}>
              <label htmlFor="invoice-issued-date">Issue Date<br/><input id="invoice-issued-date" type="date" value={issuedDate} onChange={e => { setIssuedDate(e.target.value); clearError('issued_date'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.issued_date)} aria-describedby={fieldErrors.issued_date ? 'invoice-issued-date-error' : undefined} /></label>
              <label htmlFor="invoice-due-date">Due Date<br/><input id="invoice-due-date" type="date" value={dueDate} onChange={e => { setDueDate(e.target.value); clearError('due_date'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.due_date)} aria-describedby={fieldErrors.due_date ? 'invoice-due-date-error' : undefined} /></label>
              <label htmlFor="invoice-currency">Currency<br/><input id="invoice-currency" type="text" value={currency} onChange={e => { setCurrency(e.target.value.toUpperCase()); clearError('currency'); }} className={styles.input} maxLength={3} pattern="[A-Z]{3}" aria-invalid={Boolean(fieldErrors.currency)} aria-describedby={fieldErrors.currency ? 'invoice-currency-error' : undefined} /></label>
            </div>
            <FieldError id="invoice-issued-date-error" message={fieldErrors.issued_date} />
            <FieldError id="invoice-due-date-error" message={fieldErrors.due_date} />
            <FieldError id="invoice-currency-error" message={fieldErrors.currency} />
          </div>

          {/* Notes */}
          <div className={styles.card}>
            <h3>Notes</h3>
            <label className={styles.srOnly} htmlFor="invoice-notes">Invoice notes</label>
            <textarea id="invoice-notes" value={notes} onChange={e => { setNotes(e.target.value); clearError('notes'); }} rows={4} className={styles.textarea} aria-invalid={Boolean(fieldErrors.notes)} aria-describedby={fieldErrors.notes ? 'invoice-notes-error' : undefined} />
            <FieldError id="invoice-notes-error" message={fieldErrors.notes} />
          </div>

          {/* Deposit */}
          <div className={styles.card}>
            <h3>Deposit</h3>
            <label className={styles.srOnly} htmlFor="invoice-deposit-type">Deposit type</label>
            <select id="invoice-deposit-type" value={depositType} onChange={e => { setDepositType(e.target.value); clearError('deposit_type'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.deposit_type)} aria-describedby={fieldErrors.deposit_type ? 'invoice-deposit-type-error' : undefined}>
              <option value="">No deposit</option>
              <option value="fixed">Fixed amount</option>
              <option value="percent">Percentage</option>
            </select>
            {depositType && (
              <input id="invoice-deposit-amount" aria-label="Deposit amount" type="number" value={depositAmount} onChange={e => { setDepositAmount(e.target.value); clearError('deposit_amount'); }} step="0.01" min="0" placeholder="Amount" className={styles.input} style={{ marginTop: 8 }} aria-invalid={Boolean(fieldErrors.deposit_amount)} aria-describedby={fieldErrors.deposit_amount ? 'invoice-deposit-amount-error' : undefined} />
            )}
            <FieldError id="invoice-deposit-type-error" message={fieldErrors.deposit_type} />
            <FieldError id="invoice-deposit-amount-error" message={fieldErrors.deposit_amount} />
          </div>
        </div>

        {/* Sidebar */}
        <div className={styles.sidebar}>
          <div className={styles.card}>
            <h3>Actions</h3>
            <ActionButton
              label={invoiceId ? 'Save Changes' : 'Save Draft'}
              savedLabel={invoiceId ? 'Saved' : 'Draft Saved'}
              onClick={handleSave}
              className={styles.fullWidth}
            />
            {/* V4 FIX: Only show Send button when invoice has been saved (has an ID) */}
            {canSend && (
              <>
                <ActionButton
                  label={status === 'draft' || !status ? 'Send Invoice' : 'Resend Invoice'}
                  savingLabel="Sending..."
                  savedLabel="Sent"
                  onClick={handleSend}
                  variant="secondary"
                  className={styles.fullWidth}
                />
                {emailDeliveryFailed && (
                  <div className={styles.emailDeliveryWarning} role="alert">
                    <p>
                      Your site could not send this email. You can copy the invoice link and email
                      it yourself.
                    </p>
                    <div className={styles.emailDeliveryActions}>
                      <a
                        href="https://payslate.app/help/email-delivery"
                        target="_blank"
                        rel="noopener noreferrer"
                      >
                        Fix email delivery
                      </a>
                      {invoice?.public_url && (
                        <ActionButton
                          label="Copy invoice link"
                          savingLabel="Copying..."
                          savedLabel="Link copied"
                          onClick={handleCopyInvoiceLink}
                          variant="secondary"
                          className={styles.copyLinkButton}
                        />
                      )}
                    </div>
                  </div>
                )}
              </>
            )}
            {canCancel && (
              <ActionButton
                label="Cancel Invoice"
                savingLabel="Cancelling..."
                savedLabel="Cancelled"
                onClick={handleCancel}
                variant="danger"
                className={styles.fullWidth}
              />
            )}
          </div>

          {canPay && (
            <div className={styles.card}>
              <h3>Record Payment</h3>
              <label className={styles.srOnly} htmlFor="invoice-payment-amount">Payment amount</label>
              <input id="invoice-payment-amount" type="number" value={payAmount} onChange={e => { setPayAmount(e.target.value); clearError('amount'); }} step="0.01" min="0" placeholder="Amount" className={styles.input} aria-invalid={Boolean(fieldErrors.amount)} aria-describedby={fieldErrors.amount ? 'invoice-payment-amount-error' : undefined} />
              <FieldError id="invoice-payment-amount-error" message={fieldErrors.amount} />
              <label className={styles.srOnly} htmlFor="invoice-payment-note">Payment note (optional)</label>
              <input id="invoice-payment-note" type="text" value={payNote} onChange={e => { setPayNote(e.target.value); clearError('note'); }} placeholder="Note (optional)" className={styles.input} style={{ marginTop: 8 }} aria-invalid={Boolean(fieldErrors.note)} aria-describedby={fieldErrors.note ? 'invoice-payment-note-error' : undefined} />
              <FieldError id="invoice-payment-note-error" message={fieldErrors.note} />
              <ActionButton
                label="Record Payment"
                savingLabel="Recording..."
                savedLabel="Recorded"
                onClick={handlePayment}
                variant="secondary"
                className={styles.fullWidth}
                style={{ marginTop: 8 }}
              />
            </div>
          )}

          {invoice?.payments && invoice.payments.length > 0 && (
            <div className={styles.card}>
              <h3>Payment History</h3>
              <ul className={styles.paymentList}>
                {invoice.payments.map(p => (
                  <li key={p.id}>
                    {p.currency} {parseFloat(p.amount).toFixed(2)} — {p.method}
                    {p.paid_at && <small>{p.paid_at.split(' ')[0]}</small>}
                  </li>
                ))}
              </ul>
            </div>
          )}

          {invoice?.public_url && (
            <div className={styles.card}>
              <a href={invoice.public_url} target="_blank" rel="noopener noreferrer" className={styles.secondaryBtn}>
                View Public Invoice
              </a>
            </div>
          )}
        </div>
      </div>

      {showCancelConfirm && (
        <ConfirmDialog
          title="Cancel invoice"
          message="Are you sure you want to cancel this invoice? This action cannot be undone."
          confirmLabel="Cancel Invoice"
          onConfirm={confirmCancel}
          onCancel={() => setShowCancelConfirm(false)}
        />
      )}
    </div>
  );
}
