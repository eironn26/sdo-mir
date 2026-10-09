import type { ReactNode } from 'react';
import { useAuth } from '../../context/AuthContext';
import { useToast } from '../../context/ToastContext';
import { ROLE_LABELS } from '../../lib/format';
import { Link, useLocation } from '../../router';
import { Button } from '../ui/Button';

export function AppShell({ children }: { children: ReactNode }) {
  const { user, logout } = useAuth();
  const toast = useToast();
  const { path } = useLocation();
  if (!user) return null;
  const links = [
    { to: '/', label: 'Dashboard', active: path === '/' || path.startsWith('/reports') },
    ...(user.role === 'admin' ? [{ to: '/admin', label: 'Administration', active: path.startsWith('/admin') }] : []),
    { to: '/profile', label: 'My profile', active: path === '/profile' },
  ];
  return (
    <div className="shell">
      <a className="skip-link" href="#main">
        Skip to content
      </a>
      <header className="topbar">
        <div className="topbar-inner">
          <Link to="/" className="brand">
            <span className="brand-mark" aria-hidden="true">
              SDO
            </span>
            <span className="brand-text">
              <strong>Monthly Individual Accomplishment Report</strong>
              <small>Schools Division Office of Muntinlupa</small>
            </span>
          </Link>
          <nav aria-label="Main">
            {links.map((link) => (
              <Link key={link.to} to={link.to} className={link.active ? 'is-active' : ''} aria-current={link.active ? 'page' : undefined}>
                {link.label}
              </Link>
            ))}
          </nav>
          <div className="user-box">
            <div className="user-meta">
              <strong>{user.full_name}</strong>
              <small>{ROLE_LABELS[user.role]}</small>
            </div>
            <Button size="sm" icon="logout" onClick={() => void logout().catch(() => toast.error('Unable to sign out.'))}>
              Sign out
            </Button>
          </div>
        </div>
      </header>
      <main id="main" className="main">
        {children}
      </main>
    </div>
  );
}
