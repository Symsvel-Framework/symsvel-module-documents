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

<div aria-busy={busy}>
  <label>
    {t('choose')}
    <input bind:this={input} type="file" {accept} disabled={disabled || busy} onchange={choose} />
  </label>
  <button type="button" disabled={disabled || busy || !file || file.size > maxBytes} onclick={upload}>
    {busy ? t('uploading') : t('upload')}
  </button>
  {#if message}
    <p role={message === 'uploaded' ? 'status' : 'alert'}>{t(message)}</p>
  {/if}
</div>
