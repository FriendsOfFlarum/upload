export type FileTypeConfig = {
  adapter: string;
  template: string;
  permission_label?: string;
  permission_slug?: string;
  /** The slug of the permission it had before, whose groups a new permission is given. */
  permission_from?: string;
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

const MAX_SLUG_LENGTH = 50;

/**
 * The part of a permission's name that comes from its label: "Vidéos & More" → "videos-more".
 *
 * A label that loses more than its spacing and accents that way ("图片", "C++"), or its end, gets a hash as well.
 */
export function permissionSlug(label: string): string {
  const latin = label
    .trim()
    .toLowerCase()
    .replace(/ß/g, 'ss')
    .normalize('NFD')
    .replace(/([a-z])\p{Mn}+/gu, '$1');
  const slug = latin.replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

  if (slug && slug.length <= MAX_SLUG_LENGTH && !/[^a-z0-9\s&,.:_()/-]/.test(latin)) return slug;

  return [slug.slice(0, MAX_SLUG_LENGTH).replace(/-$/, ''), hash(normalizeLabel(label))].filter(Boolean).join('-');
}

/** FNV-1a, in 32 bits. */
function hash(text: string): string {
  return Array.from(text)
    .reduce((hash, character) => Math.imul(hash ^ character.codePointAt(0)!, 0x01000193) >>> 0, 0x811c9dc5)
    .toString(36);
}

/** File types whose labels are the same in this form share a permission. */
function normalizeLabel(label: string | undefined): string {
  return (label ?? '').trim().toLowerCase().normalize('NFC');
}

export type FileTypePermissionRow = {
  config: FileTypeConfig;
  /** As it was before it was edited, for a file type that isn't new. */
  saved?: FileTypeConfig;
};

/** The slug of the permission a file type was saved with. Some have a label and an empty slug. */
function savedSlug({ saved }: FileTypePermissionRow): string | undefined {
  return saved?.permission_label || saved?.permission_slug ? (saved.permission_slug ?? '') : undefined;
}

/**
 * Give each label a permission: the one its file type was saved with, unless another label has that. All at once,
 * so that the order of the edits makes no difference.
 *
 * @param knownSlugs Permissions that have been set up, which have groups of their own.
 */
export function assignPermissions<Row extends FileTypePermissionRow>(rows: Row[], knownSlugs: string[]): Row[] {
  const isRenamed = (row: Row) => normalizeLabel(row.saved?.permission_label) !== normalizeLabel(row.config.permission_label);
  const saved = rows
    .filter(({ config }) => config.permission_label || config.permission_slug)
    .map(savedSlug)
    .filter((slug) => slug !== undefined);
  const slugs = new Map<string, string>();

  rows.forEach((row) => {
    const label = normalizeLabel(row.config.permission_label);
    const slug = savedSlug(row);

    if (label && slug !== undefined && !isRenamed(row) && !slugs.has(label)) slugs.set(label, slug);
  });

  rows.forEach(({ config }, _, all) => {
    const label = normalizeLabel(config.permission_label);

    if (!label || slugs.has(label)) return;

    const before = all.filter((row) => normalizeLabel(row.config.permission_label) === label).map(savedSlug);
    const [only, ...others] = new Set(before.filter((slug) => slug !== undefined));
    const used = [...slugs.values()];

    if (only !== undefined && !others.length && !used.includes(only)) {
      slugs.set(label, only);
    } else {
      slugs.set(label, unusedSlug(permissionSlug(label), [...used, ...saved, ...(only === undefined ? [] : knownSlugs)]));
    }
  });

  return rows.map((row) => {
    const { permission_label } = row.config;
    const slug = slugs.get(normalizeLabel(permission_label));
    const before = savedSlug(row);

    if (slug === undefined) return row;

    const permission =
      before !== undefined && !isRenamed(row)
        ? { permission_slug: row.saved!.permission_slug, permission_from: row.saved!.permission_from }
        : { permission_slug: slug, permission_from: slug === before ? undefined : before };

    return { ...row, config: { ...row.config, ...permission } };
  });
}

function unusedSlug(slug: string, used: string[]): string {
  let unused = slug;

  for (let n = 2; used.includes(unused); n++) {
    unused = `${slug}-${n}`;
  }

  return unused;
}
