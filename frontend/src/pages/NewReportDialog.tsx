import { useState } from 'react';
import { ApiError, api } from '../api/client';
import type { ReportDocument } from '../api/types';
import { Button } from '../components/ui/Button';
import { Modal } from '../components/ui/Dialog';
import { Field } from '../components/ui/Field';
import { useCurrentUser } from '../context/AuthContext';
import { useCatalog } from '../context/CatalogContext';
import { navigate } from '../router';

const monthBounds = () => {
  const now = new Date();
  const iso = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  return { start: iso(new Date(now.getFullYear(), now.getMonth(), 1)), end: iso(new Date(now.getFullYear(), now.getMonth() + 1, 0)) };
};

export function NewReportDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const user = useCurrentUser();
  const { catalog } = useCatalog();
  const positions = catalog.positions.filter((position) => position.is_reportable && position.is_active);
  const [positionId, setPositionId] = useState(positions.find((position) => position.id === user.position_id)?.id ?? positions[0]?.id ?? '');
  const [period, setPeriod] = useState(monthBounds);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const localErrors = () => {
    const found: Record<string, string> = {};
    if (!period.start) found.period_start = 'Select the start date.';
    if (!period.end) found.period_end = 'Select the end date.';
    if (period.start && period.end && period.end < period.start) found.period_end = 'The end date cannot be earlier than the start date.';
    return found;
  };

  const create = async () => {
    const found = localErrors();
    setErrors(found);
    if (Object.keys(found).length > 0 || busy) return;
    setBusy(true);
    try {
      const { data } = await api.post<ReportDocument>('/reports', { period_start: period.start, period_end: period.end, position_id: positionId });
      onClose();
      await navigate(`/reports/${data.report.id}`);
    } catch (failure) {
      if (failure instanceof ApiError) setErrors({ ...failure.details, form: failure.message });
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal
      open={open}
      title="Create new report"
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose} disabled={busy}>
            Cancel
          </Button>
          <Button variant="primary" onClick={() => void create()} loading={busy}>
            Create report
          </Button>
        </>
      }
    >
      <div className="form-grid">
        {errors.form && !errors.period_start && (
          <div className="alert alert-danger" role="alert">
            {errors.form}
          </div>
        )}
        <Field label="Position" htmlFor="new-position" error={errors.position_id}>
          <select id="new-position" className="input" value={positionId} onChange={(event) => setPositionId(event.target.value)}>
            {positions.map((position) => (
              <option key={position.id} value={position.id}>
                {position.name}
              </option>
            ))}
          </select>
        </Field>
        {catalog.reporting_periods.length > 0 && (
          <Field label="Defined reporting period" htmlFor="new-preset">
            <select
              id="new-preset"
              className="input"
              value=""
              onChange={(event) => {
                const chosen = catalog.reporting_periods.find((item) => item.id === event.target.value);
                if (chosen) setPeriod({ start: chosen.start_date, end: chosen.end_date });
              }}
            >
              <option value="">Choose…</option>
              {catalog.reporting_periods.map((item) => (
                <option key={item.id} value={item.id}>
                  {item.label}
                </option>
              ))}
            </select>
          </Field>
        )}
        <Field label="From" htmlFor="new-from" error={errors.period_start}>
          <input id="new-from" type="date" className="input" value={period.start} onChange={(event) => setPeriod({ ...period, start: event.target.value })} />
        </Field>
        <Field label="To" htmlFor="new-to" error={errors.period_end}>
          <input id="new-to" type="date" className="input" value={period.end} min={period.start || undefined} onChange={(event) => setPeriod({ ...period, end: event.target.value })} />
        </Field>
      </div>
    </Modal>
  );
}
