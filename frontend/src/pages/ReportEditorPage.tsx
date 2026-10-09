import { useEffect, useMemo, useState } from 'react';
import { ApiError, api } from '../api/client';
import type { ReportDocument } from '../api/types';
import { ReportActions, type WorkflowAction } from '../components/report/ReportActions';
import { ReportHeader } from '../components/report/ReportHeader';
import { KRTable, type RowHandlers } from '../components/report/KRTable';
import { SaveIndicator } from '../components/report/SaveIndicator';
import { SignatureSection } from '../components/report/SignatureSection';
import { WorkflowHistory } from '../components/report/WorkflowHistory';
import { ReportStatus } from '../components/ui/ReportStatus';
import { ErrorState, LoadingState } from '../components/ui/States';
import { useCatalog } from '../context/CatalogContext';
import { useCurrentUser } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { useAsync } from '../hooks/useAsync';
import { useReportEditor } from '../hooks/useReportEditor';
import { formatPeriod } from '../lib/format';
import { Link, navigate } from '../router';

interface ReportViewProps {
  document: ReportDocument;
  onChanged: () => void;
}

function ReportView({ document, onChanged }: ReportViewProps) {
  const user = useCurrentUser();
  const toast = useToast();
  const { catalog } = useCatalog();
  const { report } = document;
  const editable = report.owner_id === user.id && report.status === 'draft';
  const editor = useReportEditor(document, editable);
  const { state, actions } = editor;
  const [submitErrors, setSubmitErrors] = useState<Record<string, string>>({});

  useEffect(() => setSubmitErrors({}), [state.revision]);

  const errors = { ...editor.serverErrors, ...submitErrors };
  const categories = catalog.kr_categories.filter((category) => category.is_active || document.rows.some((row) => row.kr_category_id === category.id));
  const lastReturn = [...document.history].reverse().find((entry) => entry.to_status === 'draft');

  const handlers: RowHandlers = useMemo(
    () => ({
      reportId: report.id,
      patch: actions.patchRow,
      remove: actions.removeRow,
      move: actions.moveRow,
      updateFiles: actions.updateFiles,
      ensureSaved: editor.save,
      add: actions.addRow,
    }),
    [report.id, actions, editor.save],
  );

  const runWorkflow = async (action: WorkflowAction, remarks?: string) => {
    try {
      if (action === 'delete') {
        await api.delete(`/reports/${report.id}`);
        toast.success('Draft deleted.');
        await navigate('/');
        return;
      }
      if (action === 'submit' && !(await editor.save())) {
        toast.error('Fix the highlighted fields before submitting.');
        return;
      }
      await api.post(`/reports/${report.id}/${action}`, action === 'return' ? { remarks } : undefined);
      if (action === 'return') {
        toast.success('Report returned to the owner.');
        await navigate('/');
        return;
      }
      toast.success({ submit: 'Report submitted.', note: 'Report marked as Noted.', approve: 'Report approved.' }[action] ?? 'Done.');
      onChanged();
    } catch (failure) {
      if (failure instanceof ApiError && failure.status === 422 && action === 'submit') {
        setSubmitErrors(failure.details);
        toast.error(failure.details.rows ?? 'Complete the highlighted entries before submitting.');
        const first = Object.keys(failure.details).find((key) => key.startsWith('rows.'))?.split('.')[1];
        if (first) window.setTimeout(() => window.document.getElementById(`row-${first}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 50);
        return;
      }
      toast.error(failure instanceof ApiError ? failure.message : 'The action could not be completed.');
    }
  };

  return (
    <div className="editor">
      <div className="editor-bar">
        <div className="editor-bar-main">
          <Link to="/" className="back-link">
            ← Dashboard
          </Link>
          <ReportStatus status={report.status} />
          <span className="editor-period">{formatPeriod(report.period_start, report.period_end)}</span>
          {editable && <SaveIndicator state={editor.saveState} lastSaved={editor.lastSaved} message={editor.saveMessage} />}
        </div>
        <ReportActions report={report} user={user} editable={editable} onSave={editor.save} onWorkflow={runWorkflow} />
      </div>

      {editable && lastReturn?.remarks && (
        <div className="alert alert-warning" role="alert">
          <strong>Returned for revision by {lastReturn.actor_name}.</strong> “{lastReturn.remarks}”
        </div>
      )}
      {!editable && (
        <div className="alert alert-info">
          This report is <strong>{report.status}</strong> and cannot be edited{report.owner_id !== user.id ? ` (owned by ${report.owner_name})` : ''}.
        </div>
      )}
      {errors.rows && (
        <div className="alert alert-danger" role="alert">
          {errors.rows}
        </div>
      )}

      <article className="paper">
        <ReportHeader report={report} header={state.header} catalog={catalog} editable={editable} errors={{ ...errors, ...editor.headerErrors }} onChange={actions.patchHeader} />
        {categories.map((category) => (
          <KRTable
            key={category.id}
            category={category}
            catalog={catalog}
            rows={state.rows.filter((row) => row.kr_category_id === category.id)}
            readOnlyRows={editable ? undefined : document.rows.filter((row) => row.kr_category_id === category.id)}
            period={{ start: state.header.period_start, end: state.header.period_end }}
            errors={errors}
            handlers={handlers}
          />
        ))}
        <SignatureSection signatures={document.signatures} />
      </article>
      <WorkflowHistory history={document.history} />
    </div>
  );
}

export function ReportEditorPage({ reportId }: { reportId: string }) {
  const { data, error, reload } = useAsync(() => api.get<ReportDocument>(`/reports/${reportId}`).then((result) => result.data), [reportId]);
  if (error && !data) return <ErrorState message={error} onRetry={reload} />;
  if (!data) return <LoadingState label="Opening report…" />;
  return <ReportView key={`${data.report.id}:${data.report.status}:${data.report.version}`} document={data} onChanged={reload} />;
}

