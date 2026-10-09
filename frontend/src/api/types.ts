export type Role = 'employee' | 'reviewer' | 'approver' | 'admin';
export type ReportStatus = 'draft' | 'submitted' | 'noted' | 'approved';
export type SignatureRole = 'prepared' | 'noted' | 'approved';

export interface User {
  id: string;
  email: string;
  full_name: string;
  role: Role;
  position_id: string | null;
  position_name: string | null;
  is_active: boolean;
  must_change_password: boolean;
  has_signature: boolean;
}

export interface Position {
  id: string;
  name: string;
  is_reportable: boolean;
  is_active: boolean;
}

export interface School {
  id: string;
  name: string;
  school_code: string | null;
  category: 'school' | 'office' | 'venue';
  is_active: boolean;
}

export interface QuantityField {
  id: string;
  label: string;
  sort_order: number;
}

export interface Activity {
  id: string;
  kr_category_id: string;
  description: string;
  output_template: string;
  mov_guidance: string;
  sort_order: number;
  is_active: boolean;
  quantity_fields: QuantityField[];
}

export interface KRCategory {
  id: string;
  code: string;
  title: string;
  sort_order: number;
  is_active: boolean;
  activities: Activity[];
}

export interface ReportingPeriod {
  id: string;
  label: string;
  start_date: string;
  end_date: string;
  is_active: boolean;
}

export interface CatalogSettings {
  division_name: string;
  max_upload_mb: number;
  require_mov_on_submit: boolean;
  allowed_extensions: string[];
}

export interface Catalog {
  positions: Position[];
  schools: School[];
  kr_categories: KRCategory[];
  reporting_periods: ReportingPeriod[];
  settings: CatalogSettings;
}

export interface MovFile {
  id: string;
  original_name: string;
  extension: string;
  mime_type: string;
  size_bytes: number;
  created_at: string;
  previewable: boolean;
}

export interface ServerRow {
  id: string;
  kr_category_id: string;
  activity_id: string | null;
  activity_text: string;
  activity_date: string | null;
  output_text: string;
  venues: { id: string; name: string }[];
  quantities: { field_id: string; label: string; value: number }[];
  mov_files: MovFile[];
}

export interface Report {
  id: string;
  owner_id: string;
  owner_name: string;
  position_id: string;
  position_name: string;
  division_office: string;
  period_start: string;
  period_end: string;
  status: ReportStatus;
  version: number;
  lock_version: number;
  created_at: string;
  updated_at: string;
}

export interface SignatureEntry {
  signed: boolean;
  name: string | null;
  position: string | null;
  signed_at: string | null;
  signature_id: string | null;
}

export interface HistoryEntry {
  id: string;
  report_version: number;
  from_status: ReportStatus | null;
  to_status: ReportStatus;
  remarks: string | null;
  created_at: string;
  actor_name: string;
}

export interface ReportDocument {
  report: Report;
  rows: ServerRow[];
  signatures: Record<SignatureRole, SignatureEntry>;
  history: HistoryEntry[];
}

export interface ReportSummary {
  id: string;
  owner_name: string;
  position_name: string;
  period_start: string;
  period_end: string;
  status: ReportStatus;
  updated_at: string;
}

export interface DashboardStats {
  draft: number;
  submitted: number;
  for_noting: number;
  for_approval: number;
  approved: number;
}

export interface PageMeta {
  total: number;
  page: number;
  page_size: number;
}

export interface AuditEntry {
  id: string;
  action: string;
  entity_type: string;
  entity_id: string | null;
  metadata: string | null;
  created_at: string;
  user_name: string | null;
}
