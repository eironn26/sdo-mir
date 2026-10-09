import { useState } from 'react';
import type { Report, User } from '../../api/types';
import { downloadReport, printReport } from '../../lib/print';
import { Button } from '../ui/Button';
import { ConfirmationDialog } from '../ui/Dialog';
import { Field } from '../ui/Field';
import { useToast } from '../../context/ToastContext';

export type WorkflowAction = 'submit' | 'note' | 'approve' | 'return' | 'delete';

interface ReportActionsProps {
  report: Report;
  user: User;
  editable: boolean;
  onSave: () => Promise<boolean>;
  onWorkflow: (action: WorkflowAction, remarks?: string) => Promise<void>;
}

const COPY: Record<WorkflowAction, { title: string; message: string; confirm: string; tone: 'primary' | 'danger' }> = {
  submit: { title: 'Submit this report?', message: 'After submission the report is locked and sent to the reviewer. You can edit it again only if it is returned to you.', confirm: 'Submit report', tone: 'primary' },
  note: { title: 'Mark this report as Noted?', message: 'Your electronic signature will be attached as the noting officer and the report will move to the approver.', confirm: 'Mark as Noted', tone: 'primary' },
  approve: { title: 'Approve this report?', message: 'Your electronic signature will be attached and the report will be marked Approved.', confirm: 'Approve report', tone: 'primary' },
  return: { title: 'Return for revision', message: 'The report returns to the owner as a draft. Tell them what needs to change.', confirm: 'Return report', tone: 'danger' },
  delete: { title: 'Delete this draft?', message: 'The draft and every attached file will be permanently deleted.', confirm: 'Delete draft', tone: 'danger' },
};

export function ReportActions({ report, user, editable, onSave, onWorkflow }: ReportActionsProps) {
  const toast = useToast();
  const [pending, setPending] = useState<WorkflowAction | null>(null);
  const [remarks, setRemarks] = useState('');
  const [busy, setBusy] = useState(false);
  const [printing, setPrinting] = useState(false);

  const isOwner = report.owner_id === user.id;
  const canNote = user.role === 'reviewer' && report.status === 'submitted' && !isOwner;
  const canApprove = user.role === 'approver' && report.status === 'noted' && !isOwner;
  const canReturn = canNote || canApprove;
  const remarkError = pending === 'return' && remarks.trim().length < 3 ? 'Enter the reason for returning this report.' : undefined;

  const confirm = async () => {
    if (!pending || remarkError) return;
    setBusy(true);
    try {
      await onWorkflow(pending, pending === 'return' ? remarks.trim() : undefined);
      setPending(null);
      setRemarks('');
    } finally {
      setBusy(false);
    }
  };

  const withFreshSave = async (task: () => Promise<void> | void) => {
    if (editable && !(await onSave())) {
      toast.error('Fix the highlighted fields before exporting.');
      return;
    }
    await task();
  };

  const print = async () => {
    setPrinting(true);
    try {
      await withFreshSave(() => printReport(report.id));
    } catch (failure) {
      toast.error(failure instanceof Error ? failure.message : 'Unable to print.');
    } finally {
      setPrinting(false);
    }
  };

  const copy = pending ? COPY[pending] : COPY.submit;
  return (
    <div className="actions">
      {editable && (
        <Button icon="save" onClick={() => void onSave().then((ok) => ok && toast.success('Draft saved.'))}>
          Save
        </Button>
      )}
      <Button icon="print" onClick={() => void print()} loading={printing}>
        Print Report
      </Button>
      <Button icon="pdf" onClick={() => void withFreshSave(() => downloadReport(report.id))}>
        Export PDF
      </Button>
      {editable && (
        <>
          <Button variant="ghost" icon="trash" onClick={() => setPending('delete')}>
            Delete draft
          </Button>
          <Button variant="primary" icon="send" onClick={() => setPending('submit')}>
            Submit
          </Button>
        </>
      )}
      {canReturn && (
        <Button icon="undo" onClick={() => setPending('return')}>
          Return for revision
        </Button>
      )}
      {canNote && (
        <Button variant="primary" icon="check" onClick={() => setPending('note')}>
          Mark as Noted
        </Button>
      )}
      {canApprove && (
        <Button variant="primary" icon="check" onClick={() => setPending('approve')}>
          Approve
        </Button>
      )}
      <ConfirmationDialog open={pending !== null} title={copy.title} message={<p>{copy.message}</p>} confirmLabel={copy.confirm} tone={copy.tone} busy={busy} onConfirm={() => void confirm()} onCancel={() => setPending(null)}>
        {pending === 'return' && (
          <Field label="Remarks" htmlFor="return-remarks" error={remarks && remarkError ? remarkError : undefined} required>
            <textarea id="return-remarks" className="input textarea" rows={4} maxLength={1000} value={remarks} onChange={(event) => setRemarks(event.target.value)} />
          </Field>
        )}
      </ConfirmationDialog>
    </div>
  );
}
