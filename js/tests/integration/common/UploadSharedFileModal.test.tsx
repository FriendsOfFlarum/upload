import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import type { FlarumRequestOptions } from 'flarum/common/Application';
import ModalManagerState from 'flarum/common/states/ModalManagerState';
import RequestError from 'flarum/common/utils/RequestError';
import m from 'mithril';
import mq from 'mithril-query';
import UploadSharedFileModal from '../../../src/common/components/UploadSharedFileModal';

const submit = '.UploadSharedFileModal-submit button';
const flush = () => new Promise((resolve) => setTimeout(resolve));
const nameOf = (options: FlarumRequestOptions<any>) => (options.body.get('files[]') as File).name;

/** As core's app.request() does: the handler is told, then the promise rejects. */
function refuse(options: FlarumRequestOptions<any>) {
  const error = new RequestError(422, '{}', options, {} as XMLHttpRequest);
  error.alert = { type: 'error', content: 'Uploading files of this type is not allowed.' };
  options.errorHandler?.(error);

  return Promise.reject(error);
}

describe('UploadSharedFileModal', () => {
  const onUploadComplete = jest.fn();
  let request: any;

  beforeAll(() => {
    bootstrapForum();
    app.forum = { attribute: (name: string) => (name === 'apiUrl' ? '/api' : undefined) } as any;
  });

  beforeEach(() => {
    onUploadComplete.mockClear();
    request = jest
      .spyOn(app, 'request')
      .mockImplementation((options: any) => (nameOf(options).endsWith('.txt') ? refuse(options) : Promise.resolve({ data: [] })) as any);
  });

  afterEach(() => request.mockRestore());

  function open(...names: string[]) {
    const attrs = { state: new ModalManagerState(), animateShow: () => {}, animateHide: () => {}, onUploadComplete };
    const modal = mq({ view: () => m(UploadSharedFileModal as any, { ...attrs }) });
    modal.trigger('.UploadSharedFileModal-dropzone', 'drop', { dataTransfer: { files: names.map((name) => new File(['x'], name)) } });

    return modal;
  }

  it('shows why a file was refused and can be used again', async () => {
    const modal = open('notes.txt');
    modal.click(submit);
    await flush();
    modal.redraw();

    expect(modal).toContainRaw('Uploading files of this type is not allowed.');
    expect(modal).toHaveElement(`${submit}:not([disabled])`);
    expect(onUploadComplete).not.toHaveBeenCalled();
  });

  it('keeps only the refused files, so a retry does not upload the others again', async () => {
    const modal = open('a.jpg', 'notes.txt', 'b.jpg');
    modal.click(submit);
    await flush();
    modal.redraw();

    expect(onUploadComplete).toHaveBeenCalledTimes(2);
    expect(modal).toContainRaw('notes.txt');
    expect(modal).not.toContainRaw('.jpg');

    modal.click(submit);
    await flush();

    expect(request.mock.calls.map(([options]: any) => nameOf(options))).toEqual(['a.jpg', 'notes.txt', 'b.jpg', 'notes.txt']);
  });
});
