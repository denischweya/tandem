import { z } from 'zod';

import type { paths } from '../types/api';

import type { Equivalent, Expect, WireEquivalent } from './assignability';

/**
 * Hand-written parsers for the scheduling surface - device busy blocks, availability searches,
 * suggestion responses and the confirmed Plan event - proved against the generated contract the
 * same way plans.ts and chat.ts prove theirs. Read plans.ts's top docblock first: ACCESSORS,
 * DIRECTION, ENUM-VALUED FIELDS and TIMESTAMPS all apply here unchanged. This docblock records
 * only what is specific to scheduling.
 *
 * CROSS-FIELD RULES ARE REFINEMENTS, NOT SHAPES. SearchAvailabilityRequest takes EITHER `dates`
 * OR `date_from`+`date_to`, and EITHER `parts_of_day` OR `time_windows`. A JSON schema
 * `required` list cannot say "one of", so the contract publishes every one of those fields as
 * optional, and the proof compares that optional shape. The exclusivity lives in a
 * `.superRefine`, which narrows what parses without changing the inferred type - so the proof
 * still holds, and a client gets the 422 before the request leaves the device.
 *
 * WINDOW-RELATIVE RULES STAY SERVER-SIDE. "Every date between yesterday and a year ahead" and
 * "a sync window of at most 180 days" depend on the server's clock; checking them here against
 * the device's clock would disagree with the server near the boundary, which is worse than not
 * checking. The schemas below check only what is clock-free.
 *
 * NO SCHEMA FOR CANCELLING THE EVENT OR WITHDRAWING BUSY BLOCKS. `DELETE /plans/{plan}/event`
 * and `DELETE /me/busy-blocks` take no body and return 204 - chat.ts's "NO SCHEMA FOR DELETING"
 * reason. The withdrawal gets a type-only proof below instead, because its being bodyless is
 * the point: "withdraw" must never grow a payload that would make it a second, ambiguous sync.
 *
 * NOTHING HERE NAMES A MEMBER. Suggestions publish counts and tallies only, plus the viewer's
 * own response; there is no field from which a client could learn who else is busy or who
 * answered what, and these schemas, being strict proofs of the contract, would fail if one
 * were ever added upstream.
 */

type BusyScheduleShowBody =
  paths['/me/busy-blocks']['get']['responses'][200]['content']['application/json']['data'];
type BusyScheduleUpdateBody =
  paths['/me/busy-blocks']['put']['responses'][200]['content']['application/json']['data'];
type AvailabilitySearchCreatedBody =
  paths['/plans/{plan}/availability-searches']['post']['responses'][201]['content']['application/json']['data'];
type SuggestionListBody =
  paths['/plans/{plan}/suggestions']['get']['responses'][200]['content']['application/json'];
type SuggestionRespondedBody =
  paths['/plans/{plan}/suggestions/{suggestion}/response']['put']['responses'][200]['content']['application/json']['data'];
type ConfirmedPlanBody =
  paths['/plans/{plan}/suggestions/{suggestion}/confirm']['post']['responses'][200]['content']['application/json']['data'];

// `[number]` reaches an array's item type, as in chat.ts. ConfirmedPlanBody['event'] is
// nullable, so NonNullable reaches the PlanEventResource inside it.
type BusyBlockItem = BusyScheduleShowBody['blocks'][number];
type PlanEventBody = NonNullable<ConfirmedPlanBody['event']>;

/** Every timestamp this API returns, in the one format it returns them in - see plans.ts. */
const apiTimestamp = z.iso.datetime({ offset: true });

/**
 * An instant the API accepts on the way IN: SyncBusyBlocksRequest::INSTANT, character for
 * character. Always carries an offset (a naive local time is a 422), up to microseconds.
 */
const INSTANT = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/;
/** SearchAvailabilityRequest::TIME and ::END_TIME - quarter hours only; an end may be 24:00. */
const TIME = /^([01]\d|2[0-3]):(00|15|30|45)$/;
const END_TIME = /^(([01]\d|2[0-3]):(00|15|30|45)|24:00)$/;

