import { page } from 'vitest/browser';
import { describe, expect, it, vi } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { DocumentList, DocumentSelector, DocumentUploader, type DocumentItem } from './index';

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
