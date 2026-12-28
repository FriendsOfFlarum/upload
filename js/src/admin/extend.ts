import app from 'flarum/admin/app';
import { default as extend } from '../common/extend';
import Extend from 'flarum/common/extenders';
import SharedUploadPage from './components/SharedUploadPage';
import UploadPage from './components/UploadPage';
import settings from './extenders/settings';

export default [
  ...extend,

  new Extend.Routes() //
    .add('adminUploads', '/uploads', SharedUploadPage),

  new Extend.Admin()
    .permission(
      () => ({
        icon: 'far fa-file',
        label: app.translator.trans('fof-upload.admin.permissions.upload_label'),
        permission: 'fof-upload.upload',
      }),
      'start',
      50
    )
    .permission(
      () => ({
        icon: 'fas fa-download',
        label: app.translator.trans('fof-upload.admin.permissions.download_label'),
        permission: 'fof-upload.download',
        allowGuest: true,
        // Also offer this permission per-tag when flarum/tags is enabled, so
        // downloads can optionally be restricted within a tag.
        tagScoped: true,
      }),
      'view',
      50
    )
    .permission(
      () => ({
        icon: 'fas fa-eye',
        label: app.translator.trans('fof-upload.admin.permissions.view_user_uploads_label'),
        permission: 'fof-upload.viewUserUploads',
      }),
      'moderate',
      50
    )
    .permission(
      () => ({
        icon: 'fas fa-trash',
        label: app.translator.trans('fof-upload.admin.permissions.delete_uploads_of_others_label'),
        permission: 'fof-upload.deleteUserUploads',
      }),
      'moderate',
      50
    )
    .permission(
      () => ({
        icon: 'fas fa-trash',
        label: app.translator.trans('fof-upload.admin.permissions.delete_own_uploads_label'),
        permission: 'fof-upload.deleteOwnUploads',
      }),
      'start'
    )
    .permission(
      () => ({
        icon: 'far fa-file-alt',
        label: app.translator.trans('fof-upload.admin.permissions.upload_shared_label'),
        permission: 'fof-upload.upload-shared-files',
      }),
      'start'
    )
    .permission(
      () => ({
        icon: 'far fa-file-alt',
        label: app.translator.trans('fof-upload.admin.permissions.access_shared_label'),
        permission: 'fof-upload.access-shared-files',
      }),
      'start'
    )
    .page(UploadPage),

  settings,
];
