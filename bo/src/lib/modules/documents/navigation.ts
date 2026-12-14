import ImagePolicyPanel from './ImagePolicyPanel.svelte';
import { imagePolicyPath, policyText } from './image-policy';

export const settingsPanel = {
  id: 'documents',
  title: (locale: string) => policyText(locale, 'policyTitle'),
  probe: imagePolicyPath,
  component: ImagePolicyPanel
} as const;
