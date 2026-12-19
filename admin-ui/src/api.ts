const config = () => window.payslateConfig;

type RestErrorBody = {
  code?: string;
  message?: string;
  invoice_status?: string;
  data?: {
    params?: Record<string, string>;
    details?: Record<string, { message?: string }>;
    status?: number;
  };
};

export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly fieldErrors: Record<string, string>;
  readonly invoiceStatus?: string;

  constructor(status: number, body: RestErrorBody) {
    super(body.message || `HTTP ${status}`);
    this.name = 'ApiError';
    this.status = status;
    this.code = body.code || 'api_error';
    this.invoiceStatus = body.invoice_status;
    this.fieldErrors = { ...(body.data?.params || {}) };

    for (const [field, detail] of Object.entries(body.data?.details || {})) {
      if (!this.fieldErrors[field] && detail.message) {
        this.fieldErrors[field] = detail.message;
      }
    }
  }
}

async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const url = config().restUrl + path;
  const headers: Record<string, string> = {
    'X-WP-Nonce': config().nonce,
    ...((options.headers as Record<string, string>) || {}),
  };

  if (options.body && typeof options.body === 'string') {
    headers['Content-Type'] = 'application/json';
  }

  const response = await fetch(url, { ...options, headers, credentials: 'same-origin' });

  if (!response.ok) {
    const error = await response.json().catch((): RestErrorBody => ({ message: response.statusText }));
    throw new ApiError(response.status, error);
  }

  return response.json();
}

export const api = {
  get: <T>(path: string) => request<T>(path),
  post: <T>(path: string, data: unknown) =>
    request<T>(path, { method: 'POST', body: JSON.stringify(data) }),
  put: <T>(path: string, data: unknown) =>
    request<T>(path, { method: 'PUT', body: JSON.stringify(data) }),
  del: <T>(path: string) => request<T>(path, { method: 'DELETE' }),
};
