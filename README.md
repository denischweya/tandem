# tandem

Monorepo for **Tandem**, a private-by-default shared planning app: make plans with friends,
find a time that works from everyone's calendar busy times, and chat inside the plan.

Created on 2026-10-27 by merging the standalone `tandem-api`, `tandem-shared` and `tandem-web`
repositories (ADR 0010 in `tandem-docs`). The Expo app lives separately in `tandem-mobile`.

| Path | What it is | README |
|---|---|---|
| `backend/` | Laravel 13 / PHP 8.4 API (bearer tokens, Postgres, Redis). Source of truth for `openapi.json`. | [backend/README.md](backend/README.md) |
| `packages/shared/` | `@tandem/shared`: generated API types, Zod schemas proved against them, date helpers. | [packages/shared/README.md](packages/shared/README.md) |
| `apps/web/` | Next.js 16 web client and cookie BFF. | [apps/web/README.md](apps/web/README.md) |
| `scripts/` | `release-shared.sh`: tags `packages/shared` as `shared-v<version>` for `tandem-mobile`. | [scripts/README.md](scripts/README.md) |

Related repositories: `tandem-mobile` (Expo / React Native client, the main product client) and
`tandem-docs` (blueprint, specs, ADRs, plans).

## Requirements

- Node 22 (`.nvmrc`) and npm 11+ (enforced: `engine-strict=true`)
- PHP 8.4 and Composer (the backend `Makefile` expects `/opt/homebrew/opt/php/bin/php`;
  override with `PHP=...`)
- Docker, for Postgres 17, Redis 7 and Mailpit

## Quick start

```bash
# JS workspaces (apps/web + packages/shared)
nvm use
npm ci

# API on http://localhost:8000/api/v1
cd backend
make setup && make up && make migrate
make api
# in another terminal, so emails reach Mailpit (http://localhost:8025):
/opt/homebrew/opt/php/bin/php artisan schedule:work

# Web on http://localhost:3000
cd apps/web
cp .env.example .env.local
npm run dev
```

To run the mobile app against this local API, see `tandem-mobile/README.md`
(`EXPO_PUBLIC_API_BASE_URL`).

## Gates

| Part | Command | CI workflow |
|---|---|---|
| backend | `make verify` (in `backend/`) | `.github/workflows/backend-ci.yml` (`make verify-ci PHP=php`) |
| packages/shared | `npm run verify --workspace=packages/shared` | `.github/workflows/web-ci.yml` |
| apps/web | `npm run verify --workspace=apps/web`, plus `npm run e2e` | `.github/workflows/web-ci.yml` |

Both workflows are path-filtered. `web-ci.yml` also fails if `packages/shared/openapi.json`
differs from `backend/openapi.json`; after an API change run `make openapi` in `backend/` and
`npm run sync` in `packages/shared/`.

## Important

**Never run `php artisan optimize` or `php artisan config:cache` in `backend/`.** A cached config
makes the test suite run against, and wipe, the development database. See `backend/README.md`.
