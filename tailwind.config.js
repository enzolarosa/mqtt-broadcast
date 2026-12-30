/** @type {import('tailwindcss').Config} */
export default {
  darkMode: ['class'],
  content: [
    './resources/views/**/*.blade.php',
    './resources/js/mqtt-dashboard/src/**/*.{ts,tsx}',
  ],
  theme: {
    extend: {
      colors: {
        ground: 'var(--ground)',
        raised: 'var(--raised)',
        ink: 'var(--ink)',
        muted: 'var(--muted)',
        rule: 'var(--rule)',
        control: 'var(--control)',
        bar: 'var(--bar)',
        accent: 'var(--accent)',
        trouble: 'var(--trouble)',
      },
      fontFamily: {
        sans: ['Barlow', 'system-ui', 'sans-serif'],
      },
    },
  },
  plugins: [],
};
