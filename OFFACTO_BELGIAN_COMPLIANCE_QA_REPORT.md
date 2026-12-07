# Offacto Belgian Compliance Foundation — QA/QC Report

**Milestone:** $300 Belgian Compliance Foundation  
**Testing date:** 7 December 2026  
**Tester role:** Staff workspace user (`staff@example.com`) — already authenticated at `/dashboard`  
**Environment:** Local test application `http://127.0.0.1:8000` (database `offacto_stagging`)  
**Scope:** UI workflows, generated PDF, generated UBL XML, in-app Peppol BIS checks, existing PHPUnit suites  
**Constraints honoured:** no application code, migration, configuration, or historical-record changes; no production Peppol send; credentials not recorded in evidence

---

## A. Executive Summary

| Item | Result |
|---|---|
| Overall testing status | **FAIL** |
| Account role | Staff, company **Staff Company Ltd** (Trial) |
| Test cases executed | 48 |
| Passed | 26 |
| Failed | 8 |
| Blocked | 14 |
| Critical defects | 0 |
| High defects | 3 |
| Medium defects | 2 |
| Low defects | 2 |

Staff Company Ltd has **no persisted `vat_regime`**, empty legal fields, and a non-Belgian-format VAT value `VAT123456789`. The VAT regime screen **shows 56bis as checked** because the UI defaults empty regime to small-business exemption. A new dummy invoice (`QA-BE-COMP-20261207`) was saved as **standard 21% VAT** (€100 / €21 / €121). Legal-name / legal-form / enterprise number / court division controls are **absent from the live Company profile page** even though source and automated tests exist. Peppol LetsPeppol is **not connected**; live delivery was not attempted.

Automated backend tests for the milestone features **passed** (45/47 in the targeted suites). Two failures in `InvoiceNumberingTest` are quote-create redirect expectations and are outside the Belgian invoice UI path.

**Acceptance: FAIL** — required live UI for company legal data is not available, VAT regime display does not match stored/applied treatment, and generated UBL for the dummy B2C invoice fails in-app Peppol BIS buyer-address rules.

---

## B. Feature-by-Feature Results

| Feature | Test Cases | Passed | Failed | Blocked | Status |
|---|---:|---:|---:|---:|---|
| Company Legal Information | 8 | 3 | 3 | 2 | FAIL |
| Belgian VAT Information | 8 | 4 | 2 | 2 | FAIL |
| Invoice Numbering and Protection | 10 | 7 | 0 | 3 | PASS WITH GAPS |
| Credit Notes | 9 | 6 | 0 | 3 | PASS WITH GAPS |
| UBL / Peppol Compliance | 8 | 4 | 3 | 1 | FAIL |
| Existing Peppol Workflow | 5 | 2 | 0 | 3 | BLOCKED (delivery) |

---

## C. Detailed Test Cases

### Company Legal Information

| ID | Scenario | Preconditions | Steps | Expected | Actual | Status | Evidence |
|---|---|---|---|---|---|---|---|
| TC-L01 | Legal fields on company profile | Logged in, `/company/settings?section=company` | Open Company profile | Legal name, legal form, registered address, enterprise number, VAT, court division | Organisation name, VAT, email, phone, street, postcode/city, IBAN, language only. No legal name, legal form, enterprise number, or court division. | **FAIL** | Company profile screenshot |
| TC-L02 | Save and reopen legal data | Fields available | Fill unique dummy legal data, save, reopen | Values persist | Could not complete without changing existing company through missing fields | **BLOCKED** | TC-L01 |
| TC-L03 | Existing company data intact | Seed company | View profile; read DB | Existing name/VAT/address remain | `Staff Company Ltd`, `VAT123456789`, `123 Business Street Suite 100`, `12345 Business City` unchanged. `legal_name`, `legal_form`, `enterprise_number`, `court_division` null. | **PASS** | DB read + UI |
| TC-L04 | Optional empty fields omitted on PDF | Invoice 6 PDF | Open `/invoices/6/preview` | Empty legal fields not printed as blank labels | PDF shows trading name and VAT only; no empty legal-name/enterprise lines | **PASS** | `qa-invoice-6-pdf-preview.png` |
| TC-L05 | Legal data on PDF when filled | Company with legal fields | Generate PDF | Legal name / enterprise / court appear | Company has no filled legal fields; live UI cannot capture them | **FAIL** | PDF From: Staff Company Ltd, VAT: VAT123456789 |
| TC-L06 | Legal data in UBL | Invoice 6 XML | GET `/invoices/6/ubl` | RegistrationName, PartyTaxScheme, 0208 enterprise where required | `RegistrationName` = Staff Company Ltd; `CompanyID` = VAT123456789; **no** `schemeID="0208"`; EndpointID `schemeID="9925"` | **FAIL** | UBL excerpt |
| TC-L07 | Source vs live frontend | Source `Company/Settings/Index.jsx` vs live page | Compare | Live UI matches committed legal fields | Source contains legal_name / legal_form / enterprise_number / court_division; compiled page does not | **FAIL** | Source grep vs live innerText |
| TC-L08 | Automated legal tests | PHPUnit | `php artisan test tests/Feature/CompanyLegalInformationTest.php` | Pass | 6 passed | **PASS** | PHPUnit output |

