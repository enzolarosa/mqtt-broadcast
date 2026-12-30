import axios from 'axios';
import type {
  ConnectionsResponse,
  DashboardStats,
  FailedJob,
  FailedJobDetails,
  FollowedTopic,
  MessagePage,
  TopicCount,
} from '@/types';

// Get config from window (injected in blade template)
declare global {
  interface Window {
    mqttBroadcast: {
      apiUrl: string;
      loggingEnabled: boolean;
      refreshInterval: number;
    };
  }
}

const api = axios.create({
  baseURL: window.mqttBroadcast.apiUrl,
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
});

export interface Filters {
  broker?: string;
  topic?: string;
  limit?: number;
}

export interface MessageFilters extends Filters {
  direction?: string;
  from?: string;
  to?: string;
  cursor?: string;
  without_hidden?: 1;
}

export const dashboardApi = {
  getConnections: async (): Promise<ConnectionsResponse> =>
    (await api.get<ConnectionsResponse>('/connections')).data,

  pauseConnection: async (name: string): Promise<void> => {
    await api.post(`/connections/${encodeURIComponent(name)}/pause`);
  },

  continueConnection: async (name: string): Promise<void> => {
    await api.post(`/connections/${encodeURIComponent(name)}/continue`);
  },

  getStats: async (): Promise<DashboardStats> =>
    (await api.get<{ data: DashboardStats }>('/stats')).data.data,

  getTopics: async (): Promise<TopicCount[]> =>
    (await api.get<{ data: TopicCount[] }>('/topics', { params: { without_hidden: 1 } })).data.data,

  getFollowedTopics: async (): Promise<FollowedTopic[]> =>
    (await api.get<{ data: FollowedTopic[] }>('/followed-topics')).data.data,

  followTopic: async (connection: string, topic: string): Promise<void> => {
    await api.post('/followed-topics', { connection, topic });
  },

  unfollowTopic: async (connection: string, topic: string): Promise<void> => {
    await api.delete('/followed-topics', { params: { connection, topic } });
  },

  getHiddenTopics: async (): Promise<string[]> =>
    (await api.get<{ data: string[] }>('/hidden-topics')).data.data,

  hideTopics: async (filter: string): Promise<void> => {
    await api.post('/hidden-topics', { filter });
  },

  showTopics: async (filter: string): Promise<void> => {
    await api.delete('/hidden-topics', { params: { filter } });
  },

  getMessages: async (params: MessageFilters): Promise<MessagePage> =>
    (await api.get<MessagePage>('/messages', { params })).data,

  getFailedJobs: async (params: Filters): Promise<FailedJob[]> =>
    (await api.get<{ data: FailedJob[] }>('/failed-jobs', { params })).data.data,

  getFailedJob: async (id: string): Promise<FailedJobDetails> =>
    (await api.get<{ data: FailedJobDetails }>(`/failed-jobs/${id}`)).data.data,

  retryFailedJob: async (id: string): Promise<void> => {
    await api.post(`/failed-jobs/${id}/retry`);
  },

  retryAllFailedJobs: async (broker?: string): Promise<number> =>
    (await api.post<{ data: { retried: number } }>('/failed-jobs/retry-all', { broker })).data.data.retried,

  deleteFailedJob: async (id: string): Promise<void> => {
    await api.delete(`/failed-jobs/${id}`);
  },

  deleteAllFailedJobs: async (broker?: string): Promise<number> =>
    (await api.delete<{ data: { flushed: number } }>('/failed-jobs', { params: { broker } })).data.data.flushed,
};

/** What went wrong and what to do about it. */
export function describeError(error: unknown): string {
  const status = axios.isAxiosError(error) ? error.response?.status : undefined;

  if (status === 419) return 'Your session has expired. Reload the page and try again.';
  if (status === 403) return 'You no longer have access to this dashboard. Sign in again.';
  if (status === 404) return 'It no longer exists. It was probably delivered or deleted already.';
  if (status === 422) return 'Use + for one level, or # at the end for all levels below. They cannot be combined.';
  if (status) return `The server answered with error ${status}. Check the Laravel log.`;

  return 'The server cannot be reached.';
}
