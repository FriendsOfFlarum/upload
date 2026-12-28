import app from 'flarum/admin/app';
import extendAdminNav from './extendAdminNav';
import extendSettingFields from './extendSettingFields';
import addUserAttributes from '../common/addUserAttributes';

export { default as extend } from './extend';

app.initializers.add('fof-upload', () => {
  extendAdminNav();
  extendSettingFields();
  addUserAttributes();

  const permissions = (app.data.settings['fof-upload.mimePermissions'] ?? []) as unknown as { slug: string; label: string }[];

  permissions.forEach(({ slug, label }) => {
    app.registry.for('fof-upload').registerPermission(
      {
        icon: 'far fa-file',
        label: app.translator.trans('fof-upload.admin.permissions.upload_mime_label', { label }),
        permission: `fof-upload.upload-mime.${slug}`,
      },
      'start',
      45
    );
  });
});

import './admin';
