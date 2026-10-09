import { useEffect } from 'react';
import { AppShell } from './components/layout/AppShell';
import { LoadingState } from './components/ui/States';
import { AuthProvider, useAuth } from './context/AuthContext';
import { CatalogProvider } from './context/CatalogContext';
import { ToastProvider } from './context/ToastContext';
import { AdminPage } from './pages/AdminPage';
import { DashboardPage } from './pages/DashboardPage';
import { LoginPage } from './pages/LoginPage';
import { ProfilePage } from './pages/ProfilePage';
import { ReportEditorPage } from './pages/ReportEditorPage';
import { navigate, useLocation } from './router';

function Routes() {
  const { user } = useAuth();
  const { path } = useLocation();

  useEffect(() => {
    if (user?.must_change_password && path !== '/profile') void navigate('/profile', true);
  }, [user, path]);

  const report = path.match(/^\/reports\/([0-9a-f-]{36})$/);
  if (report) return <ReportEditorPage reportId={report[1]} />;
  if (path === '/profile') return <ProfilePage />;
  if (path === '/admin' && user?.role === 'admin') return <AdminPage />;
  return <DashboardPage />;
}

function Gate() {
  const { user, ready } = useAuth();
  if (!ready) return <LoadingState />;
  if (!user) return <LoginPage />;
  return (
    <CatalogProvider>
      <AppShell>
        <Routes />
      </AppShell>
    </CatalogProvider>
  );
}

export function App() {
  return (
    <ToastProvider>
      <AuthProvider>
        <Gate />
      </AuthProvider>
    </ToastProvider>
  );
}
