<?php

use App\Domain\Operations\PlatformNode;
use App\Http\Controllers\CommercialAccountController;
use App\Http\Controllers\CommercialBillingController;
use App\Http\Controllers\CommercialPaymentController;
use App\Http\Controllers\CommercialPreviewController;
use App\Http\Controllers\CreditCampaignController;
use App\Http\Controllers\CreditReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Markets\CandleTrainingController;
use App\Http\Controllers\Markets\DashboardSuggestionController;
use App\Http\Controllers\Markets\EvaluationController;
use App\Http\Controllers\Markets\HumanAnnotationController;
use App\Http\Controllers\Markets\HumanTrainingController;
use App\Http\Controllers\Markets\IntelligenceController;
use App\Http\Controllers\Markets\SubscriptionController;
use App\Http\Controllers\Markets\SuggestionController;
use App\Http\Controllers\Markets\SuggestionReviewController;
use App\Http\Controllers\Owner\ArchiveController;
use App\Http\Controllers\Owner\BillingController;
use App\Http\Controllers\Owner\CoinGeckoMappingController;
use App\Http\Controllers\Owner\CommercialController;
use App\Http\Controllers\Owner\CommercialDiagnosticsController;
use App\Http\Controllers\Owner\CommercialGrantController;
use App\Http\Controllers\Owner\CommercialPlanController;
use App\Http\Controllers\Owner\CreditPackageController;
use App\Http\Controllers\Owner\EmergencyController;
use App\Http\Controllers\Owner\FailedJobController;
use App\Http\Controllers\Owner\HistoryRecoveryController;
use App\Http\Controllers\Owner\KnowledgeActionController;
use App\Http\Controllers\Owner\MarketEventController;
use App\Http\Controllers\Owner\NewsController;
use App\Http\Controllers\Owner\PaymentProviderController;
use App\Http\Controllers\Owner\QueueJobController;
use App\Http\Controllers\Owner\ReportController;
use App\Http\Controllers\Owner\ServerSettingsController;
use App\Http\Controllers\Owner\StatusController;
use App\Http\Controllers\Owner\TournamentController;
use App\Http\Controllers\Owner\TournamentDashboardController;
use App\Http\Controllers\Owner\UserController;
use App\Http\Controllers\Owner\WorkerPolicyController;
use App\Http\Controllers\Settings;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Middleware\ConfirmFailedJobPassword;
use App\Http\Middleware\ConfirmHistoryRecoveryPassword;
use App\Http\Middleware\ConfirmQueueJobPassword;
use Illuminate\Support\Facades\Route;

if (! app(PlatformNode::class)->has('web')) {
    return;
}

Route::get('subscribe/{slug}', CommercialPreviewController::class)
    ->middleware('throttle:60,1,commercial-preview')->name('commercial.subscribe');

