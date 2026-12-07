import Logo from './Logo';
import { DEFAULT_BRAND_PRIMARY, DEFAULT_BRAND_SECONDARY, themeCssVars } from '../lib/brand';
import { formatCalendarDate, money } from '../lib/utils';
import { lineAmount, subtotalFromLines, totalAmount, vatAmount } from '../lib/money';
import { t } from '../lib/i18n';
import InvoiceLineLabel, { visiblePreviewLines } from './InvoiceLineLabel';
import InvoicePaymentBlock from './InvoicePaymentBlock';
import { formatVatNumber } from '../lib/belgianPayment';

function demoDate(value) {
    return formatCalendarDate(value);
}

export default function InvoicePreviewModern({
    number,
    date,
    dueDate,
    validUntil,
    from = {},
    to = {},
    items = [],
    vatRate = 21,
    totalsOverride,
    theme = {},
    logoUrl,
    documentType = 'invoice',
    intraEu = false,
    vatWording = '',
    iban = '',
    structuredReference = '',
    showMollieLink = false,
    mollieUrl = '',
    paymentAnchor,
    legalLines = [],
    fromVatNumber = '',
    toVatNumber = '',
}) {
    const cssVars = themeCssVars(theme);
    const isCredit = documentType === 'credit';
    const sign = isCredit ? -1 : 1;

    const priced = visiblePreviewLines(items);
    const calcSubtotal = subtotalFromLines(priced);
    const subtotal = totalsOverride?.subtotal ?? calcSubtotal;
    const notice = vatWording || (intraEu ? t('invoices.reverse_charge_short') : '');
    const vat = totalsOverride?.tax ?? (notice ? 0 : vatAmount(calcSubtotal, vatRate));
    const total = totalsOverride?.total ?? totalAmount(subtotal, vat);
    const amountDue = notice ? subtotal : total;

    const title =
        documentType === 'quote'
            ? t('offers.doc_quotation')
            : isCredit
              ? t('invoices.doc_credit')
              : t('invoices.doc_standard');

    const fromLine = [from.street, from.house].filter(Boolean).join(' ');
    const fromCity = [from.postal_code, from.city].filter(Boolean).join(' ');
    const lineTotal = (item) => lineAmount(item.quantity, item.price || item.unit_price);

    return (
        <div className="offacto-demo-paper offacto-demo-paper-modern-layout" style={cssVars}>
            <div className="offacto-demo-modern-hero">
                <div className="offacto-demo-modern-hero-left">
                    {logoUrl ? (
                        <img src={logoUrl} alt="" className="offacto-demo-paper-logo" />
                    ) : (
                        <Logo className="offacto-demo-paper-logo-svg" />
                    )}
                    <div className="offacto-demo-paper-from-name">{from.name || t('company_settings.preview_company_fallback')}</div>
                    <div className="offacto-demo-paper-muted offacto-demo-modern-hero-muted">
                        {fromLine && (
                            <>
                                {fromLine}
                                <br />
                            </>
                        )}
                        {fromCity}
                        {formatVatNumber(fromVatNumber) ? (
                            <>
                                <br />
                                {formatVatNumber(fromVatNumber)}
                            </>
                        ) : null}
                        {legalLines.map((line) => (
                            <span key={line}>
                                <br />
                                {line}
                            </span>
                        ))}
                    </div>
                </div>
                <div className="offacto-demo-modern-hero-right">
                    <h4>{title}</h4>
                    <div className="offacto-demo-modern-chip">{number || '—'}</div>
                    <div className="offacto-demo-paper-muted">{demoDate(date)}</div>
                    {documentType === 'quote' && validUntil ? (
                        <div className="offacto-demo-paper-muted">
                            {t('offers.valid_until_label')}: {demoDate(validUntil)}
                        </div>
                    ) : null}
                </div>
            </div>

            <div className="offacto-demo-modern-billto">
                <div className="offacto-demo-paper-billto-lbl">{t('invoices.preview_bill_to')}</div>
                <b>{to.name || t('invoices.preview_client_pending')}</b>
                {to.address ? (
                    <>
                        <br />
                        <span className="whitespace-pre-line">{to.address}</span>
                    </>
                ) : null}
                {formatVatNumber(toVatNumber) ? (
                    <>
                        <br />
                        {formatVatNumber(toVatNumber)}
                    </>
                ) : null}
            </div>

            <table className="offacto-demo-paper-lines offacto-demo-modern-lines">
                <thead>
                    <tr>
                        <th>{t('invoices.line_description')}</th>
                        <th className="num">{t('invoices.line_qty')}</th>
                        <th className="num">{t('invoices.line_total')}</th>
                    </tr>
                </thead>
                <tbody>
                    {priced.length === 0 ? (
                        <tr>
                            <td colSpan={3} className="offacto-demo-paper-empty">
                                {t('invoices.preview_no_lines')}
                            </td>
                        </tr>
                    ) : (
                        priced.map((item, index) => (
                            <tr key={index}>
                                <td>
                                    <InvoiceLineLabel item={item} preferDescription={documentType === 'quote'} />
                                </td>
                                <td className="num">{item.quantity ?? '—'}</td>
                                <td className="num">{money(sign * lineTotal(item))}</td>
                            </tr>
                        ))
                    )}
                </tbody>
            </table>

            <div className="offacto-demo-modern-totals">
                <div className="offacto-demo-paper-totals">
                    <div className="row">
                        <span>{t('invoices.subtotal')}</span>
                        <span>{money(sign * subtotal)}</span>
                    </div>
                    <div className="row muted">
                        <span>
                            {t('invoices.vat')} ({vatRate}%)
                        </span>
                        <span>{money(sign * (notice ? 0 : vat))}</span>
                    </div>
                    <div className="row total">
                        <span>{isCredit ? t('invoices.preview_to_refund') : t('invoices.preview_amount_due')}</span>
                        <span>{money(sign * amountDue)}</span>
                    </div>
                </div>
            </div>

            {notice ? <div className="offacto-demo-paper-rc">{notice}</div> : null}

            {!isCredit && documentType === 'invoice' ? (
                <InvoicePaymentBlock
                    dueDate={dueDate}
                    iban={iban}
                    structuredReference={structuredReference}
                    showMollieLink={showMollieLink}
                    mollieUrl={mollieUrl}
                    anchorId={paymentAnchor}
                    className="offacto-demo-modern-pay"
                />
            ) : null}
        </div>
    );
}
