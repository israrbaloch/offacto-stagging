import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import Icon from './Icon';
import InvoiceDocumentPreview, { invoiceTemplateLabel, normalizeInvoiceTemplate } from './InvoiceDocumentPreview';
import { companyInvoiceLogoUrl } from '../lib/brand';
import LineItemsEditor from './LineItemsEditor';
import InvoiceAcknowledgmentPanel from './InvoiceAcknowledgmentPanel';
import InvoiceReminderModal from './InvoiceReminderModal';
import SendInvoiceModal from './SendInvoiceModal';
import SentInvoicePicker from './SentInvoicePicker';
import ImportHoursModal from './ImportHoursModal';
import AuthenticatedLayout from '../Layouts/AuthenticatedLayout';
import { useUi } from '../context/UiContext';
import { t } from '../lib/i18n';
import { belgianStructuredReference } from '../lib/belgianPayment';
import { invoiceVatNotice } from '../lib/belgianVat';
import { companyLegalLines, publicCompanyProfile } from '../lib/companyProfile';
import { lookupPeppolParticipant } from '../lib/peppolLookup';
import { calendarDate, customerName, formatDate, money, optionsFromMap } from '../lib/utils';

function dateValue(value) {
    if (!value) {
        return '';
    }
    if (value instanceof Date) {
        if (Number.isNaN(value.getTime())) {
            return '';
        }
        const month = String(value.getMonth() + 1).padStart(2, '0');
        const day = String(value.getDate()).padStart(2, '0');
        return `${value.getFullYear()}-${month}-${day}`;
    }
    return String(value).slice(0, 10);
}

function todayISO() {
    return dateValue(new Date());
}

function parseIntro(value = '') {
    const [first, ...rest] = String(value).split('\n\n');
    if (rest.length && first && first.length <= 120 && !first.includes('\n')) {
        return { title: first, intro: rest.join('\n\n') };
    }
    return { title: '', intro: value || '' };
}

function parseNotes(value = '') {
    let notes = String(value || '');
    let conditions = '';
    let creditReason = '';
    const reasonMatch = notes.match(/^Credit reason:\s*(.+)$/m);
    if (reasonMatch) {
        creditReason = reasonMatch[1].trim();
        notes = notes.replace(reasonMatch[0], '').trim();
    }
    const condMatch = notes.match(/^Special conditions:\s*([\s\S]*)$/m);
    if (condMatch) {
        conditions = condMatch[1].trim();
        notes = notes.replace(condMatch[0], '').trim();
    }
    return { conditions, comments: notes, creditReason };
}

function dueFromTerm(invoiceDate, term) {
    const base = calendarDate(invoiceDate) || calendarDate(new Date());
    if (!base) {
        return '';
    }
    if (term === 'immediate') {
        return dateValue(base);
    }
    const days = term === '14' ? 14 : termDayCount(term) || 30;
    base.setDate(base.getDate() + days);
    return dateValue(base);
}

function termDayCount(term) {
    const value = String(term || '');
    if (value.startsWith('days:')) {
        return Number(value.slice(5));
    }
    if (/^\d+$/.test(value)) {
        return Number(value);
    }
    return null;
}

function calendarDaysBetween(start, due) {
    const from = calendarDate(start);
    const to = calendarDate(due);
    if (!from || !to) {
        return null;
    }
    return Math.round((to.getTime() - from.getTime()) / 86400000);
}

function inferPaymentTerm(invoice) {
    const start = dateValue(invoice?.invoice_date);
    const due = dateValue(invoice?.due_date);
    if (start && due) {
        if (due === start) {
            return 'immediate';
        }
        if (due === dueFromTerm(start, '14')) {
            return '14';
        }
        if (due === dueFromTerm(start, '30')) {
            return '30';
        }
        const days = calendarDaysBetween(start, due);
        if (days > 0) {
            return `days:${days}`;
        }
    }
    if (invoice?.payment_term) {
        return invoice.payment_term;
    }
    return '30';
}

function lineShouldPersist(item) {
    if (item.kind === 'text') {
        return false;
    }
    const description = String(item.description || '').trim();
    const price = Number(item.price || 0);
    return Boolean(item.service_id || description || price);
}

function resolveHeadingDocType(invoice) {
    if (invoice?.parent_invoice_id) {
        return 'credit';
    }
    return 'inv';
}

function initialTypeTab(invoice, isDraft) {
    if (invoice?.parent_invoice_id) {
        return 'credit';
    }
    if (isDraft && invoice?.is_recurring) {
        return 'rec';
    }
    return 'inv';
}

function DemoToggle({ on, onToggle, ariaLabel, disabled = false }) {
    return (
        <button
            type="button"
            className={`offacto-invoice-toggle${on ? ' on' : ''}`}
            aria-pressed={on}
            aria-label={ariaLabel}
            disabled={disabled}
            onClick={() => {
                if (!disabled) {
                    onToggle(!on);
                }
            }}
        />
    );
}

