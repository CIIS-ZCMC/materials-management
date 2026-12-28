# MMS Revision Notes (combined)

As of **2026-12-26**. Sources: the revision notes of Nov 20, Dec 4, Dec 7, Dec 16 and Dec 22.

Status comes from CONTEXT.md, PROGRESS.md and a reading of the code, not from the labels in the old notes. Nothing was re-tested for this list. Duplicate requests are merged. The date in brackets is the note each item came from.

## At a glance

| Status | Count |
|---|---|
| Done | 14 |
| Ongoing or partly done | 6 |
| To do: can start now | 4 |
| To do: waiting for information | 7 |
| Later | 1 |

---

## Done

### Procurement, documents and checklist
- [x] **Send back to Procurement** replaces "Escalate to Admin". (Dec 7)
- [x] **Pick the papers with problems** in the Send Back window, and show **"With Comments"** instead of "Missing". (Dec 22)
- [x] **"Mark what is inside"** a bundle: entering a paper's pages marks its checklist line OK. (Dec 22)
- [x] **Red warning** for required papers not yet identified. (Dec 22)
- [x] **Guarantee Letter** is a checklist line and required on every list. It is no longer a separate upload type. (Dec 22)
- [x] **Two ways to upload**, a bundle or one paper per file. Both update the same checklist. (Dec 22)
- [x] **Rev. 3 checklist instead of Rev. 2.** (Dec 22)
  - To confirm with the MMS Head: the Emergency list in use is Rev 4.

### Delivery
- [x] **One IAR per delivery**, each with its own quantities and documents. (Nov 20)

### DV and Finance
- [x] **Accountant chosen by amount**: PHP 500,000 and below is Hazel T. Mananquil, above it is Fritzie Lynn T. Cabilin-Ramos. (Dec 7)
- [x] **"With retention" checkbox** adds or removes the retention row and updates the totals. (Dec 16)

### Screens and forms
- [x] **"Choose file" button on the left** of upload forms. (Dec 16)
- [x] **"Equipment / Semi-Expandable Property"** option. (Dec 7, Dec 16)
- [x] **No future PO Date or Emailed Date.** (Dec 16)
- [x] **No future date on the delivery "Date received" and the DV handover time.** (Dec 16)

---

## Ongoing or partly done

- [ ] **Submit blocked while required papers are missing** (N/A is exempt). (Dec 22)
  - Built, but **switched off** (`MMS_REQUIRE_PAPERS_TO_SUBMIT=false`) until the MMS Head confirms the required list.
  - The button still reads "Submit to Reviewer", not "Submit to MMS".
- [ ] **Recognize the documents inside an uploaded file.** (Dec 7)
  - Marking them by hand is done. Automatic detection is parked (step 4.8h).
- [ ] **Combine Record Delivery and Update Delivery Items.** (Dec 4)
  - One person can now hold both jobs, but they are still two screens.
- [ ] **Live "exceeds / matches / still short" indicator while entering quantities.** (Dec 4)
  - Works on "Update delivered items". The Record Delivery form has no quantity fields.
- [ ] **DV handover: receiver's name and photo proof.** (Dec 16)
  - The form is there for the Messenger after the DV is sent to Finance processing. It records the name and a signed copy.
  - The **photo option is switched off** (`MMS_DV_HANDOVER_PHOTO=false`), pending data privacy clearance.
- [ ] **No future dates on all other forms.** (Dec 16)
  - Gap found: the server still accepts a future **DV date**, **payment date** and **OR date**. The DV date field blocks it on screen; the two Finance date fields do not.

---

## To do

### Can start now
- [ ] **Separate payment voucher and retention voucher.** (Dec 7) Ask Accounting what the retention voucher should look like before building. The office voucher workbook has two retention pages (to the supplier, and a transfer to trust under payee ZCMC) and a Certification for Retention Fee; confirm which is printed when.
- [x] **Upload the signed IAR Transmittal** and attach it to its record. (Dec 7) The signed copy in the handover is per DV, not the Transmittal. Built 2026-12-28 (decision 90), upload checked in the browser.
- [ ] **60-calendar-day payment monitoring**, from delivery date to payment. (Dec 7)
- [ ] **Performance per office** on Reports and Dashboard. (Dec 7) First decide which "office" a transaction belongs to. The Reports page is still a placeholder.

### Waiting for information
| Item | Needed | Ask |
|---|---|---|
| [ ] Supplier performance evaluation (Dec 22) | The evaluation criteria | Ma'am Yara |
| [ ] Inspector dropdown instead of typing (Dec 22) | Official list of inspectors | Ma'am Yara |
| [ ] Official suppliers in the supplier dropdown (Dec 22) | Official supplier list | Ma'am Yara |
| [ ] The 25 checklist modes (Dec 22) | The list of modes | Procurement |
| [ ] OSS required by threshold (Dec 22) | The threshold; link requested | Ma'am Ciara |
| [ ] DV dropdown for Responsibility Center (Dec 7) | The list of values | Accounting or MMS |
| [ ] DV dropdown for MFO/PAP (Dec 7) | The list of values | Accounting or MMS |

### Later
- [ ] **Finance lists its findings per voucher** before returning it. (Nov 20) Today a return has one remarks box.

---

## Other work in progress (from PROGRESS.md, not in the notes)

- [ ] 4.8j Part 1: late papers after Verified. Built today, **tests and browser check pending**.
- [ ] 4.8j Part 2: order of pages. Evaluated, not built.
- [ ] 4.8g: rotate a wrongly scanned file (optional).
- [ ] 8.4 Join-up and clean-up.
- [ ] 9.2 Archive, search and export; 9.3 legacy import.
- [ ] Phases 10 to 13: testing, email, deployment, integrations.
