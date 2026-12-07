<?php

use ClarionApp\PlaidIntegration\Controllers\AccountController;
use ClarionApp\PlaidIntegration\Controllers\CredentialController;
use ClarionApp\PlaidIntegration\Controllers\InvestmentController;
use ClarionApp\PlaidIntegration\Controllers\ItemController;
use ClarionApp\PlaidIntegration\Controllers\LinkTokenController;
use ClarionApp\PlaidIntegration\Controllers\LogoController;
use ClarionApp\PlaidIntegration\Controllers\RecurringController;
use ClarionApp\PlaidIntegration\Controllers\StatementController;
use ClarionApp\PlaidIntegration\Controllers\TransactionController;
use ClarionApp\PlaidIntegration\Http\Middleware\AnswersJson;
use Illuminate\Support\Facades\Route;

Route::group(['middleware'=>['auth:api'], 'prefix'=>$this->routePrefix ], function () {
    // contracts/api.md §Plaid keys
    Route::get('credentials', [CredentialController::class, 'show']);
    Route::put('credentials', [CredentialController::class, 'upsert']);
    Route::delete('credentials', [CredentialController::class, 'destroy']);

    // §Linking
    Route::post('link-token', [LinkTokenController::class, 'store']);
    Route::post('items', [ItemController::class, 'store']);

    // §Links
    Route::get('items', [ItemController::class, 'index']);
    Route::get('items/{id}', [ItemController::class, 'show']);
    Route::post('items/{id}/refresh', [ItemController::class, 'refresh']);
    Route::post('items/{id}/bank-fetch', [ItemController::class, 'fetchFromBank']);
    Route::post('items/{id}/repaired', [ItemController::class, 'repaired']);
    Route::delete('items/{id}', [ItemController::class, 'destroy']);

    // §Accounts
    Route::post('accounts/{id}/realtime-balance', [AccountController::class, 'realtimeBalance']);

    // §Transactions
    Route::get('transactions', [TransactionController::class, 'index']);

    // §Recurring
    Route::get('recurring', [RecurringController::class, 'index']);
    Route::get('recurring/{id}', [RecurringController::class, 'show'])->whereUuid('id');

    // §Investments
    Route::get('investments', [InvestmentController::class, 'index']);
    Route::get('investments/transactions', [InvestmentController::class, 'transactions']);

    // §Statements
    Route::get('statements', [StatementController::class, 'index']);
});

// Logos: its own group so AnswersJson runs before authentication (contracts/api.md §New).
Route::group(['middleware'=>[AnswersJson::class, 'auth:api'], 'prefix'=>$this->routePrefix ], function () {
    Route::get('logos/{id}', [LogoController::class, 'show'])->whereUuid('id');
    Route::get('statements/{statement}/document', [StatementController::class, 'document'])->whereUuid('statement');
});