export default function InvoiceEditor({
    invoice = null,
    customers = {},
    servicesData = [],
    defaultStatusId,
    existingItems = [],
    vatRate = 21,
    nextInvoiceNumber = '',
    customersData = [],
    ipTransferTypes = {},
    legalDocuments = [],
    postbodeConfigured = false,
    peppolConfigured = false,
    mollieConfigured = false,
    whatsappConfigured = false,
    whatsappShareUrl = '',
    defaultReminderMessage = '',
    recurring = false,
}) {
    const { activeCompany, flash, defaultReminderMessage: pageReminderMessage = '' } = usePage().props;
    const companyProfile = publicCompanyProfile(
        {
            name: activeCompany?.legal_name || activeCompany?.company_name,
            street: activeCompany?.street,
            house: activeCompany?.house,
            postal_code: activeCompany?.postal_code,
            city: activeCompany?.city,
            email: activeCompany?.email,
        },
        activeCompany?.vat_number || '',
        { applyPlaceholders: false },
    );
    const sellerLegalLines = companyLegalLines(activeCompany);
    const reminderDefault = defaultReminderMessage || pageReminderMessage || '';
    const { toast, confirm } = useUi();
    const parsed = parseIntro(invoice?.intro || '');
    const parsedNotes = parseNotes(invoice?.notes || '');
    const ready = useRef(false);

    const [items, setItems] = useState(existingItems);
    const isDraft = String(invoice?.status_relation?.name || 'draft').toLowerCase() === 'draft';
    const readOnly = !isDraft;
    const [typeTab, setTypeTab] = useState(() => (!invoice?.id && recurring ? 'rec' : initialTypeTab(invoice, isDraft)));
    const [paymentTerm, setPaymentTerm] = useState(() => inferPaymentTerm(invoice));
    const [customerRef, setCustomerRef] = useState(invoice?.customer_reference || '');
    const [creditReason, setCreditReason] = useState(parsedNotes.creditReason || '');
    const [sourcePicker, setSourcePicker] = useState(null);
    const [customerPeppol, setCustomerPeppol] = useState(null);
    const [recurringInterval, setRecurringInterval] = useState(invoice?.recurring_interval || 'monthly');
    const [molliePaymentToggle, setMolliePaymentToggle] = useState(Boolean(mollieConfigured));
    const [mollieDirectDebitToggle, setMollieDirectDebitToggle] = useState(Boolean(mollieConfigured));
    const [reminderToggle, setReminderToggle] = useState(Boolean(invoice?.reminder_enabled));
    const [accountantToggle, setAccountantToggle] = useState(() => !companyProfile.emailPlaceholder);
    const [sendOpen, setSendOpen] = useState(false);
    const [reminderOpen, setReminderOpen] = useState(false);
    const [importOpen, setImportOpen] = useState(false);
    const [documentVat, setDocumentVat] = useState(() => String(invoice?.vat_rate ?? vatRate ?? 21));
    const [timeEntryIds, setTimeEntryIds] = useState([]);
    const [emailMessage] = useState(() => invoice?.email_message || t('invoices.send_default_message'));
    const [selectedLegal] = useState(() =>
        legalDocuments.filter((doc) => doc.attach_to_invoices_default).map((doc) => doc.id),
    );
    const [savedAt, setSavedAt] = useState(invoice?.updated_at || null);
    const [saving, setSaving] = useState(false);
    const [title] = useState(parsed.title);
    const [conditions] = useState(parsedNotes.conditions);

    const isSent = readOnly;
    const canCreateFromSource = readOnly && !invoice?.parent_invoice_id;
    const isPaid = String(invoice?.payment_status || '').toLowerCase() === 'paid';

    const form = useForm({
        customer_id: invoice?.customer_id ? String(invoice.customer_id) : '',
        offer_id: invoice?.offer_id || '',
        invoice_date: dateValue(invoice?.invoice_date) || todayISO(),
        due_date: dateValue(invoice?.due_date) || dueFromTerm(todayISO(), inferPaymentTerm(invoice)),
        intro: parsed.intro,
        desc: invoice?.desc || '',
        notes: parsedNotes.comments,
        status: invoice?.status || defaultStatusId || '',
        ip_transfer_type: invoice?.ip_transfer_type || '',
    });

    const payloadFromState = () => {
        const invoiceDate = form.data.invoice_date || todayISO();
        const recurringDraft = typeTab === 'rec' && !invoice?.parent_invoice_id;
        const reasonLine = invoice?.parent_invoice_id && creditReason.trim()
            ? `Credit reason: ${creditReason.trim()}`
            : '';
        return {
            customer_id: form.data.customer_id || null,
            offer_id: form.data.offer_id || null,
            invoice_date: invoiceDate,
            due_date: form.data.due_date || dueFromTerm(invoiceDate, paymentTerm),
            payment_term: paymentTerm,
            customer_reference: customerRef || null,
            intro: title ? `${title}\n\n${form.data.intro || ''}`.trim() : form.data.intro,
            desc: form.data.desc,
            notes: [reasonLine, conditions && `Special conditions: ${conditions}`, form.data.notes].filter(Boolean).join('\n\n'),
            status: form.data.status,
            ip_transfer_type: form.data.ip_transfer_type || null,
            email_message: emailMessage,
            vat_rate: invoiceVatNotice({
                vatRegime: activeCompany?.vat_regime,
                customerVat: customersData.find((item) => String(item.id) === String(form.data.customer_id))?.vat_number,
                countryCode: customersData.find((item) => String(item.id) === String(form.data.customer_id))?.country_code,
            }).forcesZero
                ? 0
                : Number(documentVat),
            time_entry_ids: timeEntryIds,
            is_recurring: recurringDraft,
            recurring_interval: recurringDraft ? recurringInterval : null,
            items: items
                .filter(lineShouldPersist)
                .map((item) => ({
                    service_id: item.service_id || null,
                    description: item.description,
                    quantity: Number(item.quantity),
                    price: Number(item.price || 0),
                })),
        };
    };

    useEffect(() => {
        const timer = setTimeout(() => {
            ready.current = true;
        }, 800);
        return () => clearTimeout(timer);
    }, []);

    useEffect(() => {
        if (readOnly || items.length > 0 || !servicesData?.length) {
            return;
        }
        setItems([
            {
                kind: 'custom',
                service_id: '',
                service_name: '',
                description: '',
                quantity: 1,
                price: 0,
            },
        ]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (!isDraft || invoice?.id) {
            return;
        }
        const today = todayISO();
        form.setData('invoice_date', today);
        form.setData('due_date', dueFromTerm(today, paymentTerm));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [invoice?.id, isDraft]);

    useEffect(() => {
        if (flash?.open_send && invoice?.id && isDraft) {
            setSendOpen(true);
        }
    }, [flash?.open_send, invoice?.id, isDraft]);

    useEffect(() => {
        if (sendOpen || !invoice?.id || !ready.current || !isDraft) {
            return undefined;
        }
        const timer = setTimeout(() => {
            setSaving(true);
            form.transform(() => ({ ...payloadFromState(), autosave: true }));
            form.put(`/invoices/${invoice.id}`, {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setSavedAt(new Date().toISOString()),
                onFinish: () => setSaving(false),
            });
        }, 1500);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.data, items, customerRef, paymentTerm, invoice?.id, sendOpen, typeTab, recurringInterval, creditReason, documentVat, timeEntryIds]);

    const customerOptions = optionsFromMap(customers);
    const selectedCustomer = customersData.find((item) => String(item.id) === String(form.data.customer_id));
    const canRemind = readOnly && !isPaid && Boolean(selectedCustomer?.email);
    const issueDate = dateValue(form.data.invoice_date) || todayISO();
    const copyrightLabel = ipTransferTypes[form.data.ip_transfer_type] || '';
    const brand = activeCompany?.theme?.primary || '#6B59DC';

    useEffect(() => {
        const vat = selectedCustomer?.vat_number;
        if (!vat) {
            setCustomerPeppol(null);
            return undefined;
        }
        let cancelled = false;
        setCustomerPeppol({ checking: true });
        const timer = setTimeout(async () => {
            try {
                const result = await lookupPeppolParticipant(vat, selectedCustomer?.country_code);
                if (!cancelled) {
                    setCustomerPeppol(result);
                }
            } catch {
                if (!cancelled) {
                    setCustomerPeppol({ found: false, error: 'unavailable' });
                }
            }
        }, 300);
        return () => {
            cancelled = true;
            clearTimeout(timer);
        };
    }, [selectedCustomer?.vat_number, selectedCustomer?.country_code]);

    const vatNotice = invoiceVatNotice({
        vatRegime: activeCompany?.vat_regime,
        customerVat: selectedCustomer?.vat_number,
        countryCode: selectedCustomer?.country_code,
    });
    const vatLocked = vatNotice.forcesZero;
    const effectiveVat = vatLocked ? 0 : Number(documentVat);

    const autoAttachments = useMemo(() => {
        const legal = legalDocuments
            .filter((doc) => selectedLegal.includes(doc.id))
            .map((doc) => [doc.original_name || doc.type, t('invoices.auto_attachment_legal')]);
        const pdfs = (invoice?.attachments || []).map((file) => [file.original_name, t('invoices.auto_attachment_pdf')]);
        const customerVault = (invoice?.customer?.documents || [])
            .filter((doc) => doc.attach_on_invoice)
            .map((doc) => [doc.original_name, t('invoices.auto_attachment_customer_vault')]);
        return [...legal, ...customerVault, ...pdfs];
    }, [invoice?.attachments, invoice?.customer?.documents, legalDocuments, selectedLegal]);

    const invoiceTemplate = normalizeInvoiceTemplate(activeCompany?.invoice_template);
    const isMinimalTemplate = invoiceTemplate === 'minimal';
    const previewAttachments = autoAttachments.map(([name]) => name);

    const persistDraft = (extra = {}, options = {}) => {
        form.transform(() => ({
            ...payloadFromState(),
            ...extra,
        }));
        const visit = {
            ...options,
            onError: (errors) => {
                const first = Object.values(errors || {})[0];
                const message = Array.isArray(first) ? first[0] : first;
                if (message) {
                    toast.error(String(message));
                }
                options.onError?.(errors);
            },
        };
        if (!invoice?.id) {
            form.post('/invoices', visit);
            return;
        }
        form.put(`/invoices/${invoice.id}`, visit);
    };

    const submit = (event) => {
        event.preventDefault();
        if (!isDraft) {
            return;
        }
        persistDraft({}, {
            onSuccess: () => toast.success(t('invoices.draft_saved_toast')),
        });
    };

    const saveThen = (callback) => {
        if (!isDraft || !invoice?.id) {
            callback();
            return;
        }
        persistDraft({}, {
            preserveScroll: true,
            onSuccess: callback,
        });
    };

    const openSendModal = () => {
        if (!form.data.customer_id) {
            toast.error(t('offers.send_need_customer'));
            return;
        }
        if (!invoice?.id) {
            persistDraft({ open_send: true }, { preserveScroll: true });
            return;
        }
        setSendOpen(true);
    };

    const deleteDraft = async () => {
        if (!isDraft) {
            return;
        }
        if (
            !(await confirm({
                message: t('invoices.delete_confirm'),
                confirmLabel: t('common.delete'),
                danger: true,
            }))
        ) {
            return;
        }
        if (!invoice?.id) {
            router.visit('/invoices');
            return;
        }
        router.delete(`/invoices/${invoice.id}`, {
            onSuccess: () => toast.success(t('invoices.deleted_toast')),
        });
    };

    const createCreditFromInvoice = async () => {
        if (!invoice?.id || !canCreateFromSource) {
            return;
        }
        if (
            !(await confirm({
                message: t('invoices.credit_note_confirm'),
                confirmLabel: t('common.confirm'),
            }))
        ) {
            return;
        }
        router.post(`/invoices/${invoice.id}/credit-note`);
    };

    const createRecurringFromInvoice = async () => {
        if (!invoice?.id || !canCreateFromSource) {
            return;
        }
        if (
            !(await confirm({
                message: t('invoices.recurring_from_sent_confirm'),
                confirmLabel: t('common.confirm'),
            }))
        ) {
            return;
        }
        router.post(`/invoices/${invoice.id}/recurring-from`);
    };

    const addLine = () => {
        if (readOnly) {
            return;
        }
        setItems([
            ...items,
            {
                kind: 'custom',
                service_id: '',
                service_name: '',
                description: '',
                quantity: 1,
                price: 0,
            },
        ]);
    };

    const onPaymentTermChange = (term) => {
        setPaymentTerm(term);
        if (String(term).startsWith('days:')) {
            return;
        }
        const base = isDraft ? todayISO() : form.data.invoice_date;
        if (isDraft) {
            form.setData('invoice_date', todayISO());
        }
        form.setData('due_date', dueFromTerm(base, term));
    };

    const markPaid = () => {
        if (!invoice?.id || isPaid) {
            return;
        }
        router.post(`/invoices/${invoice.id}/payment`, {
            amount: invoice.amount_due,
            payment_date: todayISO(),
            payment_method: 'bank_transfer',
        }, { preserveScroll: true });
    };

    const addImportedHours = (entries) => {
        const groups = new Map();
        entries.forEach((entry) => {
            const key = String(entry.service_id);
            const group = groups.get(key) || {
                service_id: entry.service_id,
                service_name: entry.service_name,
                price: entry.price,
                hours: 0,
                notes: [],
            };
            group.hours += Number(entry.hours || 0);
            if (entry.description) {
                group.notes.push(entry.description);
            }
            groups.set(key, group);
        });
        const lines = [...groups.values()].map((group) => ({
            kind: 'product',
            service_id: group.service_id,
            service_name: group.service_name,
            description: [...new Set(group.notes)].join('\n'),
            quantity: Math.round(group.hours * 100) / 100,
            price: group.price,
        }));
        setItems((current) => [...current.filter(lineShouldPersist), ...lines]);
        setTimeEntryIds((current) => [...new Set([...current, ...entries.map((entry) => entry.id)])]);
        setImportOpen(false);
    };

    const savedLabel = !invoice?.id
        ? t('invoices.not_saved_yet')
        : saving
          ? t('invoices.saving_draft')
          : savedAt
            ? t('invoices.draft_saved_at', {
                  time: new Date(savedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
              })
            : t('invoices.draft_created');

    const headingDoc = resolveHeadingDocType(invoice);
    const docTitle =
        headingDoc === 'credit'
            ? t('invoices.doc_credit')
            : t('invoices.doc_standard');

    const heading = invoice?.invoice_number
        ? `${docTitle} ${invoice.invoice_number}`
        : t('invoices.new_heading', {
              type:
                  typeTab === 'credit'
                      ? t('invoices.doc_credit').toLowerCase()
                      : typeTab === 'rec'
                        ? t('invoices.doc_recurring').toLowerCase()
                        : t('invoices.doc_standard').toLowerCase(),
          });

    const previewDocumentType =
        invoice?.parent_invoice_id || typeTab === 'credit'
            ? 'credit'
            : typeTab === 'rec'
              ? 'recurring'
              : 'invoice';

    const metaLine = readOnly
        ? [
              customerName(selectedCustomer),
              issueDate ? formatDate(issueDate) : '',
              invoice?.status_relation?.name,
              invoice?.payment_status,
          ]
              .filter(Boolean)
              .join(' · ')
        : savedLabel;

    return (
        <AuthenticatedLayout title={heading}>
            <form
                onSubmit={submit}
                className={`offacto-briefings offacto-quote-builder-page offacto-invoice-builder-page${readOnly ? ' offacto-invoice-builder-page--readonly' : ''}`}
            >
                {readOnly ? (
                    <div className="offacto-invoice-note mb-4">
                        <Icon name="lock" />
                        <div>{t('invoices.sent_locked_banner')}</div>
                    </div>
                ) : null}
                {invoice?.needs_resend ? (
                    <div className="offacto-invoice-note warn mb-4">
                        <Icon name="alert" />
                        <div>{t('invoices.resend_required_banner')}</div>
                    </div>
                ) : null}

                <header className="offacto-brief-edit-ph">
                    <div>
                        <Link href="/invoices" className="offacto-brief-edit-crumb">
                            <Icon name="back" />
                            {t('invoices.title')}
                        </Link>
                        <h1>{heading}</h1>
                        <p className="offacto-invoice-saved-hint">{metaLine}</p>
                        {isDraft && !invoice?.invoice_number ? (
                            <p className="offacto-invoice-hint">
                                {t('invoices.number_assigned_on_send', { number: nextInvoiceNumber || '—' })}
                            </p>
                        ) : null}
                        {readOnly && invoice?.amount_due != null ? (
                            <p className="offacto-invoice-hint">
                                {t('invoices.amount_due_label')}: <b>{money(invoice.amount_due)}</b>
                            </p>
                        ) : null}
                    </div>
                    <div className="offacto-brief-edit-acts">
                        {isDraft ? (
                            <button type="button" className="offacto-brief-btn offacto-invoice-delete-btn" onClick={deleteDraft}>
                                <Icon name="trash" />
                                {t('common.delete')}
                            </button>
                        ) : null}
                        {isDraft ? (
                            <button type="submit" className="offacto-brief-btn" disabled={form.processing}>
                                {t('invoices.save_draft')}
                            </button>
                        ) : null}
                        <button
                            type="button"
                            className="offacto-brief-btn"
                            onClick={() => {
                                if (isSent && invoice?.id) {
                                    window.open(`/invoices/${invoice.id}/preview`, '_blank', 'noopener,noreferrer');
                                    return;
                                }
                                toast.info(t('invoices.pdf_after_send_hint'));
                            }}
                        >
                            <Icon name="down" />
                            PDF
                        </button>
                        {canRemind ? (
                            <button type="button" className="offacto-brief-btn" onClick={() => setReminderOpen(true)}>
                                <Icon name="bell" />
                                {t('invoices.reminder_send')}
                            </button>
                        ) : null}
                        {readOnly && !isPaid && Number(invoice?.amount_due) > 0 ? (
                            <button type="button" className="offacto-btn-p" onClick={markPaid}>
                                <Icon name="check" />
                                {t('invoices.mark_paid')}
                            </button>
                        ) : null}
                        {isDraft ? (
                            <button
                                type="button"
                                className="offacto-btn-p"
                                disabled={form.processing || activeCompany?.trial_expired || activeCompany?.pending_approval}
                                onClick={openSendModal}
                            >
                                <Icon name="send" />
                                {t('invoices.send_action')}
                            </button>
                        ) : null}
                        {invoice?.id && readOnly ? (
                            <button
                                type="button"
                                className="offacto-btn-p"
                                disabled={activeCompany?.trial_expired || activeCompany?.pending_approval}
                                onClick={() => setSendOpen(true)}
                            >
                                <Icon name="send" />
                                {t('invoices.send_action')}
                            </button>
                        ) : null}
                    </div>
                </header>

                {readOnly && invoice ? <InvoiceAcknowledgmentPanel invoice={invoice} /> : null}

                <div className="offacto-invoice-ed">
                    <div className="offacto-invoice-ed-main">
                        <div className="offacto-brief-edit-card">
                            <div className="offacto-brief-edit-card-b">
                                <div className="offacto-dash-tabs offacto-invoice-type-tabs">
                                    {[
                                        { id: 'inv', label: t('invoices.doc_standard') },
                                        { id: 'credit', label: t('invoices.doc_credit') },
                                        { id: 'rec', label: t('invoices.doc_recurring_short') },
                                    ].map((tab) => (
                                        <button
                                            key={tab.id}
                                            type="button"
                                            className={typeTab === tab.id ? 'on' : ''}
                                            onClick={() => setTypeTab(tab.id)}
                                        >
                                            {tab.label}
                                        </button>
                                    ))}
                                </div>

                                {typeTab === 'credit' ? (
                                    <div className="offacto-invoice-type-extra">
                                        {invoice?.parent_invoice ? (
                                            <div className="offacto-brief-edit-fg2">
                                                <label className="block">
                                                    <span className="offacto-brief-edit-lbl">{t('invoices.credits_invoice')}</span>
                                                    <input
                                                        className="offacto-brief-inp"
                                                        readOnly
                                                        value={`${invoice.parent_invoice.invoice_number} · ${money(invoice.parent_invoice.total)}`}
                                                    />
                                                </label>
                                                <label className="block">
                                                    <span className="offacto-brief-edit-lbl">{t('invoices.credit_reason')}</span>
                                                    <input
                                                        className="offacto-brief-inp"
                                                        value={creditReason}
                                                        onChange={(e) => setCreditReason(e.target.value)}
                                                        placeholder={t('invoices.credit_reason_placeholder')}
                                                        readOnly={readOnly}
                                                    />
                                                </label>
                                            </div>
                                        ) : canCreateFromSource ? (
                                            <div className="offacto-invoice-type-cta">
                                                <p className="offacto-invoice-hint">{t('invoices.credit_from_invoice_hint')}</p>
                                                <button type="button" className="offacto-btn-p" onClick={createCreditFromInvoice}>
                                                    <Icon name="invoice" />
                                                    {t('invoices.credit_note')}
                                                </button>
                                            </div>
                                        ) : (
                                            <div className="offacto-invoice-type-cta">
                                                <p className="offacto-invoice-hint">{t('invoices.credit_pick_hint')}</p>
                                                <button type="button" className="offacto-btn-p" onClick={() => setSourcePicker('credit')}>
                                                    <Icon name="invoice" />
                                                    {t('invoices.credit_note')}
                                                </button>
                                            </div>
                                        )}
                                        {!readOnly ? (
                                            <div className="offacto-invoice-note warn">
                                                <Icon name="alert" />
                                                <div>{t('invoices.credit_note_policy')}</div>
                                            </div>
                                        ) : null}
                                    </div>
                                ) : null}

                                {typeTab === 'rec' ? (
                                    <div className="offacto-invoice-type-extra">
                                        {canCreateFromSource ? (
                                            <div className="offacto-invoice-type-cta">
                                                <p className="offacto-invoice-hint">{t('invoices.recurring_from_invoice_hint')}</p>
                                                <button type="button" className="offacto-btn-p" onClick={createRecurringFromInvoice}>
                                                    <Icon name="repeat" />
                                                    {t('invoices.recurring_from_sent')}
                                                </button>
                                            </div>
                                        ) : (
                                            <>
                                                <div className="offacto-brief-edit-fg2">
                                                    <label className="block">
                                                        <span className="offacto-brief-edit-lbl">{t('invoices.recurring_frequency')}</span>
                                                        <select
                                                            className="offacto-brief-inp"
                                                            value={recurringInterval}
                                                            onChange={(e) => setRecurringInterval(e.target.value)}
                                                            disabled={readOnly}
                                                        >
                                                            <option value="monthly">{t('invoices.recurring_monthly')}</option>
                                                            <option value="yearly">{t('invoices.recurring_yearly')}</option>
                                                        </select>
                                                    </label>
                                                    <label className="block">
                                                        <span className="offacto-brief-edit-lbl">{t('invoices.recurring_end')}</span>
                                                        <select className="offacto-brief-inp" defaultValue="never" disabled={readOnly}>
                                                            <option value="12">{t('invoices.recurring_after_12')}</option>
                                                            <option value="never">{t('invoices.recurring_never')}</option>
                                                        </select>
                                                    </label>
                                                </div>
                                                <p className="offacto-invoice-hint">{t('invoices.recurring_draft_hint')}</p>
                                                <div className="offacto-invoice-toggle-row">
                                                    <span>{t('invoices.mollie_direct_debit')}</span>
                                                    <DemoToggle
                                                        on={mollieDirectDebitToggle}
                                                        onToggle={setMollieDirectDebitToggle}
                                                        ariaLabel={t('invoices.mollie_direct_debit')}
                                                        disabled={readOnly}
                                                    />
                                                </div>
                                            </>
                                        )}
                                    </div>
                                ) : null}
                            </div>
                        </div>

                        <div className="offacto-brief-edit-card">
                            <div className="offacto-brief-edit-card-h">
                                <h3>{t('dashboard.customer')}</h3>
                                <div className="offacto-invoice-card-acts">
                                    {customerPeppol?.found ? (
                                        <span className="offacto-demo-badge ok nd">
                                            <Icon name="check" />
                                            {customerPeppol.name
                                                ? t('customers.peppol_found', { name: customerPeppol.name })
                                                : t('customers.peppol_found_id', { id: customerPeppol.participant_id || '' })}
                                        </span>
                                    ) : (
                                        <span className="offacto-demo-badge warn nd">
                                            {customerPeppol?.checking
                                                ? t('customers.peppol_checking')
                                                : customerPeppol?.error
                                                  ? t('customers.peppol_unavailable')
                                                  : t('invoices.not_on_peppol')}
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="offacto-brief-edit-card-b offacto-invoice-fg">
                                <label className="block">
                                    <span className="offacto-brief-edit-lbl">{t('dashboard.customer')}</span>
                                    <select
                                        className="offacto-brief-inp"
                                        value={form.data.customer_id}
                                        onChange={(e) => form.setData('customer_id', e.target.value)}
                                        aria-invalid={Boolean(form.errors.customer_id)}
                                        disabled={readOnly}
                                    >
                                        <option value="">{t('invoices.select_customer')}</option>
                                        {customerOptions.map((opt) => (
                                            <option key={opt.value} value={opt.value}>
                                                {opt.label}
                                            </option>
                                        ))}
                                    </select>
                                    {form.errors.customer_id ? (
                                        <p className="offacto-quote-hint">{form.errors.customer_id}</p>
                                    ) : null}
                                    {selectedCustomer?.vat_number ? (
                                        <div className="offacto-invoice-okline">
                                            <Icon name="check" />
                                            VIES: {selectedCustomer.vat_number} {t('invoices.vies_valid')}
                                        </div>
                                    ) : (
                                        <p className="offacto-invoice-hint">{t('invoices.no_vat_hint')}</p>
                                    )}
                                </label>
                                <div className="offacto-brief-edit-fg2">
                                    <label className="block">
                                        <span className="offacto-brief-edit-lbl">{t('invoices.issue_date')}</span>
                                        <input
                                            type="date"
                                            className="offacto-brief-inp"
                                            value={issueDate}
                                            readOnly
                                            aria-readonly="true"
                                        />
                                    </label>
                                    <label className="block">
                                        <span className="offacto-brief-edit-lbl">{t('invoices.payment_term')}</span>
                                        <select
                                            className="offacto-brief-inp"
                                            value={paymentTerm}
                                            onChange={(e) => onPaymentTermChange(e.target.value)}
                                            disabled={readOnly}
                                        >
                                            {String(paymentTerm).startsWith('days:') ? (
                                                <option value={paymentTerm}>
                                                    {t('invoices.term_days', { days: paymentTerm.slice(5) })}
                                                </option>
                                            ) : null}
                                            <option value="30">{t('invoices.term_30')}</option>
                                            <option value="14">{t('invoices.term_14')}</option>
                                            <option value="immediate">{t('invoices.term_immediate')}</option>
                                        </select>
                                    </label>
                                </div>
                                <div className="offacto-brief-edit-fg2">
                                    <label className="block">
                                        <span className="offacto-brief-edit-lbl">{t('invoices.customer_po')}</span>
                                        <input
                                            className="offacto-brief-inp"
                                            value={customerRef}
                                            onChange={(e) => setCustomerRef(e.target.value)}
                                            placeholder="PO-2026-118"
                                            readOnly={readOnly}
                                        />
                                    </label>
                                    <label className="block">
                                        <span className="offacto-brief-edit-lbl">{t('invoices.structured_reference')}</span>
                                        <input className="offacto-brief-inp" readOnly value="—" />
                                    </label>
                                </div>
                                {vatNotice.wording ? (
                                    <div className="offacto-invoice-note">
                                        <Icon name="globe" />
                                        <div>{vatNotice.wording}</div>
                                    </div>
                                ) : null}
                            </div>
                        </div>

                        <div className="offacto-brief-edit-card">
                            <div className="offacto-brief-edit-card-h">
                                <h3>{t('invoices.section_lines')}</h3>
                                {!readOnly ? (
                                    <div className="offacto-invoice-card-acts">
                                        <button
                                            type="button"
                                            className="offacto-brief-btn-sm"
                                            onClick={() => {
                                                if (!form.data.customer_id) {
                                                    toast.info(t('invoices.import_hours_need_customer'));
                                                    return;
                                                }
                                                setImportOpen(true);
                                            }}
                                        >
                                            <Icon name="clock" />
                                            {t('invoices.import_hours')}
                                        </button>
                                        <button type="button" className="offacto-brief-btn-sm" onClick={addLine}>
                                            <Icon name="plus" />
                                            {t('invoices.add_line')}
                                        </button>
                                    </div>
                                ) : null}
                            </div>
                            <div className="offacto-brief-edit-card-b">
                                <LineItemsEditor
                                    items={items}
                                    setItems={setItems}
                                    services={servicesData}
                                    vatRate={effectiveVat}
                                    onVatRateChange={setDocumentVat}
                                    vatLocked={vatLocked}
                                    error={form.errors.items}
                                    variant="builder"
                                    invoiceStyle
                                    suppressToolbar
                                    readOnly={readOnly}
                                />
                            </div>
                        </div>

                        <div className="offacto-brief-edit-card">
                            <div className="offacto-brief-edit-card-h">
                                <h3>{t('invoices.payment_reminders_attachments')}</h3>
                            </div>
                            <div className="offacto-brief-edit-card-b offacto-invoice-fg">
                                {typeTab !== 'credit' ? (
                                    <>
                                        <div className="offacto-invoice-toggle-row">
                                            <div>
                                                <b>{t('invoices.mollie_payment_link')}</b>
                                                <p className="offacto-invoice-hint">{t('invoices.mollie_payment_link_hint')}</p>
                                            </div>
                                            <DemoToggle
                                                on={molliePaymentToggle && mollieConfigured}
                                                onToggle={setMolliePaymentToggle}
                                                ariaLabel={t('invoices.mollie_payment_link')}
                                                disabled={readOnly}
                                            />
                                        </div>
                                        <div className="offacto-invoice-toggle-row">
                                            <div>
                                                <b>{t('invoices.auto_reminders')}</b>
                                                <p className="offacto-invoice-hint">{t('invoices.auto_reminders_hint')}</p>
                                            </div>
                                            <DemoToggle
                                                on={reminderToggle}
                                                onToggle={setReminderToggle}
                                                ariaLabel={t('invoices.auto_reminders')}
                                                disabled={readOnly}
                                            />
                                        </div>
                                    </>
                                ) : null}
                                <div className="offacto-invoice-toggle-row">
                                    <div>
                                        <b>{t('invoices.copy_accountant')}</b>
                                        <p className="offacto-invoice-hint">
                                            {companyProfile.emailPlaceholder
                                                ? t('invoices.accountant_email_missing')
                                                : activeCompany?.email}
                                        </p>
                                    </div>
                                    <DemoToggle
                                        on={accountantToggle}
                                        onToggle={setAccountantToggle}
                                        ariaLabel={t('invoices.copy_accountant')}
                                        disabled={readOnly}
                                    />
                                </div>
                                <div className="offacto-invoice-sep" />
                                <div>
                                    <b>{t('invoices.section_attachments')}</b>
                                    {autoAttachments.length ? (
                                        autoAttachments.map(([name, hint]) => (
                                            <div key={name} className="offacto-invoice-att-row">
                                                <Icon name="clip" />
                                                <div>
                                                    <b>{name}</b>
                                                    <p className="offacto-invoice-hint">{hint}</p>
                                                </div>
                                            </div>
                                        ))
                                    ) : (
                                        <p className="offacto-invoice-hint">{t('invoices.no_auto_attachments')}</p>
                                    )}
                                </div>
                            </div>
                        </div>

                        {readOnly && (invoice?.payments || []).length > 0 ? (
                            <div className="offacto-brief-edit-card">
                                <div className="offacto-brief-edit-card-h">
                                    <h3>{t('invoices.section_payments')}</h3>
                                </div>
                                <div className="offacto-brief-edit-card-b">
                                    <ul className="offacto-invoice-payments-list">
                                        {invoice.payments.map((payment) => (
                                            <li key={payment.id}>
                                                <span>
                                                    {formatDate(payment.payment_date)} · {payment.payment_method}
                                                </span>
                                                <span>{money(payment.amount)}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            </div>
                        ) : null}
                    </div>

                    <aside className="offacto-invoice-sticky">
                        <div className="offacto-invoice-preview-meta">
                            <span className="offacto-demo-badge nd">
                                <Icon name="eye" />
                                {t('invoices.live_preview')} · {invoiceTemplateLabel(invoiceTemplate)}
                            </span>
                            <Link href="/company/settings?section=branding" className="offacto-invoice-template-link">
                                {t('invoices.edit_template')}
                            </Link>
                        </div>
                        {companyProfile.incomplete ? (
                            <p className="offacto-invoice-hint">{t('invoices.company_profile_placeholder')}</p>
                        ) : null}
                        <div
                            className={`offacto-invoice-paper${isMinimalTemplate ? ' offacto-invoice-paper--minimal' : ''}`}
                            style={{ '--brand': brand }}
                        >
                            {isMinimalTemplate ? null : (
                                <div className="offacto-invoice-paper-brand" style={{ background: brand }} />
                            )}
                            <div className={isMinimalTemplate ? undefined : 'offacto-invoice-paper-inner'}>
                                <InvoiceDocumentPreview
                                    template={invoiceTemplate}
                                    number={invoice?.invoice_number || nextInvoiceNumber}
                                    date={issueDate}
                                    dueDate={form.data.due_date}
                                    offerNumber={invoice?.offer?.offer_number}
                                    documentType={previewDocumentType}
                                    intraEu={vatNotice.treatment === 'reverse_charge'}
                                    vatWording={vatNotice.wording}
                                    attachments={previewAttachments}
                                    showMollieLink={molliePaymentToggle && mollieConfigured}
                                    iban={activeCompany?.iban || ''}
                                    structuredReference={belgianStructuredReference(
                                        invoice?.invoice_number || nextInvoiceNumber,
                                        invoice?.id,
                                    )}
                                    from={companyProfile.from}
                                    legalLines={sellerLegalLines}
                                    fromVatNumber={companyProfile.vat}
                                    toVatNumber={selectedCustomer?.vat_number || ''}
                                    to={{
                                        name: selectedCustomer?.org_name || customerName(selectedCustomer),
                                        attn: selectedCustomer?.org_name
                                            ? [selectedCustomer?.first_name, selectedCustomer?.surname].filter(Boolean).join(' ')
                                            : '',
                                        address: selectedCustomer?.office_address,
                                        email: selectedCustomer?.email,
                                    }}
                                    scope={form.data.desc || form.data.intro}
                                    items={items}
                                    notes={form.data.notes}
                                    copyrightLabel={copyrightLabel}
                                    vatRate={effectiveVat}
                                    onVatRateChange={setDocumentVat}
                                    vatLocked={vatLocked}
                                    theme={activeCompany?.theme}
                                    logoUrl={activeCompany?.invoice_logo_url}
                                />
                            </div>
                            {!isMinimalTemplate && autoAttachments.length ? (
                                <div className="offacto-invoice-paper-att">
                                    {autoAttachments.map(([name]) => (
                                        <span key={name}>📎 {name}</span>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                    </aside>
                </div>
            </form>

            <SendInvoiceModal
                open={sendOpen}
                onClose={() => setSendOpen(false)}
                invoiceId={invoice?.id}
                documentNumber={invoice?.invoice_number || nextInvoiceNumber}
                defaultEmail={selectedCustomer?.email || ''}
                defaultMessage={invoice?.email_message || emailMessage}
                legalDocumentIds={selectedLegal}
                postbodeConfigured={postbodeConfigured}
                peppolConfigured={peppolConfigured}
                mollieConfigured={mollieConfigured && !isPaid}
                whatsappConfigured={whatsappConfigured}
                whatsappShareUrl={whatsappShareUrl || ''}
                onBeforeSend={isDraft ? (runSend) => saveThen(runSend) : undefined}
            />
            <SentInvoicePicker
                open={sourcePicker !== null}
                mode={sourcePicker || 'credit'}
                onClose={() => setSourcePicker(null)}
            />
            <InvoiceReminderModal
                open={reminderOpen}
                onClose={() => setReminderOpen(false)}
                invoiceId={invoice?.id}
                defaultEmail={selectedCustomer?.email || ''}
                defaultMessage={reminderDefault}
            />
            <ImportHoursModal
                open={importOpen}
                customerId={form.data.customer_id}
                onClose={() => setImportOpen(false)}
                onConfirm={addImportedHours}
            />
        </AuthenticatedLayout>
    );
}
