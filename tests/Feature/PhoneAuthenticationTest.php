<?php

namespace Tests\Feature;

use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PhoneAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '+12025550123';

    private const TEXTBEE_URL = 'https://api.textbee.dev/api/v1/gateway/send-sms';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.textbee.api_key' => 'test-key', 'services.textbee.device_id' => 'test-device']);
        Http::preventStrayRequests();
    }

    public function test_registration_requires_phone_verification_before_password_login(): void
    {
        Http::fake([self::TEXTBEE_URL => Http::response(['data' => ['success' => true]])]);

        $this->postJson('/api/register', [...$this->registration(), 'birth_date' => '1999 / 04 / 01'])
            ->assertAccepted()
            ->assertJsonPath('expires_in', 300)
            ->assertJsonMissingPath('otp');

        Http::assertSent(fn (Request $request) => $request->url() === self::TEXTBEE_URL
            && $request->hasHeader('x-api-key', 'test-key')
            && $request['deviceId'] === 'test-device'
            && $request['recipients'] === [self::PHONE]);

        $code = $this->lastSmsCode();
        $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', $code);
        $pending = PendingRegistration::query()->findOrFail(self::PHONE);
        $this->assertNotSame($code, $pending->otp_hash);
        $this->assertTrue(Hash::check('Test-password-45', $pending->password));
        $this->assertDatabaseCount('users', 0);

        $credentials = ['phone' => self::PHONE, 'password' => 'Test-password-45'];
        $this->postJson('/api/login', $credentials)->assertUnauthorized();

        $verification = ['phone' => self::PHONE, 'otp' => $code];
        $this->postJson('/api/verify-otp', $verification)->assertOk();
        $this->postJson('/api/verify-otp', $verification)->assertUnprocessable()->assertJsonValidationErrors('otp');
        $this->postJson('/api/register', $this->registration())->assertUnprocessable()->assertJsonValidationErrors('phone');
        Http::assertSentCount(1);

        $user = User::query()->sole();
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNull($user->email);
        $this->assertSame('1999-04-01', $user->birth_date->toDateString());
        $this->assertDatabaseCount('pending_registrations', 0);

        $this->postJson('/api/login', [...$credentials, 'password' => 'Incorrect-password'])->assertUnauthorized();
        $token = $this->postJson('/api/login', $credentials)
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->json('token');

        $this->assertTrue(PersonalAccessToken::findToken($token)->tokenable->is($user));
    }

    public function test_verification_stops_after_five_wrong_codes(): void
    {
        Http::fake([self::TEXTBEE_URL => Http::response(['data' => ['success' => true]])]);
        $this->postJson('/api/register', $this->registration())->assertAccepted();
        $code = $this->lastSmsCode();
        $wrongCode = $code === '000000' ? '000001' : '000000';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $wrongCode])->assertUnprocessable();
        }

        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $code])->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_expired_codes_require_a_new_registration_request(): void
    {
        Http::fake([self::TEXTBEE_URL => Http::response(['data' => ['success' => true]])]);
        $this->postJson('/api/register', $this->registration())->assertAccepted();
        $this->postJson('/api/register', $this->registration())->assertTooManyRequests();
        Http::assertSentCount(1);

        $this->travel(5)->minutes();
        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $this->lastSmsCode()])->assertUnprocessable();

        $this->postJson('/api/register', $this->registration())->assertAccepted();
        Http::assertSentCount(2);
        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $this->lastSmsCode()])->assertOk();
    }

    public function test_gateway_failure_can_be_retried_after_the_cooldown(): void
    {
        Http::fake([
            self::TEXTBEE_URL => Http::sequence()
                ->push(['data' => ['success' => false]], 429)
                ->push(['data' => ['success' => true]]),
        ]);

        $this->postJson('/api/register', $this->registration())->assertServiceUnavailable();
        $this->postJson('/api/register', $this->registration())->assertTooManyRequests();
        $this->travel(1)->minute();
        $this->postJson('/api/register', $this->registration())->assertAccepted();
        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $this->lastSmsCode()])->assertOk();
    }

    public function test_invalid_registration_is_returned_as_json_without_sending_an_sms(): void
    {
        Http::fake();

        $this->post('/api/register', [
            ...$this->registration(),
            'phone' => '1234',
            'birth_date' => '1999-04-31',
            'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone', 'birth_date', 'password']);

        Http::assertNothingSent();
    }

    private function registration(): array
    {
        return [
            'full_name' => 'Test User',
            'father_name' => 'Father',
            'surname' => 'Family',
            'residence' => 'Damascus',
            'phone' => self::PHONE,
            'birth_date' => '1999-04-01',
            'password' => 'Test-password-45',
            'password_confirmation' => 'Test-password-45',
        ];
    }

    private function lastSmsCode(): string
    {
        [$request] = Http::recorded()->last();

        return Str::afterLast($request['message'], ': ');
    }
}
