import app from 'flarum/forum/app';
import { insertWithDisplayName } from './applyDisplayName';
import type File from '../../common/models/File';

export default function insertFiles(fileIds: string[]): void {
  const files = fileIds
    .map((fileId) => (app.store.getById('files', fileId) || app.store.getById('shared-files', fileId)) as File | undefined)
    .filter((file): file is File => !!file && typeof file.bbcode === 'function');

  if (!app.composer.editor) return;

  const insert = (bbcode: string) => app.composer.editor!.insertAtCursor(bbcode + '\n', false);

  // Prompting per file would chain modals, so only a single file gets the display-name prompt.
  if (files.length === 1) {
    insertWithDisplayName(files[0], insert);

    return;
  }

  files.forEach((file) => insert(file.bbcode()));
}
