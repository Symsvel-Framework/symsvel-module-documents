import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';

function catalogue(scope, language) {
  const text = readFileSync(new URL('../../' + scope + '/src/lib/translations/' + language + '.ts', import.meta.url), 'utf8');
  return JSON.parse(text.replace(/^export default\s+/, '').replace(/\s+as const;\s*$/, ''));
}

test('all owned dictionaries are strict JSON with matching nonempty FR and EN keys', () => {
  const reference = Object.keys(catalogue('app', 'en')).sort();
  const boReference = Object.keys(catalogue('bo', 'en')).sort();
  assert.deepEqual(boReference.filter(key => !key.startsWith('policy')), reference);
  assert.ok(boReference.some(key => key.startsWith('policy')));
  for (const scope of ['bo', 'app', 'front']) {
    for (const locale of ['fr', 'en']) {
      const messages = catalogue(scope, locale);
      assert.deepEqual(Object.keys(messages).sort(), scope === 'bo' ? boReference : reference);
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

test('viewer reactive variable names do not shadow Svelte runes', () => {
  for (const scope of ['bo', 'app', 'front']) {
    const source = readFileSync(new URL('../../' + scope + '/src/lib/modules/documents/DocumentViewer.svelte', import.meta.url), 'utf8');
    assert.doesNotMatch(source, /\b(?:let|const|var)\s+(?:state|derived|effect|props|bindable|inspect|host)\b/);
    assert.match(source, /\blet previewState = \$state<PreviewState>/);
  }
});
