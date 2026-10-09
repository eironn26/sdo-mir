import { useEffect, useState } from 'react';
import { ApiError, api } from '../../api/client';
import { Button } from '../../components/ui/Button';
import { Field } from '../../components/ui/Field';
import { ErrorState, LoadingState } from '../../components/ui/States';
import { useToast } from '../../context/ToastContext';
import { useAsync } from '../../hooks/useAsync';

interface Settings {
  division_name: string;
  max_upload_mb: number;
  require_mov_on_submit: boolean;
}

export function SettingsPanel({ onChanged }: { onChanged: () => void }) {
  const toast = useToast();
  const settings = useAsync(() => api.get<Settings>('/admin/settings').then((result) => result.data), []);
  const [values, setValues] = useState<Settings | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  useEffect(() => setValues(settings.data), [settings.data]);

  if (settings.error && !values) return <ErrorState message={settings.error} onRetry={settings.reload} />;
  if (!values) return <LoadingState />;

  const save = async () => {
    setBusy(true);
    setErrors({});
    try {
      await api.put('/admin/settings', values);
      toast.success('Settings saved.');
      onChanged();
    } catch (failure) {
      if (failure instanceof ApiError) setErrors(failure.details);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="card form-grid">
      <Field label="Default division / office" htmlFor="setting-division" error={errors.division_name}>
        <input id="setting-division" className="input" value={values.division_name} onChange={(event) => setValues({ ...values, division_name: event.target.value })} />
      </Field>
      <Field label="Maximum upload size (MB)" htmlFor="setting-upload" error={errors.max_upload_mb}>
        <input id="setting-upload" className="input" type="number" min={1} max={25} value={values.max_upload_mb} onChange={(event) => setValues({ ...values, max_upload_mb: Number(event.target.value) })} />
      </Field>
      <label className="checkbox">
        <input type="checkbox" checked={values.require_mov_on_submit} onChange={(event) => setValues({ ...values, require_mov_on_submit: event.target.checked })} />
        Require at least one MOV file for every accomplishment before submission
      </label>
      <div>
        <Button variant="primary" loading={busy} onClick={() => void save()}>
          Save settings
        </Button>
      </div>
    </section>
  );
}
