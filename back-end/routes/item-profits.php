<?php

use App\Http\Controllers\Api\V1\Finance\ItemProfitCatalogController;
use Illuminate\Support\Facades\Route;

Route::prefix('item-profits')->name('item-profits.')->group(function (): void {
    Route::get('items', [ItemProfitCatalogController::class, 'index'])->middleware('permission:finance.item_profits.view|finance.item_profits.catalog.manage')->name('items.index');
    Route::get('items/{uuid}/history', [ItemProfitCatalogController::class, 'history'])->whereUuid('uuid')->middleware('permission:finance.item_profits.view|finance.item_profits.catalog.manage')->name('items.history');
    Route::post('items', [ItemProfitCatalogController::class, 'store'])->middleware('permission:finance.item_profits.catalog.manage')->name('items.store');
    Route::put('items/{uuid}', [ItemProfitCatalogController::class, 'update'])->whereUuid('uuid')->middleware('permission:finance.item_profits.catalog.manage')->name('items.update');
});
