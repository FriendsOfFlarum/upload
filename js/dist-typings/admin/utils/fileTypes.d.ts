export type FileTypeConfig = {
    adapter: string;
    template: string;
    permission_label?: string;
    permission_slug?: string;
};
export type FileTypes = Record<string, FileTypeConfig>;
/** Read the `fof-upload.mimeTypes` setting, in the order its patterns are matched. */
export declare function parseFileTypes(json: string | null | undefined): FileTypes;
/**
 * The part of a permission's name that comes from its label: "Vidéos & More" → "videos-more".
 */
export declare function permissionSlug(label: string): string;
