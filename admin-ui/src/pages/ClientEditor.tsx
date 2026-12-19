import { useState, useEffect, useRef } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { useClient, useCreateClient, useUpdateClient, useWpUsers } from '../hooks/useClients';
import { ActionButton } from '../components/ActionButton';
import { FieldError, FormError, useFormErrors } from '../components/FormFeedback';
import { ErrorState, InlineError, LoadingState } from '../components/PageState';
import type { WpUser } from '../types';
import styles from './ClientEditor.module.css';

const clientFieldIds: Record<string, string> = {
  title: 'client-title',
  company: 'client-company',
  email: 'client-email',
  names: 'client-name-0',
  phones: 'client-phone-0',
  address_1: 'client-address-1',
  address_2: 'client-address-2',
  city: 'client-city',
  state: 'client-state',
  postal_code: 'client-postal-code',
  country: 'client-country',
  tax_id: 'client-tax-id',
  wp_user_id: 'client-title',
};

export function ClientEditor() {
  const { id: paramId } = useParams();
  const [localId, setLocalId] = useState<number | undefined>(undefined);
  const clientId = localId ?? (paramId ? parseInt(paramId, 10) : undefined);
  const navigate = useNavigate();

  const { data: client, isLoading, isError, error: loadError, refetch: refetchClient } = useClient(clientId);
  const createMut = useCreateClient();
  const updateMut = useUpdateClient();
  const { fieldErrors, formError, clearError, clearErrors, reportError } = useFormErrors(
    clientFieldIds,
    { missing_title: 'title' },
  );

  const [title, setTitle] = useState('');
  const [company, setCompany] = useState('');
  const [email, setEmail] = useState('');
  const [names, setNames] = useState<string[]>(['']);
  const [phones, setPhones] = useState<string[]>(['']);
  const [address1, setAddress1] = useState('');
  const [address2, setAddress2] = useState('');
  const [city, setCity] = useState('');
  const [state, setState] = useState('');
  const [postalCode, setPostalCode] = useState('');
  const [country, setCountry] = useState('');
  const [taxId, setTaxId] = useState('');
  const [wpUserId, setWpUserId] = useState<number | undefined>(undefined);

  // Typeahead state — only active on new clients, driven by the title field.
  const [showSuggestions, setShowSuggestions] = useState(false);
  const [didPickUser, setDidPickUser] = useState(false);
  const nameFieldRef = useRef<HTMLDivElement>(null);
  const wpQuery = !clientId && !didPickUser && title.length >= 2 ? title : '';
  const { data: wpUsersData, isFetching: wpFetching, isError: wpError, refetch: retryWpUsers } = useWpUsers(wpQuery);

  // V4 FIX: useRef guard — only populate form state once from server data.
  const populated = useRef(false);
  useEffect(() => {
    if (client && !populated.current) {
      populated.current = true;
      setTitle(client.name);
      setCompany(client.company);
      setEmail(client.email);
      setNames(client.names.length > 0 ? client.names : ['']);
      setPhones(client.phones.length > 0 ? client.phones : ['']);
      setAddress1(client.address_1);
      setAddress2(client.address_2);
      setCity(client.city);
      setState(client.state);
      setPostalCode(client.postal_code);
      setCountry(client.country);
      setTaxId(client.tax_id);
    }
  }, [client]);

  // Close dropdown on outside click.
  useEffect(() => {
    const handleMouseDown = (e: MouseEvent) => {
      if (nameFieldRef.current && !nameFieldRef.current.contains(e.target as Node)) {
        setShowSuggestions(false);
      }
    };
    document.addEventListener('mousedown', handleMouseDown);
    return () => document.removeEventListener('mousedown', handleMouseDown);
  }, []);

  const handleTitleChange = (val: string) => {
    clearError('title');
    setTitle(val);
    setDidPickUser(false);
    setWpUserId(undefined);
    if (val.length >= 2 && !clientId) {
      setShowSuggestions(true);
    } else {
      setShowSuggestions(false);
    }
  };

  const handlePickUser = (user: WpUser) => {
    setTitle(user.display_name);
    setEmail(user.email);
    setCompany(user.company);
    setPhones(user.phone ? [user.phone] : ['']);
    setAddress1(user.address_1);
    setAddress2(user.address_2);
    setCity(user.city);
    setState(user.state);
    setPostalCode(user.postal_code);
    setCountry(user.country);
    setWpUserId(user.id);
    setDidPickUser(true);
    setShowSuggestions(false);
  };

  const handleSave = async () => {
    clearErrors();
    const payload = {
      title, company, email,
      names: names.filter(n => n.trim() !== ''),
      phones: phones.filter(p => p.trim() !== ''),
      address_1: address1, address_2: address2,
      city, state, postal_code: postalCode, country, tax_id: taxId,
      ...(wpUserId ? { wp_user_id: wpUserId } : {}),
    };

    try {
      if (clientId) {
        await updateMut.mutateAsync({ id: clientId, ...payload });
      } else {
        const result = await createMut.mutateAsync(payload);
        populated.current = true;
        setLocalId(result.id);
        window.history.replaceState(null, '', `#/clients/${result.id}`);
      }
    } catch (error) {
      reportError(error);
      throw error;
    }
  };

  const updateList = (setter: (fn: (prev: string[]) => string[]) => void, idx: number, val: string) => {
    setter(prev => prev.map((v, i) => i === idx ? val : v));
  };

  if (clientId && !localId && !client) {
    if (isError) return <ErrorState title="Client could not be loaded" message={loadError instanceof Error ? loadError.message : 'Please try again.'} onRetry={() => { void refetchClient(); }} />;
    return <LoadingState label={isLoading ? 'Loading client…' : 'Preparing client…'} />;
  }

  const hasSuggestions = wpUsersData && wpUsersData.items.length > 0;
  const showDropdown = showSuggestions && !clientId && title.length >= 2;

  return (
    <div className={styles.container}>
      <h1 tabIndex={-1} data-page-heading>{clientId ? `Edit Client` : 'Add Client'}</h1>

      <FormError message={formError} />

      <div className={styles.card}>
        <div className={styles.fieldGroup} ref={nameFieldRef}>
          <label htmlFor="client-title">Client Name *</label>
          <input
            id="client-title"
            type="text"
            value={title}
            onChange={e => handleTitleChange(e.target.value)}
            onFocus={() => { if (title.length >= 2 && !clientId && !didPickUser) setShowSuggestions(true); }}
            className={styles.input}
            placeholder={!clientId ? 'Start typing to search WP users or enter a new name…' : ''}
            autoComplete="off"
            aria-invalid={Boolean(fieldErrors.title)}
            aria-describedby={fieldErrors.title ? 'client-title-error' : undefined}
          />
          <FieldError id="client-title-error" message={fieldErrors.title} />
          {showDropdown && (
            <div className={styles.dropdown}>
              {wpFetching && !wpUsersData && (
                <p className={styles.dropdownMessage}>Searching…</p>
              )}
              {hasSuggestions && wpUsersData.items.map(u => (
                <button
                  key={u.id}
                  type="button"
                  className={styles.dropdownItem}
                  onClick={() => handlePickUser(u)}
                >
                  <strong>{u.display_name}</strong>
                  <span>{u.email}{u.company ? ` · ${u.company}` : ''}</span>
                </button>
              ))}
              {!wpFetching && wpUsersData && wpUsersData.items.length === 0 && (
                <p className={styles.dropdownMessage}>No matching WP users — creating new client</p>
              )}
              {wpError && <InlineError message="WordPress users could not be searched." onRetry={() => { void retryWpUsers(); }} />}
            </div>
          )}
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-company">Company</label>
          <input id="client-company" type="text" value={company} onChange={e => { setCompany(e.target.value); clearError('company'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.company)} aria-describedby={fieldErrors.company ? 'client-company-error' : undefined} />
          <FieldError id="client-company-error" message={fieldErrors.company} />
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-email">Email</label>
          <input id="client-email" type="email" value={email} onChange={e => { setEmail(e.target.value); clearError('email'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.email)} aria-describedby={fieldErrors.email ? 'client-email-error' : undefined} />
          <FieldError id="client-email-error" message={fieldErrors.email} />
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-name-0">Names</label>
          {names.map((n, i) => (
            <div key={i} className={styles.repeater}>
              <input id={`client-name-${i}`} type="text" value={n} onChange={e => { updateList(setNames, i, e.target.value); clearError('names'); }} className={styles.input} aria-label={i === 0 ? undefined : `Additional client name ${i + 1}`} aria-invalid={Boolean(fieldErrors.names)} aria-describedby={fieldErrors.names ? 'client-names-error' : undefined} />
              {i > 0 && <button type="button" aria-label={`Remove client name ${i + 1}`} className={styles.removeBtn} onClick={() => setNames(prev => prev.filter((_, j) => j !== i))}>&times;</button>}
            </div>
          ))}
          <FieldError id="client-names-error" message={fieldErrors.names} />
          <button type="button" className={styles.addBtn} onClick={() => setNames([...names, ''])}>+ Add Name</button>
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-phone-0">Phones</label>
          {phones.map((p, i) => (
            <div key={i} className={styles.repeater}>
              <input id={`client-phone-${i}`} type="tel" value={p} onChange={e => { updateList(setPhones, i, e.target.value); clearError('phones'); }} className={styles.input} aria-label={i === 0 ? undefined : `Additional phone ${i + 1}`} aria-invalid={Boolean(fieldErrors.phones)} aria-describedby={fieldErrors.phones ? 'client-phones-error' : undefined} />
              {i > 0 && <button type="button" aria-label={`Remove phone ${i + 1}`} className={styles.removeBtn} onClick={() => setPhones(prev => prev.filter((_, j) => j !== i))}>&times;</button>}
            </div>
          ))}
          <FieldError id="client-phones-error" message={fieldErrors.phones} />
          <button type="button" className={styles.addBtn} onClick={() => setPhones([...phones, ''])}>+ Add Phone</button>
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-address-1">Address Line 1</label>
          <input id="client-address-1" type="text" value={address1} onChange={e => { setAddress1(e.target.value); clearError('address_1'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.address_1)} aria-describedby={fieldErrors.address_1 ? 'client-address-1-error' : undefined} />
          <FieldError id="client-address-1-error" message={fieldErrors.address_1} />
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-address-2">Address Line 2</label>
          <input id="client-address-2" type="text" value={address2} onChange={e => { setAddress2(e.target.value); clearError('address_2'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.address_2)} aria-describedby={fieldErrors.address_2 ? 'client-address-2-error' : undefined} />
          <FieldError id="client-address-2-error" message={fieldErrors.address_2} />
        </div>

        <div className={styles.row}>
          <div className={styles.fieldGroup}>
            <label htmlFor="client-city">City</label>
            <input id="client-city" type="text" value={city} onChange={e => { setCity(e.target.value); clearError('city'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.city)} aria-describedby={fieldErrors.city ? 'client-city-error' : undefined} />
            <FieldError id="client-city-error" message={fieldErrors.city} />
          </div>
          <div className={styles.fieldGroup}>
            <label htmlFor="client-state">State / Province</label>
            <input id="client-state" type="text" value={state} onChange={e => { setState(e.target.value); clearError('state'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.state)} aria-describedby={fieldErrors.state ? 'client-state-error' : undefined} />
            <FieldError id="client-state-error" message={fieldErrors.state} />
          </div>
          <div className={styles.fieldGroup}>
            <label htmlFor="client-postal-code">Postal Code</label>
            <input id="client-postal-code" type="text" value={postalCode} onChange={e => { setPostalCode(e.target.value); clearError('postal_code'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.postal_code)} aria-describedby={fieldErrors.postal_code ? 'client-postal-code-error' : undefined} />
            <FieldError id="client-postal-code-error" message={fieldErrors.postal_code} />
          </div>
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-country">Country <span className={styles.optional}>(optional)</span></label>
          <input id="client-country" type="text" value={country} onChange={e => { setCountry(e.target.value.toUpperCase()); clearError('country'); }} className={styles.input} placeholder="US, CA, GB…" maxLength={2} aria-invalid={Boolean(fieldErrors.country)} aria-describedby={fieldErrors.country ? 'client-country-error' : undefined} />
          <FieldError id="client-country-error" message={fieldErrors.country} />
        </div>

        <div className={styles.fieldGroup}>
          <label htmlFor="client-tax-id">Tax ID</label>
          <input id="client-tax-id" type="text" value={taxId} onChange={e => { setTaxId(e.target.value); clearError('tax_id'); }} className={styles.input} aria-invalid={Boolean(fieldErrors.tax_id)} aria-describedby={fieldErrors.tax_id ? 'client-tax-id-error' : undefined} />
          <FieldError id="client-tax-id-error" message={fieldErrors.tax_id} />
        </div>
      </div>

      <div className={styles.actions}>
        <ActionButton
          label={clientId ? 'Save Changes' : 'Create Client'}
          savedLabel={clientId ? 'Saved' : 'Created'}
          onClick={handleSave}
          disabled={!title.trim()}
        />
        <button type="button" className={styles.cancelBtn} onClick={() => navigate('/clients')}>Cancel</button>
      </div>
    </div>
  );
}
