import app from 'flarum/common/app';
import { IFormModalAttrs } from 'flarum/common/components/FormModal';
import FormModal from 'flarum/common/components/FormModal';
import Switch from 'flarum/common/components/Switch';
import mimeToIcon from '../mimeToIcon';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import type { ApiPayloadPlural } from 'flarum/common/Store';
import type File from '../models/File';

type NativeFile = globalThis.File;

interface CustomAttrs extends IFormModalAttrs {
  onUploadComplete: (files: File | File[]) => void;
}

interface UploadOptions {
  shared: boolean;
  hidden: boolean;
}

export default class UploadSharedFileModal extends FormModal<CustomAttrs> {
  files: NativeFile[] = [];
  fileInput: HTMLInputElement | null = null;
  options: UploadOptions = {
    shared: true,
    hidden: false,
  };
  loading: boolean = false;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);
  }

  className() {
    return 'UploadSharedFileModal Modal--medium';
  }

  title() {
    return app.translator.trans('fof-upload.lib.upload-shared-file-modal.title');
  }

  onFileChange(e: Event) {
    const target = e.target as HTMLInputElement;
    if (target.files) {
      this.addFiles(Array.from(target.files));
    }
  }

  addFiles(newFiles: NativeFile[]) {
    this.files.push(...newFiles);
    m.redraw();
  }

  onDragOver(e: DragEvent) {
    e.preventDefault();
    e.stopPropagation();
  }

  onDrop(e: DragEvent) {
    e.preventDefault();
    e.stopPropagation();
    if (e.dataTransfer && e.dataTransfer.files) {
      this.addFiles(Array.from(e.dataTransfer.files));
    }
  }

  onDropzoneClick() {
    if (this.fileInput) {
      this.fileInput.click();
    }
  }

  content() {
    return (
      <div className="Modal-body">
        <div
          className="UploadSharedFileModal-dropzone"
          onclick={() => this.onDropzoneClick()}
          ondragover={this.onDragOver.bind(this)}
          ondrop={this.onDrop.bind(this)}
        >
          {app.translator.trans('fof-upload.lib.upload-shared-file-modal.dropzone')}
          <input
            type="file"
            multiple
            onchange={this.onFileChange.bind(this)}
            style={{ opacity: 0, position: 'absolute', left: '-9999px' }}
            oncreate={(vnode: Mithril.VnodeDOM) => {
              this.fileInput = vnode.dom as HTMLInputElement;
            }}
          />
        </div>
        <div className="UploadSharedFileModal-files">
          {this.files.map((file: NativeFile) => {
            const isImage = file.type.startsWith('image/');
            return (
              <div className="UploadedFile">
                {isImage ? <img src={URL.createObjectURL(file as Blob)} alt={file.name} /> : <i className={mimeToIcon(file.type)}></i>}
                <div className="UploadedFile-name">{file.name}</div>
                {/* Remove button */}
                <Button
                  className="Button Button--icon Button--link UploadedFile-remove"
                  icon="fas fa-times"
                  onclick={() => {
                    this.files = this.files.filter((f: NativeFile) => f !== file);
                  }}
                />
              </div>
            );
          })}
        </div>
        <div className="UploadSharedFileModal-options Form-group">
          <Switch state={this.options.hidden} onchange={(value: boolean) => (this.options.hidden = value)}>
            {app.translator.trans('fof-upload.lib.upload-shared-file-modal.hide-from-media-gallery')}
          </Switch>
        </div>
        <div className="UploadSharedFileModal-submit App-primaryControl">
          <Button
            className="Button Button--primary"
            icon="fas fa-upload"
            loading={this.loading}
            onclick={this.upload.bind(this)}
            disabled={!this.files.length || this.loading}
          >
            {app.translator.trans('fof-upload.lib.upload-shared-file-modal.upload')}
          </Button>
        </div>
      </div>
    );
  }

  /**
   * One request per file: the files before a refused one would already be stored,
   * and uploaded again by a retry. Only the refused ones stay in the list.
   */
  async upload() {
    this.loading = true;
    this.alertAttrs = null;
    m.redraw();

    for (const file of [...this.files]) {
      const results = await this.uploadFile(file).catch(() => null);

      if (results) {
        this.files = this.files.filter((f) => f !== file);
        this.attrs.onUploadComplete(app.store.pushPayload(results) as unknown as File | File[]);
      }
    }

    if (!this.files.length) this.hide();

    this.loaded();
  }

  uploadFile(file: NativeFile): Promise<ApiPayloadPlural> {
    const formData = new FormData();

    formData.append('files[]', file);

    (Object.keys(this.options) as (keyof UploadOptions)[]).forEach((key) => {
      formData.append(`options[${key}]`, String(this.options[key]));
    });

    return app.request<ApiPayloadPlural>({
      method: 'POST',
      url: app.forum.attribute('apiUrl') + '/fof/upload',
      serialize: (raw: FormData) => raw, // Prevent mithril from trying to serialize FormData
      body: formData,
      errorHandler: this.onerror.bind(this),
    });
  }
}