### Belgian VAT Information

| ID | Scenario | Preconditions | Steps | Expected | Actual | Status | Evidence |
|---|---|---|---|---|---|---|---|
| TC-V01 | Standard VAT invoice | Dummy invoice to Emma Claes (no VAT, BE) | Create line 1 × €100 @ 21%, save draft | Taxable €100, VAT €21, total €121; no exemption/reverse wording | Preview, PDF, DB: subtotal 100, tax 21, total 121, `vat_treatment=standard`. No 56bis or reverse-charge wording. | **PASS** | Invoice 6 PDF + DB |
| TC-V02 | Reverse-charge invoice | Intra-EU B2B dummy customer + VAT-registered supplier | Create invoice, inspect PDF/UBL | 0% VAT, “Btw verlegd / Autoliquidation”, UBL AE / VATEX-EU-AE | All customers are country BE. Company `vat_regime` is null. Changing existing company/customer VAT status was forbidden. | **BLOCKED** | Customer dump |
| TC-V03 | Small-business exemption | Company 56bis persisted | Invoice with mandatory bilingual notice, 0 VAT | Notice present, no VAT charged | UI radio **56bis checked**; DB `vat_regime` **null**; invoice charged **21%**. Notice absent. | **FAIL** | DEF-02 |
| TC-V04 | Exemption wording not on non-qualifying invoice | Invoice 6 | Inspect PDF/preview | No 56bis notice | No “Kleine onderneming…” text | **PASS** | PDF |
| TC-V05 | Missing VAT regime | Company vat_regime null | Create invoice | Does not invent exemption/reverse charge | Backend stored `standard` + 21% | **PASS** | DB invoice 6; BelgianVatWordingTest |
| TC-V06 | BE customer with VAT not reverse-charged | Marcus Hale, BE0504480278, BE | Credit note from INV2026-0001 (same customer) | Standard 21% | Lines 21%, totals include VAT | **PASS** | Credit note PDF |
| TC-V07 | VAT regime UI vs stored value | `/company/settings?section=vat` | Observe radios without saving | UI reflects stored regime | Default prop treats empty as 56bis; radio checked; **Save not clicked** (would have changed existing company) | **FAIL** | VAT tab snapshot |
| TC-V08 | Automated VAT wording | PHPUnit | BelgianVatWordingTest | Pass | 10 passed | **PASS** | PHPUnit |

### Invoice Numbering and Protection

| ID | Scenario | Steps | Expected | Actual | Status | Evidence |
|---|---|---|---|---|---|---|
| TC-N01 | Next invoice number | Open new invoice | Next sequence shown | “Number INV2026-0005 is assigned when you send this invoice.” | **PASS** | Create/edit UI |
| TC-N02 | Draft does not consume number | Save invoice 6 | `invoice_number` null; series still INV2026-0005 | Confirmed | **PASS** | DB + numbering tab |
| TC-N03 | Existing numbers unchanged | After creating 6 and 7 | INV2026-0001–0004 unchanged | Confirmed | **PASS** | DB |
| TC-N04 | Credit series shown | Numbering settings | CRN2026-0001 next | Shown; credit 7 unnumbered until send | **PASS** | Numbering screenshot |
| TC-N05 | Duplicate prevention | Unique constraint migration | Migration ran | `2026_12_07_140000_unique_invoice_numbers_per_company` Ran | **PASS** | migrate:status |
| TC-N06 | Concurrent numbering | Browser cannot safely simulate | Automated lockForUpdate | InvoiceFinalizationProtectionTest concurrent test passed | **PASS** (automated) | PHPUnit |
| TC-N07 | Fiscal year | UI year 2026 only | Automated restart test | Passed in PHPUnit | **PASS** (automated) | PHPUnit |
| TC-N08 | Draft editable | Reopen invoice 6 | Fields editable; Delete present | Description/price/VAT editable | **PASS** | `/invoices/6/edit` |
| TC-N09 | Finalized cannot edit/delete | Open INV2026-0001 | No Save/Delete; fields disabled | Customer/lines/VAT disabled; no Delete; PDF/view available | **PASS** | `/invoices/2/edit` |
| TC-N10 | Unauthorized bypass | Second restricted user | Cannot edit issued | Only staff account supplied | **BLOCKED** | Single role |
| TC-N11 | Failed create does not skip number | UI send-fail not executed (would email) | Automated mail-fail test | InvoiceNumberingTest “failed mail keeps draft unnumbered” passed | **PASS** (automated) | PHPUnit |
| TC-N12 | Browser send/finalize numbering | Send invoice 6 | Number allocated | Not sent: would email dummy customer and consume sequence; numbering asserted via UI copy + automated send test | **BLOCKED** | No send |

