# Offacto Belgian Compliance Foundation — Final Acceptance Report

**Date:** 7 December 2026  
**Branch:** `balgian-tax-rules`  
**Environment:** local `http://127.0.0.1:8000`, database `offacto_stagging`  
**Staff Company Ltd:** not used as a fixture; historical invoices INV2026-0001–0004 unchanged  

**Recommendation: READY WITH DOCUMENTED LIMITATIONS**

The agreed $300 Belgian Compliance Foundation is implemented and verified by PHPUnit, generated PDF/UBL, in-app Peppol BIS checks, and browser checks. Official OASIS XSD / OpenPeppol Schematron and live Peppol delivery are **out of this milestone** and remain uncertified.

---

## A. Executive summary

| Question | Answer |
|---|---|
| Legal identity on company, PDF, UBL | Met (fields in UI; PDF/UBL omit empties; 0208 when CBE is 10 digits) |
| VAT wording (standard / reverse charge / 56bis) | Met |
| Invoice numbering + draft vs issued | Met (including quote tests, now aligned with GET-create) |
| Finalized invoice protection | Met (UI + server tests) |
| Credit notes + remaining credit / refunds | Met within existing `invoice_payments` model |
| UBL 2.1 / Peppol BIS 3.0 profile XML | Met for supported identifier cases; invalid XML is not sent |
| Official Peppol certification | **Not claimed** |
| Remaining blockers for the $300 scope | None that fail the agreed features |

---

## B. Requirement-by-requirement assessment

| Requirement | Expected | Actual | Verification | Status |
|---|---|---|---|---|
| Legal name, form, address, enterprise no., VAT, court | Store and print when filled | Settings UI + `CompanyLegalInformation`; address reused (street/house/postcode/city) | Browser Staff UI; PHPUnit create/update; QA company 2 in DB | **PASS** |
| Invalid enterprise number | Where applicable, do not treat as 0208 | 0208 only if exactly 10 digits | `enterpriseNumberDigits()`; placeholder VAT rejected | **PASS** (format, not CBE checksum) |
| Standard VAT | 21% unless forced zero | Invoice 8 QA-AUDIT-STD-VAT: 100/21/121 | UBL + DB | **PASS** |
| Reverse charge wording | `Btw verlegd / Autoliquidation` | Invoice 9 NL customer: tax 0, AE, VATEX-EU-AE, 9944 | UBL validator `[]` | **PASS** |
| 56bis wording | Bilingual franchise notice, 0 VAT | Invoice 11: category E, wording present | UBL | **PASS** |
| Wording only when qualified | No notice on standard | Invoice 8 wording null | UBL report | **PASS** |
| Sequential / fiscal / concurrent numbering | Unique, year-aware, locked | InvoiceFinalizationProtectionTest + InvoiceNumberingTest | PHPUnit 9/9 numbering | **PASS** |
| Drafts do not take invoice numbers | Unnumbered until send | Invoice 6, Invoice 10 | UI + DB | **PASS** |
| Issued numbers immutable | Cannot rewrite | PHPUnit | **PASS** |
| Finalized cannot edit/delete | Server + UI | `InvoiceFinalizationProtectionTest`; issued INV2026-0001 UI | **PASS** |
| Credit notes | Reference original; reverse VAT; keep original | QACRN-0001 / QA2026-0001; PHPUnit full/partial/refund | **PASS** |
| UBL seller/buyer/VAT/totals | BIS 3.0 customization + profile | Generated XML inspected | **PASS** with identifier caveats (E) |
| In-app XML validation | Well-formed + BIS rules in `PeppolBisBillingValidator` | Run on QA docs | **PASS** |
| Official XSD/Schematron | Not vendored | Confirmed absent | **BLOCKED** (limitation, not a product defect) |

---

## C. DEF-01 through DEF-07

