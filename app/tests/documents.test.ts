import { describe, expect, it } from 'vitest';
import { moduleId } from '../src/lib/modules/documents';

describe('documents module', () => {
  it('exports its identifier', () => {
    expect(moduleId).toBe('documents');
  });
});
