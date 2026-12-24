import { Moon, Sun } from 'lucide-react';
import { useTheme } from '@/hooks/useTheme';

export function ThemeToggle() {
  const { dark, toggle } = useTheme();
  const Icon = dark ? Sun : Moon;

  return (
    <button className="grid h-11 w-11 place-items-center rounded hover:bg-white/10" onClick={toggle} aria-label={dark ? 'Use the light theme' : 'Use the dark theme'}>
      <Icon className="h-5 w-5" aria-hidden="true" />
    </button>
  );
}
