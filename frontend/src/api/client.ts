import type { PageMeta } from './types';

export class ApiError extends Error {
  constructor(
    public status: number,
    public code: string,
    message: string,
    public details: Record<string, string> = {},
  ) {
    super(message);
  }
}

export interface ApiResult<T> {
  data: T;
  meta?: PageMeta;
}

const BASE = '/api/v1';
let csrfToken = '';

export const setCsrfToken = (token: string) => {
  csrfToken = token;
};

export const UNAUTHORIZED_EVENT = 'mir:unauthorized';

const toError = (status: number, body: unknown): ApiError => {
  const error = (body as { error?: { code: string; message: string; details: Record<string, string> } } | null)?.error;
  if (status === 401) window.dispatchEvent(new Event(UNAUTHORIZED_EVENT));
  return new ApiError(status, error?.code ?? 'error', error?.message ?? 'Something went wrong. Please try again.', error?.details ?? {});
};

async function request<T>(method: string, path: string, body?: unknown): Promise<ApiResult<T>> {
  let response: Response;
  try {
    response = await fetch(BASE + path, {
      method,
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError(0, 'network', 'Unable to reach the server. Check your connection.');
  }
  const payload = await response.json().catch(() => null);
  if (!response.ok) throw toError(response.status, payload);
  return payload as ApiResult<T>;
}

export const api = {
  get: <T>(path: string) => request<T>('GET', path),
  post: <T>(path: string, body?: unknown) => request<T>('POST', path, body ?? {}),
  put: <T>(path: string, body: unknown) => request<T>('PUT', path, body),
  delete: <T>(path: string) => request<T>('DELETE', path),
  upload: <T>(path: string, file: Blob, name: string, onProgress?: (fraction: number) => void, method = 'POST') =>
    new Promise<ApiResult<T>>((resolve, reject) => {
      const form = new FormData();
      form.append('file', file, name);
      const xhr = new XMLHttpRequest();
      xhr.open(method, BASE + path);
      xhr.setRequestHeader('X-CSRF-Token', csrfToken);
      xhr.responseType = 'json';
      xhr.upload.onprogress = (event) => event.lengthComputable && onProgress?.(event.loaded / event.total);
      xhr.onerror = () => reject(new ApiError(0, 'network', 'Upload failed. Check your connection.'));
      xhr.onload = () =>
        xhr.status >= 200 && xhr.status < 300 ? resolve(xhr.response as ApiResult<T>) : reject(toError(xhr.status, xhr.response));
      xhr.send(form);
    }),
};

export const fileUrl = (movId: string, download = false) => `${BASE}/mov/${movId}/file${download ? '?download=1' : ''}`;
export const pdfUrl = (reportId: string, download = false) => `${BASE}/reports/${reportId}/pdf${download ? '?download=1' : ''}`;
export const signatureUrl = (signatureId: string) => `${BASE}/report-signatures/${signatureId}/image`;
export const ownSignatureUrl = (version: number) => `${BASE}/me/signature?v=${version}`;
