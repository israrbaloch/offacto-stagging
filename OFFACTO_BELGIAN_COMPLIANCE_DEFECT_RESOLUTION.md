# Offacto Belgian Compliance — Defect Resolution

**Date:** 7 December 2026  
**Source:** QA report `OFFACTO_BELGIAN_COMPLIANCE_QA_REPORT.md`  
**Scope:** DEF-01 through DEF-07 only  
**Staff Company Ltd:** not modified (`vat_regime` remains null; legal fields remain empty)

**Milestone acceptance:** still **pending**. This document records implementation and verification. It does **not** mark the $300 milestone complete.

---

## DEF-01 — Company legal fields missing from live UI

**Root cause:** Source already rendered legal name, legal form, enterprise number, and court division. The running app served a stale Vite bundle (`public/build` missing / old hashed JS). Backend persistence was already wired.

**Changes:**
- Rebuilt frontend with `npm run build` (`public/build/manifest.json`, hashed CSS/JS).
- Test: Inertia `/company/settings?section=company` asserts legal field keys.

**Files:** `tests/Feature/CompanyLegalInformationTest.php` (plus `npm run build` output under `public/build/`). No duplicate address fields.

**Verification:**
- PHPUnit: `test_company_settings_page_exposes_legal_fields` passed.
- **Browser (required):** `/company/settings?section=company` as Staff shows Legal company name, Legal form, Enterprise number, Court of the enterprise, plus existing street / postcode-city. Fields were empty (company data unchanged). Save was **not** clicked.

**Limitation:** Persistence of new legal values on Staff Company Ltd was not exercised in the browser, to avoid changing existing company data. Create/update persistence remains covered by existing PHPUnit.

---

## DEF-02 — Empty VAT regime shown as 56bis

**Root cause:** `CompanySettingsVatPanel` defaulted `vatRegime` and `current` to `small_business_exemption` when the value was empty. Backend already treated null as standard VAT.

**Changes:**
- `current = vatRegime || ''` so no radio is selected when unset.
- No PATCH until the user chooses a regime.
- Staff Company Ltd `vat_regime` not updated.

**Files:** `resources/js/Components/CompanySettingsVatPanel.jsx`, `tests/Feature/BelgianVatWordingTest.php`

**Verification:**
- PHPUnit: unset regime still stores standard invoices; settings Inertia `company.vat_regime` is `null`.
- **Browser:** VAT tab radios for Staff Company Ltd have **no** `aria-checked`. 56bis is not pre-selected.
- Register still defaults 56bis for **new** companies (required field); out of this defect.

---

## DEF-03 — Missing buyer EndpointID

**Root cause:** UBL emitted buyer `EndpointID` only from a customer VAT number. Individuals without VAT (Emma Claes) omitted it. Peppol send already called `assertValid`.

**Changes:**
- Buyer VAT is passed through `CompanyLegalInformation::peppolVatIdentifier()` (no invented email/GLN).
- Missing/invalid VAT → no buyer EndpointID.
- Validator still fails; `PeppolSendService` still does not POST.

**Files:** `app/Services/UblInvoiceService.php`, `tests/Feature/UblPeppolComplianceTest.php`

**Verification:** `test_buyer_without_vat_has_no_endpoint_and_cannot_be_sent_over_peppol` passed. Http::fake recorded nothing sent.

**Remaining:** B2C invoices without a real VAT identifier cannot be Peppol-delivered. Official Schematron is still not vendored. LetsPeppol was not connected.

---

## DEF-04 — Placeholder seller identifiers

**Root cause:** Any non-empty `vat_number` (including `VAT123456789`) was used as EAS 9925 when no 10-digit CBE existed.

**Changes:**
- `peppolVatIdentifier()` rejects empty, `VAT123456789`, and non VAT-like strings.
- Seller EndpointID still prefers 10-digit CBE (0208), else a valid VAT (9925).
- Neither invented if both missing; Peppol send blocked.

**Files:** `app/Support/CompanyLegalInformation.php`, `app/Services/UblInvoiceService.php`, tests as above

**Verification:** Placeholder seller test passed (no seller EndpointID; validator requires seller address). Valid `BE0123456749` / CBE 0208 tests still passed.

---

## DEF-05 — Credit note `amount_due` clamped to zero

