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
  let state = $state<PreviewState>('previewLoading');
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
      state = 'previewUnavailable';
    } else if (!Number.isSafeInteger(limit) || limit < 1 || !Number.isSafeInteger(current.size) || current.size < 0 || current.size > limit) {
      state = 'previewTooLarge';
    } else if (current.visibility === 'public') {
      url = safePublicUrl(direct);
      state = url ? 'ready' : 'previewUnavailable';
    } else if (!loader) {
      state = 'previewUnavailable';
    } else {
      state = 'previewLoading';
      void (async () => {
        try {
          const blob = await loader(current, controller.signal);
          if (controller.signal.aborted) return;
          if (blob.size !== current.size || blob.size > limit || blob.type !== current.mimeType) {
            state = 'previewFailed';
            return;
          }
          objectUrl = URL.createObjectURL(blob);
          url = objectUrl;
          state = 'ready';
        } catch {
          if (!controller.signal.aborted) state = 'previewFailed';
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

<section aria-label={t('previewTitle')} aria-busy={state === 'previewLoading'}>
  <p>{item.originalName}</p>
  {#if state === 'ready' && url}
    {#if kind === 'image'}
      <img src={url} alt={item.originalName} referrerpolicy="no-referrer" onerror={() => { state = 'previewFailed'; }} />
    {:else if kind === 'pdf'}
      <iframe src={url} title={t('previewTitle')} sandbox="" referrerpolicy="no-referrer"></iframe>
    {/if}
  {:else}
    <p role={state === 'previewFailed' ? 'alert' : 'status'}>{t(state === 'ready' ? 'previewFailed' : state)}</p>
  {/if}
  {#if onDownload}
    <button type="button" disabled={downloading} onclick={download}>
      {downloading ? t('downloading') : t('download')}
    </button>
  {/if}
  {#if downloadFailed}
    <p role="alert">{t('downloadFailed')}</p>
  {/if}
</section>

<style>
  img { max-width: 100%; max-height: 70vh; object-fit: contain; }
  iframe { width: 100%; min-height: 24rem; border: 0; }
</style>
