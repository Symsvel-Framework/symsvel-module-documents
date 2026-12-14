import { generatedTranslation } from '../../i18n/generated-translations';

export const imagePolicyPath = '/apibo/documents/image-policy';
export const presetNames = ['thumbnail', 'list', 'cover', 'modal'] as const;
export type PresetName = (typeof presetNames)[number];
export type Preset = { width: number; height: number; active: boolean };
export type ImagePolicy = { maxWidth: number; maxHeight: number; maxBytes: number; coverMaxWidth: number; presets: Record<PresetName, Preset> };
export type ImagePolicySnapshot = { policy: ImagePolicy; revision: string };
export type PolicyDraft = {
  maxWidth: number | undefined; maxHeight: number | undefined; maxMiB: number | undefined; coverMaxWidth: number | undefined;
  presets: Record<PresetName, { width: number | undefined; height: number | undefined; active: boolean }>;
};
export const presetLabels = { thumbnail: 'policyThumbnail', list: 'policyList', cover: 'policyCover', modal: 'policyModal' } as const;

export function policyText(locale: string | null | undefined, key: string): string {
  return generatedTranslation(locale, 'bo.documents.' + key) ?? key;
}

const mib = 1024 * 1024;
function integer(value: unknown, maximum: number): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 1 && value <= maximum;
}
function record(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}
export function readPolicySnapshot(response: unknown): ImagePolicySnapshot {
  if (!record(response) || !record(response.data)) throw new Error('invalid_image_policy');
  const { policy, revision } = response.data;
  if (!record(policy) || typeof revision !== 'string' || !/^[a-f0-9]{64}$/.test(revision)
      || !integer(policy.maxWidth, 32768) || !integer(policy.maxHeight, 32768)
      || !integer(policy.maxBytes, 256 * mib) || !integer(policy.coverMaxWidth, 32768) || !record(policy.presets)
      || Object.keys(policy.presets).length !== presetNames.length) throw new Error('invalid_image_policy');
  const presets = {} as Record<PresetName, Preset>;
  for (const name of presetNames) {
    const p = policy.presets[name];
    if (!record(p) || !integer(p.width, 32768) || !integer(p.height, 32768) || typeof p.active !== 'boolean') throw new Error('invalid_image_policy');
    presets[name] = { width: p.width, height: p.height, active: p.active };
  }
  return { revision, policy: { maxWidth: policy.maxWidth, maxHeight: policy.maxHeight, maxBytes: policy.maxBytes, coverMaxWidth: policy.coverMaxWidth, presets } };
}
export function policyDraft(policy?: ImagePolicy): PolicyDraft {
  const presets = {} as PolicyDraft['presets'];
  for (const name of presetNames) {
    const p = policy?.presets[name];
    presets[name] = { width: p?.width, height: p?.height, active: p?.active ?? false };
  }
  return { maxWidth: policy?.maxWidth, maxHeight: policy?.maxHeight, maxMiB: policy ? policy.maxBytes / mib : undefined, coverMaxWidth: policy?.coverMaxWidth, presets };
}
export function policyInput(draft: PolicyDraft): ImagePolicy | null {
  const maxBytes = (draft.maxMiB ?? 0) * mib;
  if (!integer(draft.maxWidth, 32768) || !integer(draft.maxHeight, 32768) || !integer(maxBytes, 256 * mib) || !integer(draft.coverMaxWidth, 32768)) return null;
  const presets = {} as Record<PresetName, Preset>;
  for (const name of presetNames) {
    const p = draft.presets[name];
    if (!integer(p.width, 32768) || !integer(p.height, 32768) || typeof p.active !== 'boolean') return null;
    presets[name] = { width: p.width, height: p.height, active: p.active };
  }
  return { maxWidth: draft.maxWidth, maxHeight: draft.maxHeight, maxBytes, coverMaxWidth: draft.coverMaxWidth, presets };
}
