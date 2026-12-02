import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';

function catalogue(scope, language) {
  const text = readFileSync(new URL('../../' + scope + '/src/lib/translations/' + language + '.ts', import.meta.url), 'utf8');
  return JSON.parse(text.replace(/^export default\s+/, '').replace(/\s+as const;\s*$/, ''));
}

test('all owned dictionaries are strict JSON with matching nonempty FR and EN keys', () => {
  const reference = Object.keys(catalogue('bo', 'en')).sort();
  for (const scope of ['bo', 'app', 'front']) {
    for (const locale of ['fr', 'en']) {
      const messages = catalogue(scope, locale);
      assert.deepEqual(Object.keys(messages).sort(), reference);
      for (const text of Object.values(messages)) assert.ok(typeof text === 'string' && text.trim());
    }
  }
});

test('common components remain identical in every scope', () => {
  for (const file of ['types.ts', 'index.ts', 'DocumentUploader.svelte', 'DocumentList.svelte', 'DocumentSelector.svelte', 'DocumentViewer.svelte', 'preview.ts']) {
    const source = (scope) => readFileSync(new URL('../../' + scope + '/src/lib/modules/documents/' + file, import.meta.url), 'utf8');
    assert.equal(source('bo'), source('app'));
    assert.equal(source('bo'), source('front'));
  }
});
