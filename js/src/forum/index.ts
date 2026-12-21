import app from 'flarum/forum/app';
import downloadButtonInteraction from './downloadButtonInteraction';
import addUploadButton from './addUploadButton';
import addUserPageButton from './addUserPageButton';
import addUserAttributes from '../common/addUserAttributes';

export { default as extend } from './extend';

app.initializers.add('fof-upload', () => {
  addUserAttributes();
  addUploadButton();
  downloadButtonInteraction();
  addUserPageButton();
});
