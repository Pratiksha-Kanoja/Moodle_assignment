export type Action = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type Reason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export const ACTIONS: Action[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

export const REASONS: Reason[] = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
];

export interface Report {
  file: string;
  sha256: string;
  applied: boolean;
  rows: number;
  actions: Record<Action, number>;
  reasons: Record<Reason, number>;
  removals: { count: number; sample: { email: string; course_code: string; role: string }[] };
  removed: number;
  seconds: number;
  at: string;
}

export interface Upload {
  id: string;
  name: string;
  size: number;
  sha256: string;
  uploadedAt: string;
  preview: Report | null;
  result: Report | null;
  error?: string;
}

export interface Row {
  line: number;
  action: Action;
  reason: Reason;
  message: string;
  /** field => [stored value, incoming value]; an empty JSON object arrives as {} or [] */
  changes: Record<string, [string | null, string]> | [];
  raw: Record<string, string | null>;
}

export interface RowPage {
  total: number;
  offset: number;
  limit: number;
  rows: Row[];
}

export type Stage = 'preview' | 'result';
