export interface Invoice {
  id: number;
  invoice_number: string;
  client_id: number;
  client_name: string;
  status: InvoiceStatus;
  currency: string;
  total: string;
  amount_paid: string;
  amount_due: string;
  issued_date: string | null;
  due_date: string | null;
  created_at: string;
  payment_count: number;
  client_invoice_count: number;
}

export interface InvoiceDetail extends Invoice {
  notes: string | null;
  deposit_type: string | null;
  deposit_amount: string | null;
  public_token: string;
  sent_at: string | null;
  viewed_at: string | null;
  public_url: string;
  line_items: LineItem[];
  payments: Payment[];
  activity: Activity[];
}

export interface LineItem {
  id?: number;
  description: string;
  quantity: string;
  unit_price: string;
  discount: string;
  tax_rate: string;
}

export interface Payment {
  id: number;
  amount: string;
  refunded_amount: string;
  currency: string;
  method: string;
  status: string;
  note: string | null;
  paid_at: string | null;
}

export interface Activity {
  id: number;
  action: string;
  actor: number | null;
  details: string | null;
  created_at: string;
}

export type InvoiceStatus =
  | 'draft'
  | 'sent'
  | 'viewed'
  | 'partial'
  | 'paid'
  | 'overdue'
  | 'cancelled';

export interface InvoiceStats {
  total_revenue: string;
  outstanding: string;
  overdue: string;
  draft_count: number;
  sent_count: number;
  paid_count: number;
  overdue_count: number;
}

export interface Client {
  id: number;
  name: string;
  company: string;
  email: string;
  phone: string;
  invoice_count: number;
  payment_count: number;
}

export interface ClientDetail extends Client {
  phones: string[];
  names: string[];
  address_1: string;
  address_2: string;
  city: string;
  state: string;
  postal_code: string;
  country: string;
  country_name: string;
  tax_id: string;
  invoice_count: number;
  wp_user_id: number | null;
}

export interface WpUser {
  id: number;
  display_name: string;
  email: string;
  company: string;
  phone: string;
  address_1: string;
  address_2: string;
  city: string;
  state: string;
  postal_code: string;
  country: string;
}

export interface Settings {
  revision: number;
  payment_providers: PaymentProviderManifest[];
  company_name: string;
  company_email: string;
  company_address: string;
  company_phone: string;
  company_tax_id: string;
  company_zelle: string;
  company_tagline: string;
  accent_color: string;
  invoice_prefix: string;
  default_currency: string;
  default_due_days: number;
  stripe_key_set: boolean;
  stripe_key_last4: string;
  stripe_publishable_key: string;
  webhook_secret_set: boolean;
  payment_gateway: string;
  square_app_id: string;
  square_location_id: string;
  square_mode: 'sandbox' | 'production';
  square_token_set: boolean;
  square_webhook_secret_set: boolean;
  checkout_text: string;
  terms_url: string;
  privacy_url: string;
  delete_data_on_uninstall: boolean;
  show_credit: boolean;
  email_from_name: string;
  send_payment_receipts: boolean;
  send_overdue_reminders: boolean;
  signal_sharing: boolean;
  auto_update: boolean;
  /** Why this site cannot run background updates, or empty when it can. */
  auto_update_blocked: string;
}

export interface PaymentSettingField {
  key: string;
  label: string;
  description: string;
  type: 'text' | 'password' | 'select';
  required: boolean;
  secret: boolean;
  set: boolean;
  missing: boolean;
  value: string;
  choices: Record<string, string>;
}

export interface PaymentProviderManifest {
  id: string;
  label: string;
  status: 'unconfigured' | 'checkout_ready' | 'ready' | 'invalid' | 'unavailable';
  webhook_url: string;
  fields: PaymentSettingField[];
}

export interface PaginatedResponse<T> {
  items: T[];
  total: number;
  pages: number;
}

declare global {
  interface Window {
    payslateConfig: {
      restUrl: string;
      nonce: string;
      currency: string;
      version: string;
    };
  }
}

/** Billing agreement exposed by PaySlate Pro. */
export type AgreementStatus =
  | 'draft'
  | 'pending'
  | 'trialing'
  | 'active'
  | 'past_due'
  | 'paused'
  | 'pending_cancel'
  | 'cancelled'
  | 'expired';

export type IntervalUnit = 'day' | 'week' | 'month' | 'year';

export interface AgreementItem {
  description: string;
  quantity: string;
  unit_price: string;
  discount: string;
  tax_rate: string;
}

export interface AgreementInvoice {
  id: number;
  invoice_number: string;
  status: string;
  billing_period_start: string;
  billing_period_end: string;
  renewal_sequence: number;
}

export interface Agreement {
  id: number;
  client_id: number;
  client_name: string;
  gateway_id: string;
  collection_method: 'manual' | 'automatic';
  status: AgreementStatus;
  currency: string;
  interval_unit: IntervalUnit;
  interval_count: number;
  anchor_day: number | null;
  schedule_label: string;
  trial_days: number;
  current_period_start: string | null;
  current_period_end: string | null;
  next_payment_at: string | null;
  renewal_sequence: number;
  max_cycles: number | null;
  failure_count: number;
  /** Masked label only; the stored instrument reference never leaves the server. */
  payment_method_label: string;
  amount: string;
  items?: AgreementItem[];
  invoices?: AgreementInvoice[];
}

export interface DunningRule {
  after_hours: number;
  notify_customer: boolean;
  status: string;
}

export interface CloneGuard {
  recorded: string;
  current: string;
  matches: boolean;
  paused: boolean;
}

/** An accounting export format offered by PaySlate Pro. */
export interface ExportProfile {
  id: string;
  label: string;
  /** Only the datasets this format knows how to lay out. */
  datasets: string[];
}

export interface ExportCatalogue {
  profiles: ExportProfile[];
  datasets: string[];
}

/** Late fee policy, served by PaySlate Pro. */
export interface LateFeeSettings {
  enabled: boolean;
  late_fee_basis: 'percent' | 'flat';
  /** Major units as a fixed-point string, so no cent is lost to a float. */
  late_fee_amount: string;
  late_fee_grace_days: number;
  late_fee_recurrence: 'once' | 'monthly';
  late_fee_max_count: number;
  late_fee_label: string;
  /** Unix time of the next scheduled sweep, or 0 when nothing is scheduled. */
  next_run: number;
}

export interface RecurringSettings {
  enabled: boolean;
  dunning_rules: DunningRule[];
  dunning_terminal: 'cancelled' | 'expired';
  pre_dunning_days: number;
  trial_policy: 'extend' | 'concurrent';
  clone_guard: CloneGuard;
  agreement_counts: Record<string, number>;
  queue_counts: Record<string, number>;
}
