# @tandem/shared

The contract package for **Tandem**, in the `tandem` monorepo at `packages/shared` (merged from
the standalone `tandem-shared` repo on 2026-10-27, ADR 0010). It holds what both clients must
agree with the API about:

- **`src/types/api.ts`** — TypeScript types generated from `backend/openapi.json`. Never
  hand-edit.
- **`src/validation/`** — hand-written Zod schemas (auth, session, users, plans, chat,
  scheduling, people/groups, OAuth), each _proved at compile time_ to match the generated wire
  type.
- **`src/date-time/`** — timezone-safe helpers (`toZonedParts`, `instantFromZonedParts`).

Everything is re-exported from `src/index.ts`.

## How it is consumed

| Consumer        | How                                                                                                      |
| --------------- | -------------------------------------------------------------------------------------------------------- |
| `apps/web`      | npm workspace member (`"@tandem/shared": "*"`)                                                           |
| `tandem-mobile` | Git dependency on a subtree-split tag: `"@tandem/shared": "github:denischweya/tandem#shared-v<version>"` |

It ships **raw TypeScript, no build**: `main` and `types` both point at `src/index.ts`, `files`
installs only `src/`, and `tsconfig.json` is `noEmit`. Each consumer's compiler typechecks this
source, so `exactOptionalPropertyTypes` and `noUncheckedIndexedAccess` must be on here, in
`apps/web` and in `tandem-mobile`. `tsconfig.json` stays standalone (not extending a root
config) because the subtree split that produces the mobile release flattens this directory to a
repo root.

## Scripts

Node 22. Install from the monorepo root (`npm ci`), then from this directory:

| Script                 | What it does                                                                                                                     |
| ---------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| `npm run sync`         | copy `backend/openapi.json` here (validated as JSON first) and regenerate the types. Override the source with `TANDEM_API_PATH`. |
| `npm run generate`     | regenerate `src/types/api.ts` from the local `openapi.json` only                                                                 |
| `npm run types-check`  | regenerate, assert the file is tracked, `git diff --exit-code` it                                                                |
| `npm run typecheck`    | `tsc --noEmit` — where the compile-time proofs are checked                                                                       |
| `npm run lint`         | `eslint src scripts --max-warnings 0`                                                                                            |
| `npm run format-check` | `prettier --check .`                                                                                                             |
| `npm run test`         | `vitest run`                                                                                                                     |
| `npm run verify`       | **the gate**: types-check, typecheck, lint, format-check, test                                                                   |

CI (`.github/workflows/web-ci.yml`) also fails if `packages/shared/openapi.json` differs from
`backend/openapi.json`.

## Contract change workflow

1. In `backend/`: change the code, `make openapi`.
2. Here: `npm run sync`, then update the matching schema in `src/validation/` until
   `npm run verify` passes.
3. If `tandem-mobile` needs it: bump `version` in `package.json`, merge, then run
   `./scripts/release-shared.sh` from the repo root and push the `shared-v<version>` tag (see
   `scripts/README.md`). Update the tag in `tandem-mobile/package.json` and `npm install` there.

## The compile-time proof pattern

Each schema is followed by an assertion against the generated type, reached through `paths` so
the URL, method and media type are pinned too:

```ts
type RegisterBody = NonNullable<
  paths['/auth/register']['post']['requestBody']
>['content']['application/json'];

export type _RegisterMatchesApi = Expect<
  WireEquivalent<z.infer<typeof RegisterSchema>, RegisterBody>
>;
```

Helpers in `src/validation/assignability.ts`: `Expect`, `Assignable` and `Equivalent` (both
refuse `any`), `WireShape` (drops `undefined` from optional properties and makes optionality
explicit so renamed keys are caught) and `WireEquivalent` — the one to use.
`src/validation/proof.ts` holds the negative `@ts-expect-error` assertions that prove the
harness itself still fails; it is the only file where `@ts-expect-error` is allowed.

The type-level proof cannot see value constraints (`maxLength`, `format`, ranges), so those are
checked against `openapi.json` by runtime tests (e.g. `src/validation/auth.test.ts`). Add both
halves for a new schema.

Schemas `.trim()` strings **first**, mirroring Laravel's global `TrimStrings` middleware;
`password` is deliberately not trimmed because the server does not trim it.

## Conventions

- `src/types/api.ts` and `openapi.json` are generated / copied; update them only via the scripts.
- TypeScript pinned to exactly 5.9.3 (`openapi-typescript` 7.x peers on 5.x).
- No `any`, `@ts-ignore` or `@ts-nocheck`. Prettier: `semi`, `singleQuote`,
  `trailingComma: all`, `printWidth: 100`.
