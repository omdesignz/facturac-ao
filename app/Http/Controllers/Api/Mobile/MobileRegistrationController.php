<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Actions\MobileRegistration;
use App\Http\Requests\StartMobileRegistrationRequest;
use App\Http\Requests\StoreMobileRegistrationRequest;
use App\Http\Requests\VerifyMobileRegistrationRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class MobileRegistrationController
{
    public function __construct(private readonly MobileRegistration $registration) {}

    public function start(StartMobileRegistrationRequest $request): JsonResponse
    {
        $challenge = $this->registration->sendCode($request->validated('email'));

        return response()->json(['data' => ['challenge' => $challenge]], Response::HTTP_ACCEPTED);
    }

    public function verify(VerifyMobileRegistrationRequest $request): JsonResponse
    {
        $ticket = $this->registration->verify($request->validated('email'), $request->validated('challenge'), $request->validated('code'));

        return response()->json(['data' => $ticket === null ? ['existing' => true] : ['ticket' => $ticket]]);
    }

    public function store(StoreMobileRegistrationRequest $request): JsonResponse
    {
        $this->registration->create($request->validated('ticket'), $request->safe()->except('ticket'));

        return response()->json(['data' => ['registered' => true]], Response::HTTP_CREATED);
    }
}
