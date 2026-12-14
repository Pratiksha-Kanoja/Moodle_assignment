import { describe, expect, it } from 'vitest';
import { describeChanges, plural } from './format';
import { rowsUrl } from './api';

describe('describeChanges', () => {
  it('lists each changed field with its old and new value', () => {
    expect(describeChanges({ role: ['student', 'teacher'], first_name: [null, 'Ana'] })).toBe(
      'role: student → teacher; first name: ∅ → Ana',
    );
  });

  it('treats the PHP empty array as no changes', () => {
    expect(describeChanges([])).toBe('');
  });
});

describe('rowsUrl', () => {
  it('encodes filters as comma lists', () => {
    const url = rowsUrl('abc', { stage: 'preview', actions: ['skip', 'conflict'], reasons: [], q: 'a&b', offset: 0, limit: 50 });
    expect(url).toBe('/api/imports/abc/rows?stage=preview&action=skip%2Cconflict&reason=&q=a%26b&offset=0&limit=50');
  });
});

describe('plural', () => {
  it('pluralises', () => {
    expect(plural(1, 'row')).toBe('1 row');
    expect(plural(2000, 'row')).toBe('2,000 rows');
  });
});
