import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import FormGroup from 'flarum/common/components/FormGroup';
import Select from 'flarum/common/components/Select';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import { providerOptions, type S3Provider } from '../utils/storageProviders';

export interface S3ProviderSettingAttrs extends ComponentAttrs {
  /** The endpoint, which is what's saved. */
  stream: Stream<string>;
  label: Mithril.Children;
  help?: Mithril.Children;
  provider: S3Provider;
  onProviderChange: (provider: string) => void;
}

/**
 * The S3 endpoint, led by the provider that says what one looks like. Amazon S3 needs none.
 */
export default class S3ProviderSetting<CustomAttrs extends S3ProviderSettingAttrs = S3ProviderSettingAttrs> extends Component<CustomAttrs> {
  view(): Mithril.Children {
    return [this.providerField(), this.endpointField()];
  }

  providerField(): Mithril.Children {
    const { provider, onProviderChange } = this.attrs;

    return (
      <div className="Form-group">
        <label htmlFor="fof-upload-s3-provider">{app.translator.trans('fof-upload.admin.labels.aws-s3.provider')}</label>
        <div className="helpText">{app.translator.trans('fof-upload.admin.help_texts.s3_provider')}</div>
        <Select id="fof-upload-s3-provider" options={providerOptions()} value={provider.key} onchange={onProviderChange} />
      </div>
    );
  }

  endpointField(): Mithril.Children {
    const { provider, stream, label, help } = this.attrs;

    if (provider.key === 'aws') return null;

    return <FormGroup type="text" stream={stream} label={label} help={help} placeholder={provider.endpointHint} />;
  }
}
