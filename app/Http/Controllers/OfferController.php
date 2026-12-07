<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendOfferRequest;
use App\Http\Requests\StoreOfferRequest;
use App\Http\Requests\UpdateOfferRequest;
use App\Mail\OfferSent;
use App\Models\Company;
use App\Models\CompanyLegalDocument;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Offer;
use App\Models\OfferAttachment;
use App\Models\OfferBlock;
use App\Models\OfferItem;
use App\Models\Service;
use App\Models\SiteSetting;
use App\Models\Status;
use App\Services\NumberingSeriesService;
use App\Support\CompanyAccess;
use App\Services\PdfZipExportService;
use App\Support\CompanyIntegrations;
use App\Support\WhatsAppShare;
use App\Services\WhatsAppApiService;
use App\Support\OfferMessage;
use App\Services\Postbode\PostbodeApiException;
use App\Services\Postbode\PostbodeSendService;
use App\Support\OfferPresentation;
use App\Support\PublicStorage;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class OfferController extends Controller
{
    /**
     * Display a listing of the offers.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        // Build query with filters
        $query = Offer::where('company_id', $activeCompany->id)
            ->with(['customer', 'statusRelation', 'items.service']);

        // Search filter (customer name or offer number)
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('offer_number', 'like', "%{$search}%")
                  ->orWhereHas('customer', function($customerQuery) use ($search) {
                      $customerQuery->where('first_name', 'like', "%{$search}%")
                                    ->orWhere('surname', 'like', "%{$search}%")
                                    ->orWhere('org_name', 'like', "%{$search}%");
                  });
            });
        }

        // Date filter
        if ($request->filled('date_filter')) {
            $dateFilter = $request->date_filter;
            $now = now();
            
            switch ($dateFilter) {
                case 'current_year':
                    $query->whereYear('offer_date', $now->year);
                    break;
                case 'current_month':
                    $query->whereYear('offer_date', $now->year)
                          ->whereMonth('offer_date', $now->month);
                    break;
                case 'current_quarter':
                    $query->whereYear('offer_date', $now->year)
                          ->whereRaw('QUARTER(offer_date) = ?', [$now->quarter]);
                    break;
                case 'last_quarter':
                    $lastQuarter = $now->subQuarter();
                    $query->whereYear('offer_date', $lastQuarter->year)
                          ->whereRaw('QUARTER(offer_date) = ?', [$lastQuarter->quarter]);
                    break;
                case 'last_year':
                    $query->whereYear('offer_date', $now->year - 1);
                    break;
                default:
                    // Check if it's a specific year
                    if (is_numeric($dateFilter)) {
                        $query->whereYear('offer_date', (int)$dateFilter);
                    }
                    break;
            }
        }

        // Get all offers for stats calculation (without filters)
        $allOffers = Offer::where('company_id', $activeCompany->id)
            ->with(['statusRelation', 'items'])
            ->get();

        $stats = [
            'draft' => $this->sumOfferTotals($allOffers, ['draft']),
            'sent' => $this->sumOfferTotals($allOffers, ['sent', 'pending', 'open', 'viewed']),
            'accepted' => $this->sumOfferTotals($allOffers, ['accepted']),
            'declined' => $this->sumOfferTotals($allOffers, ['declined', 'rejected']),
        ];

        if ($request->filled('status_tab') && $request->status_tab !== 'all') {
            $tab = $request->status_tab;
            if ($tab === 'open') {
                $query->whereHas('statusRelation', fn ($q) => $this->whereStatusNames($q, ['draft', 'sent', 'pending', 'open', 'viewed']));
            } elseif ($tab === 'accepted') {
                $query->whereHas('statusRelation', fn ($q) => $this->whereStatusNames($q, ['accepted']));
            }
        }

        $statuses = Status::forTable('offers')->pluck('name', 'id');

        // Paginate results
        $offers = $query->latest()->paginate(15)->withQueryString();
        $invoiceByOffer = Invoice::query()
            ->whereIn('offer_id', $offers->getCollection()->pluck('id'))
            ->orderByDesc('id')
            ->get(['id', 'offer_id'])
            ->unique('offer_id')
            ->keyBy('offer_id');
        $offers->getCollection()->transform(function (Offer $offer) use ($invoiceByOffer) {
            $offer->setAttribute('public_url', $offer->publicUrl());
            $offer->setAttribute('from_briefing', filled($offer->briefing_response_id));
            $offer->setAttribute('converted_invoice_id', $invoiceByOffer->get($offer->id)?->id);

            return OfferPresentation::forStaffList($offer);
        });

        return Inertia::render('Offers/Index', [
            'offers' => $offers,
            'statuses' => $statuses,
            'stats' => $stats,
            'filters' => [
                'search' => $request->search,
                'status_tab' => $request->get('status_tab', 'all'),
            ],
        ]);
    }

    /**
     * Show the form for creating a new offer.
     * Nothing is stored and no quote number is taken until the user saves.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        if ($deny = CompanyAccess::denyCreate($user, $activeCompany, 'offers', 'offers.create')) {
            return $deny;
        }

        return $this->renderQuoteEditor($activeCompany, $user, null);
    }

    /**
     * Store a newly created offer in storage.
     */
    public function store(StoreOfferRequest $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'No active company found.',
                    'errors' => ['company' => ['Please select a company first.']],
                ], 422);
            }
            return redirect()->back()->with('error', 'No active company found.');
        }

        if ($deny = CompanyAccess::denyCreate($user, $activeCompany, 'offers', 'offers.create')) {
            return $deny;
        }

        $validated = $request->validated();
        if ($request->boolean('from_builder') && ! $this->builderHasContent($validated)) {
            return back()->withErrors([
                'customer_id' => __('offers.save_need_content'),
            ])->withInput();
        }

        DB::beginTransaction();
        try {
            // Generate offer number
            $offerNumber = $this->generateOfferNumber($activeCompany->id);

            // Create offer
            $offer = Offer::create([
                'company_id' => $activeCompany->id,
                'customer_id' => $validated['customer_id'] ?? null,
                'offer_number' => $offerNumber,
                'offer_date' => $request->validated()['offer_date'] ?? now(),
                'valid_until' => $request->validated()['valid_until'] ?? null,
                'intro' => $request->validated()['intro'] ?? null,
                'desc' => $request->validated()['desc'] ?? null,
                'notes' => $request->validated()['notes'] ?? null,
                'payment_terms' => $request->validated()['payment_terms'] ?? null,
                'vat_rate' => $validated['vat_rate'] ?? null,
                'quote_template' => $validated['quote_template'] ?? 'modern',
                'require_nda_before_open' => $request->boolean('require_nda_before_open'),
                'mollie_deposit_enabled' => $request->boolean('mollie_deposit_enabled'),
                'on_acceptance_invoice' => $validated['on_acceptance_invoice'] ?? 'draft',
                'email_message' => $validated['email_message'] ?? null,
                'status' => $validated['status'],
            ]);

            // Create offer items
            foreach ($validated['items'] ?? [] as $itemData) {
                $item = new OfferItem([
                    'service_id' => $itemData['service_id'],
                    'description' => $itemData['description'] ?? null,
                    'quantity' => $itemData['quantity'],
                    'price' => $itemData['price'],
                ]);
                $item->calculateTotal();
                $offer->items()->save($item);
            }

            foreach ($validated['blocks'] ?? [] as $index => $block) {
                OfferBlock::create([
                    'offer_id' => $offer->id,
                    'type' => $block['type'],
                    'sort_order' => $block['sort_order'] ?? $index,
                    'content' => $block['content'] ?? [],
                ]);
            }

            DB::commit();

            $offer->load(['customer', 'statusRelation', 'items.service']);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Offer created successfully.',
                    'data' => $offer,
                ], 201);
            }

            if ($request->boolean('from_builder')) {
                return redirect()->route('offers.edit', $offer)->with('status', 'offer-created');
            }

            return redirect()->route('offers.index')->with('status', 'offer-created');
        } catch (\Exception $e) {
            DB::rollBack();
            
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Failed to create offer.',
                    'errors' => ['general' => [$e->getMessage()]],
                ], 500);
            }
            
            return redirect()->back()->with('error', 'Failed to create offer: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified offer.
     */
    public function show(Request $request, $offer): Response|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany->id)
            ->with(['customer', 'statusRelation', 'items.service', 'company.companySetting', 'attachments'])
            ->firstOrFail();
        $offer->setAttribute('converted_invoice_id', $offer->invoices()->latest('id')->value('id'));

        return Inertia::render('Offers/Show', [
            'offer' => OfferPresentation::forStaffDetail($offer),
            'postbodeConfigured' => CompanyIntegrations::postbodeConfigured($activeCompany),
            'whatsappConfigured' => CompanyIntegrations::whatsappConfigured($activeCompany, $user),
            'whatsappShareUrl' => WhatsAppShare::shareUrlForOffer($offer) ?? '',
            'publicQuoteUrl' => $offer->publicUrl(),
        ]);
    }

    public function downloadVoiceNote(Request $request, $offer): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $activeCompany = $request->user()?->activeCompany();
        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany?->id)
            ->firstOrFail();

        if (! filled($offer->voice_note_path)) {
            abort(404);
        }

        if (! Storage::disk('public')->exists($offer->voice_note_path)) {
            abort(404);
        }

        $filename = 'voice-note-'.($offer->offer_number ?: $offer->id).'.'.pathinfo($offer->voice_note_path, PATHINFO_EXTENSION);

        return Storage::disk('public')->download($offer->voice_note_path, $filename);
    }

    public function sendPostbode(Request $request, $offer, PostbodeSendService $postbode): RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user?->activeCompany();
        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany?->id)
            ->firstOrFail();

        if ($deny = CompanyAccess::denySend($user, $activeCompany, 'offers.send')) {
            return $deny;
        }

        $request->validate([
            'registered' => ['nullable', 'boolean'],
        ]);

        $settings = CompanyIntegrations::settings($activeCompany);
        if (! $settings || ! CompanyIntegrations::postbodeConfigured($activeCompany)) {
            return back()->with('error', 'Postbode is not configured for this workspace. Add your API token under Profile → Integrations.');
        }

        try {
            $result = $postbode->sendOffer(
                $offer,
                $settings,
                $request->has('registered') ? $request->boolean('registered') : null,
            );

            $offer->update([
                'postbode_sent_at' => now(),
                'postbode_postal_uuid' => $result['uuid'],
                'postbode_status' => $result['status'],
            ]);

            return back()->with('status', 'postbode-sent');
        } catch (PostbodeApiException $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    /**
     * Show the form for editing the specified offer.
     */
    public function edit(Request $request, $offer): Response|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany->id)
            ->with(['items.service', 'customer', 'statusRelation', 'company.companySetting', 'briefingResponse.briefing', 'attachments', 'blocks'])
            ->firstOrFail();

        return $this->renderQuoteEditor($activeCompany, $user, $offer);
    }

    private function renderQuoteEditor(Company $activeCompany, $user, ?Offer $offer): Response
    {
        $customers = Customer::where('company_id', $activeCompany->id)
            ->orderBy('first_name')
            ->get()
            ->mapWithKeys(function ($customer) {
                return [$customer->id => $customer->first_name . ' ' . $customer->surname . ($customer->org_name ? ' (' . $customer->org_name . ')' : '')];
            });

        $services = Service::where('company_id', $activeCompany->id)
            ->orderBy('name')
            ->get();

        $statuses = Status::forTable('offers')->pluck('name', 'id');
        $defaultStatus = Status::where('for', 'offers')->where('name', 'Draft')->first()
            ?? Status::forTable('offers')->first();

        $servicesData = $services->map(function ($service) {
            return [
                'id' => $service->id,
                'name' => $service->name,
                'description' => $service->description ?? '',
                'price' => (float) $service->price,
                'unit' => $service->unit ?? '',
                'billing_mode' => $service->billing_mode ?? 'fixed',
            ];
        })->values();

        $existingItems = $offer
            ? $offer->items->map(function ($item, $index) {
                return [
                    'id' => $index,
                    'service_id' => $item->service_id,
                    'service_name' => $item->service->name ?? 'N/A',
                    'description' => $item->description ?? '',
                    'kind' => $item->service_id ? 'product' : ((float) $item->price === 0.0 && (float) $item->quantity === 0.0 ? 'text' : 'custom'),
                    'quantity' => $item->quantity,
                    'price' => (float) $item->price,
                    'total' => (float) $item->total,
                    'billing_mode' => $item->service->billing_mode ?? 'fixed',
                    'unit' => $item->service->unit ?? '',
                ];
            })->values()
            : collect();

        return Inertia::render('Offers/Create', [
            'offer' => $offer ? OfferPresentation::forStaffDetail($offer) : null,
            'customers' => $customers,
            'services' => $services,
            'statuses' => $statuses,
            'defaultStatusId' => $offer?->status ?: $defaultStatus?->id,
            'servicesData' => $servicesData,
            'existingItems' => $existingItems,
            'vatRate' => SiteSetting::getInteger('default_vat_rate', 21),
            'nextOfferNumber' => $offer?->offer_number ?: app(NumberingSeriesService::class)->previewForCompany($activeCompany->id, 'offers'),
            'customersData' => Customer::where('company_id', $activeCompany->id)
                ->with('country:id,code')
                ->get(['id', 'first_name', 'surname', 'org_name', 'office_address', 'email', 'vat_number', 'country_id'])
                ->map(fn (Customer $customer) => [
                    'id' => $customer->id,
                    'first_name' => $customer->first_name,
                    'surname' => $customer->surname,
                    'org_name' => $customer->org_name,
                    'office_address' => $customer->office_address,
                    'email' => $customer->email,
                    'vat_number' => $customer->vat_number,
                    'country_code' => $customer->country?->code,
                ])
                ->values(),
            'legalDocuments' => $activeCompany->legalDocuments()->latest()->get(),
            'publicQuoteUrl' => $offer?->publicUrl(),
            'postbodeConfigured' => CompanyIntegrations::postbodeConfigured($activeCompany),
            'whatsappConfigured' => CompanyIntegrations::whatsappConfigured($activeCompany, $user),
            'whatsappShareUrl' => $offer ? (WhatsAppShare::shareUrlForOffer($offer) ?? '') : '',
        ]);
    }

    /**
     * Update the specified offer in storage.
     */
    public function update(UpdateOfferRequest $request, $offer): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'No active company found.',
                    'errors' => ['company' => ['Please select a company first.']],
                ], 422);
            }
            return redirect()->back()->with('error', 'No active company found.');
        }

        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany->id)
            ->first();

        if (!$offer) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Offer not found or access denied.',
                    'errors' => ['offer' => ['You do not have access to this offer.']],
                ], 403);
            }
            return redirect()->back()->with('error', 'Offer not found or access denied.');
        }

        DB::beginTransaction();
        try {
            // Update offer
            $offer->update([
                'customer_id' => $request->validated()['customer_id'] ?? null,
                'offer_date' => $request->validated()['offer_date'] ?? $offer->offer_date,
                'valid_until' => $request->validated()['valid_until'] ?? null,
                'intro' => $request->validated()['intro'] ?? null,
                'desc' => $request->validated()['desc'] ?? null,
                'notes' => $request->validated()['notes'] ?? null,
                'payment_terms' => $request->validated()['payment_terms'] ?? null,
                'vat_rate' => array_key_exists('vat_rate', $request->validated())
                    ? $request->validated()['vat_rate']
                    : $offer->vat_rate,
                'quote_template' => $request->validated()['quote_template'] ?? $offer->quote_template,
                'require_nda_before_open' => $request->has('require_nda_before_open')
                    ? $request->boolean('require_nda_before_open')
                    : $offer->require_nda_before_open,
                'mollie_deposit_enabled' => $request->has('mollie_deposit_enabled')
                    ? $request->boolean('mollie_deposit_enabled')
                    : $offer->mollie_deposit_enabled,
                'on_acceptance_invoice' => $request->validated()['on_acceptance_invoice'] ?? $offer->on_acceptance_invoice,
                'email_message' => $request->validated()['email_message'] ?? $offer->email_message,
                'status' => $request->validated()['status'],
            ]);

            $offer->items()->delete();

            foreach ($request->validated()['items'] ?? [] as $itemData) {
                $item = new OfferItem([
                    'service_id' => $itemData['service_id'],
                    'description' => $itemData['description'] ?? null,
                    'quantity' => $itemData['quantity'],
                    'price' => $itemData['price'],
                ]);
                $item->calculateTotal();
                $offer->items()->save($item);
            }

            DB::commit();

            $offer->load(['customer', 'statusRelation', 'items.service']);

            if ($request->boolean('autosave')) {
                return back();
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Offer updated successfully.',
                    'data' => $offer,
                ]);
            }

            return redirect()->route('offers.index')->with('status', 'offer-updated');
        } catch (\Exception $e) {
            DB::rollBack();
            
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Failed to update offer.',
                    'errors' => ['general' => [$e->getMessage()]],
                ], 500);
            }
            
            return redirect()->back()->with('error', 'Failed to update offer: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified offer from storage.
     */
    public function destroy(Request $request, $offer): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'No active company found.',
                    'errors' => ['company' => ['Please select a company first.']],
                ], 422);
            }
            return redirect()->back()->with('error', 'No active company found.');
        }

        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany->id)
            ->first();

        if (!$offer) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Offer not found or access denied.',
                    'errors' => ['offer' => ['You do not have access to this offer.']],
                ], 403);
            }
            return redirect()->back()->with('error', 'Offer not found or access denied.');
        }

        $offer->delete(); // Soft delete

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Offer deleted successfully.',
            ]);
        }

        return redirect()->route('offers.index')->with('status', 'offer-deleted');
    }

    /**
     * Send the offer via email.
     */
    public function send(SendOfferRequest $request, $offer, PostbodeSendService $postbode): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'No active company found.',
                    'errors' => ['company' => ['Please select a company first.']],
                ], 422);
            }
            return redirect()->back()->with('error', 'No active company found.');
        }

        if ($deny = CompanyAccess::denySend($user, $activeCompany, 'offers.send')) {
            return $deny;
        }

        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany->id)
            ->with(['customer', 'items.service', 'company', 'attachments'])
            ->first();

        if (!$offer) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Offer not found or access denied.',
                    'errors' => ['offer' => ['You do not have access to this offer.']],
                ], 403);
            }
            return redirect()->back()->with('error', 'Offer not found or access denied.');
        }

        try {
            if (! $offer->customer_id) {
                return redirect()->back()->with('error', 'Select a customer before sending.');
            }

            $channels = $request->validated()['channels'];
            $offer->loadMissing(['customer', 'items.service', 'company.companySetting', 'attachments']);
            if (! $offer->share_token) {
                $offer->update(['share_token' => \Illuminate\Support\Str::random(40)]);
                $offer->refresh();
            }
            $sentStatus = Status::where('for', 'offers')->where('name', 'Sent')->first();
            if ($sentStatus) {
                $offer->update(['status' => $sentStatus->id]);
            }

            if (in_array('email', $channels, true)) {
                $rawMessage = $request->validated()['message'] ?? $offer->email_message ?? '';
                $body = OfferMessage::merge($rawMessage, $offer);

                $legalIds = $request->validated()['legal_document_ids'] ?? null;
                $legalQuery = CompanyLegalDocument::where('company_id', $activeCompany->id);
                $legalDocs = $legalIds === null
                    ? \App\Support\CompanyLegalDocuments::defaultsForQuote($legalQuery, $offer->customer, $offer->id)
                    : $legalQuery->whereIn('id', $legalIds)->get();

                $recipients = array_values(array_unique($request->validated()['emails'] ?? []));

                Mail::to($recipients)->send(
                    new OfferSent($offer, $body, $legalDocs->all())
                );
                foreach ($recipients as $recipientEmail) {
                    \App\Support\CommunicationDeliveryLogger::emailSent('offer_sent', $recipientEmail, $activeCompany->id);
                }
            }

            if (in_array('postbode', $channels, true)) {
                $settings = CompanyIntegrations::settings($activeCompany);
                if (! $settings || ! CompanyIntegrations::postbodeConfigured($activeCompany)) {
                    return redirect()->back()->with('error', 'Postbode is not configured for this workspace.');
                }

                $result = $postbode->sendOffer(
                    $offer,
                    $settings,
                    $request->has('registered') ? $request->boolean('registered') : null,
                );

                $offer->update([
                    'postbode_sent_at' => now(),
                    'postbode_postal_uuid' => $result['uuid'],
                    'postbode_status' => $result['status'],
                ]);
            }

            if (in_array('whatsapp', $channels, true)) {
                if (! CompanyIntegrations::whatsappAvailable($user, $activeCompany)) {
                    return redirect()->back()->with('error', 'WhatsApp is not enabled or configured for this company.');
                }

                $shareText = WhatsAppShare::offerShareText($offer);
                $whatsappApi = app(WhatsAppApiService::class);
                if ($whatsappApi->canSend($activeCompany) && filled($offer->customer?->phone) && $shareText) {
                    $whatsappApi->sendText($activeCompany, $offer->customer->phone, $shareText);
                }
            }

            $emailed = in_array('email', $channels, true);
            $postbodeSent = in_array('postbode', $channels, true);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Offer sent successfully.',
                ]);
            }

            if ($postbodeSent && ! $emailed) {
                return redirect()->back()->with('status', 'postbode-sent');
            }

            return redirect()->back()->with('status', 'offer-sent');
        } catch (PostbodeApiException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['postbode' => [$e->getMessage()]],
                ], 422);
            }

            return redirect()->back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Failed to send offer.',
                    'errors' => ['email' => [$e->getMessage()]],
                ], 500);
            }

            return redirect()->back()->with('error', 'Failed to send offer: ' . $e->getMessage());
        }
    }

    public function syncBlocks(Request $request, $offer): RedirectResponse
    {
        $activeCompany = $request->user()?->activeCompany();
        $offer = Offer::where('id', $offer)->where('company_id', $activeCompany?->id)->firstOrFail();

        $validated = $request->validate([
            'blocks' => ['array'],
            'blocks.*.type' => ['required', 'in:text,image,video,table,sign,voice,attachments'],
            'blocks.*.content' => ['nullable', 'array'],
            'blocks.*.sort_order' => ['nullable', 'integer'],
        ]);

        $offer->blocks()->delete();
        foreach ($validated['blocks'] ?? [] as $index => $block) {
            OfferBlock::create([
                'offer_id' => $offer->id,
                'type' => $block['type'],
                'sort_order' => $block['sort_order'] ?? $index,
                'content' => $block['content'] ?? [],
            ]);
        }

        return back()->with('status', 'blocks-updated');
    }

    public function uploadBlockImage(Request $request, $offer): JsonResponse
    {
        $activeCompany = $request->user()?->activeCompany();
        $offer = Offer::where('id', $offer)->where('company_id', $activeCompany?->id)->firstOrFail();

        $validated = $request->validate([
            'file' => ['required', 'image', 'max:5120'],
        ]);

        $path = $validated['file']->store('offer-blocks/'.$offer->id, 'public');

        return response()->json([
            'path' => $path,
            'url' => PublicStorage::url($path),
        ]);
    }

    public function uploadBlockDocument(Request $request, $offer): JsonResponse
    {
        $activeCompany = $request->user()?->activeCompany();
        $offer = Offer::where('id', $offer)->where('company_id', $activeCompany?->id)->firstOrFail();

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,txt', 'max:10240'],
        ]);

        $path = $validated['file']->store('offer-blocks/'.$offer->id, 'public');

        return response()->json([
            'path' => $path,
            'url' => PublicStorage::url($path),
            'original_name' => $validated['file']->getClientOriginalName(),
        ]);
    }

    public function storeAttachment(Request $request, $offer): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();
        if (! $activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        $offer = Offer::where('id', $offer)->where('company_id', $activeCompany->id)->firstOrFail();

        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,doc,docx,txt', 'max:10240'],
        ]);

        $path = $validated['file']->store('offer-attachments/'.$offer->id, 'public');

        $attachment = OfferAttachment::create([
            'offer_id' => $offer->id,
            'file_path' => $path,
            'original_name' => $validated['file']->getClientOriginalName(),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $attachment->id,
                'file_path' => $attachment->file_path,
                'original_name' => $attachment->original_name,
            ]);
        }

        return back()->with('status', 'attachment-uploaded');
    }

    public function destroyAttachment(Request $request, $offer, OfferAttachment $attachment): RedirectResponse|JsonResponse
    {
        $activeCompany = $request->user()?->activeCompany();
        $offer = Offer::where('id', $offer)->where('company_id', $activeCompany?->id)->firstOrFail();

        if ($attachment->offer_id !== $offer->id) {
            abort(404);
        }

        Storage::disk('public')->delete($attachment->file_path);
        $attachment->delete();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return back()->with('status', 'attachment-deleted');
    }

    public function exportZip(Request $request, PdfZipExportService $zipExport): StreamedResponse|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (! $activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        $query = Offer::where('company_id', $activeCompany->id)
            ->with(['customer', 'items.service', 'company.companySetting', 'statusRelation']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('offer_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($customerQuery) use ($search) {
                        $customerQuery->where('first_name', 'like', "%{$search}%")
                            ->orWhere('surname', 'like', "%{$search}%")
                            ->orWhere('org_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_filter')) {
            $this->applyOfferDateFilter($query, $request->date_filter);
        }

        $offers = $query->latest()->get()->filter(function (Offer $offer) {
            $status = strtolower((string) $offer->statusRelation?->name);

            return in_array($status, ['sent', 'accepted', 'invoiced'], true);
        })->values();

        if ($offers->isEmpty()) {
            return redirect()->route('offers.index')->with('error', 'No quotations to export.');
        }

        return $zipExport->download(
            $offers,
            fn (Offer $offer) => $this->offerPdfDocument($offer),
            fn (Offer $offer) => 'quotation-'.($offer->offer_number ?? $offer->id).'.pdf',
            'quotations-'.now()->format('Y-m-d').'.zip'
        );
    }

    public function preview(Request $request, $offer): HttpResponse|RedirectResponse
    {
        return $this->offerPdf($request, $offer, 'preview');
    }

    public function download(Request $request, $offer): HttpResponse|RedirectResponse
    {
        return $this->offerPdf($request, $offer, 'download');
    }

    private function offerPdf(Request $request, $offer, string $mode): HttpResponse|RedirectResponse
    {
        $user = $request->user();
        $activeCompany = $user->activeCompany();

        if (!$activeCompany) {
            return redirect()->route('companies.index')->with('error', 'Select or create a company first.');
        }

        $offer = Offer::where('id', $offer)
            ->where('company_id', $activeCompany->id)
            ->with(['customer', 'items.service', 'company.companySetting', 'statusRelation', 'blocks'])
            ->firstOrFail();

        $status = strtolower((string) $offer->statusRelation?->name);
        if (! in_array($status, ['sent', 'accepted', 'invoiced'], true)) {
            abort(403, 'The PDF is available after the offer is sent.');
        }

        $pdf = $this->offerPdfDocument($offer);
        $filename = 'quotation-'.($offer->offer_number ?? $offer->id).'.pdf';

        return $mode === 'preview'
            ? $pdf->stream($filename)
            : $pdf->download($filename);
    }

    private function offerPdfDocument(Offer $offer): \Barryvdh\DomPDF\PDF
    {
        $offer->loadMissing(['customer', 'items.service', 'company.companySetting']);

        $pdf = \App\Support\CompanyDocumentTemplate::offerPdf($offer->company);

        return Pdf::loadView($pdf['view'], [
            'offer' => $offer,
            'vatRate' => SiteSetting::getInteger('default_vat_rate', 21),
            'layout' => $pdf['layout'],
        ])->setPaper('a4');
    }

    private function applyOfferDateFilter($query, string $dateFilter): void
    {
        $now = now();

        switch ($dateFilter) {
            case 'current_year':
                $query->whereYear('offer_date', $now->year);
                break;
            case 'current_month':
                $query->whereYear('offer_date', $now->year)
                    ->whereMonth('offer_date', $now->month);
                break;
            case 'current_quarter':
                $query->whereYear('offer_date', $now->year)
                    ->whereRaw('QUARTER(offer_date) = ?', [$now->quarter]);
                break;
            case 'last_quarter':
                $lastQuarter = $now->copy()->subQuarter();
                $query->whereYear('offer_date', $lastQuarter->year)
                    ->whereRaw('QUARTER(offer_date) = ?', [$lastQuarter->quarter]);
                break;
            case 'last_year':
                $query->whereYear('offer_date', $now->year - 1);
                break;
            default:
                if (is_numeric($dateFilter)) {
                    $query->whereYear('offer_date', (int) $dateFilter);
                }
                break;
        }
    }

    /**
     * Generate offer number automatically.
     */
    private function generateOfferNumber(int $companyId): string
    {
        return app(NumberingSeriesService::class)->nextForCompany($companyId, 'offers');
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function builderHasContent(array $validated): bool
    {
        if (filled($validated['customer_id'] ?? null)) {
            return true;
        }
        if (count($validated['items'] ?? []) > 0) {
            return true;
        }
        if (filled($validated['intro'] ?? null) || filled($validated['desc'] ?? null)) {
            return true;
        }

        foreach ($validated['blocks'] ?? [] as $block) {
            $content = is_array($block['content'] ?? null) ? $block['content'] : [];
            $type = $block['type'] ?? '';
            $text = match ($type) {
                'text' => trim(($content['heading'] ?? '').' '.($content['body'] ?? '').' '.($content['text'] ?? '')),
                'video' => trim((string) ($content['url'] ?? '')),
                'image', 'attachments' => trim((string) (($content['url'] ?? '').($content['path'] ?? '').($content['original_name'] ?? ''))),
                'sign' => trim((string) ($content['signer_name'] ?? '')),
                default => '',
            };
            if ($text !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Offer>  $offers
     */
    private function sumOfferTotals($offers, array $names): float
    {
        $names = array_map('strtolower', $names);

        return (float) $offers->filter(function ($offer) use ($names) {
            $name = strtolower((string) $offer->statusRelation?->name);
            if ($name === 'viewed' && in_array('sent', $names, true)) {
                return true;
            }

            return in_array($name, $names, true);
        })->sum('total');
    }

    private function whereStatusNames($query, array $names): void
    {
        $query->where(function ($q) use ($names) {
            foreach ($names as $name) {
                $q->orWhereRaw('LOWER(name) = ?', [strtolower($name)]);
            }
        });
    }
}
