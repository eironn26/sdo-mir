import { Field } from '../../components/ui/Field';
import { Button } from '../../components/ui/Button';
import type { FieldDef, FormValues } from './types';

interface LabelItem {
  id?: string;
  label: string;
}

interface ResourceFormProps {
  fields: FieldDef[];
  values: FormValues;
  errors: Record<string, string>;
  editing: boolean;
  onChange: (values: FormValues) => void;
}

export function ResourceForm({ fields, values, errors, editing, onChange }: ResourceFormProps) {
  const set = (name: string, value: unknown) => onChange({ ...values, [name]: value });
  return (
    <div className="form-grid">
      {fields
        .filter((field) => !(field.createOnly && editing))
        .map((field) => {
          const id = `field-${field.name}`;
          const value = values[field.name];
          if (field.type === 'checkbox') {
            return (
              <label key={field.name} className="checkbox">
                <input type="checkbox" checked={Boolean(value)} onChange={(event) => set(field.name, event.target.checked)} />
                {field.label}
              </label>
            );
          }
          if (field.type === 'labels') {
            const items = (value as LabelItem[]) ?? [];
            return (
              <Field key={field.name} label={field.label} error={errors[field.name]} hint={field.hint}>
                <div className="stack">
                  {items.map((item, index) => (
                    <div key={item.id ?? index} className="label-row">
                      <input
                        className="input"
                        aria-label={`${field.label} ${index + 1}`}
                        value={item.label}
                        maxLength={80}
                        onChange={(event) => set(field.name, items.map((entry, position) => (position === index ? { ...entry, label: event.target.value } : entry)))}
                      />
                      <button type="button" className="icon-button danger" aria-label="Remove quantity field" onClick={() => set(field.name, items.filter((_, position) => position !== index))}>
                        ×
                      </button>
                    </div>
                  ))}
                  {items.length < 6 && (
                    <div>
                      <Button size="sm" icon="plus" onClick={() => set(field.name, [...items, { label: '' }])}>
                        Add quantity field
                      </Button>
                    </div>
                  )}
                </div>
              </Field>
            );
          }
          return (
            <Field key={field.name} label={field.label} htmlFor={id} error={errors[field.name]} hint={field.hint} required={field.required}>
              {field.type === 'textarea' ? (
                <textarea id={id} className="input textarea" rows={3} value={String(value ?? '')} onChange={(event) => set(field.name, event.target.value)} />
              ) : field.type === 'select' ? (
                <select id={id} className="input" value={String(value ?? '')} onChange={(event) => set(field.name, event.target.value)}>
                  {field.options?.map((option) => (
                    <option key={option.value} value={option.value}>
                      {option.label}
                    </option>
                  ))}
                </select>
              ) : (
                <input id={id} className="input" type={field.type} autoComplete="off" value={String(value ?? '')} onChange={(event) => set(field.name, event.target.value)} />
              )}
            </Field>
          );
        })}
    </div>
  );
}
