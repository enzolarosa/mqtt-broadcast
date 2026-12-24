import { CircleAlert, CircleCheck } from 'lucide-react';
import type { FailedJob } from '@/types';

export interface Result {
  ok: boolean;
  text: string;
  /** The failed messages that were queued again. */
  retried?: FailedJob[];
}

/** The result of an action, announced to screen readers. */
export function Notice({ result }: { result: Result | null }) {
  const Icon = result?.ok ? CircleCheck : CircleAlert;

  return (
    <div role="status">
      {result && (
        <p className={`mb-4 flex gap-2 rounded border px-3 py-2 ${result.ok ? 'border-control' : 'border-trouble text-trouble'}`}>
          <Icon className="mt-1 h-4 w-4 shrink-0" aria-hidden="true" />
          {result.text}
        </p>
      )}
    </div>
  );
}

export function LoadError({ what, reason, onRetry }: { what: string; reason: string; onRetry: () => void }) {
  return (
    <div role="alert" className="border-t py-8">
      <p className="font-semibold text-trouble">{what} could not be loaded</p>
      <p className="mb-4 mt-1">{reason}</p>
      <button className="button" onClick={onRetry}>Try again</button>
    </div>
  );
}

export function Loading({ rows = 5 }: { rows?: number }) {
  return (
    <div role="status" aria-label="Loading">
      {Array.from({ length: rows }, (_, row) => (
        <div key={row} className="border-t py-3"><div className="skeleton h-6" /></div>
      ))}
    </div>
  );
}
