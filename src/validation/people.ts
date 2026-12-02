import { z } from 'zod';

import type { paths } from '../types/api';

import type { Expect, WireEquivalent } from './assignability';

/**
 * Hand-written parsers for the People, Groups and direct plan invitation surface
 * (backend/docs/people-groups-api.md), proved against the generated contract the same way
 * plans.ts proves the Plans API. Read that file's top docblock first - ACCESSORS, DIRECTION,
 * TIMESTAMPS and NO QUERY-PARAMETER SCHEMAS all apply here unchanged (GET /people's `q`,
 * `limit` and `cursor` are query parameters, so they get no schema).
 *
 * IDS IN REQUESTS ARE z.guid(), NOT z.uuid(). Laravel's `uuid` rule accepts any 8-4-4-4-12 hex
 * string, while Zod 4's z.uuid() also checks the RFC version and variant bits; a client-side
 * validator must never be stricter than the server's (plans.ts's apiEmail argument). Response ids
 * stay z.uuid(), as in plans.ts: the server only ever issues UUIDv7s.
 *
 * PRIVACY IS THE SERVER'S JOB. These schemas check shape only; the rule that user_ids must be
 * the caller's People is enforced upstream with one 422 message on `user_ids`, which
 * ValidationErrorSchema in plans.ts already parses.
 */

type PersonPageBody = paths['/people']['get']['responses'][200]['content']['application/json'];
type PersonListItem = PersonPageBody['data'][number];

type GroupPageBody = paths['/groups']['get']['responses'][200]['content']['application/json'];
type GroupCreatedBody =
  paths['/groups']['post']['responses'][201]['content']['application/json']['data'];
type GroupShowBody =
  paths['/groups/{group}']['get']['responses'][200]['content']['application/json']['data'];
type GroupUpdatedBody =
  paths['/groups/{group}']['patch']['responses'][200]['content']['application/json']['data'];
type GroupMembersAddedBody =
  paths['/groups/{group}/members']['post']['responses'][200]['content']['application/json']['data'];
type GroupMemberItem = GroupShowBody['members'][number];

type AddedPlanMembersBody =
  paths['/plans/{plan}/members']['post']['responses'][200]['content']['application/json']['data'];

type PlanInvitationPageBody =
  paths['/invitations']['get']['responses'][200]['content']['application/json'];
type PlanInvitationItem = PlanInvitationPageBody['data'][number];

type PendingInvitationPageBody =
  paths['/plans/{plan}/invitations']['get']['responses'][200]['content']['application/json'];
type PendingInvitationItem = PendingInvitationPageBody['data'][number];

/** Every timestamp this API returns, in the one format it returns them in - see plans.ts. */
const apiTimestamp = z.iso.datetime({ offset: true });

/**
 * Mirrors PersonResource::toArray(): someone the viewer shares at least one Plan with, both as
 * active members. Never an email. `last_planned_at` is the created_at of the most recent shared
 * Plan and is what the list is ordered by (newest first).
 */
export const PersonResourceSchema = z.object({
  user_id: z.uuid(),
  display_name: z.string(),
  /** The person's profile photo URL, or null when they have none. Always present. */
  avatar_url: z.string().nullable(),
  shared_plan_count: z.number().int(),
  last_planned_at: apiTimestamp,
});

export type _PersonResourceAcceptsListItem = Expect<
  WireEquivalent<PersonListItem, z.input<typeof PersonResourceSchema>>
>;

/** The cursor envelope for GET /people - PlanPageSchema's shape in plans.ts. */
export const PersonPageSchema = z.object({
  data: z.array(PersonResourceSchema),
  meta: z.object({ next_cursor: z.string().nullable() }),
});

export type _PersonPageAcceptsListResponse = Expect<
  WireEquivalent<PersonPageBody, z.input<typeof PersonPageSchema>>
>;

/** Mirrors GroupMemberResource::toArray(). `added_at` is when the owner added them. */
export const GroupMemberResourceSchema = z.object({
  user_id: z.uuid(),
  display_name: z.string(),
  /** The person's profile photo URL, or null when they have none. Always present. */
  avatar_url: z.string().nullable(),
  added_at: apiTimestamp,
});

export type _GroupMemberResourceAcceptsGroupMember = Expect<
  WireEquivalent<GroupMemberItem, z.input<typeof GroupMemberResourceSchema>>
>;

/**
 * Mirrors GroupResource::toArray(). Only ever returned to the Group's owner. `members` is the
 * whole membership (a Group holds at most 50), oldest first, and `member_count` is its length.
 */
export const GroupResourceSchema = z.object({
  id: z.uuid(),
  name: z.string(),
  member_count: z.number().int(),
  members: z.array(GroupMemberResourceSchema),
  created_at: apiTimestamp,
  updated_at: apiTimestamp,
});

export type _GroupResourceAcceptsCreateResponse = Expect<
  WireEquivalent<GroupCreatedBody, z.input<typeof GroupResourceSchema>>
>;
export type _GroupResourceAcceptsShowResponse = Expect<
  WireEquivalent<GroupShowBody, z.input<typeof GroupResourceSchema>>
>;
export type _GroupResourceAcceptsUpdateResponse = Expect<
  WireEquivalent<GroupUpdatedBody, z.input<typeof GroupResourceSchema>>
>;
export type _GroupResourceAcceptsMembersAddedResponse = Expect<
  WireEquivalent<GroupMembersAddedBody, z.input<typeof GroupResourceSchema>>
>;

/** The cursor envelope for GET /groups. */
export const GroupPageSchema = z.object({
  data: z.array(GroupResourceSchema),
  meta: z.object({ next_cursor: z.string().nullable() }),
});

