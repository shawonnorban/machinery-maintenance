<?php

declare(strict_types=1);

use App\Modules\PostBudget\Http\Controllers\Api\BudgetApiController;
use App\Modules\PostBudget\Http\Controllers\Api\ImportApiController;
use App\Modules\PostBudget\Http\Controllers\Api\IssueApiController;
use App\Modules\PostBudget\Http\Controllers\Api\ReportApiController;
use App\Modules\PostBudget\Http\Controllers\Api\StatementApiController;
use App\Modules\PostBudget\Http\Controllers\Api\StatementColumnApiController;
use Illuminate\Support\Facades\Route;

/*
 * Post-Budget (AnnotechERP 41): a contract's budget (step 1) — Order
 * Summary's contracts and their jobs for the picker, the budgets, one by its
 * number, its audit log. Import (step 2), Issue (step 3) and the Statement
 * (step 4) come next.
 */

Route::middleware(['api.auth', 'throttle:api'])->prefix('post-budget')->name('post-budget.')->group(function (): void {
    Route::get('/meta', [BudgetApiController::class, 'meta'])->name('meta');
    // From an approved Pre-Budget (user, 2026-12-07).
    Route::get('/pre-budgets', [BudgetApiController::class, 'preBudgets'])->name('pre-budgets');
    Route::get('/pre-budgets/awaiting', [BudgetApiController::class, 'awaiting'])->name('pre-budgets.awaiting');
    Route::get('/pre-budgets/{no}', [BudgetApiController::class, 'preBudgetJobs'])->name('pre-budgets.show');
    Route::get('/contracts', [BudgetApiController::class, 'contracts'])->name('contracts');
    Route::get('/contracts/jobs', [BudgetApiController::class, 'contractJobs'])->name('contracts.jobs');
    Route::get('/budgets', [BudgetApiController::class, 'index'])->name('budgets.index');
    Route::post('/budgets', [BudgetApiController::class, 'store'])->name('budgets.store');
    Route::get('/budgets/{no}', [BudgetApiController::class, 'show'])->name('budgets.show');
    Route::get('/budgets/{no}/history', [BudgetApiController::class, 'history'])->name('budgets.history');
    Route::patch('/budgets/{no}', [BudgetApiController::class, 'update'])->name('budgets.update');
    Route::delete('/budgets/{no}', [BudgetApiController::class, 'destroy'])->name('budgets.destroy');
    // Step 6: the revise after the pre-budget's, and the revisions kept.
    Route::get('/budgets/{no}/revise', [BudgetApiController::class, 'revisePreview'])->name('budgets.revise.preview');
    Route::post('/budgets/{no}/revise', [BudgetApiController::class, 'revise'])->name('budgets.revise');
    Route::get('/budgets/{no}/revisions', [BudgetApiController::class, 'revisions'])->name('budgets.revisions');
    // Accessories edited by hand (2026-12-08): the master lists, and every line of the budget saved.
    Route::get('/accessory-options', [BudgetApiController::class, 'accessoryOptions'])->name('accessory-options');
    Route::put('/budgets/{no}/accessories', [BudgetApiController::class, 'saveAccessories'])->name('budgets.accessories');
    // Step 7: close when the contract is done, and reopen.
    Route::post('/budgets/{no}/close', [BudgetApiController::class, 'close'])->name('budgets.close');
    Route::post('/budgets/{no}/reopen', [BudgetApiController::class, 'reopen'])->name('budgets.reopen');
    // Accessories Import (step 2): the workbook kept under a token, a sheet previewed against a budget, then imported.
    Route::post('/import/upload', [ImportApiController::class, 'upload'])->name('import.upload');
    Route::post('/budgets/{no}/import/preview', [ImportApiController::class, 'preview'])->name('import.preview');
    Route::post('/budgets/{no}/import', [ImportApiController::class, 'commit'])->name('import.commit');
    Route::delete('/budgets/{no}/accessories', [ImportApiController::class, 'clear'])->name('budgets.accessories.clear');
    // Issue (step 3): a contract laid out for issue, the suppliers, an issue, its cancel, and the Issue Log.
    Route::get('/issue/contracts', [IssueApiController::class, 'contracts'])->name('issue.contracts');
    Route::get('/issue/contract', [IssueApiController::class, 'contract'])->name('issue.contract');
    Route::get('/issue/suppliers', [IssueApiController::class, 'suppliers'])->name('issue.suppliers');
    Route::get('/issues', [IssueApiController::class, 'issueLog'])->name('issues.index');
    Route::post('/issues', [IssueApiController::class, 'store'])->name('issues.store');
    Route::post('/issues/{no}/cancel', [IssueApiController::class, 'cancel'])->name('issues.cancel');
    // Statement (step 4): Order Summary's sheet on the budgets, and its Column Setup.
    Route::get('/reports/pending', [ReportApiController::class, 'pending'])->name('reports.pending');
    // Pre vs Post vs Issued (step 5).
    Route::get('/reports/compare', [ReportApiController::class, 'compare'])->name('reports.compare');
    Route::get('/reports/compare/excel', [ReportApiController::class, 'compareExcel'])->name('reports.compare.excel');
    Route::get('/reports/compare/pdf', [ReportApiController::class, 'comparePdf'])->name('reports.compare.pdf');
    Route::get('/reports/compare/{no}', [ReportApiController::class, 'compareBudget'])->name('reports.compare.budget');
    Route::get('/dashboard', [ReportApiController::class, 'dashboard'])->name('dashboard');
    Route::get('/statement/meta', [StatementApiController::class, 'meta'])->name('statement.meta');
    Route::get('/statement/distinct', [StatementApiController::class, 'distinct'])->name('statement.distinct');
    Route::get('/statement/export', [StatementApiController::class, 'export'])->name('statement.export');
    Route::get('/statement', [StatementApiController::class, 'index'])->name('statement.index');
    Route::patch('/statement', [StatementApiController::class, 'update'])->name('statement.update');
    Route::get('/columns', [StatementColumnApiController::class, 'index'])->name('columns.index');
    Route::get('/columns/history', [StatementColumnApiController::class, 'history'])->name('columns.history');
    Route::post('/columns/check', [StatementColumnApiController::class, 'check'])->name('columns.check');
    Route::post('/columns', [StatementColumnApiController::class, 'store'])->name('columns.store');
    Route::put('/columns/freeze', [StatementColumnApiController::class, 'freeze'])->name('columns.freeze');
    Route::patch('/columns/{key}', [StatementColumnApiController::class, 'update'])->name('columns.update');
    Route::patch('/columns/{key}/visibility', [StatementColumnApiController::class, 'visibility'])->name('columns.visibility');
    Route::delete('/columns/{key}', [StatementColumnApiController::class, 'destroy'])->name('columns.destroy');
    Route::post('/groups', [StatementColumnApiController::class, 'storeGroup'])->name('groups.store');
    Route::patch('/groups/{group}', [StatementColumnApiController::class, 'updateGroup'])->name('groups.update');
});
