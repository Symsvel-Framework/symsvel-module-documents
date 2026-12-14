import { describe, expect, it } from 'vitest';
import { policyText, policyDraft, policyInput, readPolicySnapshot, presetNames } from './image-policy';

describe('native image policy presentation', () => {
  const policy = {
    maxWidth: 6000, maxHeight: 6000, maxBytes: 10485761,
    presets: Object.fromEntries(presetNames.map(name => [name, { width: 160, height: 160, active: true }]))
  };
  it('round-trips exact bytes including fractional MiB, and rejects invalid input', () => {
    const snapshot = readPolicySnapshot({ data: { policy, revision: 'a'.repeat(64) } });
    const draft = policyDraft(snapshot.policy);
    expect(policyInput(draft)).toEqual(policy);
    draft.maxWidth = undefined;
    expect(policyInput(draft)).toBeNull();
    expect(() => readPolicySnapshot({ data: { policy, revision: 'invalid' } })).toThrow();
  });
  it('uses the owned dictionary with English fallback', () => {
    expect(policyText('fr', 'policyTitle')).toBe('Formats d’images');
    expect(policyText('de', 'policyTitle')).toBe('Image formats');
  });
});