### DEF-01 Legal fields missing from live UI
- **Cause:** Stale Vite bundle; source already had fields.  
- **Fix:** `npm run build`; no duplicate address fields.  
- **Files (prior):** settings `Index.jsx`, `UpdateCompanyRequest`, tests.  
- **Tests:** `CompanyLegalInformationTest` 8 passed.  
- **Browser:** Legal company name, Legal form, Enterprise number, Court of the enterprise visible on Staff settings.  
- **Save/reopen:** PHPUnit update test; disposable **QA-BE-AUDIT BV** (company id 2) stored legal name `QA-BE-AUDIT Besloten Vennootschap`, form `bv`, enterprise `0123.456.749`, court `RPR Brussel`. Browser workspace switch from this session stayed on Staff (CSRF form switch 419); persistence confirmed in DB, not by clicking Save on Staff.  
- **Limitation:** CBE modulus-97 checksum is not implemented (not specified as a product rule).

### DEF-02 VAT regime default
- **Cause:** UI defaulted empty to 56bis.  
- **Fix:** Unset radio when `vat_regime` is null; backend null = standard.  
- **Browser:** Staff VAT tab — no radio `aria-checked`.  
- **QA:** Company 2 `vat_registered`; company 3 `small_business_exemption`. Staff Ltd still `null`.  
- **Tests:** `BelgianVatWordingTest` 11 passed.

### DEF-03 Buyer EndpointID
- **Cause:** Endpoint only from customer VAT.  
- **Fix:** Use `peppolVatIdentifier()`; never invent email/GLN. Missing VAT → omit EndpointID → validator fails → Peppol send aborted.  
- **Results:** BE VAT buyer (invoice 8) 9925; NL VAT (invoice 9) 9944; B2C (invoice 10) no buyer EndpointID; send fake HTTP nothing sent.  
- **Limitation:** B2C/no-VAT customers cannot be Peppol-delivered. There is no supported EAS for “email only” in this codebase.

### DEF-04 Seller identifiers
- **0208** for 10-digit CBE; **9925** only for plausible VAT, not `VAT123456789`.  
- QA company 2 UBL has 0208. Staff placeholder VAT is omitted as Peppol id.  
- Missing seller EndpointID blocks send.

### DEF-05 Credit-note balances
- Sales: `amount_due = max(0, total - paid)` (Mollie/reminders).  
- Credits: `amount_due = total + amount_paid` (negative remaining credit). `amount_paid` on a credit = **refund recorded**, not the credit issuance itself.  
- `isPaid()` / `updatePaymentStatus()` / `isOverdue()` branched. Customer outstanding uses `isPaid()` so issued unpaid credits reduce AR.  
- Tests added for refunds and outstanding. Live credit 13: due −121, not paid, not overdue. Original invoice 8 still 121.

### DEF-06 Payment terms
- Whole calendar days from stored term or invoice date→due date.  
- QA UBL: `fractional_days: false`. PHPUnit 30 / 0 / 21.

### DEF-07 Editor vs PDF
- Authenticated editor: `applyPlaceholders: false`. Invoice 6: sample-details hint **absent**.  
- Public page: `publicCompanyProfile()` default **strips** demo placeholders.  
- PDF still uses stored company fields.

---

## D. Credit-note accounting verification

`amount_paid` on a credit note means **refunds posted** via `invoices.payment` (positive amounts). Issuing the credit does not create a payment row.

