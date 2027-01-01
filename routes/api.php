<?php

use App\Domain\Operations\PlatformNode;
use App\Http\Controllers\Api\V1\ClientCoinGeckoMappingController;
use App\Http\Controllers\Api\V1\ClientCommercialController;
use App\Http\Controllers\Api\V1\ClientEntitlementController;
use App\Http\Controllers\Api\V1\ClientExchangeController;
use App\Http\Controllers\Api\V1\ClientExecutionReportController;
use App\Http\Controllers\Api\V1\ClientMarketController;
use App\Http\Controllers\Api\V1\ClientRiskFactorController;
use App\Http\Controllers\Api\V1\CommercialCatalogController;
use App\Http\Controllers\Api\V1\EmergencyController;
use App\Http\Controllers\Api\V1\NewsSignalController;
use App\Http\Controllers\Api\V1\PaperTradingController;
use App\Http\Controllers\Api\V1\ReplayController;
use App\Http\Controllers\Api\V1\ScheduledEventController;
use App\Http\Controllers\CommercialPaymentController;
use Illuminate\Support\Facades\Route;

if (! app(PlatformNode::class)->has('api')) {
    return;
}

Route::prefix('v1')->middleware('throttle:60,1,commercial-catalog')->group(function (): void {
    Route::get('plans', [CommercialCatalogController::class, 'plans']);
    Route::get('plans/{slug}', [CommercialCatalogController::class, 'plans']);
    Route::get('currencies', [CommercialCatalogController::class, 'currencies']);
});

Route::prefix('v1/client')->middleware(['client-auth'])->group(function (): void {
    Route::get('commercial/emergency', [EmergencyController::class, 'heartbeat']);
    Route::post('commercial/ack', [EmergencyController::class, 'ack']);
    Route::get('commercial', [ClientCommercialController::class, 'index']);
    Route::post('commercial/heartbeat', [ClientCommercialController::class, 'heartbeat']);
    Route::post('commercial/shutdown', [ClientCommercialController::class, 'shutdown']);
    Route::put('commercial/fallback', [ClientCommercialController::class, 'fallback']);
    Route::put('commercial/priority', [ClientCommercialController::class, 'priority']);
    Route::post('commercial/markets/{subscription}/claim', [ClientCommercialController::class, 'claim'])->whereUuid('subscription');
    Route::put('commercial/markets/{market}/state', [ClientCommercialController::class, 'stop'])->whereUuid('market');
    Route::get('markets/{subscription}/scheduled-events', ScheduledEventController::class)->whereUuid('subscription');
    Route::post('markets/{subscription}/signal-check', NewsSignalController::class)->whereUuid('subscription');
    Route::get('markets/{subscription}/chart', [ClientMarketController::class, 'chart'])->whereUuid('subscription');
    Route::get('markets/{subscription}/replay/history', [ReplayController::class, 'history'])->whereUuid('subscription');
    Route::get('markets/{subscription}/replay/models', [ReplayController::class, 'models'])->whereUuid('subscription');
    Route::post('markets/{subscription}/replay/infer', [ReplayController::class, 'infer'])->whereUuid('subscription');
    Route::post('markets/{subscription}/replay/hypothetical', [ReplayController::class, 'hypothetical'])->whereUuid('subscription');
    Route::get('entitlements', ClientEntitlementController::class);
    Route::post('historical-prices', \App\Http\Controllers\Api\V1\HistoricalPriceController::class)->middleware('throttle:30,1,historical-prices');
    Route::get('coingecko-mappings', ClientCoinGeckoMappingController::class);
    Route::get('risk-factor', ClientRiskFactorController::class);
    Route::get('exchanges', ClientExchangeController::class);
    Route::get('exchange-market-rules', \App\Http\Controllers\Api\V1\ClientMarketRulesController::class)->middleware('throttle:20,1');
    Route::get('markets', [ClientMarketController::class, 'index']);
    Route::get('markets/{subscription}', [ClientMarketController::class, 'show'])->whereUuid('subscription');
    Route::put('markets/{subscription}/settings', [ClientMarketController::class, 'updateSettings'])->whereUuid('subscription');
    Route::get('markets/{subscription}/reports', [ClientExecutionReportController::class, 'index'])->whereUuid('subscription');
    Route::post('markets/{subscription}/reports', [ClientExecutionReportController::class, 'store'])->whereUuid('subscription');
    Route::get('markets/{subscription}/paper', [PaperTradingController::class, 'show'])->whereUuid('subscription');
    Route::post('markets/{subscription}/paper', [PaperTradingController::class, 'store'])->whereUuid('subscription');
});

Route::post('payments/webhooks/{provider}/{environment}', [CommercialPaymentController::class, 'webhook'])
    ->whereIn('provider', ['stripe', 'paypal'])->whereIn('environment', ['sandbox', 'live'])
    ->middleware('throttle:180,1,payment-webhook')->name('payments.webhook');
