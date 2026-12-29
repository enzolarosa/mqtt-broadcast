import { useDeferredValue, useEffect, useState } from 'react';
import { ChevronRight, Pause, Play } from 'lucide-react';
import { Loading, LoadError } from './Notice';
import { describeError, type Filters } from '@/lib/api';
import { plural } from '@/lib/health';
import { atSecond } from '@/lib/time';
import { useMessages, useTopics } from '@/hooks/useDashboard';
import { link } from '@/hooks/useRoute';

function LoggingOff() {
  return (
    <div className="max-w-[65ch] border-t py-6">
      <p className="font-semibold">Message logging is off</p>
      <p className="mt-1">
        Messages are received, counted and dispatched to your application, but their contents are not stored, so they cannot be shown here.
        To store them, set <code className="font-mono text-sm">MQTT_LOG_ENABLE=true</code> and restart <code className="font-mono text-sm">php artisan mqtt-broadcast</code>.
      </p>
    </div>
  );
}

function MessageList({ filters, live = true }: { filters: Filters; live?: boolean }) {
  const [open, setOpen] = useState<number[]>([]);
  // New messages would push an open one off the list
  const { data: messages, error, refetch } = useMessages(filters, live && open.length === 0);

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
        {filters.broker || filters.topic ? 'No stored message matches this filter.' : 'No messages stored yet. They appear here as they arrive.'}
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
              <span className="grid min-w-0 flex-1 grid-cols-[auto_1fr] gap-x-4 md:grid-cols-[6rem_9rem_minmax(0,1fr)_minmax(0,1fr)]">
              <time dateTime={message.created_at}>{atSecond(message.created_at)}</time>
              <span className="truncate text-muted">{message.broker}</span>
              <span className="col-span-2 font-semibold md:col-span-1" style={{ overflowWrap: 'anywhere' }}>{message.topic}</span>
              <span className="col-span-2 truncate font-mono text-sm text-muted md:col-span-1 md:pt-0.5">{message.message_preview}</span>
              </span>
            </summary>
            <pre className="payload mb-3">{message.message}</pre>
          </details>
        </li>
      ))}
    </ul>
    </>
  );
}

export function LatestMessages() {
  return (
    <section className="mt-12">
      <div className="mb-3 flex flex-wrap items-baseline justify-between gap-x-6">
        <h2 className="text-xl font-bold">Latest messages received</h2>
        {window.mqttBroadcast.loggingEnabled && <a className="text-link tap" href={link('messages')}>All messages</a>}
      </div>
      {window.mqttBroadcast.loggingEnabled ? <MessageList filters={{ limit: 8 }} /> : <LoggingOff />}
    </section>
  );
}

export function BusiestTopics() {
  const { data: topics } = useTopics();
  if (!topics || topics.length === 0) return null;

  return (
    <section className="mt-12">
      <h2 className="mb-3 text-xl font-bold">Busiest topics in the last 24 hours</h2>
      <ol>
        {topics.slice(0, 10).map(({ connection, topic, count }) => (
          <li key={`${connection} ${topic}`} className="grid grid-cols-[1fr_auto] gap-x-4 border-t py-2.5 md:grid-cols-[9rem_minmax(0,1fr)_auto]">
            <span className="order-last col-span-2 truncate text-muted md:order-none md:col-span-1">{connection}</span>
            <span className="font-semibold" style={{ overflowWrap: 'anywhere' }}>{topic}</span>
            <span>{plural(count, 'message')}</span>
          </li>
        ))}
      </ol>
    </section>
  );
}

export function Messages({ connection, connections }: { connection: string; connections: string[] }) {
  const [topic, setTopic] = useState('');
  const [live, setLive] = useState(true);
  const search = useDeferredValue(topic);

  return (
    <>
      <h1 className="text-[1.75rem] font-bold leading-tight">Messages received</h1>
      {!window.mqttBroadcast.loggingEnabled ? <div className="mt-6"><LoggingOff /></div> : (
        <>
          <div className="my-6 flex flex-wrap items-end gap-3">
            <ConnectionFilter view="messages" value={connection} names={connections} />
            <label className="flex min-w-0 flex-1 basis-56 flex-col text-sm text-muted md:max-w-sm">
              Topic contains
              <input className="field text-base" type="search" value={topic} onChange={(event) => setTopic(event.target.value)} placeholder="sensors/temperature" />
            </label>
            <button className="button" onClick={() => setLive(!live)}>
              {live ? <Pause className="h-4 w-4" aria-hidden="true" /> : <Play className="h-4 w-4" aria-hidden="true" />}
              {live ? 'Pause updates' : 'Resume updates'}
            </button>
          </div>
          <MessageList key={`${connection} ${search}`} filters={{ broker: connection || undefined, topic: search || undefined, limit: 50 }} live={live} />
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
