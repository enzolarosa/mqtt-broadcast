import { useDeferredValue, useEffect, useRef, useState, type ReactNode } from 'react';
import { ArrowDownLeft, ArrowUpRight, ChevronRight, Pause, Play } from 'lucide-react';
import { Loading, LoadError } from './Notice';
import { describeError, type MessageFilters } from '@/lib/api';
import { plural } from '@/lib/health';
import { atSecond } from '@/lib/time';
import { HiddenTopics, TopicActions, useTopics } from './Topics';
import { useBusiestTopics, useMessages } from '@/hooks/useDashboard';
import { link } from '@/hooks/useRoute';

function LoggingOff() {
  return (
    <div className="max-w-[65ch] border-t py-6">
      <p className="font-semibold">Message logging is off</p>
      <p className="mt-1">
        Messages are received, counted and dispatched to your application, but the contents of received and published messages are not stored, so they cannot be shown here.
        To store them, set <code className="font-mono text-sm">MQTT_LOG_ENABLE=true</code> and restart <code className="font-mono text-sm">php artisan mqtt-broadcast</code>.
      </p>
    </div>
  );
}

function MessageList({ filters, live = true, paged = false }: { filters: MessageFilters; live?: boolean; paged?: boolean }) {
  // Where each older page starts. Empty on the first page, the only one that updates
  const [cursors, setCursors] = useState<string[]>([]);
  const top = useRef<HTMLDivElement>(null);
  const { limit, without_hidden, ...conditions } = filters;

  const show = (next: string[]) => {
    setCursors(next);
    top.current?.focus();
  };

  return (
    <div ref={top} tabIndex={-1} className="outline-none">
      <MessagePage
        key={cursors.at(-1)}
        filters={{ ...filters, cursor: cursors.at(-1) }}
        filtered={Object.values(conditions).some(Boolean)}
        live={live && cursors.length === 0}
        footer={(next) => paged && (cursors.length > 0 || next) && (
          <nav aria-label="Pages" className="flex flex-wrap items-center gap-3 border-t pt-4">
            <button className="button" disabled={cursors.length === 0} onClick={() => show(cursors.slice(0, -1))}>Newer</button>
            <button className="button" disabled={!next} onClick={() => next && show([...cursors, next])}>Older</button>
            {cursors.length > 0 && <button className="button" onClick={() => show([])}>Back to the latest</button>}
            <span className="text-muted">Page {cursors.length + 1}{cursors.length > 0 && '. New messages appear on page 1.'}</span>
          </nav>
        )}
      />
    </div>
  );
}

function MessagePage({ filters, filtered, live, footer }: { filters: MessageFilters; filtered: boolean; live: boolean; footer: (next: string | null | undefined) => ReactNode }) {
  const [open, setOpen] = useState<number[]>([]);
  const { hidden } = useTopics();
  // New messages would push an open one off the list
  const { data: page, error, refetch } = useMessages(filters, live && open.length === 0);

  const messages = page?.data;

  // A refresh that was under way can remove an open message, which then never reports that it closed
  useEffect(() => {
    if (messages) setOpen((ids) => ids.filter((id) => messages.some((message) => message.id === id)));
  }, [messages]);

  if (!messages) {
    return error ? <LoadError what="Messages" reason={describeError(error)} onRetry={refetch} /> : <Loading />;
  }

  if (messages.length === 0) {
    return (
      <p className="border-t py-6">
        {filtered ? 'No stored message matches this filter.' : filters.without_hidden && hidden.length > 0 ? 'No messages to show. Hidden topics are left out.' : 'No messages stored yet. They appear here as they arrive.'}
      </p>
    );
  }

  return (
    <>
    {live && open.length > 0 && <p className="pb-2 text-sm text-muted">Updates wait while a message is open.</p>}
    <ul>
      {messages.map((message) => (
        <li key={message.id} className="border-t">
          <details
            className="group"
            onToggle={({ currentTarget }) => setOpen((ids) => currentTarget.open ? [...ids, message.id] : ids.filter((id) => id !== message.id))}
          >
            <summary className="flex min-h-11 cursor-pointer list-none gap-x-2 py-2.5 hover:bg-raised [&::-webkit-details-marker]:hidden">
              <ChevronRight className="mt-1 h-4 w-4 shrink-0 text-muted transition-transform group-open:rotate-90" aria-hidden="true" />
              <span className="grid min-w-0 flex-1 grid-cols-[auto_auto_1fr] gap-x-4 md:grid-cols-[8.5rem_7rem_9rem_minmax(0,1fr)_minmax(0,1fr)]">
              <time dateTime={message.created_at}>{atSecond(message.created_at)}</time>
              <Direction value={message.direction} />
              <span className="truncate text-muted">{message.broker}</span>
              <span className="col-span-3 font-semibold md:col-span-1" style={{ overflowWrap: 'anywhere' }}>{message.topic}</span>
              <span className="col-span-3 truncate font-mono text-sm text-muted md:col-span-1 md:pt-0.5">{message.message_preview}</span>
              </span>
            </summary>
            <pre className="payload">{message.message}</pre>
            <div className="flex pb-3 pt-2"><TopicActions connection={message.broker} topic={message.topic} /></div>
          </details>
        </li>
      ))}
    </ul>
    {footer(page?.meta.next_cursor)}
    </>
  );
}