const minutesOf = (time: string): number => {
  const [hours = '0', minutes = '0'] = time.split(':');
  return Number(hours) * 60 + Number(minutes);
};

/** Mirrors BusyBlockResource::toArray(). `source` is a bare string (ENUM-VALUED FIELDS). */
export const BusyBlockResourceSchema = z.object({
  id: z.uuid(),
  source: z.string(),
  start: apiTimestamp,
  end: apiTimestamp,
  tentative: z.boolean(),
});

export type _BusyBlockResourceAcceptsScheduleItem = Expect<
  WireEquivalent<BusyBlockItem, z.input<typeof BusyBlockResourceSchema>>
>;

/**
 * Mirrors BusyScheduleResource::toArray(). The three window fields are null until the first
 * sync - the state in which the availability engine counts this user as "unknown", never free.
 */
export const BusyScheduleResourceSchema = z.object({
  source: z.string(),
  window_start: apiTimestamp.nullable(),
  window_end: apiTimestamp.nullable(),
  synced_at: apiTimestamp.nullable(),
  blocks: z.array(BusyBlockResourceSchema),
});

export type _BusyScheduleResourceAcceptsShowResponse = Expect<
  WireEquivalent<BusyScheduleShowBody, z.input<typeof BusyScheduleResourceSchema>>
>;
export type _BusyScheduleResourceAcceptsUpdateResponse = Expect<
  WireEquivalent<BusyScheduleUpdateBody, z.input<typeof BusyScheduleResourceSchema>>
>;

/**
 * Mirrors AvailabilitySuggestionResource::toArray(). `viewer_response` is a bare string or null
 * (ENUM-VALUED FIELDS); its values are RespondToSuggestionRequestSchema's three.
 */
export const AvailabilitySuggestionResourceSchema = z.object({
  id: z.uuid(),
  search_id: z.uuid(),
  rank: z.number().int(),
  starts_at: apiTimestamp,
  ends_at: apiTimestamp,
  score: z.number().int(),
  member_count: z.number().int(),
  free_count: z.number().int(),
  maybe_count: z.number().int(),
  busy_count: z.number().int(),
  unknown_count: z.number().int(),
  responses: z.object({
    available: z.number().int(),
    maybe: z.number().int(),
    unavailable: z.number().int(),
  }),
  viewer_response: z.string().nullable(),
  is_confirmed: z.boolean(),
});

export type _AvailabilitySuggestionResourceAcceptsResponseUpdate = Expect<
  WireEquivalent<SuggestionRespondedBody, z.input<typeof AvailabilitySuggestionResourceSchema>>
>;

/** Mirrors the `{data: [...]}` body of GET /plans/{plan}/suggestions - not paginated. */
export const AvailabilitySuggestionListSchema = z.object({
  data: z.array(AvailabilitySuggestionResourceSchema),
});

export type _AvailabilitySuggestionListAcceptsListResponse = Expect<
  WireEquivalent<SuggestionListBody, z.input<typeof AvailabilitySuggestionListSchema>>
>;

/**
 * Mirrors AvailabilitySearchResource::toArray(): the RESOLVED request (a date range arrives
 * here expanded to its dates; parts of the day arrive as their clock windows) plus the ranked
 * suggestions. `dates` are the Plan-local calendar dates searched, in `timezone`.
 */
export const AvailabilitySearchResourceSchema = z.object({
  id: z.uuid(),
  plan_id: z.uuid(),
  duration_minutes: z.number().int(),
  timezone: z.string(),
  dates: z.array(z.string()),
  time_windows: z.array(z.object({ start: z.string(), end: z.string() })),
  member_count: z.number().int(),
  members_with_data: z.number().int(),
  created_at: apiTimestamp,
  suggestions: z.array(AvailabilitySuggestionResourceSchema),
});

