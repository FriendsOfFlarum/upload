import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import { type SizeUnit } from '../utils/fileSize';
export interface FileSizeSettingAttrs extends ComponentAttrs {
    /** The size in kilobytes. */
    stream: Stream<string>;
    label: Mithril.Children;
    /** The unit last chosen; without one, the largest that shows a whole number. */
    unit?: SizeUnit;
    onUnitChange?: (unit: SizeUnit) => void;
}
export default class FileSizeSetting<CustomAttrs extends FileSizeSettingAttrs = FileSizeSettingAttrs> extends Component<CustomAttrs> {
    protected readonly inputId: any;
    unit: SizeUnit;
    /** As typed: worked back from kilobytes, "0." and "0" on the way to "0.5" would be lost. */
    amount: string;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    view(): Mithril.Children;
    notes(): Mithril.Children;
    kilobytes(): number;
    setAmount(amount: string): void;
    changeUnit(unit: SizeUnit): void;
    protected showIn(unit: SizeUnit): void;
}
