import type { ReportStatus as Status } from '../../api/types';
import { STATUS_LABELS } from '../../lib/format';

export function ReportStatus({ status }: { status: Status }) {
  return <span className={`badge badge-${status}`}>{STATUS_LABELS[status]}</span>;
}
