import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import { type S3Provider } from '../utils/storageProviders';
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
    view(): Mithril.Children;
    providerField(): Mithril.Children;
    endpointField(): Mithril.Children;
}
