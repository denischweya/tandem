<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Application\Auth\DeviceDescriptor;
use App\Application\Auth\Register;
use App\Domain\Shared\TimeZoneId;
use App\Domain\Users\DisplayName;
use App\Domain\Users\Email;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Resources\Api\V1\SessionResource;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

final class RegisterController
{
    // throttle:auth-register is route middleware, which Scramble does not read for responses
    // - so the 429 the feature suite asserts was missing from the contract.
    #[Response(status: 429, description: 'Too many registrations from this IP address: 5 per hour. Carries Retry-After.', type: 'array{message: string}')]
    public function __invoke(RegisterRequest $request, Register $register): JsonResponse
    {
        $installId = $request->string('install_id')->toString();
        $password = $request->input('password');

        $session = $register->execute(
            Email::fromString($request->string('email')->toString()),
            DisplayName::fromString($request->string('display_name')->toString()),
            TimeZoneId::fromString($request->string('timezone')->toString()),
            $request->string('locale', 'en')->toString(),
            is_string($password) ? $password : null,
            $installId === '' ? null : new DeviceDescriptor($installId, $request->string('platform', 'web')->toString()),
        );

        return SessionResource::make($session)->response()->setStatusCode(201);
    }
}
