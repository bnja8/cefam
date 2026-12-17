<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Modules\ModuleController;
use App\Http\Controllers\Modules\UserManagementController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/users/options', [ModuleController::class, 'show'])
        ->defaults('module', 'administracion')
        ->defaults('screen', 'create-user')
        ->middleware('record.site-scope:usuarios,create')->name('api.v1.users.create');
    Route::get('/users', [ModuleController::class, 'show'])
        ->defaults('module', 'administracion')
        ->defaults('screen', 'list')
        ->middleware('record.site-scope:usuarios,view,buscar,estado,rol_id,page')->name('api.v1.users.index');
    Route::post('/users', [UserManagementController::class, 'storeUser'])
        ->middleware('record.site-scope:usuarios,create')->name('api.v1.users.store');
    Route::get('/users/{userPublicId}', [UserManagementController::class, 'editUser'])->middleware('record.context:usuarios,userPublicId')->name('api.v1.users.edit');
    Route::put('/users/{userPublicId}', [UserManagementController::class, 'updateUser'])->middleware('record.context:usuarios,userPublicId,update')->name('api.v1.users.update');
    Route::patch('/users/{userPublicId}/status', [UserManagementController::class, 'toggleUser'])->middleware('record.context:usuarios,userPublicId,update')->name('api.v1.users.toggle');
});
