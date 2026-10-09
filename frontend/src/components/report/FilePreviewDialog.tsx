import { fileUrl } from '../../api/client';
import type { MovFile } from '../../api/types';
import { Modal } from '../ui/Dialog';

export function FilePreviewDialog({ file, onClose }: { file: MovFile | null; onClose: () => void }) {
  return (
    <Modal open={file !== null} title={file?.original_name ?? 'Preview'} onClose={onClose} wide>
      {file &&
        (file.mime_type === 'application/pdf' ? (
          <iframe className="preview-frame" src={fileUrl(file.id)} title={`Preview of ${file.original_name}`} />
        ) : (
          <img className="preview-image" src={fileUrl(file.id)} alt={file.original_name} />
        ))}
    </Modal>
  );
}
