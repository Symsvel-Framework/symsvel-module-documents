<script lang="ts">
  import type { DocumentItem } from './types';
  import { documentText } from './texts';
  import { previewKind, safePublicUrl, type PreviewKind } from './preview';

  let {
    document: item,
    language,
    publicUrl,
    maxPreviewBytes,
    loadPrivatePreview,
    onDownload
  }: {
    document: DocumentItem;
    language?: string | null;
    publicUrl?: string;
    maxPreviewBytes: number;
    loadPrivatePreview?: (document: DocumentItem, signal: AbortSignal) => Promise<Blob>;
    onDownload?: (document: DocumentItem) => Promise<void>;
  } = $props();

  type PreviewState = 'previewLoading' | 'previewFailed' | 'previewUnavailable' | 'previewTooLarge' | 'ready';
  let previewState = $state<PreviewState>('previewLoading');
  let url = $state<string | null>(null);
  let kind = $state<PreviewKind | null>(null);
  let downloading = $state(false);
  let downloadFailed = $state(false);
  const t = $derived(documentText(language));

  $effect(() => {
    const current = item;
    const loader = loadPrivatePreview;
    const direct = publicUrl;
    const limit = maxPreviewBytes;
    const supported = previewKind(current.mimeType);
    const controller = new AbortController();
    let objectUrl: string | null = null;

    url = null;
    kind = supported;
    if (!supported) {
      previewState = 'previewUnavailable';
    } else if (!Number.isSafeInteger(limit) || limit < 1 || !Number.isSafeInteger(current.size) || current.size < 0 || current.size > limit) {
      previewState = 'previewTooLarge';
    } else if (current.visibility === 'public') {
      const resolvedUrl = safePublicUrl(direct);
      url = resolvedUrl;
      previewState = resolvedUrl ? 'ready' : 'previewUnavailable';
    } else if (!loader) {
      previewState = 'previewUnavailable';
    } else {
      previewState = 'previewLoading';
      void (async () => {
        try {
          const blob = await loader(current, controller.signal);
          if (controller.signal.aborted) return;
          if (blob.size !== current.size || blob.size > limit || blob.type !== current.mimeType) {
            previewState = 'previewFailed';
            return;
          }
          objectUrl = URL.createObjectURL(blob);
          url = objectUrl;
          previewState = 'ready';
        } catch {
          if (!controller.signal.aborted) previewState = 'previewFailed';
        }
      })();
    }

    return () => {
      controller.abort();
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  });

  async function download() {
    if (!onDownload || downloading) return;
    downloading = true;
    downloadFailed = false;
    try {
      await onDownload(item);
    } catch {
      downloadFailed = true;
    } finally {
      downloading = false;
    }
  }
</script>

<section aria-label={t('previewTitle')} aria-busy={previewState === 'previewLoading'}>
  <p>{item.originalName}</p>
  {#if previewState === 'ready' && url}
    {#if kind === 'image'}
      <img src={url} alt={item.originalName} referrerpolicy="no-referrer" onerror={() => { previewState = 'previewFailed'; }} />
    {:else if kind === 'pdf'}
      <iframe src={url} title={t('previewTitle')} sandbox="" referrerpolicy="no-referrer"></iframe>
    {/if}
  {:else}
    <p role={previewState === 'previewFailed' ? 'alert' : 'status'}>{t(previewState === 'ready' ? 'previewFailed' : previewState)}</p>
  {/if}
  {#if onDownload}
    <div class="form document-download">
      <button type="button" disabled={downloading} onclick={download}>
        {downloading ? t('downloading') : t('download')}
      </button>
    </div>
  {/if}
  {#if downloadFailed}
    <p role="alert">{t('downloadFailed')}</p>
  {/if}
</section>

<style>
  .document-download { margin-top: 0; }
  .document-download button { justify-self: start; border-radius: 9px; font: inherit; }
  .document-download button:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
  img { max-width: 100%; max-height: 70vh; object-fit: contain; }
  iframe { width: 100%; min-height: 24rem; border: 0; }
</style>
