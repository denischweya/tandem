# backend — Tandem API

The Laravel 13 / PHP 8.4 API for **Tandem**, a private-by-default shared planning app. It lives
in the `tandem` monorepo (merged from the old standalone `tandem-api` repo on 2026-10-27, ADR
0010) and is the **source of truth for the API contract**: `openapi.json` in this directory is
generated from the code and consumed by `packages/shared`.

The API speaks **bearer tokens only** and never sets a cookie. `apps/web` holds web sessions in
its own BFF; `tandem-mobile` keeps tokens in the device keychain.

---

## Read this first

### PHP is `/opt/homebrew/opt/php/bin/php`, never bare `php`

On the development machine the linked `php` is 7.4 and must not be relinked (other projects
depend on it). This project needs PHP 8.4 (Pest 5 requires `^8.4`). The `Makefile` pins
`PHP := /opt/homebrew/opt/php/bin/php` and `COMPOSER := $(PHP) /usr/local/bin/composer`, so
**use the Make targets**. Override on another machine with `make <target> PHP=php`.

### Never run `artisan optimize` or `artisan config:cache`

Once `bootstrap/cache/config.php` exists, Laravel stops reading `.env` and `phpunit.xml`'s
`<env>` pins, so the test suite's `migrate:fresh` targets the **development** database instead
of `tandem_test` and wipes it while reporting success. This has happened before. If you suspect
a cached config, run `make config-clear`. `tests/TestCase.php` refuses to run the suite against
anything but a pgsql `tandem_test` database, and `make test` clears the config first, but do not
rely on the guards.

`artisan migrate:fresh --env=testing` only targets the test database because the tracked
`.env.testing` sets `DB_DATABASE=tandem_test`. `make fresh` (`migrate:fresh --seed`) is
destructive against whatever `.env` names.

---

## Local setup

Requires Docker (Postgres 17, Redis 7 and Mailpit run in containers; do not install them
locally) and PHP 8.4 at the path above.

```bash
cd backend
make setup      # composer install, cp -n .env.example .env, artisan key:generate
make up         # docker compose: postgres :5432, redis :6379, mailpit :1025 / UI :8025
make migrate    # migrate the development database (tandem)
make test-db    # create tandem_test if missing (first volume init creates it automatically)
make api        # artisan serve on http://0.0.0.0:8000  ->  API at http://localhost:8000/api/v1
```

Mail is not sent inline: it is written to `outbox_events` and sent by `artisan
outbox:dispatch`, which the scheduler runs every minute. Locally, run one of these in a second
terminal or no verification / reset / invite email reaches Mailpit:

```bash
/opt/homebrew/opt/php/bin/php artisan schedule:work                     # once a minute
while true; do /opt/homebrew/opt/php/bin/php artisan outbox:dispatch; sleep 2; done   # faster
```

`make queue` runs the Redis queue worker. The only queued job today is Apple token revocation
(`RevokeAppleRefreshToken`), so the worker is only needed when exercising Sign in with Apple
unlink / account deletion.

To reach the API from a phone or simulator running `tandem-mobile`, `make api` already binds
`0.0.0.0`; point the app at `http://<your-LAN-IP>:8000/api/v1` (see the mobile README).

### Environment

`.env.example` is the reference; `.env` is never committed. Values that matter locally:

