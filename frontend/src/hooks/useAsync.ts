import { useCallback, useEffect, useRef, useState } from 'react';
import { ApiError } from '../api/client';

export function useAsync<T>(loader: () => Promise<T>, deps: unknown[]) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const ticket = useRef(0);

  const run = useCallback(() => {
    const current = ++ticket.current;
    setLoading(true);
    loader()
      .then((result) => current === ticket.current && (setData(result), setError(null)))
      .catch((failure: unknown) => current === ticket.current && setError(failure instanceof ApiError ? failure.message : 'Something went wrong.'))
      .finally(() => current === ticket.current && setLoading(false));
  }, deps);

  useEffect(run, [run]);
  return { data, error, loading, reload: run };
}
