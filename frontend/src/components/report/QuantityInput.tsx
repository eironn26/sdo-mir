import { useId } from 'react';
import { QUANTITY_PRESETS } from '../../lib/report';

interface QuantityInputProps {
  label: string;
  value: number | undefined;
  onChange: (value: number | undefined) => void;
}

const MAX_QUANTITY = 1000000;

export function QuantityInput({ label, value, onChange }: QuantityInputProps) {
  const id = useId();
  const set = (next: number) => onChange(Math.min(MAX_QUANTITY, Math.max(0, Math.round(next))));
  return (
    <div className="qty">
      <label htmlFor={id}>{label}</label>
      <div className="qty-control">
        <button type="button" aria-label={`Decrease ${label}`} onClick={() => set((value ?? 0) - 1)} disabled={!value}>
          −
        </button>
        <input
          id={id}
          type="number"
          inputMode="numeric"
          min={0}
          max={MAX_QUANTITY}
          step={1}
          placeholder="0"
          value={value ?? ''}
          onChange={(event) => (event.target.value === '' ? onChange(undefined) : set(Number(event.target.value)))}
        />
        <button type="button" aria-label={`Increase ${label}`} onClick={() => set((value ?? 0) + 1)}>
          +
        </button>
      </div>
      <div className="qty-presets" role="group" aria-label={`Quick values for ${label}`}>
        {QUANTITY_PRESETS.map((preset) => (
          <button type="button" key={preset} className={preset === value ? 'is-selected' : ''} onClick={() => set(preset)}>
            {preset}
          </button>
        ))}
      </div>
    </div>
  );
}
