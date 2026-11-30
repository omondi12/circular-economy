<?php

use App\Http\Controllers\Agent360Controller;
use App\Http\Middleware\EnsureAgent360Key;
use Illuminate\Support\Facades\Route;

/*
| Agent 360 (the RM register shared with Adam AHB Souq), server to server behind its key. Contract: docs/agent360-api.md
*/
Route::prefix('agent360/v1')->middleware([EnsureAgent360Key::class, 'throttle:60,1'])->name('api.agent360.')->group(function () {
    Route::get('agents', [Agent360Controller::class, 'index'])->name('agents.index');
    Route::get('agents/metrics', [Agent360Controller::class, 'metrics'])->name('agents.metrics');
    Route::get('agents/records', [Agent360Controller::class, 'records'])->name('agents.records');
    Route::post('agents', [Agent360Controller::class, 'store'])->name('agents.store');
    Route::get('payables', [Agent360Controller::class, 'payables'])->name('payables');
    Route::get('users/lookup', [Agent360Controller::class, 'lookupUser'])->name('users.lookup');
    Route::post('requisitions/{id}/payments', [Agent360Controller::class, 'recordRequisitionPayment'])->whereNumber('id')->name('requisitions.payments.store');
    Route::post('requisitions/payments/{key}/reverse', [Agent360Controller::class, 'reverseRequisitionPayment'])->name('requisitions.payments.reverse');
    Route::post('agents/{id}/supervisor', [Agent360Controller::class, 'setSupervisor'])->whereNumber('id')->name('agents.supervisor');
    Route::post('agents/{id}/make-supervisor', [Agent360Controller::class, 'makeSupervisor'])->whereNumber('id')->name('agents.make-supervisor');
    Route::post('agents/{id}/deactivate', [Agent360Controller::class, 'deactivate'])->whereNumber('id')->name('agents.deactivate');
    Route::post('agents/{id}/activate', [Agent360Controller::class, 'activate'])->whereNumber('id')->name('agents.activate');
    Route::post('clients/{id}/agent', [Agent360Controller::class, 'assignClient'])->where('id', '(sc|ge)-\d+')->name('clients.agent');
});

// Feed v2 (2026-11-30): the sales pipeline, approvals and job orders. v1 above stays as it is.
Route::prefix('agent360/v2')->middleware([EnsureAgent360Key::class, 'throttle:60,1'])->name('api.agent360.v2.')->group(function () {
    Route::get('records', [Agent360Controller::class, 'recordsV2'])->name('records');
});
