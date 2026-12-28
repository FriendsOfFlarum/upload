import app from 'flarum/admin/app';
import ExtensionPage from 'flarum/admin/components/ExtensionPage';
import type { ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import type { SettingsComponentOptions } from 'flarum/admin/components/AdminPage';
import type { ResetSettingItem } from 'flarum/admin/components/ResetExtensionSettingsModal';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import { parseFileTypes } from '../utils/fileTypes';
import type { FileTypeRow } from './FileTypesSetting';
import type { SizeUnit } from '../utils/fileSize';
import { detectProvider, findProvider } from '../utils/storageProviders';
import { isAdapterAvailable } from '../utils/uploadOptions';

export default class UploadPage<CustomAttrs extends ExtensionPageAttrs = ExtensionPageAttrs> extends ExtensionPage<CustomAttrs> {
  showAllAdapters = false;

  /** Not a setting of its own: it's read back from the saved endpoint. */
  protected chosenS3Provider?: string;

  // Kept here, as a tab's fields are recreated each time it's opened.
  protected fileSizeUnit?: SizeUnit;
  protected fileTypeRows?: FileTypeRow[];

  sections(vnode: Mithril.VnodeDOM<CustomAttrs, this>): ItemList<Mithril.Children> {
    const items = super.sections(vnode);

    if ((app.data.settings['fof-upload.fileinfo_available'] as unknown) === false) {
      items.add(
        'fileinfo',
        <div className="container UploadPage-warning">
          <Alert type="warning" dismissible={false}>
            {app.translator.trans('fof-upload.admin.warnings.fileinfo_missing')}
          </Alert>
        </div>,
        10
      );
    }

    return items;
  }

  buildSettingComponent(entry: ((this: this) => Mithril.Children) | SettingsComponentOptions): Mithril.Children {
    if (typeof entry === 'function') return super.buildSettingComponent(entry);

    return super.buildSettingComponent({ ...entry, ...this.settingAttrs(entry.setting) } as SettingsComponentOptions);
  }

  settingsSections(tab: string | null = null): ItemList<Mithril.Children> {
    const items = super.settingsSections(tab);

    // Core can't tell that a custom setting has nothing to show. Another extension's may have.
    if (items.has('other-storage') && !this.otherStorageItems().toArray().length) {
      const group = this.settingsGroups(tab).find(({ section }) => section?.id === 'other-storage');

      if (group?.settings.filter(this.isSettingShown.bind(this)).length === 1) items.remove('other-storage');
    }

    return items;
  }

  resetButton(settings: ResetSettingItem[], title?: string, extensionId?: string): Mithril.Children {
    // Resetting the watermark would forget its path but keep the file.
    return super.resetButton(
      settings.filter(({ key }) => key !== 'fof-watermark_path'),
      title,
      extensionId
    );
  }

  settingAttrs(setting: string): Record<string, unknown> {
    const provider = findProvider(this.s3Provider());

    switch (setting) {
      case 'fof-upload.mimeTypes':
        return { rows: this.fileTypeRows, onRowsChange: (rows: FileTypeRow[]) => (this.fileTypeRows = rows) };

      case 'fof-upload.maxFileSize':
        return { unit: this.fileSizeUnit, onUnitChange: (unit: SizeUnit) => (this.fileSizeUnit = unit) };

      case 'fof-upload.awsS3Endpoint':
        return { provider, onProviderChange: this.selectS3Provider.bind(this) };

      case 'fof-upload.awsS3Key':
        return provider.key === 'aws' ? { help: app.translator.trans('fof-upload.admin.help_texts.s3_instance_profile') } : {};

      case 'fof-upload.awsS3Region':
        return provider.key === 'aws' ? { placeholder: 'eu-west-2' } : {};

      case 'fof-upload.awsS3CustomUrl':
        return { placeholder: provider.customUrlHint };

      case 'fof-upload.awsS3ACL':
        return provider.supportsAcl
          ? {}
          : {
              help: app.translator.trans('fof-upload.admin.help_texts.s3_acl_unsupported', { provider: provider.name }),
              // A saved ACL is still sent, so it has to be possible to clear it.
              disabled: !this.setting(setting)(),
            };

      default:
        return {};
    }
  }

  isSettingOn(setting: string): boolean {
    const value = this.setting(setting)() as unknown;

    return !!value && value !== '0';
  }

  s3Provider(): string {
    // Kept from the first read, so the fields don't change while an endpoint is being typed.
    this.chosenS3Provider ??= detectProvider(this.setting('fof-upload.awsS3Endpoint')());

    return this.chosenS3Provider;
  }

  /** Leaves alone what only the admin can know: the credentials, the bucket and the provider's own endpoint. */
  selectS3Provider(key: string): void {
    const provider = findProvider(key);

    this.chosenS3Provider = key;

    if (this.isSettingOn('fof-upload.awsS3UsePathStyleEndpoint') !== provider.pathStyle) {
      this.setting('fof-upload.awsS3UsePathStyleEndpoint')(provider.pathStyle as unknown as string);
    }

    if (!provider.supportsAcl) {
      this.setting('fof-upload.awsS3ACL')('');
    }

    if (key === 'aws') {
      // AWS works its endpoint out from the region; another provider's would override it.
      this.setting('fof-upload.awsS3Endpoint')('');
    }
  }

  adapterCredentials(): Record<string, string[]> {
    return {
      'aws-s3': ['fof-upload.awsS3Key', 'fof-upload.awsS3Secret', 'fof-upload.awsS3Bucket', 'fof-upload.awsS3Endpoint'],
      imgur: ['fof-upload.imgurClientId'],
      qiniu: ['fof-upload.qiniuKey', 'fof-upload.qiniuSecret', 'fof-upload.qiniuBucket'],
    };
  }

  /**
   * The adapters a file type is stored with, and those with credentials: storage is
   * often set up before any file type is pointed at it.
   */
  adaptersInUse(): Set<string> {
    const used = new Set<string>();

    Object.values(parseFileTypes(this.setting('fof-upload.mimeTypes')())).forEach(({ adapter }) => used.add(adapter));

    Object.entries(this.adapterCredentials()).forEach(([adapter, settings]) => {
      // The saved value counts too, or a section would go while its only credential is retyped.
      if (settings.some((setting) => `${this.setting(setting)()}${app.data.settings[setting] ?? ''}`.trim())) used.add(adapter);
    });

    if (app.data.uploadS3SetByEnv) used.add('aws-s3');

    return used;
  }

  isAdapterShown(adapter: string): boolean {
    return this.showAllAdapters || this.adaptersInUse().has(adapter);
  }

  hiddenAdapters(): string[] {
    return Object.keys(this.adapterCredentials()).filter((adapter) => isAdapterAvailable(adapter) && !this.isAdapterShown(adapter));
  }

  toggleAllAdapters(): void {
    this.showAllAdapters = !this.showAllAdapters;
  }

  otherStorageItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const hidden = this.hiddenAdapters().length;

    if (hidden || this.showAllAdapters) {
      items.add(
        'toggle',
        <Button className="Button" icon={hidden ? 'fas fa-plus' : 'fas fa-eye-slash'} onclick={this.toggleAllAdapters.bind(this)}>
          {hidden
            ? app.translator.trans('fof-upload.admin.labels.storage.configure_another', { count: hidden })
            : app.translator.trans('fof-upload.admin.labels.storage.hide_unused')}
        </Button>,
        20
      );
    }

    if (['aws-s3', 'qiniu'].some((adapter) => !isAdapterAvailable(adapter))) {
      items.add(
        'not-installed',
        <p className="helpText">
          {app.translator.trans('fof-upload.admin.help_texts.storage_not_installed', {
            a: (
              <Link href="https://github.com/FriendsOfFlarum/upload/blob/2.x/README.md#installing-storage-adapters" external={true} target="_blank" />
            ),
          })}
        </p>,
        10
      );
    }

    return items;
  }
}