| Variable | Default | Notes |
|---|---|---|
| `APP_URL` | `http://localhost:8000` | |
| `APP_WEB_URL` | `http://localhost:3000` | Origin used for links in emails (verify, reset, invites): the web app, not this API. In production it must be the web app's public `https://` origin; unset, it falls back to `APP_URL`. Set to `http://localhost:3100` when running `apps/web`'s live Playwright suite. |
| `DB_*` | `pgsql`, `127.0.0.1:5432`, `tandem`/`tandem`/`tandem` | Matches `docker-compose.yml`. |
| `REDIS_CLIENT` | `predis` | phpredis is not installed. Cache, session and queue use Redis. |
| `MAIL_HOST` / `MAIL_PORT` | `127.0.0.1` / `1025` | Mailpit. |
| `BREVO_API_KEY` | empty | Production only: with `MAIL_MAILER=brevo`, mail goes through Brevo's API. `MAIL_FROM_ADDRESS` must be a sender verified in Brevo. |
| `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, and `TWILIO_MESSAGING_SERVICE_SID` or `TWILIO_FROM` | empty | Texted plan invites (`POST /plans/{plan}/invites/sms`). Empty: nothing is sent and each message is written to the log (the body too when `APP_DEBUG=true`). `SMS_DRIVER=twilio\|log` forces one. |
| `GOOGLE_OAUTH_{IOS,ANDROID,WEB}_CLIENT_ID` | empty | Sign in with Google (ADR 0008). Empty disables the provider. |
| `APPLE_OAUTH_BUNDLE_ID`, `APPLE_OAUTH_SERVICES_ID` | empty | Sign in with Apple. Empty disables it. |
| `APPLE_TEAM_ID`, `APPLE_KEY_ID`, `APPLE_PRIVATE_KEY` | empty | Optional; enables Apple token revocation on unlink / account deletion. |
| `AVATAR_DISK` | `public` | Filesystem disk for profile photos (`config/avatars.php`); it must serve files publicly. `public` needs `artisan storage:link` once. Production can use `s3` with the `AWS_*` variables, which also needs the `league/flysystem-aws-s3-v3` package (not installed). |

---

## Make targets

| Target | What it does |
|---|---|
| `make install` | `composer install` |
| `make setup` | install, create `.env` if missing, generate `APP_KEY` (does not migrate) |
| `make up` / `make down` | start / stop postgres, redis, mailpit |
| `make migrate` | `artisan migrate` |
| `make fresh` | `artisan migrate:fresh --seed` — **destructive** |
| `make api` | `artisan serve --host=0.0.0.0 --port=8000` |
| `make queue` | `artisan queue:work --queue=high,default,calendar,notifications,sync,low` |
| `make config-clear` | `artisan config:clear` |
| `make test` | `config-clear`, then `vendor/bin/pest` (no arguments) |
| `make test-db` | create `tandem_test` if missing |
| `make stan` | PHPStan level 8 |
| `make lint` / `make lint-fix` | Pint, check-only / rewrite |
| `make openapi` | regenerate `openapi.json` (`bin/generate-openapi.sh`) |
| `make openapi-check` | fail if the committed `openapi.json` has drifted from the code |
| `make verify` | **the gate**: lint, stan, openapi-check, test-db, test |
| `make verify-ci` | what CI runs (`make verify-ci PHP=php`): `verify` without `test-db` |

Run a single test file with `/opt/homebrew/opt/php/bin/php vendor/bin/pest tests/Feature/...`.

CI is `.github/workflows/backend-ci.yml` at the monorepo root, path-filtered to `backend/**`.

### After a contract change

`openapi.json` is compared byte for byte, and `bin/generate-openapi.sh` pins the environment so
generation is machine-independent. After changing a route, request or resource:

```bash
make openapi
cd ../packages/shared && npm run sync     # copy the document and regenerate src/types/api.ts
```

Then update the Zod schemas in `packages/shared/src/validation/` and bump its version if
`tandem-mobile` needs the change (see `scripts/README.md`).

---

## Architecture

Pragmatic hexagonal layering (ADR 0001 in `tandem-docs`):

```
app/
├── Domain/          pure value objects, enums, policies (Auth, Groups, Plans, Scheduling, Users)
├── Application/     use cases, one class with one execute() (Auth, Groups, People, Plans, Scheduling, Users)
├── Infrastructure/  adapters: token issuance, OAuth verification, mail, outbox, persistence, Scramble
├── Http/            controllers, form requests, API resources, rules, middleware
├── Models/          Eloquent models
├── Console/Commands outbox:dispatch, users:purge-deleted
└── Providers/       container wiring, rate limiters, exception rendering
```

Enforced mechanically: `app/Domain/` imports nothing from the framework, vendors or
`App\Models` (`tests/Architecture/DomainPurityTest.php` plus custom PHPStan rules in
`phpstan-rules/`); controllers never touch Eloquent or `App\Infrastructure`; models never reach
into `App\Application`; every file declares `strict_types`.

### Authentication

- Sanctum issues a 15-minute access token. Refresh tokens are a first-party table: hashed,
  single-use, 30-day expiry, bound to a device. Replaying a rotated refresh token revokes the
  whole chain (ADR 0003).
- `POST /auth/refresh` is unauthenticated by design; the refresh token is the credential.
- Sign in with Google and Apple (`POST /auth/oauth/{provider}`) verifies the provider's ID token
  against its JWKS and links via `oauth_identities` (ADR 0008).
- Email verification does not gate any route: an unverified account can use the whole API
  straight after registering. Registration still queues the verification email, and
  `POST /auth/verify-email` and `POST /auth/email/verification-notification` still work;
  clients show `email_verified` from `GET /me` as a non-blocking reminder.
  `tests/Feature/Plans/VerifiedGateTest.php` fails if a route gains the `verified` middleware.
- Registration needs an email and a name; `password` is optional. `POST /auth/register` returns
  a session (the same shape as login), so an account registered without a password is signed
  in on the device that created it. `has_password` on the user says whether one is set, and
  `POST /me/password` sets the first one - it refuses (409 `password_already_set`) to replace
  an existing password. Forgot-password works for an account with no password too, and
  sign-in to such an account answers the same 401 as a wrong password.

### Routes

All under `/api/v1` (files in `routes/api/v1/`) unless noted. Every `/api/*` response is JSON
regardless of `Accept` (`ForceJsonResponses`).

| File | Endpoints |
|---|---|
| `auth.php` | `POST /auth/{register,login,verify-email,refresh,logout,forgot-password,reset-password}`, `POST /auth/email/verification-notification`, `POST /auth/oauth/{provider}` |
| `me.php` | `GET\|PATCH\|DELETE /me`, `POST\|DELETE /me/avatar`, `POST /me/password`, `GET /me/identities`, `DELETE /me/identities/{provider}` |
| `plans.php` | `GET\|POST /plans`, `GET\|PATCH\|DELETE /plans/{plan}`, `POST /plans/{plan}/archive`, members (`GET`, `POST`, `PATCH`/`DELETE /{user}`), `POST /plans/{plan}/join`, invite links (`GET\|POST /plans/{plan}/invites`, `DELETE /{invite}`, `POST /plans/{plan}/invites/sms` to text them), pending invitations (`GET /plans/{plan}/invitations`, `DELETE /{invitee}`), `GET /plans/{plan}/activity` |
| `invites.php` | `GET /invites/{token}` — unauthenticated invite preview |
| `messages.php` | Plan chat: `GET\|POST /plans/{plan}/messages`, `PATCH\|DELETE /{message}`, reactions `POST` / `DELETE /{reaction}` |
| `scheduling.php` | `GET\|PUT\|DELETE /me/busy-blocks`, `POST /plans/{plan}/availability-searches`, `GET /plans/{plan}/suggestions`, `PUT .../suggestions/{suggestion}/response`, `POST .../suggestions/{suggestion}/confirm`, `DELETE /plans/{plan}/event` |
| `people.php` | `GET /people`, groups CRUD (`/groups`, `/groups/{group}`, `/groups/{group}/members[/{user}]`), `GET /invitations`, `POST /invitations/{plan}/{accept,decline}` |
| `ops.php` | `GET /health`, `GET /ready` at the **root**, plus `GET /api/v1/health` (liveness only; not in `openapi.json`) |

`routes/web.php` is intentionally empty. Behaviour a schema cannot express is written up in
`docs/people-groups-api.md` and `docs/scheduling-api.md`. Named rate limiters are defined in
`AppServiceProvider`.

`POST /plans/{plan}/invites/sms` takes up to ten E.164 `phone_numbers`, mints an ordinary
single-use member invite for each and texts its link through `SmsSender` (Twilio, or the log
driver). It stores no phone number: the send happens inside the request rather than through
the outbox, an invite is rolled back if its text is refused, and the per-message limits
(`SmsInviteRateLimiter`: 30 a day per sender, 60 per Plan, one per number per Plan, three per
number overall) key the cache on a hash of the number.

### Data

Migrations in `database/migrations/`: the Wave 0 identity / plan / platform tables, plus plan
chat (2026-10-29/30), OAuth identities and scheduling (2026-11-27). The Cycle 1 migration freeze
has been reopened only by ADR (0009 for OAuth/calendar/scheduling, 0011 for chat); do not add a
migration without one.

### Scheduled work

`routes/console.php`: `outbox:dispatch` every minute, and `users:purge-deleted` daily at 03:00
(hard-deletes accounts past their deletion grace period; failures are logged, not mailed). A
deployment needs a running scheduler (`artisan schedule:run` from cron, or `schedule:work`).

---

## Testing

Pest 5, three suites in `phpunit.xml`: `Unit` (pure domain), `Feature` (HTTP, models, schema,
outbox, OpenAPI contract) and `Architecture` (layering). The suite runs against `tandem_test`
only. `phpunit.xml` pins a throwaway `APP_KEY`, `APP_DEBUG=false` and `REDIS_CLIENT=predis`;
those pins are defaults that a variable already exported in your shell overrides.

PHPStan runs at level 8 over `app`, `database`, `routes` and `tests` (excluding
`tests/Architecture`). Do not lower the level, add a baseline or add ignores.

Further context: specs and ADRs in the `tandem-docs` repository; `CLAUDE.md` here is the short
form of the constraints above.