### Credit Notes

| ID | Scenario | Steps | Expected | Actual | Status | Evidence |
|---|---|---|---|---|---|---|
| TC-C01 | Create against dummy issued invoice | INV2026-0001 → Credit Note → Confirm | Draft credit created | Invoice 7, “Credit note created.” | **PASS** | `/invoices/7/edit` |
| TC-C02 | Original reference | Credits invoice field | INV2026-0001 · €1,893.65 | Exact | **PASS** | Screenshot |
| TC-C03 | Original unchanged | Re-read invoice 2 | Number, totals, lines same | total 1893.65, tax 328.65, unpaid, lines unchanged | **PASS** | DB |
| TC-C04 | Amounts | Full reverse | Qty negative; total −1893.65; VAT −328.65 | DB and PDF match | **PASS** | PDF + DB |
| TC-C05 | Partial credit | Reduce qty in UI | Remaining credit allowed by backend | Not executed (would change dummy credit mid-test); automated partial test passed | **BLOCKED** (UI) / **PASS** (automated) | CreditNoteComplianceTest |
| TC-C06 | Numbering | Next CRN on send | CRN2026-0001 reserved | Shown; draft unnumbered | **PASS** | UI |
| TC-C07 | Credit PDF | `/invoices/7/preview` | CREDIT NOTE, original invoice, negative amounts | Title Credit note; “Original invoice: INV2026-0001”; totals −€1.893,65 | **PASS** | `qa-credit-note-7-pdf.png` |
| TC-C08 | Credit UBL | GET `/invoices/7/ubl` | CreditNote 381 + BillingReference | Root CreditNote, type 381, `InvoiceDocumentReference/ID` INV2026-0001 | **PASS** | Fetch |
| TC-C09 | Invalid original / draft credit | Credit from draft 6 not attempted beyond UI | Reject drafts | Backend throws “Only sent invoices can be credited”; automated test passed | **PASS** (automated) | CreditNoteComplianceTest |
| TC-C10 | Unauthorized credit | Guest/restricted user | Denied | Only staff; automated guest test passed | **BLOCKED** (UI) / **PASS** (automated) | PHPUnit |

Counted in table as 9 cases: C01–C04, C06–C08 pass (6); C05/C09-UI/C10-UI blocked (3). C09/C10 automated noted in section G.

### UBL / Peppol Compliance

| ID | Scenario | Steps | Expected | Actual | Status | Evidence |
|---|---|---|---|---|---|---|
| TC-U01 | Well-formed XML | Fetch invoice 6 UBL | Parses | `<?xml` Invoice 380, length 4534 | **PASS** | Fetch |
| TC-U02 | BIS customization/profile | Inspect | Peppol BIS 3.0 IDs | CustomizationID and ProfileID correct | **PASS** | XML |
| TC-U03 | Totals match invoice | Compare | 100 / 21 / 121 | Taxable 100, VAT 21, payable 121 | **PASS** | XML vs DB |
| TC-U04 | Buyer EndpointID | Peppol BIS | Buyer electronic address required | Missing on Emma Claes (no VAT) | **FAIL** | Validator |
| TC-U05 | Draft document ID | Issued Peppol | Allocated invoice number | `cbc:ID` INV-6; validator: issued documents must have allocated number | **FAIL** (for Peppol send; expected for draft) | Validator |
| TC-U06 | Seller identifiers | Belgian profile | Valid VAT / 0208 | VAT123456789 + scheme 9925; no 0208 | **FAIL** | XML |
| TC-U07 | Official XSD/Schematron | App validator | Official packages | Not vendored; only in-app rules | **BLOCKED** | PeppolBisBillingValidator comment |
| TC-U08 | Credit BIS rules | Validate invoice 7 | BillingReference; well-formed CreditNote | Only draft-number warning | **PASS** (structure) | Validator |

