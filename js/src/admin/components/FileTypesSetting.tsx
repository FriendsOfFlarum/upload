import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Select from 'flarum/common/components/Select';
import Tooltip from 'flarum/common/components/Tooltip';
import ItemList from 'flarum/common/utils/ItemList';
import extractText from 'flarum/common/utils/extractText';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import MimeTypeRow from './MimeTypeRow';
import { assignPermissions, parseFileTypes, type FileTypeConfig } from '../utils/fileTypes';
import { buildPattern, MIME_PRESETS } from '../utils/mimePatterns';
import { downloadTemplates, uploadMethods } from '../utils/uploadOptions';

export interface FileTypesSettingAttrs extends ComponentAttrs {
  /** The rules as JSON: each pattern with its storage, template and permission. */
  stream: Stream<string>;
  label: Mithril.Children;
  /** The rows as last edited, among them the ones that can't be saved. */
  rows?: FileTypeRow[];
  onRowsChange?: (rows: FileTypeRow[]) => void;
}

export type FileTypeRow = {
  id: number;
  pattern: string;
  config: FileTypeConfig;
  /** As it was when the page was opened. A row added since has none. */
  saved?: FileTypeConfig;
};

export default class FileTypesSetting<CustomAttrs extends FileTypesSettingAttrs = FileTypesSettingAttrs> extends Component<CustomAttrs> {
  /** The rows have ids, as a pattern changes while it's edited. */
  rows: FileTypeRow[] = [];

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.rows =
      this.attrs.rows ?? Object.entries(parseFileTypes(this.attrs.stream())).map(([pattern, config], id) => ({ id, pattern, config, saved: config }));
  }

  view(): Mithril.Children {
    return <div className="Form-group UploadPage-fileTypes">{this.items().toArray()}</div>;
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('table', this.table(), 40);

    items.add(
      'order-note',
      <p className="helpText">
        <Icon name="fas fa-circle-info" /> {app.translator.trans('fof-upload.admin.help_texts.mime_order')}
      </p>,
      30
    );

    items.add('tools', <div className="UploadPage-mimeTypeTools">{this.toolItems().toArray()}</div>, 20);

    items.add(
      'templates',
      <details className="UploadPage-templateHelp">
        <summary>{app.translator.trans('fof-upload.admin.help_texts.download_templates')}</summary>
        {this.templateDescriptions()}
      </details>,
      10
    );

    return items;
  }

  table(): Mithril.Children {
    return (
      <table className="UploadPage-mimeTypes" aria-label={extractText(this.attrs.label)}>
        <thead>
          <tr className="UploadPage-mimeTypeHeader">
            {Object.entries(this.columnItems().toObject())
              .sort(([, a], [, b]) => b.priority - a.priority)
              .map(([column, { content }]) => (
                <th className={`UploadPage-mimeTypeHeader--${column}`}>{content}</th>
              ))}
          </tr>
        </thead>
        <tbody>{this.rows.map(this.row.bind(this))}</tbody>
      </table>
    );
  }

  /** The table's headings. Each has its cell, under the same key and priority, in `MimeTypeRow.cellItems()`. */
  columnItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('pattern', this.columnHeader('pattern'), 50);
    items.add('storage', this.columnHeader('storage'), 40);
    items.add('display', this.columnHeader('display'), 30);
    items.add('permission', this.columnHeader('permission'), 20);
    items.add('actions', null, 10);

    return items;
  }

  columnHeader(column: string): Mithril.Children {
    return (
      <Tooltip text={app.translator.trans(`fof-upload.admin.labels.preferences.mime_column_${column}_help`, {}, true)}>
        <span className="UploadPage-columnHeader">{app.translator.trans(`fof-upload.admin.labels.preferences.mime_column_${column}`)}</span>
      </Tooltip>
    );
  }

  row(row: FileTypeRow, index: number): Mithril.Children {
    return (
      <MimeTypeRow
        key={row.id}
        pattern={row.pattern}
        adapter={row.config.adapter}
        template={row.config.template}
        permissionLabel={row.config.permission_label ?? ''}
        adapterOptions={uploadMethods()}
        templateOptions={this.templateOptions()}
        index={index}
        total={this.rows.length}
        error={this.rowError(row)}
        onPatternChange={(pattern: string) => this.updateRow(row, { pattern })}
        onAdapterChange={(adapter: string) => this.updateConfig(row, { adapter })}
        onTemplateChange={(template: string) => this.updateConfig(row, { template })}
        onPermissionLabelChange={(label: string) => this.updatePermissionLabel(row, label)}
        onMove={(direction: -1 | 1) => this.moveRow(row, direction)}
        onRemove={() => this.removeRow(row)}
      />
    );
  }

  toolItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'add',
      <Select
        className="UploadPage-presetSelect"
        options={this.presetOptions()}
        value=""
        onchange={this.addPreset.bind(this)}
        aria-label={app.translator.trans('fof-upload.admin.labels.preferences.mime_add_prompt', {}, true)}
      />,
      20
    );

    items.add(
      'inspect',
      <Button className="Button" icon="fas fa-magnifying-glass" onclick={() => app.modal.show(() => import('./InspectMimeModal'))}>
        {app.translator.trans('fof-upload.admin.labels.inspect-mime')}
      </Button>,
      10
    );

    return items;
  }

  presetOptions(): Record<string, string> {
    return {
      '': app.translator.trans('fof-upload.admin.labels.preferences.mime_add_prompt', {}, true),
      ...Object.fromEntries(
        MIME_PRESETS.map((preset) => [preset.key, app.translator.trans(`fof-upload.admin.labels.mime_presets.${preset.labelKey}`, {}, true)])
      ),
      custom: app.translator.trans('fof-upload.admin.labels.preferences.mime_add_custom', {}, true),
    };
  }

  templateOptions(): Record<string, string> {
    return Object.fromEntries(Object.entries(downloadTemplates()).map(([key, template]) => [key, template.name]));
  }

  templateDescriptions(): Mithril.Children {
    return (
      <ul className="UploadPage-templateList">
        {Object.entries(downloadTemplates()).map(([key, { name, description }]) => (
          <li key={key}>
            <strong>{name}</strong>
            {description ? <span> — {m.trust(description)}</span> : null}
          </li>
        ))}
      </ul>
    );
  }

  /** Files are stored with the last adapter unless told otherwise, as on the backend. */
  defaultAdapter(): string {
    return Object.keys(uploadMethods()).pop() ?? 'local';
  }

  addPreset(key: string): void {
    const preset = MIME_PRESETS.find((preset) => preset.key === key);

    if (preset) {
      this.addRow(buildPattern(preset.type, preset.subtypes), preset.template);
    } else if (key === 'custom') {
      this.addRow(this.unusedPattern(), 'file');
    }
  }

  protected unusedPattern(): string {
    let pattern = '^application\\/octet-stream$';

    for (let n = 2; this.hasPattern(pattern); n++) {
      pattern = `^application\\/octet-stream-${n}$`;
    }

    return pattern;
  }

  protected hasPattern(pattern: string): boolean {
    return this.rows.some((row) => row.pattern === pattern);
  }

  /** Whether a row above has the same pattern. The setting holds one of each, so only the first is saved. */
  isDuplicate(row: FileTypeRow): boolean {
    return this.rows.find((other) => other.pattern === row.pattern)?.id !== row.id;
  }

  /** Why a row can't be saved, if it can't. */
  rowError(row: FileTypeRow): Mithril.Children {
    if (!row.pattern.trim()) return app.translator.trans('fof-upload.admin.labels.preferences.mime_blank');
    if (this.isDuplicate(row)) return app.translator.trans('fof-upload.admin.labels.preferences.mime_duplicate');

    return null;
  }

  addRow(pattern: string, template: string): void {
    if (this.hasPattern(pattern)) return;

    this.setRows([...this.rows, this.newRow(pattern, { adapter: this.defaultAdapter(), template })]);
  }

  updateRow(row: FileTypeRow, changes: Partial<Omit<FileTypeRow, 'id'>>): void {
    this.setRows(this.rows.map((other) => (other.id === row.id ? { ...other, ...changes } : other)));
  }

  updateConfig(row: FileTypeRow, changes: Partial<FileTypeConfig>): void {
    this.updateRow(row, { config: { ...row.config, ...changes } });
  }

  updatePermissionLabel(row: FileTypeRow, label: string): void {
    // Its permission is worked out along with those of the other rows.
    this.updateConfig(row, { permission_label: label.trim() ? label : undefined, permission_slug: undefined, permission_from: undefined });
  }

  /** The first pattern that matches a file wins, so the order counts. */
  moveRow(row: FileTypeRow, direction: -1 | 1): void {
    const rows = [...this.rows];
    const from = rows.findIndex((other) => other.id === row.id);
    const to = from + direction;

    if (from === -1 || to < 0 || to >= rows.length) return;

    rows.splice(to, 0, ...rows.splice(from, 1));
    this.setRows(rows);
  }

  removeRow(row: FileTypeRow): void {
    this.setRows(this.rows.filter((other) => other.id !== row.id));
  }

  protected newRow(pattern: string, config: FileTypeConfig): FileTypeRow {
    return { id: Math.max(-1, ...this.rows.map(({ id }) => id)) + 1, pattern, config };
  }

  protected setRows(rows: FileTypeRow[]): void {
    this.rows = rows;

    const valid = assignPermissions(
      rows.filter((row) => !this.rowError(row)),
      this.knownPermissions()
    );

    this.attrs.onRowsChange?.(rows);
    this.attrs.stream(JSON.stringify(Object.fromEntries(valid.map(({ pattern, config }) => [pattern, config]))));
  }

  /** The slugs of the permissions that have been given their first groups. */
  protected knownPermissions(): string[] {
    return JSON.parse(app.data.settings['fof-upload.seededMimePermissions'] || '[]');
  }
}
