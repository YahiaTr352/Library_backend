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
            ->assertOk()
            ->assertJsonPath('expires_in', 300)
            ->assertJsonMissingPath('otp');

        Http::assertSent(fn (Request $request) => $request->url() === self::TEXTBEE_URL
            && $request->hasHeader('x-api-key', 'test-key')
            && $request['deviceId'] === 'test-device'
            && $request['recipients'] === [self::PHONE]);

        $code = $this->lastSmsCode();
        $this->assertMatchesRegularExpression('/\A[0-9]{4}\z/', $code);
        $pending = PendingRegistration::query()->findOrFail(self::PHONE);
        $this->assertNotSame($code, $pending->otp_hash);
        $this->assertTrue(Hash::check('Test-password-45', $pending->password));
        $this->assertDatabaseCount('users', 0);

        $credentials = ['phone' => self::PHONE, 'password' => 'Test-password-45'];
        $this->postJson('/api/login', $credentials)->assertBadRequest();

        $verification = ['phone' => self::PHONE, 'otp' => $code];
        $this->postJson('/api/verify-otp', $verification)->assertOk();
        $this->postJson('/api/verify-otp', $verification)
            ->assertBadRequest()
            ->assertExactJson(['message' => 'The verification code is invalid or expired.']);
        $this->postJson('/api/register', $this->registration())
            ->assertBadRequest()
            ->assertExactJson(['message' => 'This phone number is already registered.']);
        Http::assertSentCount(1);

        $user = User::query()->sole();
        $this->assertNotNull($user->phone_verified_at);
        $this->assertNull($user->email);
        $this->assertSame('1999-04-01', $user->birth_date->toDateString());
        $this->assertDatabaseCount('pending_registrations', 0);

        $this->postJson('/api/login', [...$credentials, 'password' => 'Incorrect-password'])
            ->assertBadRequest()
            ->assertExactJson(['message' => 'Invalid phone number or password.']);
        $token = $this->postJson('/api/login', $credentials)
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->json('token');

        $this->assertTrue(PersonalAccessToken::findToken($token)->tokenable->is($user));
    }

    public function test_verification_stops_after_five_wrong_codes(): void
    {
        Http::fake([self::TEXTBEE_URL => Http::response(['data' => ['success' => true]])]);
        $this->postJson('/api/register', $this->registration())->assertOk();
        $code = $this->lastSmsCode();
        $wrongCode = $code === '0000' ? '0001' : '0000';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $wrongCode])->assertBadRequest();
        }

        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $code])->assertBadRequest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_can_replace_an_expired_code(): void
    {
        Http::fake([self::TEXTBEE_URL => Http::response(['data' => ['success' => true]])]);
        $this->postJson('/api/register', $this->registration())->assertOk();
        Http::assertSentCount(1);

        $this->travel(5)->minutes();
        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $this->lastSmsCode()])->assertBadRequest();

        $this->postJson('/api/register', $this->registration())->assertOk();
        Http::assertSentCount(2);
        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $this->lastSmsCode()])->assertOk();
    }

    public function test_gateway_failure_can_be_retried_immediately(): void
    {
        Http::fake([
            self::TEXTBEE_URL => Http::sequence()
                ->push(['data' => ['success' => false]], 503)
                ->push(['data' => ['success' => true]]),
        ]);

        $this->postJson('/api/register', $this->registration())
            ->assertServiceUnavailable()
            ->assertExactJson(['message' => 'SMS delivery is unavailable. Try again.']);
        $this->postJson('/api/register', $this->registration())->assertOk();
        $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $this->lastSmsCode()])->assertOk();
    }

    public function test_resend_replaces_the_code_without_changing_registration_details(): void
    {
        $this->freezeTime();
        Http::fake([self::TEXTBEE_URL => Http::response(['data' => ['success' => true]])]);

        $this->postJson('/api/register', $this->registration())->assertOk();
        $previousCode = $this->lastSmsCode();
        $wrongCode = $previousCode === '0000' ? '0001' : '0000';
        $phone = ['phone' => self::PHONE];
        $this->postJson('/api/verify-otp', [...$phone, 'otp' => $wrongCode])->assertBadRequest();
        $pending = PendingRegistration::query()->findOrFail(self::PHONE);
        $this->assertSame(1, (int) $pending->attempts);

        Http::assertSentCount(1);

        $this->postJson('/api/resend-otp', $phone)
            ->assertOk()
            ->assertJsonPath('expires_in', 300)
            ->assertJsonPath('resend_after', 0)
            ->assertJsonMissingPath('otp');
        Http::assertSentCount(2);

        $fresh = $pending->fresh();
        $this->assertSame($pending->only(['name', 'father_name', 'surname', 'residence', 'birth_date', 'password']),
            $fresh->only(['name', 'father_name', 'surname', 'residence', 'birth_date', 'password']));
        $this->assertSame(0, (int) $fresh->attempts);

        $this->postJson('/api/verify-otp', [...$phone, 'otp' => $previousCode])->assertBadRequest();
        $this->postJson('/api/verify-otp', [...$phone, 'otp' => $this->lastSmsCode()])->assertOk();
        $this->postJson('/api/resend-otp', $phone)->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_resend_requires_a_pending_registration(): void
    {
        Http::fake();

        $this->postJson('/api/resend-otp', ['phone' => self::PHONE])
            ->assertNotFound()
            ->assertExactJson(['message' => 'No pending registration found for this phone number.']);
        Http::assertNothingSent();
    }

    public function test_registration_governorates_list_contains_fourteen_distinct_arabic_names(): void
    {
        $governorates = $this->getJson('/api/governorates')->assertOk()->assertJsonCount(14, 'data')->json('data');

        $this->assertCount(14, array_unique($governorates));
        $this->assertContains('دمشق', $governorates);
        $this->assertContains('ريف دمشق', $governorates);
    }

    public function test_invalid_registration_is_returned_as_json_without_sending_an_sms(): void
    {
        Http::fake();

        $this->post('/api/register', [
            ...$this->registration(),
            'phone' => '1234',
            'birth_date' => '1999-04-31',
            'password_confirmation' => 'different',
        ])->assertBadRequest()->assertExactJson(['message' => 'The phone field format is invalid. (and 2 more errors)']);

        Http::assertNothingSent();
    }

    public function test_invalid_auth_inputs_return_bad_request_with_only_a_message(): void
    {
        $this->postJson('/api/resend-otp', ['phone' => '1234'])
            ->assertBadRequest()
            ->assertExactJson(['message' => 'The phone field format is invalid.']);

        foreach (['123', '123456'] as $otp) {
            $this->postJson('/api/verify-otp', ['phone' => self::PHONE, 'otp' => $otp])
                ->assertBadRequest()
                ->assertExactJson(['message' => 'The otp field format is invalid.']);
        }

        $this->postJson('/api/login', ['phone' => self::PHONE])
            ->assertBadRequest()
            ->assertExactJson(['message' => 'The password field is required.']);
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
