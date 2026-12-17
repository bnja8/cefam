<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Inventory\CategoryController;
use App\Http\Controllers\Inventory\InventoryAdjustmentRequestController;
use App\Http\Controllers\Inventory\InventoryController;
use App\Http\Controllers\Inventory\InventoryOperationController;
use App\Http\Controllers\Inventory\LocationController;
use App\Http\Controllers\Inventory\ProductController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->name('api.v1.')->group(function () {
    Route::get('/inventory', [InventoryController::class, 'apiIndex'])->name('inventory.index');
    Route::get('/inventory/options', [InventoryOperationController::class, 'apiOptions'])
        ->middleware('throttle:60,1')->name('inventory.options');
    Route::get('/inventory/adjustments', [InventoryAdjustmentRequestController::class, 'index'])->name('inventory.adjustments.index');
    Route::get('/inventory/adjustments/{adjustmentGroupPublicId}', [InventoryAdjustmentRequestController::class, 'show'])
        ->middleware('record.context:ajustes,adjustmentGroupPublicId')->name('inventory.adjustments.show');

    Route::get('/inventory/catalog', [ProductController::class, 'index'])->name('inventory.catalog.index');
    Route::get('/inventory/catalog/options', [ProductController::class, 'create'])->name('inventory.catalog.options');
    Route::post('/inventory/catalog', [ProductController::class, 'store'])->name('inventory.catalog.store');
    Route::get('/inventory/catalog/{productPublicId}', [ProductController::class, 'edit'])
        ->middleware('record.context:productos,productPublicId')->name('inventory.catalog.show');
    Route::put('/inventory/catalog/{productPublicId}', [ProductController::class, 'update'])
        ->middleware('record.context:productos,productPublicId,update')->name('inventory.catalog.update');

    Route::get('/inventory/categories', [CategoryController::class, 'index'])->name('inventory.categories.index');
    Route::get('/inventory/categories/options', [CategoryController::class, 'create'])->name('inventory.categories.options');
    Route::post('/inventory/categories', [CategoryController::class, 'store'])->name('inventory.categories.store');
    Route::get('/inventory/categories/{categoryPublicId}', [CategoryController::class, 'edit'])
        ->middleware('record.context:catalogo,categoryPublicId')->name('inventory.categories.show');
    Route::put('/inventory/categories/{categoryPublicId}', [CategoryController::class, 'update'])
        ->middleware('record.context:catalogo,categoryPublicId,update')->name('inventory.categories.update');

    Route::get('/inventory/locations', [LocationController::class, 'index'])->name('inventory.locations.index');
    Route::get('/inventory/locations/options', [LocationController::class, 'create'])->name('inventory.locations.options');
    Route::post('/inventory/locations', [LocationController::class, 'store'])->name('inventory.locations.store');
    Route::get('/inventory/locations/{locationPublicId}', [LocationController::class, 'edit'])
        ->middleware('record.context:catalogo,locationPublicId')->name('inventory.locations.show');
    Route::put('/inventory/locations/{locationPublicId}', [LocationController::class, 'update'])
        ->middleware('record.context:catalogo,locationPublicId,update')->name('inventory.locations.update');

    Route::get('/inventory/{productPublicId}', [InventoryController::class, 'apiProductDetail'])
        ->middleware('record.context:productos,productPublicId')->name('inventory.show');
    Route::get('/inventory/{productPublicId}/lots', [InventoryController::class, 'apiProductLots'])
        ->middleware('record.context:productos,productPublicId')->name('inventory.lots');
    Route::get('/inventory/{productPublicId}/fefo', [InventoryController::class, 'apiFefoLots'])
        ->middleware('record.context:productos,productPublicId')->name('inventory.fefo');

    Route::post('/inventory/receipts', [InventoryOperationController::class, 'receive'])->name('inventory.receipts.store');
    Route::post('/inventory/adjustments', [InventoryOperationController::class, 'adjust'])->name('inventory.adjustments.store');
    Route::patch('/inventory/adjustments/{adjustmentPublicId}/resolve', [InventoryOperationController::class, 'resolveAdjustment'])
        ->middleware('record.context:ajustes,adjustmentPublicId,update')->name('inventory.adjustments.resolve');
    Route::post('/inventory/transfers', [InventoryOperationController::class, 'transfer'])->name('inventory.transfers.store');
    Route::put('/inventory/{productPublicId}/stock-limits', [InventoryOperationController::class, 'updateStockLimits'])
        ->middleware('record.context:productos,productPublicId,update')->name('inventory.stock-limits.update');
});
