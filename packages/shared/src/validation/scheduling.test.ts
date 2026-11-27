import { describe, expect, it } from 'vitest';

import { PlanResourceSchema } from './plans';
import {
  AvailabilitySearchResourceSchema,
  AvailabilitySuggestionListSchema,
  BusyScheduleResourceSchema,
  ConfirmSuggestionRequestSchema,
  RespondToSuggestionRequestSchema,
  SearchAvailabilityRequestSchema,
  SyncBusyBlocksRequestSchema,
} from './scheduling';

/**
 * One case per RULE boundary, as in plans.test.ts and chat.test.ts: the Expect<...> assertions
 * in scheduling.ts prove the SHAPES; these prove the lengths, ranges, enums and the cross-field
 * refinements that no type can express.
 */

const instant = (hour: number): string => `2026-12-05T${String(hour).padStart(2, '0')}:00:00Z`;

describe('SyncBusyBlocksRequestSchema', () => {
  const body = (blocks: unknown[]) => ({
    window_start: instant(0),
    window_end: instant(23),
    blocks,
  });

  it('accepts an empty upload - "free for the whole window"', () => {
    expect(SyncBusyBlocksRequestSchema.safeParse(body([])).success).toBe(true);
  });

  it('accepts offsets and fractional seconds, and rejects a naive local time', () => {
    const ok = body([
      { start: '2026-12-05T18:00:00.123456+03:00', end: '2026-12-05T20:00:00+03:00' },
    ]);
    expect(SyncBusyBlocksRequestSchema.safeParse(ok).success).toBe(true);
    expect(
      SyncBusyBlocksRequestSchema.safeParse({ ...body([]), window_start: '2026-12-05T00:00:00' })
        .success,
    ).toBe(false);
  });

  it('rejects a window or a block that does not run forwards', () => {
    expect(
      SyncBusyBlocksRequestSchema.safeParse({ ...body([]), window_end: instant(0) }).success,
    ).toBe(false);
    const backwards = SyncBusyBlocksRequestSchema.safeParse(
      body([{ start: instant(20), end: instant(18) }]),
    );
    expect(backwards.success).toBe(false);
    expect(backwards.error?.issues[0]?.path).toEqual(['blocks', 0, 'end']);
  });

  it('caps an upload at 1000 blocks', () => {
    const block = { start: instant(18), end: instant(20), tentative: true };
    expect(SyncBusyBlocksRequestSchema.safeParse(body(Array(1000).fill(block))).success).toBe(true);
    expect(SyncBusyBlocksRequestSchema.safeParse(body(Array(1001).fill(block))).success).toBe(
      false,
    );
  });
});

describe('SearchAvailabilityRequestSchema', () => {
  const parse = (body: Record<string, unknown>) =>
    SearchAvailabilityRequestSchema.safeParse({ duration_minutes: 60, ...body }).success;

  it('takes durations of 15 to 720 minutes in quarter hours', () => {
    for (const duration_minutes of [15, 90, 720]) {
      expect(parse({ duration_minutes, dates: ['2026-12-05'] })).toBe(true);
    }
    for (const duration_minutes of [0, 10, 50, 735, 60.5]) {
      expect(parse({ duration_minutes, dates: ['2026-12-05'] })).toBe(false);
    }
  });

  it('needs dates or a range, never both and never neither', () => {
    expect(parse({})).toBe(false);
    expect(parse({ date_from: '2026-12-05', date_to: '2026-12-07' })).toBe(true);
    expect(parse({ dates: ['2026-12-05'], date_from: '2026-12-05', date_to: '2026-12-07' })).toBe(
      false,
    );
    expect(parse({ date_from: '2026-12-05' })).toBe(false);
  });

  it('bounds a range to 31 forward days and a list to 31 distinct dates', () => {
    expect(parse({ date_from: '2026-12-01', date_to: '2026-12-31' })).toBe(true);
    expect(parse({ date_from: '2026-12-01', date_to: '2027-01-01' })).toBe(false);
    expect(parse({ date_from: '2026-12-07', date_to: '2026-12-05' })).toBe(false);
    expect(parse({ dates: ['2026-12-05', '2026-12-05'] })).toBe(false);
    const days = Array.from({ length: 32 }, (_, i) => `2027-01-${String(i + 1).padStart(2, '0')}`);
    expect(parse({ dates: days.slice(0, 31) })).toBe(true);
    expect(parse({ dates: ['2026-12-01', ...days.slice(0, 31)] })).toBe(false);
  });

  it('takes parts of the day or quarter-hour windows, not both', () => {
    const dates = ['2026-12-05'];
    expect(parse({ dates, parts_of_day: ['evening', 'all_day'] })).toBe(true);
    expect(parse({ dates, parts_of_day: ['brunch'] })).toBe(false);
    expect(parse({ dates, time_windows: [{ start: '17:00', end: '24:00' }] })).toBe(true);
    expect(parse({ dates, time_windows: [{ start: '17:10', end: '22:00' }] })).toBe(false);
    expect(parse({ dates, time_windows: [{ start: '22:00', end: '17:00' }] })).toBe(false);
    expect(
      parse({ dates, parts_of_day: ['evening'], time_windows: [{ start: '17:00', end: '22:00' }] }),
    ).toBe(false);
  });

  it('limits the suggestion count to 1-20', () => {
    expect(parse({ dates: ['2026-12-05'], limit: 20 })).toBe(true);
    expect(parse({ dates: ['2026-12-05'], limit: 21 })).toBe(false);
  });
});

