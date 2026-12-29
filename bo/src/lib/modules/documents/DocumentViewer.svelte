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
    onDownload,
    onPreview,
    thumbnail = false
  }: {
    document: DocumentItem;
    language?: string | null;
    publicUrl?: string;
    maxPreviewBytes: number;
    loadPrivatePreview?: (document: DocumentItem, signal: AbortSignal) => Promise<Blob>;
    onDownload?: (document: DocumentItem) => Promise<void>;
    onPreview?: (document: DocumentItem) => void;
    thumbnail?: boolean;
  } = $props();

  type PreviewState = 'previewLoading' | 'previewFailed' | 'previewUnavailable' | 'previewTooLarge' | 'ready';
  let previewState = $state<PreviewState>('previewLoading');
  let url = $state<string | null>(null);
  let kind = $state<PreviewKind | null>(null);
  let downloading = $state(false);
  let downloadFailed = $state(false);
  const t = $derived(documentText(language));
  let container=$state<HTMLElement>();
  let visible=$state(false);
  $effect(()=>{
    const node=container;
    if(!thumbnail||!node||visible)return;
    if(typeof IntersectionObserver==='undefined'){visible=true;return;}
    const observer=new IntersectionObserver(entries=>{
      if(entries.some(entry=>entry.isIntersecting)){visible=true;observer.disconnect();}
    });
    observer.observe(node);
    return ()=>observer.disconnect();
  });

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
    } else if (thumbnail && supported !== 'image') {
      previewState = 'previewUnavailable';
    } else if (thumbnail && !visible) {
      previewState = 'previewLoading';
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

<section bind:this={container} class:thumbnail aria-label={t('previewTitle')} aria-busy={previewState === 'previewLoading'}>
  {#if !thumbnail}<p>{item.originalName}</p>{/if}
  {#if previewState === 'ready' && url}
    {#if kind === 'image'}
      {#if onPreview}
        <button type="button" class="image-preview" aria-label={t('preview')+' : '+item.originalName} onclick={()=>onPreview?.(item)}>
          <img src={url} alt={item.originalName} referrerpolicy="no-referrer" onerror={() => { previewState = 'previewFailed'; }} />
        </button>
      {:else}
        <img src={url} alt={item.originalName} referrerpolicy="no-referrer" onerror={() => { previewState = 'previewFailed'; }} />
      {/if}
    {:else if kind === 'pdf'}
      <iframe src={url} title={t('previewTitle')} sandbox="" referrerpolicy="no-referrer"></iframe>
    {/if}
  {:else}
    <p role={previewState === 'previewFailed' ? 'alert' : 'status'}>{t(previewState === 'ready' ? 'previewFailed' : previewState)}</p>
  {/if}
  {#if onDownload}
    <div class="form document-download">
      <button class="bo-button" type="button" disabled={downloading} onclick={download}>
        {downloading ? t('downloading') : t('download')}
      </button>
    </div>
  {/if}
  {#if downloadFailed}
    <p role="alert">{t('downloadFailed')}</p>
  {/if}
</section>

<style>
  .thumbnail { aspect-ratio: 4 / 3; display:grid; place-items:center; min-width:0; overflow:hidden; border-radius:var(--bo-radius-surface,8px); background:var(--bo-surface-muted, color-mix(in srgb,currentColor 7%,transparent)); }
  .thumbnail img { width:100%; height:100%; max-height:100%; object-fit:contain; }
  .image-preview {display:block;width:100%;min-width:0;padding:0;border:0;background:transparent;cursor:zoom-in;color:inherit;}
  .image-preview:focus-visible {outline:var(--bo-focus-width,2px) solid var(--bo-focus,currentColor);outline-offset:calc(-1 * var(--bo-focus-offset,2px));}
  .image-preview img {display:block;margin:auto;}
  .thumbnail .image-preview {height:100%;overflow:hidden;}
  .thumbnail p { font-size:.85em; padding:var(--bo-space-2,.5rem); text-align:center; }
  .document-download { margin-top: 0; }
  .document-download button { justify-self: start; border-radius:var(--bo-radius-control,9px); font: inherit; }
  .document-download button:focus-visible { outline:var(--bo-focus-width,2px) solid var(--bo-focus,currentColor); outline-offset:var(--bo-focus-offset,3px); }
  img { max-width: 100%; max-height: 70vh; object-fit: contain; }
  iframe { width: 100%; min-height: 24rem; border: 0; }
</style>
