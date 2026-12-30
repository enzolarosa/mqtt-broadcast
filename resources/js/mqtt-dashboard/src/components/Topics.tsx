import { createContext, useContext, useState, type FormEvent, type ReactNode } from 'react';
import { ChevronRight, EyeOff, Star } from 'lucide-react';
import { dashboardApi, describeError } from '@/lib/api';
import { plural } from '@/lib/health';
import { ago, at } from '@/lib/time';
import { usePolling } from '@/hooks/usePolling';
import type { FollowedTopic } from '@/types';

interface Topics {
  followed: FollowedTopic[];
  hidden: string[];
  follow: (connection: string, topic: string) => void;
  unfollow: (connection: string, topic: string) => void;
  hide: (filter: string) => Promise<boolean>;
  show: (filter: string) => void;
}

const TopicsContext = createContext<Topics | null>(null);

export const useTopics = () => useContext(TopicsContext)!;

interface Message {
  text: string;
  undo?: () => void;
}

/** The followed and hidden topics, which every user of the dashboard shares. */
export function TopicsProvider({ children }: { children: ReactNode }) {
  const followed = usePolling('followed', dashboardApi.getFollowedTopics);
  const hidden = usePolling('hidden', dashboardApi.getHiddenTopics, true, 60_000);
  const [message, setMessage] = useState<Message | null>(null);

  const run = async (action: Promise<void>, refetch: () => Promise<void>, done: Message | null, failure: string) => {
    try {
      await action;
      await refetch();
      setMessage(done);
      return true;
    } catch (error) {
      setMessage({ text: `${failure} ${describeError(error)}` });
      return false;
    }
  };

  const follow = (connection: string, topic: string) =>
    run(dashboardApi.followTopic(connection, topic), followed.refetch, { text: `${topic} is shown under Connections.`, undo: () => unfollow(connection, topic) }, `${topic} is not followed.`);
  const unfollow = (connection: string, topic: string) =>
    run(dashboardApi.unfollowTopic(connection, topic), followed.refetch, { text: `${topic} is no longer followed.`, undo: () => follow(connection, topic) }, `${topic} is still followed.`);
  const hide = (filter: string) =>
    run(dashboardApi.hideTopics(filter), hidden.refetch, { text: `${filter} is hidden in this dashboard. Its messages are still received.`, undo: () => show(filter) }, `${filter} was not hidden.`);
  const show = (filter: string) =>
    run(dashboardApi.showTopics(filter), hidden.refetch, { text: `${filter} is shown again.` }, `${filter} is still hidden.`);

  return (
    <TopicsContext value={{ followed: followed.data ?? [], hidden: hidden.data ?? [], follow, unfollow, hide, show }}>
      {children}
      <div role="status" className="pointer-events-none fixed inset-x-4 bottom-4 z-20 flex justify-center">
        {message && (
          <div className="pointer-events-auto flex max-w-[40rem] flex-wrap items-center gap-x-4 gap-y-2 rounded border border-control bg-ground px-4 py-2">
            <p className="min-w-0 flex-1 basis-56" style={{ overflowWrap: 'anywhere' }}>{message.text}</p>
            {message.undo && <button className="button" onClick={message.undo}>Undo</button>}
            <button className="button" onClick={() => setMessage(null)}>Close</button>
          </div>
        )}
      </div>
    </TopicsContext>
  );
}

export function TopicActions({ connection, topic }: { connection: string; topic: string }) {
  const { followed, follow, unfollow, hide } = useTopics();
  const following = followed.some((entry) => entry.connection === connection && entry.topic === topic);

  return (
    <span className="flex gap-x-5 text-muted">
      <button className="text-link tap gap-1.5" aria-label={`${following ? 'Unfollow' : 'Follow'} ${topic}`} onClick={() => (following ? unfollow : follow)(connection, topic)}>
        <Star className="h-4 w-4 shrink-0" fill={following ? 'currentColor' : 'none'} aria-hidden="true" />{following ? 'Unfollow' : 'Follow'}
      </button>
      <button className="text-link tap gap-1.5" aria-label={`Hide ${topic}`} onClick={() => hide(topic)}>
        <EyeOff className="h-4 w-4 shrink-0" aria-hidden="true" />Hide
      </button>
    </span>
  );
}

