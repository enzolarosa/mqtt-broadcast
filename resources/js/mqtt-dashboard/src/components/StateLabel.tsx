import { CircleAlert, CircleCheck, CircleDashed, CircleOff, CirclePause, Send, type LucideIcon } from 'lucide-react';
import { STATE_LABEL, inTrouble } from '@/lib/health';
import { at } from '@/lib/time';
import type { Connection, ConnectionState } from '@/types';

const ICON: Record<ConnectionState, LucideIcon> = {
  running: CircleCheck,
  paused: CirclePause,
  starting: CircleDashed,
  late: CircleAlert,
  stopped: CircleOff,
  not_started: CircleOff,
  publish_only: Send,
};

/** `seenAt` is set when the state is no longer known to be current. */
export function StateLabel({ connection, seenAt }: { connection: Connection; seenAt: number | null }) {
  const Icon = ICON[connection.state];

  return (
    <span className={`inline-flex items-center gap-1.5 font-semibold ${inTrouble(connection) ? 'text-trouble' : ''}`}>
      {seenAt === null && <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />}
      {STATE_LABEL[connection.state]}{seenAt !== null && ` at ${at(seenAt)}`}
      {seenAt === null && connection.state === 'paused' && connection.paused_at && ` since ${at(connection.paused_at)}`}
    </span>
  );
}
