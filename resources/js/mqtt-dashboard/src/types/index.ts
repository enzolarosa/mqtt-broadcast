export type ConnectionState =
  | 'running'
  | 'paused'
  | 'starting'
  | 'late'
  | 'stopped'
  | 'not_started'
  | 'publish_only';

export interface Supervisor {
  name: string;
  host: string;
  pid: number;
  state: ConnectionState;
  memory_mb: number | null;
  started_at: string | null;
  last_heartbeat_at: string | null;
}

export interface Connection {
  name: string;
  host: string | null;
  port: number | null;
  tls: boolean;
  state: ConnectionState;
  /** Set while the connection is paused on every server */
  paused_at: string | null;
  supervisors: Supervisor[];
  last_message_at: string | null;
  messages_last_minute: number;
  /** The last 60 complete minutes */
  messages_per_minute: number[];
  failed: number;
  retrying: number;
}

export interface ConnectionsResponse {
  data: Connection[];
  meta: { logging_enabled: boolean; start: string; now: string };
}

export interface DashboardStats {
  queue: { pending: number; name: string };
  memory: { current_mb: number; threshold_mb: number };
}

export interface TopicCount {
  connection: string;
  topic: string;
  count: number;
}

export interface FollowedTopic {
  connection: string;
  topic: string;
  message_preview: string | null;
  last_message_at: string | null;
}

export interface MessageLog {
  id: number;
  broker: string;
  topic: string;
  direction: 'received' | 'published';
  message: string | null;
  message_preview: string | null;
  created_at: string;
}

export interface MessagePage {
  data: MessageLog[];
  meta: { next_cursor?: string | null };
}

export interface FailedJob {
  id: string;
  broker: string;
  topic: string;
  message_preview: string | null;
  exception_preview: string;
  qos: number;
  retain: boolean;
  failed_at: string;
  retried_at: string | null;
  retry_count: number;
}

export interface FailedJobDetails extends FailedJob {
  exception: string;
  message: unknown;
}