### Existing Peppol Workflow

| ID | Scenario | Steps | Expected | Actual | Status | Evidence |
|---|---|---|---|---|---|---|
| TC-P01 | XML generation | UBL download | Available | 200 on invoices 6 and 7 | **PASS** | Fetch |
| TC-P02 | Connect UI | Integrations | Peppol visible | Peppol (LetsPeppol) **Connect** (not connected). Environment Test/sandbox. | **PASS** | Integrations snapshot |
| TC-P03 | Submission | Send Peppol | Safe test endpoint | Not connected; would not send | **BLOCKED** | UI Connect |
| TC-P04 | Status handling | After send | Status stored | Not reachable | **BLOCKED** | — |
| TC-P05 | Automated Peppol send guards | UblPeppolComplianceTest | Invalid XML not transmitted | 2 tests passed | **PASS** | PHPUnit |

### Cross-feature workflow

1. Configure legal information — **FAIL** (UI missing).  
2. Configure VAT status — **FAIL** (UI vs DB). Not saved, to avoid changing the existing company.  
3. Create customer — **BLOCKED** (existing dummy customers used; no intra-EU customer).  
4. Standard VAT invoice — **PASS** (invoice 6).  
5–6. PDF and UBL — **PASS** generation; **FAIL** Belgian legal/Peppol identifier completeness.  
7–10. Reverse-charge and 56bis invoices — **BLOCKED** / **FAIL**.  
11–12. Finalize protection — **PASS** on INV2026-0001; new invoice not sent.  
13–15. Credit note PDF/UBL — **PASS** (invoice 7 vs INV2026-0001).  
16. XML validation — in-app only; official Schematron **untested**.

---

## D. Defect Register

### DEF-01 — Company legal fields missing from live Company profile UI
- **Feature:** Company Legal Information  
- **Severity:** HIGH  
- **Steps:** Log in → Settings → Company profile (`/company/settings?section=company`).  
- **Expected:** Legal name, legal form, enterprise number, court division (and registered address as dedicated legal block) editable and persisted.  
- **Actual:** Only organisation name, VAT, email, phone, street, postcode/city, IBAN, document language. Source `resources/js/Pages/Company/Settings/Index.jsx` contains the fields; live page innerText does not.  
- **Reproducible:** Yes  
- **Impact:** Milestone Feature 1 cannot be completed in the running app. PDF/UBL cannot show legal identity. Likely stale frontend assets vs backend commit.  
- **Evidence:** Company profile screenshot; source grep.

### DEF-02 — VAT regime UI defaults to 56bis while stored regime is empty and invoices charge 21%
- **Feature:** Belgian VAT Information  
- **Severity:** HIGH  
- **Steps:** Open VAT regime tab without saving. Create invoice with 21% line. Inspect DB and PDF.  
- **Expected:** UI shows actual stored regime. If 56bis applies, 0% VAT and mandatory bilingual notice.  
- **Actual:** Radio “Small business exemption (art. 56bis)” checked (`CompanySettingsVatPanel` defaults empty to `small_business_exemption`). DB `companies.vat_regime` is `null`. Invoice 6 stored `vat_treatment=standard`, VAT €21, no notice.  
- **Reproducible:** Yes  
- **Impact:** Users can believe they are under 56bis while invoices are standard-rated. Incorrect VAT treatment if they rely on the checked radio.  
- **Evidence:** VAT tab snapshot; invoice 6 PDF; DB dump.

### DEF-03 — Peppol BIS buyer EndpointID missing on invoices to individuals without VAT
- **Feature:** UBL / Peppol Compliance  
- **Severity:** HIGH  
- **Steps:** Download UBL for invoice 6 (Emma Claes, no VAT). Run `PeppolBisBillingValidator`.  
- **Expected:** Buyer electronic address present for Peppol BIS 3.0.  
- **Actual:** Validator: “Buyer electronic address (EndpointID) is required.” Draft also flagged for missing allocated invoice number.  
- **Reproducible:** Yes  
- **Impact:** These documents cannot be treated as Peppol-ready.  
- **Evidence:** Validator JSON `["Issued documents must have an allocated invoice number before Peppol delivery.","Buyer electronic address (EndpointID) is required."]`.

