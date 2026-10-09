import type { ReactNode } from 'react';

export type FieldType = 'text' | 'textarea' | 'select' | 'checkbox' | 'date' | 'labels' | 'password';
export type FormValues = Record<string, unknown>;

export interface FieldDef {
  name: string;
  label: string;
  type: FieldType;
  options?: { value: string; label: string }[];
  hint?: string;
  required?: boolean;
  createOnly?: boolean;
}

export interface ColumnDef<T> {
  header: string;
  render: (row: T) => ReactNode;
}

export interface ResourceConfig<T extends { id: string }> {
  singular: string;
  path: string;
  orderPath?: string;
  fields: FieldDef[];
  columns: ColumnDef<T>[];
  blank: FormValues;
  toForm: (row: T) => FormValues;
  toPayload?: (values: FormValues, editing: boolean) => FormValues;
}
