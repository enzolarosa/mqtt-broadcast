import { useEffect, useState } from 'react';

export type View = 'connections' | 'messages' | 'failed';

const VIEWS: View[] = ['connections', 'messages', 'failed'];

function read(): { view: View; connection: string } {
  const [name, query] = window.location.hash.slice(1).split('?');
  return {
    view: VIEWS.find((view) => view === name) ?? 'connections',
    connection: new URLSearchParams(query).get('connection') ?? '',
  };
}

export const link = (view: View, connection?: string) =>
  `#${view}${connection ? `?${new URLSearchParams({ connection })}` : ''}`;

/** The open view lives in the address, so it survives a reload and can be shared. */
export function useRoute() {
  const [route, setRoute] = useState(read);

  useEffect(() => {
    const onChange = () => setRoute(read());
    window.addEventListener('hashchange', onChange);
    return () => window.removeEventListener('hashchange', onChange);
  }, []);

  return route;
}