Route::get('/', function () {
    return view('welcome');
})->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('settings/notices', [ProfileController::class, 'notices'])->name('settings.notices');
    Route::post('settings/disclosures', [ProfileController::class, 'accept'])->name('settings.disclosures');
    Route::prefix('subscription')->name('subscription.')->middleware('throttle:45,1,commercial-account')->group(function (): void {
        Route::get('/', [CommercialAccountController::class, 'index'])->name('index');
        foreach (['priority', 'fallback', 'retain', 'replace', 'confirm', 'dismiss', 'schedule', 'cancel', 'pause', 'resume', 'currency', 'read', 'temporary'] as $action) {
            Route::post($action, [CommercialAccountController::class, $action])->name($action);
        }
    });

    Route::post('payments', [CommercialPaymentController::class, 'store'])->middleware('throttle:10,1,payment-create')->name('payments.store');
    Route::get('payments/{checkout}', [CommercialPaymentController::class, 'show'])->whereUuid('checkout')->name('payments.show');
    Route::get('billing/statement', [CreditReportController::class, 'statement'])->name('credits.statement');
    Route::post('billing/redeem', [CreditCampaignController::class, 'redeem'])->middleware('throttle:6,1,redeem')->name('credits.redeem');
    Route::get('billing', [CommercialBillingController::class, 'index'])->name('billing.index');
    Route::put('billing', [CommercialBillingController::class, 'update'])->name('billing.update');
    Route::post('billing/documents', [CommercialBillingController::class, 'bulk'])->middleware('throttle:10,1')->name('billing.bulk');
    Route::get('billing/documents/{document}', [CommercialBillingController::class, 'download'])->whereUuid('document')->name('billing.download');
    Route::post('payments/{checkout}/refresh', [CommercialPaymentController::class, 'refresh'])->whereUuid('checkout')->middleware('throttle:10,1,payment-refresh')->name('payments.refresh');

    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('dashboard/markets/{subscription}/chart', [DashboardController::class, 'chart'])
        ->middleware('throttle:30,1')->name('dashboard.chart');
    Route::get('dashboard/markets/{subscription}/chart/history', [DashboardController::class, 'history'])
        ->middleware('throttle:30,1')->name('dashboard.chart.history');
    Route::put('dashboard/markets/{subscription}/favorite', [DashboardController::class, 'favorite'])
        ->whereUuid('subscription')->middleware('throttle:30,1')->name('dashboard.favorites.store');
    Route::delete('dashboard/markets/{subscription}/favorite', [DashboardController::class, 'unfavorite'])
        ->whereUuid('subscription')->middleware('throttle:30,1')->name('dashboard.favorites.destroy');
    Route::get('dashboard/suggestions', [DashboardSuggestionController::class, 'index'])
        ->middleware('throttle:12,1')->name('dashboard.suggestions');
    Route::post('dashboard/suggestions/dismiss', [DashboardSuggestionController::class, 'store'])
        ->middleware('throttle:12,1')->name('dashboard.suggestions.dismiss');
    Route::delete('dashboard/suggestions/dismiss', [DashboardSuggestionController::class, 'destroy'])
        ->name('dashboard.suggestions.restore');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('markets', [SubscriptionController::class, 'index'])->name('markets.index');
    Route::get('markets/suggestions', [SuggestionController::class, 'index'])->middleware('throttle:12,1')->name('markets.suggestions');
    Route::get('markets/suggestions/review', [SuggestionReviewController::class, 'show'])->middleware('throttle:12,1')->name('markets.suggestions.review');
    Route::put('markets/preferences', [SuggestionController::class, 'store'])->middleware('throttle:12,1')->name('markets.preferences.store');
    Route::delete('markets/preferences', [SuggestionController::class, 'destroy'])->name('markets.preferences.destroy');
    Route::get('markets/options/{exchange}', [SubscriptionController::class, 'options'])
        ->middleware('throttle:30,1')->name('markets.options');
    Route::get('markets/{subscription}/intelligence', [IntelligenceController::class, 'show'])
        ->middleware('throttle:30,1')->name('markets.intelligence');
    Route::post('markets', [SubscriptionController::class, 'store'])->middleware('throttle:market-subscriptions')->name('markets.store');
    Route::delete('markets/{subscription}', [SubscriptionController::class, 'destroy'])->name('markets.destroy');
});

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('settings.profile.edit');
    Route::put('settings/profile', [ProfileController::class, 'update'])->name('settings.profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('settings.profile.destroy');
    Route::get('settings/password', [Settings\PasswordController::class, 'edit'])->name('settings.password.edit');
    Route::put('settings/password', [Settings\PasswordController::class, 'update'])->name('settings.password.update');
    Route::get('settings/appearance', [Settings\AppearanceController::class, 'edit'])->name('settings.appearance.edit');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/api-key', [Settings\ApiKeyController::class, 'edit'])->name('settings.api-key.edit');
    Route::post('settings/api-key', [Settings\ApiKeyController::class, 'store'])->middleware('throttle:12,1')->name('settings.api-key.store');
    Route::delete('settings/api-key/expired/{key?}', [Settings\ApiKeyController::class, 'destroyExpired'])->whereUuid('key')->middleware('throttle:30,1')->name('settings.api-key.expired.destroy');
    Route::delete('settings/api-key/revoked/{key?}', [Settings\ApiKeyController::class, 'destroyRevoked'])->whereUuid('key')->middleware('throttle:30,1')->name('settings.api-key.revoked.destroy');
    Route::delete('settings/api-key/{key}', [Settings\ApiKeyController::class, 'destroy'])->whereUuid('key')->middleware('throttle:30,1')->name('settings.api-key.destroy');
    Route::get('settings/exchange-keys', [Settings\ExchangeCredentialController::class, 'index'])->name('settings.exchange-keys.index');
    Route::put('settings/exchange-keys/{exchange}', [Settings\ExchangeCredentialController::class, 'update'])->whereUuid('exchange')->middleware('throttle:12,1')->name('settings.exchange-keys.update');
    Route::delete('settings/exchange-keys/{exchange}', [Settings\ExchangeCredentialController::class, 'destroy'])->whereUuid('exchange')->middleware('throttle:12,1')->name('settings.exchange-keys.destroy');
});

