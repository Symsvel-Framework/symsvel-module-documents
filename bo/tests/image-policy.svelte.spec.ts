import { describe, expect, it } from 'vitest';
import { policyText, policyDraft, policyInput, readPolicySnapshot, presetNames } from './image-policy';

describe('native image policy presentation', () => {
  const policy = {
    maxWidth: 6000, maxHeight: 6000, maxBytes: 10485761, coverMaxWidth: 1920,
    presets: Object.fromEntries(presetNames.map(name => [name, { width: 160, height: 160, active: true }]))
  };
  it('round-trips exact bytes including fractional MiB, and rejects invalid input', () => {
    const snapshot = readPolicySnapshot({ data: { policy, revision: 'a'.repeat(64) } });
    const draft = policyDraft(snapshot.policy);
    expect(policyInput(draft)).toEqual(policy);
    draft.coverMaxWidth = 0;
    expect(policyInput(draft)).toBeNull();
    draft.coverMaxWidth = 2560;
    expect(policyInput(draft)?.coverMaxWidth).toBe(2560);
    expect(() => readPolicySnapshot({ data: { policy: { ...policy, coverMaxWidth: null }, revision: 'a'.repeat(64) } })).toThrow();
    draft.maxWidth = undefined;
    expect(policyInput(draft)).toBeNull();
    expect(() => readPolicySnapshot({ data: { policy, revision: 'invalid' } })).toThrow();
  });
  it('uses the owned dictionary with English fallback', () => {
    expect(policyText('fr', 'policyTitle')).toBe('Formats d’images');
    expect(policyText('de', 'policyTitle')).toBe('Image formats');
    expect(policyText('fr', 'policyCoverImage')).toBe('Image de couverture');
    expect(policyText('de', 'policyCoverImage')).toBe('Cover image');
  });
});
