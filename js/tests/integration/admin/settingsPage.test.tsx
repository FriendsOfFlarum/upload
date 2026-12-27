import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import AdminRegistry from 'flarum/admin/utils/AdminRegistry';
import GeneralSearchSource from 'flarum/admin/components/GeneralSearchSource';
import type { IResetExtensionSettingsModalAttrs } from 'flarum/admin/components/ResetExtensionSettingsModal';
import m from 'mithril';
import mq from 'mithril-query';
import '../../../src/admin';
import extendSettingFields from '../../../src/admin/extendSettingFields';
import extenders from '../../../src/admin/extend';
import settings from '../../../src/admin/extenders/settings';
import UploadPage from '../../../src/admin/components/UploadPage';

const IMAGES = '^image\\/(jpeg|png)$';

/** A forum that has saved nothing yet, with the S3 and Qiniu packages installed. */
const defaults = {
  extensions_enabled: JSON.stringify(['fof-upload']),
  'fof-upload.availableUploadMethods': { 'aws-s3': 'S3', qiniu: 'Qiniu', local: 'Local' },
  'fof-upload.availableTemplates': { file: { name: 'File', description: '' }, 'image-preview': { name: 'Preview', description: '' } },
  'fof-upload.php_ini.post_max_size': '64M',
  'fof-upload.php_ini.upload_max_filesize': '32M',
  'fof-upload.fileinfo_available': true,
  'fof-upload.mimeTypes': JSON.stringify({ [IMAGES]: { adapter: 'local', template: 'image-preview' } }),
  'fof-upload.maxFileSize': 2048,
  'fof-upload.whitelistedClientExtensions': '',
  'fof-upload.cdnUrl': '',
  'fof-upload.imgurClientId': '',
  'fof-upload.qiniuKey': '',
  'fof-upload.qiniuSecret': '',
  'fof-upload.qiniuBucket': '',
  'fof-upload.awsS3Key': '',
  'fof-upload.awsS3Secret': '',
  'fof-upload.awsS3Bucket': '',
  'fof-upload.awsS3Region': '',
  'fof-upload.awsS3Endpoint': '',
  'fof-upload.awsS3CustomUrl': '',
  'fof-upload.awsS3UsePathStyleEndpoint': false,
  'fof-upload.awsS3ACL': '',
  'fof-upload.maxImageMegapixels': 64,
  'fof-upload.mustResize': false,
  'fof-upload.resizeMaxWidth': 100,
  'fof-upload.generateThumbnails': true,
  'fof-upload.thumbnailWebp': true,
  'fof-upload.thumbnailMaxWidth': 1000,
  'fof-upload.thumbnailQuality': 80,
  'fof-upload.addsWatermarks': false,
  'fof-watermark_path': '',
  'fof-upload.watermarkPosition': 'bottom-right',
  'fof-upload.watermarkSizePercent': 25,
  'fof-upload.watermarkOpacity': 100,
  'fof-upload.watermarkPadding': 10,
  'fof-upload.svgAnimateAllowed': false,
  'fof-upload.composerButtonVisiblity': 'both',
  'fof-upload.disableHotlinkProtection': false,
  'fof-upload.disableDownloadLogging': false,
};

const extension = {
  id: 'fof-upload',
  version: '2.0.0',
  description: '',
  icon: { name: 'fas fa-file-upload' },
  links: {},
  extra: { 'flarum-extension': { title: 'FoF Upload' } },
};

beforeAll(() => {
  bootstrapAdmin({ extensions: { 'fof-upload': extension }, settings: { ...defaults }, dbDriver: 'sqlite' });
  app.boot();
  extendSettingFields();
});

function open(tab: string, saved: Record<string, unknown> = {}, data: Record<string, unknown> = {}) {
  app.data.settings = { ...defaults, ...saved } as any;
  app.data.uploadS3SetByEnv = !!data.uploadS3SetByEnv;
  app.data.uploadLocalCdnSetByEnv = !!data.uploadLocalCdnSetByEnv;
  app.registry = new AdminRegistry();

  const beforeMount = jest.spyOn(app, 'beforeMount').mockImplementation((callback: any) => callback());
  settings.extend(app, { name: 'fof-upload', exports: {} });
  beforeMount.mockRestore();

  const page = new UploadPage();
  (page as any).attrs = { id: 'fof-upload' };
  page.extension = app.data.extensions['fof-upload'];
  page.activePageTab = tab;

  const out = mq({
    view: () => m('div', [(page as any).pageTabs({ attrs: page.attrs } as any, page.pageTabItems().toArray(true))]),
  });

  return { page, out };
}

const label = (key: string) => `fof-upload.admin.labels.${key}`;

