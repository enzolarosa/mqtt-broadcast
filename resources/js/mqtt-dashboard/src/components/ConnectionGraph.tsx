import { useState, type PointerEvent } from 'react';
import { ChevronRight } from 'lucide-react';
import { StateLabel } from './StateLabel';
import { STATE_LABEL, inTrouble, lastHeartbeat, plural } from '@/lib/health';
import { ago, at, since } from '@/lib/time';
import { link } from '@/hooks/useRoute';
import type { Connection, Supervisor } from '@/types';

const MINUTE = 60_000;
const LINES = 4;

interface Axis {
  start: number;
  end: number;
}

const position = ({ start, end }: Axis, time: number) =>
  Math.min(100, Math.max(0, ((time - start) / (end - start)) * 100));

/** Full marks of the clock, every so many minutes. */
function marks({ start, end }: Axis, minutes: number): number[] {
  const step = minutes * MINUTE;
  const first = Math.ceil(start / step) * step;
  return Array.from({ length: Math.floor((end - first) / step) + 1 }, (_, i) => first + i * step);
}

interface ConnectionGraphProps {
  connections: Connection[];
  start: string;
  now: number;
  /** When the server was last reached, if it no longer answers. */
  seenAt: number | null;
}

export function ConnectionGraph({ connections, start, now, seenAt }: ConnectionGraphProps) {
  const [minute, setMinute] = useState<number | null>(null);
  const axis = { start: Date.parse(start), end: Date.parse(start) + 61 * MINUTE };
  const compact = connections.length > 6;
  // A colour belongs to a name, so a line keeps it when the order changes
  const names = connections.map(({ name }) => name).sort();

  const onPointerMove = (event: PointerEvent<HTMLDivElement>) => {
    const plot = (event.target as Element).closest('[data-plot]');
    if (!plot) return setMinute(null);
    const { left, width } = plot.getBoundingClientRect();
    setMinute(Math.min(59, Math.max(0, Math.floor(((event.clientX - left) / width) * 61))));
  };

  return (
    <section aria-label="Connections" onPointerMove={onPointerMove} onPointerLeave={() => setMinute(null)}>
      <p className="mb-1 flex flex-wrap gap-x-5 text-sm text-muted">
        {window.mqttBroadcast.loggingEnabled
          ? <span className="inline-flex items-center gap-2"><span className="w-5 border-t-[3px] border-current" />Messages per minute, each line on its own scale</span>
          : <span>Messages are not counted while message logging is off</span>}
        <span className="inline-flex items-center gap-2"><span className="w-5 border-t border-current" />Supervisor has a heartbeat</span>
      </p>
      <div className="lane sticky top-0 z-10 bg-ground" aria-hidden="true">
        <div className="relative h-8 text-sm text-muted md:col-start-2">
          {marks(axis, 5).filter((time) => position(axis, time) > 3 && position(axis, time) < 97).map((time) => (
            <span
              key={time}
              className={`absolute top-1.5 -translate-x-1/2 ${time % (15 * MINUTE) === 0 ? '' : 'hidden xl:inline'}`}
              style={{ left: `${position(axis, time)}%` }}
            >
              {at(time)}
            </span>
          ))}
        </div>
      </div>
      <ul>
        {connections.map((connection) => (
          <Lane
            key={connection.name}
            connection={connection}
            color={inTrouble(connection) ? 'var(--trouble)' : `var(--line-${names.indexOf(connection.name) % LINES})`}
            axis={axis}
            now={now}
            seenAt={seenAt}
            minute={minute}
            compact={compact}
          />
        ))}
      </ul>
    </section>
  );
}

interface LaneProps {
  connection: Connection;
  color: string;
  axis: Axis;
  now: number;
  seenAt: number | null;
  minute: number | null;
  compact: boolean;
}

