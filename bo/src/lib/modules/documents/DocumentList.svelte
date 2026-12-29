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
  <ul class="bo-stack bo-u-gap-3" aria-label={t('documents')}>
    {#each documents as document (document.id)}
      <li class="bo-panel bo-cluster bo-u-p-3">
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
  ul {list-style:none;padding:0;}
  li {overflow-wrap:anywhere;}
</style>
