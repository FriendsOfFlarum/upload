import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
import { type FileTypeConfig } from '../utils/fileTypes';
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
    rows: FileTypeRow[];
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    view(): Mithril.Children;
    items(): ItemList<Mithril.Children>;
    table(): Mithril.Children;
    /** The table's headings. Each has its cell, under the same key and priority, in `MimeTypeRow.cellItems()`. */
    columnItems(): ItemList<Mithril.Children>;
    columnHeader(column: string): Mithril.Children;
    row(row: FileTypeRow, index: number): Mithril.Children;
    toolItems(): ItemList<Mithril.Children>;
    presetOptions(): Record<string, string>;
    templateOptions(): Record<string, string>;
    templateDescriptions(): Mithril.Children;
    /** Files are stored with the last adapter unless told otherwise, as on the backend. */
    defaultAdapter(): string;
    addPreset(key: string): void;
    protected unusedPattern(): string;
    protected hasPattern(pattern: string): boolean;
    /** Whether a row above has the same pattern. The setting holds one of each, so only the first is saved. */
    isDuplicate(row: FileTypeRow): boolean;
    /** Why a row can't be saved, if it can't. */
    rowError(row: FileTypeRow): Mithril.Children;
    addRow(pattern: string, template: string): void;
    updateRow(row: FileTypeRow, changes: Partial<Omit<FileTypeRow, 'id'>>): void;
    updateConfig(row: FileTypeRow, changes: Partial<FileTypeConfig>): void;
    updatePermissionLabel(row: FileTypeRow, label: string): void;
    /** The first pattern that matches a file wins, so the order counts. */
    moveRow(row: FileTypeRow, direction: -1 | 1): void;
    removeRow(row: FileTypeRow): void;
    protected newRow(pattern: string, config: FileTypeConfig): FileTypeRow;
    protected setRows(rows: FileTypeRow[]): void;
    /** The slugs of the permissions that have been given their first groups. */
    protected knownPermissions(): string[];
}
