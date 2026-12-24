import { useState } from 'react';
import { ConfirmDialog } from './ConfirmDialog';
import { ConnectionFilter } from './Messages';
import { Loading, LoadError, Notice, type Result } from './Notice';
import { dashboardApi, describeError } from '@/lib/api';
import { STATE_LABEL, plural } from '@/lib/health';
import { ago, at } from '@/lib/time';
import { useFailedJobs } from '@/hooks/useDashboard';
import type { Connection, FailedJob, FailedJobDetails } from '@/types';

const LIMIT = 100;

/** A queued retry normally ends within seconds. After this time the queue may have been cleared. */
const RETRY_AGAIN_AFTER = 60_000;

/** "Vendor\SomeException: [1000] Refused in /app/file.php:12" becomes "[1000] Refused" */
const reason = (exception: string) => exception.replace(/^[\w\\]+: /, '').replace(/ in \/\S+:\d+$/, '');

interface FailedMessagesProps {
  connection: string;
  connections: Connection[];
  now: number;
  onChange: () => void;
}

export function FailedMessages({ connection, connections, now, onChange }: FailedMessagesProps) {
  const { data: jobs, error, refetch } = useFailedJobs({ broker: connection || undefined, limit: LIMIT });
  const [result, setResult] = useState<Result | null>(null);
  const [asking, setAsking] = useState<'retry' | 'delete' | null>(null);
  const [busy, setBusy] = useState(false);

  const scope = connections.filter(({ name, failed }) => failed > 0 && (!connection || name === connection));
  const total = scope.reduce((sum, { failed }) => sum + failed, 0);
  const retryable = scope.reduce((sum, { failed, retrying }) => sum + failed - retrying, 0);
  const where = scope.length === 1 ? scope[0].name : `${scope.length} connections`;

  const failedAgain = jobs?.filter((job) => !job.retried_at &&
    result?.retried?.some(({ id, failed_at }) => id === job.id && failed_at !== job.failed_at)) ?? [];

  const run = async (action: () => Promise<string>, failure: string, retried?: FailedJob[]) => {
    setBusy(true);
    try {
      setResult({ ok: true, text: await action(), retried });
    } catch (err) {
      setResult({ ok: false, text: `${failure} ${describeError(err)}` });
    } finally {
      setBusy(false);
      refetch();
      onChange();
    }
  };

  return (
    <>
      <h1 className="text-[1.75rem] font-bold leading-tight">Messages that could not be published</h1>
      <div className="my-6 flex flex-wrap items-end gap-3">
        <ConnectionFilter view="failed" value={connection} names={connections.map(({ name }) => name)} />
        {retryable > 0 && (
          <button className="button" disabled={busy} onClick={() => setAsking('retry')}>Publish {retryable.toLocaleString()} again</button>
        )}
        {total > 0 && (
          <button className="button ml-auto" disabled={busy} onClick={() => setAsking('delete')}>Delete {total.toLocaleString()}</button>
        )}
      </div>

      <Notice
        result={failedAgain.length > 0
          ? { ok: false, text: `${failedAgain.length === 1 ? failedAgain[0].topic : plural(failedAgain.length, 'message')} failed again: ${reason(failedAgain[0].exception_preview)}` }
          : result}
      />

      {!jobs && (error ? <LoadError what="Failed messages" reason={describeError(error)} onRetry={refetch} /> : <Loading />)}
      {jobs?.length === 0 && (
        <p className="border-t py-6">
          {connection ? `Every message published on ${connection} was delivered.` : 'Every published message was delivered.'}
        </p>
      )}
      <ul>
        {jobs?.map((job) => (
          <FailedMessage
            key={job.id}
            job={job}
            now={now}
            onRetry={() => run(async () => {
              await dashboardApi.retryFailedJob(job.id);
              return `${job.topic} is queued. It leaves this list once it is delivered.`;
            }, `${job.topic} was not queued.`, [job])}
            onDelete={() => run(async () => {
              await dashboardApi.deleteFailedJob(job.id);
              return `${job.topic} was deleted.`;
            }, `${job.topic} was not deleted.`)}
          />
        ))}
      </ul>
      {jobs && total > jobs.length && jobs.length === LIMIT && (
        <p className="border-t py-4 text-muted">The latest {LIMIT} of {total.toLocaleString()} are shown.</p>
      )}

      {asking === 'retry' && (
        <ConfirmDialog
          title={`Publish ${plural(retryable, 'message')} again on ${where}?`}
          action={`Publish ${plural(retryable, 'message')}`}
          onClose={() => setAsking(null)}
          onConfirm={() => run(async () => {
            const count = await dashboardApi.retryAllFailedJobs(connection || undefined);
            return `${plural(count, 'message is', 'messages are')} queued. Each one leaves this list once it is delivered.`;
          }, 'The messages were not queued.', jobs?.filter(({ retried_at }) => !retried_at))}
        >
          <p>Devices will receive them now, even if the messages are old.</p>
          <Scope connections={scope} count={({ failed, retrying }) => failed - retrying} />
        </ConfirmDialog>
      )}
      {asking === 'delete' && (
        <ConfirmDialog
          danger
          title={`Delete ${plural(total, 'message')} of ${where}?`}
          action={`Delete ${plural(total, 'message')}`}
          onClose={() => setAsking(null)}
          onConfirm={() => run(async () => {
            const count = await dashboardApi.deleteAllFailedJobs(connection || undefined);
            return `${plural(count, 'message was', 'messages were')} deleted.`;
          }, 'The messages were not deleted.')}
        >
          <p>They were never delivered and no other copy is kept.</p>
          <Scope connections={scope} count={({ failed }) => failed} />
        </ConfirmDialog>
      )}
    </>
  );
}

