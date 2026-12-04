<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register']);
Route::post('/resend-otp', [AuthController::class, 'resendOtp']);
Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
Route::post('/login', [AuthController::class, 'login']);

Route::get('/governorates', fn () => response()->json([
    'data' => [
        'دمشق',
        'ريف دمشق',
        'حلب',
        'إدلب',
        'حمص',
        'حماة',
        'اللاذقية',
        'طرطوس',
        'الرقة',
        'دير الزور',
        'الحسكة',
        'درعا',
        'السويداء',
        'القنيطرة',
    ],
]));
