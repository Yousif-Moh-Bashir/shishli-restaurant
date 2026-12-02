<?php

use App\Http\Controllers\Api\V1\Finance\ItemProfitAnalyticsController;
use App\Http\Controllers\Api\V1\Finance\ItemProfitCatalogController;
use App\Http\Controllers\Api\V1\Finance\ItemProfitReportController;
use Illuminate\Support\Facades\Route;

Route::prefix('item-profits')->name('item-profits.')->group(function (): void {
    Route::post('cashier-link', [ItemProfitReportController::class, 'changeCashierLink'])
        ->middleware('permission:finance.users.manage')->name('cashier-link.change');
    Route::post('imports', [ItemProfitReportController::class, 'import'])
        ->middleware(['permission:finance.item_profits.reports.import', 'throttle:10,1'])->name('imports.store');
    Route::middleware('permission:finance.item_profits.view')->controller(ItemProfitAnalyticsController::class)->group(function (): void {
        Route::get('dashboard', 'dashboard')->name('dashboard');
        Route::get('analytics', 'index')->name('analytics.index');
        Route::get('analytics/{uuid}', 'detail')->whereUuid('uuid')->name('analytics.detail');
        Route::get('export', 'export')->middleware('permission:finance.item_profits.reports.export')->name('export');
    });
    Route::get('items', [ItemProfitCatalogController::class, 'index'])->middleware('permission:finance.item_profits.view|finance.item_profits.catalog.manage|finance.item_profits.reports.review')->name('items.index');
    Route::get('categories', [ItemProfitCatalogController::class, 'categories'])->middleware('permission:finance.item_profits.view|finance.item_profits.catalog.manage')->name('categories.index');
    Route::get('items/{uuid}/history', [ItemProfitCatalogController::class, 'history'])->whereUuid('uuid')->middleware('permission:finance.item_profits.view|finance.item_profits.catalog.manage')->name('items.history');
    Route::post('items', [ItemProfitCatalogController::class, 'store'])->middleware('permission:finance.item_profits.catalog.manage')->name('items.store');
    Route::put('items/{uuid}', [ItemProfitCatalogController::class, 'update'])->whereUuid('uuid')->middleware('permission:finance.item_profits.catalog.manage')->name('items.update');

    $read = 'permission:finance.item_profits.view|finance.item_profits.reports.upload|finance.item_profits.reports.review|finance.item_profits.reports.approve|finance.item_profits.reports.correct';
    $photos = 'permission:finance.item_profits.reports.upload|finance.item_profits.reports.review';
    Route::prefix('reports')->name('reports.')->controller(ItemProfitReportController::class)->group(function () use ($read, $photos): void {
        Route::get('/', 'index')->middleware($read)->name('index');
        Route::post('/', 'store')->middleware('permission:finance.item_profits.reports.upload')->name('store');
        Route::get('{uuid}', 'show')->whereUuid('uuid')->middleware($read)->name('show');
        Route::put('{uuid}', 'review')->whereUuid('uuid')->middleware('permission:finance.item_profits.reports.review')->name('review');
        Route::post('{uuid}/rematch', 'rematch')->whereUuid('uuid')->middleware('permission:finance.item_profits.reports.review')->name('rematch');
        Route::post('{uuid}/preview', 'preview')->whereUuid('uuid')->middleware('permission:finance.item_profits.reports.review')->name('preview');
        Route::post('{uuid}/approve', 'approve')->whereUuid('uuid')->middleware('permission:finance.item_profits.reports.approve')->name('approve');
        Route::post('{uuid}/correct', 'correct')->whereUuid('uuid')->middleware('permission:finance.item_profits.reports.correct')->name('correct');
        Route::post('{uuid}/cancel', 'cancel')->whereUuid('uuid')->middleware('permission:finance.item_profits.reports.correct')->name('cancel');
        Route::post('{uuid}/images', 'upload')->whereUuid('uuid')->middleware($photos)->name('images.store');
        Route::get('{uuid}/images/{image}', 'image')->whereUuid(['uuid', 'image'])->middleware($read)->name('images.show');
        Route::delete('{uuid}/images/{image}', 'excludeImage')->whereUuid(['uuid', 'image'])->middleware($photos)->name('images.exclude');
    });
});
