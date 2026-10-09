import type { ReportStatus, Role } from '../api/types';

const zone = 'Asia/Manila';

const utcDate = (value: string) => {
  const [year, month, day] = value.slice(0, 10).split('-').map(Number);
  return new Date(Date.UTC(year, month - 1, day));
};

export const formatDate = (value: string | null | undefined) =>
  value ? new Intl.DateTimeFormat('en-PH', { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' }).format(utcDate(value)) : '';

export const formatShortDate = (value: string) =>
  new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' }).format(utcDate(value));

export const formatPeriod = (start: string, end: string) => `${formatShortDate(start)} – ${formatShortDate(end)}`;

export const formatDateTime = (value: string | Date) =>
  new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: zone }).format(typeof value === 'string' ? new Date(value) : value);

export const formatTime = (value: Date) => new Intl.DateTimeFormat('en-PH', { timeStyle: 'short', timeZone: zone }).format(value);

export const formatBytes = (bytes: number) => (bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / (1024 * 1024)).toFixed(1)} MB`);

export const STATUS_LABELS: Record<ReportStatus, string> = {
  draft: 'Draft',
  submitted: 'Submitted',
  noted: 'Noted',
  approved: 'Approved',
};

export const ROLE_LABELS: Record<Role, string> = {
  employee: 'Report Owner / Employee',
  reviewer: 'Reviewer',
  approver: 'Approver',
  admin: 'Administrator',
};

export const newId = () => crypto.randomUUID();
