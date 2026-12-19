/**
 * PaySlate Pro exposes its own REST namespace, derived from the Lite base so a
 * site running in a subdirectory still resolves correctly.
 */
export function proUrl(path: string): string {
  const base = window.payslateConfig.restUrl;
  return base.replace(/payslate\/v1\/$/, 'payslate-pro/v1/') + path;
}

/** A failure that carries the server's machine code as well as its prose. */
export type ProError = Error & { code?: string };

function proHeaders(options: RequestInit): Record<string, string> {
  const headers: Record<string, string> = {
    'X-WP-Nonce': window.payslateConfig.nonce,
    ...((options.headers as Record<string, string>) || {}),
  };
  if (typeof options.body === 'string') {
    headers['Content-Type'] = 'application/json';
  }
  return headers;
}

export async function proRequest<T>(path: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(proUrl(path), {
    ...options,
    headers: proHeaders(options),
    credentials: 'same-origin',
  });
  if (!response.ok) {
    const body = await response.json().catch(() => ({ message: response.statusText }));
    // Carry the machine code alongside the human message, so a caller can map
    // the failure to the control that caused it instead of guessing from prose.
    const failure = new Error(body.message || body.code || `HTTP ${response.status}`) as ProError;
    failure.code = typeof body.code === 'string' ? body.code : undefined;
    throw failure;
  }
  return response.json();
}
