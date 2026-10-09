import { type ReactNode, useState } from 'react';
import { ApiError, api } from '../../api/client';
import { Button } from '../../components/ui/Button';
import { Modal } from '../../components/ui/Dialog';
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/States';
import { useToast } from '../../context/ToastContext';
import { useAsync } from '../../hooks/useAsync';
import { ResourceForm } from './ResourceForm';
import type { FormValues, ResourceConfig } from './types';

interface ResourceManagerProps<T extends { id: string }> {
  config: ResourceConfig<T>;
  onChanged?: () => void;
  onSaved?: (response: unknown, editing: boolean) => void;
  filter?: (rows: T[]) => T[];
  toolbar?: ReactNode;
  rowActions?: (row: T) => ReactNode;
  defaults?: FormValues;
}

export function ResourceManager<T extends { id: string }>({ config, onChanged, onSaved, filter, toolbar, rowActions, defaults }: ResourceManagerProps<T>) {
  const toast = useToast();
  const list = useAsync(() => api.get<T[]>(config.path).then((result) => result.data), [config.path]);
  const [editing, setEditing] = useState<T | null>(null);
  const [creating, setCreating] = useState(false);
  const [values, setValues] = useState<FormValues>(config.blank);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const rows = filter && list.data ? filter(list.data) : list.data ?? [];
  const open = creating || editing !== null;

  const openCreate = () => {
    setValues({ ...config.blank, ...defaults });
    setErrors({});
    setCreating(true);
  };

  const openEdit = (row: T) => {
    setValues(config.toForm(row));
    setErrors({});
    setEditing(row);
  };

  const close = () => {
    setCreating(false);
    setEditing(null);
  };

  const save = async () => {
    setBusy(true);
    setErrors({});
    const payload = config.toPayload ? config.toPayload(values, editing !== null) : values;
    try {
      const response = editing ? await api.put<unknown>(`${config.path}/${editing.id}`, payload) : await api.post<unknown>(config.path, payload);
      toast.success(`${config.singular} saved.`);
      close();
      list.reload();
      onChanged?.();
      onSaved?.(response.data, editing !== null);
    } catch (failure) {
      if (failure instanceof ApiError) {
        setErrors(failure.details);
        if (Object.keys(failure.details).length === 0 || failure.status === 409) toast.error(failure.message);
      }
    } finally {
      setBusy(false);
    }
  };

  const move = async (index: number, direction: -1 | 1) => {
    if (!config.orderPath) return;
    const ids = rows.map((row) => row.id);
    [ids[index], ids[index + direction]] = [ids[index + direction], ids[index]];
    try {
      await api.put(config.orderPath, { ids });
      list.reload();
      onChanged?.();
    } catch (failure) {
      toast.error(failure instanceof ApiError ? failure.message : 'Unable to reorder.');
    }
  };

  return (
    <section className="card">
      <div className="card-head">
        <div className="toolbar">{toolbar}</div>
        <Button variant="primary" icon="plus" onClick={openCreate}>
          Add {config.singular.toLowerCase()}
        </Button>
      </div>
      {list.error && !list.data ? (
        <ErrorState message={list.error} onRetry={list.reload} />
      ) : !list.data ? (
        <LoadingState />
      ) : rows.length === 0 ? (
        <EmptyState title={`No ${config.singular.toLowerCase()} records`} description="Use the button above to add the first one." />
      ) : (
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                {config.columns.map((column) => (
                  <th key={column.header} scope="col">
                    {column.header}
                  </th>
                ))}
                <th scope="col">Actions</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row, index) => (
                <tr key={row.id}>
                  {config.columns.map((column) => (
                    <td key={column.header} data-label={column.header}>
                      {column.render(row)}
                    </td>
                  ))}
                  <td data-label="Actions">
                    <div className="row-actions">
                      {config.orderPath && (
                        <>
                          <button type="button" className="icon-button" disabled={index === 0} onClick={() => void move(index, -1)} aria-label="Move up">
                            ↑
                          </button>
                          <button type="button" className="icon-button" disabled={index === rows.length - 1} onClick={() => void move(index, 1)} aria-label="Move down">
                            ↓
                          </button>
                        </>
                      )}
                      <Button size="sm" icon="edit" onClick={() => openEdit(row)}>
                        Edit
                      </Button>
                      {rowActions?.(row)}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      <Modal
        open={open}
        title={`${editing ? 'Edit' : 'Add'} ${config.singular.toLowerCase()}`}
        onClose={close}
        footer={
          <>
            <Button onClick={close} disabled={busy}>
              Cancel
            </Button>
            <Button variant="primary" onClick={() => void save()} loading={busy}>
              Save
            </Button>
          </>
        }
      >
        <ResourceForm fields={config.fields} values={values} errors={errors} editing={editing !== null} onChange={setValues} />
      </Modal>
    </section>
  );
}