function Lane({ connection, color, axis, now, seenAt, minute, compact }: LaneProps) {
  const counts = connection.messages_per_minute;
  const peak = Math.max(...(counts ?? []), 0);

  return (
    <li className="lane border-t pb-4 pt-3 md:py-0">
      <div className={`min-w-0 ${compact ? 'md:py-2' : 'md:py-5'}`}>
        <h2 className="text-lg font-bold leading-tight" style={{ color, overflowWrap: 'anywhere' }}>{connection.name}</h2>
        {connection.host && (
          <p className="text-sm text-muted" style={{ overflowWrap: 'anywhere' }}>
            {connection.host}:{connection.port}{connection.tls && ', TLS'}
          </p>
        )}
      </div>

      <Plot connection={connection} color={color} axis={axis} minute={minute} compact={compact} />

      <div className={`flex flex-wrap items-center gap-x-5 self-center text-[0.9375rem] md:col-start-2 lg:col-start-3 lg:block ${compact ? 'md:py-2' : 'md:py-3'}`}>
        <p><StateLabel connection={connection} seenAt={seenAt} /></p>
        {counts && connection.state !== 'publish_only' && (
          <p>
            {connection.last_message_at
              ? <>Last message <time dateTime={connection.last_message_at} title={at(connection.last_message_at)}>{seenAt === null ? ago(connection.last_message_at, now) : `at ${at(connection.last_message_at)}`}</time></>
              : 'No messages yet'}
          </p>
        )}
        {seenAt === null && !!connection.messages_last_minute
          ? <p>{plural(connection.messages_last_minute, 'message')} in the last minute{peak > 0 && `, peak ${peak.toLocaleString()}`}</p>
          : peak > 0 && <p>Peak {peak.toLocaleString()} per minute</p>}
        {connection.failed > 0 && (
          <a className="text-link tap font-semibold text-trouble" href={link('failed', connection.name)}>
            Review {plural(connection.failed, 'failed message')}
          </a>
        )}
        <Servers supervisors={connection.supervisors} now={now} seenAt={seenAt} />
      </div>
    </li>
  );
}

/** The machines that listen to a connection, each with its processes. */
function Servers({ supervisors, now, seenAt }: { supervisors: Supervisor[]; now: number; seenAt: number | null }) {
  const hosts = [...new Set(supervisors.map(({ host }) => host))].sort();
  if (hosts.length === 0) return null;

  const silent = supervisors.filter(({ state }) => state === 'stopped').length;

  return (
    <details className="group w-full" open={silent > 0 && supervisors.length > 1}>
      <summary className="tap cursor-pointer list-none gap-1 text-muted [&::-webkit-details-marker]:hidden">
        <ChevronRight className="h-4 w-4 shrink-0 transition-transform group-open:rotate-90" aria-hidden="true" />
        <span>
          {plural(hosts.length, 'server')}, {plural(supervisors.length, 'process', 'processes')}
          {silent > 0 && supervisors.length > 1 && <>, <b className="font-semibold text-trouble">{silent} without a heartbeat</b></>}
        </span>
      </summary>
      <ul className="pb-1 pl-5 text-sm">
        {hosts.map((host) => (
          <li key={host} className="pt-1">
            <b className="font-semibold" style={{ overflowWrap: 'anywhere' }}>{host}</b>
            <ul>
              {supervisors.filter((process) => process.host === host).map((process) => (
                <li key={process.name} className={process.state === 'stopped' || process.state === 'late' ? 'text-trouble' : 'text-muted'}>
                  {STATE_LABEL[process.state]}
                  {process.state === 'stopped' && process.last_heartbeat_at
                    ? ` since ${at(process.last_heartbeat_at)}`
                    : seenAt === null && process.started_at && `, up ${since(process.started_at, now)}`}
                  {process.memory_mb !== null && `, ${Math.round(process.memory_mb)} MB`}
                </li>
              ))}
            </ul>
          </li>
        ))}
      </ul>
    </details>
  );
}

function Rules({ axis, every, width, className }: { axis: Axis; every: number; width: number; className?: string }) {
  return (
    <path
      d={marks(axis, every).map((time) => `M${position(axis, time)} 0V100`).join('')}
      className={className} stroke="var(--rule)" strokeWidth={width} vectorEffect="non-scaling-stroke"
    />
  );
}