function Direction({ value }: { value: 'received' | 'published' }) {
  const Icon = value === 'published' ? ArrowUpRight : ArrowDownLeft;

  return (
    <span className="flex items-center gap-1.5 self-start">
      <Icon className="h-4 w-4 shrink-0 text-muted" aria-hidden="true" />
      {value === 'published' ? 'Published' : 'Received'}
    </span>
  );
}

export function LatestMessages() {
  const { hidden } = useTopics();

  return (
    <section className="mt-12">
      <div className="mb-3 flex flex-wrap items-baseline justify-between gap-x-6">
        <h2 className="text-xl font-bold">Latest messages received</h2>
        {window.mqttBroadcast.loggingEnabled && <a className="text-link tap" href={link('messages')}>All messages</a>}
      </div>
      {window.mqttBroadcast.loggingEnabled ? <MessageList key={hidden.join()} filters={{ direction: 'received', limit: 8, without_hidden: 1 }} /> : <LoggingOff />}
    </section>
  );
}

export function BusiestTopics() {
  const { hidden } = useTopics();
  const { data: topics } = useBusiestTopics(hidden);
  if (!topics || topics.length === 0) return null;

  return (
    <section className="mt-12">
      <h2 className="mb-3 text-xl font-bold">Busiest topics in the last 24 hours</h2>
      <ol>
        {topics.slice(0, 10).map(({ connection, topic, count }) => (
          <li key={`${connection} ${topic}`} className="grid grid-cols-[1fr_auto] gap-x-4 border-t py-2.5 md:grid-cols-[9rem_minmax(0,1fr)_auto_auto] md:gap-x-6">
            <span className="order-1 truncate text-muted md:order-none">{connection}</span>
            <span className="font-semibold" style={{ overflowWrap: 'anywhere' }}>{topic}</span>
            <span className="text-right">{plural(count, 'message')}</span>
            <span className="order-1 flex justify-end md:order-none md:min-w-40"><TopicActions connection={connection} topic={topic} /></span>
          </li>
        ))}
      </ol>
    </section>
  );
}

export function Messages({ connection, connections }: { connection: string; connections: string[] }) {
  const [topic, setTopic] = useState('');
  const [direction, setDirection] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [live, setLive] = useState(true);
  const [included, setIncluded] = useState(false);
  const { hidden } = useTopics();
  const search = useDeferredValue(topic);
  const filters = {
    broker: connection || undefined,
    topic: search || undefined,
    direction: direction || undefined,
    from: from ? new Date(from).toISOString() : undefined,
    // The field has no seconds: include the whole minute
    to: to ? new Date(Date.parse(to) + 59_000).toISOString() : undefined,
    without_hidden: included ? undefined : 1 as const,
  };

  return (
    <>
      <h1 className="text-[1.75rem] font-bold leading-tight">Messages</h1>
      {!window.mqttBroadcast.loggingEnabled ? <div className="mt-6"><LoggingOff /></div> : (
        <>
          <div className="my-6 flex flex-wrap items-end gap-3">
            <ConnectionFilter view="messages" value={connection} names={connections} />
            <label className="flex flex-col text-sm text-muted">
              Direction
              <select className="field text-base" value={direction} onChange={(event) => setDirection(event.target.value)}>
                <option value="">Both</option>
                <option value="received">Received</option>
                <option value="published">Published</option>
              </select>
            </label>
            <label className="flex min-w-0 flex-1 basis-56 flex-col text-sm text-muted md:max-w-sm">
              Topic contains
              <input className="field text-base" type="search" value={topic} onChange={(event) => setTopic(event.target.value)} placeholder="sensors/temperature" />
            </label>
            <label className="flex flex-col text-sm text-muted">
              From
              <input className="field text-base" type="datetime-local" value={from} max={to || undefined} onChange={(event) => setFrom(event.target.value)} />
            </label>
            <label className="flex flex-col text-sm text-muted">
              To
              <input className="field text-base" type="datetime-local" value={to} min={from || undefined} onChange={(event) => setTo(event.target.value)} />
            </label>
            <button className="button" onClick={() => setLive(!live)}>
              {live ? <Pause className="h-4 w-4" aria-hidden="true" /> : <Play className="h-4 w-4" aria-hidden="true" />}
              {live ? 'Pause updates' : 'Resume updates'}
            </button>
          </div>
          <HiddenTopics included={included} onInclude={setIncluded} />
          <MessageList key={JSON.stringify([filters, hidden])} filters={{ ...filters, limit: 50 }} live={live} paged />
        </>
      )}
    </>
  );
}

export function ConnectionFilter({ view, value, names }: { view: 'messages' | 'failed'; value: string; names: string[] }) {
  return (
    <label className="flex flex-col text-sm text-muted">
      Connection
      <select className="field text-base" value={value} onChange={(event) => { window.location.hash = link(view, event.target.value); }}>
        <option value="">All connections</option>
        {[...new Set([...names, ...(value ? [value] : [])])].sort().map((name) => <option key={name}>{name}</option>)}
      </select>
    </label>
  );
}
