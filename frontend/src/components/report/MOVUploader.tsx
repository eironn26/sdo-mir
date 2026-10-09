import { type DragEvent, useRef, useState } from 'react';
import { ApiError, api } from '../../api/client';
import type { CatalogSettings, MovFile } from '../../api/types';
import { newId } from '../../lib/format';
import { Button } from '../ui/Button';
import { MOVFileList, type PendingUpload } from './MOVFileList';

export const MAX_FILES_PER_ROW = 10;

interface MOVUploaderProps {
  reportId: string;
  rowId: string;
  files: MovFile[];
  settings: CatalogSettings;
  guidance: string;
  error?: string;
  ensureSaved: () => Promise<boolean>;
  onUploaded: (file: MovFile) => void;
  onRemoved: (file: MovFile) => void;
}

export function MOVUploader({ reportId, rowId, files, settings, guidance, error, ensureSaved, onUploaded, onRemoved }: MOVUploaderProps) {
  const [pending, setPending] = useState<PendingUpload[]>([]);
  const [dragging, setDragging] = useState(false);
  const input = useRef<HTMLInputElement>(null);
  const maxBytes = settings.max_upload_mb * 1024 * 1024;

  const patchPending = (key: string, patch: Partial<PendingUpload>) =>
    setPending((items) => items.map((item) => (item.key === key ? { ...item, ...patch } : item)));

  const rejection = (file: File, accepted: number) => {
    const extension = file.name.split('.').pop()?.toLowerCase() ?? '';
    if (!settings.allowed_extensions.includes(extension)) return 'This file type is not allowed.';
    if (file.size === 0) return 'The file is empty.';
    if (file.size > maxBytes) return `The file is larger than ${settings.max_upload_mb} MB.`;
    if (files.length + accepted >= MAX_FILES_PER_ROW) return `Each accomplishment can have at most ${MAX_FILES_PER_ROW} files.`;
    return undefined;
  };

  const startUpload = async (selected: File[]) => {
    let accepted = 0;
    const queue: { key: string; file: File }[] = [];
    const items: PendingUpload[] = selected.map((file) => {
      const problem = rejection(file, accepted);
      const key = newId();
      if (!problem) {
        accepted += 1;
        queue.push({ key, file });
      }
      return { key, name: file.name, size: file.size, progress: 0, error: problem };
    });
    setPending((current) => [...current, ...items]);
    if (queue.length === 0) return;
    if (!(await ensureSaved())) {
      queue.forEach(({ key }) => patchPending(key, { error: 'Fix the report errors so it can be saved first.' }));
      return;
    }
    for (const { key, file } of queue) {
      try {
        const { data } = await api.upload<MovFile>(`/reports/${reportId}/rows/${rowId}/mov`, file, file.name, (progress) => patchPending(key, { progress }));
        setPending((current) => current.filter((item) => item.key !== key));
        onUploaded(data);
      } catch (failure) {
        const details = failure instanceof ApiError ? Object.values(failure.details)[0] ?? failure.message : 'Upload failed.';
        patchPending(key, { error: details });
      }
    }
  };

  const handleDrop = (event: DragEvent<HTMLDivElement>) => {
    event.preventDefault();
    setDragging(false);
    void startUpload(Array.from(event.dataTransfer.files));
  };

  const removeFile = async (file: MovFile) => {
    await api.delete(`/mov/${file.id}`);
    onRemoved(file);
  };

  return (
    <div className="stack">
      <div
        className={`dropzone ${dragging ? 'is-dragging' : ''} ${error ? 'is-invalid' : ''}`}
        onDragOver={(event) => {
          event.preventDefault();
          setDragging(true);
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={handleDrop}
      >
        <input
          ref={input}
          type="file"
          multiple
          hidden
          accept={settings.allowed_extensions.map((extension) => `.${extension}`).join(',')}
          onChange={(event) => {
            void startUpload(Array.from(event.target.files ?? []));
            event.target.value = '';
          }}
        />
        <Button size="sm" icon="upload" onClick={() => input.current?.click()}>
          Add file
        </Button>
        <span className="dropzone-text">or drop files here</span>
      </div>
      {error && <p className="field-error">{error}</p>}
      <MOVFileList files={files} pending={pending} onRemove={removeFile} onDismiss={(key) => setPending((items) => items.filter((item) => item.key !== key))} />
      {guidance && <p className="guidance">Expected MOV: {guidance}</p>}
    </div>
  );
}
