<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use App\Models\UserRemoteRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * POST /api/register has no captcha: the integration token is what keeps bots
 * out, and what tells us which integration a signup came from.
 */
class RegistrationTokenTest extends TestCase
{
    use RefreshDatabase;

    private const array PAYLOAD = ['email' => 'someone@example.com'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    public function test_requests_without_a_token_are_rejected(): void
    {
        $this->postJson('/api/register', self::PAYLOAD)->assertUnauthorized();

        self::assertSame(0, UserRemoteRegistration::count());
    }

    public function test_an_unknown_token_is_rejected(): void
    {
        $this->withToken('1|guessed')->postJson('/api/register', self::PAYLOAD)->assertUnauthorized();

        self::assertSame(0, UserRemoteRegistration::count());
    }

    public function test_a_logged_in_session_is_not_a_token(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/register', self::PAYLOAD)
            ->assertUnauthorized();
    }

    public function test_a_token_without_the_ability_is_rejected(): void
    {
        $token = User::factory()->create()->createToken('reader', ['instances.read']);

        $this->withToken($token->plainTextToken)->postJson('/api/register', self::PAYLOAD)->assertForbidden();

        self::assertSame(0, UserRemoteRegistration::count());
    }

    public function test_a_signup_records_the_token_it_came_from(): void
    {
        $token = User::factory()->create()->createToken('aws-marketplace', ['registrations.create']);

        $this->withToken($token->plainTextToken)
            ->postJson('/api/register', self::PAYLOAD, ['User-Agent' => str_repeat('a', 600)])
            ->assertAccepted();

        self::assertArrayNotHasKey('ip_address', UserRemoteRegistration::firstOrFail()->toArray());
        $this->assertDatabaseHas('user_remote_registrations', [
            'email' => 'someone@example.com',
            'source' => 'api: aws-marketplace',
            'api_token_id' => $token->accessToken->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => str_repeat('a', 500),
        ]);
    }

    public function test_the_requirement_can_be_switched_off(): void
    {
        config(['polydock.registration.require_token' => false]);

        $this->postJson('/api/register', self::PAYLOAD)->assertAccepted();

        $this->assertDatabaseHas('user_remote_registrations', ['source' => 'api', 'api_token_id' => null]);
    }
}