function Plot({ connection, color, axis, minute, compact }: Omit<LaneProps, 'now' | 'seenAt'>) {
  const counts = connection.messages_per_minute ?? [];
  const peak = Math.max(...counts, 1);
  const x = (index: number) => ((index + 0.5) / 61) * 100;
  const y = (count: number) => 86 - (count / peak) * 62;

  const first = counts.findIndex((count) => count > 0);
  const last = counts.findLastIndex((count) => count > 0);
  const flowing = first >= 0 ? counts.slice(first, last + 1).map((count, i) => `${x(first + i)},${y(count)}`) : [];

  // The time in which a supervisor was alive
  const heartbeat = lastHeartbeat(connection);
  const started = connection.supervisors.map(({ started_at }) => started_at).filter((time) => time !== null).sort()[0];
  const alive = heartbeat && started
    ? { from: position(axis, Date.parse(started)), to: position(axis, Date.parse(heartbeat)) }
    : null;

  const ended = connection.state === 'stopped' && heartbeat && Date.parse(heartbeat) >= axis.start;
  // Messages can end long before the heartbeat does
  const endsAt = last >= 0 && !(ended && alive && alive.to - x(last) > 3) ? { left: x(last), top: y(counts[last]) } : alive && { left: alive.to, top: 86 };
  const hovered = minute !== null && counts.length > 0 ? counts[minute] : null;

  return (
    <div
      data-plot
      className={`relative ${compact ? 'min-h-16' : 'min-h-28'}`}
      role="img"
      aria-label={
        connection.messages_per_minute
          ? `${connection.name}: ${plural(counts.reduce((sum, count) => sum + count, 0), 'message')} in the last hour, at most ${peak} per minute`
          : `${connection.name}: time with a heartbeat in the last hour`
      }
    >
      <svg className="absolute inset-0 h-full w-full" viewBox="0 0 100 100" preserveAspectRatio="none">
        <Rules axis={axis} every={1} className="hidden opacity-50 md:inline" width={1} />
        <Rules axis={axis} every={5} width={1} />
        <Rules axis={axis} every={15} width={2} />
        {alive && alive.to > 0 && (
          <line x1={alive.from} x2={alive.to} y1="86" y2="86" stroke={color} strokeWidth="1" vectorEffect="non-scaling-stroke" />
        )}
        <polyline
          points={flowing.join(' ')} fill="none" stroke={color} strokeWidth="2.5"
          strokeLinejoin="round" strokeLinecap="round" vectorEffect="non-scaling-stroke"
        />
      </svg>
      {endsAt && endsAt.left > 0 && (
        <span
          className="absolute h-3 w-3 -translate-x-1/2 -translate-y-1/2 rounded-full"
          style={{ left: `${endsAt.left}%`, top: `${endsAt.top}%`, background: color }}
        />
      )}
      {ended && endsAt && (
        <p
          className="absolute whitespace-nowrap bg-ground px-1 text-lg font-bold leading-tight text-trouble"
          style={endsAt.left < 60
            ? { left: `calc(${endsAt.left}% + 0.75rem)`, top: '35%' }
            : { right: `calc(${100 - endsAt.left}% + 0.75rem)`, top: '35%' }}
        >
          stopped {at(heartbeat)}
        </p>
      )}
      {hovered !== null && minute !== null && (
        <>
          <span className="absolute inset-y-0 w-px bg-ink" style={{ left: `${x(minute)}%` }} />
          <p
            className="pointer-events-none absolute top-0 whitespace-nowrap bg-ink px-1.5 text-sm font-semibold text-ground"
            style={minute < 45 ? { left: `${x(minute)}%` } : { right: `${100 - x(minute)}%` }}
          >
            {at(axis.start + minute * MINUTE)}, {plural(hovered, 'message')}
          </p>
        </>
      )}
    </div>
  );
}