describe('RespondToSuggestionRequestSchema and ConfirmSuggestionRequestSchema', () => {
  it('accepts the three answers only', () => {
    for (const response of ['available', 'maybe', 'unavailable']) {
      expect(RespondToSuggestionRequestSchema.safeParse({ response }).success).toBe(true);
    }
    expect(RespondToSuggestionRequestSchema.safeParse({ response: 'yes' }).success).toBe(false);
  });

  it('keeps omitted, null and a trimmed location distinct', () => {
    expect(ConfirmSuggestionRequestSchema.parse({})).toEqual({});
    expect(ConfirmSuggestionRequestSchema.parse({ location: null })).toEqual({ location: null });
    expect(ConfirmSuggestionRequestSchema.parse({ location: '  Home ' })).toEqual({
      location: 'Home',
    });
    expect(ConfirmSuggestionRequestSchema.safeParse({ location: 'a'.repeat(256) }).success).toBe(
      false,
    );
  });
});

const suggestion = {
  id: '0199e2a0-7b1c-7000-8000-000000000010',
  search_id: '0199e2a0-7b1c-7000-8000-000000000011',
  rank: 1,
  starts_at: '2026-12-05T17:00:00.000+00:00',
  ends_at: '2026-12-05T18:00:00.000+00:00',
  score: 75,
  member_count: 3,
  free_count: 2,
  maybe_count: 0,
  busy_count: 0,
  unknown_count: 1,
  responses: { available: 1, maybe: 0, unavailable: 0 },
  viewer_response: 'available',
  is_confirmed: false,
};

describe('resource schemas', () => {
  it('parses a busy schedule before and after the first sync', () => {
    expect(
      BusyScheduleResourceSchema.safeParse({
        source: 'device',
        window_start: null,
        window_end: null,
        synced_at: null,
        blocks: [],
      }).success,
    ).toBe(true);
    expect(
      BusyScheduleResourceSchema.safeParse({
        source: 'device',
        window_start: '2026-12-05T00:00:00.000+00:00',
        window_end: '2026-12-12T00:00:00.000+00:00',
        synced_at: '2026-11-27T09:00:00.000+00:00',
        blocks: [
          {
            id: '0199e2a0-7b1c-7000-8000-000000000020',
            source: 'device',
            start: '2026-12-05T18:00:00.000+00:00',
            end: '2026-12-05T20:00:00.000+00:00',
            tentative: false,
          },
        ],
      }).success,
    ).toBe(true);
  });

  it('parses a search and a suggestion list', () => {
    expect(
      AvailabilitySearchResourceSchema.safeParse({
        id: '0199e2a0-7b1c-7000-8000-000000000011',
        plan_id: '0199e2a0-7b1c-7000-8000-000000000001',
        duration_minutes: 60,
        timezone: 'Europe/London',
        dates: ['2026-12-05'],
        time_windows: [{ start: '17:00', end: '22:00' }],
        member_count: 3,
        members_with_data: 2,
        created_at: '2026-11-27T09:00:00.000+00:00',
        suggestions: [suggestion],
      }).success,
    ).toBe(true);
    expect(AvailabilitySuggestionListSchema.safeParse({ data: [suggestion] }).success).toBe(true);
  });

  it('parses a Plan with and without a confirmed event', () => {
    const plan = {
      id: '0199e2a0-7b1c-7000-8000-000000000001',
      title: 'Friday dinner',
      description: null,
      status: 'active',
      visibility: 'private',
      timezone: 'Europe/London',
      owner_id: '0199e2a0-7b1c-7000-8000-000000000002',
      member_count: 3,
      viewer_role: 'owner',
      archived_at: null,
      created_at: '2026-11-27T09:00:00.000+00:00',
      updated_at: '2026-11-27T09:00:00.000+00:00',
      event: null,
    };
    expect(PlanResourceSchema.safeParse(plan).success).toBe(true);
    expect(
      PlanResourceSchema.safeParse({
        ...plan,
        event: {
          id: '0199e2a0-7b1c-7000-8000-000000000030',
          title: 'Friday dinner',
          starts_at: '2026-12-05T17:00:00.000+00:00',
          ends_at: '2026-12-05T18:00:00.000+00:00',
          timezone: 'Europe/London',
          location: null,
          suggestion_id: null,
        },
      }).success,
    ).toBe(true);
    // The key is always present: an omitted `event` is a contract break, not "no event".
    const withoutEvent: Record<string, unknown> = { ...plan };
    delete withoutEvent.event;
    expect(PlanResourceSchema.safeParse(withoutEvent).success).toBe(false);
  });
});
