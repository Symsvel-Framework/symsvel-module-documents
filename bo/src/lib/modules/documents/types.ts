export type DocumentVisibility = 'public' | 'private';

/** Safe presentation DTO supplied by the owning business module. */
export interface DocumentItem {
  id: string;
  originalName: string;
  mimeType: string;
  size: number;
  visibility: DocumentVisibility;
}
