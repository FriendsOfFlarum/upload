export type FileTypeConfig = {
  adapter: string;
  template: string;
  permission_label?: string;
  permission_slug?: string;
};

export type FileTypes = Record<string, FileTypeConfig>;

/** Read the `fof-upload.mimeTypes` setting, in the order its patterns are matched. */
export function parseFileTypes(json: string | null | undefined): FileTypes {
  let saved: unknown;

  try {
    saved = JSON.parse(json || '{}');
  } catch {
    saved = {};
  }

  const entries = Object.entries((saved ?? {}) as Record<string, FileTypeConfig | string>);

  // Old configurations hold only the adapter.
  return Object.fromEntries(
    entries.map(([pattern, config]) => [pattern, typeof config === 'string' ? { adapter: config, template: 'file' } : config])
  );
}

/**
 * The part of a permission's name that comes from its label: "Vidéos & More" → "videos-more".
 */
export function permissionSlug(label: string): string {
  return label
    .replace(/ß/g, 'ss')
    .normalize('NFD')
    .replace(/\p{Mn}/gu, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-|-$/g, '');
}
