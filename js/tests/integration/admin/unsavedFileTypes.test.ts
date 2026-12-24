import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
// Load the admin entry point first: UploadPage and it import each other.
import '../../../src/admin';
import UploadPage from '../../../src/admin/components/UploadPage';

const SETTING = 'fof-upload.mimeTypes';

beforeAll(() => {
  bootstrapAdmin();
  app.boot();
});

function openPage(stored?: string) {
  app.data.extensions['fof-upload'] = { id: 'fof-upload', extra: { 'flarum-extension': { title: 'Upload' } } } as any;

  if (stored === undefined) delete app.data.settings[SETTING];
  else app.data.settings[SETTING] = stored;

  const page = new (UploadPage as any)() as UploadPage;
  page.oninit({ attrs: { id: 'fof-upload' } } as any);

  return page;
}

describe('Unsaved changes of the file types', () => {
  it.each([
    ['nothing is stored', undefined],
    ['an empty list is stored', '[]'],
    ['a rule is stored', '{"^image\\\\/png$":{"adapter":"local","template":"just-url"}}'],
    ['the stored rule has escaped slashes', '{"^image\\\\\\/png$":{"adapter":"local","template":"just-url"}}'],
  ])('has none on open when %s', (_, stored) => {
    const page = openPage(stored);

    expect(page.changed()).toBe(false);
    expect(page.tabChanged('files')).toBe(false);
  });

  it('has some after an edit and none after the save', async () => {
    const page = openPage();
    page.deleteMimeType(Object.keys(page.values.mimeTypes())[0]);

    expect(page.changed()).toBe(true);
    expect(page.tabChanged('files')).toBe(true);

    const request = app.request;
    app.request = (() => Promise.resolve({})) as any;

    try {
      page.onsubmit(new Event('submit'));
      await new Promise((resolve) => setTimeout(resolve));
    } finally {
      app.request = request;
    }

    expect(page.changed()).toBe(false);
    expect(page.tabChanged('files')).toBe(false);
  });

  it('still has some after a failed save', async () => {
    const page = openPage();
    page.deleteMimeType(Object.keys(page.values.mimeTypes())[0]);

    const request = app.request;
    app.request = (() => Promise.reject(new Error('failed'))) as any;

    try {
      page.onsubmit(new Event('submit'));
      await new Promise((resolve) => setTimeout(resolve));
    } finally {
      app.request = request;
    }

    expect(page.changed()).toBe(true);
  });
});
