# Frontend

React + TypeScript + Vite, Tailwind, shadcn (Base UI), TanStack Query, React Hook Form + Zod,
Recharts. Builds to static files for Hostinger Business; no Node.js in production.

```sh
npm ci
npm run dev:demo     # synthetic data, no backend needed (yellow banner)
npm run dev          # against the real API (VITE_API_BASE_URL, default /api/v1)
npm run typecheck && npm run lint && npm run build
```

- API contract: [../docs/api-contract.md](../docs/api-contract.md); types in `src/types/api.ts`.
- Demo mode (`VITE_API_MODE=demo`, `src/api/demo/`) is for UI work only. It runs no email tests
  and is stripped from production builds.
- Deployment: copy `.env.example` to `.env.production.local`, set `VITE_API_BASE_URL`, run
  `npm run build`, upload `dist/` (including `.htaccess`) to the site's `public_html`.
