import { readFile } from 'node:fs/promises';

import { describe, expect, it } from 'vitest';
import { z } from 'zod';

import {
  OAUTH_ERROR_CODES,
  OAuthErrorSchema,
  OAuthIdentityListSchema,
  OAuthProviderSchema,
  OAuthSignInRequestSchema,
} from './oauth';
import { SessionSchema } from './session';

/**
 * Rule boundaries only, as in auth.test.ts: the Expect<...> assertions in oauth.ts already prove
 * the shapes agree with the contract.
 */

describe('OAuthProviderSchema', () => {
  it('accepts apple and google and nothing else', () => {
    expect(OAuthProviderSchema.safeParse('apple').success).toBe(true);
    expect(OAuthProviderSchema.safeParse('google').success).toBe(true);
    expect(OAuthProviderSchema.safeParse('facebook').success).toBe(false);
    expect(OAuthProviderSchema.safeParse('Apple').success).toBe(false);
  });
});

describe('OAuthSignInRequestSchema', () => {
  it('requires a non-empty id_token of at most 8192 characters', () => {
    expect(OAuthSignInRequestSchema.safeParse({}).success).toBe(false);
    expect(OAuthSignInRequestSchema.safeParse({ id_token: '   ' }).success).toBe(false);
    expect(OAuthSignInRequestSchema.safeParse({ id_token: 'a'.repeat(8192) }).success).toBe(true);
    expect(OAuthSignInRequestSchema.safeParse({ id_token: 'a'.repeat(8193) }).success).toBe(false);
  });

  it("accepts Apple's withheld name as null, and caps a given name at 80", () => {
    expect(
      OAuthSignInRequestSchema.safeParse({ id_token: 't', given_name: null, family_name: null })
        .success,
    ).toBe(true);
    expect(
      OAuthSignInRequestSchema.safeParse({ id_token: 't', given_name: 'a'.repeat(81) }).success,
    ).toBe(false);
  });

  it('refuses an empty nonce and an unknown platform', () => {
    expect(OAuthSignInRequestSchema.safeParse({ id_token: 't', nonce: '' }).success).toBe(false);
    expect(OAuthSignInRequestSchema.safeParse({ id_token: 't', platform: 'symbian' }).success).toBe(
      false,
    );
  });

  it('parses a full Apple first sign-in body', () => {
    const parsed = OAuthSignInRequestSchema.parse({
      id_token: 'header.payload.signature',
      nonce: 'raw-nonce',
      given_name: ' Ada ',
      family_name: 'Lovelace',
      timezone: 'Europe/London',
      locale: 'en-GB',
      install_id: 'install-1',
      platform: 'ios',
      authorization_code: 'one-time-code',
    });

    expect(parsed.given_name).toBe('Ada');
    expect(parsed.authorization_code).toBe('one-time-code');
  });

  it("bounds Apple's authorization code", () => {
    const body = (code: string) =>
      OAuthSignInRequestSchema.safeParse({ id_token: 't', authorization_code: code });
    expect(body('a'.repeat(2048)).success).toBe(true);
    expect(body('a'.repeat(2049)).success).toBe(false);
    expect(body('').success).toBe(false);
  });
});

describe('the OAuth responses', () => {
  it('parses a sign-in success with the login SessionSchema', () => {
    expect(
      SessionSchema.safeParse({
        access_token: '1|abc',
        access_token_expires_at: '2026-11-27T12:15:00.000+00:00',
        refresh_token: 'f'.repeat(64),
        refresh_token_expires_at: '2026-12-27T12:00:00.000+00:00',
        user: {
          id: '0195c2a0-0000-7000-8000-000000000000',
          email: 'x7k2p9qz4m@privaterelay.appleid.com',
          email_verified: true,
          has_password: false,
          display_name: 'Ada Lovelace',
          avatar_url: null,
          timezone: 'UTC',
          locale: 'en',
        },
      }).success,
    ).toBe(true);
  });

  it('parses an identity list and refuses an unknown provider', () => {
    const item = {
      provider: 'google',
      email: 'ada@gmail.test',
      linked_at: '2026-11-27T12:00:00.000+00:00',
      can_unlink: false,
    };

    expect(OAuthIdentityListSchema.safeParse({ data: [item] }).success).toBe(true);
    expect(OAuthIdentityListSchema.safeParse({ data: [{ ...item, email: null }] }).success).toBe(
      true,
    );
    expect(
      OAuthIdentityListSchema.safeParse({ data: [{ ...item, provider: 'facebook' }] }).success,
    ).toBe(false);
  });

  it('parses every refusal body, including a code this package does not know yet', () => {
    for (const code of OAUTH_ERROR_CODES) {
      expect(OAuthErrorSchema.safeParse({ message: 'm', code }).success).toBe(true);
    }

    expect(OAuthErrorSchema.safeParse({ message: 'm', code: 'oauth_new_reason' }).success).toBe(
      true,
    );
    expect(OAuthErrorSchema.safeParse({ message: 'm' }).success).toBe(false);
  });
});

describe("the OAuth contract's own constraints", () => {
  // auth.test.ts's argument: openapi-typescript erases maxLength and format, so these are read
  // back out of openapi.json. Kept in this file rather than added to auth.test.ts's table, so the
  // OAuth surface stays one reviewable diff.
  const Document = z.object({
    components: z.object({
      schemas: z.record(
        z.string(),
        z.object({
          properties: z.record(
            z.string(),
            z.object({
              maxLength: z.number().optional(),
              format: z.string().optional(),
              enum: z.array(z.string()).optional(),
            }),
          ),
        }),
      ),
    }),
  });

  const ENCODED: ReadonlyArray<
    readonly [string, string, { maxLength?: number; format?: string; enum?: readonly string[] }]
  > = [
    ['OAuthSignInRequest', 'id_token', { maxLength: 8192 }],
    ['OAuthSignInRequest', 'nonce', { maxLength: 255 }],
    ['OAuthSignInRequest', 'given_name', { maxLength: 80 }],
    ['OAuthSignInRequest', 'family_name', { maxLength: 80 }],
    ['OAuthSignInRequest', 'locale', { maxLength: 10 }],
    ['OAuthSignInRequest', 'install_id', { maxLength: 255 }],
    ['OAuthSignInRequest', 'platform', { enum: ['ios', 'android', 'web'] }],
    ['OAuthIdentityResource', 'linked_at', { format: 'date-time' }],
  ];

  it('still states every length, format and enum the OAuth schemas encode', async () => {
    const raw = await readFile(new URL('../../openapi.json', import.meta.url), 'utf8');
    const document = Document.parse(JSON.parse(raw));

    for (const [schema, field, constraints] of ENCODED) {
      const property = document.components.schemas[schema]?.properties[field];

      expect(property, `${schema}.${field} is missing from openapi.json`).toBeDefined();
      expect(property, `${schema}.${field}`).toMatchObject(constraints);
    }
  });
});
