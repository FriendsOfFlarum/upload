import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Select from 'flarum/common/components/Select';
import withAttr from 'flarum/common/utils/withAttr';
import type Stream from 'flarum/common/utils/Stream';
import generateElementId from 'flarum/common/utils/generateElementId';
import type Mithril from 'mithril';
import { bestUnitForKb, effectivePhpLimitKb, fromKb, humanizeKb, toKb, UNIT_TO_KB, type SizeUnit } from '../utils/fileSize';

export interface FileSizeSettingAttrs extends ComponentAttrs {
  /** The size in kilobytes. */
  stream: Stream<string>;
  label: Mithril.Children;
  /** The unit last chosen; without one, the largest that shows a whole number. */
  unit?: SizeUnit;
  onUnitChange?: (unit: SizeUnit) => void;
}

export default class FileSizeSetting<CustomAttrs extends FileSizeSettingAttrs = FileSizeSettingAttrs> extends Component<CustomAttrs> {
  protected readonly inputId = generateElementId();

  unit!: SizeUnit;
  /** As typed: worked back from kilobytes, "0." and "0" on the way to "0.5" would be lost. */
  amount!: string;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.showIn(this.attrs.unit ?? bestUnitForKb(this.kilobytes()));
  }

  view(): Mithril.Children {
    return (
      <div className="Form-group">
        <label htmlFor={this.inputId}>{this.attrs.label}</label>
        <div className="UploadPage-maxFileSize">
          <input
            id={this.inputId}
            className="FormControl UploadPage-maxFileSize-value"
            type="number"
            min="0"
            step="any"
            value={this.amount}
            oninput={withAttr('value', this.setAmount.bind(this))}
          />
          <Select
            className="UploadPage-maxFileSize-unit"
            options={Object.fromEntries(Object.keys(UNIT_TO_KB).map((unit) => [unit, unit]))}
            value={this.unit}
            onchange={this.changeUnit.bind(this)}
            aria-label={app.translator.trans('fof-upload.admin.labels.preferences.max_file_size_unit', {}, true)}
          />
        </div>
        {this.notes()}
      </div>
    );
  }

  notes(): Mithril.Children {
    const kb = this.kilobytes();
    const post = app.data.settings['fof-upload.php_ini.post_max_size'];
    const upload = app.data.settings['fof-upload.php_ini.upload_max_filesize'];
    const phpLimit = effectivePhpLimitKb(post, upload);

    return [
      <p className="helpText">
        {app.translator.trans('fof-upload.admin.labels.preferences.max_file_size_equivalent', { value: humanizeKb(kb), kb: kb.toLocaleString() })}
      </p>,
      phpLimit !== null && kb > phpLimit ? (
        <Alert type="warning" dismissible={false}>
          {app.translator.trans('fof-upload.admin.warnings.max_file_size_exceeds_php', { limit: humanizeKb(phpLimit), post, upload })}
        </Alert>
      ) : (
        <p className="helpText">{app.translator.trans('fof-upload.admin.labels.preferences.php_ini_values', { post, upload })}</p>
      ),
    ];
  }

  kilobytes(): number {
    return Number(this.attrs.stream()) || 0;
  }

  setAmount(amount: string): void {
    const parsed = parseFloat(amount);

    this.amount = amount;
    this.attrs.stream(Number.isFinite(parsed) ? String(toKb(Math.max(0, parsed), this.unit)) : '');
  }

  changeUnit(unit: SizeUnit): void {
    this.showIn(unit);
    this.attrs.onUnitChange?.(unit);
  }

  protected showIn(unit: SizeUnit): void {
    const kb = this.kilobytes();

    this.unit = unit;
    this.amount = kb ? String(fromKb(kb, unit)) : '';
  }
}
