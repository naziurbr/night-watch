<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\DecisionController;
use App\Http\Controllers\DashboardController;
Route::get('/health', fn () => response()->json(['status' => 'ok']));
Route::post('/decide', [DecisionController::class, 'decide']);
Route::get('/dashboard', [DashboardController::class,'summary']);
Route::get('/sessions', [DashboardController::class,'sessions']);
