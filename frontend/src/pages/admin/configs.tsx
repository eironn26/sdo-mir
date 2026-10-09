import type { Activity, KRCategory, Position, ReportingPeriod, School, User } from '../../api/types';
import { ROLE_LABELS, formatShortDate } from '../../lib/format';
import type { ResourceConfig } from './types';

const yesNo = (value: boolean) => (value ? 'Active' : 'Inactive');
const nullable = (value: unknown) => (String(value ?? '').trim() === '' ? null : String(value).trim());

export const positionsConfig: ResourceConfig<Position> = {
  singular: 'Position',
  path: '/admin/positions',
  fields: [
    { name: 'name', label: 'Position name', type: 'text', required: true },
    { name: 'is_reportable', label: 'Can be selected on the report header (EPS / PSDS)', type: 'checkbox' },
    { name: 'is_active', label: 'Active', type: 'checkbox' },
  ],
  columns: [
    { header: 'Position', render: (row) => row.name },
    { header: 'Report header', render: (row) => (row.is_reportable ? 'Selectable' : '—') },
    { header: 'Status', render: (row) => yesNo(row.is_active) },
  ],
  blank: { name: '', is_reportable: false, is_active: true },
  toForm: (row) => ({ name: row.name, is_reportable: row.is_reportable, is_active: row.is_active }),
};

export const schoolsConfig: ResourceConfig<School> = {
  singular: 'School / venue',
  path: '/admin/schools',
  fields: [
    { name: 'name', label: 'Official name', type: 'text', required: true },
    { name: 'school_code', label: 'School ID', type: 'text' },
    {
      name: 'category',
      label: 'Type',
      type: 'select',
      options: [
        { value: 'school', label: 'School' },
        { value: 'office', label: 'Office' },
        { value: 'venue', label: 'Other venue' },
      ],
    },
    { name: 'is_active', label: 'Active', type: 'checkbox' },
  ],
  columns: [
    { header: 'Name', render: (row) => row.name },
    { header: 'School ID', render: (row) => row.school_code ?? '—' },
    { header: 'Type', render: (row) => row.category },
    { header: 'Status', render: (row) => yesNo(row.is_active) },
  ],
  blank: { name: '', school_code: '', category: 'school', is_active: true },
  toForm: (row) => ({ name: row.name, school_code: row.school_code ?? '', category: row.category, is_active: row.is_active }),
  toPayload: (values) => ({ ...values, school_code: nullable(values.school_code) }),
};

export const krCategoriesConfig: ResourceConfig<KRCategory> = {
  singular: 'KR table',
  path: '/admin/kr-categories',
  orderPath: '/admin/kr-categories-order',
  fields: [
    { name: 'code', label: 'Code (for example KR-5)', type: 'text', required: true },
    { name: 'title', label: 'Title', type: 'text', required: true },
    { name: 'is_active', label: 'Show on reports', type: 'checkbox' },
  ],
  columns: [
    { header: 'Code', render: (row) => row.code },
    { header: 'Title', render: (row) => row.title },
    { header: 'Status', render: (row) => yesNo(row.is_active) },
  ],
  blank: { code: '', title: '', is_active: true },
  toForm: (row) => ({ code: row.code, title: row.title, is_active: row.is_active }),
};

export const periodsConfig: ResourceConfig<ReportingPeriod> = {
  singular: 'Reporting period',
  path: '/admin/reporting-periods',
  fields: [
    { name: 'label', label: 'Label (for example October 2026)', type: 'text', required: true },
    { name: 'start_date', label: 'From', type: 'date', required: true },
    { name: 'end_date', label: 'To', type: 'date', required: true },
    { name: 'is_active', label: 'Available for selection', type: 'checkbox' },
  ],
  columns: [
    { header: 'Label', render: (row) => row.label },
    { header: 'Period', render: (row) => `${formatShortDate(row.start_date)} – ${formatShortDate(row.end_date)}` },
    { header: 'Status', render: (row) => yesNo(row.is_active) },
  ],
  blank: { label: '', start_date: '', end_date: '', is_active: true },
  toForm: (row) => ({ label: row.label, start_date: row.start_date, end_date: row.end_date, is_active: row.is_active }),
};

export const usersConfig = (positions: Position[]): ResourceConfig<User> => ({
  singular: 'User',
  path: '/users',
  fields: [
    { name: 'full_name', label: 'Full name', type: 'text', required: true },
    { name: 'email', label: 'Email address', type: 'text', required: true },
    { name: 'role', label: 'Role', type: 'select', options: Object.entries(ROLE_LABELS).map(([value, label]) => ({ value, label })) },
    { name: 'position_id', label: 'Position', type: 'select', options: [{ value: '', label: '— None —' }, ...positions.filter((item) => item.is_active).map((item) => ({ value: item.id, label: item.name }))] },
    { name: 'password', label: 'Initial password', type: 'password', createOnly: true, hint: 'Leave blank to generate a temporary password.' },
    { name: 'is_active', label: 'Active', type: 'checkbox' },
  ],
  columns: [
    { header: 'Name', render: (row) => row.full_name },
    { header: 'Email', render: (row) => row.email },
    { header: 'Role', render: (row) => ROLE_LABELS[row.role] },
    { header: 'Position', render: (row) => row.position_name ?? '—' },
    { header: 'Status', render: (row) => yesNo(row.is_active) },
  ],
  blank: { full_name: '', email: '', role: 'employee', position_id: '', password: '', is_active: true },
  toForm: (row) => ({ full_name: row.full_name, email: row.email, role: row.role, position_id: row.position_id ?? '', is_active: row.is_active }),
  toPayload: (values) => {
    const payload: Record<string, unknown> = { ...values, position_id: nullable(values.position_id) };
    if (!payload.password) delete payload.password;
    return payload;
  },
});

export const activitiesConfig = (categories: KRCategory[]): ResourceConfig<Activity> => ({
  singular: 'Activity',
  path: '/admin/activities',
  orderPath: '/admin/activities-order',
  fields: [
    { name: 'kr_category_id', label: 'KR table', type: 'select', options: categories.map((item) => ({ value: item.id, label: `${item.code} — ${item.title}` })) },
    { name: 'description', label: 'Action taken / activity conducted', type: 'textarea', required: true },
    { name: 'output_template', label: 'Standard output wording', type: 'textarea', hint: 'Use ____ where a quantity belongs, in the same order as the quantity fields below.' },
    { name: 'mov_guidance', label: 'Expected means of verification', type: 'textarea' },
    { name: 'quantity_fields', label: 'Quantity fields', type: 'labels', hint: 'Each field becomes a quantity input, for example “Participants” or “Schools observed”.' },
    { name: 'is_active', label: 'Available for selection', type: 'checkbox' },
  ],
  columns: [
    { header: 'Activity', render: (row) => row.description },
    { header: 'Quantities', render: (row) => row.quantity_fields.map((field) => field.label).join(', ') || '—' },
    { header: 'Status', render: (row) => yesNo(row.is_active) },
  ],
  blank: { kr_category_id: categories[0]?.id ?? '', description: '', output_template: '', mov_guidance: '', quantity_fields: [], is_active: true },
  toForm: (row) => ({
    kr_category_id: row.kr_category_id,
    description: row.description,
    output_template: row.output_template,
    mov_guidance: row.mov_guidance,
    quantity_fields: row.quantity_fields.map((field) => ({ id: field.id, label: field.label })),
    is_active: row.is_active,
  }),
});
