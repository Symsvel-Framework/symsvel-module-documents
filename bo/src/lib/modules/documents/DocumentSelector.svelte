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
  <ul class="document-cards bo-grid bo-u-gap-3" aria-label={t('documents')}>
    {#each documents as document (document.id)}
      <li class="bo-panel bo-u-p-3" class:selected={selectedId === document.id}>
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
  .document-cards {list-style:none;padding:0;margin:0;--bo-grid-min:10rem;grid-template-columns:repeat(auto-fill,minmax(min(100%,var(--bo-grid-min)),1fr));}
  li {display:grid;align-content:start;gap:var(--bo-space-2);min-width:0;}
  li.selected {border-color:var(--bo-primary);}
  span {overflow-wrap:anywhere;min-width:0;}
</style>
