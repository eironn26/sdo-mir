import { formatTime } from '../../lib/format';
import type { SaveState } from '../../hooks/useReportEditor';

interface SaveIndicatorProps {
  state: SaveState;
  lastSaved: Date | null;
  message: string | null;
}

export function SaveIndicator({ state, lastSaved, message }: SaveIndicatorProps) {
  const label = { saved: 'Saved', saving: 'Saving…', unsaved: 'Unsaved changes', error: 'Not saved' }[state];
  return (
    <div className={`save-indicator save-${state}`} role="status" aria-live="polite">
      <span className="save-dot" aria-hidden="true" />
      <span>{label}</span>
      {lastSaved && state !== 'error' && <span className="save-time">Last saved: {formatTime(lastSaved)}</span>}
      {message && state === 'error' && <span className="save-time">{message}</span>}
    </div>
  );
}
