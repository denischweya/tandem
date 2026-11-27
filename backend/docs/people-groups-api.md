# People, Groups and direct plan invitations

API surface for the People and Groups tabs (ADR 0007) and for adding people to a Plan without an
invite link. All routes are under `/api/v1`, need a bearer token, and use the standard envelopes:
`{ "data": ... }`, lists add `{ "meta": { "next_cursor": string|null } }` (keyset cursor, `limit`
1-100, default 25), errors are `{ "message": string }` plus `errors` on a 422.

## Privacy rules

- **People** = users you share at least one Plan with where **both** of you are `active` members
  (any Plan status, archived included). Not people: invited/left/removed co-members,
  soft-deleted or suspended accounts, yourself. This one definition (`PeopleRepository`) is the
  boundary for everything below.
- No endpoint here returns another user's email. A person is `user_id` + `display_name` only.
- **Groups are private to their owner.** Only the owner can list, read or change a Group; the
  people in it are never told and cannot see it. Someone else's Group answers exactly like an
  unknown id: `404 {"message":"Group not found."}` (also for malformed and uppercase ids).
- You can only put **your People** into a Group or a Plan. Any id that is not (unknown uuid,
  stranger, yourself, former co-member) is refused all-or-nothing with one message,
  `422 errors.user_ids = ["You can only add people you already share a Plan with."]`, never
  naming which id failed - so these endpoints are not an account-existence oracle.
