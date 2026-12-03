export type PreviewKind = 'image' | 'pdf';

const images = new Set(['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif']);

export function previewKind(mime: string): PreviewKind | null {
  if (images.has(mime)) return 'image';
  return mime === 'application/pdf' ? 'pdf' : null;
}

/** Only use a trusted public URL supplied by the owning business module. */
export function safePublicUrl(value?: string): string | null {
  if (!value) return null;
  for (const character of value) {
    const code = character.charCodeAt(0);
    if (code <= 32 || code === 127 || character === '\\') return null;
  }
  try {
    const url = new URL(value);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) return null;
    return url.href;
  } catch {
    return null;
  }
}