require __DIR__.'/auth.php';

Route::prefix('human-training')->name('human-training.')->middleware(['auth', 'verified', 'can:train-intelligence'])->group(function () {
    Route::get('ohlcv/{market}', [HumanAnnotationController::class, 'show'])
        ->whereUuid('market')->name('ohlcv.show');
    Route::post('ohlcv/{market}', [HumanAnnotationController::class, 'store'])
        ->whereUuid('market')->middleware('throttle:30,1')->name('ohlcv.store');
    Route::get('/', [HumanTrainingController::class, 'index'])->name('index');
    Route::get('evaluations', [EvaluationController::class, 'index'])->name('evaluations.index');
    Route::get('evaluations/{model}', [EvaluationController::class, 'show'])->whereUuid('model')->name('evaluations.show');
    Route::post('/', [HumanTrainingController::class, 'store'])->middleware('throttle:6,1,human-training-store')->name('store');
    Route::post('export', [HumanTrainingController::class, 'export'])->middleware('can:manage-server')->name('export');
    Route::post('candles', [CandleTrainingController::class, 'store'])->middleware('throttle:30,1,human-training-candles-start')->name('candles.start');
    Route::get('candles/{dataset}/history', [CandleTrainingController::class, 'history'])->whereUuid('dataset')->middleware('throttle:120,1,human-training-candles-history')->name('candles.history');
    Route::get('candles/{dataset}', [CandleTrainingController::class, 'show'])->whereUuid('dataset')->middleware('throttle:60,1,human-training-candles-show')->name('candles.show');
    Route::get('candles/{dataset}/auto-label/status', [CandleTrainingController::class, 'autoLabelStatus'])->whereUuid('dataset')->middleware('throttle:60,1,human-training-candles-auto-label-status')->name('candles.auto-label.status');
    Route::post('candles/{dataset}/auto-label', [CandleTrainingController::class, 'autoLabel'])->whereUuid('dataset')->middleware('throttle:120,1,human-training-candles-auto-label')->name('candles.auto-label');
    Route::post('candles/{dataset}/submit', [CandleTrainingController::class, 'submitLabels'])->whereUuid('dataset')->middleware('throttle:120,1,human-training-candles-submit')->name('candles.submit');
    Route::put('candles/{dataset}', [CandleTrainingController::class, 'update'])->whereUuid('dataset')->middleware('throttle:60,1,human-training-candles-update')->name('candles.update');
    Route::delete('candles/{dataset}', [CandleTrainingController::class, 'destroy'])->whereUuid('dataset')->middleware('throttle:60,1,human-training-candles-destroy')->name('candles.destroy');
    Route::get('{review}', [HumanTrainingController::class, 'show'])->whereUuid('review')->name('show');
    Route::put('{review}', [HumanTrainingController::class, 'update'])->whereUuid('review')->name('update');
});

