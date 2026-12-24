const clock = new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
const clockWithSeconds = new Intl.DateTimeFormat(undefined, {
  hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
});
const day = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' });

const isToday = (time: Date) => time.toDateString() === new Date().toDateString();

/** 14:05, or 3 Jan 14:05 on another day */
export function at(value: string | number): string {
  const time = new Date(value);
  return isToday(time) ? clock.format(time) : `${day.format(time)} ${clock.format(time)}`;
}

export function atSecond(value: string): string {
  const time = new Date(value);
  return isToday(time) ? clockWithSeconds.format(time) : `${day.format(time)} ${clockWithSeconds.format(time)}`;
}

export function ago(value: string, now: number): string {
  const seconds = Math.max(0, Math.round((now - Date.parse(value)) / 1000));
  if (seconds < 60) return `${seconds} s ago`;
  if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
  if (seconds < 86400) return `${Math.floor(seconds / 3600)} h ago`;
  return `${Math.floor(seconds / 86400)} d ago`;
}

/** How long something has been running: 45 s, 12 min, 3 h, 5 d */
export const since = (value: string, now: number) => ago(value, now).replace(' ago', '');