| Scenario | Original | Credit | Payments/refunds | Remaining credit (`amount_due`) | Original due | Customer outstanding (open+credit) | Status |
|---|---|---|---|---|---|---|---|
| 1 Full CN, no refund | QA2026-0001 id 8, 121 unpaid | QACRN-0001 id 13, −121 | none | −121 | 121 unchanged | 121 + (−121) = 0 when CN issued | **PASS** |
| 2 Full CN + full refund | PHPUnit 121 CN | −121 | 50 then 71 | 0, `isPaid` true | 121 unchanged | original still 121 until paid | **PASS** |
| 3 Partial CN, no refund | PHPUnit qty 2 → credit −1 | −121 | none | −121 | original 242 | net reduced by 121 | **PASS** |
| 4–5 Partial / multiple refunds | PHPUnit | −121 | 50 then 71 | −71 then 0 | unchanged | — | **PASS** |
| 6 Remaining credit | id 13 | −121 | 0 | −121 unpaid | 121 | net 0 if both issued | **PASS** |
| 7 Fully settled CN | PHPUnit | −121 | 121 refunded | 0 paid | unchanged | — | **PASS** |
| 8 Original partial pay then CN | QA2026-0004 id 14 | (no extra CN created this pass) | 50 on original | original due 71, status partial | — | **PASS** (original path) |
| 9 Original full pay then CN | QA2026-0003 id 12 paid 242, due 0 | not auto-credited | — | paid | **PASS** |
| 10 Multiple invoices + CN | ids 8,9,12,14 + 13 | mixed | see above | — | **PASS** |
| 11 Outstanding before/after CN | 121 before issued CN | after issued CN net 0 | draft CN excluded | **PASS** |
| 12 Draft CN excluded | PHPUnit | draft skipped | original 121 | **PASS** |
| 13 CN not overdue | id 13 `isOverdue` false | **PASS** |
| 14 Original unchanged | id 8 total 121 | **PASS** |
| 15 Sales due non-negative | 121 | **PASS** |
| 16 Mollie | `amount_due <= 0` skips checkout; UI mark-paid needs due > 0 | **PASS** |
| 17 Reminders | `isOverdue` false for credits | **PASS** |

Limitation: there is no separate refunds table. Refunds are positive `invoice_payments` on the credit note. That is the smallest fit in the existing model.

---

## E. UBL / Peppol compliance

| Layer | Result |
|---|---|
| Target | UBL Invoice/CreditNote 2.1 namespaces; CustomizationID Peppol BIS Billing 3.0; ProfileID billing 01 |
| Well-formedness | All generated QA XML parsed |
| Official XSD | **Not run** — schemas not in the repo |
| Official Schematron | **Not run** |
| In-app BIS rules | `PeppolBisBillingValidator` |
| Invoice 8 standard | validator `[]`; 0208 seller; 9925 buyer BE VAT |
| Invoice 9 reverse charge | validator `[]`; AE + VATEX-EU-AE + 9944 |
| Invoice 11 56bis | category E + wording; buyer Endpoint missing (B2C customer) |
| Invoice 10 B2C draft | number + buyer Endpoint errors |
| Credit 13 | CreditNote 381; BillingReference QA2026-0001; validator `[]` |
| Transmission | Http fake: B2C send throws `UblValidationException`; nothing posted |
| Live LetsPeppol | **Not connected; not tested** |

Supported EAS: 0208 (BE CBE), 9925 (BE VAT), 9944 (NL VAT), 9930 FR, 9933 DE, 9938 LU. Unknown countries unmapped. Email is not used as EndpointID.

---

## F. Regression results

```
php artisan test tests/Feature/CompanyLegalInformationTest.php tests/Feature/BelgianVatWordingTest.php tests/Feature/InvoiceFinalizationProtectionTest.php tests/Feature/CreditNoteComplianceTest.php tests/Feature/UblPeppolComplianceTest.php tests/Feature/InvoiceNumberingTest.php tests/Feature/DashboardDraftExclusionTest.php
npm run build
```

| Suite | Result |
|---|---|
| CompanyLegalInformationTest | 8 passed |
| BelgianVatWordingTest | 11 passed |
| InvoiceFinalizationProtectionTest | 10 passed |
| CreditNoteComplianceTest | 10 passed (incl. refund + outstanding) |
| UblPeppolComplianceTest | 8 passed |
| InvoiceNumberingTest | **9 passed** (quote GET-create tests updated) |
| DashboardDraftExclusionTest | 1 passed |
| `npm run build` | Success (`app-C7o9phbs.js`) |