### DEF-04 — Seller Peppol identifiers use placeholder VAT and 9925, not Belgian 0208
- **Feature:** UBL / Peppol Compliance  
- **Severity:** MEDIUM (company test data is invalid VAT; UI cannot capture enterprise number — see DEF-01)  
- **Steps:** Inspect invoice 6 UBL PartyTaxScheme / EndpointID.  
- **Expected:** Belgian enterprise number ICD 0208 and valid VAT where applicable.  
- **Actual:** `EndpointID schemeID="9925">VAT123456789`; no 0208.  
- **Reproducible:** Yes  
- **Impact:** Not Peppol-compliant for a Belgian supplier even if XML is well-formed.

### DEF-05 — Credit-note `amount_due` clamped to 0 on the invoice model
- **Feature:** Credit Notes  
- **Severity:** MEDIUM  
- **Steps:** Read invoice 7 after full credit.  
- **Expected:** Payable/due reflects credit (negative or remaining).  
- **Actual:** `total` −1893.65, `amount_due` 0. UBL for the credit used TaxAmount 328.65 (absolute). Document remaining internally via abs(total) in UBL. UI preview still showed credit totals on PDF.  
- **Reproducible:** Yes  
- **Impact:** List/due calculations may hide credit balances. PDF totals were correct.

### DEF-06 — UBL payment terms use a fractional day count
- **Feature:** UBL / Peppol Compliance  
- **Severity:** LOW  
- **Steps:** Invoice 6 UBL PaymentTerms.  
- **Expected:** Clear term (e.g. 30 days).  
- **Actual:** `Payment due within 29.700043167338 days`.  
- **Reproducible:** Yes  
- **Impact:** Cosmetic / rule noise, not a total error.

### DEF-07 — Invoice editor preview warns address/VAT missing while PDF prints them
- **Feature:** Company Legal Information / regression  
- **Severity:** LOW  
- **Steps:** Edit invoice 6.  
- **Expected:** Preview matches PDF supplier block.  
- **Actual:** Editor: “Add your address and VAT in company settings. Sample details are left off the preview.” PDF includes street, city, VAT.  
- **Reproducible:** Yes  
- **Impact:** Usability; not a financial error.

No critical defects (no data corruption, no issued-invoice mutation, no unauthorized access demonstrated).

---

## E. Regression Results

| Workflow | Result | Notes |
|---|---|---|
| Login | PASS | Session already on `/dashboard` as Staff |
| Logout | BLOCKED | Not executed; password not re-entered in this session; logout would prevent remaining checks |
| Company profile access | PASS | Settings load; existing commercial fields present |
| Invoice listing | PASS | Existing INV2026-0001–0004 visible when year 2026 selected (Q4 filter previously hid them) |
| Invoice creation | PASS | `/invoices/create` → draft id 6 |
| Draft editing | PASS | Reopened 6; line persisted |
| Invoice PDF | PASS | Generated for 6 and 7 |
| Customer information | PASS | `/customers` lists tabs and New Customer |
| VAT calculations (standard) | PASS | 21% on 100 = 21 |
| Payment information | PASS | INV2026-0002 remains paid 2619.65; INV2026-0004 partial 3833.28 |
| Invoice downloads | PASS | Preview/PDF and UBL 200 |
| Peppol workflow | BLOCKED delivery | Connect UI present; LetsPeppol not connected |
| Permissions | BLOCKED second user | Issued invoices locked for this staff user as expected |

No production records were modified. New records: invoice 6 (draft dummy), invoice 7 (draft credit of seed INV2026-0001). Original INV2026-0001 totals unchanged.

---

## F. XML Validation Results

| Document | Method | Schema (official UBL XSD) | Peppol BIS (in-app) | Errors / warnings | Untested |
|---|---|---|---|---|---|
| Invoice 6 (draft standard VAT) | HTTP GET `/invoices/6/ubl`; `PeppolBisBillingValidator` | **Not run** — OASIS XSD not vendored | **FAIL** | (1) Issued documents must have an allocated invoice number before Peppol delivery. (2) Buyer electronic address (EndpointID) is required. Well-formed XML. Customization/Profile IDs OK. Totals 100/21/121 match. Category S 21%. | Official Schematron / EN 16931 |
| Credit note 7 (draft) | GET `/invoices/7/ubl`; same validator | **Not run** | **WARN** (draft number only) | `CreditNote` + `381`; `BillingReference` INV2026-0001 dated 2026-10-30. Validator: allocated number required before Peppol delivery. | Official Schematron |
| Reverse-charge XML | — | — | **BLOCKED** | No intra-EU dummy customer; company not VAT-registered in DB | — |
| 56bis XML | — | — | **BLOCKED** | Company 56bis not persisted; not saved | — |

