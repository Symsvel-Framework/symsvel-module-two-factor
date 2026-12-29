import { describe, expect, it } from 'vitest';
import fr from '../../translations/two-factor/fr';
import en from '../../translations/two-factor/en';

describe('BO 2FA dictionaries', () => {
  it('keeps the same nonempty French and English keys', () => {
    expect(Object.keys(fr).sort()).toEqual(Object.keys(en).sort());
    expect(Object.values(fr).every(value => typeof value === 'string' && value.trim().length > 0)).toBe(true);
    expect(Object.values(en).every(value => typeof value === 'string' && value.trim().length > 0)).toBe(true);
  });
});
