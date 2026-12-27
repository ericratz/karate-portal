import { act, renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it } from 'vitest';
import { emptyFilters, loadFilters, saveFilters, useRosterFilters } from './rosterFilters';

beforeEach(() => sessionStorage.clear());

describe('roster filters', () => {
  it('starts empty', () => {
    expect(loadFilters('k')).toEqual(emptyFilters);
  });

  it('remembers the dropdowns but not the search text', () => {
    saveFilters('k', { ...emptyFilters, q: 'sarah', status: 'active', rank: '8th Kyu' });
    expect(loadFilters('k')).toEqual({ ...emptyFilters, status: 'active', rank: '8th Kyu' });
  });

  it('keeps the two rosters separate', () => {
    saveFilters('admin', { ...emptyFilters, status: 'active' });
    expect(loadFilters('instructor')).toEqual(emptyFilters);
  });

  it.each(['not json', 'null', '[]', '{"status":5}'])('ignores unusable stored data: %s', (raw) => {
    sessionStorage.setItem('k', raw);
    expect(loadFilters('k')).toEqual(emptyFilters);
  });

  it('survives leaving the page and coming back, until cleared', () => {
    const first = renderHook(() => useRosterFilters('k'));
    act(() => first.result.current.set('status')('active'));
    first.unmount();

    const second = renderHook(() => useRosterFilters('k'));
    expect(second.result.current.filters.status).toBe('active');
    expect(second.result.current.filtering).toBe(true);

    act(() => second.result.current.clear());
    expect(second.result.current.filtering).toBe(false);
    expect(loadFilters('k')).toEqual(emptyFilters);
  });
});