export type _AvailabilitySearchResourceAcceptsCreateResponse = Expect<
  WireEquivalent<AvailabilitySearchCreatedBody, z.input<typeof AvailabilitySearchResourceSchema>>
>;

/**
 * Mirrors PlanEventResource::toArray() - the nullable `event` on every PlanResource. plans.ts's
 * PlanResourceSchema references it, and its proofs cover it recursively; this one names it
 * directly so the pairing gate in auth.test.ts sees it.
 */
export const PlanEventResourceSchema = z.object({
  id: z.uuid(),
  title: z.string(),
  starts_at: apiTimestamp,
  ends_at: apiTimestamp,
  timezone: z.string(),
  location: z.string().nullable(),
  suggestion_id: z.uuid().nullable(),
});

export type _PlanEventResourceAcceptsConfirmResponse = Expect<
  WireEquivalent<PlanEventBody, z.input<typeof PlanEventResourceSchema>>
>;

type SyncBusyBlocksBody = NonNullable<
  paths['/me/busy-blocks']['put']['requestBody']
>['content']['application/json'];
type SearchAvailabilityBody = NonNullable<
  paths['/plans/{plan}/availability-searches']['post']['requestBody']
>['content']['application/json'];
type RespondToSuggestionBody = NonNullable<
  paths['/plans/{plan}/suggestions/{suggestion}/response']['put']['requestBody']
>['content']['application/json'];
type ConfirmSuggestionBody = NonNullable<
  paths['/plans/{plan}/suggestions/{suggestion}/confirm']['post']['requestBody']
>['content']['application/json'];

/**
 * Mirrors SyncBusyBlocksRequest::rules() and its after() hook, minus the 180-day span (see
 * WINDOW-RELATIVE RULES). The upload REPLACES every stored block overlapping the window, so an
 * empty `blocks` is meaningful - "free for the whole window" - and is accepted. Intervals only:
 * there is no field for a title, a location or an attendee, by design.
 */
export const SyncBusyBlocksRequestSchema = z
  .object({
    window_start: z.string().regex(INSTANT),
    window_end: z.string().regex(INSTANT),
    blocks: z
      .array(
        z.object({
          start: z.string().regex(INSTANT),
          end: z.string().regex(INSTANT),
          tentative: z.boolean().optional(),
        }),
      )
      .max(1000),
  })
  .superRefine((body, ctx) => {
    if (Date.parse(body.window_end) <= Date.parse(body.window_start)) {
      ctx.addIssue({
        code: 'custom',
        path: ['window_end'],
        message: 'Must be after window_start.',
      });
    }
    body.blocks.forEach((block, index) => {
      if (Date.parse(block.end) <= Date.parse(block.start)) {
        ctx.addIssue({
          code: 'custom',
          path: ['blocks', index, 'end'],
          message: 'Must be after start.',
        });
      }
    });
  });

export type _SyncBusyBlocksMatchesApi = Expect<
  WireEquivalent<z.infer<typeof SyncBusyBlocksRequestSchema>, SyncBusyBlocksBody>
>;

/**
 * Mirrors SearchAvailabilityRequest::rules() and its after() hook, minus the clock-relative
 * date bounds (see WINDOW-RELATIVE RULES and CROSS-FIELD RULES). `timezone` is checked only
 * for presence: IANA validity is the server's IanaTimeZone rule, and the device's ICU data may
 * be older than the server's. Omitting both parts_of_day and time_windows means 08:00-22:00.
 */
