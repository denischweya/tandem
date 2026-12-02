<?php

declare(strict_types=1);

use App\Domain\Shared\PhoneNumber;

it('keeps an E.164 number as it is', function (): void {
    expect(PhoneNumber::fromString('+254712345678')->toString())->toBe('+254712345678');
});

it('drops the punctuation people type and reads 00 as +', function (string $typed, string $expected): void {
    expect(PhoneNumber::fromString($typed)->toString())->toBe($expected);
})->with([
    'spaces' => ['  +254 712 345 678 ', '+254712345678'],
    'brackets and hyphens' => ['+1 (415) 555-2671', '+14155552671'],
    'dots' => ['+44.20.7946.0958', '+442079460958'],
    'international 00 prefix' => ['00254712345678', '+254712345678'],
]);

it('refuses anything that is not international', function (string $typed): void {
    expect(fn () => PhoneNumber::fromString($typed))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'a national number' => ['0712345678'],
    'no plus sign' => ['254712345678'],
    'a country code starting with zero' => ['+0712345678'],
    'too short' => ['+2547123'],
    'too long' => ['+2547123456789012'],
    'letters' => ['+2547CALLME'],
    'an extension' => ['+254712345678x12'],
    'two plus signs' => ['++254712345678'],
    'far too long to be a number' => [str_repeat('+254 712 345 678 ', 3)],
]);

it('masks everything but the country end and the last two digits', function (): void {
    expect(PhoneNumber::fromString('+254712345678')->masked())->toBe('+254*******78');
});

it('compares by value after normalising', function (): void {
    expect(PhoneNumber::fromString('+254 712 345 678')->equals(PhoneNumber::fromString('00254712345678')))->toBeTrue()
        ->and(PhoneNumber::fromString('+254712345678')->equals(PhoneNumber::fromString('+254712345679')))->toBeFalse();
});
