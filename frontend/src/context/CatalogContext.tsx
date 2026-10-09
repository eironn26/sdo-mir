import { type ReactNode, createContext, useContext, useMemo } from 'react';
import { api } from '../api/client';
import type { Activity, Catalog, KRCategory, School } from '../api/types';
import { useAsync } from '../hooks/useAsync';
import { ErrorState, LoadingState } from '../components/ui/States';

interface CatalogValue {
  catalog: Catalog;
  reload: () => void;
  schoolById: Map<string, School>;
  activityById: Map<string, Activity>;
  categoryById: Map<string, KRCategory>;
}

const CatalogContext = createContext<CatalogValue | null>(null);

export function CatalogProvider({ children }: { children: ReactNode }) {
  const { data, error, reload } = useAsync(() => api.get<Catalog>('/catalog').then((result) => result.data), []);
  const value = useMemo(() => {
    if (!data) return null;
    return {
      catalog: data,
      reload,
      schoolById: new Map(data.schools.map((school) => [school.id, school])),
      activityById: new Map(data.kr_categories.flatMap((category) => category.activities).map((activity) => [activity.id, activity])),
      categoryById: new Map(data.kr_categories.map((category) => [category.id, category])),
    };
  }, [data, reload]);

  if (error && !value) return <ErrorState message={error} onRetry={reload} />;
  if (!value) return <LoadingState label="Loading reference data…" />;
  return <CatalogContext.Provider value={value}>{children}</CatalogContext.Provider>;
}

export function useCatalog() {
  const value = useContext(CatalogContext);
  if (!value) throw new Error('CatalogProvider is missing');
  return value;
}
