export type DownloadTemplate = {
    name: string;
    description: string;
};
export declare function uploadMethods(): Record<string, string>;
export declare function isAdapterAvailable(adapter: string): boolean;
export declare function downloadTemplates(): Record<string, DownloadTemplate>;
