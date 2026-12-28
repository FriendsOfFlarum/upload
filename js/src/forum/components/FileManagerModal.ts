import fireDebugWarning from 'flarum/common/helpers/fireDebugWarning';
import CommonFileManagerModal from '../../common/components/FileManagerModal';
import insertFiles from '../utils/insertFiles';

export default class FileManagerModal extends CommonFileManagerModal {
  onSelect() {
    if (this.attrs.onSelect) {
      super.onSelect();

      return;
    }

    this.hide();
    this.insertIntoComposer();
  }

  /**
   * @deprecated The composer insert when the modal is opened without `onSelect`.
   * Pass `onSelect`, or import the modal from `common/components/FileManagerModal`;
   * this default will be removed in a future release.
   */
  insertIntoComposer() {
    fireDebugWarning(
      '[fof/upload deprecation] Opening FileManagerModal without onSelect is deprecated; pass onSelect (the composer insert default will be removed).\n\nSee: https://github.com/FriendsOfFlarum/upload/pull/566'
    );

    insertFiles(this.selectedFiles);
  }
}
