<?php

declare(strict_types=1);

use App\Http\Controllers\Account\AccountSecurityController;
use App\Http\Controllers\Admin\PlatformAdminController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\HouseAccountController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CashAndAuditController;
use App\Http\Controllers\ChannelManagerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FrontDeskController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\DirectBookingController;
use App\Http\Controllers\GuestBookingController;
use App\Http\Controllers\GuestEmailController;
use App\Http\Controllers\GuestEmailSettingsController;
use App\Http\Controllers\LocalCheckoutController;
use App\Http\Controllers\BillingIdentityController;
use App\Http\Controllers\CardHoldController;
use App\Http\Controllers\CatalogImportController;
use App\Http\Controllers\CatalogItemController;
use App\Http\Controllers\FolioController;
use App\Http\Controllers\GuestComplianceController;
use App\Http\Controllers\GuestProfileController;
use App\Http\Controllers\HealthCheckController;
use App\Http\Controllers\HousekeepingController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\MarketSegmentController;
use App\Http\Controllers\AllotmentController;
use App\Http\Controllers\BookingPolicyController;
use App\Http\Controllers\BookingSourceReportController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\ForecastReportController;
use App\Http\Controllers\ManagerReportController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\OperationsHubController;
use App\Http\Controllers\OtaWebhookController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\RateCalendarController;
use App\Http\Controllers\PromoCodeController;
use App\Http\Controllers\PropertyLogoController;
use App\Http\Controllers\RatesAndSettingsController;
use App\Http\Controllers\RoomTypePhotoController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\ReservationImportController;
use App\Http\Controllers\TapeChartController;
use App\Http\Controllers\TaxRuleController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StayRulesController;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureStaffPermission;
use Illuminate\Support\Facades\Route;

Route::get('/', static fn () => redirect()->route('dashboard.index'));

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
    Route::get('/login/two-factor', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/login/two-factor', [TwoFactorChallengeController::class, 'store'])->middleware('throttle:login')->name('two-factor.store');
});

