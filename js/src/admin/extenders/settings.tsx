import app from 'flarum/admin/app';
import type AdminPage from 'flarum/admin/components/AdminPage';
import type { SettingConfigInput, SettingsSectionConfig } from 'flarum/admin/utils/AdminRegistry';
import Extend from 'flarum/common/extenders';
import Placeholder from 'flarum/common/components/Placeholder';
import Link from 'flarum/common/components/Link';
import type Mithril from 'mithril';
import type UploadPage from '../components/UploadPage';
import { findProvider } from '../utils/storageProviders';
import { isAdapterAvailable } from '../utils/uploadOptions';

const trans = (key: string, parameters = {}) => app.translator.trans(`fof-upload.admin.${key}`, parameters);

const isOn = (setting: string) => (page: AdminPage<any>) => (page as UploadPage).isSettingOn(setting);
const isShown = (adapter: string) => (page: AdminPage<any>) => (page as UploadPage).isAdapterShown(adapter);
const s3Provider = (page: AdminPage<any>) => findProvider((page as UploadPage).s3Provider());

const ofAdapter =
  <T extends SettingsSectionConfig | SettingConfigInput>(adapter: string, config: () => T) =>
  (): T | null =>
    isAdapterAvailable(adapter) ? config() : null;

const ofS3 = (config: () => SettingConfigInput) => (): SettingConfigInput | null =>
  app.data.uploadS3SetByEnv ? null : ofAdapter('aws-s3', config)();

const setByEnvironment = (section: string) => (): SettingConfigInput =>
  Object.assign(() => <Placeholder text={trans('labels.configured_by_environment')} />, { section });

