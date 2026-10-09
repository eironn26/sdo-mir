import { useId } from 'react';

interface OutputFieldProps {
  value: string;
  error?: string;
  suggestion: string;
  onChange: (value: string) => void;
}

export function OutputField({ value, error, suggestion, onChange }: OutputFieldProps) {
  const id = useId();
  return (
    <div className="output-field">
      <label htmlFor={id} className="sr-only">
        Output / immediate outcome
      </label>
      <textarea
        id={id}
        className={`input textarea ${error ? 'is-invalid' : ''}`}
        rows={4}
        maxLength={3000}
        value={value}
        placeholder="Describe the output or immediate outcome"
        onChange={(event) => onChange(event.target.value)}
      />
      {suggestion && suggestion !== value && (
        <button type="button" className="link-button" onClick={() => onChange(suggestion)}>
          Use standard outcome wording
        </button>
      )}
      {error && <p className="field-error">{error}</p>}
    </div>
  );
}
