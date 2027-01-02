<?php

/*
|--------------------------------------------------------------------------
| MMS general settings (not access rules; those are in mms_access.php)
|--------------------------------------------------------------------------
| display_timezone  The app stores times in UTC (config/app.php timezone stays
|                   "UTC"). Pages show times converted to this zone.
| property.par_threshold / ics_min_value   Part 3 value limits (PHP). UNRESOLVED:
|                   the final flowchart flags that the PAR and ICS thresholds
|                   overlap. Both are provisional until MMS answers.
| property.print.*  Step 6.3: fixed texts, issuer and paper of the printed PAR, Sub-PAR and ICS (MMS_PROPERTY_PRINT_PAPER, default a4).
| iar.processing_days      Days allowed to finish IAR processing (Part 2).
| delivery.notice_days     Days before the delivery date for the automatic notice
|                   (Part 1). Recorded only until Phase 11 (no emails yet).
| delivery.grace_period_*  Calendar days after the due date before a Notice to
|                   Terminate may be requested; access then closes unless the
|                   Head of MMS reopens it (Flow C). The final flowchart says
|                   3 to 7 days. min/max hold that range; grace_period_days is
|                   the value actually used (step 8.3a: provisional default 7,
|                   MMS_GRACE_PERIOD_DAYS overrides it; grace_provisional marks
|                   it unconfirmed). App\Support\PoTiming is the only reader.
| delivery.term_counting   How the Delivery Term counts days: "calendar" or
|                   "working" (working skips Sat/Sun; holidays come later).
|                   Provisional until MMS confirms.
| delivery.extension_counting  How an approved extension counts days. The
|                   flowchart says "working calendar days only", which is
|                   ambiguous; read as "working" for now, holidays to confirm.
|                   Both counting settings are used only by App\Support\DueDate.
| delivery.extension_max_days  The most days one extension may add (step 3.5,
|                   MMS_EXTENSION_MAX_DAYS in .env, default 90). A second
|                   extension may be recorded later; each one is capped.
| uploads.*         Limits for uploaded documents (see the note on PHP limits).
|                   Allowed types: pdf, jpg, jpeg, png (step 4.2). Step 4.2c: several
|                   files per request (max_files_per_request, max_request_kb).
| documents.types   Step 4.2c: the document types, ONE list, changed in this file only
|                   (no database table, no admin screen). Each entry: key (a
|                   PoDocumentType value), label (shown on screen), required (counts in
|                   the "x of y required types uploaded" indicator, which is information
|                   only and never blocks Submit), stage (po = may be chosen in the upload
|                   form; delivery and exception = not selectable there) and sort.
|                   THIS LIST IS A SAMPLE until the MMS Office sends the real checklist
|                   (step 7.1 reviews it). Required: PO Bundle (PO stage) and DR, OR, IAR
|                   (delivery stage, step 5.3: the completeness gate of a delivery).
| documents.delivery_in_pdf  Step 5.3: "on_upload" (default) or "when_complete": when delivery files join the PO's PDF.
|                   A new key needs a matching PoDocumentType case (no migration).
| pdf.qpdf_path     MMS_QPDF_PATH in .env: the ABSOLUTE path of the qpdf program
|                   (see docs/PDF-MERGE.md section 8). Used to check every
|                   uploaded PDF (step 4.2) and to build the consolidated PDF
|                   of a PO after every change to its documents (step 4.3).
|                   After changing .env: php artisan config:clear
| bizbox.enabled    BIZBOX_ENABLED in .env (default false). false = the app uses
|                   LocalPurchaseOrderProvider (our own database) and the BizBox
|                   provider is never created. true = the BizBox provider is used;
|                   today that is only a stub that throws "BizBox is not configured",
|                   so leave it false until Phase 13. After changing .env:
|                   php artisan config:clear
| print.*           Fixed text of the printed PO forms (step 4.5). Form 13 is printed
|                   by PoPrintService (step 4.6); form 04A follows in step 4.7.
|                   Nothing here is typed per PO.
|                   print.paper               "bond" (long bond, 8.5 x 13 in) or "a4".
|                                             MMS_PRINT_PAPER in .env, default bond.
|                                             Not confirmed by the office yet.
|                   print.header_13           The four header lines of form 13.
|                   print.certification_13    The Conforme text of form 13, exactly as
|                                             printed on the form (the scans spell
|                                             "confroms"; confirm with the office).
|                   print.place_of_delivery   name and address lines of form 13.
|                   print.payment_term        "Payment Term" text of form 13.
|                   print.signatories         The Medical Center Chief, newest
|                                             effective_from last. effective_from
|                                             null = in office since before this
|                                             list started. When the person changes,
|                                             ADD a new entry; do not edit the old
|                                             one, so old printouts stay explainable.
|                   print.accountant          Printed in the fund block of form 13.
|                   print.forms               Form number, revision and effectivity
|                                             date of each form (printed in the
|                                             footer or header).
|                   print.procurement_modes   The choices of "Mode of Procurement"
|                                             in the PO form. A PO stores the text,
|                                             so changing this list never changes
|                                             old POs. The Fund Cluster, Funds
|                                             Available and ORS/BURS block is not
|                                             stored; it prints blank.
|                   print.max_date_columns    The most delivery-date columns of the printed
|                                             Delivery Schedule (form 04A) and of the
|                                             quantity split on the PO form (step 3.3c).
|                                             MMS_MAX_DATE_COLUMNS in .env, default 4.
|                                             The scans show 2 plus the term column; raise
|                                             it only after a 04A print test shows it fits.
|                   Values come from the November 2026 scans (docs/PO-TEMPLATE.md);
|                   the office must confirm them.
| delivery.min_inspectors / max_inspectors  Step 5.2: how many inspectors one delivery
|                   may carry (MMS_DELIVERY_MIN_INSPECTORS, MMS_DELIVERY_MAX_INSPECTORS;
|                   default 1 and 3). The end-user is always exactly one person.
| delivery.allow_after_full  Step 6.1e: may a NEW delivery be recorded for a PO that is already fully delivered?
|                   MMS_DELIVERY_AFTER_FULL, default true = allowed, with a soft warning on the Record buttons
|                   and the form (over-delivery is the only reason to do it). Set false to refuse it (403 with
|                   the reason). Only adding is affected: editing, voiding and item entry are not. Derived each
|                   time from the totals, so a voided delivery that made the PO full frees it again.
| dv.*              Steps 7.1 and 7.2: the payment review (checks, severities, the supplier checklists, override permission) and
|                   the DV (numbering, tax and retention suggestions, accountant rule, modes of payment, transmittal). All
|                   PROVISIONAL; see the block above 'audit' for each key.
| audit.subject_types  Model class => label shown in the Audit Log filter.
|                   Later steps add Delivery, etc. here (step 6.1: DeliveryItem).
| audit.fields      Property key => label for the "what changed" column.
| audit.events      Event name => label.
|
| Status rules (which status may follow which) are NOT here: they live in
| app/Enums (PurchaseOrderStatus, DeliveryStatus, DvStatus, ReplacementStatus).
|
| After editing this file or .env: php artisan config:clear
*/

