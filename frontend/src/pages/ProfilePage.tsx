import { type FormEvent, useRef, useState } from 'react';
import { ApiError, api, ownSignatureUrl } from '../api/client';
import { Button } from '../components/ui/Button';
import { Field } from '../components/ui/Field';
import { useAuth, useCurrentUser } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { ROLE_LABELS } from '../lib/format';
import { SignaturePad } from './SignaturePad';

function PasswordForm() {
  const { refresh } = useAuth();
  const toast = useToast();
  const [values, setValues] = useState({ current_password: '', new_password: '' });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setErrors({});
    try {
      await api.post('/auth/change-password', values);
      setValues({ current_password: '', new_password: '' });
      toast.success('Password updated.');
      await refresh();
    } catch (failure) {
      if (failure instanceof ApiError) setErrors(Object.keys(failure.details).length ? failure.details : { new_password: failure.message });
    } finally {
      setBusy(false);
    }
  };

  return (
    <form className="card form-grid" onSubmit={(event) => void submit(event)}>
      <h2>Change password</h2>
      <Field label="Current password" htmlFor="current-password" error={errors.current_password}>
        <input id="current-password" className="input" type="password" autoComplete="current-password" value={values.current_password} onChange={(event) => setValues({ ...values, current_password: event.target.value })} />
      </Field>
      <Field label="New password" htmlFor="new-password" error={errors.new_password} hint="At least 10 characters with upper and lower case letters and a number.">
        <input id="new-password" className="input" type="password" autoComplete="new-password" value={values.new_password} onChange={(event) => setValues({ ...values, new_password: event.target.value })} />
      </Field>
      <div>
        <Button type="submit" variant="primary" loading={busy} disabled={!values.current_password || !values.new_password}>
          Update password
        </Button>
      </div>
    </form>
  );
}

function SignatureCard() {
  const user = useCurrentUser();
  const { refresh } = useAuth();
  const toast = useToast();
  const [version, setVersion] = useState(0);
  const input = useRef<HTMLInputElement>(null);

  const save = async (blob: Blob) => {
    try {
      await api.upload('/me/signature', blob, 'signature.png', undefined, 'PUT');
      setVersion((value) => value + 1);
      await refresh();
      toast.success('Signature saved.');
    } catch (failure) {
      toast.error(failure instanceof ApiError ? Object.values(failure.details)[0] ?? failure.message : 'Unable to save the signature.');
    }
  };

  const remove = async () => {
    await api.delete('/me/signature');
    setVersion((value) => value + 1);
    await refresh();
    toast.success('Signature removed.');
  };

  return (
    <section className="card">
      <h2>Electronic signature</h2>
      <p className="muted">Your signature is attached to reports when you submit, note or approve them. Draw it below or upload a PNG image.</p>
      {user.has_signature && (
        <div className="signature-preview">
          <img src={ownSignatureUrl(version)} alt="Your saved signature" />
          <Button variant="ghost" icon="trash" onClick={() => void remove()}>
            Remove signature
          </Button>
        </div>
      )}
      <SignaturePad onSave={save} />
      <input ref={input} type="file" accept="image/png" hidden onChange={(event) => { const file = event.target.files?.[0]; if (file) void save(file); event.target.value = ''; }} />
      <Button icon="upload" onClick={() => input.current?.click()}>
        Upload PNG instead
      </Button>
    </section>
  );
}

export function ProfilePage() {
  const user = useCurrentUser();
  return (
    <div className="page narrow">
      <h1>My profile</h1>
      {user.must_change_password && (
        <div className="alert alert-warning" role="alert">
          You are using a temporary password. Please set a new password to continue.
        </div>
      )}
      <section className="card">
        <dl className="details">
          <dt>Name</dt>
          <dd>{user.full_name}</dd>
          <dt>Email</dt>
          <dd>{user.email}</dd>
          <dt>Role</dt>
          <dd>{ROLE_LABELS[user.role]}</dd>
          <dt>Position</dt>
          <dd>{user.position_name ?? '—'}</dd>
        </dl>
      </section>
      <SignatureCard />
      <PasswordForm />
    </div>
  );
}
