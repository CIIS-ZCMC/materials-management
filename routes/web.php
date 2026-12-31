<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\DvNumberController;
use App\Http\Controllers\Admin\IarNumberController;
use App\Http\Controllers\Admin\PropertyNumberController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\DeliveryDocumentController;
use App\Http\Controllers\DeliveryItemController;
use App\Http\Controllers\DisbursementVoucherController;
use App\Http\Controllers\DvFinanceController;
use App\Http\Controllers\DvPrintController;
use App\Http\Controllers\ItemCategoryController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\PaymentReviewController;
use App\Http\Controllers\PersonnelController;
use App\Http\Controllers\PoChecklistController;
use App\Http\Controllers\PoDocumentController;
use App\Http\Controllers\PoDocumentSectionController;
use App\Http\Controllers\PoPrintController;
use App\Http\Controllers\PropertyDocumentController;
use App\Http\Controllers\PropertyPrintController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\ReplacementController;
use App\Http\Controllers\ReplacementPrintController;
use App\Http\Controllers\ReplacementRequestController;
use App\Http\Controllers\TerminationRequestController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierEvaluationController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\InspectorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\CancellationController;
use App\Http\Controllers\DelayController;
use Illuminate\Support\Facades\Route;


Route::redirect('/', '/login')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {

    // Step 9.1: open to every logged-in user (no section gate); DashboardService decides what each user receives.
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Steps 3.2, 3.3, 3.5 and 3.6: PO list, detail, create, edit, record extension, verify, escalate
    // and send back. The section gate opens the pages; PurchaseOrderPolicy checks po.view / po.create /
    // po.edit (and the status rule for edits); extensions need extension.manage (RecordExtensionRequest)
    // and ExtensionRule; verify needs po.review, escalate po.escalate, send back po.edit (their Form
    // Requests) and PoReviewRule.
    // 'item-search' and 'create' must stay above the {purchaseOrder} routes.
    Route::middleware('can:section.purchase-orders')
        ->controller(PurchaseOrderController::class)
        ->prefix('purchase-orders')
        ->name('purchase-orders.')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('item-search', 'itemSearch')->name('item-search');
            Route::get('{purchaseOrder}', 'show')->whereNumber('purchaseOrder')->name('show');
            Route::get('{purchaseOrder}/edit', 'edit')->whereNumber('purchaseOrder')->name('edit');
            Route::put('{purchaseOrder}', 'update')->whereNumber('purchaseOrder')->name('update');
            Route::post('{purchaseOrder}/extensions', 'storeExtension')->whereNumber('purchaseOrder')->name('extensions.store');
            Route::post('{purchaseOrder}/reopen-access', 'reopenAccess')->whereNumber('purchaseOrder')->name('reopen-access');
            Route::post('{purchaseOrder}/verify', 'verify')->whereNumber('purchaseOrder')->name('verify');
            Route::post('{purchaseOrder}/escalate', 'escalate')->whereNumber('purchaseOrder')->name('escalate');
            Route::post('{purchaseOrder}/send-back', 'sendBack')->whereNumber('purchaseOrder')->name('send-back');
        });

    // Step 8.1a (Flow A): the Termination tab of the PO page. The section gate opens the PO pages; the Form Requests check
    // cancel.initiate / cancel.finalize (403) and TerminationRequestService checks TerminationRule under the PO row lock.
    // The controller refuses (404) a request that belongs to another PO.
    Route::middleware('can:section.purchase-orders')
        ->controller(TerminationRequestController::class)
        ->prefix('purchase-orders/{purchaseOrder}/termination')
        ->name('purchase-orders.termination.')
        ->group(function () {
            Route::post('/', 'store')->whereNumber('purchaseOrder')->name('store');
            Route::post('from-delay', 'storeFromDelay')->whereNumber('purchaseOrder')->name('from-delay');
            Route::post('{terminationRequest}/verify', 'verify')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('verify');
            Route::post('{terminationRequest}/send-for-approval', 'sendForApproval')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('send-for-approval');
            Route::post('{terminationRequest}/decision', 'decide')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('decision');
            Route::post('{terminationRequest}/withdraw', 'withdraw')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('withdraw');
            // Step 8.1b: Legal, the Notice of Termination and the other documents, finalize (Cancelled / Terminated).
            Route::post('{terminationRequest}/send-to-legal', 'sendToLegal')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('send-to-legal');
            Route::post('{terminationRequest}/documents', 'storeDocuments')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('documents.store');
            Route::post('{terminationRequest}/documents/{document}/void', 'voidDocument')->whereNumber(['purchaseOrder', 'terminationRequest', 'document'])->name('documents.void');
            Route::get('{terminationRequest}/documents/{document}/file', 'file')->whereNumber(['purchaseOrder', 'terminationRequest', 'document'])->name('documents.file');
            Route::post('{terminationRequest}/finalize', 'finalize')->whereNumber(['purchaseOrder', 'terminationRequest'])->name('finalize');
        });

    // Step 8.2a (Flow B): the Replacements tab of the PO page. The section gate opens the PO pages; the Form Requests check
    // replacement.initiate / replacement.notify (403) and ReplacementRequestService checks ReplacementRule under the PO row lock.
    // The controller refuses (404) a request or a file that belongs to another PO or request.
    Route::middleware('can:section.purchase-orders')
        ->controller(ReplacementRequestController::class)
        ->prefix('purchase-orders/{purchaseOrder}/replacements')
        ->name('purchase-orders.replacements.')
        ->group(function () {
            Route::post('/', 'store')->whereNumber('purchaseOrder')->name('store');
            Route::post('{replacementRequest}/request-notice', 'requestNotice')->whereNumber(['purchaseOrder', 'replacementRequest'])->name('request-notice');
            Route::post('{replacementRequest}/withdraw', 'withdraw')->whereNumber(['purchaseOrder', 'replacementRequest'])->name('withdraw');
            // Step 8.2b: Pull-Out Form (complete, print), supplier retrieved, replacement received.
            Route::post('{replacementRequest}/pull-out', 'completePullOut')->whereNumber(['purchaseOrder', 'replacementRequest'])->name('pull-out');
            Route::get('{replacementRequest}/pull-out-form', ReplacementPrintController::class)->whereNumber(['purchaseOrder', 'replacementRequest'])->name('print-pull-out');
            Route::post('{replacementRequest}/retrieved', 'recordRetrieved')->whereNumber(['purchaseOrder', 'replacementRequest'])->name('retrieved');
            Route::post('{replacementRequest}/received', 'recordReceived')->whereNumber(['purchaseOrder', 'replacementRequest'])->name('received');
            Route::post('{replacementRequest}/documents', 'storeDocuments')->whereNumber(['purchaseOrder', 'replacementRequest'])->name('documents.store');
            Route::post('{replacementRequest}/documents/{document}/void', 'voidDocument')->whereNumber(['purchaseOrder', 'replacementRequest', 'document'])->name('documents.void');
            Route::get('{replacementRequest}/documents/{document}/file', 'file')->whereNumber(['purchaseOrder', 'replacementRequest', 'document'])->name('documents.file');
        });

    // Steps 4.2, 4.2b and 4.3: the Documents tab. The section gate opens the pages; PurchaseOrderPolicy
    // (po.upload-files, documents.void, documents.view-originals, po.view) and PoDocumentRule decide each
    // action. 'consolidated' is the combined PDF (viewer and ?download=1). Kept outside the group above
    // because it uses a different controller.
    Route::middleware('can:section.purchase-orders')
        ->controller(PoDocumentController::class)
        ->prefix('purchase-orders/{purchaseOrder}/documents')
        ->name('purchase-orders.documents.')
        ->group(function () {
            Route::post('/', 'store')->whereNumber('purchaseOrder')->name('store');
            Route::post('submit', 'submit')->whereNumber('purchaseOrder')->name('submit');
            Route::post('rebuild', 'rebuild')->whereNumber('purchaseOrder')->name('rebuild');
            Route::get('consolidated', 'consolidated')->whereNumber('purchaseOrder')->name('consolidated');
            Route::get('{document}/file', 'file')->whereNumber(['purchaseOrder', 'document'])->name('file');
            Route::post('{document}/move', 'move')->whereNumber(['purchaseOrder', 'document'])->name('move');
            Route::post('{document}/void', 'void')->whereNumber(['purchaseOrder', 'document'])->name('void');
            Route::post('{document}/replace', 'replace')->whereNumber(['purchaseOrder', 'document'])->name('replace');
            Route::delete('{document}', 'destroy')->whereNumber(['purchaseOrder', 'document'])->name('destroy');
        });

    // Step 4.8d: what is inside a PO file (page marks per paper of the Procurement checklist), and the one-click
    // "mark the papers found as OK". PoDocumentSectionService decides who may (the checklist's rule). Information only.
    Route::middleware('can:section.purchase-orders')->group(function () {
        Route::put('purchase-orders/{purchaseOrder}/documents/{document}/sections', [PoDocumentSectionController::class, 'save'])
            ->whereNumber(['purchaseOrder', 'document'])
            ->name('purchase-orders.documents.sections');
        Route::post('purchase-orders/{purchaseOrder}/checklist/found', [PoDocumentSectionController::class, 'markFound'])
            ->whereNumber('purchaseOrder')
            ->name('purchase-orders.checklist-found');
    });

    // Step 4.6: "Print PO" (form ZCMC-F-PROC-13). po.view and PoPrintRule are checked by PurchaseOrderPolicy::printOrder
    // (a BizBox PO is refused). The PDF is generated on each call, never stored, and every call is audited (po_printed).
    // ?download=1 sends it as a file instead of opening it in the viewer.
    Route::get('purchase-orders/{purchaseOrder}/print', PoPrintController::class)
        ->middleware('can:section.purchase-orders')
        ->whereNumber('purchaseOrder')
        ->name('purchase-orders.print');

    // Step 4.8b: the supplier papers checklist of a PO. PoChecklistService decides who may mark it.
    Route::put('purchase-orders/{purchaseOrder}/checklist', [PoChecklistController::class, 'save'])
        ->middleware('can:section.purchase-orders')
        ->whereNumber('purchaseOrder')
        ->name('purchase-orders.checklist');

    // Step 4.8c: pick the Procurement checklist form of a PO, and its Remarks box. (Route names must not be "checklist" + "-form":
    // Wayfinder would make a helper that clashes with the route above; see the route-name rule in CONTEXT.md.)
    Route::put('purchase-orders/{purchaseOrder}/checklist/choice', [PoChecklistController::class, 'chooseForm'])
        ->middleware('can:section.purchase-orders')
        ->whereNumber('purchaseOrder')
        ->name('purchase-orders.checklist-choice');
    Route::put('purchase-orders/{purchaseOrder}/checklist/remarks', [PoChecklistController::class, 'saveRemarks'])
        ->middleware('can:section.purchase-orders')
        ->whereNumber('purchaseOrder')
        ->name('purchase-orders.checklist-remarks');

    // Step 2.1: the section gate opens the menu; SupplierPolicy decides who
    // may change data (suppliers.manage) and who may only view (suppliers.view).
    Route::middleware('can:section.suppliers')
        ->controller(SupplierController::class)
        ->prefix('suppliers')
        ->name('suppliers.')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{supplier}/edit', 'edit')->name('edit');
            Route::put('{supplier}', 'update')->name('update');
            Route::patch('{supplier}/active', 'toggleActive')->name('active');
        });

    // Step 2.3 / 5.0: read-only personnel directory (dummy UMIS) for the pickers on the delivery and
    // property screens. No menu section: it is JSON, not a page. PersonnelPolicy::viewAny (checked in
    // SearchPersonnelRequest) allows delivery.encode, delivery.upload-docs, par.generate or ics.generate.
    // Query: ?search=&role=inspector|end-user|property-custodian&limit=
    Route::get('personnel/search', [PersonnelController::class, 'search'])->name('personnel.search');

    // Decision 92: supplier performance evaluations.
    Route::controller(SupplierEvaluationController::class)
        ->prefix('evaluations')
        ->name('evaluations.')
        ->middleware('can:section.evaluations')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('{evaluation}', 'show')->whereNumber('evaluation')->name('show');
            Route::patch('{evaluation}', 'update')->whereNumber('evaluation')->name('update');
            Route::post('{evaluation}/finalize', 'finalize')->whereNumber('evaluation')->name('finalize');
            Route::delete('{evaluation}', 'destroy')->whereNumber('evaluation')->name('destroy');
            Route::get('{evaluation}/print', 'print')->whereNumber('evaluation')->name('print');
        });

    // Step R.5: the pool of inspectors, kept by the people who record deliveries.
    Route::controller(InspectorController::class)
        ->prefix('inspectors')
        ->name('inspectors.')
        ->middleware('can:section.inspectors')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{inspector}/edit', 'edit')->name('edit');
            Route::put('{inspector}', 'update')->name('update');
            Route::patch('{inspector}/active', 'toggleActive')->name('active');
        });

    // Step 2.2: item catalog. One section gate ("catalog") opens the three pages;
    // the policies decide who may change data (catalog.manage) and who may only view
    // (catalog.view). Names: catalog.items.*, catalog.categories.*, catalog.units.*
    Route::prefix('catalog')
        ->name('catalog.')
        ->middleware('can:section.catalog')
        ->group(function () {
            Route::controller(ItemController::class)
                ->prefix('items')
                ->name('items.')
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('{item}/edit', 'edit')->name('edit');
                    Route::put('{item}', 'update')->name('update');
                    Route::patch('{item}/active', 'toggleActive')->name('active');
                });

            Route::controller(ItemCategoryController::class)
                ->prefix('categories')
                ->name('categories.')
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('{category}/edit', 'edit')->name('edit');
                    Route::put('{category}', 'update')->name('update');
                    Route::patch('{category}/active', 'toggleActive')->name('active');
                });

            Route::controller(UnitController::class)
                ->prefix('units')
                ->name('units.')
                ->group(function () {
                    Route::get('/', 'index')->name('index');
                    Route::get('create', 'create')->name('create');
                    Route::post('/', 'store')->name('store');
                    Route::get('{unit}/edit', 'edit')->name('edit');
                    Route::put('{unit}', 'update')->name('update');
                    Route::patch('{unit}/active', 'toggleActive')->name('active');
                });
        });

    // Step 5.2: delivery batches (one IAR each). The section gate opens the pages; DeliveryPolicy checks
    // delivery.encode (record, edit, void) and DeliveryRule checks the PO and delivery status. Reading needs
    // po.view or a delivery.* permission. 'create' and 'iar-suggestion' must stay above the {delivery} routes.
    // Create needs ?purchase_order=ID (a delivery always belongs to a PO).
    Route::middleware('can:section.deliveries')
        ->controller(DeliveryController::class)
        ->prefix('deliveries')
        ->name('deliveries.')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::get('iar-suggestion', 'iarSuggestion')->name('iar-suggestion');
            Route::post('/', 'store')->name('store');
            Route::get('{delivery}', 'show')->whereNumber('delivery')->name('show');
            Route::get('{delivery}/edit', 'edit')->whereNumber('delivery')->name('edit');
            Route::put('{delivery}', 'update')->whereNumber('delivery')->name('update');
            Route::post('{delivery}/void', 'voidDelivery')->whereNumber('delivery')->name('void');
        });

    // Step 5.3: the documents of a delivery (DR, OR, IAR ...). DeliveryPolicy decides each action (delivery.upload-docs,
    // documents.void for void/replace) and DeliveryDocumentRule the delivery status. A file is always the one of the
    // delivery in the URL (404 otherwise). Same section gate as above.
    Route::middleware('can:section.deliveries')
        ->controller(DeliveryDocumentController::class)
        ->prefix('deliveries/{delivery}')
        ->where(['delivery' => '[0-9]+', 'document' => '[0-9]+'])
        ->name('deliveries.documents.')
        ->group(function () {
            Route::post('documents', 'store')->name('store');
            Route::post('documents/complete', 'complete')->name('complete');
            Route::post('documents/reopen', 'reopen')->name('reopen');
            Route::post('documents/{document}/void', 'void')->name('void');
            Route::post('documents/{document}/replace', 'replace')->name('replace');
            Route::get('documents/{document}/file', 'file')->name('file');
        });

    // Step 6.1: the delivered items of a delivery (the PO Reviewer's delivery update: quantity per PO line and date).
    // DeliveryPolicy decides each action (delivery.update-items) and DeliveryItemRule the delivery status. A row is always
    // the one of the delivery in the URL (404 otherwise). Same section gate as above (it already holds delivery.update-items).
    Route::middleware('can:section.deliveries')
        ->controller(DeliveryItemController::class)
        ->prefix('deliveries/{delivery}/items')
        ->where(['delivery' => '[0-9]+', 'item' => '[0-9]+'])
        ->name('deliveries.items.')
        ->group(function () {
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('{item}/void', 'void')->name('void');
        });

    // Step 6.2: equipment decision and property records (PAR / Sub-PAR / ICS). The section gate opens the pages;
    // PropertyPolicy decides each action (equipment.decide, par.generate, ics.generate) and PropertyDocumentRule the
    // state of the line. 'number-suggestion' must stay above the other GET routes.
    Route::middleware('can:section.property-documents')
        ->controller(PropertyDocumentController::class)
        ->prefix('property-documents')
        ->where(['item' => '[0-9]+', 'decision' => '[0-9]+', 'document' => '[0-9]+'])
        ->name('property-documents.')
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('number-suggestion', 'numberSuggestion')->name('number-suggestion');
            Route::get('items/{item}', 'show')->name('show');
            Route::post('items/{item}/decision', 'decide')->name('decide');
            Route::post('decisions/{decision}/void', 'voidDecision')->name('decisions.void');
            Route::post('decisions/{decision}/documents', 'issue')->name('documents.issue');
            Route::post('documents/{document}/void', 'voidDocument')->name('documents.void');
            // Step 6.3: print a PAR, Sub-PAR or ICS (PropertyPolicy::print; audited as property_printed).
            Route::get('documents/{document}/print', PropertyPrintController::class)->name('documents.print');
        });

    // Step 7.1: the DV & Finance queue and the payment review (Part 4 step 1). The section gate opens the pages;
    // PaymentReviewPolicy checks dv.review-checklist (start, checklist, void), dv.override-incomplete (override) and
    // PaymentReadinessRule the state of the PO and the review. Reading needs dv.review-checklist or dv.override-incomplete;
    // Messenger and Finance open the landing page but get 403 on a review (their screens come in step 7.3).
    // 'create' must stay above {paymentReview}. Create needs ?purchase_order=ID.
    Route::middleware('can:section.dv-finance')->group(function () {
        Route::get('dv-finance', [DisbursementVoucherController::class, 'landing'])->name('dv-finance.index');

        // 'create' must stay above {paymentReview}.
        Route::get('payment-reviews/create', [PaymentReviewController::class, 'create'])->name('payment-reviews.create');
        Route::post('payment-reviews', [PaymentReviewController::class, 'store'])->name('payment-reviews.store');
        Route::get('payment-reviews/{paymentReview}', [PaymentReviewController::class, 'show'])->whereNumber('paymentReview')->name('payment-reviews.show');
        Route::put('payment-reviews/{paymentReview}/checklist', [PaymentReviewController::class, 'saveChecklist'])->whereNumber('paymentReview')->name('payment-reviews.checklist');
        Route::post('payment-reviews/{paymentReview}/override', [PaymentReviewController::class, 'override'])->whereNumber('paymentReview')->name('payment-reviews.override');
        Route::post('payment-reviews/{paymentReview}/void', [PaymentReviewController::class, 'void'])->whereNumber('paymentReview')->name('payment-reviews.void');

        // Step 7.2: generate, show, edit and void a DV; the DV list and the transmittals. DisbursementVoucherPolicy checks dv.prepare
        // (and dv.override-incomplete for reading) and DvRule the state. 'preview' and 'number-suggestion' are JSON helpers and must
        // stay above {voucher}. Needs no review permission of its own: the generate routes check dv.prepare in the Policy.
        Route::get('payment-reviews/{paymentReview}/dv/create', [DisbursementVoucherController::class, 'create'])->whereNumber('paymentReview')->name('payment-reviews.dv.create');
        Route::post('payment-reviews/{paymentReview}/dv', [DisbursementVoucherController::class, 'store'])->whereNumber('paymentReview')->name('payment-reviews.dv.store');
        Route::get('dv-finance/vouchers', [DisbursementVoucherController::class, 'index'])->name('dv-finance.vouchers.index');
        Route::get('dv-finance/transmittals', [DisbursementVoucherController::class, 'transmittals'])->name('dv-finance.transmittals');
        Route::post('dv-finance/transmittals/{transmittal}/signed', [DisbursementVoucherController::class, 'uploadSigned'])->whereNumber('transmittal')->name('dv-finance.transmittals.signed');
        Route::get('dv-finance/transmittal-files/{file}', [DisbursementVoucherController::class, 'signedFile'])->whereNumber('file')->name('dv-finance.transmittal-files.show');
        Route::get('dv-finance/preview', [DisbursementVoucherController::class, 'preview'])->name('dv-finance.preview');
        Route::get('dv-finance/number-suggestion', [DisbursementVoucherController::class, 'numberSuggestion'])->name('dv-finance.number-suggestion');
        Route::get('dv-finance/vouchers/{voucher}', [DisbursementVoucherController::class, 'show'])->whereNumber('voucher')->name('dv-finance.vouchers.show');
        Route::put('dv-finance/vouchers/{voucher}', [DisbursementVoucherController::class, 'update'])->whereNumber('voucher')->name('dv-finance.vouchers.update');
        Route::post('dv-finance/vouchers/{voucher}/void', [DisbursementVoucherController::class, 'void'])->whereNumber('voucher')->name('dv-finance.vouchers.void');

        // Step 7.2b: print the DV and the IAR Transmittal (?download=1 sends a file), then send the DV to Finance processing.
        Route::get('dv-finance/vouchers/{voucher}/print', [DvPrintController::class, 'voucher'])->whereNumber('voucher')->name('dv-finance.vouchers.print');
        Route::get('dv-finance/transmittals/{transmittal}/print', [DvPrintController::class, 'transmittal'])->whereNumber('transmittal')->name('dv-finance.transmittals.print');
        Route::post('dv-finance/vouchers/{voucher}/send', [DisbursementVoucherController::class, 'send'])->whereNumber('voucher')->name('dv-finance.vouchers.send');

        // Step 7.3a: handover (Messenger), then Finance receives and the Cashier disburses, or Finance returns and the DV Processor reopens.
        Route::post('dv-finance/vouchers/{voucher}/handover', [DvFinanceController::class, 'handover'])->whereNumber('voucher')->name('dv-finance.vouchers.handover');
        Route::get('dv-finance/handovers/{handover}/proof', [DvFinanceController::class, 'proof'])->whereNumber('handover')->name('dv-finance.handovers.proof');
        Route::post('dv-finance/vouchers/{voucher}/receive', [DvFinanceController::class, 'receive'])->whereNumber('voucher')->name('dv-finance.vouchers.receive');
        Route::post('dv-finance/vouchers/{voucher}/disburse', [DvFinanceController::class, 'disburse'])->whereNumber('voucher')->name('dv-finance.vouchers.disburse');
        Route::post('dv-finance/vouchers/{voucher}/return', [DvFinanceController::class, 'returnToProcessor'])->whereNumber('voucher')->name('dv-finance.vouchers.return');
        Route::post('dv-finance/vouchers/{voucher}/reopen', [DvFinanceController::class, 'reopen'])->whereNumber('voucher')->name('dv-finance.vouchers.reopen');
    });

    Route::inertia('reports', 'reports/index')
        ->middleware('can:section.reports')
        ->name('reports.index');

    Route::prefix('exceptions')->name('exceptions.')->group(function () {
        Route::get('cancellations', [CancellationController::class, 'index'])
            ->middleware('can:section.cancellations')
            ->name('cancellations.index');

        // Step 8.2b: the Replacements list (Flow B). Read-only; each row links to the PO's Replacements tab, where the actions are.
        Route::get('replacements', [ReplacementController::class, 'index'])
            ->middleware('can:section.replacements')
            ->name('replacements.index');

        // Step 8.3a: the Delays list (Flow C). Same URL, name and section gate; the controller also checks delay.view.
        Route::get('delays', [DelayController::class, 'index'])
            ->middleware('can:section.delays')
            ->name('delays.index');
    });

    Route::prefix('admin')->name('admin.')->group(function () {
        // Section gate for the menu; UserPolicy enforces users.manage / roles.manage.
        Route::middleware('can:section.users')
            ->controller(UserController::class)
            ->group(function () {
                Route::get('users', 'index')->name('users.index');
                Route::get('users/create', 'create')->name('users.create');
                Route::post('users', 'store')->name('users.store');
                Route::get('users/{user}/edit', 'edit')->name('users.edit');
                Route::put('users/{user}', 'update')->name('users.update');
                Route::patch('users/{user}/active', 'toggleActive')->name('users.active');
                Route::put('users/{user}/password', 'resetPassword')->name('users.password');
            });

        // Section gate for the menu; ActivityPolicy enforces audit.view.
        Route::get('audit-log', [AuditLogController::class, 'index'])
            ->middleware('can:section.audit-log')
            ->name('audit-log.index');

        // Step 5.1: IAR number series (Admin). The section gate opens the page; IarNumberPolicy
        // and SetIarCounterRequest check iar.manage.
        Route::middleware('can:section.iar-numbers')
            ->controller(IarNumberController::class)
            ->group(function () {
                Route::get('iar-numbers', 'index')->name('iar-numbers.index');
                Route::put('iar-numbers/counter', 'setCounter')->name('iar-numbers.counter');
            });

        // Step 6.2: PAR / Sub-PAR / ICS number counters (Admin). PropertySeriesPolicy and SetPropertyCounterRequest
        // check property.manage-numbers.
        Route::middleware('can:section.property-numbers')
            ->controller(PropertyNumberController::class)
            ->group(function () {
                Route::get('property-numbers', 'index')->name('property-numbers.index');
                Route::put('property-numbers/counter', 'setCounter')->name('property-numbers.counter');
            });

        // Step 7.2: DV number counters (Admin). SetDvCounterRequest and the controller check dv.manage-numbers.
        Route::middleware('can:section.dv-numbers')
            ->controller(DvNumberController::class)
            ->group(function () {
                Route::get('dv-numbers', 'index')->name('dv-numbers.index');
                Route::put('dv-numbers/counter', 'setCounter')->name('dv-numbers.counter');
            });
    });
});

require __DIR__.'/settings.php';