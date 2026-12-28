import User from 'flarum/common/models/User';
import Model from 'flarum/common/Model';

export default function addUserAttributes(): void {
  (User.prototype as any).viewOthersMediaLibrary = Model.attribute('fof-upload-viewOthersMediaLibrary');
  (User.prototype as any).deleteOthersMediaLibrary = Model.attribute('fof-upload-deleteOthersMediaLibrary');
  (User.prototype as any).uploadCountCurrent = Model.attribute('fof-upload-uploadCountCurrent');
  (User.prototype as any).uploadCountAll = Model.attribute('fof-upload-uploadCountAll');
  (User.prototype as any).uploadSharedFiles = Model.attribute('fof-upload-uploadSharedFiles');
  (User.prototype as any).accessSharedFiles = Model.attribute('fof-upload-accessSharedFiles');
}