describe('the settings page', () => {
  it('has a tab for each group of settings', () => {
    const { page } = open('files');

    expect(
      page
        .pageTabItems()
        .toArray()
        .map((tab) => tab.id)
    ).toEqual(['files', 'storage', 'images', 'advanced']);
  });

  it('has nothing to save on a new forum', () => {
    ['files', 'storage', 'images', 'advanced'].forEach((tab) => {
      const { page } = open(tab);

      expect(page.dirty()).toEqual({});
    });
  });

  it('shows thumbnails as on by default, and saves only what was changed', () => {
    const { page, out } = open('images');

    expect(out).toContainRaw(label('thumbnails.max_width'));

    page.setting('fof-upload.mustResize')(true as any);

    expect(page.dirty()).toEqual({ 'fof-upload.mustResize': true });
  });

  it('shows the options of a feature only while it is on', () => {
    const { page, out } = open('images');

    expect(out).not.toContainRaw(label('watermark.padding'));

    page.setting('fof-upload.addsWatermarks')(true as any);
    out.redraw();
    expect(out).toContainRaw(label('watermark.padding'));

    page.setting('fof-upload.generateThumbnails')(false as any);
    out.redraw();
    expect(out).not.toContainRaw(label('thumbnails.max_width'));
  });

  it('leaves the watermark image out of Reset settings, which would keep its file', () => {
    const show = jest.spyOn(app.modal, 'show').mockImplementation(() => Promise.resolve() as any);
    open('advanced').out.click('.Button--danger');

    const keys = (show.mock.calls[0][1] as unknown as IResetExtensionSettingsModalAttrs).settings.map(({ key }) => key);
    show.mockRestore();

    expect(keys).toContain('fof-upload.mimeTypes');
    expect(keys).not.toContain('fof-watermark_path');
  });

  it('offers the watermark image before watermarks are on, as uploading one reloads the page', () => {
    expect(open('images').out).toContainRaw(label('watermark.file'));
  });

  it('warns when PHP cannot check file types', () => {
    const sections = (page: UploadPage) => Object.keys(page.sections({ attrs: page.attrs } as any).toObject());

    expect(sections(open('files').page)).not.toContain('fileinfo');
    expect(sections(open('files', { 'fof-upload.fileinfo_available': false }).page)).toContain('fileinfo');
  });
});

describe('storage services', () => {
  it('are hidden until used, set up or asked for', () => {
    const { page, out } = open('storage');

    expect(out).not.toContainRaw(label('aws-s3.title'));
    expect(out).not.toContainRaw(label('qiniu.title'));

    out.click('#fof-upload-section-other-storage .Button');
    out.redraw();
    expect(out).toContainRaw(label('aws-s3.title'));
    expect(out).toContainRaw(label('qiniu.title'));

    page.toggleAllAdapters();
    page.setting('fof-upload.qiniuKey')('key');
    out.redraw();
    expect(out).not.toContainRaw(label('aws-s3.title'));
    expect(out).toContainRaw(label('qiniu.title'));
  });

  it('are shown when a file type is stored with them', () => {
    const { out } = open('storage', { 'fof-upload.mimeTypes': JSON.stringify({ '^video\\/mp4$': 'aws-s3' }) });

    expect(out).toContainRaw(label('aws-s3.title'));
  });

  it('are not registered when their package is not installed', () => {
    const { page, out } = open('storage', { 'fof-upload.availableUploadMethods': { local: 'Local' } });
    page.showAllAdapters = true;
    out.redraw();

    expect(out).not.toContainRaw(label('aws-s3.title'));
    expect(out).toContainRaw('fof-upload.admin.help_texts.storage_not_installed');
  });

  it('warns that Imgur is deprecated where it is still set up', () => {
    const { out } = open('storage', {
      'fof-upload.imgurClientId': 'abc',
      'fof-upload.availableUploadMethods': { imgur: 'Imgur', local: 'Local' },
    });

    expect(out).toContainRaw(label('imgur.client_id'));
    expect(out).toContainRaw(label('imgur.deprecated'));
    expect(open('storage').out).not.toContainRaw(label('imgur.deprecated'));
  });

  it('set by the environment have no fields', () => {
    const { out } = open('storage', {}, { uploadS3SetByEnv: true, uploadLocalCdnSetByEnv: true });

    expect(out.find('.Placeholder')).toHaveLength(2);
    expect(out).not.toContainRaw(label('aws-s3.key'));
    expect(out).not.toContainRaw(label('local.cdn_url'));
  });

  it('fill in what an S3 provider needs', () => {
    const { page, out } = open('storage', { 'fof-upload.awsS3Key': 'key', 'fof-upload.awsS3ACL': 'public-read' });

    expect(out).toContainRaw(label('aws-s3.region'));
    expect(out).toContainRaw(label('aws-s3.acl'));
    expect(out).not.toContainRaw(label('aws-s3.endpoint'));

    page.selectS3Provider('cloudflare-r2');
    out.redraw();
    expect(out).not.toContainRaw(label('aws-s3.region'));
    expect(out).toContainRaw('fof-upload.admin.help_texts.s3_acl_unsupported');
    expect(out).toContainRaw(label('aws-s3.endpoint'));
    expect(page.dirty()).toEqual({ 'fof-upload.awsS3UsePathStyleEndpoint': true, 'fof-upload.awsS3ACL': '' });
  });

  it('let an ACL the provider rejects be cleared, but not set', () => {
    const acl = (saved: string) => {
      const { out } = open('storage', { 'fof-upload.awsS3Endpoint': 'https://a.r2.cloudflarestorage.com', 'fof-upload.awsS3ACL': saved });

      return out.find('#fof-upload-section-aws-s3 input').pop();
    };

    expect(acl('public-read').disabled).toBe(false);
    expect(acl('').disabled).toBe(true);
  });

  it('are not mentioned when all of them are shown', () => {
    const { out } = open('storage', { 'fof-upload.awsS3Key': 'key', 'fof-upload.qiniuKey': 'key' });

    expect(out).not.toContainRaw(label('storage.other'));
  });

  it('leave the settings another extension put there', () => {
    const { page, out } = open('storage', { 'fof-upload.awsS3Key': 'key', 'fof-upload.qiniuKey': 'key' });

    app.registry.for('fof-upload').registerSetting({ setting: 'acme.bucket', type: 'text', label: 'Acme bucket', section: 'other-storage' });
    out.redraw();

    expect(page.settingsSections('storage').has('other-storage')).toBe(true);
    expect(out).toContainRaw('Acme bucket');
  });

  it('stay while their only saved credential is retyped', () => {
    const { page, out } = open('storage', { 'fof-upload.qiniuKey': 'key' });

    page.setting('fof-upload.qiniuKey')('');
    out.redraw();

    expect(out).toHaveElement('#fof-upload-section-qiniu');
  });

  it('keep the S3 provider while its endpoint is typed', () => {
    const { page, out } = open('storage', { 'fof-upload.awsS3Key': 'key', 'fof-upload.awsS3Endpoint': 'https://s3.example.com' });

    page.setting('fof-upload.awsS3Endpoint')('');
    out.redraw();

    expect(out).toContainRaw(label('aws-s3.endpoint'));
  });
});

