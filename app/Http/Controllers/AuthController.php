<?php

namespace App\Http\Controllers;

use App\Models\PendingRegistration;
use App\Models\User;
use App\Services\TextBee;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const PHONE_RULES = ['required', 'string', 'regex:/\A\+[1-9][0-9]{7,14}\z/'];

    private const OTP_TTL_SECONDS = 300;

    private const RESEND_SECONDS = 60;

    private const MAX_OTP_ATTEMPTS = 5;

    public function register(Request $request, TextBee $textBee): JsonResponse
    {
        $birthDate = $request->input('birth_date');

        if (is_string($birthDate)) {
            $request->merge(['birth_date' => preg_replace('~\h*/\h*~', '-', $birthDate)]);
        }

        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'father_name' => ['required', 'string', 'max:255'],
            'surname' => ['required', 'string', 'max:255'],
            'residence' => ['required', 'string', 'max:255'],
            'phone' => self::PHONE_RULES,
            'birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'password' => [...$this->passwordRules(), 'min:8', 'confirmed'],
        ]);

        $phone = $data['phone'];
        $code = sprintf('%06d', random_int(0, 999999));
        $now = now()->toImmutable();
        $registration = [
            ...Arr::only($data, ['father_name', 'surname', 'residence', 'birth_date']),
            'name' => $data['full_name'],
            'password' => Hash::make($data['password']),
            'otp_hash' => $this->otpHash($phone, $code),
            'attempts' => 0,
            'expires_at' => $now->addSeconds(self::OTP_TTL_SECONDS),
            'resend_after' => $now->addSeconds(self::RESEND_SECONDS),
        ];

        DB::transaction(function () use ($phone, $registration, $now): void {
            $pending = PendingRegistration::query()->createOrFirst(['phone' => $phone], $registration);

            if (User::query()->where('phone', $phone)->exists()) {
                throw ValidationException::withMessages(['phone' => 'This phone number is already registered.']);
            }

            if (! $pending->wasRecentlyCreated) {
                $updated = PendingRegistration::query()
                    ->whereKey($phone)
                    ->where('resend_after', '<=', $now)
                    ->update($registration);

                abort_if($updated === 0, 429, 'Wait before requesting a new code.', [
                    'Retry-After' => (string) self::RESEND_SECONDS,
                ]);
            }
        }, attempts: 3);

        if (! $textBee->sendVerificationCode($phone, $code)) {
            return response()->json(['message' => 'SMS delivery is unavailable. Try registration again in one minute.'], 503);
        }

        return response()->json([
            'message' => 'Verification SMS queued.',
            'expires_in' => self::OTP_TTL_SECONDS,
            'resend_after' => self::RESEND_SECONDS,
        ], 202);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => self::PHONE_RULES,
            'otp' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ]);

        $verified = DB::transaction(function () use ($data): bool {
            $phone = $data['phone'];
            $pendingQuery = PendingRegistration::query()->whereKey($phone);
            $now = now();

            // Take the write lock before reading the code so concurrent attempts are counted.
            $updated = (clone $pendingQuery)
                ->where('expires_at', '>', $now)
                ->where('attempts', '<', self::MAX_OTP_ATTEMPTS)
                ->increment('attempts');

            if ($updated === 0) {
                return false;
            }

            $pending = $pendingQuery->firstOrFail();

            if (! hash_equals($pending->otp_hash, $this->otpHash($phone, $data['otp']))) {
                return false;
            }

            User::query()->create([
                ...$pending->only(['name', 'father_name', 'surname', 'residence', 'phone', 'birth_date', 'password']),
                'phone_verified_at' => $now,
            ]);
            $pending->delete();

            return true;
        }, attempts: 3);

        if (! $verified) {
            throw ValidationException::withMessages(['otp' => 'The verification code is invalid or expired.']);
        }

        return response()->json(['message' => 'Phone number verified.']);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => self::PHONE_RULES,
            'password' => $this->passwordRules(),
        ]);

        $user = User::query()->where('phone', $data['phone'])->whereNotNull('phone_verified_at')->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'Invalid phone number or password.'], 401);
        }

        $expiresAt = now()->addDays(30);

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $user->createToken('mobile', ['*'], $expiresAt)->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    private function otpHash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, config('app.key'));
    }

    private function passwordRules(): array
    {
        return [
            'bail',
            'required',
            'string',
            function (string $attribute, string $value, Closure $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('The password must be at most 72 bytes and contain no null characters.');
                }
            },
        ];
    }
}