function Scope({ connections, count }: { connections: Connection[]; count: (connection: Connection) => number }) {
  return (
    <ul className="mt-3 max-h-48 overflow-y-auto">
      {connections.filter((connection) => count(connection) > 0).map((connection) => (
        <li key={connection.name} className="flex justify-between gap-4 border-t py-1.5">
          <span><b className="font-semibold">{connection.name}</b>{connection.state !== 'publish_only' && ` (${STATE_LABEL[connection.state].toLowerCase()})`}</span>
          {count(connection).toLocaleString()}
        </li>
      ))}
    </ul>
  );
}

function FailedMessage({ job, now, onRetry, onDelete }: { job: FailedJob; now: number; onRetry: () => void; onDelete: () => void }) {
  const [details, setDetails] = useState<FailedJobDetails | string | null>(null);
  const [deleting, setDeleting] = useState(false);
  const queued = job.retried_at !== null && now - Date.parse(job.retried_at) < RETRY_AGAIN_AFTER;

  const toggleDetails = async () => {
    if (details) return setDetails(null);
    try {
      setDetails(await dashboardApi.getFailedJob(job.id));
    } catch (err) {
      setDetails(describeError(err));
    }
  };

  return (
    <li className="gap-x-8 border-t py-4 md:grid md:grid-cols-[minmax(0,1fr)_auto]">
      <div className="min-w-0">
        <h2 className="text-lg font-semibold leading-snug" style={{ overflowWrap: 'anywhere' }}>{job.topic}</h2>
        <p className="text-trouble" style={{ overflowWrap: 'anywhere' }}>{reason(job.exception_preview)}</p>
        <p className="mt-0.5 text-[0.9375rem] text-muted">
          {job.broker}, failed <time dateTime={job.failed_at} title={at(job.failed_at)}>{ago(job.failed_at, now)}</time>
          , QoS {job.qos}{job.retain && ', retained'}
          {job.retry_count > 0 && `, retried ${plural(job.retry_count, 'time')}`}
        </p>
        <p className="mt-1 truncate font-mono text-sm">{job.message_preview}</p>
      </div>
      <div className="mt-3 flex flex-wrap items-center gap-2 md:mt-0 md:self-start">
        {deleting ? (
          <>
            <span className="mr-1 font-semibold">Delete 1 message on {job.broker}? No other copy is kept.</span>
            <button className="button" autoFocus onClick={() => setDeleting(false)}>Keep</button>
            <button className="button button-danger" onClick={() => { setDeleting(false); onDelete(); }}>Delete message</button>
          </>
        ) : (
          <>
            <button className="button" disabled={queued} onClick={onRetry}>{queued ? 'Retry queued' : 'Retry'}</button>
            <button className="button" aria-expanded={details !== null} onClick={toggleDetails}>Details</button>
            <button className="button ml-auto md:ml-8" onClick={() => setDeleting(true)}>Delete</button>
          </>
        )}
      </div>
      {details && (
        <div className="mt-4 md:col-span-2">
          {typeof details === 'string' ? <p className="text-trouble">{details}</p> : (
            <>
              <h3 className="mb-1 font-semibold">Message</h3>
              <pre className="payload">{typeof details.message === 'string' ? details.message : JSON.stringify(details.message, null, 2)}</pre>
              <h3 className="mb-1 mt-4 font-semibold">Exception</h3>
              <pre className="payload max-h-80 overflow-y-auto">{details.exception}</pre>
            </>
          )}
        </div>
      )}
    </li>
  );
}
