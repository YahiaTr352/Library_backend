<?php

namespace App\Http\Controllers;

use App\Models\PendingRegistration;
use App\Models\User;
use App\Services\TextBee;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const PHONE_RULES = ['required', 'string', 'regex:/\A\+[1-9][0-9]{7,14}\z/'];

    private const OTP_TTL_SECONDS = 300;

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

        $code = $this->generateOtp($data['phone']);
        $this->savePendingRegistration($data, $code);

        return $this->sendOtp($textBee, $data['phone'], $code);
    }

    public function resendOtp(Request $request, TextBee $textBee): JsonResponse
    {
        $data = $request->validate(['phone' => self::PHONE_RULES]);
        $phone = $data['phone'];
        $pending = PendingRegistration::query()->find($phone);

        if ($pending === null) {
            return response()->json(['message' => 'No pending registration found for this phone number.'], 404);
        }

        $now = now()->toImmutable();
        $code = $this->generateOtp($phone, $pending->otp_hash);
        $updated = PendingRegistration::query()
            ->whereKey($phone)
            ->where('otp_hash', $pending->otp_hash)
            ->update($this->otpAttributes($phone, $code, $now));

        if ($updated === 0) {
            return response()->json(['message' => 'The pending registration changed. Try again.'], 400);
        }

        return $this->sendOtp($textBee, $phone, $code);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => self::PHONE_RULES,
            'otp' => ['required', 'string', 'regex:/\A[0-9]{4}\z/'],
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
        });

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
            return response()->json(['message' => 'Invalid phone number or password.'], 400);
        }

        $expiresAt = now()->addDays(30);

        return response()->json([
            'token_type' => 'Bearer',
            'token' => $user->createToken('mobile', ['*'], $expiresAt)->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    private function savePendingRegistration(array $data, string $code): void
    {
        $phone = $data['phone'];
        $now = now()->toImmutable();
        $registration = [
            'name' => $data['full_name'],
            'father_name' => $data['father_name'],
            'surname' => $data['surname'],
            'residence' => $data['residence'],
            'birth_date' => $data['birth_date'],
            'password' => Hash::make($data['password']),
            ...$this->otpAttributes($phone, $code, $now),
        ];

        DB::transaction(function () use ($phone, $registration): void {
            $pending = PendingRegistration::query()->createOrFirst(['phone' => $phone], $registration);

            if (User::query()->where('phone', $phone)->exists()) {
                throw ValidationException::withMessages(['phone' => 'This phone number is already registered.']);
            }

            if (! $pending->wasRecentlyCreated) {
                $pending->update($registration);
            }
        }, attempts: 3);
    }

    private function generateOtp(string $phone, ?string $previousHash = null): string
    {
        do {
            $code = sprintf('%04d', random_int(0, 9999));
        } while ($previousHash !== null && $this->otpHash($phone, $code) === $previousHash);

        return $code;
    }

    private function otpAttributes(string $phone, string $code, CarbonImmutable $now): array
    {
        return [
            'otp_hash' => $this->otpHash($phone, $code),
            'attempts' => 0,
            'expires_at' => $now->addSeconds(self::OTP_TTL_SECONDS),
            'resend_after' => $now,
        ];
    }

    private function sendOtp(TextBee $textBee, string $phone, string $code): JsonResponse
    {
        if (! $textBee->sendVerificationCode($phone, $code)) {
            return response()->json(['message' => 'SMS delivery is unavailable. Try again.'], 503);
        }

        return response()->json([
            'message' => 'Verification SMS queued.',
            'expires_in' => self::OTP_TTL_SECONDS,
            'resend_after' => 0,
        ], 200);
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
