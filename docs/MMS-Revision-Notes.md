# MMS Revision Notes (combined)

As of **2027-01-02**. Sources: the revision notes of Nov 20, Dec 4, Dec 7, Dec 16 and Dec 22.

Status comes from CONTEXT.md, PROGRESS.md and a reading of the code, not from the labels in the old notes. Nothing was re-tested for this list. Duplicate requests are merged. The date in brackets is the note each item came from.

## At a glance

| Status | Count |
|---|---|
| Done | 19 |
| Ongoing or partly done | 6 |
| To do: can start now | 1 |
| To do: waiting for information | 6 |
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
- [x] **Upload the signed IAR Transmittal** and attach it to its record. (Dec 7)
- [x] **60-calendar-day payment monitoring**, from delivery date to payment, on the Dashboard. (Dec 7)
  - To confirm with the MMS: the warning starts at day 45.

### Screens and forms
- [x] **"Choose file" button on the left** of upload forms. (Dec 16)
- [x] **"Equipment / Semi-Expandable Property"** option. (Dec 7, Dec 16)
- [x] **No future PO Date or Emailed Date.** (Dec 16)
- [x] **No future date on the delivery "Date received" and the DV handover time.** (Dec 16)
- [x] **No future DV date, payment date or OR date.** (Dec 16)
- [x] **Inspector dropdown** on deliveries, from the inspector list. (Dec 22)
- [x] **Official suppliers** in the supplier dropdown. (Dec 22)

---

## Ongoing or partly done

- [ ] **Supplier performance evaluation.** (Dec 22) Built and working (decision 92), with provisional scoring. To confirm with Ma'am Yara: per period or per PO, who evaluates, and the unclear rating lines.
- [ ] **Submit blocked while required papers are missing** (N/A is exempt). (Dec 22)
  - Built, but **switched off** (`MMS_REQUIRE_PAPERS_TO_SUBMIT=false`) until the MMS Head confirms the required list.
  - The button still reads "Submit to Reviewer", not "Submit to MMS". Confirm the wording before changing it.
- [ ] **Recognize the documents inside an uploaded file.** (Dec 7)
  - Marking them by hand is done. Automatic detection is parked (step 4.8h).
- [ ] **Combine Record Delivery and Update Delivery Items.** (Dec 4)
  - One person can now hold both jobs, but they are still two screens. Built 2027-01-02 (decision 93) behind a switch, off until the MMS agrees that quantities may count before the documents are complete.
- [ ] **Live "exceeds / matches / still short" indicator while entering quantities.** (Dec 4)
  - Works on "Update delivered items". The Record Delivery form has no quantity fields, so this goes with combining the two screens.
- [ ] **DV handover: receiver's name and photo proof.** (Dec 16)
  - The form is there for the Messenger after the DV is sent to Finance processing. It records the name and a signed copy.
  - The **photo option is switched off** (`MMS_DV_HANDOVER_PHOTO=false`), pending data privacy clearance.

---

## To do

### Can start now
- [ ] **Checklists must follow the latest Rev. 3 forms** (supervisor, 2027-01-02), in Procurement and in DV and Finance. The "25" in the Dec 22 note may mean the 25 lines of Small Value Rev. 3, not procurement modes: to verify.

### Waiting for information
| Item | Needed | Ask |
|---|---|---|
| [ ] Separate payment voucher and retention voucher (Dec 7) | Which pages are printed at payment and which at release. The office workbook has two retention pages (to the supplier, and a transfer to trust under payee ZCMC) and a Certification for Retention Fee | Accounting |
| [ ] Procurement modes (Dec 22, listed as "25 checklist modes"; the office sheet has 21, the system 3) | Whether the RA 9184 section names are still used, and which checklist each mode takes | Procurement |
| [ ] Performance per office on Reports and Dashboard (Dec 7) | Which "office" a transaction belongs to | MMS |
| [ ] OSS required by threshold (Dec 22) | Confirm the threshold: the Small Value and Emergency forms say "above 50,000", yet the system requires OSS at any amount. Also which amount it is measured on | Ma'am Ciara |
| [ ] DV dropdown for Responsibility Center (Dec 7) | The list of values | Accounting or MMS |
| [ ] DV dropdown for MFO/PAP (Dec 7) | The list of values | Accounting or MMS |

### Later
- [ ] **Finance lists its findings per voucher** before returning it. (Nov 20) Today a return has one remarks box.

---

## Other work in progress (from PROGRESS.md, not in the notes)

- [ ] Reports page (still a placeholder): proposed first reports are payment timeliness and a PO register.
- [ ] The inspector pool's two-year term ends about January 7, 2027: update the list when the new order comes.
- [ ] Ask the MMS Head about the page order of the combined file (decision 88).
- [ ] 4.8g: rotate a wrongly scanned file (optional).
- [ ] 8.4 Join-up and clean-up.
- [ ] 9.2 Archive, search and export; 9.3 legacy import.
- [ ] Phases 10 to 13: testing, email, deployment, integrations.