export const SearchAvailabilityRequestSchema = z
  .object({
    duration_minutes: z.number().int().min(15).max(720).multipleOf(15),
    timezone: z.string().trim().min(1).optional(),
    dates: z.array(z.iso.date()).min(1).max(31).optional(),
    date_from: z.iso.date().optional(),
    date_to: z.iso.date().optional(),
    parts_of_day: z
      .array(z.enum(['morning', 'afternoon', 'evening', 'all_day']))
      .min(1)
      .optional(),
    time_windows: z
      .array(z.object({ start: z.string().regex(TIME), end: z.string().regex(END_TIME) }))
      .min(1)
      .max(6)
      .optional(),
    limit: z.number().int().min(1).max(20).optional(),
  })
  .superRefine((body, ctx) => {
    const ranged = body.date_from !== undefined || body.date_to !== undefined;

    if (body.dates === undefined && !ranged) {
      ctx.addIssue({ code: 'custom', path: ['dates'], message: 'Give dates or a date range.' });
    }
    if (body.dates !== undefined && ranged) {
      ctx.addIssue({
        code: 'custom',
        path: ['dates'],
        message: 'Give dates or a date range, not both.',
      });
    }
    if (body.dates !== undefined && new Set(body.dates).size !== body.dates.length) {
      ctx.addIssue({ code: 'custom', path: ['dates'], message: 'Dates must be distinct.' });
    }
    if (ranged) {
      if (body.date_from === undefined || body.date_to === undefined) {
        ctx.addIssue({
          code: 'custom',
          path: [body.date_from === undefined ? 'date_from' : 'date_to'],
          message: 'A date range needs both ends.',
        });
      } else {
        const days = (Date.parse(body.date_to) - Date.parse(body.date_from)) / 86_400_000;
        if (days < 0 || days > 30) {
          ctx.addIssue({
            code: 'custom',
            path: ['date_to'],
            message: 'A date range runs forwards and covers at most 31 days.',
          });
        }
      }
    }
    if (body.parts_of_day !== undefined && body.time_windows !== undefined) {
      ctx.addIssue({
        code: 'custom',
        path: ['parts_of_day'],
        message: 'Give parts of the day or time windows, not both.',
      });
    }
    body.time_windows?.forEach((window, index) => {
      if (minutesOf(window.end) <= minutesOf(window.start)) {
        ctx.addIssue({
          code: 'custom',
          path: ['time_windows', index, 'end'],
          message: 'Must be after start.',
        });
      }
    });
  });

export type _SearchAvailabilityMatchesApi = Expect<
  WireEquivalent<z.infer<typeof SearchAvailabilityRequestSchema>, SearchAvailabilityBody>
>;

/** Mirrors RespondToSuggestionRequest::rules(). Re-sending overwrites the earlier answer. */
export const RespondToSuggestionRequestSchema = z.object({
  response: z.enum(['available', 'maybe', 'unavailable']),
});

export type _RespondToSuggestionMatchesApi = Expect<
  WireEquivalent<z.infer<typeof RespondToSuggestionRequestSchema>, RespondToSuggestionBody>
>;

/**
 * Mirrors ConfirmSuggestionRequest::rules(). The three states mean different things on a
 * reschedule: omitted keeps the event's current location, `null` clears it, a string replaces
 * it. The server trims, and turns a blank string into null.
 */
export const ConfirmSuggestionRequestSchema = z.object({
  location: z.string().trim().max(255).nullable().optional(),
});

export type _ConfirmSuggestionMatchesApi = Expect<
  WireEquivalent<z.infer<typeof ConfirmSuggestionRequestSchema>, ConfirmSuggestionBody>
>;

/**
 * DELETE /me/busy-blocks - withdraw every synced device block and the synced window, so the
 * caller counts as "unknown" (never free) until their next sync. No request body, and a 204
 * with no content; both halves are pinned here so either changing upstream fails the build.
 */
type WithdrawBusyBlocksOperation = paths['/me/busy-blocks']['delete'];

export type _WithdrawBusyBlocksTakesNoBody = Expect<
  Equivalent<WithdrawBusyBlocksOperation['requestBody'], undefined>
>;
export type _WithdrawBusyBlocksAnswersNoContent = Expect<
  Equivalent<WithdrawBusyBlocksOperation['responses'][204]['content'], undefined>
>;
