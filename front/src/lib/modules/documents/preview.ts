export type PreviewKind = 'image' | 'pdf';

const images = new Set(['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif']);

export function previewKind(mime: string): PreviewKind | null {
  if (images.has(mime)) return 'image';
  return mime === 'application/pdf' ? 'pdf' : null;
}

/** Only use a trusted public URL supplied by the owning business module. */
export function safePublicUrl(value?: string): string | null {
  if (!value || /[\u0000-\u0020\u007f\\]/.test(value)) return null;
  try {
    const url = new URL(value);
    if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) return null;
    return url.href;
  } catch {
    return null;
  }
}
