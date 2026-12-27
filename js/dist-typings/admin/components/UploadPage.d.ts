import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import type { ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import type { SettingsComponentOptions } from 'flarum/admin/components/AdminPage';
import type { ResetSettingItem } from 'flarum/admin/components/ResetExtensionSettingsModal';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import type { FileTypeRow } from './FileTypesSetting';
import type { SizeUnit } from '../utils/fileSize';
export default class UploadPage<CustomAttrs extends ExtensionPageAttrs = ExtensionPageAttrs> extends ExtensionPage<CustomAttrs> {
    showAllAdapters: boolean;
    /** Not a setting of its own: it's read back from the saved endpoint. */
    protected chosenS3Provider?: string;
    protected fileSizeUnit?: SizeUnit;
    protected fileTypeRows?: FileTypeRow[];
    sections(vnode: Mithril.VnodeDOM<CustomAttrs, this>): ItemList<Mithril.Children>;
    buildSettingComponent(entry: ((this: this) => Mithril.Children) | SettingsComponentOptions): Mithril.Children;
    settingsSections(tab?: string | null): ItemList<Mithril.Children>;
    resetButton(settings: ResetSettingItem[], title?: string, extensionId?: string): Mithril.Children;
    settingAttrs(setting: string): Record<string, unknown>;
    isSettingOn(setting: string): boolean;
    s3Provider(): string;
    /** Leaves alone what only the admin can know: the credentials, the bucket and the provider's own endpoint. */
    selectS3Provider(key: string): void;
    adapterCredentials(): Record<string, string[]>;
    /**
     * The adapters a file type is stored with, and those with credentials: storage is
     * often set up before any file type is pointed at it.
     */
    adaptersInUse(): Set<string>;
    isAdapterShown(adapter: string): boolean;
    hiddenAdapters(): string[];
    toggleAllAdapters(): void;
    otherStorageItems(): ItemList<Mithril.Children>;
}