export type _GroupPageAcceptsListResponse = Expect<
  WireEquivalent<GroupPageBody, z.input<typeof GroupPageSchema>>
>;

/**
 * Mirrors AddedPlanMembersResource::toArray(), POST /plans/{plan}/members's 200. `invited` are the
 * people who now have a pending invitation (they are NOT members until they accept);
 * `unchanged_user_ids` are requested ids that needed nothing - already active, already invited,
 * or a Group member who is no longer one of the caller's People.
 */
export const AddedPlanMembersResourceSchema = z.object({
  invited: z.array(z.object({ user_id: z.uuid(), display_name: z.string() })),
  unchanged_user_ids: z.array(z.uuid()),
});

export type _AddedPlanMembersAcceptsResponse = Expect<
  WireEquivalent<AddedPlanMembersBody, z.input<typeof AddedPlanMembersResourceSchema>>
>;

/**
 * Mirrors PlanInvitationResource::toArray(): a pending direct invitation as the invitee sees it -
 * only what an invite-link preview shows. Accepting returns a PlanResource (PlanResourceSchema in
 * plans.ts); declining returns 204.
 */
export const PlanInvitationResourceSchema = z.object({
  plan_id: z.uuid(),
  plan_title: z.string(),
  owner_display_name: z.string(),
  member_count: z.number().int(),
  invited_at: apiTimestamp,
});

export type _PlanInvitationAcceptsListItem = Expect<
  WireEquivalent<PlanInvitationItem, z.input<typeof PlanInvitationResourceSchema>>
>;

/** The cursor envelope for GET /invitations. */
export const PlanInvitationPageSchema = z.object({
  data: z.array(PlanInvitationResourceSchema),
  meta: z.object({ next_cursor: z.string().nullable() }),
});

export type _PlanInvitationPageAcceptsListResponse = Expect<
  WireEquivalent<PlanInvitationPageBody, z.input<typeof PlanInvitationPageSchema>>
>;

/**
 * Mirrors PendingInvitationResource::toArray(): one pending direct invitation as the Plan's
 * owner or admin sees it (GET /plans/{plan}/invitations). Display name only, never an email.
 * DELETE /plans/{plan}/invitations/{invitee} cancels one and returns 204.
 */
export const PendingInvitationResourceSchema = z.object({
  user_id: z.uuid(),
  display_name: z.string(),
  /** The person's profile photo URL, or null when they have none. Always present. */
  avatar_url: z.string().nullable(),
  invited_at: apiTimestamp,
});

export type _PendingInvitationAcceptsListItem = Expect<
  WireEquivalent<PendingInvitationItem, z.input<typeof PendingInvitationResourceSchema>>
>;

/** The cursor envelope for GET /plans/{plan}/invitations. */
export const PendingInvitationPageSchema = z.object({
  data: z.array(PendingInvitationResourceSchema),
  meta: z.object({ next_cursor: z.string().nullable() }),
});

export type _PendingInvitationPageAcceptsListResponse = Expect<
  WireEquivalent<PendingInvitationPageBody, z.input<typeof PendingInvitationPageSchema>>
>;

type CreateGroupBody = NonNullable<
  paths['/groups']['post']['requestBody']
>['content']['application/json'];
type UpdateGroupBody = NonNullable<
  paths['/groups/{group}']['patch']['requestBody']
>['content']['application/json'];
type AddGroupMembersBody = NonNullable<
  paths['/groups/{group}/members']['post']['requestBody']
>['content']['application/json'];
type AddPlanMembersBody = NonNullable<
  paths['/plans/{plan}/members']['post']['requestBody']
>['content']['application/json'];

/** Group names: ['required','string','max:80'], trimmed before `required` sees them. */
const groupName = z.string().trim().min(1).max(80);

/**
 * Mirrors CreateGroupRequest::rules(). `user_ids` is optional (a Group can start empty) and
 * capped at 50, the Group size limit; the server lowercases and de-duplicates it.
 */
export const CreateGroupRequestSchema = z.object({
  name: groupName,
  user_ids: z.array(z.guid()).max(50).optional(),
});

export type _CreateGroupMatchesApi = Expect<
  WireEquivalent<z.infer<typeof CreateGroupRequestSchema>, CreateGroupBody>
>;

/** Mirrors UpdateGroupRequest::rules() - a rename; members change through the member routes. */
export const UpdateGroupRequestSchema = z.object({
  name: groupName,
});

export type _UpdateGroupMatchesApi = Expect<
  WireEquivalent<z.infer<typeof UpdateGroupRequestSchema>, UpdateGroupBody>
>;

/** Mirrors AddGroupMembersRequest::rules() - one to fifty ids; re-adding a member is a no-op. */
export const AddGroupMembersRequestSchema = z.object({
  user_ids: z.array(z.guid()).min(1).max(50),
});

export type _AddGroupMembersMatchesApi = Expect<
  WireEquivalent<z.infer<typeof AddGroupMembersRequestSchema>, AddGroupMembersBody>
>;

/**
 * Mirrors AddPlanMembersRequest: `user_ids` (one to fifty), `group_id`, or both. The "at least
 * one" rule is an after() hook upstream, which the document cannot express, so it is a refine()
 * here - it narrows what parses without changing the inferred type the proof compares.
 */
export const AddPlanMembersRequestSchema = z
  .object({
    user_ids: z.array(z.guid()).min(1).max(50).optional(),
    group_id: z.guid().optional(),
  })
  .refine((body) => body.user_ids !== undefined || body.group_id !== undefined, {
    message: 'Choose at least one person or a group.',
    path: ['user_ids'],
  });

export type _AddPlanMembersMatchesApi = Expect<
  WireEquivalent<z.infer<typeof AddPlanMembersRequestSchema>, AddPlanMembersBody>
>;
