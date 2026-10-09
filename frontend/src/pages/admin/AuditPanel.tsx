import { useState } from 'react';
import { api } from '../../api/client';
import type { AuditEntry } from '../../api/types';
import { Button } from '../../components/ui/Button';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/States';
import { useAsync } from '../../hooks/useAsync';
import { formatDateTime } from '../../lib/format';

const PAGE_SIZE = 20;

export function AuditPanel() {
  const [page, setPage] = useState(1);
  const logs = useAsync(() => api.get<AuditEntry[]>(`/admin/audit-logs?page=${page}&page_size=${PAGE_SIZE}`), [page]);
  const total = logs.data?.meta?.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));

  return (
    <section className="card">
      {logs.error && !logs.data ? (
        <ErrorState message={logs.error} onRetry={logs.reload} />
      ) : !logs.data ? (
        <LoadingState />
      ) : logs.data.data.length === 0 ? (
        <EmptyState title="No audit entries yet" />
      ) : (
        <>
          <div className="table-wrap">
            <table className="data-table">
              <thead>
                <tr>
                  {['When', 'User', 'Action', 'Record'].map((title) => (
                    <th key={title} scope="col">
                      {title}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody>
                {logs.data.data.map((entry) => (
                  <tr key={entry.id}>
                    <td data-label="When">{formatDateTime(entry.created_at)}</td>
                    <td data-label="User">{entry.user_name ?? 'System'}</td>
                    <td data-label="Action">{entry.action}</td>
                    <td data-label="Record">{entry.entity_type}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <div className="pagination">
            <span>{total} entries</span>
            <div>
              <Button size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                Previous
              </Button>
              <span className="page-label">
                Page {page} of {pages}
              </span>
              <Button size="sm" disabled={page >= pages} onClick={() => setPage(page + 1)}>
                Next
              </Button>
            </div>
          </div>
        </>
      )}
    </section>
  );
}
