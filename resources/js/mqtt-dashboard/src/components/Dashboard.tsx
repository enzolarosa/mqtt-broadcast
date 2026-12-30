import { useEffect } from 'react';
import { ConnectionGraph } from './ConnectionGraph';
import { FailedMessages } from './FailedMessages';
import { BusiestTopics, LatestMessages, Messages } from './Messages';
import { Loading, LoadError } from './Notice';
import { ThemeToggle } from './ThemeToggle';
import { FollowedTopics, TopicsProvider } from './Topics';
import { describeError } from '@/lib/api';
import { headline, plural, sortConnections, type Headline } from '@/lib/health';
import { at } from '@/lib/time';
import { useConnections, useNow, useStats } from '@/hooks/useDashboard';
import { link, useRoute, type View } from '@/hooks/useRoute';
import type { Connection } from '@/types';

const TITLE = 'MQTT Broadcast';

const TABS: { view: View; label: string }[] = [
  { view: 'connections', label: 'Connections' },
  { view: 'messages', label: 'Messages' },
  { view: 'failed', label: 'Failed' },
];

export function Dashboard() {
  const { view, connection } = useRoute();
  const { data, updatedAt, error, refetch } = useConnections();
  const localNow = useNow();

  const connections = sortConnections(data?.data ?? []);
  const failed = connections.reduce((sum, { failed }) => sum + failed, 0);
  // Ages are measured with the clock of the server
  const now = data && updatedAt ? Date.parse(data.meta.now) + Math.max(0, localNow - updatedAt) : localNow;
  const outdated = updatedAt !== null && localNow - updatedAt > 3 * window.mqttBroadcast.refreshInterval;
  const status: Headline | null = !data ? null : outdated
    ? { title: `No update since ${at(updatedAt)}`, detail: 'The state of the connections is unknown. The last data received is shown below.', trouble: true }
    : headline(connections, now);

  useEffect(() => {
    document.title = status?.trouble ? `(!) ${status.title}` : TITLE;
  }, [status?.trouble, status?.title]);

  return (
    <TopicsProvider>
      <header className="bg-bar text-white">
        <div className="mx-auto flex max-w-[90rem] flex-wrap items-center gap-x-6 px-4 sm:px-8">
          <a href={link('connections')} className="mr-auto py-3 text-lg font-bold">{TITLE}</a>
          <nav aria-label="Dashboard" className="order-last -mx-4 flex w-[calc(100%+2rem)] px-1 sm:order-none sm:mx-0 sm:w-auto sm:px-0">
            {TABS.map((tab) => (
              <a
                key={tab.view}
                href={link(tab.view)}
                aria-current={view === tab.view ? 'page' : undefined}
                className="flex min-h-11 items-center px-3 font-semibold underline-offset-8 hover:underline aria-[current=page]:text-accent aria-[current=page]:underline aria-[current=page]:decoration-2 sm:min-h-14"
              >
                {tab.label}{tab.view === 'failed' && failed > 0 && ` ${failed.toLocaleString()}`}
              </a>
            ))}
          </nav>
          <ThemeToggle />
        </div>
      </header>

      <main className="mx-auto max-w-[90rem] px-4 py-7 sm:px-8">
        {outdated && view !== 'connections' && status && (
          <p role="alert" className="mb-5 font-semibold text-trouble">{status.title}. {error ? describeError(error) : ''}</p>
        )}
        {view === 'messages' && <Messages connection={connection} connections={connections.map(({ name }) => name)} />}
        {view === 'failed' && (
          <FailedMessages key={connection} connection={connection} connections={connections} now={now} onChange={refetch} />
        )}
        {view === 'connections' && (
          <>
            {!data && (error
              ? <LoadError what="Connections" reason={describeError(error)} onRetry={refetch} />
              : <Loading />)}
            {status && data && connections.length === 0 && <NoConnections />}
            {status && data && connections.length > 0 && (
              <>
                <div className="mb-5 min-h-[4.25rem]">
                  <h1 className={`text-[1.75rem] font-bold leading-tight ${status.trouble ? 'text-trouble' : ''}`} style={{ overflowWrap: 'anywhere' }}>{status.title}</h1>
                  <p className="sr-only" role="status">{status.title}</p>
                  <p className="mt-1 max-w-[75ch]">{status.detail} {outdated && error ? describeError(error) : ''}</p>
                  {!outdated && <Recovery connections={connections} />}
                </div>
                <ConnectionGraph connections={connections} start={data.meta.start} now={now} seenAt={outdated ? updatedAt : null} onChange={refetch} />
                <FollowedTopics now={now} />
                <LatestMessages />
                <BusiestTopics />
                <Process />
              </>
            )}
          </>
        )}
      </main>
    </TopicsProvider>
  );
}

/** One process runs every connection and refuses to start twice, so a single dead connection needs a restart. */
function Recovery({ connections }: { connections: Connection[] }) {
  const listening = connections.filter(({ state }) => state !== 'publish_only');
  const down = listening.filter(({ state }) => state === 'not_started' || state === 'stopped');
  if (down.length === 0) return null;

  return (
    <p className="mt-1">
      {down.length === listening.length
        ? <>Start it with <code className="font-mono text-sm">php artisan mqtt-broadcast</code>, or check the process monitor that runs it.</>
        : <>Restart the supervisor: run <code className="font-mono text-sm">php artisan mqtt-broadcast:terminate</code>, then <code className="font-mono text-sm">php artisan mqtt-broadcast</code> if no process monitor starts it again.</>}
    </p>
  );
}

function NoConnections() {
  return (
    <div className="max-w-[65ch]">
      <h1 className="text-[1.75rem] font-bold leading-tight">No connections are configured</h1>
      <p className="mt-2">
        Add a broker under <code className="font-mono text-sm">connections</code> in <code className="font-mono text-sm">config/mqtt-broadcast.php</code>,
        list it under <code className="font-mono text-sm">environments</code>, then run <code className="font-mono text-sm">php artisan mqtt-broadcast</code>.
      </p>
    </div>
  );
}

function Process() {
  const { data: stats } = useStats();
  if (!stats) return null;

  const { memory, queue } = stats;
  const full = memory.current_mb > memory.threshold_mb * 0.8;

  return (
    <p className="mt-12 border-t pt-4 text-muted">
      {memory.current_mb > 0 && (
        <span className={full ? 'font-semibold text-trouble' : ''}>
          The largest process uses {memory.current_mb} MB of memory{full ? ', close to' : ' and restarts at'} its limit of {memory.threshold_mb} MB.{' '}
        </span>
      )}
      {queue.pending === 0 ? `No jobs are waiting in the ${queue.name} queue.` : `${plural(queue.pending, 'job is', 'jobs are')} waiting in the ${queue.name} queue.`}
    </p>
  );
}
