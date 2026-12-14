import type { RowPage, Stage, Upload } from './types';

export class ApiError extends Error {
  constructor(
    message: string,
    readonly status: number,
    readonly code: string | null,
  ) {
    super(message);
  }
}

async function request<T>(url: string, init?: RequestInit): Promise<T> {
  let response: Response;
  try {
    response = await fetch(url, init);
  } catch {
    throw new ApiError('Cannot reach the API server. Is it running?', 0, null);
  }
  const body: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const error = (body as { error?: { message?: string; code?: string | null } } | null)?.error;
    throw new ApiError(error?.message ?? `Request failed (${response.status})`, response.status, error?.code ?? null);
  }
  return body as T;
}

export function uploadFile(file: File): Promise<Upload> {
  const form = new FormData();
  form.append('file', file);
  return request<Upload>('/api/imports', { method: 'POST', body: form });
}

export function refreshPreview(id: string): Promise<Upload> {
  return request<Upload>(`/api/imports/${id}/preview`, { method: 'POST' });
}

export function applyImport(id: string): Promise<Upload> {
  return request<Upload>(`/api/imports/${id}/apply`, { method: 'POST' });
}

export interface RowQuery {
  stage: Stage;
  actions: string[];
  reasons: string[];
  q: string;
  offset: number;
  limit: number;
}

export function rowsUrl(id: string, query: RowQuery): string {
  const params = new URLSearchParams({
    stage: query.stage,
    action: query.actions.join(','),
    reason: query.reasons.join(','),
    q: query.q,
    offset: String(query.offset),
    limit: String(query.limit),
  });
  return `/api/imports/${id}/rows?${params.toString()}`;
}

export function fetchRows(id: string, query: RowQuery): Promise<RowPage> {
  return request<RowPage>(rowsUrl(id, query));
}

export function rejectsUrl(id: string, stage: Stage): string {
  return `/api/imports/${id}/rejects.csv?stage=${stage}`;
}