Route::prefix('owner')->name('owner.')->middleware(['auth', 'verified', 'server-owner', 'throttle:60,1'])->group(function () {
    Route::prefix('commercial')->name('commercial.')->middleware('password.confirm')->group(function (): void {
        Route::get('diagnostics', CommercialDiagnosticsController::class)->name('diagnostics');
        Route::get('emergency', [EmergencyController::class, 'index'])->name('emergency');
        Route::post('emergency', [EmergencyController::class, 'save'])->name('emergency.save');
        Route::get('credits', [CreditReportController::class, 'owner'])->name('credits');
        Route::post('credits/grant', [CreditCampaignController::class, 'grant'])->name('credits.grant');
        Route::post('credits/campaigns', [CreditCampaignController::class, 'create'])->name('credits.create');
        Route::post('credits/campaigns/{campaign}/disable', [CreditCampaignController::class, 'disable'])->whereUuid('campaign')->name('credits.disable');
        Route::get('/', [CommercialController::class, 'index'])->name('index');
        Route::put('/', [CommercialController::class, 'update'])->name('update');
        Route::get('billing', [BillingController::class, 'index'])->name('billing.index');
        Route::put('billing', [BillingController::class, 'settings'])->name('billing.settings');
        Route::post('billing/tax-rules', [BillingController::class, 'taxRule'])->name('billing.tax-rule');
        Route::post('billing/exemptions', [BillingController::class, 'exemption'])->name('billing.exemption');
        Route::post('billing/reconcile', [BillingController::class, 'reconcile'])->name('billing.reconcile');
        Route::post('billing/refund', [BillingController::class, 'refund'])->name('billing.refund');
        Route::post('billing/reviews/{review}', [BillingController::class, 'resolve'])->where('review', '[a-f0-9]{64}')->name('billing.resolve');
        Route::get('billing/documents/{document}', [BillingController::class, 'download'])->whereUuid('document')->name('billing.download');
        Route::post('billing/documents/{document}', [BillingController::class, 'correct'])->whereUuid('document')->name('billing.correct');
        Route::get('providers', [PaymentProviderController::class, 'index'])->name('providers.index');
        Route::put('providers/{provider}/{environment}', [PaymentProviderController::class, 'update'])->whereIn('provider', ['stripe', 'paypal'])->whereIn('environment', ['sandbox', 'live'])->name('providers.update');
        Route::get('packages/{package}/edit', [CreditPackageController::class, 'edit'])->name('packages.edit');
        Route::put('packages/{package}', [CreditPackageController::class, 'update'])->name('packages.update');
        Route::get('grants', [CommercialGrantController::class, 'index'])->name('grants.index');
        Route::post('grants', [CommercialGrantController::class, 'store'])->name('grants.store');
        Route::post('grants/{grant}/revoke', [CommercialGrantController::class, 'revoke'])->whereUuid('grant')->name('grants.revoke');
        Route::post('grants/adjust', [CommercialGrantController::class, 'adjust'])->name('grants.adjust');
        Route::get('plans/create', [CommercialPlanController::class, 'create'])->name('plans.create');
        Route::post('plans', [CommercialPlanController::class, 'store'])->name('plans.store');
        Route::get('plans/{plan}/edit', [CommercialPlanController::class, 'edit'])->whereUuid('plan')->name('plans.edit');
        Route::put('plans/{plan}', [CommercialPlanController::class, 'update'])->whereUuid('plan')->name('plans.update');
    });

    Route::get('/', [ReportController::class, 'index'])->name('overview');
    Route::post('queue-backlog/benchmark', [WorkerPolicyController::class, 'benchmark'])->middleware('throttle:12,1,worker-benchmark')->name('worker-benchmark');
    Route::put('queue-backlog/worker-policy', [WorkerPolicyController::class, 'update'])->middleware('throttle:30,1,worker-policy')->name('worker-policy');
    Route::put('queue-backlog/training', [QueueJobController::class, 'training'])->middleware('throttle:30,1,queue-training')->name('queue-training');
    Route::put('queue-backlog/profile', [QueueJobController::class, 'profile'])->middleware('throttle:30,1,queue-profile')->name('queue-profile');
    Route::put('queue-backlog/assignments', [QueueJobController::class, 'assignments'])->middleware('throttle:30,1,queue-assignments')->name('queue-assignments');
    Route::post('queue-backlog/host', [QueueJobController::class, 'host'])->middleware('throttle:12,1,queue-hosts')->name('queue-host');
    Route::get('queue-backlog', [ReportController::class, 'queueBacklog'])->name('queue-backlog');
    $queueJobId = '[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}|[0-9a-f]{64}';
    Route::get('queue-jobs', [QueueJobController::class, 'index'])->name('queue-jobs.index');
    Route::get('queue-jobs/{job}', [QueueJobController::class, 'show'])->where('job', $queueJobId)->name('queue-jobs.show');
    Route::post('queue-jobs/{job}/move', [QueueJobController::class, 'move'])->where('job', $queueJobId)
        ->middleware('throttle:30,1,queue-job-moves')->name('queue-jobs.move');
    Route::delete('queue-jobs/{job}', [QueueJobController::class, 'destroy'])->where('job', $queueJobId)
        ->middleware(['throttle:12,1,queue-job-cancel', ConfirmQueueJobPassword::class])->name('queue-jobs.destroy');
    Route::get('failed-jobs/{job}', [FailedJobController::class, 'show'])->whereUuid('job')->name('failed-jobs.show');
    Route::post('failed-jobs/{job}/retry', [FailedJobController::class, 'retry'])->whereUuid('job')
        ->middleware(['throttle:12,1,failed-jobs', ConfirmFailedJobPassword::class])->name('failed-jobs.retry');
    Route::delete('failed-jobs/{job}', [FailedJobController::class, 'destroy'])->whereUuid('job')
        ->middleware(['throttle:12,1,failed-jobs', ConfirmFailedJobPassword::class])->name('failed-jobs.destroy');
    Route::get('users', [UserController::class, 'index'])->name('users');
    Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
    Route::put('users/{user}', [UserController::class, 'update'])->middleware(['password.confirm', 'throttle:12,1'])->name('users.update');
    Route::get('subscriptions', [ReportController::class, 'subscriptions'])->name('subscriptions');
    Route::get('markets/{market}', [ReportController::class, 'market'])->name('markets.show');
    Route::get('history-recovery/{market}', [HistoryRecoveryController::class, 'show'])->whereUuid('market')->name('history-recovery.show');
    Route::post('history-recovery/{market}', [HistoryRecoveryController::class, 'store'])->whereUuid('market')
        ->middleware(['throttle:6,1,history-recovery', ConfirmHistoryRecoveryPassword::class])->name('history-recovery.store');
    Route::get('intelligence', [ReportController::class, 'intelligence'])->name('intelligence');
    Route::get('tournaments', [TournamentDashboardController::class, 'index'])->name('tournaments.index');
    Route::get('tournaments/categories/{category}', [TournamentDashboardController::class, 'category'])
        ->where('category', 'market-action|market-outcome|news-relevance|news-outcome')->name('tournaments.category');
    Route::get('tournaments/news-outcome/{run}', [TournamentDashboardController::class, 'newsOutcome'])
        ->whereNumber('run')->name('tournaments.news-outcome');
    Route::get('tournaments/news-relevance/{language}/{scope}', [TournamentDashboardController::class, 'newsRelevance'])
        ->where(['language' => '[a-z]{2,12}', 'scope' => 'headline|full'])->name('tournaments.news-relevance');
    Route::get('tournaments/compare', [TournamentController::class, 'compare'])->name('tournaments.compare');
    Route::get('tournaments/legacy/{dataset}', [TournamentController::class, 'legacy'])->whereUuid('dataset')->name('tournaments.legacy');
    Route::get('tournaments/shadow/{session}', [TournamentController::class, 'shadow'])->whereUuid('session')->name('tournaments.shadow');
    Route::get('tournaments/{run}/progress', [TournamentController::class, 'progress'])->whereUuid('run')
        ->middleware('throttle:12,1,owner-tournament-progress')->name('tournaments.progress');
    Route::get('tournaments/{run}', [TournamentController::class, 'show'])->whereUuid('run')->name('tournaments.show');
    Route::post('intelligence/actions/{market}', [KnowledgeActionController::class, 'store'])
        ->whereUuid('market')->middleware('throttle:6,1,owner-knowledge-actions')->name('intelligence.action');
    Route::get('evaluations', [EvaluationController::class, 'index'])->name('evaluations.index');
    Route::get('evaluations/{model}', [EvaluationController::class, 'show'])->whereUuid('model')->name('evaluations.show');
    Route::get('market-rule-fallbacks', [\App\Http\Controllers\Owner\MarketRuleFallbackController::class, 'index'])->name('market-rule-fallbacks');
    Route::put('market-rule-fallbacks/{rule}', [\App\Http\Controllers\Owner\MarketRuleFallbackController::class, 'update'])->whereNumber('rule')->middleware(['password.confirm', 'throttle:20,1'])->name('market-rule-fallbacks.update');
    Route::get('server-settings', [ServerSettingsController::class, 'index'])->middleware('password.confirm')->name('server-settings');
    Route::put('server-settings', [ServerSettingsController::class, 'update'])->middleware(['password.confirm', 'throttle:20,1,owner-server-settings'])->name('server-settings.update');
    Route::get('status', [StatusController::class, 'index'])->name('status');
    Route::delete('status/purge', [StatusController::class, 'purge'])->middleware(['password.confirm', 'throttle:6,1,owner-status-purge'])->name('status.purge');
    Route::get('coingecko-mappings', [CoinGeckoMappingController::class, 'index'])->name('coingecko-mappings.index');
    // Named throttle prefixes isolate CoinGecko search/writes from general owner page traffic.
    // Keep writes bounded, but do not spend their 12/minute allowance on GET requests.
    Route::get('coingecko-mappings/coins', [CoinGeckoMappingController::class, 'coins'])->middleware('throttle:30,1,owner-coingecko-search')->name('coingecko-mappings.coins');
    Route::put('coingecko-mappings/{mapping}', [CoinGeckoMappingController::class, 'update'])->middleware('throttle:12,1,owner-coingecko-write')->name('coingecko-mappings.update');
    Route::delete('coingecko-mappings/{mapping}', [CoinGeckoMappingController::class, 'destroy'])->middleware('throttle:12,1,owner-coingecko-write')->name('coingecko-mappings.destroy');
    Route::get('intelligence/{model}', [ReportController::class, 'model'])->name('intelligence.show');
    Route::get('news', [NewsController::class, 'index'])->name('news');
    Route::post('news', [NewsController::class, 'review'])->middleware('throttle:20,1,news-review')->name('news.review');
    Route::get('events', [MarketEventController::class, 'index'])->name('events');
    Route::put('events/{candidate}', [MarketEventController::class, 'update'])->whereUuid('candidate')->name('events.update');
    Route::get('access', [ReportController::class, 'access'])->name('access');
    Route::get('archives', [ArchiveController::class, 'index'])->name('archives');
    Route::post('archives/archive', [ArchiveController::class, 'archive'])->middleware('throttle:6,1')->name('archives.archive');
    Route::post('archives/verify', [ArchiveController::class, 'verify'])->middleware('throttle:6,1')->name('archives.verify');
    Route::post('archives/rebuild', [ArchiveController::class, 'rebuild'])->middleware('throttle:2,1')->name('archives.rebuild');
    Route::post('archives/restore', [ArchiveController::class, 'restore'])->middleware(['password.confirm', 'throttle:6,1'])->name('archives.restore');
    Route::post('archives/export', [ArchiveController::class, 'export'])->middleware(['password.confirm', 'throttle:2,1'])->name('archives.export');
    Route::post('archives/import', [ArchiveController::class, 'import'])->middleware(['password.confirm', 'throttle:2,1'])->name('archives.import');
    Route::post('archives/import/{transfer}/part', [ArchiveController::class, 'uploadImportPart'])->whereUuid('transfer')->middleware('password.confirm')->name('archives.import.part');
    Route::post('archives/import/{transfer}/begin', [ArchiveController::class, 'beginImport'])->whereUuid('transfer')->middleware('password.confirm')->name('archives.import.begin');
    Route::get('archives/portable/{transfer}/manifest', [ArchiveController::class, 'downloadManifest'])->whereUuid('transfer')->middleware('password.confirm')->name('archives.portable.manifest');
    Route::get('archives/portable/{transfer}/parts/{sequence}', [ArchiveController::class, 'downloadPart'])->whereUuid('transfer')->whereNumber('sequence')->middleware('password.confirm')->name('archives.portable.part');
});
