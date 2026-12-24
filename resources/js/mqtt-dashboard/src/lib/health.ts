import type { Connection, ConnectionState } from '@/types';
import { ago, at } from './time';

export const STATE_LABEL: Record<ConnectionState, string> = {
  running: 'Running',
  paused: 'Paused',
  starting: 'Connecting to the broker',
  late: 'Heartbeat is late',
  stopped: 'No heartbeat',
  not_started: 'Not started',
  publish_only: 'Only used to publish',
};

const TROUBLE: ConnectionState[] = ['stopped', 'not_started', 'late'];

export const inTrouble = (connection: Connection) => TROUBLE.includes(connection.state);

export function lastHeartbeat(connection: Connection): string | null {
  return connection.supervisors
    .map((supervisor) => supervisor.last_heartbeat_at)
    .reduce((last, next) => (next && (!last || next > last) ? next : last), null);
}

const RANK: ConnectionState[] = ['stopped', 'not_started', 'late', 'starting', 'paused', 'running', 'publish_only'];

/** Trouble first, then connections with failed messages, then by name. */
export function sortConnections(connections: Connection[]): Connection[] {
  return [...connections].sort((a, b) =>
    Number(inTrouble(b)) - Number(inTrouble(a)) ||
    Number(b.failed > 0) - Number(a.failed > 0) ||
    RANK.indexOf(a.state) - RANK.indexOf(b.state) ||
    a.name.localeCompare(b.name)
  );
}

export const plural = (count: number, one: string, many: string = `${one}s`) =>
  `${count.toLocaleString()} ${count === 1 ? one : many}`;

const list = new Intl.ListFormat('en', { type: 'conjunction' });

export interface Headline {
  title: string;
  detail: string;
  trouble: boolean;
}

export function headline(connections: Connection[], now: number): Headline {
  const listening = connections.filter((connection) => connection.state !== 'publish_only');
  const troubled = listening.filter(inTrouble);
  const failed = connections.filter((connection) => connection.failed > 0);
  const failures = failed.length
    ? `${plural(failed.reduce((sum, { failed }) => sum + failed, 0), 'message')} could not be published on ${list.format(failed.map(({ name }) => name))}.`
    : '';

  if (listening.length > 0 && listening.every(({ state }) => state === 'not_started' || state === 'stopped')) {
    const last = listening.map(lastHeartbeat).filter((time) => time !== null).sort().pop();
    return {
      title: 'The supervisor is not running',
      detail: `${last ? `Its last heartbeat was at ${at(last)}. ` : ''}No messages are being received. ${failures}`,
      trouble: true,
    };
  }

  if (troubled.length === 1) {
    const [connection] = troubled;
    const heartbeat = lastHeartbeat(connection);
    const others = listening.length - 1;
    return {
      title: !heartbeat
        ? `${connection.name} has no supervisor`
        : connection.state === 'late'
          ? `The heartbeat of ${connection.name} is late, the last one was at ${at(heartbeat)}`
          : `${connection.name} has had no heartbeat since ${at(heartbeat)}`,
      detail: [others === 0 ? '' : others === 1 ? 'The other connection has a heartbeat.' : `The other ${others} connections have a heartbeat.`, failures].join(' ').trim(),
      trouble: true,
    };
  }

  if (troubled.length > 1) {
    return {
      title: `${troubled.length} of ${listening.length} connections have no recent heartbeat`,
      detail: `${list.format(troubled.slice(0, 5).map(({ name }) => name))}${troubled.length > 5 ? ' and others' : ''}. ${failures}`,
      trouble: true,
    };
  }

  const waiting = listening.filter(({ state }) => state === 'starting' || state === 'paused');
  if (waiting.length > 0) {
    return {
      title: waiting.length === 1
        ? `${waiting[0].name} is ${waiting[0].state === 'paused' ? 'paused' : 'connecting to its broker'}`
        : `${waiting.length} of ${listening.length} connections are not receiving yet`,
      detail: failures,
      trouble: false,
    };
  }

  if (failures) {
    return { title: failures.slice(0, -1), detail: 'Every supervisor has a heartbeat.', trouble: true };
  }

  const last = listening.map((connection) => connection.last_message_at).filter((time) => time !== null).sort().pop();
  return {
    title: listening.length === 1 ? `${listening[0].name} is running` : `All ${listening.length} connections are running`,
    detail: last ? `Last message received ${ago(last, now)}.` : '',
    trouble: false,
  };
}
