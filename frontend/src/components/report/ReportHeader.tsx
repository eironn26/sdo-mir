import type { Catalog, Report } from '../../api/types';
import type { EditorHeader } from '../../lib/report';
import { Field } from '../ui/Field';

interface ReportHeaderProps {
  report: Report;
  header: EditorHeader;
  catalog: Catalog;
  editable: boolean;
  errors: Record<string, string>;
  onChange: (patch: Partial<EditorHeader>) => void;
}

export function ReportHeader({ report, header, catalog, editable, errors, onChange }: ReportHeaderProps) {
  const positions = catalog.positions.filter((position) => position.is_reportable && (position.is_active || position.id === header.position_id));
  const applyPeriod = (id: string) => {
    const period = catalog.reporting_periods.find((item) => item.id === id);
    if (period) onChange({ period_start: period.start_date, period_end: period.end_date });
  };
  return (
    <header className="report-header">
      <p className="report-agency">Schools Division Office of Muntinlupa</p>
      <h1 className="report-title">MONTHLY INDIVIDUAL ACCOMPLISHMENT REPORT</h1>
      <div className="header-grid">
        <Field label="Name" htmlFor="report-name">
          <input id="report-name" className="input" value={report.owner_name} readOnly />
        </Field>
        <Field label="Position" htmlFor="report-position" error={errors.position_id}>
          <select id="report-position" className="input" value={header.position_id} disabled={!editable} onChange={(event) => onChange({ position_id: event.target.value })}>
            {positions.map((position) => (
              <option key={position.id} value={position.id}>
                {position.name}
              </option>
            ))}
          </select>
        </Field>
        <Field label="Division/Office" htmlFor="report-division" error={errors.division_office}>
          <input id="report-division" className="input" value={header.division_office} readOnly={!editable} maxLength={120} onChange={(event) => onChange({ division_office: event.target.value })} />
        </Field>
        <fieldset className="period">
          <legend>Reporting Period</legend>
          <Field label="From" htmlFor="period-from" error={errors.period_start}>
            <input id="period-from" type="date" className="input" value={header.period_start} disabled={!editable} onChange={(event) => onChange({ period_start: event.target.value })} />
          </Field>
          <Field label="To" htmlFor="period-to" error={errors.period_end}>
            <input id="period-to" type="date" className="input" value={header.period_end} min={header.period_start || undefined} disabled={!editable} onChange={(event) => onChange({ period_end: event.target.value })} />
          </Field>
          {editable && catalog.reporting_periods.length > 0 && (
            <Field label="Quick select" htmlFor="period-preset">
              <select id="period-preset" className="input" value="" onChange={(event) => applyPeriod(event.target.value)}>
                <option value="">Choose a defined period…</option>
                {catalog.reporting_periods.map((period) => (
                  <option key={period.id} value={period.id}>
                    {period.label}
                  </option>
                ))}
              </select>
            </Field>
          )}
        </fieldset>
      </div>
    </header>
  );
}