Route::middleware(['auth'])->group(function (): void {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Own account security (2FA); available to every signed-in user, regardless of role.
    Route::get('/account/security', [AccountSecurityController::class, 'show'])->name('account.security');
    Route::post('/account/two-factor', [AccountSecurityController::class, 'start'])->name('account.two-factor.start');
    Route::middleware('throttle:6,1')->group(function (): void {
        Route::post('/account/two-factor/confirm', [AccountSecurityController::class, 'confirm'])->name('account.two-factor.confirm');
        Route::post('/account/two-factor/disable', [AccountSecurityController::class, 'disable'])->name('account.two-factor.disable');
        Route::post('/account/two-factor/recovery-codes', [AccountSecurityController::class, 'regenerateRecoveryCodes'])->name('account.two-factor.recovery-codes');
    });
    Route::post('/properties/switch', [RatesAndSettingsController::class, 'switchProperty'])->name('properties.switch');

    Route::middleware(EnsureStaffPermission::class.':view_dashboard')->group(function (): void {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');
        Route::get('/property/logo', [PropertyLogoController::class, 'show'])->name('property.logo');
    });

    Route::middleware(EnsureStaffPermission::class.':manage_operations')->group(function (): void {
        Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar.index');
        Route::get('/tape-chart', [TapeChartController::class, 'index'])->name('tape-chart.index');
        Route::post('/tape-chart/move', [TapeChartController::class, 'move'])->name('tape-chart.move');
        Route::post('/tape-chart/quick-book', [TapeChartController::class, 'quickBook'])->name('tape-chart.quick-book');

        Route::get('/reservations', [ReservationController::class, 'index'])->name('reservations.index');
        Route::post('/reservations', [ReservationController::class, 'store'])->name('reservations.store');
        Route::get('/reservations/guest-lookup', [ReservationController::class, 'guestLookup'])->name('reservations.guest-lookup');
        Route::get('/reservations/taken-rooms', [ReservationController::class, 'takenRooms'])->name('reservations.taken-rooms');
        Route::get('/reservations/{reservation}', [ReservationController::class, 'show'])->whereNumber('reservation')->name('reservations.show');
        Route::post('/reservations/{reservation}/dates', [ReservationController::class, 'changeDates'])->whereNumber('reservation')->name('reservations.dates');
        Route::post('/reservations/{reservation}/rooms/{reservationRoom}/move', [ReservationController::class, 'moveRoom'])
            ->whereNumber(['reservation', 'reservationRoom'])
            ->name('reservations.rooms.move');
        Route::post('/reservations/{reservation}/rooms', [ReservationController::class, 'addRoom'])->whereNumber('reservation')->name('reservations.rooms.store');
        Route::post('/reservations/{reservation}/rooms/{reservationRoom}/release', [ReservationController::class, 'releaseRoom'])
            ->whereNumber(['reservation', 'reservationRoom'])
            ->name('reservations.rooms.release');
        Route::post('/reservations/{reservation}/folios/per-room', [ReservationController::class, 'splitFoliosPerRoom'])
            ->whereNumber('reservation')
            ->name('reservations.folios.per-room');
        Route::post('/reservations/{reservation}/details', [ReservationController::class, 'updateDetails'])->whereNumber('reservation')->name('reservations.details');
        Route::post('/reservations/{reservation}/emails/confirmation', [GuestEmailController::class, 'sendConfirmation'])->whereNumber('reservation')->name('reservations.emails.confirmation');
        Route::post('/reservations/{reservation}/guest', [ReservationController::class, 'updatePrimaryGuest'])->whereNumber('reservation')->name('reservations.guest');
        Route::post('/reservations/{reservation}/guests', [ReservationController::class, 'addGuest'])->whereNumber('reservation')->name('reservations.guests.store');
        Route::post('/reservations/{reservation}/guests/{guest}/remove', [ReservationController::class, 'removeGuest'])
            ->whereNumber(['reservation', 'guest'])
            ->name('reservations.guests.remove');
        Route::get('/front-desk', [FrontDeskController::class, 'index'])->name('front-desk.index');
        Route::get('/reservations/{reservation}/check-in', [FrontDeskController::class, 'checkInWizard'])->whereNumber('reservation')->name('reservations.check-in.wizard');
        Route::post('/reservations/{reservation}/check-in', [FrontDeskController::class, 'checkIn'])->whereNumber('reservation')->name('reservations.check-in');
        Route::post('/reservations/{reservation}/check-in/card-hold', [FrontDeskController::class, 'requestCheckInHold'])->whereNumber('reservation')->name('reservations.check-in.card-hold');
        Route::get('/reservations/{reservation}/check-out', [FrontDeskController::class, 'checkOutPage'])->whereNumber('reservation')->name('reservations.check-out.page');
        Route::post('/reservations/{reservation}/check-out', [FrontDeskController::class, 'checkOut'])->whereNumber('reservation')->name('reservations.check-out');
        Route::post('/reservations/{reservation}/check-out/payments', [FrontDeskController::class, 'takePayment'])->whereNumber('reservation')->name('reservations.check-out.payments');
        Route::post('/reservations/{reservation}/check-out/late-fee', [FrontDeskController::class, 'lateCheckOutFee'])->whereNumber('reservation')->name('reservations.check-out.late-fee');
        Route::post('/reservations/{reservation}/check-out/items', [FrontDeskController::class, 'sellItemAtCheckOut'])->whereNumber('reservation')->name('reservations.check-out.items');
        Route::post('/reservations/{reservation}/check-out/card-holds/{transaction}/capture', [FrontDeskController::class, 'captureHoldAtCheckOut'])
            ->whereNumber(['reservation', 'transaction'])->name('reservations.check-out.card-holds.capture');
        Route::post('/reservations/{reservation}/check-out/card-holds/{transaction}/release', [FrontDeskController::class, 'releaseHoldAtCheckOut'])
            ->whereNumber(['reservation', 'transaction'])->name('reservations.check-out.card-holds.release');
        Route::get('/reservations/{reservation}/folios/{folio}/receipt', [FrontDeskController::class, 'receipt'])
            ->whereNumber(['reservation', 'folio'])
            ->name('reservations.folios.receipt');
        Route::post('/reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])->name('reservations.cancel');
        Route::post('/reservations/{reservation}/no-show', [ReservationController::class, 'noShow'])->name('reservations.no-show');

        Route::post('/operations/maintenance', [OperationsHubController::class, 'storeTicket'])->name('operations.maintenance.store');
        Route::post('/operations/maintenance/{ticket}/resolve', [OperationsHubController::class, 'resolveTicket'])->name('operations.maintenance.resolve');
    });

    Route::middleware(EnsureStaffPermission::class.':manage_finance')->group(function (): void {
        Route::get('/folios/{folio}', [FolioController::class, 'show'])->name('folios.show');
        Route::post('/folios/{folio}/payments', [FolioController::class, 'recordPayment'])->name('folios.payments');
        Route::post('/folios/{folio}/refunds', [FolioController::class, 'recordRefund'])->name('folios.refunds');
        Route::post('/folio-entries/{entry}/reverse', [FolioController::class, 'reverse'])->name('folios.reverse');
        Route::post('/folio-entries/{entry}/discount', [FolioController::class, 'discount'])->whereNumber('entry')->name('folios.discount');
        Route::post('/folios/{folio}/charges', [FolioController::class, 'addCharge'])->name('folios.charges.store');
        Route::post('/folios/{folio}/items', [FolioController::class, 'postItem'])->whereNumber('folio')->name('folios.items.store');
        Route::post('/folios/{folio}/split', [FolioController::class, 'split'])->name('folios.split');
        Route::post('/folios/entries/{entry}/transfer', [FolioController::class, 'transfer'])->name('folios.entries.transfer');
        Route::get('/folios/{folio}/invoice', [FolioController::class, 'invoice'])->name('folios.invoice');
        Route::post('/folios/{folio}/invoices', [InvoiceController::class, 'store'])->whereNumber('folio')->name('folios.invoices.store');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->name('invoices.show');
        Route::post('/invoices/{invoice}/void', [InvoiceController::class, 'void'])->whereNumber('invoice')->name('invoices.void');
        Route::post('/folios/{folio}/payment-links', [FolioController::class, 'createPaymentLink'])->name('folios.payment-links.store');
        Route::post('/folios/{folio}/payment-links/{transaction}/cancel', [FolioController::class, 'cancelPaymentLink'])
            ->whereNumber(['folio', 'transaction'])
            ->name('folios.payment-links.cancel');
        Route::post('/folios/{folio}/card-holds', [CardHoldController::class, 'store'])
            ->whereNumber('folio')
            ->name('folios.card-holds.store');
        Route::post('/folios/{folio}/card-holds/{transaction}/capture', [CardHoldController::class, 'capture'])
            ->whereNumber(['folio', 'transaction'])
            ->name('folios.card-holds.capture');
        Route::post('/folios/{folio}/card-holds/{transaction}/release', [CardHoldController::class, 'release'])
            ->whereNumber(['folio', 'transaction'])
            ->name('folios.card-holds.release');
        Route::post('/folios/{folio}/online-payments/{transaction}/refund', [CardHoldController::class, 'refund'])
            ->whereNumber(['folio', 'transaction'])
            ->name('folios.online-payments.refund');
        Route::post('/operations/payments', [OperationsHubController::class, 'createPaymentLink'])->name('operations.payments.store');

        Route::get('/reports/analytics', [AnalyticsController::class, 'index'])->name('reports.analytics');
        Route::get('/reports/manager', [ManagerReportController::class, 'index'])->name('reports.manager');
        Route::get('/reports/analytics/export', [AnalyticsController::class, 'exportCsv'])->name('reports.analytics.export');
        Route::get('/reports/finance', [FinanceReportController::class, 'index'])->name('reports.finance');
        Route::get('/reports/finance/export', [FinanceReportController::class, 'export'])->name('reports.finance.export');
        Route::get('/reports/finance/payments/export', [FinanceReportController::class, 'exportPayments'])->name('reports.finance.payments.export');
        Route::get('/reports/forecast', [ForecastReportController::class, 'index'])->name('reports.forecast');
        Route::get('/reports/forecast/export', [ForecastReportController::class, 'export'])->name('reports.forecast.export');
        Route::get('/reports/sources', [BookingSourceReportController::class, 'index'])->name('reports.sources');
        Route::get('/reports/sources/export', [BookingSourceReportController::class, 'export'])->name('reports.sources.export');

        Route::post('/night-audit/run', [CashAndAuditController::class, 'runNightAudit'])->name('night-audit.run');
    });

    // House accounts: owner and finance open and close them (manage_finance); the front desk sells
    // catalog items onto an open account and takes payment there.
    Route::middleware(EnsureStaffPermission::class.':manage_finance')->group(function (): void {
        Route::post('/house-accounts', [HouseAccountController::class, 'store'])->name('house-accounts.store');
        Route::post('/house-accounts/{account}/close', [HouseAccountController::class, 'close'])->whereNumber('account')->name('house-accounts.close');
        Route::post('/house-accounts/{account}/write-off', [HouseAccountController::class, 'writeOff'])->whereNumber('account')->name('house-accounts.write-off');
    });

    // Cash drawers: front desk runs its own shift (cash at check-out needs one); finance oversees all.
    Route::middleware(EnsureStaffPermission::class.':manage_operations|manage_finance')->group(function (): void {
        Route::get('/house-accounts', [HouseAccountController::class, 'index'])->name('house-accounts.index');
        Route::get('/house-accounts/{account}', [HouseAccountController::class, 'show'])->whereNumber('account')->name('house-accounts.show');
        Route::post('/house-accounts/{account}/items', [HouseAccountController::class, 'sellItem'])->whereNumber('account')->name('house-accounts.items');
        Route::post('/house-accounts/{account}/payments', [HouseAccountController::class, 'recordPayment'])->whereNumber('account')->name('house-accounts.payments');
        Route::get('/cash-audit', [CashAndAuditController::class, 'index'])->name('cash-audit.index');
        Route::post('/cash-shifts/open', [CashAndAuditController::class, 'openShift'])->name('cash-shifts.open');
        Route::post('/cash-shifts/{shift}/close', [CashAndAuditController::class, 'closeShift'])->whereNumber('shift')->name('cash-shifts.close');
    });

    Route::middleware(EnsureStaffPermission::class.':manage_guests')->group(function (): void {
        Route::get('/guests', [GuestComplianceController::class, 'index'])->name('guests.index');
        Route::post('/guests', [GuestComplianceController::class, 'store'])->name('guests.store');
        Route::get('/guests/{guest}', [GuestProfileController::class, 'show'])->whereNumber('guest')->name('guests.show');
        Route::post('/guests/{guest}', [GuestProfileController::class, 'update'])->whereNumber('guest')->name('guests.update');
        Route::post('/guests/{guest}/flags', [GuestProfileController::class, 'flags'])->whereNumber('guest')->name('guests.flags');
        Route::post('/guests/{guest}/merge', [GuestProfileController::class, 'merge'])->whereNumber('guest')->name('guests.merge');
        Route::post('/guests/{guest}/documents', [GuestComplianceController::class, 'uploadDocument'])->name('guests.documents.store');
        Route::get('/guest-documents/{document}/download', [GuestComplianceController::class, 'downloadDocument'])->name('guests.documents.download');
        Route::post('/guest-documents/{document}/purge', [GuestComplianceController::class, 'purgeDocument'])->name('guests.documents.purge');
        Route::post('/guests/{guest}/anonymize', [GuestComplianceController::class, 'anonymize'])->name('guests.anonymize');
        Route::post('/compliance/apoa/generate', [GuestComplianceController::class, 'generateApoa'])->name('compliance.apoa.generate');
        Route::get('/compliance/apoa/{report}/download', [GuestComplianceController::class, 'downloadApoaJson'])->name('compliance.apoa.download');
    });

    Route::middleware(EnsureStaffPermission::class.':manage_housekeeping')->group(function (): void {
        Route::get('/housekeeping', [HousekeepingController::class, 'index'])->name('housekeeping.index');
        Route::post('/housekeeping/rooms/{room}/status', [HousekeepingController::class, 'updateStatus'])->whereNumber('room')->name('housekeeping.status');
        Route::post('/housekeeping/assign', [HousekeepingController::class, 'assign'])->name('housekeeping.assign');
        Route::post('/housekeeping/plan', [HousekeepingController::class, 'plan'])->name('housekeeping.plan');
        Route::get('/housekeeping/report', [HousekeepingController::class, 'report'])->name('housekeeping.report');
        Route::get('/housekeeping/report.csv', [HousekeepingController::class, 'reportCsv'])->name('housekeeping.report.csv');
        Route::post('/housekeeping/tasks/{task}/start', [HousekeepingController::class, 'start'])->whereNumber('task')->name('housekeeping.tasks.start');
        Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
        Route::post('/maintenance', [MaintenanceController::class, 'store'])->name('maintenance.store');
        Route::post('/maintenance/{ticket}', [MaintenanceController::class, 'update'])->whereNumber('ticket')->name('maintenance.update');
        Route::post('/maintenance/{ticket}/resolve', [MaintenanceController::class, 'resolve'])->whereNumber('ticket')->name('maintenance.resolve');
    });

    Route::middleware(EnsureStaffPermission::class.':manage_rates')->group(function (): void {
        Route::get('/rates', [RatesAndSettingsController::class, 'ratesIndex'])->name('rates.index');
        Route::post('/rates/room-types', [RatesAndSettingsController::class, 'storeRoomType'])->name('rates.room-types.store');
        Route::post('/rates/room-types/{roomType}', [RatesAndSettingsController::class, 'updateRoomType'])->whereNumber('roomType')->name('rates.room-types.update');
        Route::post('/rates/room-types/{roomType}/toggle', [RatesAndSettingsController::class, 'toggleRoomType'])->whereNumber('roomType')->name('rates.room-types.toggle');
        Route::post('/rates/room-types/{roomType}/photos', [RoomTypePhotoController::class, 'store'])->whereNumber('roomType')->name('rates.room-types.photos.store');
        Route::post('/rates/room-types/{roomType}/photos/{photo}', [RoomTypePhotoController::class, 'update'])->whereNumber(['roomType', 'photo'])->name('rates.room-types.photos.update');
        Route::post('/rates/room-types/{roomType}/photos/{photo}/move', [RoomTypePhotoController::class, 'move'])->whereNumber(['roomType', 'photo'])->name('rates.room-types.photos.move');
        Route::post('/rates/room-types/{roomType}/photos/{photo}/delete', [RoomTypePhotoController::class, 'destroy'])->whereNumber(['roomType', 'photo'])->name('rates.room-types.photos.destroy');
        Route::post('/rates/rooms', [RatesAndSettingsController::class, 'storeRoom'])->name('rates.rooms.store');
        Route::post('/rates/rooms/{room}/toggle', [RatesAndSettingsController::class, 'toggleRoomActive'])->name('rates.rooms.toggle');
        Route::post('/rates/plans', [RatesAndSettingsController::class, 'storeRatePlan'])->name('rates.plans.store');
        Route::post('/rates/plans/{ratePlan}', [RatesAndSettingsController::class, 'updateRatePlan'])->whereNumber('ratePlan')->name('rates.plans.update');
        Route::post('/rates/plans/{ratePlan}/toggle', [RatesAndSettingsController::class, 'toggleRatePlan'])->whereNumber('ratePlan')->name('rates.plans.toggle');
        Route::post('/rates/restrictions', [RatesAndSettingsController::class, 'storeRestriction'])->name('rates.restrictions.store');
        Route::get('/rates/calendar', [RateCalendarController::class, 'index'])->name('rates.calendar');
        Route::get('/items', [CatalogItemController::class, 'index'])->name('items.index');
        Route::get('/items/import', [CatalogImportController::class, 'index'])->name('items.import');
        Route::post('/items/import/preview', [CatalogImportController::class, 'preview'])->name('items.import.preview');
        // A GET on the preview address (refresh, back button) lands on the upload page.
        Route::get('/items/import/preview', static fn () => redirect('/items/import'));
        Route::post('/items/import', [CatalogImportController::class, 'store'])->name('items.import.store');
        Route::post('/items', [CatalogItemController::class, 'store'])->name('items.store');
        Route::post('/items/{item}', [CatalogItemController::class, 'update'])->whereNumber('item')->name('items.update');
        Route::post('/items/{item}/toggle', [CatalogItemController::class, 'toggle'])->whereNumber('item')->name('items.toggle');
        Route::get('/promotions', [PromoCodeController::class, 'index'])->name('promotions.index');
        Route::post('/promotions', [PromoCodeController::class, 'store'])->name('promotions.store');
        Route::post('/promotions/{promo}', [PromoCodeController::class, 'update'])->whereNumber('promo')->name('promotions.update');
        Route::post('/promotions/{promo}/toggle', [PromoCodeController::class, 'toggle'])->whereNumber('promo')->name('promotions.toggle');
        Route::get('/segments', [MarketSegmentController::class, 'index'])->name('segments.index');
        Route::post('/segments', [MarketSegmentController::class, 'store'])->name('segments.store');
        Route::post('/segments/{segment}', [MarketSegmentController::class, 'update'])->whereNumber('segment')->name('segments.update');
        Route::post('/segments/{segment}/toggle', [MarketSegmentController::class, 'toggle'])->whereNumber('segment')->name('segments.toggle');
        Route::get('/allotments', [AllotmentController::class, 'index'])->name('allotments.index');
        Route::post('/allotments', [AllotmentController::class, 'store'])->name('allotments.store');
        Route::get('/allotments/{allotment}', [AllotmentController::class, 'show'])->whereNumber('allotment')->name('allotments.show');
        Route::post('/allotments/{allotment}', [AllotmentController::class, 'update'])->whereNumber('allotment')->name('allotments.update');
        Route::post('/allotments/{allotment}/toggle', [AllotmentController::class, 'toggle'])->whereNumber('allotment')->name('allotments.toggle');
        Route::post('/rates/calendar/bulk', [RateCalendarController::class, 'bulk'])->name('rates.calendar.bulk');

        Route::get('/channels', [ChannelManagerController::class, 'index'])->name('channels.index');
        Route::post('/channels', [ChannelManagerController::class, 'storeConnection'])->name('channels.store');
        Route::post('/channels/{connection}/webhook-secret', [ChannelManagerController::class, 'updateWebhookSecret'])->name('channels.webhook-secret');
        Route::post('/channels/{connection}/mappings', [ChannelManagerController::class, 'storeMapping'])->name('channels.mappings.store');
        Route::post('/channels/{connection}/push-ari', [ChannelManagerController::class, 'pushAri'])->name('channels.push-ari');
        Route::post('/operations/channels/{connection}/push-ari', [OperationsHubController::class, 'pushChannelAri'])->name('operations.channels.push-ari');
    });

    Route::middleware(EnsureStaffPermission::class.':manage_settings')->group(function (): void {
        Route::get('/settings', [RatesAndSettingsController::class, 'settingsIndex'])->name('settings.index');
        Route::get('/settings/activity', [ActivityLogController::class, 'index'])->name('settings.activity');
        Route::get('/settings/import/reservations', [ReservationImportController::class, 'index'])->name('settings.import.reservations');
        // The preview is a POST; refreshing its page in the browser lands back on the upload form.
        Route::get('/settings/import/reservations/preview', static fn () => redirect('/settings/import/reservations'));
        Route::post('/settings/import/reservations/preview', [ReservationImportController::class, 'preview'])->name('settings.import.reservations.preview');
        Route::post('/settings/import/reservations', [ReservationImportController::class, 'store'])->name('settings.import.reservations.store');
        Route::post('/settings/property', [RatesAndSettingsController::class, 'updateProperty'])->name('settings.property.update');
        Route::post('/settings/billing-identity', [BillingIdentityController::class, 'update'])->name('settings.billing-identity.update');
        Route::post('/settings/properties', [RatesAndSettingsController::class, 'storeProperty'])->name('settings.properties.store');
        Route::post('/settings/payment-gateways', [RatesAndSettingsController::class, 'savePaymentGateway'])->name('settings.payment-gateways.save');
        Route::post('/settings/staff', [RatesAndSettingsController::class, 'storeStaff'])->name('settings.staff.store');
        Route::post('/settings/booking-policy', [RatesAndSettingsController::class, 'saveBookingPolicy'])->name('settings.booking-policy.save');
        Route::post('/settings/stay-rules', [StayRulesController::class, 'update'])->name('settings.stay-rules.update');
        Route::post('/settings/guest-emails', [GuestEmailSettingsController::class, 'update'])->name('settings.guest-emails.update');
        Route::post('/settings/booking-policies', [BookingPolicyController::class, 'store'])->name('settings.booking-policies.store');
        Route::post('/settings/booking-policies/{policy}', [BookingPolicyController::class, 'update'])->whereNumber('policy')->name('settings.booking-policies.update');
        Route::post('/settings/booking-policies/{policy}/default', [BookingPolicyController::class, 'makeDefault'])->whereNumber('policy')->name('settings.booking-policies.default');
        Route::post('/settings/tax-mode', [TaxRuleController::class, 'updateMode'])->name('settings.tax-mode.update');
        Route::post('/settings/tax-rules', [TaxRuleController::class, 'store'])->name('settings.tax-rules.store');
        Route::post('/settings/tax-rules/bali-preset', [TaxRuleController::class, 'baliPreset'])->name('settings.tax-rules.bali-preset');
        Route::post('/settings/tax-rules/{taxRule}', [TaxRuleController::class, 'update'])->whereNumber('taxRule')->name('settings.tax-rules.update');
        Route::post('/settings/tax-rules/{taxRule}/toggle', [TaxRuleController::class, 'toggle'])->whereNumber('taxRule')->name('settings.tax-rules.toggle');
        Route::post('/settings/staff/{staff}/role', [RatesAndSettingsController::class, 'updateStaffRole'])->whereNumber('staff')->name('settings.staff.role');
        Route::post('/settings/staff/{staff}', [StaffController::class, 'update'])->whereNumber('staff')->name('settings.staff.update');
        Route::post('/settings/staff/{staff}/deactivate', [StaffController::class, 'deactivate'])->whereNumber('staff')->name('settings.staff.deactivate');
        Route::post('/settings/staff/{staff}/reactivate', [StaffController::class, 'reactivate'])->whereNumber('staff')->name('settings.staff.reactivate');
        Route::post('/settings/staff/{staff}/password', [StaffController::class, 'resetPassword'])->whereNumber('staff')->name('settings.staff.password');
    });
});

Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

Route::prefix('book')->name('public.book.')->group(function (): void {
    Route::get('/{propertyCode}', [DirectBookingController::class, 'show'])->middleware('throttle:public-booking')->name('show');
    Route::post('/{propertyCode}/checkout', [DirectBookingController::class, 'checkout'])->middleware('throttle:public-checkout')->name('checkout');
    Route::get('/{propertyCode}/confirmation/{confirmationCode}', [DirectBookingController::class, 'confirmation'])->middleware('throttle:public-booking')->name('confirmation');
    // C8.4: guests manage their own booking through a signed link.
    Route::get('/{propertyCode}/manage', [GuestBookingController::class, 'lookupForm'])->middleware('throttle:public-booking')->name('manage');
    Route::post('/{propertyCode}/manage', [GuestBookingController::class, 'lookup'])->middleware('throttle:public-manage')->name('manage.lookup');
    Route::get('/{propertyCode}/manage/{confirmationCode}', [GuestBookingController::class, 'show'])->middleware(['signed:relative', 'throttle:public-booking'])->name('manage.show');
    Route::post('/{propertyCode}/manage/{confirmationCode}/cancel', [GuestBookingController::class, 'cancel'])->middleware(['signed:relative', 'throttle:public-manage'])->name('manage.cancel');
    // C8.4 step 3: the guest moves their own booking; the quote changes nothing.
    Route::post('/{propertyCode}/manage/{confirmationCode}/dates/quote', [GuestBookingController::class, 'quoteDates'])->middleware(['signed:relative', 'throttle:public-booking'])->name('manage.dates.quote');
    Route::post('/{propertyCode}/manage/{confirmationCode}/dates', [GuestBookingController::class, 'changeDates'])->middleware(['signed:relative', 'throttle:public-booking'])->name('manage.dates.change');
});

// Local demos and QA: checkout page for simulated payment links (404 unless enabled, never in production).
Route::get('/payments/simulated/{reference}', [LocalCheckoutController::class, 'show'])->middleware('throttle:public-booking')->name('payments.simulated.show');
Route::post('/payments/simulated/{reference}/pay', [LocalCheckoutController::class, 'pay'])->middleware('throttle:public-booking')->name('payments.simulated.pay');
Route::post('/payments/simulated/{reference}/expire', [LocalCheckoutController::class, 'expire'])->middleware('throttle:public-booking')->name('payments.simulated.expire');

// C8.3: gallery photos load without a session, so a cached image never carries a cookie.
Route::get('/book/{propertyCode}/photos/{uuid}.jpg', [RoomTypePhotoController::class, 'show'])
    ->whereUuid('uuid')
    ->withoutMiddleware(['web'])
    ->middleware('throttle:public-photos')
    ->name('public.book.photo');

Route::post('/webhooks/payments/{provider}/{propertyCode?}', PaymentWebhookController::class)
    ->withoutMiddleware(['web'])
    ->middleware('throttle:webhooks')
    ->name('webhooks.payments');

Route::post('/webhooks/ota/{channelCode}/{propertyCode}', OtaWebhookController::class)
    ->withoutMiddleware(['web'])
    ->middleware('throttle:webhooks')
    ->name('webhooks.ota');

Route::get('/health/kala', HealthCheckController::class)
    ->withoutMiddleware(['web'])
    ->name('health.kala');

Route::middleware(['auth', EnsurePlatformAdmin::class])
    ->prefix('admin')
    ->name('admin.')
    ->group(function (): void {
        Route::get('/', [PlatformAdminController::class, 'index'])->name('index');
        Route::post('/tenants', [PlatformAdminController::class, 'storeTenant'])->name('tenants.store');
        Route::post('/tenants/{tenant}/toggle-status', [PlatformAdminController::class, 'toggleStatus'])->name('tenants.toggle');
        Route::post('/tenants/{tenant}/impersonate', [PlatformAdminController::class, 'impersonate'])->name('tenants.impersonate');
        Route::post('/stop-impersonating', [PlatformAdminController::class, 'stopImpersonating'])->name('stop-impersonating');
    });
