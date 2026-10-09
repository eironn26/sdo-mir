import type { SelectOption } from '../ui/SearchSelect';
import { MultiSearchSelect } from '../ui/SearchSelect';

interface DateVenueSelectorProps {
  date: string | null;
  schoolIds: string[];
  venueOptions: SelectOption[];
  min: string;
  max: string;
  dateError?: string;
  venueError?: string;
  onDateChange: (date: string | null) => void;
  onVenuesChange: (ids: string[]) => void;
}

export function DateVenueSelector({ date, schoolIds, venueOptions, min, max, dateError, venueError, onDateChange, onVenuesChange }: DateVenueSelectorProps) {
  return (
    <div className="stack">
      <div>
        <input
          type="date"
          className={`input ${dateError ? 'is-invalid' : ''}`}
          value={date ?? ''}
          min={min}
          max={max}
          aria-label="Date of activity"
          onChange={(event) => onDateChange(event.target.value || null)}
        />
        {dateError && <p className="field-error">{dateError}</p>}
      </div>
      <div>
        <MultiSearchSelect
          options={venueOptions}
          values={schoolIds}
          invalid={Boolean(venueError)}
          addLabel="Select school / venue"
          searchLabel="Search schools or venues"
          onChange={onVenuesChange}
        />
        {venueError && <p className="field-error">{venueError}</p>}
      </div>
    </div>
  );
}
