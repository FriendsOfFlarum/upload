import { extend } from 'flarum/common/extend';
import FormGroup, { type IFormGroupAttrs } from 'flarum/common/components/FormGroup';
import FileSizeSetting, { type FileSizeSettingAttrs } from './components/FileSizeSetting';
import FileTypesSetting, { type FileTypesSettingAttrs } from './components/FileTypesSetting';
import S3ProviderSetting, { type S3ProviderSettingAttrs } from './components/S3ProviderSetting';

/** Flarum's `m()` consumes a `bidi` attribute, so the fields read `stream`. */
function fieldAttrs<T>({ bidi, ...attrs }: IFormGroupAttrs & { bidi?: unknown }): T {
  return attrs as unknown as T;
}

export default function extendSettingFields() {
  extend(FormGroup.prototype, 'customFieldComponents', function (items) {
    items.add('fof-upload.file-size', (attrs) => <FileSizeSetting {...fieldAttrs<FileSizeSettingAttrs>(attrs)} />);
    items.add('fof-upload.file-types', (attrs) => <FileTypesSetting {...fieldAttrs<FileTypesSettingAttrs>(attrs)} />);
    items.add('fof-upload.s3-provider', (attrs) => <S3ProviderSetting {...fieldAttrs<S3ProviderSettingAttrs>(attrs)} />);
  });
}
