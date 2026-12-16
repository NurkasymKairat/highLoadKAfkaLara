<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\BalanceController;
use Illuminate\Support\Facades\Route;

Route::get('/accounts', [AccountController::class, 'index']);
Route::get('/usage-records', [AccountController::class, 'usage']);
Route::post('/topups', [BalanceController::class, 'topup']);
Route::post('/charges', [BalanceController::class, 'charge']);
