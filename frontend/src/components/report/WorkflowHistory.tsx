import type { HistoryEntry } from '../../api/types';
import { STATUS_LABELS, formatDateTime } from '../../lib/format';

export function WorkflowHistory({ history }: { history: HistoryEntry[] }) {
  if (history.length === 0) return null;
  return (
    <section className="card history" aria-labelledby="history-title">
      <h2 id="history-title">Workflow history</h2>
      <ol>
        {history.map((entry) => (
          <li key={entry.id}>
            <strong>{entry.to_status === 'draft' ? 'Returned for revision' : STATUS_LABELS[entry.to_status]}</strong>
            <span> by {entry.actor_name} · {formatDateTime(entry.created_at)}</span>
            {entry.remarks && <p className="remarks">“{entry.remarks}”</p>}
          </li>
        ))}
      </ol>
    </section>
  );
}
