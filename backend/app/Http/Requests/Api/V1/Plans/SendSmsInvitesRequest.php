<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Plans;

use App\Domain\Shared\PhoneNumber;
use App\Http\Rules\ValidPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

final class SendSmsInvitesRequest extends FormRequest
{
    // A comment, not a class docblock: Scramble publishes a FormRequest's class docblock as the
    // schema's description (see InvitePlanMemberRequest).

    /** The most numbers one request may name. Each is a text message somebody receives. */
    public const MAX_PER_REQUEST = 10;

    /**
     * Each number must already be international (E.164, "+254712345678"); spaces, dots,
     * hyphens and brackets are tolerated and a leading 00 is read as +. A national number is a
     * 422: which country it belongs to is the client's to know, never guessed here.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone_numbers' => ['required', 'array', 'min:1', 'max:'.self::MAX_PER_REQUEST],
            'phone_numbers.*' => ['string', 'max:32', new ValidPhoneNumber],
        ];
    }

    /**
     * Only after validation. Normalised and de-duplicated, so the same number written two
     * ways is one text, not two.
     *
     * @return list<PhoneNumber>
     */
    public function phoneNumbers(): array
    {
        $input = $this->input('phone_numbers');
        $numbers = [];

        foreach (is_array($input) ? $input : [] as $value) {
            if (is_string($value)) {
                $number = PhoneNumber::fromString($value);
                $numbers[$number->toString()] = $number;
            }
        }

        return array_values($numbers);
    }
}
