<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AgentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BookController;
use App\Http\Controllers\BookmarkController;
use App\Http\Controllers\DownloadController;
use App\Http\Controllers\GuestController;
use App\Http\Controllers\LibraryController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureEmailConfirmed;
use Illuminate\Support\Facades\Route;

// ---- Public ----
Route::get('/health', fn () => response()->json([
    'status'  => 'ok',
    'service' => 'elibrary-api',
    // Shows whether this deployed copy has email confirmation switched on (no secrets, only yes/no).
    'email_confirmation' => [
        'required'         => (bool) config('elibrary.require_email_verification'),
        'firebase_key_set' => filled(config('services.firebase.api_key')),
    ],
]));

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/guest/start', [GuestController::class, 'start'])->middleware('throttle:20,1');

Route::get('/books', [BookController::class, 'index']);
Route::get('/books/{book}', [BookController::class, 'show']);
Route::get('/books/{book}/read', [BookController::class, 'read'])->middleware('throttle:120,1');
Route::get('/books/{book}/text', [BookController::class, 'text'])->middleware('throttle:30,1');
Route::get('/categories', [BookController::class, 'categories']);

// Download endpoints accept EITHER a Bearer token (member) OR X-Guest-Token (guest).
Route::get('/books/{book}/download', [DownloadController::class, 'download']);
Route::get('/downloads/status', [DownloadController::class, 'status']);

// AI assistant: members or guests (the model's tools query the real library data).
Route::post('/agent/chat', [AgentController::class, 'chat'])->middleware('throttle:20,1');
Route::get('/agent/usage', [AgentController::class, 'usage'])->middleware('throttle:60,1');

// ---- Authenticated members ----
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/auth/verify-email', [AuthController::class, 'verifyEmail'])->middleware('throttle:10,1');

    Route::get('/account/summary', [AccountController::class, 'summary']);

    Route::get('/bookmarks', [BookmarkController::class, 'all']);
    Route::get('/books/{book}/bookmarks', [BookmarkController::class, 'index']);
    Route::post('/books/{book}/bookmarks', [BookmarkController::class, 'store'])->middleware('throttle:60,1');
    Route::delete('/bookmarks/{bookmark}', [BookmarkController::class, 'destroy']);

    Route::get('/library', [LibraryController::class, 'index']);
    Route::post('/library', [LibraryController::class, 'store'])->middleware(EnsureEmailConfirmed::class);
    Route::patch('/library/{book}/favorite', [LibraryController::class, 'toggleFavorite'])->middleware(EnsureEmailConfirmed::class);
    Route::delete('/library/{book}', [LibraryController::class, 'destroy']);
});

// ---- Administrators only ----
Route::middleware(['auth:sanctum', EnsureAdmin::class, 'throttle:120,1'])->prefix('admin')->group(function () {
    Route::get('/stats', [AdminController::class, 'stats']);
    Route::get('/users', [AdminController::class, 'users']);
    Route::patch('/users/{user}/role', [AdminController::class, 'setRole']);
    Route::delete('/users/{user}', [AdminController::class, 'deleteUser']);
    Route::post('/books', [AdminController::class, 'storeBook']);
    Route::put('/books/{book}', [AdminController::class, 'updateBook']);
    Route::delete('/books/{book}', [AdminController::class, 'deleteBook']);
});
