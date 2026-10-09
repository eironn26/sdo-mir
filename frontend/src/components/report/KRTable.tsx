import { useMemo } from 'react';
import type { Catalog, KRCategory, MovFile, ServerRow } from '../../api/types';
import { type EditorRow, blankRow } from '../../lib/report';
import { Button } from '../ui/Button';
import { EmptyState } from '../ui/States';
import { COLUMN_TITLES, KRRow } from './KRRow';
import { KRRowReadOnly } from './KRRowReadOnly';

export interface RowHandlers {
  reportId: string;
  patch: (id: string, update: (row: EditorRow) => EditorRow) => void;
  remove: (id: string) => void;
  move: (id: string, direction: -1 | 1) => void;
  updateFiles: (id: string, update: (files: MovFile[]) => MovFile[]) => void;
  ensureSaved: () => Promise<boolean>;
  add: (row: EditorRow) => void;
}

interface KRTableProps {
  category: KRCategory;
  catalog: Catalog;
  rows: EditorRow[];
  readOnlyRows?: ServerRow[];
  period: { start: string; end: string };
  errors: Record<string, string>;
  handlers: RowHandlers;
}

export function KRTable({ category, catalog, rows, readOnlyRows, period, errors, handlers }: KRTableProps) {
  const editable = readOnlyRows === undefined;
  const entries = readOnlyRows ?? rows;
  const venueOptions = useMemo(() => {
    const used = new Set(rows.flatMap((row) => row.school_ids));
    return catalog.schools
      .filter((school) => school.is_active || used.has(school.id))
      .map((school) => ({ value: school.id, label: school.name, hint: school.school_code ?? undefined }));
  }, [catalog.schools, rows]);
  const usedActivities = new Set(rows.map((row) => row.activity_id));
  const suggestions = category.activities.filter((activity) => activity.is_active && !usedActivities.has(activity.id));
  const activityById = new Map(category.activities.map((activity) => [activity.id, activity]));

  return (
    <section className="kr-section" aria-labelledby={`kr-${category.id}`}>
      <header className="kr-heading">
        <h3 id={`kr-${category.id}`}>
          <span className="kr-code">{category.code}</span>
          {category.title}
        </h3>
        <span className="kr-count">{entries.length === 1 ? '1 entry' : `${entries.length} entries`}</span>
      </header>
      <div className="table-wrap">
        <table className="report-table">
          <thead>
            <tr>
              {COLUMN_TITLES.map((title) => (
                <th key={title} scope="col">
                  {title}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {entries.length === 0 && (
              <tr className="empty-row">
                <td colSpan={4}>
                  <EmptyState
                    title="No accomplishments recorded"
                    description={editable ? 'Add only the activities that apply to this reporting period.' : 'Nothing was recorded for this table.'}
                  />
                </td>
              </tr>
            )}
            {readOnlyRows
              ? readOnlyRows.map((row) => <KRRowReadOnly key={row.id} row={row} />)
              : rows.map((row, index) => (
                  <KRRow
                    key={row.id}
                    row={row}
                    position={index + 1}
                    category={category}
                    activity={row.activity_id ? activityById.get(row.activity_id) : undefined}
                    venueOptions={venueOptions}
                    period={period}
                    settings={catalog.settings}
                    errors={errors}
                    canMoveUp={index > 0}
                    canMoveDown={index < rows.length - 1}
                    handlers={handlers}
                  />
                ))}
          </tbody>
        </table>
      </div>
      {editable && (
        <footer className="kr-footer">
          <Button icon="plus" onClick={() => handlers.add(blankRow(category))}>
            Add accomplishment
          </Button>
          {suggestions.length > 0 && (
            <div className="suggestions">
              <span>Suggested activities:</span>
              {suggestions.map((activity) => (
                <button key={activity.id} type="button" className="suggestion" title={activity.description} onClick={() => handlers.add(blankRow(category, activity))}>
                  <span>+</span> {activity.description}
                </button>
              ))}
            </div>
          )}
        </footer>
      )}
    </section>
  );
}
