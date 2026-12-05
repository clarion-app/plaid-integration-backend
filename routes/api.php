<?php

use ClarionApp\PlaidIntegration\Controllers\CredentialController;
use ClarionApp\PlaidIntegration\Controllers\ItemController;
use ClarionApp\PlaidIntegration\Controllers\LinkTokenController;
use ClarionApp\PlaidIntegration\Controllers\TransactionController;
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
    Route::post('items/{id}/repaired', [ItemController::class, 'repaired']);
    Route::delete('items/{id}', [ItemController::class, 'destroy']);

    // §Transactions
    Route::get('transactions', [TransactionController::class, 'index']);
});