describe('the file types', () => {
  const PDF = '^application\\/pdf$';
  const saved = { 'fof-upload.mimeTypes': JSON.stringify({ [IMAGES]: { adapter: 'local', template: 'image-preview' }, [PDF]: 'local' }) };
  const types = (page: UploadPage) => JSON.parse(page.setting('fof-upload.mimeTypes')());

  it('keep their place while a pattern is edited', () => {
    const { page, out } = open('files', saved);

    out.click('.UploadPage-patternToggle');
    out.setValue('.UploadPage-mimeTypeInput', '^image\\/png');
    out.redraw();

    expect(out).toHaveElement('.UploadPage-mimeTypeInput');
    expect(Object.keys(types(page))).toEqual(['^image\\/png', PDF]);
  });

  it('are saved in the order they are shown', () => {
    const { page, out } = open('files', saved);

    out.click('.UploadPage-mimeTypeActions .Button[aria-label="fof-upload.admin.labels.preferences.mime_move_down"]');
    out.redraw();

    expect(Object.keys(types(page))).toEqual([PDF, IMAGES]);
  });

  it('name a permission after its label', () => {
    const { page, out } = open('files');

    out.setValue('.UploadPage-mimeTypeRow td:nth-child(4) input', 'Vidéos & More');

    expect(types(page)[IMAGES]).toEqual({
      adapter: 'local',
      template: 'image-preview',
      permission_label: 'Vidéos & More',
      permission_slug: 'videos-more',
    });
  });

  it('are saved once per pattern, as the first rule wins', () => {
    const { page, out } = open('files', saved);

    out.click('.UploadPage-mimeTypeRow:nth-child(2) .UploadPage-patternToggle');
    out.setValue('.UploadPage-mimeTypeInput', IMAGES);
    out.redraw();

    expect(types(page)).toEqual({ [IMAGES]: { adapter: 'local', template: 'image-preview' } });
    expect(out.find('.UploadPage-mimeTypeRow--invalid')).toHaveLength(1);
    expect(out).toContainRaw(label('preferences.mime_duplicate'));
  });

  it('are not saved without a pattern', () => {
    const { page, out } = open('files', saved);

    out.click('.UploadPage-mimeTypeRow:nth-child(1) .UploadPage-patternToggle');
    out.setValue('.UploadPage-mimeTypeInput', '');
    out.redraw();

    expect(Object.keys(types(page))).not.toContain('');
    expect(Object.keys(types(page))).toHaveLength(Object.keys(JSON.parse(saved['fof-upload.mimeTypes'])).length - 1);
    expect(out).toContainRaw(label('preferences.mime_blank'));
  });

  it('that cannot be saved are kept when the tab is opened again', () => {
    const { page, out } = open('files', saved);
    const rows = out.find('.UploadPage-mimeTypeRow').length;

    out.click('.UploadPage-mimeTypeRow:nth-child(2) .UploadPage-patternToggle');
    out.setValue('.UploadPage-mimeTypeInput', IMAGES);
    page.activePageTab = 'images';
    out.redraw();
    page.activePageTab = 'files';
    out.redraw();

    expect(out.find('.UploadPage-mimeTypeRow')).toHaveLength(rows);
    expect(out).toContainRaw(label('preferences.mime_duplicate'));
  });

  it('keep the pattern input while an advanced pattern becomes a simple one', () => {
    const { out } = open('files', { 'fof-upload.mimeTypes': JSON.stringify({ '^image\\/x': { adapter: 'local', template: 'file' } }) });

    out.setValue('.UploadPage-mimeTypeInput', '^image\\/x$');
    out.redraw();

    expect(out).toHaveElement('.UploadPage-mimeTypeInput');
  });

  it('can be added from a preset once', () => {
    const { page, out } = open('files');

    out.setValue('.UploadPage-presetSelect', 'pdf');
    out.setValue('.UploadPage-presetSelect', 'pdf');

    expect(types(page)[PDF]).toEqual({ adapter: 'local', template: 'file' });
    expect(Object.keys(types(page))).toHaveLength(2);
  });
});

