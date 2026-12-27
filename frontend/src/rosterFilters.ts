// Roster filter state shared by the admin and instructor rosters. The dropdowns
// are remembered in sessionStorage, so Roster → Attendance → Roster comes back
// as it was left; they reset when the browser tab closes. The search text is
// deliberately not remembered — it is a one-off lookup, and a forgotten search
// makes the roster look as if people are missing.

import { useState } from 'react';

export interface RosterFilters {
  q: string;
  status: string;
  login: string;
  rank: string;
  waiver: string;
  att: string;
}

export const emptyFilters: RosterFilters = {
  q: '', status: '', login: '', rank: '', waiver: '', att: '',
};

const REMEMBERED = ['status', 'login', 'rank', 'waiver', 'att'] as const;

export function loadFilters(storageKey: string): RosterFilters {
  const filters = { ...emptyFilters };
  try {
    const saved: unknown = JSON.parse(sessionStorage.getItem(storageKey) ?? '{}');
    if (typeof saved === 'object' && saved !== null) {
      for (const key of REMEMBERED) {
        const value = (saved as Record<string, unknown>)[key];
        if (typeof value === 'string') filters[key] = value;
      }
    }
  } catch {
    // Storage blocked or unreadable — start with no filters
  }
  return filters;
}

export function saveFilters(storageKey: string, filters: RosterFilters): void {
  try {
    sessionStorage.setItem(
      storageKey,
      JSON.stringify(Object.fromEntries(REMEMBERED.map((key) => [key, filters[key]]))),
    );
  } catch {
    // Storage blocked — the filters still work, they just won't be remembered
  }
}

export function useRosterFilters(storageKey: string) {
  const [filters, setFilters] = useState(() => loadFilters(storageKey));

  const update = (next: RosterFilters) => {
    setFilters(next);
    saveFilters(storageKey, next);
  };

  return {
    filters,
    filtering: Object.values(filters).some((v) => v !== ''),
    set: (key: keyof RosterFilters) => (value: string) => update({ ...filters, [key]: value }),
    clear: () => update(emptyFilters),
  };
}
