import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

import { describe, expect, it } from 'vitest';

import { UserSchema } from './session';
import { AVATAR_UPLOAD_FIELD, AVATAR_UPLOAD_LIMITS } from './users';

/**
 * The type-level proof in users.ts pins the multipart part's NAME; it cannot see the size
 * limit, which the document publishes only as prose on the part. Read it back from the
 * committed openapi.json, the same way auth.test.ts checks value constraints.
 */
const spec = JSON.parse(readFileSync(resolve(__dirname, '../../openapi.json'), 'utf8')) as {
  components: {
    schemas: Record<
      string,
      { properties: Record<string, { format?: string; description?: string }>; required: string[] }
    >;
  };
};

describe('POST /me/avatar', () => {
  const body = spec.components.schemas['UploadAvatarRequest'];

  it('takes one required binary part, named as AVATAR_UPLOAD_FIELD says', () => {
    expect(Object.keys(body?.properties ?? {})).toEqual([AVATAR_UPLOAD_FIELD]);
    expect(body?.required).toEqual([AVATAR_UPLOAD_FIELD]);
    expect(body?.properties[AVATAR_UPLOAD_FIELD]?.format).toBe('binary');
  });

  it('publishes the size limit AVATAR_UPLOAD_LIMITS mirrors', () => {
    expect(body?.properties[AVATAR_UPLOAD_FIELD]?.description).toBe(
      `Maximum file size: ${AVATAR_UPLOAD_LIMITS.maxKilobytes} kilobytes.`,
    );
  });
});

describe('UserSchema.avatar_url', () => {
  const user = {
    id: '0199e2a0-7b1c-7000-8000-000000000001',
    email: 'ada@example.test',
    email_verified: true,
    has_password: true,
    display_name: 'Ada',
    timezone: 'UTC',
    locale: 'en',
  };

  it('accepts a URL, a path-only URL and null', () => {
    for (const avatar_url of [
      'https://cdn.example.test/avatars/a.jpg',
      '/storage/avatars/a.jpg',
      null,
    ]) {
      expect(UserSchema.safeParse({ ...user, avatar_url }).success).toBe(true);
    }
  });

  it('requires the key: the API always sends it', () => {
    expect(UserSchema.safeParse(user).success).toBe(false);
  });
});
