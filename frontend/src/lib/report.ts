import type { Activity, KRCategory, MovFile, Report, ReportDocument, ServerRow } from '../api/types';
import { newId } from './format';

export const BLANK = '____';
export const QUANTITY_PRESETS = [1, 2, 3, 4, 5, 10, 20, 50, 100];

export interface EditorRow {
  id: string;
  kr_category_id: string;
  activity_id: string | null;
  activity_text: string;
  activity_date: string | null;
  school_ids: string[];
  quantities: Record<string, number>;
  output_text: string;
  mov_files: MovFile[];
}

export interface EditorHeader {
  position_id: string;
  division_office: string;
  period_start: string;
  period_end: string;
}

export const toEditorRow = (row: ServerRow): EditorRow => ({
  id: row.id,
  kr_category_id: row.kr_category_id,
  activity_id: row.activity_id,
  activity_text: row.activity_text,
  activity_date: row.activity_date,
  school_ids: row.venues.map((venue) => venue.id),
  quantities: Object.fromEntries(row.quantities.map((item) => [item.field_id, item.value])),
  output_text: row.output_text,
  mov_files: row.mov_files,
});

export const toEditorHeader = (report: Report): EditorHeader => ({
  position_id: report.position_id,
  division_office: report.division_office,
  period_start: report.period_start,
  period_end: report.period_end,
});

export const fillTemplate = (activity: Activity, quantities: Record<string, number>) => {
  let index = 0;
  return activity.output_template.split(BLANK).reduce((text, part, position) => {
    if (position === 0) return part;
    const field = activity.quantity_fields[index++];
    const value = field ? quantities[field.id] : undefined;
    return `${text}${value === undefined ? BLANK : value}${part}`;
  }, '');
};

export const blankRow = (category: KRCategory, activity?: Activity): EditorRow => ({
  id: newId(),
  kr_category_id: category.id,
  activity_id: activity?.id ?? null,
  activity_text: activity?.description ?? '',
  activity_date: null,
  school_ids: [],
  quantities: {},
  output_text: activity ? fillTemplate(activity, {}) : '',
  mov_files: [],
});

export const changeQuantity = (row: EditorRow, activity: Activity, fieldId: string, value: number | undefined): EditorRow => {
  const quantities = { ...row.quantities };
  if (value === undefined) delete quantities[fieldId];
  else quantities[fieldId] = value;
  const follows = row.output_text === '' || row.output_text === fillTemplate(activity, row.quantities);
  return { ...row, quantities, output_text: follows ? fillTemplate(activity, quantities) : row.output_text };
};

export const changeActivity = (row: EditorRow, activity: Activity): EditorRow => ({
  ...row,
  activity_id: activity.id,
  activity_text: activity.description,
  quantities: {},
  output_text: row.output_text.trim() === '' ? fillTemplate(activity, {}) : row.output_text,
});

export const toPayload = (header: EditorHeader, rows: EditorRow[], lockVersion: number) => ({
  lock_version: lockVersion,
  ...header,
  rows: rows.map((row) => ({
    id: row.id,
    kr_category_id: row.kr_category_id,
    activity_id: row.activity_id,
    activity_date: row.activity_date || null,
    school_ids: row.school_ids,
    quantities: row.quantities,
    output_text: row.output_text,
  })),
});

export const headerErrors = (header: EditorHeader) => {
  const errors: Record<string, string> = {};
  if (!header.period_start) errors.period_start = 'Select the start date.';
  if (!header.period_end) errors.period_end = 'Select the end date.';
  if (header.period_start && header.period_end && header.period_end < header.period_start) {
    errors.period_end = 'The end date cannot be earlier than the start date.';
  }
  if (!header.division_office.trim()) errors.division_office = 'Enter the division or office.';
  return errors;
};

export const mapServerErrors = (details: Record<string, string>, rows: EditorRow[]) => {
  const mapped: Record<string, string> = {};
  for (const [path, message] of Object.entries(details)) {
    const indexed = path.match(/^rows\[(\d+)\]\.(\w+)/);
    if (indexed && rows[Number(indexed[1])]) mapped[`rows.${rows[Number(indexed[1])].id}.${indexed[2]}`] = message;
    else mapped[path] = message;
  }
  return mapped;
};

export const documentToState = (document: ReportDocument) => ({
  header: toEditorHeader(document.report),
  rows: document.rows.map(toEditorRow),
});
