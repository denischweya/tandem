# Scheduling API

All routes are under `/api/v1` and require a Sanctum bearer token. The machine-readable contract
is `openapi.json`; this note records the behaviour a schema cannot express.

| Route | Who | Gate | Limit |
| --- | --- | --- | --- |
| `GET /me/busy-blocks` | the caller | - | - |
| `PUT /me/busy-blocks` | the caller | - | `busy-blocks-sync`, 60/hour per user |
| `DELETE /me/busy-blocks` | the caller | - | `busy-blocks-sync` (shared budget with PUT) |
| `POST /plans/{plan}/availability-searches` | owner, admin | verified | `availability-search`, 30/hour per user |
| `GET /plans/{plan}/suggestions` | any active member | - | - |
| `PUT /plans/{plan}/suggestions/{suggestion}/response` | any active member | verified | - |
| `POST /plans/{plan}/suggestions/{suggestion}/confirm` | owner, admin | verified | - |
| `DELETE /plans/{plan}/event` | owner, admin | verified | - |

Refusal order on Plan routes is the same as the rest of the Plans API:
- A non-member, or a Plan that does not exist, gets 404 `Plan not found.`.
- A role or verification failure gets 403.
- A write to an archived Plan gets 409.
- A suggestion that is unknown, belongs to another Plan, is malformed, or comes from a superseded search gets 404 `That suggestion is no longer available.`.

Reads stay open on archived Plans.

## Busy blocks

`PUT /me/busy-blocks` takes `{window_start, window_end, blocks: [{start, end, tentative?}]}`:
- Every instant must carry an offset.
- The window may span at most 180 days.
- `blocks` may hold at most 1000 entries, and each must end after it starts.

The upload is a replacement:
- Every stored block that overlaps the window is deleted.
- The uploaded blocks are clipped to the window and stored with `source = device`.
- An empty `blocks` means "free for the whole window".
- The window is recorded in `sync_cursors` (one row per user and source). That record is what tells the engine "this member's calendar is known for this period".

`GET` returns the caller's schedule from now on, earliest first, capped at 5000 blocks. It returns `null` window fields before the first sync.

### Withdrawing

`DELETE /me/busy-blocks` returns 204. It is for a user who turned calendar access off, or who no longer marks any calendar as Busy:
- An empty `PUT` cannot express that. It asserts "free for the whole window", which would make the user look free to every Plan.
- `DELETE` removes every `device` block the caller has **and** their `device` sync cursor. With no cursor, the engine counts them as **unknown**, not free, for every slot until their next sync.
- `GET` then returns the never-synced shape, with `null` windows and no blocks.
- It is idempotent: calling it again, or before any sync, still returns 204.
- It shares the `busy-blocks-sync` limiter with `PUT`, so one hourly budget covers every write to the caller's busy data.
- Searches already stored keep their counts. Only later searches see the change.

Only intervals and a tentative flag are stored, never a title, location or attendee. The blocks are visible only to their owner; no route returns another user's blocks. Deleting the account deletes the blocks and the cursor straight away.

## Availability search

`POST /plans/{plan}/availability-searches` takes these fields:

- **`duration_minutes`**: 15 to 720, a multiple of 15.
- **Dates**: give exactly one of:
  - `dates`: 1 to 31 distinct `Y-m-d` values.
  - `date_from` + `date_to`: a range of at most 31 days.

  Every date must fall between yesterday and 365 days ahead (UTC).
- **Time of day**: give at most one of:
  - `parts_of_day`: one or more of the values below.
    - `morning`: 08:00 to 12:00.
    - `afternoon`: 12:00 to 17:00.
    - `evening`: 17:00 to 22:00.
    - `all_day`: 08:00 to 22:00.
  - `time_windows`: up to 6 `{start, end}` pairs on the quarter hour; an end may be `24:00`.

  With neither, the search uses 08:00 to 22:00.
- **`timezone`**: an IANA name. Defaults to the Plan's timezone.
- **`limit`**: 1 to 20, default 10.

The response is 201 with the stored search (the request as resolved) and its ranked suggestions.

### Engine rules

The engine is `App\Domain\Scheduling\AvailabilityEngine`, a pure function covered by `tests/Unit/Domain/Scheduling`.

