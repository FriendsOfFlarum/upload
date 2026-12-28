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
export declare function parseFileTypes(json: string | null | undefined): FileTypes;
/**
 * The part of a permission's name that comes from its label: "Vidéos & More" → "videos-more".
 *
 * A label that loses more than its spacing and accents that way ("图片", "C++"), or its end, gets a hash as well.
 */
export declare function permissionSlug(label: string): string;
export type FileTypePermissionRow = {
    config: FileTypeConfig;
    /** As it was before it was edited, for a file type that isn't new. */
    saved?: FileTypeConfig;
};
/**
 * Give each label a permission: the one its file type was saved with, unless another label has that. All at once,
 * so that the order of the edits makes no difference.
 *
 * @param knownSlugs Permissions that have been set up, which have groups of their own.
 */
export declare function assignPermissions<Row extends FileTypePermissionRow>(rows: Row[], knownSlugs: string[]): Row[];