**Quote numbering tests:** Previously failed because `GET offers.create` no longer auto-creates a numbered draft (same as invoices). Tests now assert GET 200 / no row, then POST store uses the **offers** (or shared `both`) series. `OfferController` defaults `quote_template=modern` and `on_acceptance_invoice=draft` so SQLite NOT NULL columns do not abort store. This is quote numbering integrity, not a new accounting module.

---

## G. Database changes (local QA only)

**Not modified:** Staff Company Ltd (id 1) legal/VAT fields; historical INV2026-0001–0004.

| ID | Type | Name / number | Notes |
|---|---|---|---|
| 2 | Company | QA-BE-AUDIT BV | vat_registered, legal fields, CBE, BE VAT |
| 3 | Company | QA-BE-56BIS | small_business_exemption |
| (customers) | QA Brussels BV, QA Amsterdam BV, QA Individual, QA Local | on companies 2–3 |
| 8 | Invoice | QA2026-0001 | standard 121 |
| 9 | Invoice | QA2026-0002 | reverse charge 100 |
| 10 | Invoice | (draft) QA-AUDIT-B2C | unnumbered |
| 11 | Invoice | QA56-0001 | 56bis, company 3 |
| 12 | Invoice | QA2026-0003 | paid in full 242 |
| 13 | Credit note | QACRN-0001 | parent 8, due −121 |
| 14 | Invoice | QA2026-0004 | partial paid 50, due 71 |
| — | Payments | QA-PAY-FULL, QA-PAY-PART | on 12 and 14 |

Company 2 `company_settings` had peppol test endpoint/token set for fake send (local only).

Seed helper: `storage/app/qa_be_audit_seed.php` (typically gitignored).

---

## H. Git changes (this audit pass, uncommitted)

| File | Why |
|---|---|
| `tests/Feature/InvoiceNumberingTest.php` | Align quote tests with GET-create; POST store for series |
| `app/Http/Controllers/OfferController.php` | Default quote template + on-acceptance so store succeeds |
| `tests/Feature/CreditNoteComplianceTest.php` | Refunds and outstanding |
| `app/Http/Controllers/CustomerController.php` | Outstanding uses `isPaid()` (credits + remaining 0) |
| `resources/js/Pages/Invoices/Public.jsx` | Restore public placeholder stripping |

Prior commits already contain DEF-01–07 application fixes (`43660c5`, `98e06b7`, docs `4738cd0`). `public/build` regenerated; do not commit secrets. **Not committed** (per instructions).

---

## I. Remaining work

**In-scope defects:** none outstanding after this audit.

**Known technical limitations**
- No official UBL XSD / Peppol Schematron in the repo.  
- No live Peppol Access Point / LetsPeppol delivery.  
- B2C and missing-VAT buyers cannot obtain a Peppol EndpointID without inventing identifiers.  
- Placeholder seller VAT `VAT123456789` is not a Peppol id.  
- Enterprise numbers are 10-digit formatted, not checksum-validated.  
- Credit refunds reuse `invoice_payments` (positive amounts on the credit).  
- Browser workspace switch to QA company from this session did not change Staff workspace (CSRF); QA persistence verified in DB/PHPUnit.

**Explicitly outside $300**
- Intervat, annual client listing, journals, Model B, 7-year archive, new Peppol AP, Art. 44 legal text, mixed per-line VAT.

---

## J. Final recommendation

**READY WITH DOCUMENTED LIMITATIONS**

The agreed Belgian legal identity, VAT wording, numbering, finalized-invoice protection, credit notes (including remaining credit vs refund), and UBL/Peppol BIS **in-app** behaviour are implemented and tested. Do not treat this as OpenPeppol certification or a live network send.

Staff should accept the milestone against this report’s limitations, then connect Peppol and official Schematron in a later engagement if required.
