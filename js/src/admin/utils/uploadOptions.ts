import app from 'flarum/admin/app';

export type DownloadTemplate = { name: string; description: string };

export function uploadMethods(): Record<string, string> {
  return (app.data.settings['fof-upload.availableUploadMethods'] ?? {}) as unknown as Record<string, string>;
}

export function isAdapterAvailable(adapter: string): boolean {
  return uploadMethods()[adapter] !== undefined;
}

export function downloadTemplates(): Record<string, DownloadTemplate> {
  return (app.data.settings['fof-upload.availableTemplates'] ?? {}) as unknown as Record<string, DownloadTemplate>;
}
