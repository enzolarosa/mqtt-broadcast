import { useEffect, useState } from 'react';
import { dashboardApi, type Filters, type MessageFilters } from '@/lib/api';
import { usePolling } from './usePolling';

export const useConnections = () => usePolling('connections', dashboardApi.getConnections);

export const useStats = () => usePolling('stats', dashboardApi.getStats);

/** The supervisors save these counts once a minute. */
export const useBusiestTopics = (hidden: string[]) => usePolling(JSON.stringify(hidden), dashboardApi.getTopics, true, 60_000);

export const useMessages = (filters: MessageFilters, enabled: boolean = true) =>
  usePolling(JSON.stringify(filters), () => dashboardApi.getMessages(filters), enabled);

export const useFailedJobs = (filters: Filters) =>
  usePolling(JSON.stringify(filters), () => dashboardApi.getFailedJobs(filters));

/** The current time, updated every second. */
export function useNow(): number {
  const [now, setNow] = useState(Date.now);

  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);

  return now;
}
