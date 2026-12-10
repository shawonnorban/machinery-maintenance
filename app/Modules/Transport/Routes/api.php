<?php

declare(strict_types=1);

use App\Modules\Transport\Http\Controllers\Api\TmsAdvanceApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsBillPostingApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsCorrectionApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsDriverAppApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsDriverPayApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsMeterChangeApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsDutyApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsMaintenanceApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsMaintenanceBillApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsOptionsApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsPhotoApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsRentalBillApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsReportApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsRequestApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsScheduleApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsTripApiController;
use App\Modules\Transport\Http\Controllers\Api\TmsWorkshopApiController;
use Illuminate\Support\Facades\Route;

/*
 * Transport (AnnotechERP 39). The fleet lists (vehicles, papers, tyres and
 * batteries, drivers, vendors, contracts, destinations, settings) live in the
 * ERP resource registry (`/erp/transport-*`); the maintenance bills, the
 * requests and trips (step 2, addressed by their numbers) and the vehicle
 * schedule here.
 */
// The drivers' app (step 4): sign in by Company Code, driver ID and PIN.
Route::middleware('throttle:10,1')->post('/transport/mobile/sign-in', [TmsDriverAppApiController::class, 'signIn'])->name('transport.mobile.sign-in');

