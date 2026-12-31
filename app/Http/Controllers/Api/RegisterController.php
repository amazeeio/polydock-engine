<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureRegistrationToken;
use App\Models\PolydockAppInstance;
use App\Models\UserRemoteRegistration;
use App\Rules\BannedEmail;
use App\Support\SensitiveDataRedactor;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class RegisterController extends Controller
{
    /**
     * Process Registration
     *
     * Store a newly created resource in storage.
     *
     * @tags Registration
     *
     * @bodyParam email string required The email address of the user. Example: demo.user@example.com
     */
    public function processRegister(Request $request): JsonResponse
    {
        Log::info('Processing register request', ['request' => SensitiveDataRedactor::redact($request->all())]);

        $validator = Validator::make($request->all(), [
            'email' => ['required', 'email', new BannedEmail],
        ]);

        if ($validator->fails()) {
            Log::warning('Registration request blocked by validation', [
                'email' => $request->input('email'),
                'errors' => $validator->errors()->toArray(),
            ]);

            return response()->json([
                'status' => UserRemoteRegistrationStatusEnum::FAILED->value,
                'message' => $validator->errors()->first('email'),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $token = $request->attributes->get(EnsureRegistrationToken::TOKEN_ATTRIBUTE);
        $token = $token instanceof PersonalAccessToken ? $token : null;

        try {
            $registration = UserRemoteRegistration::create([
                'email' => $request->input('email'),
                'request_data' => $request->all(),
                'status' => UserRemoteRegistrationStatusEnum::PENDING,
                'source' => $token instanceof PersonalAccessToken ? Str::limit('api: '.$token->name, 250) : 'api',
                'api_token_id' => $token?->id,
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]);
        } catch (Exception $e) {
            Log::error('Error creating user remote registration', ['error' => $e->getMessage()]);

            return response()->json([
                'status' => UserRemoteRegistrationStatusEnum::FAILED->value,
                'message' => $e->getMessage(),
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        Log::info('User remote registration created', ['registration' => SensitiveDataRedactor::redact($registration->toArray())]);

        return response()->json([
            'status' => UserRemoteRegistrationStatusEnum::PENDING->value,
            'message' => 'Registration pending',
            'id' => $registration->uuid,
        ], Response::HTTP_ACCEPTED);
    }

    /**
     * Show Registration Status
     *
     * Display the specified resource.
     *
     * @tags Registration
     *
     * @unauthenticated
     *
     * @urlParam uuid string required The UUID of the registration to check. Example: abcd-1234-efgh-5678-ijkl
     */
    public function showRegister(string $uuid): JsonResponse
    {
        try {
            $registration = UserRemoteRegistration::where('uuid', $uuid)->firstOrFail();
            Log::info('Showing user remote registration', ['registration' => SensitiveDataRedactor::redact($registration->toArray())]);
            $responseResultData = $registration->result_data ?? [];

            if ($registration->appInstance) {
                $appInstance = $registration->appInstance;
                if (
                    in_array($appInstance->status, PolydockAppInstance::$failedStatuses)
                    && $registration->status != UserRemoteRegistrationStatusEnum::FAILED
                ) {
                    $registration->status = UserRemoteRegistrationStatusEnum::FAILED;
                    $registration->setResultValue('message', 'Failed to process registration.');
                    $registration->setResultValue('message_detail', 'An unexpected error occurred.');
                    $registration->setResultValue('result_type', 'registration_failed');
                    $registration->save();
                }

                if ($appInstance->getKeyValue('lagoon-project-id')) {
                    $responseResultData['lagoon_project_id'] = $appInstance->getKeyValue('lagoon-project-id');
                }

                if ($appInstance->getKeyValue('lagoon-deploy-branch')) {
                    $responseResultData['lagoon_deploy_branch'] = $appInstance->getKeyValue('lagoon-deploy-branch');
                }

                if ($appInstance->getKeyValue('lagoon-project-name')) {
                    $responseResultData['lagoon_project_name'] = $appInstance->getKeyValue('lagoon-project-name');
                }
            }

            return response()->json([
                'status' => $registration->status->value,
                'email' => $registration->email,
                'result_data' => $responseResultData,
                'created_at' => $registration->created_at,
                'updated_at' => $registration->updated_at,
            ]);
        } catch (ModelNotFoundException) {
            Log::warning('Registration not found', ['uuid' => $uuid]);

            return response()->json([
                'status' => 'error',
                'message' => 'Registration not found',
            ], Response::HTTP_NOT_FOUND);
        }
    }
}
