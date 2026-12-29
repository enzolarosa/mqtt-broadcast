import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * Load data now and after every interval. A failed refresh keeps the last data.
 * `key` identifies the request: data of an earlier key is never shown for a new one.
 */
export function usePolling<T>(key: string, fetchFn: () => Promise<T>, enabled: boolean = true, interval: number = window.mqttBroadcast.refreshInterval) {
  const [result, setResult] = useState<{ key: string; data: T; at: number } | null>(null);
  const [error, setError] = useState<unknown>(null);
  const fetchRef = useRef(fetchFn);
  const keyRef = useRef(key);
  fetchRef.current = fetchFn;
  keyRef.current = key;

  const refetch = useCallback(async () => {
    try {
      const data = await fetchRef.current();
      if (keyRef.current !== key) return;
      setResult({ key, data, at: Date.now() });
      setError(null);
    } catch (err) {
      if (keyRef.current === key) setError(err);
    }
  }, [key]);

  useEffect(() => {
    if (!enabled) {
      if (result?.key !== key) refetch();
      return;
    }

    refetch();
    const timer = setInterval(() => {
      if (!document.hidden) refetch();
    }, interval);
    const onVisible = () => {
      if (!document.hidden) refetch();
    };
    document.addEventListener('visibilitychange', onVisible);

    return () => {
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onVisible);
    };
  }, [refetch, enabled, interval]);

  const current = result?.key === key ? result : null;

  return { data: current?.data ?? null, updatedAt: current?.at ?? null, error, refetch };
}