describe('the maximum file size', () => {
  it('is entered in its unit and saved in kilobytes', () => {
    const { page, out } = open('files');

    out.setValue('.UploadPage-maxFileSize-value', '0');
    out.redraw();
    expect(out.first('.UploadPage-maxFileSize-value').value).toBe('0');

    out.setValue('.UploadPage-maxFileSize-value', '0.5');
    expect(page.setting('fof-upload.maxFileSize')()).toBe('512');
  });

  it('is never negative', () => {
    const { page, out } = open('files');

    out.setValue('.UploadPage-maxFileSize-value', '-5');

    expect(page.setting('fof-upload.maxFileSize')()).toBe('0');
  });

  it('keeps its unit when the tab is opened again', () => {
    const { page, out } = open('files');

    out.first('.UploadPage-maxFileSize-unit').setAttribute('value', 'KB');
    out.trigger('.UploadPage-maxFileSize-unit', 'change');
    page.activePageTab = 'images';
    out.redraw();
    page.activePageTab = 'files';
    out.redraw();

    expect(out.first('.UploadPage-maxFileSize-value').value).toBe('2048');
  });

  it("warns above PHP's limit", () => {
    const { out } = open('files');
    const warning = 'fof-upload.admin.warnings.max_file_size_exceeds_php';

    expect(out).not.toContainRaw(warning);
    out.setValue('.UploadPage-maxFileSize-value', '33');
    out.redraw();
    expect(out).toContainRaw(warning);
  });
});

describe('admin search', () => {
  const search = async (query: string) => {
    const source = new GeneralSearchSource();
    await source.search(query, 10);

    return (source['results'].get(query) ?? []).map(({ link }) => link);
  };

  it.each([
    ['preferences.mime_types', 'files'],
    ['preferences.max_file_size', 'files'],
    ['aws-s3.key', 'storage'],
    ['pixel_limit.max', 'images'],
    ['watermark.file', 'images'],
    ['composer_buttons.title', 'advanced'],
  ])('opens %s on its tab', async (key, tab) => {
    open('files');

    const links = await search(label(key));

    expect(links.length).toBeGreaterThan(0);
    links.forEach((link: string) => expect(link).toContain(`tab=${tab}`));
  });

  it('leaves out storage services that are not installed', async () => {
    open('files');

    expect(await search(label('imgur.client_id'))).toEqual([]);
  });
});

describe('the extension', () => {
  it('registers its page, settings and permissions', () => {
    app.registry = new AdminRegistry();

    const beforeMount = jest.spyOn(app, 'beforeMount').mockImplementation((callback: any) => callback());
    extenders.forEach((extender: any) => extender.extend(app, { name: 'fof-upload', exports: {} }));
    beforeMount.mockRestore();

    const page = new (app.registry.getPage('fof-upload') as unknown as typeof UploadPage)();
    page.extension = app.data.extensions['fof-upload'];

    expect(page).toBeInstanceOf(UploadPage);
    expect(
      page
        .pageTabItems()
        .toArray()
        .map((tab) => tab.id)
    ).toEqual(['files', 'storage', 'images', 'advanced', 'permissions']);
  });
});
