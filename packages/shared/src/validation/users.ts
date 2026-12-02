import { z } from 'zod';

import type { paths } from '../types/api';

import type { Expect, WireEquivalent } from './assignability';

/**
 * PATCH /me's request body. This is the one accessor in the repo where `NonNullable` is
 * load-bearing rather than uniform: the document gives this endpoint `requestBody?`, because
 * every field is optional and so an empty request is valid.
 */
type UpdateProfileBody = NonNullable<
  paths['/me']['patch']['requestBody']
>['content']['application/json'];

/**
 * Mirrors UpdateProfileRequest::rules(). All three fields are ['sometimes', 'required', …] -
 * a PATCH, so omitting a field leaves it unchanged, but sending it empty is a 422. That is
 * why each is `.min(1)` inside `.optional()`.
 *
 * `.trim()` goes ahead of every length check here, for the reason auth.ts's MIDDLEWARE note
 * records: TrimStrings transforms each field before `required` sees it, so '   ' is a 422
 * upstream, while Zod's `.min(1)` counts characters and accepted it. On display_name the trim
 * also mirrors prepareForValidation(), which trims that one field a second time.
 *
 * This docblock used to record an asymmetry with RegisterSchema.locale, which carried no
 * `.min(1)` because its upstream rule carries no `required`. There is none left to record:
 * ConvertEmptyStringsToNull reaches `locale: ""` before either rules() array does, so it was
 * always a 422 at both endpoints - see RegisterSchema's locale paragraph. The two schemas now
 * agree because the two endpoints always did.
 *
 * `email` and `email_verified` are absent deliberately, not forgotten - upstream records
 * that changing an address needs a re-verification flow no cycle has specified, and
 * verification state is never client-supplied. Adding either here would fail
 * `_UpdateProfileMatchesApi`, which is the intended outcome.
 */
export const UpdateProfileSchema = z.object({
  display_name: z.string().trim().min(1).max(80).optional(),
  timezone: z.string().trim().min(1).optional(),
  locale: z.string().trim().min(1).max(10).optional(),
});

export type _UpdateProfileMatchesApi = Expect<
  WireEquivalent<z.infer<typeof UpdateProfileSchema>, UpdateProfileBody>
>;

/**
 * POST /me/avatar's request body: multipart/form-data with ONE part. There is no Zod schema for
 * it - the part is a file, which a client builds as `FormData`, not as JSON - so what is shared
 * instead is the part's name and the limits UploadAvatarRequest enforces, for clients to prepare
 * an image the server will accept (crop to a square, downsize, re-encode) before sending it.
 *
 * DELETE /me/avatar takes no body. Both answer 200 with a UserResource (`UserSchema`).
 */
type UploadAvatarBody =
  paths['/me/avatar']['post']['requestBody']['content']['multipart/form-data'];

/** The multipart part name. Proved against the generated type below. */
export const AVATAR_UPLOAD_FIELD = 'avatar';

export type _AvatarUploadFieldMatchesApi = Expect<
  WireEquivalent<Record<typeof AVATAR_UPLOAD_FIELD, string>, UploadAvatarBody>
>;

/**
 * Mirrors UploadAvatarRequest's constants. The server decides the type from the file's bytes,
 * not from its name or declared content type. `maxKilobytes` is checked against openapi.json
 * by users.test.ts; the document does not publish the other two, so they are mirrored by hand.
 */
export const AVATAR_UPLOAD_LIMITS = {
  maxKilobytes: 2048,
  minDimension: 64,
  maxDimension: 2048,
  mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
} as const;

type SetPasswordBody = NonNullable<
  paths['/me/password']['post']['requestBody']
>['content']['application/json'];

/**
 * POST /me/password: the FIRST password of an account that has none (`has_password: false`).
 * The same length rule as `RegisterSchema` and `ResetPasswordSchema`. The API answers 409
 * (`code: password_already_set`) for an account that already has one.
 */
export const SetPasswordSchema = z.object({
  password: z.string().min(8),
});

export type _SetPasswordMatchesApi = Expect<
  WireEquivalent<z.infer<typeof SetPasswordSchema>, SetPasswordBody>
>;
