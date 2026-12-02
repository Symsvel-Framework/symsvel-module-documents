<script lang="ts">
  import type { DocumentItem } from './types';
  import { documentText } from './texts';

  let {
    documents,
    selectedId = null,
    language,
    disabled = false,
    onSelect
  }: {
    documents: readonly DocumentItem[];
    selectedId?: string | null;
    language?: string | null;
    disabled?: boolean;
    onSelect: (document: DocumentItem) => void;
  } = $props();

  const t = $derived(documentText(language));
</script>

{#if documents.length === 0}
  <p>{t('empty')}</p>
{:else}
  <ul aria-label={t('documents')}>
    {#each documents as document (document.id)}
      <li>
        <span>{document.originalName}</span>
        <button type="button" aria-pressed={selectedId === document.id} {disabled} onclick={() => onSelect(document)}>
          {selectedId === document.id ? t('selected') : t('select')}
        </button>
      </li>
    {/each}
  </ul>
{/if}
