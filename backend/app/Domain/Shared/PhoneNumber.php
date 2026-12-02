<?php

declare(strict_types=1);

namespace App\Domain\Shared;

use InvalidArgumentException;

/**
 * A phone number in E.164: a plus sign, a country code that does not start with zero, and
 * eight to fifteen digits in all. That is the only spelling an SMS gateway accepts without
 * guessing a country, so nothing else is let in.
 *
 * Normalisation is limited to what cannot change which phone rings: the spaces, dots, hyphens
 * and brackets people type for readability are dropped, and the international `00` prefix is
 * read as `+`. A national number ("0712 345 678") is refused rather than guessed at - the
 * country is the client's to know (the phone's region, the contact's own country code), and a
 * wrong guess here would text a stranger.
 */
final class PhoneNumber
{
    private const PATTERN = '/^\+[1-9][0-9]{7,14}$/';

    /** Longer input is not a phone number however it is punctuated; refused before any regex runs. */
    private const MAX_INPUT_LENGTH = 32;

    private function __construct(private readonly string $value) {}

    public static function fromString(string $value): self
    {
        $trimmed = trim($value);

        if ($trimmed === '' || strlen($trimmed) > self::MAX_INPUT_LENGTH) {
            throw new InvalidArgumentException('Phone number is empty or too long.');
        }

        $compact = preg_replace('/[\s.\-()]+/', '', $trimmed) ?? '';

        if (str_starts_with($compact, '00')) {
            $compact = '+'.substr($compact, 2);
        }

        if (preg_match(self::PATTERN, $compact) !== 1) {
            throw new InvalidArgumentException('Phone number is not in international (E.164) format.');
        }

        return new self($compact);
    }

    public function toString(): string
    {
        return $this->value;
    }

    /** For logs: the country-code end and the last two digits, never the whole number. */
    public function masked(): string
    {
        return substr($this->value, 0, 4).str_repeat('*', strlen($this->value) - 6).substr($this->value, -2);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