export function FollowedTopics({ now }: { now: number }) {
  const { followed, unfollow } = useTopics();
  if (followed.length === 0) return null;

  return (
    <section className="mt-12">
      <h2 className="mb-3 text-xl font-bold">Followed topics</h2>
      <ul>
        {followed.map(({ connection, topic, message_preview, last_message_at }) => (
          <li key={`${connection} ${topic}`} className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 border-t py-2.5 md:grid-cols-[9rem_minmax(0,1fr)_minmax(0,1fr)_7rem_5rem]">
            <span className="hidden truncate text-muted md:inline">{connection}</span>
            <span className="col-span-2 font-semibold md:col-span-1" style={{ overflowWrap: 'anywhere' }}>{topic}</span>
            <span className="col-span-2 font-mono text-sm md:col-span-1 md:pt-0.5" style={{ overflowWrap: 'anywhere' }}>{message_preview}</span>
            <span className="self-center text-muted md:self-auto">
              <span className="md:hidden">{connection}, </span>
              {last_message_at ? <time dateTime={last_message_at} title={at(last_message_at)}>{ago(last_message_at, now)}</time> : 'No messages'}
            </span>
            <button className="text-link tap justify-self-end text-muted" aria-label={`Unfollow ${topic}`} onClick={() => unfollow(connection, topic)}>Unfollow</button>
          </li>
        ))}
      </ul>
    </section>
  );
}

export function HiddenTopics({ included, onInclude }: { included: boolean; onInclude: (included: boolean) => void }) {
  const { hidden, hide, show } = useTopics();
  const [filter, setFilter] = useState('');

  const onSubmit = async (event: FormEvent) => {
    event.preventDefault();
    if (await hide(filter.trim())) setFilter('');
  };

  return (
    <details className="group mb-6">
      <summary className="tap cursor-pointer list-none gap-1 text-muted [&::-webkit-details-marker]:hidden">
        <ChevronRight className="h-4 w-4 shrink-0 transition-transform group-open:rotate-90" aria-hidden="true" />
        {hidden.length === 0 ? 'Hide topics' : `${plural(hidden.length, 'topic filter')} hidden${included ? ', but included now' : ''}`}
      </summary>
      <div className="max-w-[40rem] pl-5 pt-2">
        <p className="text-muted">Hidden topics are left out of the dashboard for everyone. Their messages are still received, counted and stored.</p>
        {hidden.length > 0 && (
          <>
            <ul className="mt-3">
              {hidden.map((entry) => (
                <li key={entry} className="flex items-center justify-between gap-4 border-t py-1.5">
                  <span className="min-w-0 font-semibold" style={{ overflowWrap: 'anywhere' }}>{entry}</span>
                  <button className="text-link tap shrink-0" aria-label={`Show ${entry} again`} onClick={() => show(entry)}>Show again</button>
                </li>
              ))}
            </ul>
            <label className="tap w-full gap-2 border-t pt-2">
              <input type="checkbox" checked={included} onChange={(event) => onInclude(event.target.checked)} />
              Include hidden topics in this list
            </label>
          </>
        )}
        <form className="mt-3 flex flex-wrap items-end gap-3" onSubmit={onSubmit}>
          <label className="flex min-w-0 flex-1 basis-56 flex-col text-sm text-muted">
            Topic, or a filter with + or #
            <input className="field text-base" required maxLength={255} value={filter} onChange={(event) => setFilter(event.target.value)} placeholder="devices/+/heartbeat" />
          </label>
          <button className="button">Hide</button>
        </form>
      </div>
    </details>
  );
}
