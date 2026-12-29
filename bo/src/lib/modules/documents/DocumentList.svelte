<script lang="ts">
  import type { DocumentItem } from './types';
  import { documentText } from './texts';

  let {
    documents,
    language,
    onPreview,
    onDownload
  }: {
    documents: readonly DocumentItem[];
    language?: string | null;
    onPreview?: (document: DocumentItem) => void;
    onDownload?: (document: DocumentItem) => void;
  } = $props();

  const t = $derived(documentText(language));
  const numberFormat = $derived(createNumberFormat(language));

  function createNumberFormat(locale?: string | null) {
    try {
      return new Intl.NumberFormat(locale?.replace(/_/g, '-') || 'en', { style: 'unit', unit: 'byte' });
    } catch {
      return new Intl.NumberFormat('en', { style: 'unit', unit: 'byte' });
    }
  }
</script>

{#if documents.length === 0}
  <p>{t('empty')}</p>
{:else}
  <ul aria-label={t('documents')}>
    {#each documents as document (document.id)}
      <li>
        <span>{document.originalName}</span>
        <span>{t(document.visibility)}</span>
        <span>{t('size')}: {numberFormat.format(document.size)}</span>
        {#if onPreview}
          <button class="bo-button bo-button-secondary document-action" type="button" onclick={() => onPreview?.(document)}>{t('preview')}</button>
        {/if}
        {#if onDownload}
          <button class="bo-button bo-button-secondary document-action" type="button" onclick={() => onDownload?.(document)}>{t('download')}</button>
        {/if}
      </li>
    {/each}
  </ul>
{/if}

<style>
  ul {list-style:none;padding:0;display:grid;gap:var(--bo-space-3,.75rem);}
  li {display:flex;align-items:center;flex-wrap:wrap;gap:var(--bo-space-3,.75rem);border:1px solid var(--bo-border,color-mix(in srgb,currentColor 24%,transparent));border-radius:var(--bo-radius-surface,10px);padding:var(--bo-space-3,.75rem);overflow-wrap:anywhere;}
  .document-action {font:inherit;font-weight:var(--bo-font-weight-medium,600);cursor:pointer;border:1px solid var(--bo-border,color-mix(in srgb,currentColor 24%,transparent));border-radius:var(--bo-radius-control,8px);background:var(--bo-surface,transparent);color:var(--bo-text,currentColor);padding:var(--bo-space-2,.5rem) var(--bo-space-3,.75rem);}
  .document-action:focus-visible {outline:var(--bo-focus-width,2px) solid var(--bo-focus,currentColor);outline-offset:var(--bo-focus-offset,2px);}
</style>
