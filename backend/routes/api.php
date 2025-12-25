<?php

use App\Http\Controllers\Api\ArticleController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Root API endpoint
Route::get('/', function () {
    return response()->json([
        'message' => 'BeyondChats API',
        'version' => '1.0.0',
        'endpoints' => [
            'articles' => '/api/articles',
            'user' => '/api/user (requires authentication)',
        ],
    ]);
});

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Article CRUD endpoints
Route::apiResource('articles', ArticleController::class);
