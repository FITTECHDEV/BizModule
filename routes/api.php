<?php

use App\Http\Controllers\API\v1\Auth\LoginController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OdooController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});
Route::group(['prefix'=>'v1/auth/'], function(){
    Route::post('login', [LoginController::class, 'login']);
//    Route::get('login', [LoginController::class, 'login']);
});

Route::post('/odoo/quotation', [OdooController::class, 'createQuotation'])
    ->middleware('throttle:60,1');
    
Route::post('/scm/entities', [\App\Http\Controllers\Api\ScmEntityController::class, 'store'])
    ->middleware(\App\Http\Middleware\VerifyOdooApiKey::class);

