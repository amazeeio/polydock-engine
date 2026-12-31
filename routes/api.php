<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuthenticatedApiController;
use App\Http\Controllers\Api\PolydockInstanceHealthController;
use App\Http\Controllers\Api\RegionsController;
use App\Http\Controllers\Api\RegisterController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/user', fn (Request $request) => $request->user());

    // Routes consumed by MoaD - read operations
    Route::middleware('instances.read.ability')->group(function (): void {
        Route::get('/groups', [AuthenticatedApiController::class, 'getGroups'])->name('api.groups.get');
        Route::get('/store-apps', [AuthenticatedApiController::class, 'getStoreApps'])->name('api.store-apps');
        Route::get('/instances', [AuthenticatedApiController::class, 'getInstances'])->name('api.instances.get');
        Route::get('/instance/{uuid}/status', [AuthenticatedApiController::class, 'getInstanceStatus'])->name('api.instance.status');
        Route::get('/enums', [AuthenticatedApiController::class, 'getEnums'])->name('api.enums');
    });

    // Routes consumed by MoaD - write operations
    Route::middleware('instances.write.ability')->group(function (): void {
        Route::post('/groups', [AuthenticatedApiController::class, 'createGroup'])->name('api.groups.create');
        Route::delete('/groups/{id}', [AuthenticatedApiController::class, 'deleteGroup'])->name('api.groups.delete');
        Route::post('/instance', [AuthenticatedApiController::class, 'createInstance'])->name('api.instance.create')->middleware('throttle:api-instance-create');
        Route::patch('/instance/{uuid}/group', [AuthenticatedApiController::class, 'assignInstanceToGroup'])->name('api.instance.assign-group');
        Route::delete('/instance/{uuid}', [AuthenticatedApiController::class, 'deleteInstance'])->name('api.instance.delete');
    });
});

Route::post('/register', [RegisterController::class, 'processRegister'])
    ->name('register.process')
    ->middleware(['throttle:register', 'registration.token']);
Route::get('/register/{uuid}', [RegisterController::class, 'showRegister'])
    ->name('register.show')
    ->middleware('throttle:public-read');

Route::get('/regions', [RegionsController::class, 'index'])
    ->name('regions.index')
    ->middleware('throttle:public-read');

Route::match(['get', 'post'], '/instance/{uuid}/health/{status}', [
    PolydockInstanceHealthController::class,
    '__invoke',
])->name('api.instance.health')->middleware('throttle:instance-health');