Route::middleware(['api.auth', 'throttle:api'])->group(function (): void {
    Route::get('/transport/mobile/me', [TmsDriverAppApiController::class, 'me'])->name('transport.mobile.me');
    Route::get('/transport/mobile/today', [TmsDriverAppApiController::class, 'today'])->name('transport.mobile.today');
    Route::post('/transport/mobile/pin', [TmsDriverAppApiController::class, 'changePin'])->name('transport.mobile.pin');
    Route::post('/transport/mobile/sign-out', [TmsDriverAppApiController::class, 'signOut'])->name('transport.mobile.sign-out');
    // Part 2: what the driver does — the same actions as the web's, under the app's own names (its token opens only these).
    Route::post('/transport/mobile/photos', TmsPhotoApiController::class)->name('transport.mobile.photos');
    Route::post('/transport/mobile/trips/{trip}/accept', [TmsTripApiController::class, 'accept'])->name('transport.mobile.trips.accept');
    Route::post('/transport/mobile/trips/{trip}/start', [TmsTripApiController::class, 'start'])->name('transport.mobile.trips.start');
    Route::post('/transport/mobile/trips/{trip}/complete', [TmsTripApiController::class, 'complete'])->name('transport.mobile.trips.complete');
    Route::post('/transport/mobile/trips/{trip}/expenses', [TmsTripApiController::class, 'addExpense'])->name('transport.mobile.trips.expenses');
    Route::post('/transport/mobile/duties', [TmsDutyApiController::class, 'start'])->name('transport.mobile.duties.start');
    Route::post('/transport/mobile/duties/{duty}/end', [TmsDutyApiController::class, 'end'])->name('transport.mobile.duties.end');
    Route::post('/transport/mobile/fuel', [TmsDriverAppApiController::class, 'fuel'])->name('transport.mobile.fuel');
    Route::post('/transport/mobile/breakdown', [TmsMaintenanceApiController::class, 'open'])->name('transport.mobile.breakdown');
    Route::get('/transport/mobile/pay', [TmsDriverAppApiController::class, 'pay'])->name('transport.mobile.pay');
    Route::get('/transport/mobile/trips', [TmsDriverAppApiController::class, 'trips'])->name('transport.mobile.trips');
    Route::post('/transport/mobile/profile', [TmsDriverAppApiController::class, 'updateProfile'])->name('transport.mobile.profile');
    Route::get('/transport/mobile/files/{file}', [TmsDriverAppApiController::class, 'file'])->name('transport.mobile.file');
    Route::post('/transport/drivers/{driver}/app-pin', [TmsDriverAppApiController::class, 'appPin'])->name('transport.drivers.app-pin');
    Route::delete('/transport/drivers/{driver}/app-pin', [TmsDriverAppApiController::class, 'revoke'])->name('transport.drivers.app-revoke');
    Route::get('/transport/options', TmsOptionsApiController::class)->name('transport.options');
    Route::get('/transport/maintenance-bills', [TmsMaintenanceBillApiController::class, 'index'])->name('transport.bills.index');
    // Corrections (2026-12-03): edit or cancel while still Transport's, with the reason; take a hand-over back first; every step logged.
    Route::get('/transport/corrections/{entity}/{id}', [TmsCorrectionApiController::class, 'history'])->name('transport.corrections.history');
    Route::patch('/transport/maintenance-bills/{bill}', [TmsCorrectionApiController::class, 'editBill'])->name('transport.bills.edit');
    Route::post('/transport/maintenance-bills/{bill}/cancel', [TmsCorrectionApiController::class, 'cancelBill'])->name('transport.bills.cancel');
    Route::patch('/transport/maintenance/{job}', [TmsCorrectionApiController::class, 'editJob'])->name('transport.maintenance.edit');
    Route::post('/transport/maintenance/{job}/cancel', [TmsCorrectionApiController::class, 'cancelJob'])->name('transport.maintenance.cancel');
    Route::patch('/transport/trips/{trip}/correct', [TmsCorrectionApiController::class, 'editTrip'])->name('transport.trips.correct');
    Route::patch('/transport/duties/{duty}/correct', [TmsCorrectionApiController::class, 'editDuty'])->name('transport.duties.correct');
    Route::post('/transport/rental-bills/{bill}/reopen', [TmsCorrectionApiController::class, 'reopenRentalBill'])->name('transport.rental-bills.reopen');
    Route::post('/transport/driver-pay/{pay}/reopen', [TmsCorrectionApiController::class, 'reopenDriverPay'])->name('transport.driver-pay.reopen');
    Route::post('/transport/advances/{advance}/reopen', [TmsCorrectionApiController::class, 'reopenAdvance'])->name('transport.advances.reopen');
    // Bills posted to Accounts (2026-12-03): posting = handing them over, on a posting list; undo with a reason; history.
    Route::post('/transport/maintenance-bills/post', [TmsBillPostingApiController::class, 'post'])->name('transport.bills.post');
    Route::get('/transport/maintenance-bills/postings', [TmsBillPostingApiController::class, 'lists'])->name('transport.bills.postings');
    Route::get('/transport/maintenance-bills/postings/{no}', [TmsBillPostingApiController::class, 'show'])->name('transport.bills.postings.show');
    Route::post('/transport/maintenance-bills/{bill}/undo', [TmsBillPostingApiController::class, 'undo'])->name('transport.bills.undo');
    Route::get('/transport/maintenance-bills/{bill}/posting', [TmsBillPostingApiController::class, 'history'])->name('transport.bills.posting');
    Route::get('/transport/maintenance-bills/filters', [TmsMaintenanceBillApiController::class, 'filters'])->name('transport.bills.filters');
    Route::get('/transport/maintenance-bills/statement', [TmsMaintenanceBillApiController::class, 'statement'])->name('transport.bills.statement');
    Route::get('/transport/maintenance-bills/export', [TmsMaintenanceBillApiController::class, 'export'])->name('transport.bills.export');
    Route::get('/transport/maintenance-bills/summary', [TmsMaintenanceBillApiController::class, 'summary'])->name('transport.bills.summary');
    Route::get('/transport/maintenance-bills/{bill}', [TmsMaintenanceBillApiController::class, 'show'])->name('transport.bills.show');

    Route::get('/transport/requests', [TmsRequestApiController::class, 'index'])->name('transport.requests.index');
    Route::post('/transport/requests', [TmsRequestApiController::class, 'store'])->name('transport.requests.store');
    Route::get('/transport/requests/{no}', [TmsRequestApiController::class, 'show'])->name('transport.requests.show');
    Route::post('/transport/requests/{no}/cancel', [TmsRequestApiController::class, 'cancel'])->name('transport.requests.cancel');
    Route::post('/transport/requests/{no}/reject', [TmsRequestApiController::class, 'reject'])->name('transport.requests.reject');

    Route::get('/transport/trips', [TmsTripApiController::class, 'index'])->name('transport.trips.index');
    Route::get('/transport/trips/check', [TmsTripApiController::class, 'check'])->name('transport.trips.check');
    Route::post('/transport/trips', [TmsTripApiController::class, 'store'])->name('transport.trips.store');
    Route::get('/transport/trips/{trip}', [TmsTripApiController::class, 'show'])->name('transport.trips.show');
    Route::patch('/transport/trips/{trip}', [TmsTripApiController::class, 'update'])->name('transport.trips.update');
    Route::post('/transport/trips/{trip}/accept', [TmsTripApiController::class, 'accept'])->name('transport.trips.accept');
    Route::post('/transport/trips/{trip}/start', [TmsTripApiController::class, 'start'])->name('transport.trips.start');
    Route::post('/transport/trips/{trip}/complete', [TmsTripApiController::class, 'complete'])->name('transport.trips.complete');
    Route::post('/transport/trips/{trip}/cancel', [TmsTripApiController::class, 'cancel'])->name('transport.trips.cancel');
    Route::post('/transport/trips/{trip}/no-show/{requestNo}', [TmsTripApiController::class, 'noShow'])->name('transport.trips.no-show');
    Route::post('/transport/trips/{trip}/expenses', [TmsTripApiController::class, 'addExpense'])->name('transport.trips.expenses.store');
    Route::delete('/transport/trips/{trip}/expenses/{expense}', [TmsTripApiController::class, 'removeExpense'])->name('transport.trips.expenses.destroy');

    Route::get('/transport/schedule', TmsScheduleApiController::class)->name('transport.schedule');

    Route::post('/transport/photos', TmsPhotoApiController::class)->name('transport.photos.store');
    Route::get('/transport/duties', [TmsDutyApiController::class, 'index'])->name('transport.duties.index');
    Route::post('/transport/duties', [TmsDutyApiController::class, 'start'])->name('transport.duties.start');
    Route::post('/transport/duties/{duty}/end', [TmsDutyApiController::class, 'end'])->name('transport.duties.end');

    // Step 3: costs.
    Route::get('/transport/maintenance', [TmsMaintenanceApiController::class, 'index'])->name('transport.maintenance.index');
    Route::post('/transport/maintenance', [TmsMaintenanceApiController::class, 'open'])->name('transport.maintenance.open');
    Route::get('/transport/maintenance/{job}', [TmsMaintenanceApiController::class, 'show'])->name('transport.maintenance.show');
    Route::post('/transport/maintenance/{job}/close', [TmsMaintenanceApiController::class, 'close'])->name('transport.maintenance.close');
    Route::get('/transport/rental-bills', [TmsRentalBillApiController::class, 'index'])->name('transport.rental-bills.index');
    Route::post('/transport/rental-bills/generate', [TmsRentalBillApiController::class, 'generate'])->name('transport.rental-bills.generate');
    Route::patch('/transport/rental-bills/{bill}', [TmsRentalBillApiController::class, 'update'])->name('transport.rental-bills.update');
    Route::post('/transport/rental-bills/{bill}/approve', [TmsRentalBillApiController::class, 'approve'])->name('transport.rental-bills.approve');
    Route::post('/transport/rental-bills/{bill}/pay', [TmsRentalBillApiController::class, 'pay'])->name('transport.rental-bills.pay');
    Route::get('/transport/driver-pay', [TmsDriverPayApiController::class, 'index'])->name('transport.driver-pay.index');
    Route::post('/transport/driver-pay/generate', [TmsDriverPayApiController::class, 'generate'])->name('transport.driver-pay.generate');
    Route::post('/transport/driver-pay/payroll', [TmsDriverPayApiController::class, 'payroll'])->name('transport.driver-pay.payroll');
    Route::post('/transport/driver-pay/{pay}/approve', [TmsDriverPayApiController::class, 'approve'])->name('transport.driver-pay.approve');
    Route::post('/transport/driver-pay/{pay}/pay', [TmsDriverPayApiController::class, 'pay'])->name('transport.driver-pay.pay');
    Route::post('/transport/workshops/{workshop}/merge', [TmsWorkshopApiController::class, 'merge'])->name('transport.workshops.merge');
    Route::get('/transport/advances', [TmsAdvanceApiController::class, 'index'])->name('transport.advances.index');
    Route::post('/transport/advances', [TmsAdvanceApiController::class, 'store'])->name('transport.advances.store');
    Route::get('/transport/advances/{advance}', [TmsAdvanceApiController::class, 'show'])->name('transport.advances.show');
    Route::put('/transport/advances/{advance}/items', [TmsAdvanceApiController::class, 'items'])->name('transport.advances.items');
    Route::post('/transport/advances/{advance}/lines', [TmsAdvanceApiController::class, 'addLine'])->name('transport.advances.lines.store');
    Route::delete('/transport/advances/{advance}/lines/{line}', [TmsAdvanceApiController::class, 'removeLine'])->name('transport.advances.lines.destroy');
    Route::post('/transport/advances/{advance}/settle', [TmsAdvanceApiController::class, 'settle'])->name('transport.advances.settle');
    // Step 5: reports.
    Route::get('/transport/dashboard', [TmsReportApiController::class, 'dashboard'])->name('transport.dashboard');
    Route::get('/transport/reports/costs', [TmsReportApiController::class, 'costs'])->name('transport.reports.costs');
    Route::get('/transport/reports/fuel', [TmsReportApiController::class, 'fuel'])->name('transport.reports.fuel');
    Route::get('/transport/reports/drivers', [TmsReportApiController::class, 'drivers'])->name('transport.reports.drivers');
    Route::get('/transport/reports/departments', [TmsReportApiController::class, 'departments'])->name('transport.reports.departments');
    Route::get('/transport/meter-changes', [TmsMeterChangeApiController::class, 'index'])->name('transport.meter-changes.index');
    Route::post('/transport/meter-changes', [TmsMeterChangeApiController::class, 'store'])->name('transport.meter-changes.store');
    Route::post('/transport/meter-changes/{change}/approve', [TmsMeterChangeApiController::class, 'approve'])->name('transport.meter-changes.approve');
    Route::post('/transport/meter-changes/{change}/reject', [TmsMeterChangeApiController::class, 'reject'])->name('transport.meter-changes.reject');
});
