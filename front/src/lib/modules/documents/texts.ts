import { generatedTranslation } from '../../i18n/generated-translations';

export type DocumentTextKey = 'choose' | 'upload' | 'uploading' | 'uploadFailed' | 'tooLarge' | 'uploaded' | 'empty' | 'select' | 'selected' | 'preview' | 'download' | 'public' | 'private' | 'size' | 'documents' | 'previewLoading' | 'previewFailed' | 'previewUnavailable' | 'previewTooLarge' | 'previewTitle' | 'downloadFailed' | 'downloading';

export function documentText(language?: string | null): (key: DocumentTextKey) => string {
  return (key) => generatedTranslation(language, 'front.documents.' + key) ?? key;
}
