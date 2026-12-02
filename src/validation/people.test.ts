import { describe, expect, it } from 'vitest';

import {
  AddGroupMembersRequestSchema,
  AddPlanMembersRequestSchema,
  AddedPlanMembersResourceSchema,
  CreateGroupRequestSchema,
  GroupPageSchema,
  PendingInvitationPageSchema,
  PersonPageSchema,
  PlanInvitationPageSchema,
  UpdateGroupRequestSchema,
} from './people';

/**
 * One case per RULE boundary, the split plans.test.ts and chat.test.ts use: the `Expect<...>`
 * assertions in people.ts already prove the SHAPES agree with the contract.
 */

const id = (n: number): string => `0199e2a0-7b1c-7000-8000-${String(n).padStart(12, '0')}`;

describe('CreateGroupRequestSchema and UpdateGroupRequestSchema', () => {
  it('trims the name, refuses a blank one and caps it at 80', () => {
    const parsed = CreateGroupRequestSchema.safeParse({ name: '  The Boys  ' });
    expect(parsed.success && parsed.data.name).toBe('The Boys');
    expect(CreateGroupRequestSchema.safeParse({ name: '   ' }).success).toBe(false);
    expect(UpdateGroupRequestSchema.safeParse({ name: 'a'.repeat(80) }).success).toBe(true);
    expect(UpdateGroupRequestSchema.safeParse({ name: 'a'.repeat(81) }).success).toBe(false);
  });

  it('accepts no user_ids, and at most fifty', () => {
    expect(CreateGroupRequestSchema.safeParse({ name: 'Family' }).success).toBe(true);
    const fifty = Array.from({ length: 50 }, (_, i) => id(i));
    expect(CreateGroupRequestSchema.safeParse({ name: 'Big', user_ids: fifty }).success).toBe(true);
    expect(
      CreateGroupRequestSchema.safeParse({ name: 'Too big', user_ids: [...fifty, id(50)] }).success,
    ).toBe(false);
  });

  it('is no stricter than Laravel about uuid shape', () => {
    // Version nibble 0: z.uuid() would refuse it, Laravel's `uuid` rule accepts it.
    const loose = '01234567-89ab-0def-0123-456789abcdef';
    expect(AddGroupMembersRequestSchema.safeParse({ user_ids: [loose] }).success).toBe(true);
    expect(AddGroupMembersRequestSchema.safeParse({ user_ids: ['not-a-uuid'] }).success).toBe(
      false,
    );
  });
});

describe('AddGroupMembersRequestSchema', () => {
  it('requires at least one id', () => {
    expect(AddGroupMembersRequestSchema.safeParse({ user_ids: [] }).success).toBe(false);
    expect(AddGroupMembersRequestSchema.safeParse({}).success).toBe(false);
  });
});

describe('AddPlanMembersRequestSchema', () => {
  it('takes user_ids, group_id or both, but not neither', () => {
    expect(AddPlanMembersRequestSchema.safeParse({ user_ids: [id(1)] }).success).toBe(true);
    expect(AddPlanMembersRequestSchema.safeParse({ group_id: id(2) }).success).toBe(true);
    expect(
      AddPlanMembersRequestSchema.safeParse({ user_ids: [id(1)], group_id: id(2) }).success,
    ).toBe(true);
    expect(AddPlanMembersRequestSchema.safeParse({}).success).toBe(false);
    expect(AddPlanMembersRequestSchema.safeParse({ user_ids: [] }).success).toBe(false);
  });
});

describe('response schemas', () => {
  it('parses a people page', () => {
    const page = {
      data: [
        {
          user_id: id(1),
          display_name: 'Amina',
          avatar_url: null,
          shared_plan_count: 2,
          last_planned_at: '2026-05-01T10:00:00.000+00:00',
        },
      ],
      meta: { next_cursor: 'MjAyNi0wNS0wMVQxMDowMDowMC4wMDAwMDArMDA6MDB8MDE5OQ' },
    };
    expect(PersonPageSchema.safeParse(page).success).toBe(true);
  });

  it('refuses a person carrying an email it should never be sent', () => {
    const strictPerson = PersonPageSchema.shape.data.element.strict();
    expect(
      strictPerson.safeParse({
        user_id: id(1),
        display_name: 'Amina',
        avatar_url: null,
        shared_plan_count: 1,
        last_planned_at: '2026-05-01T10:00:00.000+00:00',
        email: 'amina@example.test',
      }).success,
    ).toBe(false);
  });

  it('parses a group page with members, and an empty group', () => {
    const group = (members: unknown[]) => ({
      id: id(10),
      name: 'The Boys',
      member_count: members.length,
      members,
      created_at: '2026-05-01T10:00:00.000+00:00',
      updated_at: '2026-05-01T10:00:00.000+00:00',
    });
    const member = {
      user_id: id(1),
      display_name: 'Amina',
      avatar_url: null,
      added_at: '2026-05-01T10:00:00.000+00:00',
    };

    expect(
      GroupPageSchema.safeParse({ data: [group([member]), group([])], meta: { next_cursor: null } })
        .success,
    ).toBe(true);
  });

  it('parses the add-to-plan outcome and an invitations page', () => {
    expect(
      AddedPlanMembersResourceSchema.safeParse({
        invited: [{ user_id: id(1), display_name: 'Amina' }],
        unchanged_user_ids: [id(2)],
      }).success,
    ).toBe(true);

    expect(
      PlanInvitationPageSchema.safeParse({
        data: [
          {
            plan_id: id(20),
            plan_title: 'Lisbon',
            owner_display_name: 'Denis',
            member_count: 3,
            invited_at: '2026-05-01T10:00:00.000+00:00',
          },
        ],
        meta: { next_cursor: null },
      }).success,
    ).toBe(true);
  });

  it("parses an organiser's pending-invitations page, and refuses an email in a row", () => {
    const row = {
      user_id: id(3),
      display_name: 'Amina',
      avatar_url: null,
      invited_at: '2026-05-01T10:00:00.000+00:00',
    };
    expect(
      PendingInvitationPageSchema.safeParse({ data: [row], meta: { next_cursor: null } }).success,
    ).toBe(true);
    expect(
      PendingInvitationPageSchema.shape.data.element
        .strict()
        .safeParse({ ...row, email: 'amina@example.test' }).success,
    ).toBe(false);
  });
});
