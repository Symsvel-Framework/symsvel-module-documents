import { page } from 'vitest/browser';
import { describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { safePublicUrl } from './preview';
import { DocumentList, DocumentSelector, DocumentUploader, DocumentViewer, type DocumentItem } from './index';

const item: DocumentItem = { id: 'opaque', originalName: 'notes.txt', mimeType: 'text/plain', size: 12, visibility: 'private' };

describe('Documents reusable components', () => {
  it('renders only the supplied business documents and handles actions', async () => {
    const onDownload = vi.fn();
    render(DocumentList, { documents: [item], language: 'fr', onDownload });
    await expect.element(page.getByText('notes.txt')).toBeVisible();
    await expect.element(page.getByText('Privé', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Télécharger' }).click();
    expect(onDownload).toHaveBeenCalledWith(item);
    await expect.element(page.getByRole('button', { name: 'Télécharger' })).toHaveAttribute('type', 'button');
  });

  it('honors host design tokens without requiring BO-only layout classes', async () => {
    render(DocumentSelector, { documents: [item], language: 'en', onSelect: vi.fn() });
    const card = document.querySelector<HTMLElement>('.document-cards li');
    if (!card) throw new Error('Missing document card');
    card.style.setProperty('--bo-radius-surface', '13px');
    card.style.setProperty('--bo-space-3', '19px');
    expect(getComputedStyle(card).borderRadius).toBe('13px');
    expect(getComputedStyle(card).paddingTop).toBe('19px');
  });

  it('uses the native English fallback and delegates selection', async () => {
    const onSelect = vi.fn();
    render(DocumentSelector, { documents: [item], language: 'de', onSelect });
    const button = page.getByRole('button', { name: 'Select', exact: true });
    await expect.element(button).toHaveAttribute('aria-pressed', 'false');
    await button.click();
    expect(onSelect).toHaveBeenCalledWith(item);
  });

  it('shows selected state and empty lists', async () => {
    const { unmount } = render(DocumentSelector, { documents: [item], selectedId: item.id, onSelect: vi.fn() });
    await expect.element(page.getByRole('button', { name: 'Selected' })).toHaveAttribute('aria-pressed', 'true');
    unmount();
    render(DocumentList, { documents: [], language: 'fr' });
    await expect.element(page.getByText('Aucun document.')).toBeVisible();
  });

  it('prevents oversized files and uploads only on explicit action', async () => {
    const onUpload = vi.fn(async (_file: File) => {});
    render(DocumentUploader, { maxBytes: 4, language: 'en', onUpload });
    const button = page.getByRole('button', { name: 'Upload', exact: true });
    await expect.element(button).toBeDisabled();
    const input = document.querySelector<HTMLInputElement>('input[type=file]');
    if (!input) throw new Error('Missing file input');
    const choose = (content: string) => {
      const transfer = new DataTransfer();
      transfer.items.add(new File([content], 'notes.txt', { type: 'text/plain' }));
      input.files = transfer.files;
      input.dispatchEvent(new Event('change', { bubbles: true }));
    };
    choose('too long');
    await expect.element(page.getByRole('alert')).toHaveTextContent('The file exceeds the maximum permitted size.');
    await expect.element(button).toBeDisabled();
    expect(onUpload).not.toHaveBeenCalled();
    choose('ok');
    await expect.element(button).toBeEnabled();
    expect(onUpload).not.toHaveBeenCalled();
    await button.click();
    await expect.element(page.getByRole('status')).toHaveTextContent('File uploaded.');
    expect(onUpload).toHaveBeenCalledTimes(1);
    expect(onUpload.mock.calls[0][0].name).toBe('notes.txt');
    await expect.element(button).toBeDisabled();
  });
});

describe('Document viewer', () => {
  it('rejects every ASCII control character, space, DEL and backslash in public URLs', () => {
    for (const code of [...Array.from({ length: 33 }, (_, index) => index), 127, 92]) {
      const character = String.fromCharCode(code);
      expect(safePublicUrl('https://example.test/a' + character + 'b.png')).toBeNull();
      expect(safePublicUrl(character + 'https://example.test/a.png')).toBeNull();
    }
    expect(safePublicUrl('https://example.test/a%20b.png')).toBe('https://example.test/a%20b.png');
    expect(safePublicUrl('https://name:secret@example.test/a.png')).toBeNull();
    expect(safePublicUrl('javascript:alert(1)')).toBeNull();
  });

  const png = Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg=='), (c) => c.charCodeAt(0));
  const image: DocumentItem = { ...item, originalName: 'image.png', mimeType: 'image/png', size: png.byteLength };
  const makeBlob = () => new Blob([png], { type: 'image/png' });

  it('uses the authorized private loader, never a public URL, and revokes its object URL', async () => {
    const loadPrivatePreview = vi.fn(async (_item: DocumentItem, _signal: AbortSignal) => makeBlob());
    const revoke = vi.spyOn(URL, 'revokeObjectURL');
    try {
      const { unmount } = render(DocumentViewer, { document: image, publicUrl: 'https://example.test/never.png', maxPreviewBytes: 1024, loadPrivatePreview });
      const img = page.getByRole('img', { name: image.originalName });
      await expect.element(img).toBeVisible();
      const src = document.querySelector('img')?.getAttribute('src');
      expect(src).toMatch(/^blob:/);
      expect(loadPrivatePreview).toHaveBeenCalledOnce();
      unmount();
      expect(revoke).toHaveBeenCalledWith(src);
      expect(loadPrivatePreview.mock.calls[0][1].aborted).toBe(true);
    } finally {
      revoke.mockRestore();
    }
  });

  it('renders image selection cards with private thumbnails, never document previews', async () => {
    const loadPrivatePreview = vi.fn(async () => makeBlob());
    render(DocumentSelector,{documents:[image,{...item,id:'pdf',mimeType:'application/pdf'}],maxPreviewBytes:1024,loadPrivatePreview,onSelect:vi.fn()});
    await expect.element(page.getByRole('img',{name:image.originalName})).toBeVisible();
    expect(loadPrivatePreview).toHaveBeenCalledOnce();
    expect(document.querySelector('iframe')).toBeNull();
    expect(document.querySelectorAll('.document-cards li')).toHaveLength(2);
    expect(document.querySelector('.document-action')?.classList.contains('bo-button')).toBe(true);
  });

  it('delegates an authorized image thumbnail click without selecting the document', async () => {
    const onPreview=vi.fn(), onSelect=vi.fn();
    render(DocumentSelector,{documents:[image],language:'en',maxPreviewBytes:1024,loadPrivatePreview:async()=>makeBlob(),onPreview,onSelect});
    const img=page.getByRole('img',{name:image.originalName});
    await expect.element(img).toBeVisible();
    await img.click();
    expect(onPreview).toHaveBeenCalledExactlyOnceWith(image);
    expect(onSelect).not.toHaveBeenCalled();
    await page.getByRole('button',{name:'Select',exact:true}).click();
    expect(onSelect).toHaveBeenCalledExactlyOnceWith(image);
  });

  it('uses direct HTTP for public images without calling a private loader', async () => {
    const loadPrivatePreview = vi.fn(async () => makeBlob());
    const url = 'https://example.test/public.png';
    render(DocumentViewer, { document: { ...image, visibility: 'public' }, publicUrl: url, maxPreviewBytes: 1024, loadPrivatePreview });
    expect(document.querySelector('img')?.getAttribute('src')).toBe(url);
    expect(loadPrivatePreview).not.toHaveBeenCalled();
  });

  it('rejects unsafe types, oversized files and mismatched private blobs', async () => {
    const loadPrivatePreview = vi.fn(async () => makeBlob());
    const { unmount } = render(DocumentViewer, { document: { ...image, mimeType: 'image/svg+xml' }, maxPreviewBytes: 1024, loadPrivatePreview });
    await expect.element(page.getByText('Preview is not available for this file.')).toBeVisible();
    expect(loadPrivatePreview).not.toHaveBeenCalled();
    unmount();
    const next = render(DocumentViewer, { document: image, maxPreviewBytes: 1, loadPrivatePreview });
    await expect.element(page.getByText('The file is too large to preview.')).toBeVisible();
    next.unmount();
    render(DocumentViewer, { document: image, maxPreviewBytes: 1024, loadPrivatePreview: async () => new Blob(['wrong'], { type: 'text/html' }) });
    await expect.element(page.getByRole('alert')).toHaveTextContent('The preview could not be loaded.');
  });

  it('aborts in-flight private previews when unmounted', async () => {
    let captured: AbortSignal | undefined;
    let finish: ((blob: Blob) => void) | undefined;
    const loadPrivatePreview = (_item: DocumentItem, signal: AbortSignal) => {
      captured = signal;
      return new Promise<Blob>((resolve) => { finish = resolve; });
    };
    const create = vi.spyOn(URL, 'createObjectURL');
    try {
      const { unmount } = render(DocumentViewer, { document: image, maxPreviewBytes: 1024, loadPrivatePreview });
      await expect.element(page.getByText('Loading preview…')).toBeVisible();
      unmount();
      expect(captured?.aborted).toBe(true);
      finish?.(makeBlob());
      await Promise.resolve();
      expect(create).not.toHaveBeenCalled();
    } finally {
      create.mockRestore();
    }
  });

  it('keeps PDF previews sandboxed and delegates explicit downloads', async () => {
    const pdf: DocumentItem = { ...item, originalName: 'file.pdf', mimeType: 'application/pdf', size: 12, visibility: 'public' };
    const onDownload = vi.fn(async () => {});
    render(DocumentViewer, { document: pdf, publicUrl: 'https://example.test/file.pdf', maxPreviewBytes: 1024, onDownload });
    await expect.element(page.getByTitle('Document preview')).toHaveAttribute('sandbox', '');
    await expect.element(page.getByTitle('Document preview')).toHaveAttribute('src', 'https://example.test/file.pdf');
    await page.getByRole('button', { name: 'Download' }).click();
    expect(onDownload).toHaveBeenCalledWith(pdf);
  });
});
