<?php

use App\Http\Controllers\CallController;
use Illuminate\Support\Facades\Route;

Route::get('/calls', [CallController::class, 'index']);
Route::post('/calls', [CallController::class, 'store']);
Route::get('/calls/{call}', [CallController::class, 'show'])->whereUuid('call');
Route::post('/calls/{call}/republish', [CallController::class, 'republish'])->whereUuid('call');
