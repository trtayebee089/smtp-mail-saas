// Admin panel (Nuxt port of apps/web). Internal panel behind an IP allowlist, so it is a client-only SPA:
// `nuxt generate` writes static files to .output/public.
// Dev API target: the Fastify API on 4100 by default; `npm run dev:laravel` points it at the Laravel API (4200).
const apiTarget = process.env.API_TARGET || 'http://127.0.0.1:4100';

export default defineNuxtConfig({
  compatibilityDate: '2026-12-01',
  ssr: false,
  devtools: { enabled: false },
  css: ['~/assets/styles.css'],
  app: {
    head: {
      title: 'Mail Infrastructure Control',
      htmlAttrs: { lang: 'en' },
      meta: [
        { name: 'viewport', content: 'width=device-width, initial-scale=1.0' },
        { name: 'color-scheme', content: 'dark light' },
      ],
      link: [{ rel: 'icon', href: "data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='%236d7cff'/><path d='M7 11l9 6 9-6M7 11v10h18V11' stroke='white' stroke-width='2.2' fill='none' stroke-linejoin='round'/></svg>" }],
      // Apply the saved theme before first paint (same key as the React panel).
      script: [{ innerHTML: "var t; try { t = localStorage.getItem('mi-theme'); } catch (e) {} document.documentElement.dataset.theme = t || 'light';", tagPosition: 'head' }],
    },
  },
  devServer: { port: 5181 },
  // Dev only: same proxy as the React panel's Vite config, so cookies stay same-origin.
  nitro: {
    devProxy: {
      '/api': { target: `${apiTarget}/api`, changeOrigin: true },
      '/health': { target: `${apiTarget}/health`, changeOrigin: true },
    },
  },
  typescript: { strict: true },
});
