import { type KeyboardEvent, useCallback, useId, useMemo, useRef, useState } from 'react';
import { useDismiss } from '../../hooks/useDismiss';
import { Icon } from './Icon';

export interface SelectOption {
  value: string;
  label: string;
  hint?: string;
}

const MAX_VISIBLE = 100;

const normalize = (value: string) => value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

interface PanelProps {
  options: SelectOption[];
  selected: Set<string>;
  onPick: (option: SelectOption) => void;
  searchLabel: string;
}

function ComboPanel({ options, selected, onPick, searchLabel }: PanelProps) {
  const [query, setQuery] = useState('');
  const [active, setActive] = useState(0);
  const listId = useId();
  const matches = useMemo(() => {
    const tokens = normalize(query).split(/\s+/).filter(Boolean);
    return options.filter((option) => {
      const haystack = normalize(`${option.label} ${option.hint ?? ''}`);
      return tokens.every((token) => haystack.includes(token));
    });
  }, [options, query]);
  const visible = matches.slice(0, MAX_VISIBLE);

  const handleKey = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key === 'ArrowDown') {
      event.preventDefault();
      setActive((index) => Math.min(index + 1, visible.length - 1));
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      setActive((index) => Math.max(index - 1, 0));
    } else if (event.key === 'Enter') {
      event.preventDefault();
      if (visible[active]) onPick(visible[active]);
    }
  };

  return (
    <div className="combo-panel">
      <div className="combo-search">
        <Icon name="search" />
        <input
          autoFocus
          type="search"
          value={query}
          placeholder={searchLabel}
          aria-label={searchLabel}
          aria-controls={listId}
          onChange={(event) => {
            setQuery(event.target.value);
            setActive(0);
          }}
          onKeyDown={handleKey}
        />
      </div>
      <ul id={listId} role="listbox" aria-multiselectable="true" className="combo-list">
        {visible.map((option, index) => (
          <li
            key={option.value}
            role="option"
            aria-selected={selected.has(option.value)}
            className={`combo-option ${index === active ? 'is-active' : ''} ${selected.has(option.value) ? 'is-selected' : ''}`}
            onMouseEnter={() => setActive(index)}
            onMouseDown={(event) => event.preventDefault()}
            onClick={() => onPick(option)}
          >
            <span className="combo-check">{selected.has(option.value) && <Icon name="check" size={14} />}</span>
            <span>
              {option.label}
              {option.hint && <small className="combo-hint">{option.hint}</small>}
            </span>
          </li>
        ))}
        {visible.length === 0 && <li className="combo-empty">No matching results</li>}
        {matches.length > MAX_VISIBLE && <li className="combo-empty">Keep typing to narrow {matches.length} results</li>}
      </ul>
    </div>
  );
}

interface SingleProps {
  options: SelectOption[];
  value: string | null;
  onChange: (value: string) => void;
  placeholder: string;
  searchLabel: string;
  ariaLabel: string;
  invalid?: boolean;
}

export function SearchSelect({ options, value, onChange, placeholder, searchLabel, ariaLabel, invalid }: SingleProps) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const close = useCallback(() => setOpen(false), []);
  useDismiss(ref, open, close);
  const current = options.find((option) => option.value === value);
  return (
    <div className="combo" ref={ref}>
      <button
        type="button"
        className={`select-trigger ${invalid ? 'is-invalid' : ''}`}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-label={`${ariaLabel}${current ? `: ${current.label}` : ''}`}
        onClick={() => setOpen((state) => !state)}
      >
        <span className={current ? '' : 'placeholder'}>{current ? current.label : placeholder}</span>
        <Icon name="down" size={14} />
      </button>
      {open && (
        <ComboPanel
          options={options}
          selected={new Set(value ? [value] : [])}
          searchLabel={searchLabel}
          onPick={(option) => {
            onChange(option.value);
            setOpen(false);
          }}
        />
      )}
    </div>
  );
}

interface MultiProps {
  options: SelectOption[];
  values: string[];
  onChange: (values: string[]) => void;
  addLabel: string;
  searchLabel: string;
  invalid?: boolean;
}

export function MultiSearchSelect({ options, values, onChange, addLabel, searchLabel, invalid }: MultiProps) {
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);
  const close = useCallback(() => setOpen(false), []);
  useDismiss(ref, open, close);
  const labels = new Map(options.map((option) => [option.value, option.label]));
  const toggle = (option: SelectOption) =>
    onChange(values.includes(option.value) ? values.filter((item) => item !== option.value) : [...values, option.value]);
  return (
    <div className="combo" ref={ref}>
      <div className={`chip-box ${invalid ? 'is-invalid' : ''}`}>
        {values.map((id) => (
          <span key={id} className="chip">
            {labels.get(id) ?? 'Unknown venue'}
            <button type="button" aria-label={`Remove ${labels.get(id) ?? 'venue'}`} onClick={() => onChange(values.filter((item) => item !== id))}>
              ×
            </button>
          </span>
        ))}
        <button type="button" className="chip-add" aria-haspopup="listbox" aria-expanded={open} onClick={() => setOpen((state) => !state)}>
          <Icon name="plus" size={14} />
          {values.length ? 'Add another' : addLabel}
        </button>
      </div>
      {open && <ComboPanel options={options} selected={new Set(values)} searchLabel={searchLabel} onPick={toggle} />}
    </div>
  );
}
