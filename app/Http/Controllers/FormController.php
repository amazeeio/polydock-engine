<?php

namespace App\Http\Controllers;

use App\Enums\PolydockStoreAppStatusEnum;
use App\Enums\PolydockStoreStatusEnum;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Forms\HostedFormInterface;
use App\Models\PolydockHostedForm;
use App\Models\PolydockStore;
use App\Models\UserRemoteRegistration;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class FormController extends Controller
{
    /**
     * Resolve an enabled admin-managed form record by slug and instantiate
     * its HostedFormInterface class around it.
     */
    private function getFormBySlug(string $slug): ?HostedFormInterface
    {
        $record = PolydockHostedForm::query()
            ->where('slug', $slug)
            ->where('enabled', true)
            ->first();

        if (! $record) {
            return null;
        }

        $class = $record->form_class;

        if (! class_exists($class) || ! is_subclass_of($class, HostedFormInterface::class)) {
            Log::error('Hosted form record references an invalid form class', [
                'slug' => $slug,
                'form_class' => $class,
            ]);

            return null;
        }

        return new $class($record);
    }

    /**
     * Display the hosted iframe form.
     */
    public function show(string $formSlug, Request $request): Response
    {
        $form = $this->getFormBySlug($formSlug);

        if (! $form instanceof HostedFormInterface) {
            abort(404, 'Form not found.');
        }

        // Fetch public stores offering available trial apps this form may
        // provision; stores with none of the form's apps are not listed.
        $allowedApps = function ($query) use ($form): void {
            $query->where('status', PolydockStoreAppStatusEnum::AVAILABLE)
                ->where('available_for_trials', true)
                ->whereIn('uuid', $form->getAllowedTrialAppUuids());
        };

        $regions = PolydockStore::query()
            ->where('status', PolydockStoreStatusEnum::PUBLIC)
            ->whereHas('apps', $allowedApps)
            ->with(['apps' => $allowedApps])
            ->get();

        $regionsData = $regions->map(fn ($store): array => [
            'id' => $store->id,
            'name' => $store->name,
            'apps' => $store->apps->map(fn ($app): array => [
                'uuid' => $app->uuid,
                'name' => $app->name,
            ]),
        ]);

        $viewName = $form->getViewName();

        if (! view()->exists($viewName)) {
            abort(500, "View [{$viewName}] not found for form.");
        }

        $response = response()->view($viewName, [
            'form' => $form,
            'regions' => $regions,
            'regionsData' => $regionsData,
            'recaptchaSiteKey' => config('services.recaptcha.sitekey'),
            'countries' => __('filament-country-field::country', [], 'en'),
        ]);

        // Inject secure framing headers based on allowed origins
        $origins = implode(' ', $form->getAllowedEmbedOrigins());
        $response->headers->remove('X-Frame-Options');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'self' {$origins}");

        return $response;
    }

    /**
     * Submit and process the hosted iframe form.
     */
    public function submit(string $formSlug, Request $request): JsonResponse
    {
        $form = $this->getFormBySlug($formSlug);

        if (! $form instanceof HostedFormInterface) {
            return response()->json([
                'status' => 'error',
                'message' => 'Form not found.',
            ], Response::HTTP_NOT_FOUND);
        }

        // Perform standard request validation based on Form definitions
        $validator = Validator::make($request->all(), $form->getValidationRules());

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Handle reCAPTCHA verification if enabled
        if ($form->getRecaptchaEnabled()) {
            $recaptchaToken = $request->input('recaptcha');

            if (! $recaptchaToken) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Please verify that you are not a robot.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $secretKey = config('services.recaptcha.secret');

            try {
                $recaptchaResponse = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
                    'secret' => $secretKey,
                    'response' => $recaptchaToken,
                    'remoteip' => $request->ip(),
                ]);

                if (! $recaptchaResponse->json('success')) {
                    Log::warning('reCAPTCHA verification failed for hosted form', [
                        'form' => $formSlug,
                        'ip' => $request->ip(),
                        'response' => $recaptchaResponse->json(),
                    ]);

                    return response()->json([
                        'status' => 'error',
                        'message' => 'reCAPTCHA verification failed. Please try again.',
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            } catch (Exception $e) {
                Log::error('reCAPTCHA communication error during form submit', [
                    'form' => $formSlug,
                    'error' => $e->getMessage(),
                ]);

                // Fallback graceful check in local/testing environments to allow offline testing
                if (! app()->environment('local', 'testing')) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Unable to verify reCAPTCHA. Please try again later.',
                    ], Response::HTTP_INTERNAL_SERVER_ERROR);
                }
            }
        }

        // Transform form data to match UserRemoteRegistration structure
        $payload = $form->transformPayload($validator->validated());

        try {
            // Create the remote registration model which dispatches async provisioning
            $registration = UserRemoteRegistration::create([
                'email' => $payload['email'],
                'request_data' => $payload,
                'status' => UserRemoteRegistrationStatusEnum::PENDING,
                'source' => Str::limit("form: {$formSlug}", 250),
                'ip_address' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            ]);

            Log::info('Created UserRemoteRegistration via hosted form', [
                'form' => $formSlug,
                'registration_id' => $registration->id,
                'uuid' => $registration->uuid,
            ]);

            return response()->json([
                'status' => UserRemoteRegistrationStatusEnum::PENDING->value,
                'message' => 'Registration pending',
                'id' => $registration->uuid,
            ], Response::HTTP_ACCEPTED);
        } catch (Exception $e) {
            Log::error('Error creating user remote registration from hosted form', [
                'form' => $formSlug,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'An unexpected error occurred. Please try again later.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
