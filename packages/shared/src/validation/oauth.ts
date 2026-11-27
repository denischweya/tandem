import { z } from 'zod';

import type { paths } from '../types/api';

import type { Assignable, Expect, WireEquivalent } from './assignability';
import { SessionSchema } from './session';

/**
 * Sign in with Google / Apple (ADR 0008): POST /auth/oauth/{provider}, GET /me/identities and
 * DELETE /me/identities/{provider}. Its own file, so the OAuth surface is one diff to review and
 * merges cleanly beside other features' schemas.
 *
 * ACCESSORS, read off src/types/api.ts after `npm run sync`, through `paths` for the reason
 * auth.ts gives: that form also pins the URL, the method and the media type.
 *
 *   POST /auth/oauth/{provider}       requestBody -> OAuthSignInRequest
 *                                     200 data    -> SessionResource (SessionSchema, session.ts)
 *                                     409/503     -> { message, code }
 *   GET /me/identities                200         -> { data: OAuthIdentityResource[] }
 *   DELETE /me/identities/{provider}  409         -> { message, code }
 *
 * `{provider}` is a plain string in the contract, deliberately: the API never publishes a native
 * enum (spec §16.2), so the two accepted values live here as OAuthProviderSchema, and the
 * identity resource's `provider` is likewise published as `string`.
 */

/** The providers POST /auth/oauth/{provider} accepts. Anything else is a 404. */
export const OAuthProviderSchema = z.enum(['apple', 'google']);

export type OAuthProvider = z.infer<typeof OAuthProviderSchema>;

// The path parameter is a bare string upstream; the enum must at least fit inside it, on both
// routes that take one.
type SignInPathProvider = paths['/auth/oauth/{provider}']['post']['parameters']['path']['provider'];
type UnlinkPathProvider =
  paths['/me/identities/{provider}']['delete']['parameters']['path']['provider'];
export type _OAuthProviderFitsTheSignInPath = Expect<
  Assignable<z.infer<typeof OAuthProviderSchema>, SignInPathProvider>
>;
export type _OAuthProviderFitsTheUnlinkPath = Expect<
  Assignable<z.infer<typeof OAuthProviderSchema>, UnlinkPathProvider>
>;

type OAuthSignInBody = NonNullable<
  paths['/auth/oauth/{provider}']['post']['requestBody']
>['content']['application/json'];

/**
 * Mirrors OAuthSignInRequest::rules().
 *
 * `nonce` is the RAW nonce: the client hands the provider its SHA-256 (Apple) and keeps the raw
 * value to send here. The API requires it for Apple and treats it as optional for Google - a
 * per-provider rule upstream enforces in its verifier, not in rules(), so it is not mirrored.
 *
 * `given_name`/`family_name` are Apple's first-authorization name, which Apple gives the app
 * once and never puts in the token. Nullable because Apple reports a withheld name as null.
 * Trimmed for the TrimStrings reason auth.ts records; an all-blank name is null upstream after
 * ConvertEmptyStringsToNull, and `.nullable()` accepts it here, so the two agree.
 *
 * `timezone`, `locale`, `install_id` and `platform` are LoginSchema's and RegisterSchema's own
 * shapes, for their own reasons.
 */
export const OAuthSignInRequestSchema = z.object({
  id_token: z.string().trim().min(1).max(8192),
  nonce: z.string().trim().min(1).max(255).optional(),
  given_name: z.string().trim().max(80).nullable().optional(),
  family_name: z.string().trim().max(80).nullable().optional(),
  timezone: z.string().trim().min(1).optional(),
  locale: z.string().trim().min(1).max(10).optional(),
  install_id: z.string().trim().min(1).max(255).optional(),
  platform: z.enum(['ios', 'android', 'web']).optional(),
  authorization_code: z.string().trim().min(1).max(2048).optional(),
});

export type _OAuthSignInMatchesApi = Expect<
  WireEquivalent<z.infer<typeof OAuthSignInRequestSchema>, OAuthSignInBody>
>;

type OAuthSignInResponseSession =
  paths['/auth/oauth/{provider}']['post']['responses'][200]['content']['application/json']['data'];

/** The success body is POST /auth/login's exactly, so it parses with the same SessionSchema. */
export type _SessionAcceptsOAuthSignInResponse = Expect<
  WireEquivalent<OAuthSignInResponseSession, z.input<typeof SessionSchema>>
>;

type IdentityListBody =
  paths['/me/identities']['get']['responses'][200]['content']['application/json'];

/**
 * One linked provider. `provider` parses through OAuthProviderSchema on the input side's
 * superset (`string`) so a provider added upstream before this package learns it fails loudly
 * here instead of reaching a client as an unknown value.
 */
export const OAuthIdentityResourceSchema = z.object({
  provider: z.string().pipe(OAuthProviderSchema),
  email: z.string().nullable(),
  linked_at: z.iso.datetime({ offset: true }),
  can_unlink: z.boolean(),
});

export const OAuthIdentityListSchema = z.object({
  data: z.array(OAuthIdentityResourceSchema),
});

export type _OAuthIdentityListAcceptsListResponse = Expect<
  WireEquivalent<IdentityListBody, z.input<typeof OAuthIdentityListSchema>>
>;
export type _OAuthIdentityResourceAcceptsListItem = Expect<
  WireEquivalent<IdentityListBody['data'][number], z.input<typeof OAuthIdentityResourceSchema>>
>;

/**
 * The machine-readable codes the OAuth refusals carry beside their message. A client branches
 * on these, never on the prose. `oauth_token_invalid` arrives on a 401, the two email codes and
 * `oauth_account_unavailable` on a 409 (except `oauth_email_missing`, a 422),
 * `oauth_provider_unavailable` on a 503, and `oauth_last_sign_in_method` on the unlink 409.
 */
export const OAUTH_ERROR_CODES = [
  'oauth_token_invalid',
  'oauth_email_unverified',
  'oauth_account_unavailable',
  'oauth_email_missing',
  'oauth_provider_unavailable',
  'oauth_last_sign_in_method',
] as const;

export type OAuthErrorCode = (typeof OAUTH_ERROR_CODES)[number];

/**
 * `{ message, code }`. `code` is a plain string on the wire (Scramble publishes no enum for it);
 * compare it against OAUTH_ERROR_CODES rather than narrowing it here, so an unknown future code
 * still parses and falls back to the message.
 */
export const OAuthErrorSchema = z.object({
  message: z.string(),
  code: z.string(),
});

type SignInConflictBody =
  paths['/auth/oauth/{provider}']['post']['responses'][409]['content']['application/json'];
type SignInUnavailableBody =
  paths['/auth/oauth/{provider}']['post']['responses'][503]['content']['application/json'];
type UnlinkConflictBody =
  paths['/me/identities/{provider}']['delete']['responses'][409]['content']['application/json'];

export type _OAuthErrorAcceptsSignInConflict = Expect<
  WireEquivalent<SignInConflictBody, z.input<typeof OAuthErrorSchema>>
>;
export type _OAuthErrorAcceptsSignInUnavailable = Expect<
  WireEquivalent<SignInUnavailableBody, z.input<typeof OAuthErrorSchema>>
>;
export type _OAuthErrorAcceptsUnlinkConflict = Expect<
  WireEquivalent<UnlinkConflictBody, z.input<typeof OAuthErrorSchema>>
>;