return [

    'display_timezone' => env('MMS_DISPLAY_TIMEZONE', 'Asia/Manila'),

    'property' => [
        // Step 6.2, PROVISIONAL until MMS answers (the final flowchart flags the PAR and ICS
        // thresholds as overlapping). Default rule (PHASE-6-PLAN Q4), per UNIT price in pesos:
        //   equipment above par_threshold ................ PAR + Sub-PAR
        //   equipment from ics_min_value up to and
        //   including par_threshold ...................... ICS
        //   equipment below ics_min_value ................ neither, remarks required
        //   not equipment ................................ nothing to issue
        // Changing a number here affects NEW decisions only: every decision stores the thresholds it was made with.
        // Set 'provisional' to false when MMS has confirmed; the "provisional" notices then disappear.
        'provisional' => true,
        'par_threshold' => 50000,
        'ics_min_value' => 1000,

        // Number formats: prefix + 2-digit year + hyphen + 4-digit sequence, e.g. PAR-26-0001. The prefixes are a
        // GUESS (the real forms were not seen); change them here before the first document is issued.
        'numbering' => [
            'prefixes' => [
                'par' => 'PAR-',
                'sub_par' => 'SPAR-',
                'ics' => 'ICS-',
            ],
        ],

        // Step 6.3: the printed PAR, Sub-PAR (form ZCMC-F-MM-01 Rev 2) and ICS (form ZCMC-F-MM-04 Rev 2). Fixed texts as
        // they appear on the forms (the footers keep the forms' own spelling "Goverment"; correct them here if MMS wants).
        // paper: "a4" (the forms are set to A4) or "bond"; MMS_PROPERTY_PRINT_PAPER in .env. The Fund Cluster, Property
        // Number, Inventory Item No. and Est. Useful Life are not held by the system and print empty.
        // par_issuer / ics_issuer: the person printed as "Issued by" / "Received from" (not typed per document).
        'print' => [
            'paper' => env('MMS_PROPERTY_PRINT_PAPER', 'a4'),
            'entity_name' => 'ZAMBOANGA CITY MEDICAL CENTER',
            'par_issuer' => ['name' => 'OMIBERTO P. PABLO JR', 'title' => 'Supervising Administrative Officer'],
            'ics_issuer' => ['name' => 'OMIBERTO P. PABLO JR.', 'title' => 'SUPERVISING ADMINISTRATIVE OFFICER - MMS'],
            'footer_par' => '(Adopted from Goverment Accounting Manual : Appendix 71)',
            'footer_ics' => '(Adopted from Goverment Accounting Manual: Appendix 59)',
        ],
    ],

    'iar' => [
        'processing_days' => 3,
    ],

    'delivery' => [
        'notice_days' => 3,

        // Final flowchart: 3 to 7 calendar days after the due date.
        'grace_period_min_days' => 3,
        'grace_period_max_days' => 7,

        // The value used (calendar days after the due date). Step 8.3a: PROVISIONAL default 7, the longest value of the
        // flowchart's 3 to 7 range, so nothing becomes "past grace" earlier than needed (PHASE-8-PLAN C1, open question M7:
        // one fixed number or per PO). MMS_GRACE_PERIOD_DAYS in .env overrides it. Read only through App\Support\PoTiming.
        // A value of null (set in a test) means "not chosen": a late PO is then "Overdue" and never "Past grace period".
        'grace_period_days' => filled(env('MMS_GRACE_PERIOD_DAYS'))
            ? (int) env('MMS_GRACE_PERIOD_DAYS')
            : 7,

        // Step 8.3a: true while the grace value is not confirmed by MMS (the dashboard says "provisional").
        'grace_provisional' => (bool) env('MMS_GRACE_PROVISIONAL', true),

        // Step 8.3b (Flow C): after the grace period a PO that is not fully delivered refuses new deliveries and new delivered
        // quantities until the Head of MMS reopens it (App\Support\DeliveryRule::graceLockReason). false = nothing is ever locked.
        'lock_after_grace' => (bool) env('MMS_LOCK_AFTER_GRACE', true),

        // Step 8.3b: how many calendar days a reopen lasts (valid_until = today + this). PROVISIONAL until MMS confirms (M8).
        'reopen_days' => (int) env('MMS_REOPEN_DAYS', 7),

        // "calendar" or "working". Provisional until MMS confirms.
        'term_counting' => env('MMS_DELIVERY_TERM_COUNTING', 'calendar'),

        // Flowchart: extensions count "working calendar days only".
        'extension_counting' => env('MMS_EXTENSION_COUNTING', 'working'),

        // Step 3.5: the most days a single extension may add.
        'extension_max_days' => (int) env('MMS_EXTENSION_MAX_DAYS', 90),

        // Step 5.2: how many inspectors one delivery may carry (the end-user is always exactly one).
        // Dec 4 note (decision 93): delivered quantities on "Record delivery". OFF until the MMS agrees, because they then count
        // BEFORE the delivery's documents are marked complete. The later screen keeps that rule.
        'items_at_record' => (bool) env('MMS_DELIVERY_ITEMS_AT_RECORD', false),

        'min_inspectors' => (int) env('MMS_DELIVERY_MIN_INSPECTORS', 1),
        'max_inspectors' => (int) env('MMS_DELIVERY_MAX_INSPECTORS', 3),

        // Step 6.1d: how many centavos the typed Amount of a delivery may differ from the value of its quantities
        // (quantity x unit price) and still count as "matches"; also the margin before "deliveries add up to more than
        // the PO total" is warned. 0 = exact to the centavo. Provisional: MMS has not said what the Amount is.
        // Set MMS_AMOUNT_TOLERANCE_CENTS in .env once decided (500 = PHP 5.00). A check only, never a block.
        'amount_tolerance_cents' => (int) env('MMS_AMOUNT_TOLERANCE_CENTS', 0),

        // Step 6.1e: may a new delivery be recorded after the PO is fully delivered? true (default) = yes, with a soft
        // warning; false = refused. Provisional: MMS has not answered whether the supplier may deliver more after full
        // (over-delivery) or whether that gets a new IAR. Set MMS_DELIVERY_AFTER_FULL=false in .env to block it.
        'allow_after_full' => (bool) env('MMS_DELIVERY_AFTER_FULL', true),
    ],

    /*
    | Upload limits.
    | max_size_kb is PER FILE, in kilobytes (Laravel's "max" rule uses KB).
    | PHP has its own limits that win over this number: upload_max_filesize
    | (one file) and post_max_size (the whole request). If PHP's limit is
    | smaller, PHP drops the upload before Laravel sees it and the form fails
    | with a confusing message. Keep this number at or below both, and
    | post_max_size at least (files per request x max_size_kb).
    | Set upload_max_filesize = 40M and post_max_size = 50M in the php.ini that
    | "php --ini" shows (the hospital server may differ).
    |
    | Step 4.2c: one upload form may send several files (all types together).
    | max_files_per_request is the most files in one request. max_request_kb is the
    | most TOTAL size of one request in KB (default 45 MB = 46080). Keep it BELOW
    | post_max_size (50M): the files travel in the same request as the form fields,
    | and a request over post_max_size is dropped by PHP before Laravel can give a
    | plain message. With 10 MB per file the total is the number that matters: 4 files
    | of 10 MB fit, 5 do not. PHP also has max_file_uploads (default 20): keep
    | max_files_per_request at or below it. The upload form and the Form Request both
    | check these two numbers first.
    */
    'uploads' => [
        'max_size_kb' => (int) env('MMS_MAX_UPLOAD_KB', 10240), // 10 MB per file
        'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
        'max_files_per_request' => (int) env('MMS_MAX_FILES_PER_REQUEST', 10),
        'max_request_kb' => (int) env('MMS_MAX_REQUEST_KB', 46080), // 45 MB in total, below post_max_size 50M
    ],

    'pdf' => [
        // Absolute path, for example C:\tools\qpdf\bin\qpdf.exe or /usr/bin/qpdf.
        'qpdf_path' => env('MMS_QPDF_PATH'),
    ],

    /*
    | Document types and checklists (step 4.2c, extended in step 5.3). Replace this list (this one place)
    | when the MMS Office sends the real checklist. See the note at the top of this file.
    |
    | stage     where the type may be chosen: "po" (PO upload form), "delivery" (the documents panel of a
    |           delivery) or "exception" (not selectable yet). A type may list SEVERAL stages, for example
    |           ['po', 'delivery'] for Supporting Document.
    | required  true = counts in the checklist of every stage the type is listed in. For a PO the indicator is
    |           information only; for a DELIVERY it is the completeness gate: the delivery cannot become
    |           "Documents complete" until every required delivery type has an active file.
    |           MMS has not defined the required supporting documents yet: today DR, OR and IAR only.
    |           To require another type, set required => true on its line; to drop one, set false. No code change.
    |
    | delivery_in_pdf  When a delivery's files join the PO's combined PDF (step 5.3):
    |           "on_upload"     (default) every active delivery file is in the PDF as soon as it is uploaded,
    |                           unless its delivery is voided.
    |           "when_complete" a delivery's files join the PDF only while the delivery is "Documents complete".
    |           After changing it, press "Rebuild combined PDF" on each PO (or just wait for its next change).
    | delivery_sort     Order of the types INSIDE one delivery in the combined PDF is the "sort" number below.
    */
    'documents' => [
        'checklist_is_sample' => true,

        // Step 4.8d (PROVISIONAL): a PO file with MORE pages than this and no page marks shows the hint "Mark what is inside?".
        // A hint only: marking is optional and never blocks anything.
        'contents_hint_pages' => 10,

        'delivery_in_pdf' => env('MMS_DELIVERY_IN_PDF', 'on_upload'),

        // Step 4.8j (PROVISIONAL, ask the MMS Head): files may still be ADDED after a PO is verified, with a reason.
        // Never voided or replaced. 'allowed' => false locks the documents at Verified again.
        'late_papers' => ['allowed' => true, 'reason_min' => 5],

        // Step 4.8j part 2 (PROVISIONAL, ask the MMS Head): where a NEW "one paper per file" upload of a PO goes.
        // 'groups' = right after the last file that already holds the same paper (no such file: at the end).
        // 'upload' = always at the end, in upload order. Decided once, at upload: existing files are never re-sorted.
        'order' => 'groups',

        'types' => [
            ['key' => 'po_bundle', 'label' => 'PO Bundle', 'required' => true, 'stage' => 'po', 'sort' => 10],
            ['key' => 'supplier_document_checklist', 'label' => 'Procurement Checklist (scanned form)', 'required' => false, 'stage' => 'po', 'sort' => 20],
            // Step 4.8e: the Guarantee Letter is now a line of the Procurement checklist, so it is no longer an upload type.
            // 'retired' = not offered for new uploads; files already stored under it keep their label and still show.
            ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter', 'required' => false, 'stage' => 'retired', 'sort' => 30],
            // Step 8.1b: also offered on the Termination tab (stage exception); stored there with termination_request_id.
            // Step 4.8e: no longer offered on the PO upload form (use "One paper per file" or "Others"). Old PO files still show.
            ['key' => 'supporting_document', 'label' => 'Supporting Document', 'required' => false, 'stage' => ['delivery', 'exception'], 'sort' => 40],
            // Step 4.8e: "One paper per file" on the PO upload form. Stage 'paper' = not in the document type list; the person picks the paper.
            ['key' => 'single_paper', 'label' => 'Single paper', 'required' => false, 'stage' => 'paper', 'sort' => 50],
            ['key' => 'other', 'label' => 'Others', 'required' => false, 'stage' => 'po', 'sort' => 99],

            // Delivery documents (step 5.3). DR, OR and IAR are required; the rest are optional.
            ['key' => 'notice_of_delivery', 'label' => 'Notice of Delivery', 'required' => false, 'stage' => 'delivery', 'sort' => 110],
            ['key' => 'dr', 'label' => 'DR', 'required' => true, 'stage' => 'delivery', 'sort' => 120],
            ['key' => 'iar', 'label' => 'IAR', 'required' => true, 'stage' => 'delivery', 'sort' => 130],
            ['key' => 'or', 'label' => 'OR', 'required' => true, 'stage' => 'delivery', 'sort' => 140],

            // Advance Notice Letter: filed under Flow B in the flowchart; also an optional delivery document (MMS to confirm, M10).
            // Step 8.2a: stages ['delivery', 'exception']. 'exception' = the Replacements tab (stored with replacement_request_id);
            // the delivery use stays until MMS answers M10.
            ['key' => 'advance_notice_letter', 'label' => 'Advance Notice Letter (OMCC)', 'required' => false, 'stage' => ['delivery', 'exception'], 'sort' => 150],

            // Flow A documents (step 8.1b: offered on the Termination tab only; never merged into the combined PDF).
            // pull_out_form is Flow B (step 8.2b) and is not offered on the Termination tab.
            ['key' => 'notice_of_termination', 'label' => 'Notice of Termination', 'required' => false, 'stage' => 'exception', 'sort' => 210],
            ['key' => 'pull_out_form', 'label' => 'Pull-Out Form', 'required' => false, 'stage' => 'exception', 'sort' => 220],
        ],
    ],

    /*
    | Step 4.8c: the PROCUREMENT checklist of a PO = the LEFT half ("Purchase Order") of the office form ZCMC-F-ACCTG-06.
    | The RIGHT half ("Payment") stays in dv.supplier_checklist and is used by the payment review. Read only through
    | App\Support\PoChecklistForm. PROVISIONAL: typed from three scanned forms; which lines are required is a GUESS
    | (everything is required except lines that say "if applicable", "for stocking", Consulting, Infra and the FDA lines).
    | sample          true until MMS confirms the lists and the required lines.
    | mode_map        the PO's "Mode of procurement" text => a form FAMILY (compared without case). Emergency Cases use the
    |                 Emergency form (step 4.8e).
    | fallback_family used when the PO has no mode, or one that is not in mode_map. The panel says so.
    | forms           family, label, form_no, revision, effectivity (text shown), effective_from (Y-m-d, used to pick the
    |                 revision from the PO date), footnote and items. An item key is a PAPER KIND: the same paper has the same
    |                 key in every form, so marks carry over when the form changes. maps_to = the key of the matching line of
    |                 the PAYMENT checklist (used to pre-fill a payment review), or null when there is none.
    | Revision rule   the newest form of the family whose effective_from is on or before the PO date; a PO date before every
    |                 revision (or no PO date) gets the oldest or newest respectively. A person may pick another form on the PO.
    */
    /*
    | Step 4.8i (PROVISIONAL): the words on the PO checklist. The stored values stay ok / missing / na, so to get
    | "Missing" back change only the word here. The payment review checklist of the DV Team does not use this.
    */
    'checklist_labels' => ['ok' => 'OK', 'missing' => 'With Comments', 'na' => 'N/A'],

    'procurement_checklists' => [
        'sample' => true,

        'mode_map' => [
            'Competitive/Public Bidding' => 'competitive',
            'Nego. Proc. - Small Value Procurement' => 'small_value',
            'Nego. Proc. - Emergency Cases' => 'emergency',
        ],

        'fallback_family' => 'competitive',

        'forms' => [
            'competitive_r3' => [
                'family' => 'competitive',
                'label' => 'Checklist for Alternative Procurement: Competitive',
                'form_no' => 'ZCMC-F-ACCTG-06-G',
                'revision' => '3',
                'effectivity' => 'July 21, 2026',
                'effective_from' => '2026-07-21',
                'footnote' => 'GPPB Resolution No. 06-2026 dated 3 February 2026; Section 27, 34 and 54.2 of RA No 12009; FDA Circular (FC) No. 2021-002-A, FC No. 2024-003.',
                'items' => [
                    ['key' => 'purchase_order', 'label' => 'Purchase Order (PO)', 'required' => true, 'maps_to' => 'po_conformed'],
                    ['key' => 'burs_obr', 'label' => 'BUR\'s / OBR\'s', 'required' => true, 'maps_to' => 'burs_obr'],
                    ['key' => 'stock_position', 'label' => 'Stock Position (for stocking)', 'required' => false, 'maps_to' => 'stock_position'],
                    ['key' => 'delivery_schedule', 'label' => 'Delivery Schedule (if applicable)', 'required' => false, 'maps_to' => 'delivery_schedule'],
                    ['key' => 'coa_transmittal', 'label' => 'COA Transmittal', 'required' => true, 'maps_to' => 'coa_transmittal'],
                    ['key' => 'fda_cpr', 'label' => 'FDA Certificate of Product Registration (for Drugs and Meds) / Certificate of Medical Devices Registration (for Medical Supplies, Equipments and Instruments)', 'required' => false, 'maps_to' => 'fda_cpr'],
                    ['key' => 'fda_lto', 'label' => 'FDA License to Operate (for Drugs and Meds, Medical Supplies, Equipments and Instruments)', 'required' => false, 'maps_to' => 'fda_lto'],
                    ['key' => 'philgeps_cert', 'label' => 'PhilGEPS Certificate of Registration (Platinum)', 'required' => true, 'maps_to' => 'philgeps_cert'],
                    ['key' => 'oss', 'label' => 'Omnibus Sworn Statements (OSS)', 'required' => true, 'maps_to' => 'oss'],
                    ['key' => 'mayors_permit', 'label' => 'Mayor\'s / Business Permit (for an expired permit, the old permit and the receipt for renewal can be attached)', 'required' => true, 'maps_to' => 'mayors_permit'],
                    ['key' => 'bac_resolution', 'label' => 'BAC Resolutions', 'required' => true, 'maps_to' => 'bac_resolution'],
                    ['key' => 'abstract_of_bids', 'label' => 'Abstract of Bids', 'required' => true, 'maps_to' => 'abstract_of_bids'],
                    ['key' => 'sealed_bids', 'label' => 'Sealed Bids', 'required' => true, 'maps_to' => 'sealed_bids'],
                    ['key' => 'purchase_request', 'label' => 'Purchase Request (PR)', 'required' => true, 'maps_to' => 'purchase_request'],
                    ['key' => 'caf', 'label' => 'Certification as to Availability of Funds (CAF)', 'required' => true, 'maps_to' => 'caf'],
                    ['key' => 'philgeps_posting_itb', 'label' => 'PhilGEPS posting of Invitation to Bid', 'required' => true, 'maps_to' => 'philgeps_posting_itb'],
                    ['key' => 'website_posting_itb', 'label' => 'Website posting of Invitation to Bid', 'required' => true, 'maps_to' => 'website_posting_itb'],
                    ['key' => 'philgeps_posting_award', 'label' => 'PhilGEPS Posting of Award', 'required' => true, 'maps_to' => 'philgeps_award_posting'],
                    ['key' => 'ntp_unsigned', 'label' => 'Notice to Proceed (Unsigned)', 'required' => true, 'maps_to' => null],
                    ['key' => 'noa_signed', 'label' => 'Notice of Award (Signed)', 'required' => true, 'maps_to' => 'noa_signed'],
                    ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter', 'required' => true, 'maps_to' => 'guarantee_letter'],
                ],
            ],
            'small_value_r3' => [
                'family' => 'small_value',
                'label' => 'Checklist for Alternative Procurement: Small Value (P2,000,000.00 below)',
                'form_no' => 'ZCMC-F-ACCTG-06-C',
                'revision' => '3',
                'effectivity' => 'July 21, 2026',
                'effective_from' => '2026-07-21',
                'footnote' => 'GPPB Resolution No. 06-2026 dated 3 February 2026; Section 27, 34 and 54.2 of RA No 12009; FDA Circular (FC) No. 2021-002-A, FC No. 2024-003.',
                'items' => [
                    ['key' => 'purchase_order', 'label' => 'Purchase Order (PO)', 'required' => true, 'maps_to' => 'po_conformed'],
                    ['key' => 'burs_obr', 'label' => 'BUR\'s / OBR\'s', 'required' => true, 'maps_to' => 'burs_obr'],
                    ['key' => 'bac_resolution', 'label' => 'BAC Resolution', 'required' => true, 'maps_to' => 'bac_resolution'],
                    ['key' => 'stock_position', 'label' => 'Stock Position (for stocking items)', 'required' => false, 'maps_to' => 'stock_position'],
                    ['key' => 'abstract_of_quotations', 'label' => 'Abstract of Quotations with validation', 'required' => true, 'maps_to' => 'abstract_of_quotations'],
                    ['key' => 'evaluation', 'label' => 'Evaluation (if not the lowest bidder / tie bids)', 'required' => false, 'maps_to' => 'evaluation'],
                    ['key' => 'technical_specs', 'label' => 'Technical Specifications (if applicable)', 'required' => false, 'maps_to' => 'technical_specs'],
                    ['key' => 'price_quotations', 'label' => 'Price Quotations with validation (at least 3)', 'required' => true, 'maps_to' => 'price_quotations'],
                    ['key' => 'document_request_list', 'label' => 'Document Request List (at least 3 suppliers)', 'required' => true, 'maps_to' => 'document_request_list'],
                    ['key' => 'philgeps_cert', 'label' => 'PhilGEPS Organization ID / PhilGEPS Certification (for Red Membership - Merchant Details from PhilGEPS)', 'required' => true, 'maps_to' => 'philgeps_cert'],
                    ['key' => 'philgeps_posting_itb', 'label' => 'PhilGEPS posting of Invitation to Bid', 'required' => true, 'maps_to' => 'philgeps_posting_itb'],
                    ['key' => 'website_posting_itb', 'label' => 'Website posting of Invitation to Bid', 'required' => true, 'maps_to' => 'website_posting_itb'],
                    ['key' => 'mayors_permit', 'label' => 'Mayor\'s / Business Permit (for an expired permit, the old permit and the receipt for renewal can be attached)', 'required' => true, 'maps_to' => 'mayors_permit'],
                    ['key' => 'professional_license', 'label' => 'Professional License / CV (Consulting)', 'required' => false, 'maps_to' => null],
                    ['key' => 'pcab_license', 'label' => 'PCAB License and Registration (Infra)', 'required' => false, 'maps_to' => null],
                    ['key' => 'fda_cpr', 'label' => 'FDA Certificate of Product Registration (for Drugs and Meds) / Certificate of Medical Devices Registration (for Medical Supplies, Equipment and Instruments)', 'required' => false, 'maps_to' => 'fda_cpr'],
                    ['key' => 'fda_lto', 'label' => 'FDA License to Operate (for Drugs and Meds, Medical Supplies, Equipments and Instruments)', 'required' => false, 'maps_to' => 'fda_lto'],
                    ['key' => 'itr', 'label' => 'Annual Income / Business Tax Return (for ABC of 500,000 and above)', 'required' => true, 'maps_to' => 'itr'],
                    ['key' => 'oss', 'label' => 'Omnibus Sworn Statement (for ABC above 50,000)', 'required' => true, 'maps_to' => 'oss'],
                    ['key' => 'purchase_request', 'label' => 'Purchase Request (PR)', 'required' => true, 'maps_to' => 'purchase_request'],
                    ['key' => 'caf', 'label' => 'Certification as to Availability of Funds (CAF)', 'required' => true, 'maps_to' => 'caf'],
                    ['key' => 'philgeps_posting_award', 'label' => 'PhilGEPS Posting of Award (for ABC above 50,000)', 'required' => true, 'maps_to' => 'philgeps_award_posting'],
                    ['key' => 'certification_svp', 'label' => 'Certification for Small Value Procurement', 'required' => true, 'maps_to' => 'certification_svp'],
                    ['key' => 'ntp_unsigned', 'label' => 'Notice to Proceed (Unsigned)', 'required' => true, 'maps_to' => null],
                    ['key' => 'noa_signed', 'label' => 'Notice of Award (Signed)', 'required' => true, 'maps_to' => 'noa_signed'],
                    ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter', 'required' => true, 'maps_to' => 'guarantee_letter'],
                ],
            ],
            // Step 4.8e (PROVISIONAL): form ZCMC-F-ACCTG-06-D, left half "Purchase Order", plus the Guarantee Letter.
            'emergency_r4' => [
                'family' => 'emergency',
                'label' => 'Checklist for Alternative Procurement: Emergency',
                'form_no' => 'ZCMC-F-ACCTG-06-D',
                'revision' => '4',
                'effectivity' => 'July 21, 2026',
                'effective_from' => '2026-07-21',
                'footnote' => 'GPPB Resolution No. 06-2026 dated 3 February 2026; Section 26 and 35.2 of RA No 12009; FDA Circular (FC) No. 2021-002-A, FC No. 2024-003.',
                'items' => [
                    ['key' => 'purchase_order', 'label' => 'Purchase Order (PO)', 'required' => true, 'maps_to' => 'po_conformed'],
                    ['key' => 'burs_obr', 'label' => 'BUR\'s / OBR\'s', 'required' => true, 'maps_to' => 'burs_obr'],
                    ['key' => 'bac_resolution', 'label' => 'BAC Resolution', 'required' => true, 'maps_to' => 'bac_resolution'],
                    ['key' => 'stock_position', 'label' => 'Stock Position (if applicable)', 'required' => false, 'maps_to' => 'stock_position'],
                    ['key' => 'price_quotations', 'label' => 'Price Quotations with validation', 'required' => true, 'maps_to' => 'price_quotations'],
                    ['key' => 'fda_cpr', 'label' => 'FDA Certificate of Product Registration (for Drugs and Meds) / Certificate of Medical Devices Registration', 'required' => false, 'maps_to' => 'fda_cpr'],
                    ['key' => 'fda_lto', 'label' => 'FDA License to Operate', 'required' => false, 'maps_to' => 'fda_lto'],
                    ['key' => 'itr', 'label' => 'Annual Income / Business Tax Return (for ABC of 500,000 and above)', 'required' => true, 'maps_to' => 'itr'],
                    ['key' => 'oss', 'label' => 'Omnibus Sworn Statement (for ABC above 50,000)', 'required' => true, 'maps_to' => 'oss'],
                    ['key' => 'mayors_permit', 'label' => 'Mayor\'s / Business Permit (for an expired permit, the old permit and the receipt for renewal can be attached)', 'required' => true, 'maps_to' => 'mayors_permit'],
                    ['key' => 'certificate_of_emergency', 'label' => 'Certificate of Emergency', 'required' => true, 'maps_to' => 'certificate_of_emergency'],
                    ['key' => 'stocking_justification', 'label' => 'Justification for Stocking Items for More Than One Month', 'required' => false, 'maps_to' => 'stocking_justification'],
                    ['key' => 'purchase_request', 'label' => 'Purchase Request (PR)', 'required' => true, 'maps_to' => 'purchase_request'],
                    ['key' => 'caf', 'label' => 'Certification as to Availability of Funds (CAF)', 'required' => true, 'maps_to' => 'caf'],
                    ['key' => 'ntp_unsigned', 'label' => 'Notice to Proceed (Unsigned)', 'required' => true, 'maps_to' => null],
                    ['key' => 'noa_signed', 'label' => 'Notice of Award (Signed)', 'required' => true, 'maps_to' => 'noa_signed'],
                    ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter', 'required' => true, 'maps_to' => 'guarantee_letter'],
                ],
            ],
        ],
    ],

    'bizbox' => [
        // Read the shared switch as a real boolean ("false" in .env must mean false).
        'enabled' => filter_var(env('BIZBOX_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'print' => [
        // Step 4.6. Set MMS_PRINT_PAPER in .env to "a4" if the office prints on A4. After changing .env: php artisan config:clear
        'paper' => env('MMS_PRINT_PAPER', 'bond'),

        'header_13' => [
            'Republic of the Philippines',
            'Department of Health',
            'ZAMBOANGA CITY MEDICAL CENTER',
            'Dr. D. Evangelista St., Sta. Catalina, Zamboanga City, 7000',
        ],

        'certification_13' => 'I hereby certify that I am authorized to receive this document and that the company confroms to the Terms and Conditions set forth on the final page of this document.',

        'place_of_delivery' => [
            'name' => 'Zamboanga City Medical Center',
            'address' => 'Dr. Evangelista Street Sta. Catalina Zamboanga City Zamboanga Del Sur Philippines 7000',
        ],

        'payment_term' => 'Refer to Terms and Conditions',

        // The Medical Center Chief who signs the PO. Add a new entry when the person changes.
        'signatories' => [
            [
                'name' => 'AFDAL B. KUNTING, MD, MPH, FPCP',
                'title' => 'Medical Center Chief II',
                'effective_from' => null, // start date not known yet (name as printed on the Nov 2026 scans)
            ],
        ],

        'accountant' => [
            'name' => 'FRITZIE LYNN T. CABILIN',
            'title' => 'Accountant IV - Accounting Section',
        ],

        'forms' => [
            '13' => [
                'number' => 'ZCMC-F-PROC-13',
                'revision' => '12',
                'effectivity_date' => '2025-02-24',
            ],
            '04A' => [
                'number' => 'ZCMC-F-PROC-04A',
                'revision' => '0',
                'effectivity_date' => '2026-05-25',
            ],
        ],

        // Step 3.3c: the most date columns on form 04A (and in the PO form's quantity split).
        'max_date_columns' => (int) env('MMS_MAX_DATE_COLUMNS', 4),

        // The three values seen on the scans. Procurement confirms the full list.
        'procurement_modes' => [
            'Competitive/Public Bidding',
            'Nego. Proc. - Emergency Cases',
            'Nego. Proc. - Small Value Procurement',
        ],
    ],

    /*
    | Part 4, step 7.1: the payment review (PHASE-7-PLAN D1, D4 to D7). PROVISIONAL: every value here waits for MMS and
    | Accounting; a review stores `rule_provisional`. App\Support\PaymentReadinessRule is the only class that reads this block.
    | provisional      true shows the "provisional" notice on the DV screens; set false when MMS has confirmed.
    | scope            "po_deliveries": one review (later one DV) pays ONE PO and one or more of its deliveries.
    | max_deliveries   the most deliveries one review may hold; null = no limit. 1 = "one DV per delivery".
    | override.permission  the permission that may record an override (the MMS Head). It never waives a "block" check.
    | checks           the readiness checks, in display order. severity: "block" (nobody can waive it), "waivable" (the MMS
    |                  Head may override it, with a reason) or "warn" (information only). A check that is not listed here is
    |                  not evaluated; an unknown severity counts as "block". Keys are fixed in code:
    |                    delivery_documents  every delivery is "Documents complete"
    |                    supplier_checklist  every REQUIRED checklist item is marked OK or N/A
    |                    has_quantities      every delivery has an active delivered-quantity row
    |                    po_state            the PO is in dv.payable_po_statuses (verified; cancelled and terminated
    |                                        since step 8.1b) and not closed
    |                    no_voided           no delivery of the review was voided
    |                    property_docs       every delivered line has its equipment decision and PAR / Sub-PAR / ICS (step 6.2)
    |                    open_replacements   a delivered item of the review is still waiting to be replaced by the supplier (step 8.2b, R6;
    |                                        waivable because M11 is open: is a rejected item paid? Delete this line to switch the check off)
    |                    amount_check        typed Amount against quantity x price (step 6.1d), information only
    | supplier_checklist  one list per MODE OF PROCUREMENT (the PO's `mode_of_procurement` text, matched through `mode_map`),
    |                  read from the ZCMC "Checklist for Alternative Procurement" forms (Payment column), `sample` true until the
    |                  MMS Office confirms them. A review COPIES the list it started with (form, revision and items), so a later
    |                  change here never alters an open review. A PO with no mode, or one not in `mode_map`, gets `fallback_form`
    |                  and the page says so. required: true = must be marked OK or N/A; false = "if applicable", never blocks.
    |                  The DV itself, the IAR, the charge invoice / DR and the ICS are NOT listed: the system holds or makes
    |                  them (delivery documents check, property check, step 7.2). To change a form: edit it here, no code change.
    |
    | Step 7.2 (the DV; PHASE-7-PLAN D2, D3, D8; every value PROVISIONAL, a DV stores `rule_provisional`):
    | numbering        prefix, year_digits (2 or 4) and padding of the DV number: V- + 26 + - + 0001 = V-26-0001. A GUESS (the
    |                  workbook prints "V - 25 -" plus a serial; question M2). Staff confirm or type the number when they generate.
    | modes_of_payment the choices of "Mode of Payment" on the DV (typed by the Processor, empty by default).
    | tax              SUGGESTED deduction rows (staff accept or change each one; question M7, Accounting must confirm):
    |                    vat_divisor_bp   11200 = the gross of a VAT-registered supplier is divided by 1.12 to get the base
    |                    types            vat_reg / non_vat / tax_exempt: `base` (net_of_vat or gross) and the `rows`: kind, label and
    |                                     rate_bp (basis points, 100 = 1%; a number, or one per supply group goods / services)
    |                    supply_types     the "Type of supplies" list of the workbook: label, group (goods or services),
    |                                     retention_bp (500 = 5%) and retention_default (the "with retention" tick starts on)
    |                  The workbook ALSO takes 5% VAT of the gross from a NON-VAT supplier; that looks wrong, so it is kept here
    |                  only because the workbook does it (non_vat, row "vat"): ask Accounting, then change or remove the row.
    | accountant_rules who prints under "C. Certified": `line_cents` (50,000,000 = PHP 500,000.00), `basis` (amount_due like the
    |                  workbook, or gross), `above` and `at_or_below` (name and position). The Medical Center Chief under "D" is
    |                  the newest entry of print.signatories. Both are copied onto the DV when it is saved.
    | transmittal      mode daily_batch (a DV joins the open transmittal of that day; step 7.2b) or per_dv; numbered false.
    */
    'dv' => [
        'provisional' => true,
        'scope' => 'po_deliveries',
        'max_deliveries' => null,

        'numbering' => [
            'prefix' => 'V-',
            'year_digits' => 2,
            'padding' => 4,
        ],

        'modes_of_payment' => [
            'mds_check' => 'MDS Check',
            'commercial_check' => 'Commercial Check',
            'ada' => 'ADA',
            'others' => 'Others (please specify)',
        ],

        'tax' => [
            'vat_divisor_bp' => 11200,

            'types' => [
                'vat_reg' => [
                    'label' => 'VAT-registered',
                    'base' => 'net_of_vat',
                    'rows' => [
                        ['kind' => 'withholding_tax', 'label' => 'W/Holding Tax', 'rate_bp' => ['goods' => 100, 'services' => 100]],
                        ['kind' => 'vat', 'label' => 'VAT', 'rate_bp' => 500],
                    ],
                ],
                'non_vat' => [
                    'label' => 'Non-VAT',
                    'base' => 'gross',
                    'rows' => [
                        ['kind' => 'withholding_tax', 'label' => 'W/Holding Tax', 'rate_bp' => ['goods' => 100, 'services' => 1000]],
                        ['kind' => 'vat', 'label' => 'VAT', 'rate_bp' => 500],
                    ],
                ],
                'tax_exempt' => [
                    'label' => 'Tax-exempt',
                    'base' => 'gross',
                    'rows' => [],
                ],
            ],

            'supply_types' => [
                'drugs_meds' => ['label' => 'Drugs and meds', 'group' => 'goods', 'retention_bp' => 100, 'retention_default' => false],
                'medical_supplies' => ['label' => 'Medical/surgical supplies', 'group' => 'goods', 'retention_bp' => 100, 'retention_default' => false],
                'office_supplies' => ['label' => 'Office supplies', 'group' => 'goods', 'retention_bp' => 100, 'retention_default' => false],
                'medical_equipment' => ['label' => 'Medical equipment', 'group' => 'goods', 'retention_bp' => 500, 'retention_default' => true],
                'office_equipment' => ['label' => 'Office equipment', 'group' => 'goods', 'retention_bp' => 500, 'retention_default' => true],
                'other_equipment' => ['label' => 'Other equipment', 'group' => 'goods', 'retention_bp' => 500, 'retention_default' => true],
                'motor_vehicle' => ['label' => 'Motor vehicle', 'group' => 'goods', 'retention_bp' => 500, 'retention_default' => true],
                'medical_books' => ['label' => 'Medical books', 'group' => 'goods', 'retention_bp' => 500, 'retention_default' => true],
                'maintenance_calibration' => ['label' => 'Preventive maintenance/calibration services', 'group' => 'services', 'retention_bp' => 100, 'retention_default' => false],
                'accommodation_catering' => ['label' => 'Accommodation/catering services', 'group' => 'services', 'retention_bp' => 100, 'retention_default' => false],
                'other_services' => ['label' => 'Other services', 'group' => 'services', 'retention_bp' => 100, 'retention_default' => false],
            ],
        ],

        'accountant_rules' => [
            'line_cents' => 50000000,
            'basis' => 'amount_due',
            'above' => ['name' => 'FRITZIE LYNN T. CABILIN-RAMOS', 'position' => 'Accountant IV'],
            'at_or_below' => ['name' => 'HAZEL T. MANANQUIL', 'position' => 'Accountant III'],
        ],

        'transmittal' => [
            'mode' => 'daily_batch',
            'numbered' => false,
        ],

        // Step 7.3a (PHASE-7-PLAN D10): the handover of the DV package to Finance. PROVISIONAL until DPU and Finance answer M10.
        // The proof is optional. A photo stays refused until the DPU clears it (set MMS_DV_HANDOVER_PHOTO=true then).
        'handover' => [
            'signature_scan' => true,
            'photo_enabled' => (bool) env('MMS_DV_HANDOVER_PHOTO', false),
        ],

        // Step 7.3a (D11): what the Cashier must type when marking a payment disbursed. Keys: check_ada_no, payment_date,
        // bank_name_account, or_no, or_date, jev_no. PROVISIONAL (the list is a guess from section E of the form).
        'finance' => [
            'required' => ['check_ada_no', 'payment_date', 'bank_name_account'],
        ],

        // Step 7.2b: the printed DV and IAR Transmittal. Form numbers are read from the footers of the office workbook.
        // A4 like the property forms (the forms are A4); MMS_DV_PRINT_PAPER=bond switches to long bond.
        'print' => [
            'paper' => env('MMS_DV_PRINT_PAPER', 'a4'),
            'dv_form' => ['no' => 'ZCMC-F-ACCTG-01', 'revision' => '1', 'effectivity' => 'August 1, 2016'],
            'transmittal_form' => ['no' => 'ZCMC-F-MM-35', 'revision' => '1', 'effectivity' => 'April 1, 2022'],
            // How many "LESS ..." lines the voucher has room for; more rows are cut and the audit entry says so.
            'deduction_lines' => 5,
            'accountant_caption' => 'Head, Accounting Unit/Authorized Representative',
            'remark_return' => 'RETURN',
        ],

        'override' => [
            'permission' => 'dv.override-incomplete',
        ],

        // Step 8.1b (PROVISIONAL, PHASE-8-PLAN T5 / M13): the PO statuses whose delivered goods can still be put on a
        // payment review and a DV. Cancelled and Terminated are in the list so a PO that ended early with delivered but
        // unpaid deliveries can be paid and then close (PoClosingRule). Read by PaymentReadinessRule::payableStatuses()
        // (createBlockReason, the po_state check) and the queue queries of PaymentReviewService. Remove the two values if
        // Accounting says delivered goods of a terminated PO are not paid.
        'payable_po_statuses' => ['verified', 'cancelled', 'terminated'],

        'checks' => [
            ['key' => 'delivery_documents', 'label' => 'Delivery documents complete', 'severity' => 'waivable'],
            ['key' => 'supplier_checklist', 'label' => 'Supplier document checklist', 'severity' => 'waivable'],
            ['key' => 'has_quantities', 'label' => 'Delivered quantities entered', 'severity' => 'block'],
            ['key' => 'po_state', 'label' => 'PO payable (verified, cancelled or terminated) and open', 'severity' => 'block'],
            ['key' => 'no_voided', 'label' => 'No voided delivery', 'severity' => 'block'],
            ['key' => 'property_docs', 'label' => 'Equipment decisions and PAR / ICS done', 'severity' => 'waivable'],
            ['key' => 'open_replacements', 'label' => 'No delivered item waiting to be replaced', 'severity' => 'waivable'],
            ['key' => 'amount_check', 'label' => 'Typed Amount matches quantity x price', 'severity' => 'warn'],
            // Step 4.8f: warns only (never blocks). A PO whose Procurement checklist was never filled gets no warning.
            ['key' => 'procurement_checklist', 'label' => 'Procurement checklist', 'severity' => 'warn'],
        ],

        'supplier_checklist' => [
            'sample' => true,

            // The PO's "Mode of procurement" text (print.procurement_modes) => the form below. Compared without case.
            'mode_map' => [
                'Competitive/Public Bidding' => 'competitive',
                'Nego. Proc. - Small Value Procurement' => 'small_value',
                'Nego. Proc. - Emergency Cases' => 'emergency',
            ],

            // Used when the PO has no mode, or a mode that is not in the map. The review page says so.
            'fallback_form' => 'competitive',

            'forms' => [
                'competitive' => [
                    'label' => 'Checklist for Alternative Procurement: Competitive',
                    'form_no' => 'ZCMC-F-ACCTG-06-G',
                    'revision' => '3',
                    'effectivity' => 'July 21, 2026',
                    'items' => [
                        ['key' => 'po_conformed', 'label' => 'Approved Purchase Order conformed by the supplier', 'required' => true],
                        ['key' => 'burs_obr', 'label' => "BUR's / OBR's", 'required' => true],
                        ['key' => 'ntp_signed', 'label' => 'Notice to Proceed (signed)', 'required' => true],
                        ['key' => 'noa_signed', 'label' => 'Notice of Award (signed)', 'required' => true],
                        ['key' => 'bac_resolution', 'label' => 'BAC Resolution', 'required' => true],
                        ['key' => 'purchase_request', 'label' => 'Purchase Request (PR)', 'required' => true],
                        ['key' => 'caf', 'label' => 'Certification as to Availability of Funds (CAF)', 'required' => true],
                        ['key' => 'mayors_permit', 'label' => "Mayor's / Business Permit (old permit and receipt for renewal if expired)", 'required' => true],
                        ['key' => 'philgeps_award_posting', 'label' => 'PhilGEPS posting of Award, PO and NTP', 'required' => true],
                        ['key' => 'website_award_posting', 'label' => 'Website posting of Award, PO and NTP', 'required' => true],
                        ['key' => 'coa_transmittal', 'label' => 'COA Transmittal', 'required' => true],
                        ['key' => 'philgeps_cert', 'label' => 'PhilGEPS Certificate of Registration (Platinum)', 'required' => true],
                        ['key' => 'oss', 'label' => 'Omnibus Sworn Statement (OSS)', 'required' => true],
                        ['key' => 'abstract_of_bids', 'label' => 'Abstract of Bids', 'required' => true],
                        ['key' => 'sealed_bids', 'label' => 'Sealed Bids', 'required' => true],
                        ['key' => 'philgeps_posting_itb', 'label' => 'PhilGEPS posting of Invitation to Bid', 'required' => true],
                        ['key' => 'website_posting_itb', 'label' => 'Website posting of Invitation to Bid', 'required' => true],
                        ['key' => 'fda_cpr', 'label' => 'FDA Certificate of Product Registration / Certificate of Medical Devices Registration (if applicable)', 'required' => false],
                        ['key' => 'fda_lto', 'label' => 'FDA License to Operate (if applicable)', 'required' => false],
                        ['key' => 'stock_position', 'label' => 'Stock Position (for stocking)', 'required' => false],
                        ['key' => 'delivery_schedule', 'label' => 'Delivery Schedule (if applicable)', 'required' => false],
                        ['key' => 'warranty_cert', 'label' => 'Warranty Certificate (for equipment)', 'required' => false],
                        ['key' => 'calibration_cert', 'label' => 'Calibration Certificate (for equipment, if applicable)', 'required' => false],
                        ['key' => 'training_cert', 'label' => 'Certificate of Training (for equipment, if applicable)', 'required' => false],
                        ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter of Supplier (if applicable)', 'required' => false],
                        ['key' => 'par_receipt', 'label' => 'Property Acknowledgment Receipt (equipment of 50,000 php and above)', 'required' => false],
                        ['key' => 'vat_exempt_cert', 'label' => 'Updated certificate of VAT-exempt medicines / medical devices (Covid-19, until Dec. 31, 2023 only)', 'required' => false],
                        ['key' => 'extension_request', 'label' => 'Letter of request for extension of delivery term / waiver of liquidated damages (if applicable)', 'required' => false],
                        ['key' => 'extension_approved', 'label' => 'Approved letter for extension (if applicable)', 'required' => false],
                        ['key' => 'participants_list', 'label' => 'List of participants for seminars / trainings (if applicable)', 'required' => false],
                        ['key' => 'recipients_list', 'label' => 'List of recipients for tokens / giveaways / souvenirs (if applicable)', 'required' => false],
                        ['key' => 'cancellation_letter', 'label' => 'Letter of cancellation for undelivered items (if applicable)', 'required' => false],
                        ['key' => 'cancellation_reply', 'label' => 'Reply letter to the cancellation (ZCMC, if applicable)', 'required' => false],
                        ['key' => 'ld_certification', 'label' => 'Certification on the date for computation of liquidating damages (if applicable)', 'required' => false],
                    ],
                ],
                'small_value' => [
                    'label' => 'Checklist for Alternative Procurement: Small Value',
                    'form_no' => 'ZCMC-F-ACCTG-06-C',
                    'revision' => '3',
                    'effectivity' => 'July 21, 2026',
                    'items' => [
                        ['key' => 'po_conformed', 'label' => 'Approved Purchase Order conformed by the supplier', 'required' => true],
                        ['key' => 'burs_obr', 'label' => "BUR's / OBR's", 'required' => true],
                        ['key' => 'ntp_signed', 'label' => 'Notice to Proceed (signed)', 'required' => true],
                        ['key' => 'noa_signed', 'label' => 'Notice of Award (signed)', 'required' => true],
                        ['key' => 'bac_resolution', 'label' => 'BAC Resolution', 'required' => true],
                        ['key' => 'purchase_request', 'label' => 'Purchase Request (PR)', 'required' => true],
                        ['key' => 'caf', 'label' => 'Certification as to Availability of Funds (CAF)', 'required' => true],
                        ['key' => 'mayors_permit', 'label' => "Mayor's / Business Permit (old permit and receipt for renewal if expired)", 'required' => true],
                        ['key' => 'certification_svp', 'label' => 'Certification for Small Value Procurement', 'required' => true],
                        ['key' => 'philgeps_award_posting', 'label' => 'PhilGEPS posting of Award (ABC above 50,000)', 'required' => true],
                        ['key' => 'website_award_posting', 'label' => 'Website posting of Award, PO and NTP (if necessary)', 'required' => true],
                        ['key' => 'abstract_of_quotations', 'label' => 'Abstract of Quotations with validation', 'required' => true],
                        ['key' => 'price_quotations', 'label' => 'Price Quotations with validation (at least 3)', 'required' => true],
                        ['key' => 'document_request_list', 'label' => 'Document Request List', 'required' => true],
                        ['key' => 'philgeps_cert', 'label' => 'PhilGEPS Organization ID / PhilGEPS Certification (for Red Membership - Merchant Details from PhilGEPS)', 'required' => true],
                        ['key' => 'philgeps_posting_itb', 'label' => 'PhilGEPS posting of Invitation to Bid', 'required' => true],
                        ['key' => 'website_posting_itb', 'label' => 'Website posting of Invitation to Bid', 'required' => true],
                        ['key' => 'itr', 'label' => 'Annual Income Tax Return (ITR, above 500,000 php)', 'required' => true],
                        ['key' => 'oss', 'label' => 'Omnibus Sworn Statement (OSS, above 50,000 php)', 'required' => true],
                        ['key' => 'fda_cpr', 'label' => 'FDA Certificate of Product Registration / Certificate of Medical Devices Registration (if applicable)', 'required' => false],
                        ['key' => 'fda_lto', 'label' => 'FDA License to Operate (if applicable)', 'required' => false],
                        ['key' => 'stock_position', 'label' => 'Stock Position (for stocking)', 'required' => false],
                        ['key' => 'evaluation', 'label' => 'Evaluation (if not the lowest bidder / tie bids)', 'required' => false],
                        ['key' => 'technical_specs', 'label' => 'Technical Specifications (if applicable)', 'required' => false],
                        ['key' => 'warranty_cert', 'label' => 'Warranty Certificate (for equipment)', 'required' => false],
                        ['key' => 'calibration_cert', 'label' => 'Calibration Certificate (for equipment, if applicable)', 'required' => false],
                        ['key' => 'training_cert', 'label' => 'Certificate of Training (for equipment, if applicable)', 'required' => false],
                        ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter of Supplier (if applicable)', 'required' => false],
                        ['key' => 'par_receipt', 'label' => 'Property Acknowledgment Receipt (equipment of 50,000 php and above)', 'required' => false],
                        ['key' => 'vat_exempt_cert', 'label' => 'Updated certificate of VAT-exempt medicines / medical devices (Covid-19, until Dec. 31, 2023 only)', 'required' => false],
                        ['key' => 'extension_request', 'label' => 'Letter of request for extension of delivery term / waiver of liquidated damages (if applicable)', 'required' => false],
                        ['key' => 'extension_approved', 'label' => 'Approved letter for extension (if applicable)', 'required' => false],
                        ['key' => 'participants_list', 'label' => 'List of participants for seminars / trainings (if applicable)', 'required' => false],
                        ['key' => 'recipients_list', 'label' => 'List of recipients for tokens / giveaways / souvenirs (if applicable)', 'required' => false],
                        ['key' => 'cancellation_letter', 'label' => 'Letter of cancellation for undelivered items (if applicable)', 'required' => false],
                        ['key' => 'cancellation_reply', 'label' => 'Reply letter to the cancellation (ZCMC, if applicable)', 'required' => false],
                        ['key' => 'ld_certification', 'label' => 'Certification on the date for computation of liquidating damages (if applicable)', 'required' => false],
                    ],
                ],
                'emergency' => [
                    'label' => 'Checklist for Alternative Procurement: Emergency',
                    'form_no' => 'ZCMC-F-ACCTG-06-D',
                    'revision' => '4',
                    'effectivity' => 'July 21, 2026',
                    'items' => [
                        ['key' => 'po_conformed', 'label' => 'Approved Purchase Order conformed by the supplier', 'required' => true],
                        ['key' => 'burs_obr', 'label' => "BUR's / OBR's", 'required' => true],
                        ['key' => 'ntp_signed', 'label' => 'Notice to Proceed (signed)', 'required' => true],
                        ['key' => 'noa_signed', 'label' => 'Notice of Award (signed)', 'required' => true],
                        ['key' => 'bac_resolution', 'label' => 'BAC Resolution', 'required' => true],
                        ['key' => 'purchase_request', 'label' => 'Purchase Request (PR)', 'required' => true],
                        ['key' => 'caf', 'label' => 'Certification as to Availability of Funds (CAF)', 'required' => true],
                        ['key' => 'mayors_permit', 'label' => "Mayor's / Business Permit (old permit and receipt for renewal if expired)", 'required' => true],
                        ['key' => 'website_award_posting', 'label' => 'Website posting of Award, PO (NTP if necessary)', 'required' => true],
                        ['key' => 'price_quotations', 'label' => 'Price Quotations with validation', 'required' => true],
                        ['key' => 'itr', 'label' => 'Annual Income Tax Return (ITR, above 500,000 php)', 'required' => true],
                        ['key' => 'oss', 'label' => 'Omnibus Sworn Statement (OSS, above 50,000 php)', 'required' => true],
                        ['key' => 'certificate_of_emergency', 'label' => 'Certificate of Emergency', 'required' => true],
                        ['key' => 'invitation_to_bid', 'label' => 'Invitation to bid', 'required' => true],
                        ['key' => 'fda_cpr', 'label' => 'FDA Certificate of Product Registration / Certificate of Medical Devices Registration (if applicable)', 'required' => false],
                        ['key' => 'fda_lto', 'label' => 'FDA License to Operate (if applicable)', 'required' => false],
                        ['key' => 'stock_position', 'label' => 'Stock Position (for stocking)', 'required' => false],
                        ['key' => 'stocking_justification', 'label' => 'Justification for stocking items for more than one month (if applicable)', 'required' => false],
                        ['key' => 'warranty_cert', 'label' => 'Warranty Certificate (for equipment)', 'required' => false],
                        ['key' => 'calibration_cert', 'label' => 'Calibration Certificate (for equipment, if applicable)', 'required' => false],
                        ['key' => 'training_cert', 'label' => 'Certificate of Training (for equipment, if applicable)', 'required' => false],
                        ['key' => 'guarantee_letter', 'label' => 'Guarantee Letter of Supplier (if applicable)', 'required' => false],
                        ['key' => 'par_receipt', 'label' => 'Property Acknowledgment Receipt (equipment of 50,000 php and above)', 'required' => false],
                        ['key' => 'vat_exempt_cert', 'label' => 'Updated certificate of VAT-exempt medicines / medical devices (Covid-19, until Dec. 31, 2023 only)', 'required' => false],
                        ['key' => 'extension_request', 'label' => 'Letter of request for extension of delivery term / waiver of liquidated damages (if applicable)', 'required' => false],
                        ['key' => 'extension_approved', 'label' => 'Approved letter for extension (if applicable)', 'required' => false],
                        ['key' => 'participants_list', 'label' => 'List of participants for seminars / trainings (if applicable)', 'required' => false],
                        ['key' => 'recipients_list', 'label' => 'List of recipients for tokens / giveaways / souvenirs (if applicable)', 'required' => false],
                        ['key' => 'cancellation_letter', 'label' => 'Letter of cancellation for undelivered items (if applicable)', 'required' => false],
                        ['key' => 'cancellation_reply', 'label' => 'Reply letter to the cancellation (ZCMC, if applicable)', 'required' => false],
                        ['key' => 'ld_certification', 'label' => 'Certification on the date for computation of liquidating damages (if applicable)', 'required' => false],
                    ],
                ],
            ],
        ],
    ],

    /*
    | Flow A, termination requests (step 8.1a). PROVISIONAL (PHASE-8-PLAN T1 to T5, decision 68): MMS types in the end-user's
    | request (cancel.initiate), verifies it, sends it for approval, and records the approving authority's decision
    | (cancel.finalize; the authority does not log in). Approved = PO "For termination"; disapproved or withdrawn = back to
    | Verified. kinds = the proposed outcome; the person who finalizes chooses in step 8.1b (T5).
    */
    'termination' => [
        'provisional' => (bool) env('MMS_TERMINATION_PROVISIONAL', true),
        'authorities' => [
            'hope' => 'HOPE (Head of the Procuring Entity)',
            'mms_head' => 'Head of MMS',
            'mcc' => 'Medical Center Chief (MCC)',
            'other' => 'Other',
        ],
        'kinds' => [
            'cancelled' => 'Cancel (withdrawn by ZCMC)',
            'terminated' => 'Terminate (supplier default)',
        ],
        // Step 8.3c (PROVISIONAL, C6 / M5): a request that starts from a delay.
        'delay_needs_approval' => filter_var(env('MMS_TERMINATION_DELAY_NEEDS_APPROVAL', true), FILTER_VALIDATE_BOOLEAN),
        'request_after_grace' => filter_var(env('MMS_TERMINATION_REQUEST_AFTER_GRACE', true), FILTER_VALIDATE_BOOLEAN),
        'reason_min' => 5,
        'reason_max' => 1000,
        // Step 8.1b (PROVISIONAL, T2/T7): a request may be finalized (Cancelled or Terminated) only when an active
        // Notice of Termination is on the request. Set false only if MMS says the Notice may come later.
        'require_notice' => (bool) env('MMS_TERMINATION_REQUIRE_NOTICE', true),
    ],

    /*
    | Flow B, Replacement (step 8.2a). ALL of this is PROVISIONAL until MMS answers M10 to M12 of PHASE-8-PLAN.md.
    |   allow_after_closed      false = a closed PO (fully delivered and paid) cannot get a replacement request (R4, M11).
    |   reinspection_required   false = re-inspection is NOT part of the flow (R5). Only a marked placeholder: the nullable columns
    |                           inspected_on / inspection_remarks exist and nothing reads them yet.
    |   reason_min / reason_max length of the written reason.
    | A replacement request never changes delivered quantities or payment (R3).
    */
    'replacement' => [
        'provisional' => (bool) env('MMS_REPLACEMENT_PROVISIONAL', true),
        'allow_after_closed' => filter_var(env('MMS_REPLACEMENT_ALLOW_AFTER_CLOSED', false), FILTER_VALIDATE_BOOLEAN),
        'reinspection_required' => false,
        'reason_min' => 5,
        'reason_max' => 1000,

        // Step 8.2b. false = the Pull-Out Form step is skipped: "Supplier retrieved" can be recorded right after the advance
        // notice. MMS has no such form today (M12), so the system prints a PROVISIONAL one; switch it off here if MMS does not want it.
        'pull_out_required' => filter_var(env('MMS_REPLACEMENT_PULL_OUT_REQUIRED', true), FILTER_VALIDATE_BOOLEAN),

        // The printed Pull-Out Form. Only what the system holds is printed; anything not listed here stays EMPTY (nothing is invented).
        // form_number is empty until MMS gives the form a number. provisional_mark prints a small "provisional format" line under the
        // title and in the footer: set it to false once MMS approves the layout.
        'print' => [
            'paper' => env('MMS_REPLACEMENT_PRINT_PAPER', 'a4'),
            'entity_name' => 'ZAMBOANGA CITY MEDICAL CENTER',
            'title' => 'PULL-OUT FORM',
            'form_number' => '',
            'provisional_mark' => filter_var(env('MMS_REPLACEMENT_PRINT_PROVISIONAL', true), FILTER_VALIDATE_BOOLEAN),
            'provisional_text' => 'Provisional format, to be confirmed by MMS',
            'statement' => 'The items listed above were released to the supplier\'s representative to be replaced.',
            'released_by' => ['name' => '', 'title' => 'Materials Management Section'],
            'noted_by' => ['name' => '', 'title' => ''],
            'max_rows' => 14,
        ],
    ],

    // Step 4.8a, "Send back to Procurement". PROVISIONAL until the MMS Head answers.
    'review' => [
        'return_reason_min' => 5,                                  // shortest reason the Reviewer may give
        'resubmit_default_note' => 'Corrected and resubmitted',    // used when Procurement leaves the note empty
        'checklist_reason_min' => 5,                               // step 4.8b: reason for a checklist change after Verified
        // Step 4.8e part 5: true = a PO cannot be submitted (or submitted again) while a required paper is not
        // identified. OFF until the MMS Head confirms the required papers. Turn on in .env.
        'require_papers_to_submit' => (bool) env('MMS_REQUIRE_PAPERS_TO_SUBMIT', false),
    ],

    'audit' => [
        'subject_types' => [
            \App\Models\User::class => 'User',
            \App\Models\Supplier::class => 'Supplier',
            \App\Models\ItemCategory::class => 'Item category',
            \App\Models\Unit::class => 'Unit',
            \App\Models\Item::class => 'Item',
            \App\Models\PurchaseOrder::class => 'Purchase order',
            \App\Models\IarSeries::class => 'IAR series',
            \App\Models\IarNumber::class => 'IAR number',
            \App\Models\Delivery::class => 'Delivery',
            \App\Models\DeliveryItem::class => 'Delivered item',
            \App\Models\PropertySeries::class => 'Property series',
            \App\Models\PropertyDecision::class => 'Property decision',
            \App\Models\PropertyDocument::class => 'Property document',
            \App\Models\PaymentReview::class => 'Payment review',
            \App\Models\DisbursementVoucher::class => 'Disbursement voucher',
            \App\Models\DvSeries::class => 'DV series',
            \App\Models\DvNumber::class => 'DV number',
            \App\Models\TerminationRequest::class => 'Termination request',
            \App\Models\ReplacementRequest::class => 'Replacement request',
            \App\Models\ReplacementItem::class => 'Replacement item',
        ],

        'fields' => [
            'employee_no' => 'Employee no.',
            'name' => 'Name',
            'position' => 'Position',
            'email' => 'Email',
            'contact_person' => 'Contact person',
            'address' => 'Address',
            'tin' => 'TIN',
            'contact_no' => 'Contact no.',
            'supply_chain_role' => 'Supply chain role',
            'role' => 'Role',
            'permissions' => 'Direct permissions',
            'category' => 'Category',
            'unit' => 'Unit',
            'code' => 'Short code',
            'stock_no' => 'Stock/Property no.',
            'is_equipment' => 'Equipment category',
            'status' => 'Status',
            'po_number' => 'PO number',
            'supplier' => 'Supplier',
            'po_date' => 'PO date',
            'emailed_date' => 'Emailed date',
            'delivery_term_days' => 'Delivery term (days)',
            'due_date' => 'Due date',
            'pr_no' => 'P.R. no.',
            'caf_no' => 'CAF no.',
            'mode_of_procurement' => 'Mode of procurement',
            'remarks' => 'Free-text line',
            'items' => 'Items',
            'schedule' => 'Schedule dates',
            'quantities' => 'Delivery quantities',
            'extension' => 'Extension',
            'termination' => 'Termination request',
            'replacement' => 'Replacement request',
            'documents' => 'Documents',
            'placed_after' => 'Placed after',
            'next_number' => 'Next IAR number',
            'iar_number' => 'IAR number',
            'series' => 'Series',
            'purchase_order' => 'PO',
            'invoice_no' => 'Invoice no.',
            'iar_series' => 'IAR series',
            'fund_cluster' => 'Fund cluster',
            'amount' => 'Amount',
            'date_received' => 'Date received',
            'inspectors' => 'Inspectors',
            'end_user' => 'End-user',
            'delivered_items' => 'Delivered items',
            'amount_remark' => 'Amount remark',
            'over_delivery' => 'Over-delivery',
            'item' => 'Item',
            'quantity' => 'Quantity',
            'delivered_total_after' => 'Total delivered after',
            'equipment' => 'Equipment',
            'category_default' => 'Category says equipment',
            'rule_band' => 'Rule result',
            'unit_price' => 'Unit price',
            'document' => 'Document',
            'document_number' => 'Number',
            'sub_par_user' => 'Sub-PAR user',
            'deliveries' => 'Deliveries',
            'checklist' => 'Supplier checklist',
            'paper' => 'Paper',
            'pages' => 'Pages',
            'override_failures' => 'Waived checks',
            'checklist_form' => 'Checklist form',
            'dv_number' => 'DV number',
            'dv_date' => 'DV date',
            'mode_of_payment' => 'Mode of payment',
            'mode_other' => 'Mode of payment (other)',
            'payee_name' => 'Payee',
            'payee_address' => 'Payee address',
            'payee_tin' => 'Payee TIN',
            'ors_burs_no' => 'ORS/BURS no.',
            'responsibility_center' => 'Responsibility center',
            'mfo_pap' => 'MFO/PAP',
            'particulars' => 'Particulars',
            'tax_type' => 'Tax type',
            'supply_type' => 'Supply type',
            'gross' => 'Gross amount',
            'deductions' => 'Deductions',
            'amount_due' => 'Amount due',
            'accountant' => 'Accountant (C. Certified)',
        ],

        'events' => [
            'created' => 'Created',
            'updated' => 'Edited',
            'activated' => 'Activated',
            'deactivated' => 'Deactivated',
            'password_reset' => 'Password reset',
            'access_changed' => 'Access changed',
            'status_changed' => 'Status changed',
            'po_printed' => 'PO printed',
            'extension_recorded' => 'Extension recorded',
            'iar_window_exceeded' => 'IAR window exceeded',
            'delivery_items_recorded' => 'Delivered items recorded',
            'delivery_items_voided' => 'Delivered items voided with the delivery',
            'document_uploaded' => 'Document uploaded',
            'late_paper_added' => 'Paper added after verification',
            'document_removed' => 'Document removed',
            'documents_reordered' => 'Documents reordered',
            'document_voided' => 'Document voided',
            'document_replaced' => 'Document replaced',
            'iar_number_reserved' => 'IAR number reserved',
            'iar_number_voided' => 'IAR number voided',
            'iar_counter_set' => 'IAR counter set',
            'property_decided' => 'Equipment decision recorded',
            'property_document_issued' => 'Property document issued',
            'property_printed' => 'Property document printed',
            'property_counter_set' => 'Property counter set',
            'dv_review_created' => 'Payment review started',
            'dv_review_saved' => 'Supplier checklist saved',
            'po_checklist_saved' => 'PO checklist saved',
            'po_checklist_form_changed' => 'PO checklist form changed',
            'po_checklist_remarks_saved' => 'PO checklist remarks saved',
            'dv_override_recorded' => 'Override recorded',
            'dv_generated' => 'DV generated',
            'dv_updated' => 'DV edited',
            'dv_voided' => 'DV voided',
            'dv_handover_recorded' => 'DV handover recorded',
            'dv_received_by_finance' => 'DV received by Finance',
            'dv_payment_disbursed' => 'DV payment disbursed',
            'dv_returned' => 'DV returned by Finance',
            'dv_reopened' => 'DV reopened as draft',
            'po_closed' => 'PO closed',
            'termination_requested' => 'Termination requested',
            'termination_verified' => 'Termination request verified',
            'termination_withdrawn' => 'Termination request withdrawn',
            'termination_sent_to_legal' => 'Termination request sent to Legal',
            'po_reopened' => 'PO open again',
            'po_access_reopened' => 'PO access reopened',
            'dv_printed' => 'DV printed',
            'transmittal_printed' => 'IAR transmittal printed',
            'evaluation_finalized' => 'Supplier evaluation finalized',
            'transmittal_signed_uploaded' => 'Signed IAR transmittal uploaded',
            'dv_sent_to_finance' => 'DV sent to Finance processing',
            'dv_number_reserved' => 'DV number reserved',
            'dv_number_voided' => 'DV number voided',
            'dv_counter_set' => 'DV counter set',
            'login' => 'Login',
            'login_failed' => 'Failed login',
            'login_blocked' => 'Login blocked',
            'logout' => 'Logout',
            'session_ended' => 'Session ended',
        ],
    ],

];