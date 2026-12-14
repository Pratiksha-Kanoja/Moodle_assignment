import type { Row } from './types';

/** "role: student → teacher; status: active → suspended" */
export function describeChanges(changes: Row['changes']): string {
  if (Array.isArray(changes)) {
    return '';
  }
  return Object.entries(changes)
    .map(([field, [from, to]]) => `${field.replace(/_/g, ' ')}: ${from ?? '∅'} → ${to}`)
    .join('; ');
}

export function plural(count: number, noun: string): string {
  return `${count.toLocaleString()} ${noun}${count === 1 ? '' : 's'}`;
}
