import { useState } from 'react';
import type { Activity, CatalogSettings, KRCategory } from '../../api/types';
import { type EditorRow, changeActivity, changeQuantity, fillTemplate } from '../../lib/report';
import { Button } from '../ui/Button';
import { ConfirmationDialog } from '../ui/Dialog';
import type { SelectOption } from '../ui/SearchSelect';
import { ActivitySelector } from './ActivitySelector';
import { DateVenueSelector } from './DateVenueSelector';
import { MOVUploader } from './MOVUploader';
import { OutputField } from './OutputField';
import { QuantityInput } from './QuantityInput';
import type { RowHandlers } from './KRTable';

interface KRRowProps {
  row: EditorRow;
  position: number;
  category: KRCategory;
  activity: Activity | undefined;
  venueOptions: SelectOption[];
  period: { start: string; end: string };
  settings: CatalogSettings;
  errors: Record<string, string>;
  canMoveUp: boolean;
  canMoveDown: boolean;
  handlers: RowHandlers;
}

export const COLUMN_TITLES = ['Action Taken / Activity Conducted', 'Date / Venue', 'Output / Immediate Outcome', 'Means of Verification (MOV)'] as const;

export function KRRow({ row, position, category, activity, venueOptions, period, settings, errors, canMoveUp, canMoveDown, handlers }: KRRowProps) {
  const [confirming, setConfirming] = useState(false);
  const error = (field: string) => errors[`rows.${row.id}.${field}`];
  const hasError = Object.keys(errors).some((key) => key.startsWith(`rows.${row.id}.`));
  const patch = (update: (current: EditorRow) => EditorRow) => handlers.patch(row.id, update);

  return (
    <tr id={`row-${row.id}`} className={`report-row ${hasError ? 'has-error' : ''}`}>
      <td data-label={COLUMN_TITLES[0]}>
        <div className="row-number">
          {category.code} · Entry {position}
        </div>
        <ActivitySelector
          activities={category.activities}
          value={row.activity_id}
          snapshot={row.activity_text}
          invalid={Boolean(error('activity_id'))}
          onSelect={(selected) => patch((current) => changeActivity(current, selected))}
        />
        {error('activity_id') && <p className="field-error">{error('activity_id')}</p>}
        <div className="row-tools">
          <button type="button" className="icon-button" disabled={!canMoveUp} onClick={() => handlers.move(row.id, -1)} aria-label="Move entry up">
            ↑
          </button>
          <button type="button" className="icon-button" disabled={!canMoveDown} onClick={() => handlers.move(row.id, 1)} aria-label="Move entry down">
            ↓
          </button>
          <Button size="sm" variant="ghost" icon="trash" onClick={() => setConfirming(true)}>
            Delete
          </Button>
        </div>
      </td>
      <td data-label={COLUMN_TITLES[1]}>
        <DateVenueSelector
          date={row.activity_date}
          schoolIds={row.school_ids}
          venueOptions={venueOptions}
          min={period.start}
          max={period.end}
          dateError={error('activity_date')}
          venueError={error('school_ids')}
          onDateChange={(date) => patch((current) => ({ ...current, activity_date: date }))}
          onVenuesChange={(ids) => patch((current) => ({ ...current, school_ids: ids }))}
        />
      </td>
      <td data-label={COLUMN_TITLES[2]}>
        <div className="stack">
          {activity?.quantity_fields.map((field) => (
            <QuantityInput
              key={field.id}
              label={field.label}
              value={row.quantities[field.id]}
              onChange={(value) => patch((current) => changeQuantity(current, activity, field.id, value))}
            />
          ))}
          <OutputField
            value={row.output_text}
            error={error('output_text')}
            suggestion={activity ? fillTemplate(activity, row.quantities) : ''}
            onChange={(value) => patch((current) => ({ ...current, output_text: value }))}
          />
        </div>
      </td>
      <td data-label={COLUMN_TITLES[3]}>
        <MOVUploader
          reportId={handlers.reportId}
          rowId={row.id}
          files={row.mov_files}
          settings={settings}
          guidance={activity?.mov_guidance ?? ''}
          error={error('mov_files')}
          ensureSaved={handlers.ensureSaved}
          onUploaded={(file) => handlers.updateFiles(row.id, (files) => [...files, file])}
          onRemoved={(file) => handlers.updateFiles(row.id, (files) => files.filter((item) => item.id !== file.id))}
        />
      </td>
      <ConfirmationDialog
        open={confirming}
        title="Delete this accomplishment?"
        message={<p>This entry and all of its attached files will be permanently removed from the report.</p>}
        confirmLabel="Delete entry"
        tone="danger"
        onConfirm={() => handlers.remove(row.id)}
        onCancel={() => setConfirming(false)}
      />
    </tr>
  );
}