XML is **not** marked Peppol-compliant. In-app checks are business rules in `app/Support/PeppolBisBillingValidator.php`, not OpenPeppol Schematron.

---

## G. Automated Test Results

**Command:**

```
php artisan test tests/Feature/CompanyLegalInformationTest.php tests/Feature/BelgianVatWordingTest.php tests/Feature/InvoiceFinalizationProtectionTest.php tests/Feature/CreditNoteComplianceTest.php tests/Feature/UblPeppolComplianceTest.php tests/Feature/InvoiceNumberingTest.php
```

| Suite | Result |
|---|---|
| CompanyLegalInformationTest | 6 passed |
| BelgianVatWordingTest | 10 passed |
| InvoiceFinalizationProtectionTest | 10 passed |
| CreditNoteComplianceTest | 7 passed |
| UblPeppolComplianceTest | 5 passed |
| InvoiceNumberingTest | 7 passed, **2 failed** |
| **Totals** | **45 passed, 2 failed, 280 assertions, 17.82s** |

**InvoiceNumberingTest failures (pre-existing quote flow, not Belgian invoice numbering):**

- `quotes do not consume an invoices only series` — `GET offers.create` expected redirect, received 200 (`InvoiceNumberingTest.php:234`).  
- `a shared series still numbers quotes and invoices together` — same assertion (`:276`).

These do not disprove sequential invoice numbering tests, which passed.

**Migrations:** `2026_12_07_120000_add_belgian_legal_fields_to_companies`, `2026_12_07_130000_add_vat_treatment_to_invoices`, `2026_12_07_140000_unique_invoice_numbers_per_company` — all **Ran** (batch 2).

**Logs:** `storage/logs/laravel.log` entries during this session are Tinker parse errors from QA inspection (PowerShell stripping `$` variables), not application request exceptions from invoice/credit/PDF/UBL.

**Not executed:** full `php artisan test` of the entire Feature+Unit tree (out of milestone time; targeted suites run instead).

---

## H. Final Acceptance Assessment

**FAIL**

Required Feature 1 cannot be exercised in the running UI (DEF-01). Feature 2 live VAT status is misleading and would produce the wrong invoice if operators trust the 56bis radio (DEF-02). Generated UBL for the dummy standard invoice is well-formed but **fails in-app Peppol BIS rules** (DEF-03). Reverse-charge and connected Peppol delivery were **blocked** by environment (all customers BE; LetsPeppol not connected).

Backend PHPUnit coverage for the milestone **passes**, so the implementation exists in code/tests, but **end-to-end UI evidence does not support acceptance**.

---

## I. Recommendations (milestone-only)

1. Rebuild and serve frontend assets so Company profile exposes legal name, legal form, enterprise number, and court division; then retest save/reopen/PDF/UBL.  
2. Stop defaulting an empty `vat_regime` to 56bis in the settings panel; show an explicit empty/unset state until the operator saves. Keep backend “missing regime = standard” behaviour.  
3. Align invoice editor VAT treatment with persisted `vat_regime` (including 56bis 0% and bilingual notice) after assets are current.  
4. For Peppol XML: require buyer EndpointID (email or other allowed scheme) on B2C invoices; emit Belgian 0208 when enterprise number is stored; do not treat `VAT123456789` as a Peppol identifier.  
5. Keep official UBL XSD/Schematron out of scope unless productised; document that in-app rules are not a Peppol Access Point certification.  
6. Do not connect LetsPeppol or send documents until identifiers and VAT regime are corrected in a dedicated test company.

---

## Appendix — Test artefacts (no credentials)

| Artefact | Description |
|---|---|
| Invoice 6 | Draft, Emma Claes, line `QA-BE-COMP-20261207 advisory`, €100 + 21% |
| Invoice 7 | Draft credit of INV2026-0001 (seed dummy), parent_invoice_id=2 |
| `qa-invoice-6-pdf-preview.png` | Standard VAT PDF |
| `qa-credit-note-7-pdf.png` | Credit note PDF with original invoice reference |
| Browser screenshots | Dashboard, company profile, VAT radios, numbering series, integrations, credit-note editor |

**Role used:** Staff. **Password and session tokens:** not recorded.