export default new Extend.Admin()
  .tab(() => ({ id: 'files', icon: 'fas fa-file-arrow-up', label: trans('tabs.files') }), 40)
  .tab(() => ({ id: 'storage', icon: 'fas fa-database', label: trans('tabs.storage') }), 30)
  .tab(() => ({ id: 'images', icon: 'fas fa-image', label: trans('tabs.images') }), 20)
  .tab(() => ({ id: 'advanced', icon: 'fas fa-sliders', label: trans('tabs.advanced') }), 10)

  .section(
    () => ({
      id: 'file-types',
      tab: 'files',
      icon: 'fas fa-file',
      label: trans('labels.preferences.mime_types'),
      description: trans('help_texts.mime_types'),
    }),
    20
  )
  .setting(() => ({
    setting: 'fof-upload.mimeTypes',
    section: 'file-types',
    type: 'fof-upload.file-types',
    label: trans('labels.preferences.mime_types'),
    // The permissions named here are created as the admin panel loads.
    refreshAfterSaving: true,
  }))

  .section(() => ({ id: 'limits', tab: 'files', icon: 'fas fa-ruler', label: trans('labels.preferences.limits') }), 10)
  .setting(() => ({
    setting: 'fof-upload.maxFileSize',
    section: 'limits',
    type: 'fof-upload.file-size',
    label: trans('labels.preferences.max_file_size'),
  }))
  .setting(() => ({
    setting: 'fof-upload.whitelistedClientExtensions',
    section: 'limits',
    type: 'text',
    label: trans('labels.client_extension.title'),
    help: trans('help_texts.client_extension'),
    placeholder: app.translator.trans('fof-upload.admin.labels.client_extension.placeholder', {}, true),
  }))

  .section(() => ({ id: 'local', tab: 'storage', icon: 'fas fa-hard-drive', label: trans('labels.local.title') }), 50)
  .setting(() =>
    app.data.uploadLocalCdnSetByEnv
      ? setByEnvironment('local')()
      : {
          setting: 'fof-upload.cdnUrl',
          section: 'local',
          type: 'text',
          label: trans('labels.local.cdn_url'),
          help: trans('help_texts.local_cdn'),
          placeholder: 'https://cdn.example.com',
        }
  )

  .section(
    ofAdapter('imgur', () => ({
      id: 'imgur',
      tab: 'storage',
      icon: 'fas fa-triangle-exclamation',
      label: trans('labels.imgur.title'),
      description: trans('labels.imgur.deprecated'),
    })),
    40
  )
  .setting(
    ofAdapter('imgur', () => ({
      setting: 'fof-upload.imgurClientId',
      section: 'imgur',
      type: 'text',
      label: trans('labels.imgur.client_id'),
      help: trans('labels.imgur.tos', { a: <Link href="https://imgur.com/tos" external={true} target="_blank" /> }),
      visibleWhen: isShown('imgur'),
    }))
  )

  .section(
    ofAdapter('qiniu', () => ({ id: 'qiniu', tab: 'storage', icon: 'fas fa-cloud', label: trans('labels.qiniu.title') })),
    30
  )
  .setting(
    ofAdapter('qiniu', () => ({
      setting: 'fof-upload.qiniuKey',
      section: 'qiniu',
      type: 'text',
      label: trans('labels.qiniu.key'),
      visibleWhen: isShown('qiniu'),
    }))
  )
  .setting(
    ofAdapter('qiniu', () => ({
      setting: 'fof-upload.qiniuSecret',
      section: 'qiniu',
      type: 'password',
      label: trans('labels.qiniu.secret'),
      visibleWhen: isShown('qiniu'),
    }))
  )
  .setting(
    ofAdapter('qiniu', () => ({
      setting: 'fof-upload.qiniuBucket',
      section: 'qiniu',
      type: 'text',
      label: trans('labels.qiniu.bucket'),
      visibleWhen: isShown('qiniu'),
    }))
  )

  .section(
    ofAdapter('aws-s3', () => ({ id: 'aws-s3', tab: 'storage', icon: 'fas fa-cloud', label: trans('labels.aws-s3.title') })),
    20
  )
  .setting(() => (app.data.uploadS3SetByEnv ? ofAdapter('aws-s3', setByEnvironment('aws-s3'))() : null))
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3Endpoint',
      section: 'aws-s3',
      type: 'fof-upload.s3-provider',
      label: trans('labels.aws-s3.endpoint'),
      help: trans('help_texts.s3_endpoint'),
      visibleWhen: isShown('aws-s3'),
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3Key',
      section: 'aws-s3',
      type: 'text',
      label: trans('labels.aws-s3.key'),
      visibleWhen: isShown('aws-s3'),
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3Secret',
      section: 'aws-s3',
      type: 'password',
      label: trans('labels.aws-s3.secret'),
      visibleWhen: isShown('aws-s3'),
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3Bucket',
      section: 'aws-s3',
      type: 'text',
      label: trans('labels.aws-s3.bucket'),
      visibleWhen: isShown('aws-s3'),
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3Region',
      section: 'aws-s3',
      type: 'text',
      label: trans('labels.aws-s3.region'),
      visibleWhen: (page) => isShown('aws-s3')(page) && s3Provider(page).needsRegion,
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3CustomUrl',
      section: 'aws-s3',
      type: 'text',
      label: trans('labels.aws-s3.custom_url'),
      help: trans('help_texts.custom_s3_url'),
      visibleWhen: isShown('aws-s3'),
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3UsePathStyleEndpoint',
      section: 'aws-s3',
      type: 'bool',
      label: trans('labels.aws-s3.use_path_style_endpoint'),
      help: trans('help_texts.s3_path_style'),
      visibleWhen: isShown('aws-s3'),
    }))
  )
  .setting(
    ofS3(() => ({
      setting: 'fof-upload.awsS3ACL',
      section: 'aws-s3',
      type: 'text',
      label: trans('labels.aws-s3.acl'),
      help: trans('help_texts.s3_acl'),
      visibleWhen: isShown('aws-s3'),
    }))
  )

  .section(
    () => ({
      id: 'other-storage',
      tab: 'storage',
      icon: 'fas fa-plus',
      label: trans('labels.storage.other'),
      description: trans('help_texts.storage_other'),
    }),
    10
  )
  .customSetting(
    function (this: UploadPage) {
      return this.otherStorageItems().toArray();
    } as () => Mithril.Children,
    0,
    'other-storage'
  )

  .section(
    () => ({
      id: 'pixel-limit',
      tab: 'images',
      icon: 'fas fa-gauge-high',
      label: trans('labels.pixel_limit.title'),
      description: trans('help_texts.pixel_limit'),
    }),
    50
  )
  .setting(() => ({
    setting: 'fof-upload.maxImageMegapixels',
    section: 'pixel-limit',
    type: 'number',
    label: trans('labels.pixel_limit.max'),
    min: 0,
    step: 'any',
    placeholder: '64',
  }))

  .section(
    () => ({
      id: 'resize',
      tab: 'images',
      icon: 'fas fa-compress',
      label: trans('labels.resize.title'),
      description: trans('help_texts.resize'),
    }),
    40
  )
  .setting(() => ({ setting: 'fof-upload.mustResize', section: 'resize', type: 'bool', label: trans('labels.resize.toggle') }))
  .setting(() => ({
    setting: 'fof-upload.resizeMaxWidth',
    section: 'resize',
    type: 'number',
    label: trans('labels.resize.max_width'),
    min: 1,
    visibleWhen: isOn('fof-upload.mustResize'),
  }))

  .section(
    () => ({
      id: 'thumbnails',
      tab: 'images',
      icon: 'fas fa-images',
      label: trans('labels.thumbnails.title'),
      description: trans('help_texts.thumbnails'),
    }),
    30
  )
  .setting(() => ({ setting: 'fof-upload.generateThumbnails', section: 'thumbnails', type: 'bool', label: trans('labels.thumbnails.toggle') }))
  .setting(() => ({
    setting: 'fof-upload.thumbnailWebp',
    section: 'thumbnails',
    type: 'bool',
    label: trans('labels.thumbnails.webp_toggle'),
    visibleWhen: isOn('fof-upload.generateThumbnails'),
  }))
  .setting(() => ({
    setting: 'fof-upload.thumbnailMaxWidth',
    section: 'thumbnails',
    type: 'number',
    label: trans('labels.thumbnails.max_width'),
    min: 100,
    max: 4000,
    visibleWhen: isOn('fof-upload.generateThumbnails'),
  }))
  .setting(() => ({
    setting: 'fof-upload.thumbnailQuality',
    section: 'thumbnails',
    type: 'number',
    label: trans('labels.thumbnails.quality'),
    help: trans('help_texts.thumbnail_quality'),
    min: 1,
    max: 100,
    visibleWhen: isOn('fof-upload.generateThumbnails'),
  }))

  .section(
    () => ({
      id: 'watermark',
      tab: 'images',
      icon: 'fas fa-stamp',
      label: trans('labels.watermark.title'),
      description: trans('help_texts.watermark'),
    }),
    20
  )
  .setting(() => ({ setting: 'fof-upload.addsWatermarks', section: 'watermark', type: 'bool', label: trans('labels.watermark.toggle') }))
  // Always shown: uploading one reloads the page, so it has to be possible before the switch is saved.
  .setting(() => ({
    setting: 'fof-watermark_path',
    section: 'watermark',
    type: 'image-upload',
    label: trans('labels.watermark.file'),
    name: 'fof-watermark',
    routePath: 'fof/watermark',
    url: app.forum.attribute<string | null>('fof-watermarkUrl'),
  }))
  .setting(() => ({
    setting: 'fof-upload.watermarkPosition',
    section: 'watermark',
    type: 'select',
    label: trans('labels.watermark.position'),
    options: Object.fromEntries(
      ['top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right'].map((position) => [
        position,
        trans(`labels.watermark.positions.${position}`),
      ])
    ),
    default: 'bottom-right',
    visibleWhen: isOn('fof-upload.addsWatermarks'),
  }))
  .setting(() => ({
    setting: 'fof-upload.watermarkSizePercent',
    section: 'watermark',
    type: 'number',
    label: trans('labels.watermark.size_percent'),
    min: 1,
    max: 100,
    visibleWhen: isOn('fof-upload.addsWatermarks'),
  }))
  .setting(() => ({
    setting: 'fof-upload.watermarkOpacity',
    section: 'watermark',
    type: 'number',
    label: trans('labels.watermark.opacity'),
    min: 0,
    max: 100,
    visibleWhen: isOn('fof-upload.addsWatermarks'),
  }))
  .setting(() => ({
    setting: 'fof-upload.watermarkPadding',
    section: 'watermark',
    type: 'number',
    label: trans('labels.watermark.padding'),
    min: 0,
    visibleWhen: isOn('fof-upload.addsWatermarks'),
  }))

  .section(
    () => ({
      id: 'svg',
      tab: 'images',
      icon: 'fas fa-shield-halved',
      label: trans('labels.svg-sanitizer.title'),
      description: trans('labels.svg-sanitizer.help'),
    }),
    10
  )
  .setting(() => ({
    setting: 'fof-upload.svgAnimateAllowed',
    section: 'svg',
    type: 'bool',
    label: trans('labels.svg-sanitizer.allow_animate'),
    help: trans('labels.svg-sanitizer.allow_animate_help'),
  }))

  .section(() => ({ id: 'composer', tab: 'advanced', icon: 'fas fa-pen-to-square', label: trans('labels.composer_buttons.section') }), 20)
  .setting(() => ({
    setting: 'fof-upload.composerButtonVisiblity',
    section: 'composer',
    type: 'select',
    label: trans('labels.composer_buttons.title'),
    help: trans('help_texts.composer_buttons'),
    options: Object.fromEntries(['both', 'upload-btn', 'media-btn'].map((option) => [option, trans(`labels.composer_buttons.options.${option}`)])),
    default: 'both',
  }))

  .section(() => ({ id: 'downloads', tab: 'advanced', icon: 'fas fa-download', label: trans('labels.downloads') }), 10)
  .setting(() => ({
    setting: 'fof-upload.disableHotlinkProtection',
    section: 'downloads',
    type: 'bool',
    label: trans('labels.disable-hotlink-protection.title'),
    help: trans('help_texts.disable-hotlink-protection'),
  }))
  .setting(() => ({
    setting: 'fof-upload.disableDownloadLogging',
    section: 'downloads',
    type: 'bool',
    label: trans('labels.disable-download-logging.title'),
    help: trans('help_texts.disable-download-logging'),
  }));
