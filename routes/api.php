<?php

use App\Http\Controllers\api\EmployerApiController;
use App\Http\Controllers\api\PortalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| Consumed by the worker portal (labour.importer168.com). All routes require the
| X-Portal-Key header (PORTAL_API_KEY in .env on both servers).
*/

Route::prefix('portal')->middleware('portal.key')->group(function () {
    Route::post('/login', [PortalController::class, 'login'])->middleware('throttle:portal-login')->name('api.portal.login');
    Route::get('/labours/{labourModel}', [PortalController::class, 'show'])->name('api.portal.show');
    Route::get('/labours/{labourModel}/documents/{key}/link', [PortalController::class, 'documentLink'])->name('api.portal.documentLink');

    // ---- employer portal (employer.importer168.com): accounts live in company_users, managed from the admin UI
    Route::prefix('employer')->group(function () {
        Route::post('/login', [EmployerApiController::class, 'login'])->middleware('throttle:employer-login')->name('api.employer.login');
        Route::post('/login/verify', [EmployerApiController::class, 'verifyOtp'])->middleware('throttle:employer-login')->name('api.employer.verifyOtp');
        Route::post('/login/resend', [EmployerApiController::class, 'resendOtp'])->middleware('throttle:employer-login')->name('api.employer.resendOtp');
        Route::post('/staff-login', [EmployerApiController::class, 'staffLogin'])->middleware('throttle:employer-login')->name('api.employer.staffLogin');
        Route::post('/password/set', [EmployerApiController::class, 'setPassword'])->middleware('throttle:20,1')->name('api.employer.setPassword');
        Route::post('/password/forgot', [EmployerApiController::class, 'forgot'])->middleware('throttle:employer-login')->name('api.employer.forgot');

        Route::middleware('employer.token')->group(function () {
            Route::post('/logout', [EmployerApiController::class, 'logout'])->name('api.employer.logout');
            Route::get('/me', [EmployerApiController::class, 'me'])->name('api.employer.me');
            Route::get('/companies', [EmployerApiController::class, 'companies'])->name('api.employer.companies');
            Route::post('/company', [EmployerApiController::class, 'selectCompany'])->name('api.employer.selectCompany');
            Route::patch('/me', [EmployerApiController::class, 'updateMe'])->name('api.employer.updateMe');
            Route::patch('/me/two-factor', [EmployerApiController::class, 'twoFactor'])->name('api.employer.twoFactor');
            Route::patch('/me/password', [EmployerApiController::class, 'changePassword'])->name('api.employer.changePassword');
            Route::get('/reports', [EmployerApiController::class, 'reportCatalog'])->name('api.employer.reports');
            Route::post('/reports/count', [EmployerApiController::class, 'reportCount'])->middleware('throttle:60,1')->name('api.employer.reportCount');
            Route::post('/reports', [EmployerApiController::class, 'report'])->middleware('throttle:20,1')->name('api.employer.report');
            Route::get('/dashboard', [EmployerApiController::class, 'dashboard'])->name('api.employer.dashboard');
            Route::get('/workers', [EmployerApiController::class, 'workers'])->name('api.employer.workers');
            Route::get('/workers/{id}', [EmployerApiController::class, 'worker'])->whereNumber('id')->name('api.employer.worker');
            Route::get('/workers/{id}/documents/{key}/link', [EmployerApiController::class, 'documentLink'])->whereNumber('id')->name('api.employer.documentLink');
            Route::get('/documents', [EmployerApiController::class, 'documents'])->name('api.employer.documents');
            Route::get('/documents/search', [EmployerApiController::class, 'searchDocuments'])->name('api.employer.documents.search');
            Route::post('/documents/zip', [EmployerApiController::class, 'zipSelection'])->middleware('throttle:30,1')->name('api.employer.documents.zip');
            Route::post('/workers/{id}/zip', [EmployerApiController::class, 'zipLink'])->whereNumber('id')->middleware('throttle:30,1')->name('api.employer.zipLink');
            Route::get('/tickets', [EmployerApiController::class, 'tickets'])->name('api.employer.tickets');
            Route::get('/tickets/meta', [EmployerApiController::class, 'ticketMeta'])->name('api.employer.tickets.meta');
            Route::get('/tickets/unread', [EmployerApiController::class, 'ticketsUnread'])->name('api.employer.tickets.unread');
            Route::post('/tickets', [EmployerApiController::class, 'createTicket'])->middleware('throttle:20,1')->name('api.employer.tickets.create');
            Route::get('/tickets/{id}', [EmployerApiController::class, 'ticket'])->whereNumber('id')->name('api.employer.tickets.show');
            Route::post('/tickets/{id}/reply', [EmployerApiController::class, 'replyTicket'])->whereNumber('id')->middleware('throttle:30,1')->name('api.employer.tickets.reply');
            Route::post('/tickets/{id}/close', [EmployerApiController::class, 'closeTicket'])->whereNumber('id')->name('api.employer.tickets.close');
        });
    });
});
