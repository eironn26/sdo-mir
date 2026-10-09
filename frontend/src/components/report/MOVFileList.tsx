import { useState } from 'react';
import { fileUrl } from '../../api/client';
import type { MovFile } from '../../api/types';
import { formatBytes } from '../../lib/format';
import { ConfirmationDialog } from '../ui/Dialog';
import { Icon } from '../ui/Icon';
import { FilePreviewDialog } from './FilePreviewDialog';

export interface PendingUpload {
  key: string;
  name: string;
  size: number;
  progress: number;
  error?: string;
}

interface MOVFileListProps {
  files: MovFile[];
  pending?: PendingUpload[];
  onRemove?: (file: MovFile) => Promise<void>;
  onDismiss?: (key: string) => void;
}

export function MOVFileList({ files, pending = [], onRemove, onDismiss }: MOVFileListProps) {
  const [previewing, setPreviewing] = useState<MovFile | null>(null);
  const [removing, setRemoving] = useState<MovFile | null>(null);
  const [busy, setBusy] = useState(false);

  const confirmRemove = async () => {
    if (!removing || !onRemove) return;
    setBusy(true);
    try {
      await onRemove(removing);
    } finally {
      setBusy(false);
      setRemoving(null);
    }
  };

  return (
    <>
      <ul className="file-list">
        {files.map((file) => (
          <li key={file.id} className="file-item">
            <span className="file-type">{file.extension.toUpperCase()}</span>
            <div className="file-meta">
              <span className="file-name" title={file.original_name}>
                {file.original_name}
              </span>
              <span className="file-sub">
                {file.extension.toUpperCase()} · {formatBytes(file.size_bytes)} · <span className="file-status">Uploaded</span>
              </span>
            </div>
            <div className="file-actions">
              {file.previewable && (
                <button type="button" className="icon-button" onClick={() => setPreviewing(file)} aria-label={`Preview ${file.original_name}`} title="Preview">
                  <Icon name="eye" />
                </button>
              )}
              <a className="icon-button" href={fileUrl(file.id, true)} aria-label={`Download ${file.original_name}`} title="Download">
                <Icon name="download" />
              </a>
              {onRemove && (
                <button type="button" className="icon-button danger" onClick={() => setRemoving(file)} aria-label={`Remove ${file.original_name}`} title="Remove">
                  <Icon name="trash" />
                </button>
              )}
            </div>
          </li>
        ))}
        {pending.map((item) => (
          <li key={item.key} className={`file-item ${item.error ? 'is-failed' : ''}`}>
            <span className="file-type">{item.name.split('.').pop()?.toUpperCase().slice(0, 4)}</span>
            <div className="file-meta">
              <span className="file-name" title={item.name}>
                {item.name}
              </span>
              {item.error ? (
                <span className="file-sub error-text" role="alert">
                  Failed — {item.error}
                </span>
              ) : (
                <>
                  <span className="file-sub">
                    {formatBytes(item.size)} · Uploading {Math.round(item.progress * 100)}%
                  </span>
                  <span className="progress">
                    <span style={{ width: `${Math.round(item.progress * 100)}%` }} />
                  </span>
                </>
              )}
            </div>
            {item.error && onDismiss && (
              <button type="button" className="icon-button" onClick={() => onDismiss(item.key)} aria-label={`Dismiss ${item.name}`}>
                <Icon name="x" />
              </button>
            )}
          </li>
        ))}
      </ul>
      <FilePreviewDialog file={previewing} onClose={() => setPreviewing(null)} />
      <ConfirmationDialog
        open={removing !== null}
        title="Remove this file?"
        message={<p>“{removing?.original_name}” will be permanently removed from this accomplishment.</p>}
        confirmLabel="Remove file"
        tone="danger"
        busy={busy}
        onConfirm={() => void confirmRemove()}
        onCancel={() => setRemoving(null)}
      />
    </>
  );
}

