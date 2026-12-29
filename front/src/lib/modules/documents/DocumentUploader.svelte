<script lang="ts">
  import { documentText } from './texts';

  let {
    language,
    maxBytes,
    accept = '',
    disabled = false,
    onUpload
  }: {
    language?: string | null;
    maxBytes: number;
    accept?: string;
    disabled?: boolean;
    onUpload: (file: File) => Promise<void>;
  } = $props();

  let file = $state<File | null>(null);
  let input: HTMLInputElement;
  let busy = $state(false);
  let message = $state<'tooLarge' | 'uploadFailed' | 'uploaded' | null>(null);
  const t = $derived(documentText(language));

  function choose(event: Event) {
    const target = event.currentTarget as HTMLInputElement;
    file = target.files?.[0] ?? null;
    message = file && file.size > maxBytes ? 'tooLarge' : null;
  }

  async function upload() {
    if (busy || disabled || !file) return;
    if (file.size > maxBytes) {
      message = 'tooLarge';
      return;
    }
    busy = true;
    message = null;
    try {
      await onUpload(file);
      file = null;
      input.value = '';
      message = 'uploaded';
    } catch {
      message = 'uploadFailed';
    } finally {
      busy = false;
    }
  }
</script>

<div class="form document-upload" aria-busy={busy}>
  <label>
    {t('choose')}
    <input bind:this={input} type="file" {accept} disabled={disabled || busy} onchange={choose} />
  </label>
  <button class="bo-button" type="button" disabled={disabled || busy || !file || file.size > maxBytes} onclick={upload}>
    {busy ? t('uploading') : t('upload')}
  </button>
  {#if message}
    <p role={message === 'uploaded' ? 'status' : 'alert'}>{t(message)}</p>
  {/if}
</div>

<style>
  .document-upload { margin-top: 0; min-width: 0; }
  label { display: grid; gap:var(--bo-space-2,8px); min-width: 0; }
  input[type='file'] { margin: 0; padding:var(--bo-space-2,8px); min-width: 0; }
  input::file-selector-button { font: inherit; font-weight:var(--bo-font-weight-action,650); color: var(--bo-text,#1e293b); background: var(--bo-surface-muted,#f3f5f8); border: 1px solid var(--bo-border,#ccd4df); border-radius:var(--bo-radius-control,8px); padding:var(--bo-space-2,8px) var(--bo-space-3,12px); margin-inline-end:var(--bo-space-2-5,10px); cursor: pointer; }
  input:disabled::file-selector-button { opacity:var(--bo-disabled-opacity,.55); cursor: not-allowed; }
  button { justify-self: start; margin-top: 0; border-radius:var(--bo-radius-control,9px); font: inherit; }
  button:focus-visible { outline:var(--bo-focus-width,2px) solid var(--bo-focus,currentColor); outline-offset:var(--bo-focus-offset,3px); }
  p { margin: 0; }
</style>
