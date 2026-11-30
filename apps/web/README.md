# apps/web — Tandem web client

The Next.js 16 (App Router) web client for **Tandem**, part of the `tandem` monorepo (merged
from the standalone `tandem-web` repo on 2026-10-27, ADR 0010). It consumes `@tandem/shared`
(`packages/shared`) as an npm workspace member.

The backend speaks bearer tokens only, so this app is also a thin **backend-for-frontend**
(ADR 0004): route handlers under `/api/auth/*` call the API, receive the token pair and store it
as `HttpOnly; Secure; SameSite=Lax` cookies (`tandem_at` / `tandem_rt`). Browser JavaScript never
sees a token, and the browser never calls the API directly.

## What exists today

| Route                                                                                           | State                                                                                   |
| ----------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| `/signin`, `/signup`, `/verify-email`, `/forgot-password`, `/reset-password`                    | Real, against the API through the BFF                                                   |
| `/plans`                                                                                        | Session-aware landing; shows an empty state only (no plan list yet)                     |
| `/invite/[token]`                                                                               | Guest invite page, still backed by the in-memory fixture in `src/lib/invite/fixture.ts` |
| `/`                                                                                             | Placeholder landing page                                                                |
| `/api/auth/{register,login,logout,refresh,session,verify-email,forgot-password,reset-password}` | BFF route handlers (`src/server/handlers.ts`)                                           |

Plans screens (`/plans/new`, `/plans/[id]`, a live plan list, real invite wiring) were built in
the old standalone `tandem-web` repo after the monorepo import and have **not** been ported here.

## Setup

Node 22 (`.nvmrc`), npm 11+ (the root `package.json` enforces `engines` with
`engine-strict=true`). Install from the **monorepo root**, which installs this app and
`packages/shared` together:

```bash
nvm use
npm ci                                  # at the repo root
cd apps/web
cp .env.example .env.local              # API_BASE_URL
npm run dev                             # http://localhost:3000
```

| Variable       | Default                        | Notes                                                                                                                 |
| -------------- | ------------------------------ | --------------------------------------------------------------------------------------------------------------------- |
| `API_BASE_URL` | `http://localhost:8000/api/v1` | Server-only; read only in `src/server/env.ts`. Do not add a `NEXT_PUBLIC_` variant (an architecture test forbids it). |

Run the backend first (`backend/README.md`: `make up`, `make migrate`, `make api`, plus an
outbox dispatcher so verification emails reach Mailpit at http://localhost:8025). The backend's
`APP_WEB_URL` should point at this app's origin so emailed links land here.

## Scripts

| Script                            | What it does                                                                                        |
| --------------------------------- | --------------------------------------------------------------------------------------------------- |
| `npm run dev` / `build` / `start` | Next.js                                                                                             |
| `npm run typecheck`               | `next typegen && tsc --noEmit`                                                                      |
| `npm run lint`                    | `eslint . --max-warnings 0`                                                                         |
| `npm run format-check`            | `prettier --check .`                                                                                |
| `npm run test`                    | Vitest (`src/**/*.test.{ts,tsx}`; node environment, `// @vitest-environment jsdom` per render test) |
| `npm run e2e`                     | Playwright `fixture` project; builds and serves on port 3100. No API needed.                        |
| `npm run e2e:live`                | All projects against a running local stack (`--workers=1`). See `docs/local-e2e-runbook.md`.        |
| `npm run verify`                  | **the gate**: typecheck, lint, format-check, test, build                                            |

From the root you can also run `npm run verify --workspace=apps/web`. CI
(`.github/workflows/web-ci.yml`) runs `packages/shared`'s verify, this app's verify, then
`npm run e2e`.

First e2e run: `npx playwright install --with-deps chromium`.

## Layout

```
src/
├── app/            routes above; api/auth/*/route.ts re-export the BFF handlers
├── server/         the BFF: env.ts, cookies.ts, csrf.ts (Origin check), errors.ts, apiFetch.ts, handlers.ts, session.ts
├── lib/            auth helpers + browser BFF client, session (refresh, useSession, query client), invite fixture
├── components/     auth forms, invite, plan, ui primitives (CSS Modules)
├── architecture/   envOwnership.test.ts — process.env only in src/server/env.ts
└── test/           runner sentinel, setup
e2e/                Playwright specs (fixture + live) and support helpers
```

## Rules

- TypeScript is pinned to exactly 5.9.3 (`openapi-typescript` in `packages/shared` peers on 5.x).
- `exactOptionalPropertyTypes` and `noUncheckedIndexedAccess` stay on, here, in
  `packages/shared` and in `tandem-mobile`: `@tandem/shared` ships raw TypeScript and is
  typechecked by each consumer's compiler.
- `next.config.ts` sets `transpilePackages: ['@tandem/shared']` for that raw source.
- Never commit a real `.env*` file; `.env.example` is the reference.
- `AGENTS.md` / `CLAUDE.md` are gitignored here (`next dev` regenerates them).
