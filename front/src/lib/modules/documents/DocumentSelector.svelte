<script lang="ts">
  import type { DocumentItem } from './types';
  import { documentText } from './texts';
  import DocumentViewer from './DocumentViewer.svelte';
  import { previewKind } from './preview';

  let {
    documents,
    selectedId = null,
    language,
    disabled = false,
    onSelect,
    onPreview,
    loadPrivatePreview,
    maxPreviewBytes = 0
  }: {
    documents: readonly DocumentItem[];
    selectedId?: string | null;
    language?: string | null;
    disabled?: boolean;
    onSelect: (document: DocumentItem) => void;
    onPreview?: (document: DocumentItem) => void;
    loadPrivatePreview?: (document: DocumentItem, signal: AbortSignal) => Promise<Blob>;
    maxPreviewBytes?: number;
  } = $props();

  const t = $derived(documentText(language));
</script>

{#if documents.length === 0}
  <p>{t('empty')}</p>
{:else}
  <ul class="document-cards" aria-label={t('documents')}>
    {#each documents as document (document.id)}
      <li class:selected={selectedId === document.id}>
        {#if loadPrivatePreview && previewKind(document.mimeType)==='image'}
          <DocumentViewer {document} {language} {loadPrivatePreview} {maxPreviewBytes} {onPreview} thumbnail/>
        {:else}
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true"><path d="M5 2h9l5 5v15H5z M14 2v6h5 M8 13h8 M8 17h8"/></svg>
        {/if}
        <span>{document.originalName}</span>
        <button class="bo-button bo-button-secondary document-action" type="button" aria-pressed={selectedId === document.id} {disabled} onclick={() => onSelect(document)}>
          {selectedId === document.id ? t('selected') : t('select')}
        </button>
      </li>
    {/each}
  </ul>
{/if}

<style>
  .document-cards {list-style:none;padding:0;margin:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,10rem),1fr));gap:var(--bo-space-3,.75rem);}
  li {display:grid;align-content:start;gap:var(--bo-space-2,.5rem);min-width:0;border:1px solid var(--bo-border,color-mix(in srgb,currentColor 24%,transparent));border-radius:var(--bo-radius-surface,10px);padding:var(--bo-space-3,.65rem);background:var(--bo-surface,transparent);}
  li.selected {border-color:var(--bo-primary,currentColor);}
  span {overflow-wrap:anywhere;min-width:0;}
  .document-action {font:inherit;font-weight:var(--bo-font-weight-medium,600);cursor:pointer;border:1px solid var(--bo-border,color-mix(in srgb,currentColor 24%,transparent));border-radius:var(--bo-radius-control,8px);background:var(--bo-surface,transparent);color:var(--bo-text,currentColor);padding:var(--bo-space-2,.5rem) var(--bo-space-3,.75rem);}
  .document-action:disabled {cursor:not-allowed;opacity:.65;}
  .document-action:focus-visible {outline:var(--bo-focus-width,2px) solid var(--bo-focus,currentColor);outline-offset:var(--bo-focus-offset,2px);}
</style>
