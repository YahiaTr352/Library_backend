<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1,register');
Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:15,1,verify-otp');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:phone-login');
