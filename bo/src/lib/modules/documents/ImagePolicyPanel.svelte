<script lang="ts">
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import Button from '../../components/Button.svelte';
  import Alert from '../../components/Alert.svelte';
  import { ApiError } from '../../api/client';
  import { boApi } from '../../api/session';
  import { uiLanguage } from '../../api/locales';
  import { imagePolicyPath, policyText, presetNames, presetLabels, policyDraft, policyInput, readPolicySnapshot } from './image-policy';

  let { embedded = false }: { embedded?: boolean } = $props();
  const locale = $derived($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language));
  const t = $derived((key: string) => policyText(locale, key));
  let draft = $state(policyDraft());
  let revision = $state('');
  let loading = $state(false);
  let saving = $state(false);
  let conflict = $state(false);
  let message = $state('');
  let error = $state('');
  let baseline = $state('');
  const input = $derived(policyInput(draft));
  const dirty = $derived(input !== null && JSON.stringify(input) !== baseline);
  let lifetime: AbortController | undefined;

  function accept(response: unknown): void {
    const snapshot = readPolicySnapshot(response);
    draft = policyDraft(snapshot.policy);
    revision = snapshot.revision;
    baseline = JSON.stringify(snapshot.policy);
    conflict = false;
  }

  function explain(cause: unknown): void {
    if (lifetime?.signal.aborted) return;
    if (cause instanceof ApiError) {
      if (cause.status === 401 || cause.status === 403) {
        draft = policyDraft();
        revision = '';
        baseline = '';
        error = cause.status === 401 ? 'policySession' : 'policyForbidden';
        if (cause.status === 401) void goto(resolve('/login'), { replaceState: true });
        return;
      }
      if (cause.status === 409) { conflict = true; error = 'policyConflict'; return; }
      if (cause.status === 400) { error = 'policyInvalid'; return; }
    }
    error = 'policyFailure';
  }

  async function load(): Promise<void> {
    if (loading || saving || !lifetime) return;
    loading = true;
    error = '';
    message = '';
    revision = '';
    baseline = '';
    draft = policyDraft();
    try {
      const response = await boApi<unknown>(imagePolicyPath, { signal: lifetime.signal });
      if (!lifetime.signal.aborted) accept(response);
    } catch (cause) {
      explain(cause);
    } finally {
      loading = false;
    }
  }

  async function save(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (!revision || conflict || saving || loading || !dirty || !lifetime) return;
    const policy = policyInput(draft);
    if (!policy) { error = 'policyInvalid'; return; }
    saving = true;
    error = '';
    message = '';
    try {
      const response = await boApi<unknown>(imagePolicyPath, {
        method: 'PUT', body: JSON.stringify({ policy, revision }), signal: lifetime.signal
      });
      if (!lifetime.signal.aborted) {
        accept(response);
        message = 'policySaved';
      }
    } catch (cause) {
      explain(cause);
      // A transport failure may have happened after commit. Require reload.
      if (error === 'policyFailure') conflict = true;
    } finally {
      saving = false;
    }
  }

  onMount(() => {
    lifetime = new AbortController();
    void load();
    return () => lifetime?.abort();
  });
</script>

<div class="image-policy bo-stack bo-u-gap-3">
  {#if !embedded}<h2>{t('policyTitle')}</h2>{/if}
  <p>{t('policyIntro')}</p>
  <Alert kind="info">{t('policyPending')}</Alert>
  {#if error}<Alert kind="error">{t(error)}</Alert>{/if}
  {#if message}<Alert kind="success">{t(message)}</Alert>{/if}
  {#if loading}<p role="status">{t('policyLoading')}</p>{/if}
  <form class="bo-form bo-u-gap-4" onsubmit={save}>
    {#if revision}
      <fieldset class="bo-panel bo-fieldset bo-u-p-3" disabled={loading || saving || conflict}>
        <legend>{t('policyLimits')}</legend>
        <div class="dimensions bo-grid bo-u-gap-3">
          <label class="bo-stack bo-u-gap-2" for="image-max-width"><span class="bo-label">{t('policyMaxWidth')}</span><input class="bo-control" id="image-max-width" type="number" min="1" max="32768" step="1" required bind:value={draft.maxWidth} /></label>
          <label class="bo-stack bo-u-gap-2" for="image-max-height"><span class="bo-label">{t('policyMaxHeight')}</span><input class="bo-control" id="image-max-height" type="number" min="1" max="32768" step="1" required bind:value={draft.maxHeight} /></label>
          <label class="bo-stack bo-u-gap-2" for="image-max-mib"><span class="bo-label">{t('policyMaxWeight')}</span><input class="bo-control" id="image-max-mib" type="number" min={1 / 1048576} max="256" step="any" required bind:value={draft.maxMiB} /></label>
        </div>
      </fieldset>
      <fieldset class="bo-panel bo-fieldset bo-u-p-3" disabled={loading || saving || conflict}>
        <legend>{t('policyCoverImage')}</legend>
        <div class="dimensions bo-grid bo-u-gap-3">
          <label class="bo-stack bo-u-gap-2" for="image-cover-max-width"><span class="bo-label">{t('policyMaxWidth')}</span><input class="bo-control" id="image-cover-max-width" type="number" min="1" max="32768" step="1" required bind:value={draft.coverMaxWidth} /></label>
        </div>
        <p>{t('policyCoverNote')}</p>
      </fieldset>
      <fieldset class="bo-panel bo-fieldset bo-u-p-3" disabled={loading || saving || conflict}>
        <legend>{t('policyVariants')}</legend>
        <div class="presets bo-grid bo-u-gap-3">
          {#each presetNames as name (name)}
            <fieldset class="preset bo-panel bo-fieldset bo-stack bo-u-p-3" data-image-preset={name}>
              <legend>{t(presetLabels[name])}</legend>
              <label class="active bo-cluster bo-u-gap-2"><input type="checkbox" bind:checked={draft.presets[name].active} /> {t('policyActive')}</label>
              <div class="dimensions bo-grid bo-u-gap-3">
                <label class="bo-stack bo-u-gap-2" for={'image-' + name + '-width'}><span class="bo-label">{t('policyWidth')}</span><input class="bo-control" id={'image-' + name + '-width'} type="number" min="1" max="32768" step="1" required bind:value={draft.presets[name].width} /></label>
                <label class="bo-stack bo-u-gap-2" for={'image-' + name + '-height'}><span class="bo-label">{t('policyHeight')}</span><input class="bo-control" id={'image-' + name + '-height'} type="number" min="1" max="32768" step="1" required bind:value={draft.presets[name].height} /></label>
              </div>
            </fieldset>
          {/each}
        </div>
        <p>{t('policyNote')}</p>
      </fieldset>
    {/if}
    <div class="actions bo-cluster bo-u-gap-2">
      <Button variant="secondary" onclick={load} disabled={loading || saving}>{t('policyReload')}</Button>
      <Button type="submit" disabled={!revision || !input || !dirty || conflict || loading || saving} loading={saving}>{t('policySave')}</Button>
    </div>
  </form>
</div>

<style>
  p { margin: 0; color: var(--bo-muted); }
  legend { font-weight: var(--bo-font-weight-medium); padding: 0 var(--bo-space-1-5); }
  .dimensions { --bo-grid-min: 150px; }
  .presets { --bo-grid-min: 230px; }
  fieldset > p { margin-top: var(--bo-space-3); }
  .actions { justify-content: flex-end; }
</style>