- **Adding to a Plan is an invitation, not a membership.** It writes an `invited` plan_members
  row (`MemberStatus::Invited`, which grants no access). The person sees nothing of the Plan
  until they accept, and can decline. The invitation shows only what an invite-link preview
  shows (title, owner's display name, member count).

## Endpoints

| Method & path | Body / query | Success | Errors |
|---|---|---|---|
| `GET /people` | `?q=` (substring of display name, max 80), `limit`, `cursor` | 200 list of `PersonResource`, `last_planned_at` desc | 422 |
| `GET /groups` | `limit`, `cursor` | 200 list of `GroupResource`, oldest first | 422 |
| `POST /groups` | `{ name: string<=80, user_ids?: uuid[]<=50 }` | 201 `GroupResource` | 409 (50 groups max), 422, 429 |
| `GET /groups/{group}` | - | 200 `GroupResource` | 404 |
| `PATCH /groups/{group}` | `{ name }` | 200 `GroupResource` | 404, 422 |
| `DELETE /groups/{group}` | - | 204 (Plans are kept; `plans.group_id` is set null) | 404 |
| `POST /groups/{group}/members` | `{ user_ids: uuid[1..50] }` (idempotent) | 200 `GroupResource` | 404, 422 (not your People / 50 members max), 429 |
| `DELETE /groups/{group}/members/{user}` | - | 204 | 404 (group, or person not in it) |
| `POST /plans/{plan}/members` | `{ user_ids?: uuid[1..50], group_id?: uuid }` (at least one) | 200 `AddedPlanMembersResource` | 403, 404, 409, 422, 429 |
| `GET /plans/{plan}/invitations` | `limit`, `cursor` | 200 list of `PendingInvitationResource`, newest first | 403, 404, 422 |
| `DELETE /plans/{plan}/invitations/{invitee}` | - | 204 | 403, 404, 409 |
| `GET /invitations` | `limit`, `cursor` | 200 list of `PlanInvitationResource`, newest first | 422 |
| `POST /invitations/{plan}/accept` | - | 200 `PlanResource` (now an active member) | 404 |
| `POST /invitations/{plan}/decline` | - | 204 | 404 |

Shapes:

```text
PersonResource            { user_id, display_name, shared_plan_count: int, last_planned_at: date-time }
GroupResource             { id, name, member_count: int, members: GroupMemberResource[], created_at, updated_at }
GroupMemberResource       { user_id, display_name, added_at: date-time }
AddedPlanMembersResource  { invited: { user_id, display_name }[], unchanged_user_ids: uuid[] }
PlanInvitationResource    { plan_id, plan_title, owner_display_name, member_count: int, invited_at: date-time }
PendingInvitationResource { user_id, display_name, invited_at: date-time }
```

`user_ids` are lowercased and de-duplicated server-side. Group members whose account was since
deleted or suspended are hidden from `members`.

### POST /plans/{plan}/members

- Owner or admin only (`Capability::InviteMembers`), `verified` required; same order and bodies
  as `POST /plans/{plan}/invites`: 404 non-member, 403 member/unverified, 409 archived or private.
- `user_ids` must all be your People (422 otherwise). `group_id` must be one of your Groups
  (`422 errors.group_id`); its members who are no longer your People are skipped and reported in
  `unchanged_user_ids`.
- Already active or already invited people go to `unchanged_user_ids`; nothing is written for
  them. A `left`/`removed` row is reused (back to `invited`, role `member`, `joined_at` null).
- Each new invitation writes one `member.added` activity row (subject: the user, no metadata).
- Throttled by the existing `plan-invites` limiter (50/day/user, 20/hour/plan), shared with link
  and email invites.

### Pending invitations (organiser side)

- `GET /plans/{plan}/invitations` lists everyone with a pending direct invitation to the Plan:
  `user_id`, `display_name` (never an email) and `invited_at`. Soft-deleted accounts are left out.
- `DELETE /plans/{plan}/invitations/{invitee}` withdraws one: `invited` -> `removed` (role
  `member`), and writes an `invitation.cancelled` activity (actor = organiser, subject = the
  invitee, no metadata). The person can be asked again later.
- Both: owner or admin only (`Capability::InviteMembers`, so an admin may cancel an invitation the
  owner sent), `verified` required, not throttled - the same gates as `GET/DELETE
  /plans/{plan}/invites`. Order: 404 non-member (`Plan not found.`), 403 member/unverified. The
  list is readable on an archived Plan; cancelling there is `409`.
- Cancelling something that is not a pending invitation (never asked, already active, already
  answered or cancelled, invited to another Plan, the owner, malformed or uppercase id) is the
  invitee side's one body: `404 {"message":"That invitation is no longer available."}`.
- The path parameter is published as `{invitee}`, not `{user}`, because every `{user}` route on a
  Plan resolves an active member.

### Invitations (invitee side)

- `accept`: `invited` -> `active`, `joined_at` = now, writes `member.joined` (as joining by link
  does). An archived Plan's invitation cannot be accepted (404).
- `decline`: `invited` -> `left`, writes `member.declined`. Allowed on archived Plans. The
  organiser may ask again later.
- Every "nothing to answer" case - no row, not invited, someone else's, malformed or uppercase
  id - is one body: `404 {"message":"That invitation is no longer available."}`.
- Not behind `verified` (answering a question someone else asked, like `plans.join`).
- A pending direct invitation is also settled if the person joins through an invite link.

## Account deletion

When a user deletes their account, **every Group they own is deleted** (with its group_members
rows), whoever else is in it; their own memberships in other owners' Groups are removed and those
Groups survive. See `DeleteAccount::deleteOwnedGroups()`.

This **supersedes spec §9.3 step 3** (transfer a Group to its longest-standing member) for
private Groups. A Group is visible only to its owner, so transferring it would show its name and
member list to someone it was never shared with. Nothing anyone else could see is lost: Plans
made from the Group keep all their members and only lose `plans.group_id` (SET NULL). Plans
themselves still follow §9.3 step 2 (transfer to an admin, then a member, else archive).

## Limits and rate limits

- 50 Groups per owner, 50 members per Group, name 80 chars (`App\Domain\Groups\GroupLimits`).
- `throttle:groups-write` (60/hour/user) on `POST /groups` and `POST /groups/{group}/members`.
  Reads, renames, deletes and member removals are not limited.
- Group routes are not behind `verified`: they create no state anyone else can see.

## Activity types

Three cases added to `ActivityType` (all subject `User`, metadata `{}`): `member.added` (actor =
the organiser), `member.declined` (actor = the invitee) and `invitation.cancelled` (actor = the
organiser who withdrew it). Feed renderers must tolerate them
(`activity_type` is published as a plain string).

## Not done / open questions

- `POST /plans` still takes no `group_id`, and this feature does not write `plans.group_id`
  (create the Plan, then `POST /plans/{plan}/members {group_id}`). Publishing a Plan's Group would
  show the owner's private Group name to every member, so that needs a product decision.
- No push/email notification is sent for a direct invitation; the invitee finds it through
  `GET /invitations`.
