import { useEffect, useState } from 'react';
import { api, pdfUrl } from '../api/client';
import type { DashboardStats, ReportStatus as Status, ReportSummary } from '../api/types';
import { Button } from '../components/ui/Button';
import { Icon } from '../components/ui/Icon';
import { ReportStatus } from '../components/ui/ReportStatus';
import { EmptyState, ErrorState, LoadingState } from '../components/ui/States';
import { useCatalog } from '../context/CatalogContext';
import { useAsync } from '../hooks/useAsync';
import { STATUS_LABELS, formatDateTime, formatPeriod } from '../lib/format';
import { Link } from '../router';
import { NewReportDialog } from './NewReportDialog';

interface Filters {
  q: string;
  status: '' | Status;
  position_id: string;
  period_from: string;
  period_to: string;
  page: number;
}

const EMPTY: Filters = { q: '', status: '', position_id: '', period_from: '', period_to: '', page: 1 };
const PAGE_SIZE = 10;

const STAT_CARDS: { key: keyof DashboardStats; label: string }[] = [
  { key: 'draft', label: 'Total Draft Reports' },
  { key: 'submitted', label: 'Submitted Reports' },
  { key: 'for_noting', label: 'Reports for Noting' },
  { key: 'for_approval', label: 'Reports for Approval' },
  { key: 'approved', label: 'Approved Reports' },
];

export function DashboardPage() {
  const { catalog } = useCatalog();
  const [filters, setFilters] = useState<Filters>(EMPTY);
  const [search, setSearch] = useState('');
  const [creating, setCreating] = useState(false);

  useEffect(() => {
    const handle = window.setTimeout(() => setFilters((current) => (current.q === search ? current : { ...current, q: search, page: 1 })), 300);
    return () => window.clearTimeout(handle);
  }, [search]);

  const stats = useAsync(() => api.get<DashboardStats>('/dashboard/stats').then((result) => result.data), []);
  const query = new URLSearchParams({ page: String(filters.page), page_size: String(PAGE_SIZE) });
  (['q', 'status', 'position_id', 'period_from', 'period_to'] as const).forEach((key) => filters[key] && query.set(key, filters[key]));
  const reports = useAsync(() => api.get<ReportSummary[]>(`/reports?${query.toString()}`), [query.toString()]);

  const patch = (change: Partial<Filters>) => setFilters((current) => ({ ...current, ...change, page: 1 }));
  const total = reports.data?.meta?.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / PAGE_SIZE));
  const filtered = Object.entries(filters).some(([key, value]) => key !== 'page' && value !== '');

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>Dashboard</h1>
          <p className="muted">Monitor monthly accomplishment reports and their review status.</p>
        </div>
        <Button variant="primary" icon="plus" onClick={() => setCreating(true)}>
          New report
        </Button>
      </div>

      <section className="stats" aria-label="Report summary">
        {STAT_CARDS.map((card) => (
          <div key={card.key} className="stat">
            <span className="stat-value">{stats.data ? stats.data[card.key] : '–'}</span>
            <span className="stat-label">{card.label}</span>
          </div>
        ))}
      </section>

      <section className="card">
        <div className="filters">
          <label className="search-box">
            <Icon name="search" />
            <input type="search" placeholder="Search employee or position" aria-label="Search employee or position" value={search} onChange={(event) => setSearch(event.target.value)} />
          </label>
          <select className="input" aria-label="Filter by status" value={filters.status} onChange={(event) => patch({ status: event.target.value as Filters['status'] })}>
            <option value="">All statuses</option>
            {(Object.keys(STATUS_LABELS) as Status[]).map((status) => (
              <option key={status} value={status}>
                {STATUS_LABELS[status]}
              </option>
            ))}
          </select>
          <select className="input" aria-label="Filter by position" value={filters.position_id} onChange={(event) => patch({ position_id: event.target.value })}>
            <option value="">All positions</option>
            {catalog.positions.filter((position) => position.is_reportable).map((position) => (
              <option key={position.id} value={position.id}>
                {position.name}
              </option>
            ))}
          </select>
          <label className="inline-date">
            <span>Period from</span>
            <input type="date" className="input" value={filters.period_from} onChange={(event) => patch({ period_from: event.target.value })} />
          </label>
          <label className="inline-date">
            <span>to</span>
            <input type="date" className="input" value={filters.period_to} min={filters.period_from || undefined} onChange={(event) => patch({ period_to: event.target.value })} />
          </label>
          {filtered && (
            <Button
              variant="ghost"
              onClick={() => {
                setSearch('');
                setFilters(EMPTY);
              }}
            >
              Clear
            </Button>
          )}
        </div>

        {reports.error && !reports.data ? (
          <ErrorState message={reports.error} onRetry={reports.reload} />
        ) : !reports.data ? (
          <LoadingState label="Loading reports…" />
        ) : reports.data.data.length === 0 ? (
          <EmptyState
            title={filtered ? 'No reports match your filters' : 'No reports yet'}
            description={filtered ? 'Try changing or clearing the filters.' : 'Create your first monthly accomplishment report to get started.'}
            action={!filtered && <Button variant="primary" icon="plus" onClick={() => setCreating(true)}>New report</Button>}
          />
        ) : (
          <>
            <div className="table-wrap">
              <table className="data-table">
                <thead>
                  <tr>
                    {['Reporting Period', 'Employee Name', 'Position', 'Status', 'Date Updated', 'Actions'].map((title) => (
                      <th key={title} scope="col">
                        {title}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody>
                  {reports.data.data.map((report) => (
                    <tr key={report.id}>
                      <td data-label="Reporting Period">{formatPeriod(report.period_start, report.period_end)}</td>
                      <td data-label="Employee Name">{report.owner_name}</td>
                      <td data-label="Position">{report.position_name}</td>
                      <td data-label="Status">
                        <ReportStatus status={report.status} />
                      </td>
                      <td data-label="Date Updated">{formatDateTime(report.updated_at)}</td>
                      <td data-label="Actions">
                        <div className="row-actions">
                          <Link className="btn btn-secondary btn-sm" to={`/reports/${report.id}`}>
                            {report.status === 'draft' ? 'Continue editing' : 'View'}
                          </Link>
                          <a className="btn btn-ghost btn-sm" href={pdfUrl(report.id)} target="_blank" rel="noopener noreferrer">
                            PDF
                          </a>
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="pagination">
              <span>
                {total} report{total === 1 ? '' : 's'}
              </span>
              <div>
                <Button size="sm" disabled={filters.page <= 1} onClick={() => setFilters({ ...filters, page: filters.page - 1 })}>
                  Previous
                </Button>
                <span className="page-label">
                  Page {filters.page} of {pages}
                </span>
                <Button size="sm" disabled={filters.page >= pages} onClick={() => setFilters({ ...filters, page: filters.page + 1 })}>
                  Next
                </Button>
              </div>
            </div>
          </>
        )}
      </section>
      <NewReportDialog open={creating} onClose={() => setCreating(false)} />
    </div>
  );
}
