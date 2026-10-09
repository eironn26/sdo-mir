import type { ServerRow } from '../../api/types';
import { formatDate } from '../../lib/format';
import { MOVFileList } from './MOVFileList';
import { COLUMN_TITLES } from './KRRow';

export function KRRowReadOnly({ row }: { row: ServerRow }) {
  return (
    <tr className="report-row">
      <td data-label={COLUMN_TITLES[0]}>{row.activity_text}</td>
      <td data-label={COLUMN_TITLES[1]}>
        <strong>{formatDate(row.activity_date) || '—'}</strong>
        <ul className="plain-list">
          {row.venues.map((venue) => (
            <li key={venue.id}>{venue.name}</li>
          ))}
        </ul>
      </td>
      <td data-label={COLUMN_TITLES[2]}>
        <p className="preline">{row.output_text || '—'}</p>
        {row.quantities.length > 0 && (
          <p className="quantity-summary">{row.quantities.map((item) => `${item.label}: ${item.value}`).join(' · ')}</p>
        )}
      </td>
      <td data-label={COLUMN_TITLES[3]}>{row.mov_files.length ? <MOVFileList files={row.mov_files} /> : '—'}</td>
    </tr>
  );
}
