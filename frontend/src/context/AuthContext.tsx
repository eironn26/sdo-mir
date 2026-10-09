import { type ReactNode, createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { UNAUTHORIZED_EVENT, api, setCsrfToken } from '../api/client';
import type { User } from '../api/types';

interface AuthValue {
  user: User | null;
  ready: boolean;
  login: (email: string, password: string) => Promise<void>;
  logout: () => Promise<void>;
  refresh: () => Promise<void>;
}

interface SessionPayload {
  user: User | null;
  csrf_token: string;
}

const AuthContext = createContext<AuthValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [ready, setReady] = useState(false);

  const refresh = useCallback(async () => {
    const { data } = await api.get<SessionPayload>('/auth/me');
    setCsrfToken(data.csrf_token);
    setUser(data.user);
  }, []);

  useEffect(() => {
    refresh().catch(() => setUser(null)).finally(() => setReady(true));
  }, [refresh]);

  useEffect(() => {
    const expire = () => setUser(null);
    window.addEventListener(UNAUTHORIZED_EVENT, expire);
    return () => window.removeEventListener(UNAUTHORIZED_EVENT, expire);
  }, []);

  const login = useCallback(async (email: string, password: string) => {
    const { data } = await api.post<SessionPayload>('/auth/login', { email, password });
    setCsrfToken(data.csrf_token);
    setUser(data.user);
  }, []);

  const logout = useCallback(async () => {
    const { data } = await api.post<SessionPayload>('/auth/logout');
    setCsrfToken(data.csrf_token);
    setUser(null);
  }, []);

  const value = useMemo(() => ({ user, ready, login, logout, refresh }), [user, ready, login, logout, refresh]);
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
  const value = useContext(AuthContext);
  if (!value) throw new Error('AuthProvider is missing');
  return value;
}

export function useCurrentUser(): User {
  const { user } = useAuth();
  if (!user) throw new Error('A signed-in user is required');
  return user;
}
