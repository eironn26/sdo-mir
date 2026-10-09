import { useMemo, useState } from 'react';
import { ApiError, api } from '../api/client';
import type { Activity, KRCategory, Position, ReportingPeriod, School, User } from '../api/types';
import { Button } from '../components/ui/Button';
import { Modal } from '../components/ui/Dialog';
import { useCatalog } from '../context/CatalogContext';
import { useToast } from '../context/ToastContext';
import { ResourceManager } from './admin/ResourceManager';
import { AuditPanel } from './admin/AuditPanel';
import { SettingsPanel } from './admin/SettingsPanel';
import { activitiesConfig, krCategoriesConfig, periodsConfig, positionsConfig, schoolsConfig, usersConfig } from './admin/configs';

const TABS = ['Users', 'Schools & venues', 'Activities', 'KR tables', 'Positions', 'Reporting periods', 'Settings', 'Audit trail'] as const;
type Tab = (typeof TABS)[number];

export function AdminPage() {
  const { catalog, reload } = useCatalog();
  const toast = useToast();
  const [tab, setTab] = useState<Tab>('Users');
  const [krId, setKrId] = useState(catalog.kr_categories[0]?.id ?? '');
  const [temporary, setTemporary] = useState<string | null>(null);
  const users = useMemo(() => usersConfig(catalog.positions), [catalog.positions]);
  const activities = useMemo(() => activitiesConfig(catalog.kr_categories), [catalog.kr_categories]);

  const resetPassword = async (user: User) => {
    try {
      const { data } = await api.post<{ temporary_password: string }>(`/users/${user.id}/reset-password`);
      setTemporary(data.temporary_password);
    } catch (failure) {
      toast.error(failure instanceof ApiError ? failure.message : 'Unable to reset the password.');
    }
  };

  return (
    <div className="page">
      <div className="page-head">
        <div>
          <h1>Administration</h1>
          <p className="muted">Manage users, reference data and system settings.</p>
        </div>
      </div>
      <div className="tabs" role="tablist" aria-label="Administration sections">
        {TABS.map((name) => (
          <button key={name} role="tab" type="button" aria-selected={tab === name} className={tab === name ? 'is-active' : ''} onClick={() => setTab(name)}>
            {name}
          </button>
        ))}
      </div>

      {tab === 'Users' && (
        <ResourceManager
          config={users}
          onSaved={(response, editing) => {
            const created = response as { temporary_password?: string | null };
            if (!editing && created.temporary_password) setTemporary(created.temporary_password);
          }}
          rowActions={(user) => (
            <Button size="sm" variant="ghost" onClick={() => void resetPassword(user)}>
              Reset password
            </Button>
          )}
        />
      )}
      {tab === 'Schools & venues' && <ResourceManager<School> config={schoolsConfig} onChanged={reload} />}
      {tab === 'Activities' && (
        <ResourceManager<Activity>
          config={activities}
          onChanged={reload}
          defaults={{ kr_category_id: krId }}
          filter={(rows) => rows.filter((row) => row.kr_category_id === krId)}
          toolbar={
            <select className="input" aria-label="KR table" value={krId} onChange={(event) => setKrId(event.target.value)}>
              {catalog.kr_categories.map((category: KRCategory) => (
                <option key={category.id} value={category.id}>
                  {category.code} — {category.title}
                </option>
              ))}
            </select>
          }
        />
      )}
      {tab === 'KR tables' && <ResourceManager<KRCategory> config={krCategoriesConfig} onChanged={reload} />}
      {tab === 'Positions' && <ResourceManager<Position> config={positionsConfig} onChanged={reload} />}
      {tab === 'Reporting periods' && <ResourceManager<ReportingPeriod> config={periodsConfig} onChanged={reload} />}
      {tab === 'Settings' && <SettingsPanel onChanged={reload} />}
      {tab === 'Audit trail' && <AuditPanel />}

      <Modal open={temporary !== null} title="Temporary password" onClose={() => setTemporary(null)} footer={<Button variant="primary" onClick={() => setTemporary(null)}>Done</Button>}>
        <p>Share this password securely with the user. It is shown only once and must be changed at first sign-in.</p>
        <p className="temporary-password">{temporary}</p>
      </Modal>
    </div>
  );
}
