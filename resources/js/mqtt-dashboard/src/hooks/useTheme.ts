import { useEffect, useState } from 'react';

const KEY = 'mqtt-dashboard-theme';
const system = window.matchMedia('(prefers-color-scheme: dark)');

/** Follows the system until the user chooses a theme. */
export function useTheme() {
  const [chosen, setChosen] = useState(() => localStorage.getItem(KEY));
  const [systemDark, setSystemDark] = useState(system.matches);
  const dark = chosen === 'dark' || (chosen !== 'light' && systemDark);

  useEffect(() => {
    const onChange = () => setSystemDark(system.matches);
    system.addEventListener('change', onChange);
    return () => system.removeEventListener('change', onChange);
  }, []);

  useEffect(() => {
    document.documentElement.classList.toggle('dark', dark);
  }, [dark]);

  const toggle = () => {
    const theme = dark ? 'light' : 'dark';
    localStorage.setItem(KEY, theme);
    setChosen(theme);
  };

  return { dark, toggle };
}