**Candidates**
- A candidate starts every 15 minutes inside each local window on each date.
- Each local window is converted to absolute instants per date, and candidates are stepped in real time. So a DST transition changes how many candidates a window holds, never how long a slot is:
  - On a spring-forward day, a 00:00 to 04:00 window holds three real hours.
  - On a fall-back day, the same window holds five real hours, and the repeated hour is searched.
- Candidates that start in the past are dropped.

**Who is counted**
- Every active member, from their busy blocks.
- Every person invited to the Plan who has not answered yet (a `plan_members` row with status `invited`), always as **unknown**. They were asked, so leaving them out would overstate a slot ("2 of 2 free" when three people were asked). Their busy blocks are never read before they join. Once they join, the next search counts them from their own data; once they decline, they drop out. Invite links (`plan_invites`) are not people and are not counted.
- The search's `member_count` is everyone counted; `members_with_data` counts only active members with synced data.

**How each counted person counts for a candidate**
- **busy**: a hard block overlaps the candidate.
- **maybe**: only a tentative block overlaps.
- **free**: the member's synced window covers the whole candidate and no block overlaps it.
- **unknown**: anything else, including a member who never synced, a candidate outside their synced window, or a pending invitee. Missing data is never treated as free.

Intervals are half-open, so a block that ends at 18:00 does not overlap a candidate that starts at 18:00.

**Score and ranking**
- The score is `round(100 * points / (4 * members))`, with points free 4, maybe 2, unknown 1, busy 0.
- A candidate where every member is busy is dropped.
- Candidates are ordered by:
  1. score, highest first
  2. fewer busy members
  3. fewer unknown members
  4. earlier start
- Up to `limit` candidates are then picked greedily, so that no two chosen slots overlap.

### Privacy

A suggestion stores and publishes counts only: `free_count`, `maybe_count`, `busy_count`, `unknown_count` and `member_count`. Nothing records which member is busy. The search records `member_count` and `members_with_data`, never a member id.

## Suggestions and responses

`GET /plans/{plan}/suggestions` returns the latest search's suggestions in rank order, as `{data: [...]}`. If the Plan has no search yet, it returns `{data: []}`. Each suggestion carries:
- `responses: {available, maybe, unavailable}`, a tally counting only current active members.
- `viewer_response`: the caller's own answer, or null.
- `is_confirmed`.

Who answered what is never published.

Running a new search supersedes the previous one. The previous search's suggestions then return 404 for both responses and confirmation.

`PUT .../response` takes `{response: available|maybe|unavailable}` and upserts one answer per member. It returns the updated suggestion.

## Confirm, re-confirm and cancel

`POST .../confirm` takes an optional `{location}` (up to 255 characters, trimmed; a blank value becomes null). It returns the updated Plan resource. Every Plan resource now carries a nullable `event`: `{id, title, starts_at, ends_at, timezone, location, suggestion_id}`.

A Plan has **at most one confirmed event**, enforced by the partial unique index `plan_events_one_confirmed_per_plan`.

**First confirm**
- Creates a `plan_events` row: title = Plan title, timezone = the search's timezone, status `confirmed`.
- Seeds `event_participants` for every active member from their response:
  - available → accepted
  - maybe → tentative
  - unavailable → declined
  - no answer → pending
- Records `event.confirmed` plan activity.

**Re-confirm**, while an event is confirmed:
- Reschedules the same row in place, so the event id is stable for clients and future calendar sync.
- Re-seeds participants and records `event.rescheduled`.
- Location: an omitted key keeps the current location, `null` clears it, and a string replaces it.
- Re-confirming the same suggestion with an unchanged location writes nothing and records nothing.

**Cancel** (`DELETE /plans/{plan}/event`)
- Sets the confirmed event to `cancelled` with `cancelled_at`, and records `event.cancelled`.
- Returns 204.
- Idempotent: with no confirmed event it still returns 204 and records nothing.
- The cancelled row is kept as history.
- A later confirm creates a new event.

## Permissions change

`Capability::CreateEvent` used to resolve true for every role but had no route. It now resolves for owner and admin only, and gates search, confirm and cancel. Members take part through `SuggestTimes`, which covers responding.

## Tables

Migration `2026_11_27_000100_create_scheduling_tables` adds these seven ADR 0009 tables:
- `manual_busy_blocks`
- `sync_cursors`
- `availability_searches`
- `availability_suggestions`
- `availability_responses`
- `plan_events`
- `event_participants`

The ADR's OAuth and provider-calendar tables are not created here.