**Root cause:** `getAmountDueAttribute()` used `max(0, total - paid)`. Negative credit totals became 0. `isPaid()` treated `amount_due <= 0` as paid.

**Changes:**
- Credit notes: `amount_due = round(total + amount_paid, 2)` (remaining credit, typically negative).
- Sales invoices: still `max(0, total - paid)` (Mollie `amountDue <= 0` still skips checkout).
- `isPaid()` for credits: remaining ≈ 0, not `amount_due <= 0`.
- `updatePaymentStatus()` branches for credits.
- Credits are not overdue receivables.

**Files:** `app/Models/Invoice.php`, `tests/Feature/CreditNoteComplianceTest.php`

**Verification:**
- Full credit: `amount_due` −157.3, `isPaid()` false, original invoice unchanged.
- Partial credit: `amount_due` −121.0, `isPaid()` false.
- Sales invoice: `amount_due` 121.0, not a credit.
- Live invoice 7 (QA draft credit): `amount_due` −1893.65, `isPaid()` false.

**Limitation:** Issued credits now reduce outstanding (negative due). Mollie is not opened for credits (`amountDue <= 0`). Payment reminders still skip paid/draft; credits are not overdue.

---

## DEF-06 — Fractional UBL payment terms

**Root cause:** `now()->diffInDays($due_date, false)` (Carbon 3 float, clock time vs due).

**Changes:** Prefer stored `payment_term` (`immediate` / `30` / `days:21`). Otherwise whole calendar days from **invoice date** start-of-day to **due date** start-of-day.

**Files:** `app/Services/UblInvoiceService.php`, `tests/Feature/UblPeppolComplianceTest.php`

**Verification:** `test_payment_terms_use_whole_calendar_days` passed (30 / 0 / 21 / 30 from dates). Due dates themselves were not changed.

---

## DEF-07 — Editor warned that address/VAT were missing

**Root cause:** Authenticated editor used `publicCompanyProfile()`, which blanks demo seed street/VAT (`123 Business Street`, `VAT123456789`) and sets `incomplete`. PDF used raw company fields.

**Changes:**
- Editor calls `publicCompanyProfile(..., { applyPlaceholders: false })`.
- `incomplete` only when street/city or VAT are actually empty.
- Default `applyPlaceholders: true` kept for any other caller (public/share behaviour unchanged; only the editor used this helper).

**Files:** `resources/js/lib/companyProfile.js`, `resources/js/Components/InvoiceEditor.jsx`

**Verification:** Browser `/invoices/6/edit` — `Sample details are left off the preview` is **absent**. Company street and VAT remain on PDF as before.

---

## Tests executed

```
php artisan test tests/Feature/CompanyLegalInformationTest.php tests/Feature/BelgianVatWordingTest.php tests/Feature/InvoiceFinalizationProtectionTest.php tests/Feature/CreditNoteComplianceTest.php tests/Feature/UblPeppolComplianceTest.php tests/Feature/InvoiceNumberingTest.php
npm run build
```

| Suite | Result |
|---|---|
| CompanyLegalInformationTest | 8 passed |
| BelgianVatWordingTest | 11 passed |
| InvoiceFinalizationProtectionTest | 10 passed |
| CreditNoteComplianceTest | 8 passed |
| UblPeppolComplianceTest | 8 passed |
| InvoiceNumberingTest | 7 passed, **2 failed** (pre-existing: `GET offers.create` 200 vs redirect) |
| `npm run build` | Success (24.39s) |

No migrations added. Git diff is limited to the 10 files listed by `git diff --stat` (plus generated `public/build` assets).

---

## Remaining limitations (not passed)

- LetsPeppol not connected; no live Peppol delivery.
- Official UBL XSD / OpenPeppol Schematron still not vendored.
- B2C / placeholder-seller documents remain **invalid for Peppol send** by design.
- Reverse-charge UI on Staff workspace still needs a non-BE VAT customer and a saved `vat_registered` regime; Staff data was not changed.
- Quote numbering tests still fail (unrelated).
- Browser legal-field **save/reopen** on Staff Company Ltd: **blocked** (would alter existing company data).

**$300 milestone:** not marked complete. Review implementation, browser evidence, and Peppol limitations before acceptance.
