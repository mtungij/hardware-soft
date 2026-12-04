<?php

namespace App\Services;

use App\Models\AdditionalChargeType;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyWhatsAppSetting;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerPurchaseRequest;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\SalesInvoice;
use App\Models\Scopes\CompanyScope;
use App\Models\StockLocation;
use App\Models\User;
use App\Support\BranchAccess;
use App\Support\NumberFormatter;
use App\Support\QuotationTemplateRegistry;
use App\Support\UiText;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class B2bQuotationService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private ProductUnitConversionService $conversions,
        private InventoryService $inventory,
        private B2bDocumentPdfService $pdfs,
        private WhatsAppNotificationService $notifications,
        private B2bAuditService $audit,
    ) {}

    /** @param array<int, array<string, mixed>> $lines */
    public function createFromRequest(CustomerPurchaseRequest $request, User $staff, array $lines, string $documentType, mixed $validUntil, ?string $notes = null, ?string $terms = null, array $additionalCharges = [], ?string $quotationTemplateKey = null): Quotation
    {
        $this->authorizeStaff($staff, $request->company_id, $request->branch_id, 'customer_requests.create_quotation');
        if (! in_array($documentType, ['quotation', 'proforma'], true)) {
            throw ValidationException::withMessages(['document_type' => __('application.select_quotation_or_proforma_4b00ec9e')]);
        }

        return DB::transaction(function () use ($request, $staff, $lines, $documentType, $validUntil, $notes, $terms, $additionalCharges, $quotationTemplateKey): Quotation {
            $request = CustomerPurchaseRequest::withoutGlobalScope(CompanyScope::class)->with('items')->lockForUpdate()->findOrFail($request->id);
            if (! in_array($request->status, ['pending', 'under_review'], true)) {
                throw ValidationException::withMessages(['request' => __('application.only_pending_or_under_review_requests_can_be_quoted_c3c3878d')]);
            }
            $validUntil = CarbonImmutable::parse($validUntil)->startOfDay();
            if ($validUntil->isBefore(today())) {
                throw ValidationException::withMessages(['valid_until' => __('application.validity_date_cannot_be_in_the_past_6a780529')]);
            }
            $provided = collect($lines)->keyBy(fn ($line) => (int) ($line['request_item_id'] ?? 0));
            $prepared = [];
            $subtotal = $discount = $tax = 0.0;
            foreach ($request->items as $index => $requestItem) {
                $line = $provided->get($requestItem->id, []);
                $quantity = (float) ($line['quantity'] ?? $requestItem->transaction_quantity);
                $unitPrice = (float) ($line['unit_price'] ?? $requestItem->display_unit_price_snapshot);
                $discountPerUnit = (float) ($line['discount_per_unit'] ?? 0);
                $taxPerUnit = (float) ($line['tax_amount'] ?? 0);
                if ($quantity <= 0 || $unitPrice < 0 || $discountPerUnit < 0 || $discountPerUnit > $unitPrice || $taxPerUnit < 0) {
                    throw ValidationException::withMessages(["lines.{$index}" => __('application.quotation_quantity_price_discount_or_tax_is_invalid_df04d8bf')]);
                }
                if (abs($unitPrice - (float) $requestItem->display_unit_price_snapshot) > 0.001 && ! $staff->can('products.edit_selling_price')) {
                    throw new AuthorizationException(__('application.you_are_not_allowed_to_override_selling_prices_09c6fd21'));
                }
                if ($discountPerUnit > 0 && ! $staff->can('sales.discount')) {
                    throw new AuthorizationException(__('application.you_are_not_allowed_to_apply_discounts_814c29ee'));
                }
                $product = Product::withoutGlobalScope(CompanyScope::class)->with('unit')->where('company_id', $request->company_id)->where('status', 'active')->findOrFail($requestItem->product_id);
                $conversion = $this->conversions->resolveForSale($product, $requestItem->product_unit_conversion_id);
                $factor = $conversion ? (float) $requestItem->conversion_factor_snapshot : 1.0;
                $baseQuantity = round($quantity * $factor, 4);
                $gross = $quantity * $unitPrice;
                $lineDiscount = $quantity * $discountPerUnit;
                $lineTax = $quantity * $taxPerUnit;
                $lineTotal = $gross - $lineDiscount + $lineTax;
                $subtotal += $gross;
                $discount += $lineDiscount;
                $tax += $lineTax;
                $prepared[] = compact('requestItem', 'quantity', 'unitPrice', 'discountPerUnit', 'lineDiscount', 'lineTax', 'lineTotal', 'baseQuantity');
            }
            $prefix = $documentType === 'proforma' ? 'PRO' : 'QT';
            $type = $documentType === 'proforma' ? DocumentSequence::PROFORMA : DocumentSequence::QUOTATION;
            $preparedCharges = $this->prepareAdditionalCharges((int) $request->company_id, $staff, $additionalCharges);
            $chargeTotal = collect($preparedCharges)->sum('amount');
            $quotation = Quotation::withoutGlobalScope(CompanyScope::class)->create([
                'company_id' => $request->company_id, 'branch_id' => $request->branch_id,
                'customer_id' => $request->customer_id, 'customer_purchase_request_id' => $request->id,
                'created_by' => $staff->id, 'quotation_number' => $this->numbers->next($request->company_id, $type, $prefix),
                'quotation_template_key' => $documentType === 'quotation' ? QuotationTemplateRegistry::forNew((int) $request->company_id, $quotationTemplateKey) : null,
                'document_type' => $documentType, 'status' => 'draft', 'quotation_date' => today(),
                'source_type' => 'customer_request',
                'valid_until' => $validUntil, 'subtotal' => $subtotal, 'discount_amount' => $discount,
                'tax_amount' => $tax, 'additional_charge_amount' => $chargeTotal,
                'total_amount' => max(0, $subtotal - $discount + $tax + $chargeTotal),
                'notes' => $notes, 'terms' => $terms,
            ]);
            foreach ($prepared as $line) {
                $item = $line['requestItem'];
                $quotation->items()->create([
                    'company_id' => $request->company_id, 'product_id' => $item->product_id,
                    'base_unit_id' => $item->base_unit_id, 'transaction_unit_id' => $item->transaction_unit_id,
                    'product_unit_conversion_id' => $item->product_unit_conversion_id,
                    'product_name_snapshot' => $item->product_name_snapshot, 'sku_snapshot' => $item->sku_snapshot,
                    'base_unit_name_snapshot' => $item->base_unit_name_snapshot,
                    'transaction_unit_name_snapshot' => $item->transaction_unit_name_snapshot,
                    'transaction_quantity' => $line['quantity'], 'conversion_factor_snapshot' => $item->conversion_factor_snapshot,
                    'base_quantity' => $line['baseQuantity'], 'unit_price' => $line['unitPrice'],
                    'discount_per_unit' => $line['discountPerUnit'], 'discount_amount' => $line['lineDiscount'],
                    'tax_amount' => $line['lineTax'], 'line_total' => $line['lineTotal'],
                ]);
            }
            foreach ($preparedCharges as $charge) {
                $quotation->additionalCharges()->create($charge);
            }
            $request->update(['status' => 'quoted', 'reviewed_by' => $staff->id, 'reviewed_at' => now(), 'quoted_at' => now()]);
            $this->audit->record($request, 'purchase_request', 'reviewed', $staff);
            $this->audit->record($quotation, 'quotation', 'created', $staff);

            return $quotation->load(['items', 'additionalCharges', 'company', 'customer', 'branch', 'creator']);
        });
    }

    /** @param array<int, array<string, mixed>> $lines */
    public function createDirect(
        Customer $customer,
        User $staff,
        int $branchId,
        array $lines,
        string $documentType,
        mixed $validUntil,
        string $creationKey,
        ?string $notes = null,
        ?string $terms = null,
        array $additionalCharges = [],
        ?string $quotationTemplateKey = null,
    ): Quotation {
        $this->authorizeStaff($staff, (int) $customer->company_id, $branchId, 'quotations.create');
        $this->validateCustomerAndBranch($customer, $branchId);
        $this->validateDocumentType($documentType, $validUntil);
        if (! Str::isUuid($creationKey)) {
            throw ValidationException::withMessages(['creation_key' => __('application.a_valid_document_operation_key_is_required_e14901fd')]);
        }

        return DB::transaction(function () use ($customer, $staff, $branchId, $lines, $documentType, $validUntil, $creationKey, $notes, $terms, $additionalCharges, $quotationTemplateKey): Quotation {
            $existing = Quotation::withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $customer->company_id)
                ->where('creation_key', $creationKey)
                ->first();
            if ($existing) {
                return $existing->load(['items', 'additionalCharges', 'company', 'customer', 'branch', 'creator']);
            }

            $prepared = $this->prepareStaffLines((int) $customer->company_id, $staff, $lines);
            $preparedCharges = $this->prepareAdditionalCharges((int) $customer->company_id, $staff, $additionalCharges);
            $chargeTotal = collect($preparedCharges)->sum('amount');
            $prefix = $documentType === 'proforma' ? 'PRO' : 'QT';
            $type = $documentType === 'proforma' ? DocumentSequence::PROFORMA : DocumentSequence::QUOTATION;
            $quotation = Quotation::withoutGlobalScope(CompanyScope::class)->create([
                'company_id' => $customer->company_id,
                'branch_id' => $branchId,
                'customer_id' => $customer->id,
                'customer_purchase_request_id' => null,
                'created_by' => $staff->id,
                'quotation_number' => $this->numbers->next((int) $customer->company_id, $type, $prefix),
                'quotation_template_key' => $documentType === 'quotation' ? QuotationTemplateRegistry::forNew((int) $customer->company_id, $quotationTemplateKey) : null,
                'document_type' => $documentType,
                'source_type' => 'staff_created',
                'creation_key' => $creationKey,
                'status' => 'draft',
                'quotation_date' => today(),
                'valid_until' => CarbonImmutable::parse($validUntil)->startOfDay(),
                'subtotal' => collect($prepared)->sum('gross'),
                'discount_amount' => collect($prepared)->sum('lineDiscount'),
                'tax_amount' => collect($prepared)->sum('lineTax'),
                'additional_charge_amount' => $chargeTotal,
                'total_amount' => max(0, collect($prepared)->sum('lineTotal') + $chargeTotal),
                'notes' => $notes,
                'terms' => $terms,
            ]);

            foreach ($prepared as $line) {
                $quotation->items()->create($this->quotationItemPayload($line, (int) $customer->company_id));
            }
            foreach ($preparedCharges as $charge) {
                $quotation->additionalCharges()->create($charge);
            }

            $this->audit->record($quotation, 'quotation', 'created_by_staff', $staff, metadata: [
                'document_type' => $documentType,
                'source_type' => 'staff_created',
                'additional_charge_amount' => $chargeTotal,
            ]);

            return $quotation->load(['items', 'additionalCharges', 'company', 'customer', 'branch', 'creator']);
        });
    }

    public function send(Quotation $quotation, User $staff): Quotation
    {
        abort_if($quotation->isPos(), 404);
        $this->authorizeStaff($staff, $quotation->company_id, $quotation->branch_id, 'quotations.send');
        if (! in_array($quotation->status, ['draft', 'sent'], true)) {
            throw ValidationException::withMessages(['quotation' => __('application.only_draft_or_sent_quotations_can_be_sent_f7b0a748')]);
        }
        $language = $quotation->document_type === 'quotation'
            ? app(QuotationDocumentService::class)->locale($quotation)
            : app(WhatsAppLocalization::class)->language($quotation->company);
        $path = UiText::withLocale($language, fn () => $this->pdfs->quotation($quotation, $language));
        $quotation->update(['status' => 'sent', 'sent_at' => $quotation->sent_at ?: now(), 'pdf_path' => $path]);
        $this->audit->record($quotation, 'quotation', 'sent', $staff);
        $quotation->loadMissing(['company', 'customer']);
        $setting = CompanyWhatsAppSetting::withoutGlobalScope(CompanyScope::class)->where('company_id', $quotation->company_id)->first();
        if ($setting?->enabled && $setting->categoryEnabled('quotations') && filled($quotation->customer->phone)) {
            $localization = app(WhatsAppLocalization::class);
            $document = $localization->get($quotation->company, 'b2b.'.($quotation->document_type === 'proforma' ? 'proforma_document' : 'quotation_document'));
            $message = $quotation->document_type === 'quotation'
                ? app(QuotationWhatsAppMessage::class)->caption($quotation, $language)
                : implode("\n\n", [
                    $localization->get($quotation->company, 'b2b.hello', ['name' => $quotation->customer->name]),
                    $localization->get($quotation->company, 'b2b.quotation_ready', ['document' => $document, 'reference' => $quotation->quotation_number, 'company' => $quotation->company->company_name]),
                    $localization->get($quotation->company, 'b2b.total').': TZS '.NumberFormatter::money($quotation->total_amount)."\n".$localization->get($quotation->company, 'b2b.valid_until').': '.$localization->date($quotation->company, $quotation->valid_until),
                    $localization->get($quotation->company, 'b2b.pdf_attached'),
                    $localization->get($quotation->company, 'b2b.thanks'),
                ]);
            $this->notifications->afterCommit(fn (WhatsAppNotificationService $notifications) => $notifications->queuePhone(
                $quotation->company, $setting, $quotation->customer->phone, 'quotations', 'quotation_sent',
                'quotation:'.$quotation->id.':sent', $message, (int) $quotation->branch_id,
                ['quotation_id' => $quotation->id, 'quotation_locale' => $language], $path, 'file',
            ));
        }

        return $quotation->refresh();
    }

    public function accept(Quotation $quotation, CustomerAccount $account): Quotation
    {
        return $this->customerDecision($quotation, $account, true, null);
    }

    public function reject(Quotation $quotation, CustomerAccount $account, ?string $reason): Quotation
    {
        return $this->customerDecision($quotation, $account, false, $reason);
    }

    public function markAcceptedOffline(Quotation $quotation, User $staff, string $reason): Quotation
    {
        abort_if($quotation->isPos(), 404);
        $this->authorizeStaff($staff, (int) $quotation->company_id, (int) $quotation->branch_id, 'quotations.convert');
        if (blank(trim($reason))) {
            throw ValidationException::withMessages(['acceptance_reason' => __('application.record_how_the_customer_accepted_this_document_ee5c34b9')]);
        }

        return DB::transaction(function () use ($quotation, $staff, $reason): Quotation {
            $quotation = Quotation::withoutGlobalScope(CompanyScope::class)->with('purchaseRequest')->lockForUpdate()->findOrFail($quotation->id);
            if ($quotation->status === 'accepted') {
                return $quotation;
            }
            if ($quotation->status !== 'sent') {
                throw ValidationException::withMessages(['quotation' => __('application.only_a_sent_quotation_can_be_marked_accepted_47296f52')]);
            }
            if ($quotation->valid_until->isBefore(today())) {
                throw ValidationException::withMessages(['quotation' => __('application.this_quotation_has_expired_and_cannot_be_accepted_393ea492')]);
            }
            $quotation->update(['status' => 'accepted', 'accepted_at' => now(), 'rejected_at' => null, 'rejection_reason' => null]);
            $quotation->purchaseRequest?->update(['status' => 'accepted', 'accepted_at' => now(), 'rejected_at' => null]);
            $this->audit->record($quotation, 'quotation', 'accepted_offline', $staff, $reason, ['source' => 'staff_recorded']);

            return $quotation->refresh();
        });
    }

    /** @param array<int, array<string, mixed>> $payments */
    public function convertToSale(Quotation $quotation, User $staff, int $stockLocationId, array $payments): Sale
    {
        abort_if($quotation->isPos(), 404);
        $permission = $quotation->customer_purchase_request_id ? 'customer_requests.convert_to_sale' : 'quotations.convert';
        $this->authorizeStaff($staff, $quotation->company_id, $quotation->branch_id, $permission);

        $sale = DB::transaction(function () use ($quotation, $staff, $stockLocationId, $payments): Sale {
            $quotation = Quotation::withoutGlobalScope(CompanyScope::class)->with(['items', 'additionalCharges', 'purchaseRequest'])->lockForUpdate()->findOrFail($quotation->id);
            if ($quotation->converted_sale_id) {
                return Sale::withoutGlobalScope(CompanyScope::class)->findOrFail($quotation->converted_sale_id);
            }
            if ($quotation->status !== 'accepted') {
                throw ValidationException::withMessages(['quotation' => __('application.only_an_accepted_quotation_can_be_converted_to_sale_1de08f89')]);
            }
            $location = StockLocation::withoutGlobalScope(CompanyScope::class)->where('company_id', $quotation->company_id)
                ->where('branch_id', $quotation->branch_id)->findOrFail($stockLocationId);
            $shortages = collect($this->availability($quotation, $location->id))->where('shortage', '>', 0);
            if ($shortages->isNotEmpty()) {
                throw ValidationException::withMessages(['stock' => $shortages->map(fn (array $row): string => __('feedback.stock_availability', ['product' => $row['product'], 'required' => NumberFormatter::quantity($row['required']), 'available' => NumberFormatter::quantity($row['available']), 'shortage' => NumberFormatter::quantity($row['shortage'])]))->join("\n")]);
            }
            $cart = $quotation->items->map(fn ($item): array => [
                'product_id' => $item->product_id, 'stock_location_id' => $location->id,
                'quantity' => (float) $item->transaction_quantity,
                'product_unit_conversion_id' => $item->product_unit_conversion_id,
                'selling_unit_id' => $item->transaction_unit_id, 'sale_type' => 'retail',
                'approved_unit_price' => (float) $item->unit_price,
                'approved_conversion_factor' => (float) $item->conversion_factor_snapshot,
                'approved_base_quantity' => (float) $item->base_quantity,
                'discount_per_unit' => (float) $item->discount_per_unit,
                'tax_amount' => (float) $item->tax_amount / max(1, (float) $item->transaction_quantity),
            ])->all();
            $saleCharges = $quotation->additionalCharges->map(fn ($charge): array => [
                'quotation_additional_charge_id' => $charge->id,
                'additional_charge_type_id' => $charge->additional_charge_type_id,
                'charge_name_snapshot' => $charge->charge_name_snapshot,
                'description_snapshot' => $charge->description_snapshot,
                'amount' => (float) $charge->amount,
                'sort_order' => $charge->sort_order,
            ])->all();
            $sale = $this->inventory->completeSale(
                $cart, $payments, $quotation->customer_id, $location->id, $quotation->branch_id,
                $staff->id, 'Converted from '.$quotation->quotation_number, false, [],
                'quotation:'.$quotation->id.':converted', true, $saleCharges,
            );
            $quotation->update(['status' => 'converted', 'converted_sale_id' => $sale->id]);
            $quotation->purchaseRequest?->update(['status' => 'converted', 'sale_id' => $sale->id, 'converted_at' => now()]);
            $invoice = SalesInvoice::withoutGlobalScope(CompanyScope::class)->where('sale_id', $sale->id)->first();
            if (! $invoice) {
                $invoice = SalesInvoice::withoutGlobalScope(CompanyScope::class)->create([
                    'sale_id' => $sale->id, 'company_id' => $sale->company_id,
                    'customer_id' => $sale->customer_id, 'quotation_id' => $quotation->id,
                    'source_type' => 'quotation',
                    'invoice_number' => $this->numbers->next($sale->company_id, DocumentSequence::SALES_INVOICE, 'INV'),
                ]);
            }
            $this->audit->record($quotation, 'quotation', 'converted', $staff, metadata: ['sale_id' => $sale->id, 'additional_charge_amount' => (float) $quotation->additional_charge_amount]);

            return $sale;
        });

        $invoiceId = SalesInvoice::withoutGlobalScope(CompanyScope::class)->where('sale_id', $sale->id)->value('id');
        if ($invoiceId) {
            $this->generateAndSendInvoice((int) $invoiceId);
        }

        return $sale;
    }

    /** @param array<int, array<string, mixed>> $lines @param array<int, array<string, mixed>> $payments */
    public function createDirectSale(
        Customer $customer,
        User $staff,
        int $branchId,
        int $stockLocationId,
        array $lines,
        array $payments,
        string $idempotencyKey,
        ?string $notes = null,
        array $additionalCharges = [],
    ): Sale {
        $this->authorizeStaff($staff, (int) $customer->company_id, $branchId, 'sales.create', 'sales_scope');
        if (! $staff->can('invoices.send')) {
            throw new AuthorizationException(__('application.you_are_not_allowed_to_create_and_send_final_customer_invoices_83ba3b11'));
        }
        $this->validateCustomerAndBranch($customer, $branchId);
        if (! Str::isUuid($idempotencyKey)) {
            throw ValidationException::withMessages(['idempotency_key' => __('application.a_valid_sale_operation_key_is_required_9cf497e5')]);
        }

        $prepared = $this->prepareStaffLines((int) $customer->company_id, $staff, $lines);
        $preparedCharges = $this->prepareAdditionalCharges((int) $customer->company_id, $staff, $additionalCharges);
        $cart = collect($prepared)->map(fn (array $line): array => [
            'product_id' => $line['product']->id,
            'stock_location_id' => $stockLocationId,
            'quantity' => $line['quantity'],
            'product_unit_conversion_id' => $line['conversion']?->id,
            'selling_unit_id' => $line['transactionUnit']->id,
            'sale_type' => 'retail',
            'approved_unit_price' => $line['unitPrice'],
            'approved_conversion_factor' => $line['factor'],
            'approved_base_quantity' => $line['baseQuantity'],
            'discount_per_unit' => $line['discountPerUnit'],
            'tax_amount' => $line['taxPerUnit'],
        ])->all();

        $sale = DB::transaction(function () use ($customer, $staff, $branchId, $stockLocationId, $cart, $payments, $idempotencyKey, $notes, $preparedCharges): Sale {
            $sale = $this->inventory->completeSale(
                $cart,
                $payments,
                $customer->id,
                $stockLocationId,
                $branchId,
                $staff->id,
                $notes ?: 'Direct customer sale',
                false,
                [],
                $idempotencyKey,
                true,
                $preparedCharges,
            );
            $invoice = SalesInvoice::withoutGlobalScope(CompanyScope::class)->where('sale_id', $sale->id)->first();
            if (! $invoice) {
                $invoice = SalesInvoice::withoutGlobalScope(CompanyScope::class)->create([
                    'sale_id' => $sale->id,
                    'company_id' => $sale->company_id,
                    'customer_id' => $sale->customer_id,
                    'quotation_id' => null,
                    'source_type' => 'direct_sale',
                    'invoice_number' => $this->numbers->next($sale->company_id, DocumentSequence::SALES_INVOICE, 'INV'),
                ]);
                $this->audit->record($invoice, 'sales_invoice', 'generated_from_direct_sale', $staff, metadata: ['sale_id' => $sale->id]);
            }

            return $sale;
        });

        $invoiceId = SalesInvoice::withoutGlobalScope(CompanyScope::class)->where('sale_id', $sale->id)->value('id');
        if ($invoiceId) {
            $this->generateAndSendInvoice((int) $invoiceId);
        }

        return $sale;
    }

    public function availability(Quotation $quotation, int $stockLocationId): array
    {
        return $quotation->loadMissing('items')->items->map(function ($item) use ($quotation, $stockLocationId): array {
            $available = $this->inventory->getProductStock($item->product_id, $stockLocationId, $quotation->branch_id);

            return ['item_id' => $item->id, 'product' => $item->product_name_snapshot, 'required' => (float) $item->base_quantity,
                'available' => $available, 'shortage' => max(0, (float) $item->base_quantity - $available)];
        })->all();
    }

    private function customerDecision(Quotation $quotation, CustomerAccount $account, bool $accept, ?string $reason): Quotation
    {
        abort_if($quotation->isPos(), 404);
        $quotation = DB::transaction(function () use ($quotation, $account, $accept, $reason): Quotation {
            $quotation = Quotation::withoutGlobalScope(CompanyScope::class)->with(['purchaseRequest', 'customer'])->lockForUpdate()->findOrFail($quotation->id);
            if ((int) $quotation->company_id !== (int) $account->company_id || (int) $quotation->customer_id !== (int) $account->customer_id) {
                throw new AuthorizationException(__('application.this_quotation_does_not_belong_to_this_customer_account_c8cb96cd'));
            }
            $target = $accept ? 'accepted' : 'rejected';
            if ($quotation->status === $target) {
                return $quotation;
            }
            if ($quotation->status !== 'sent') {
                throw ValidationException::withMessages(['quotation' => __('application.only_a_sent_quotation_can_be_accepted_or_rejected_904d98d3')]);
            }
            if ($accept && $quotation->valid_until->isBefore(today())) {
                throw ValidationException::withMessages(['quotation' => __('application.this_quotation_has_expired_and_cannot_be_accepted_393ea492')]);
            }
            $quotation->update([
                'status' => $target, 'accepted_at' => $accept ? now() : null,
                'rejected_at' => $accept ? null : now(), 'rejection_reason' => $accept ? null : $reason,
            ]);
            $quotation->purchaseRequest?->update([
                'status' => $target, 'accepted_at' => $accept ? now() : null, 'rejected_at' => $accept ? null : now(),
            ]);
            $this->audit->record($quotation, 'quotation', $target, $account, $reason);

            return $quotation;
        });

        if ($accept) {
            $company = Company::query()->find($quotation->company_id);
            if ($company) {
                $localization = app(WhatsAppLocalization::class);
                $message = '*'.$localization->get($company, 'b2b.quotation_accepted_title')."*\n\n"
                    .$localization->get($company, 'b2b.customer').": {$quotation->customer->name}\n"
                    .$localization->get($company, 'b2b.quotation').": {$quotation->quotation_number}\n"
                    .$localization->get($company, 'b2b.amount').': TZS '.NumberFormatter::money($quotation->total_amount)."\n\n"
                    .$localization->get($company, 'b2b.accepted_note');
                $this->notifications->afterCommit(fn (WhatsAppNotificationService $notifications) => $notifications->queueForRecipients(
                    $company, 'quotation_acceptance', 'quotation_accepted', 'quotation:'.$quotation->id.':accepted',
                    $message, (int) $quotation->branch_id, metadata: ['quotation_id' => $quotation->id],
                ));
            }
        }

        return $quotation->refresh();
    }

    private function generateAndSendInvoice(int $invoiceId): void
    {
        try {
            $invoice = SalesInvoice::withoutGlobalScope(CompanyScope::class)->with(['company', 'customer', 'sale'])->findOrFail($invoiceId);
            $newlyGenerated = blank($invoice->pdf_path);
            $path = UiText::withLocale(app(WhatsAppLocalization::class)->language($invoice->company), fn () => $this->pdfs->invoice($invoice));
            $invoice->update(['pdf_path' => $path, 'generated_at' => $invoice->generated_at ?: now()]);
            if ($newlyGenerated) {
                $this->audit->record($invoice, 'sales_invoice', 'generated', metadata: ['sale_id' => $invoice->sale_id]);
            }
            $setting = CompanyWhatsAppSetting::withoutGlobalScope(CompanyScope::class)->where('company_id', $invoice->company_id)->first();
            if (! $setting?->enabled || ! $setting->categoryEnabled('customer_invoices') || blank($invoice->customer?->phone)) {
                return;
            }
            $sale = $invoice->sale;
            $localization = app(WhatsAppLocalization::class);
            $message = implode("\n\n", [
                $localization->get($invoice->company, 'b2b.hello', ['name' => $invoice->customer->name]),
                $localization->get($invoice->company, 'b2b.sale_complete', ['reference' => $invoice->invoice_number]),
                $localization->get($invoice->company, 'b2b.total').': TZS '.NumberFormatter::money($sale->total_amount)."\n"
                    .$localization->get($invoice->company, 'b2b.paid').': TZS '.NumberFormatter::money($sale->paid_amount)."\n"
                    .$localization->get($invoice->company, 'b2b.balance').': TZS '.NumberFormatter::money($sale->balance_amount),
                $localization->get($invoice->company, 'b2b.invoice_attached'),
                $localization->get($invoice->company, 'b2b.purchase_thanks', ['company' => $invoice->company->company_name]),
            ]);
            $this->notifications->queuePhone(
                $invoice->company, $setting, $invoice->customer->phone, 'customer_invoices', 'customer_sales_invoice',
                'sale:'.$sale->id.':invoice:customer', $message, (int) $sale->branch_id,
                ['sale_id' => $sale->id, 'invoice_id' => $invoice->id], $path, 'file',
            );
            if (! $invoice->sent_at) {
                $invoice->update(['sent_at' => now()]);
                $this->audit->record($invoice, 'sales_invoice', 'sent');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function prepareStaffLines(int $companyId, User $staff, array $lines): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => __('application.add_at_least_one_product_e2ed1f2c')]);
        }

        return collect($lines)->values()->map(function (array $line, int $index) use ($companyId, $staff): array {
            $product = Product::withoutGlobalScope(CompanyScope::class)->with('unit')->where('company_id', $companyId)->where('status', 'active')->find($line['product_id'] ?? null);
            if (! $product) {
                throw ValidationException::withMessages(["lines.{$index}.product_id" => __('application.select_an_active_product_belonging_to_this_company_60a8ed98')]);
            }
            $conversion = $this->conversions->resolveForSale($product, filled($line['product_unit_conversion_id'] ?? null) ? (int) $line['product_unit_conversion_id'] : null);
            $quantity = (float) ($line['quantity'] ?? 0);
            $authorizedPrice = $conversion ? $conversion->priceFor('retail') : (float) $product->selling_price;
            if ($authorizedPrice === null) {
                throw ValidationException::withMessages(["lines.{$index}.product_unit_conversion_id" => __('application.the_selected_selling_unit_has_no_retail_price_configured_854ad4a8')]);
            }
            $unitPrice = filled($line['unit_price'] ?? null) ? (float) $line['unit_price'] : $authorizedPrice;
            $discountPerUnit = (float) ($line['discount_per_unit'] ?? 0);
            $taxPerUnit = (float) ($line['tax_amount'] ?? 0);
            if ($quantity <= 0 || $unitPrice < 0 || $discountPerUnit < 0 || $discountPerUnit >= $unitPrice || $taxPerUnit < 0) {
                throw ValidationException::withMessages(["lines.{$index}" => __('application.quantity_price_discount_or_tax_is_invalid_d21a0101')]);
            }
            if (abs($unitPrice - $authorizedPrice) > 0.001 && ! $staff->can('products.edit_selling_price')) {
                throw new AuthorizationException(__('application.you_are_not_allowed_to_override_selling_prices_09c6fd21'));
            }
            if ($discountPerUnit > 0 && ! $staff->can('sales.discount')) {
                throw new AuthorizationException(__('application.you_are_not_allowed_to_apply_discounts_814c29ee'));
            }
            $factor = $conversion ? (float) $conversion->conversion_factor : 1.0;
            $baseQuantity = round($quantity * $factor, 4);
            $gross = $quantity * $unitPrice;
            $lineDiscount = $quantity * $discountPerUnit;
            $lineTax = $quantity * $taxPerUnit;
            $lineTotal = $gross - $lineDiscount + $lineTax;
            $transactionUnit = $conversion?->unit ?: $product->unit;

            return compact('product', 'conversion', 'transactionUnit', 'quantity', 'authorizedPrice', 'unitPrice', 'discountPerUnit', 'taxPerUnit', 'factor', 'baseQuantity', 'gross', 'lineDiscount', 'lineTax', 'lineTotal');
        })->all();
    }

    /** @param array<int, array<string, mixed>> $charges */
    private function prepareAdditionalCharges(int $companyId, User $staff, array $charges): array
    {
        $charges = collect($charges)->filter(fn (array $charge): bool => filled($charge['additional_charge_type_id'] ?? null) || filled($charge['amount'] ?? null))->values();
        if ($charges->isEmpty()) {
            return [];
        }
        if (! $staff->can('commercial_charges.apply')) {
            throw new AuthorizationException(__('application.you_are_not_allowed_to_apply_additional_commercial_charges_38af9093'));
        }

        return $charges->map(function (array $charge, int $index) use ($companyId): array {
            $type = AdditionalChargeType::withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->find($charge['additional_charge_type_id'] ?? null);
            if (! $type) {
                throw ValidationException::withMessages(["additional_charges.{$index}.additional_charge_type_id" => __('application.select_an_active_additional_charge_type_belonging_to_this_company_f0788a60')]);
            }
            $amount = (float) ($charge['amount'] ?? 0);
            if ($amount <= 0) {
                throw ValidationException::withMessages(["additional_charges.{$index}.amount" => __('application.additional_charge_amount_must_be_greater_than_zero_f0701614')]);
            }

            return [
                'company_id' => $companyId,
                'additional_charge_type_id' => $type->id,
                'charge_name_snapshot' => $type->name,
                'description_snapshot' => filled($charge['description'] ?? null) ? trim((string) $charge['description']) : $type->description,
                'amount' => $amount,
                'sort_order' => (int) ($charge['sort_order'] ?? $index),
            ];
        })->all();
    }

    private function quotationItemPayload(array $line, int $companyId): array
    {
        return [
            'company_id' => $companyId,
            'product_id' => $line['product']->id,
            'base_unit_id' => $line['product']->unit_id,
            'transaction_unit_id' => $line['transactionUnit']->id,
            'product_unit_conversion_id' => $line['conversion']?->id,
            'product_name_snapshot' => $line['product']->displayNameWithSize(),
            'sku_snapshot' => $line['product']->sku,
            'base_unit_name_snapshot' => $line['product']->unit?->name ?: 'Base Unit',
            'transaction_unit_name_snapshot' => $line['transactionUnit']->name,
            'transaction_quantity' => $line['quantity'],
            'conversion_factor_snapshot' => $line['factor'],
            'base_quantity' => $line['baseQuantity'],
            'unit_price' => $line['unitPrice'],
            'discount_per_unit' => $line['discountPerUnit'],
            'discount_amount' => $line['lineDiscount'],
            'tax_amount' => $line['lineTax'],
            'line_total' => $line['lineTotal'],
        ];
    }

    private function validateCustomerAndBranch(Customer $customer, int $branchId): void
    {
        if ($customer->status !== 'active') {
            throw ValidationException::withMessages(['customer_id' => __('application.select_an_active_customer_f3e25cb9')]);
        }
        $validBranch = Branch::withoutGlobalScope(CompanyScope::class)->where('company_id', $customer->company_id)->where('status', 'active')->whereKey($branchId)->exists();
        if (! $validBranch) {
            throw ValidationException::withMessages(['branch_id' => __('application.select_an_active_branch_belonging_to_this_company_38fce5cf')]);
        }
    }

    private function validateDocumentType(string $documentType, mixed $validUntil): void
    {
        if (! in_array($documentType, ['quotation', 'proforma'], true)) {
            throw ValidationException::withMessages(['document_type' => __('application.select_quotation_or_proforma_4b00ec9e')]);
        }
        if (CarbonImmutable::parse($validUntil)->startOfDay()->isBefore(today())) {
            throw ValidationException::withMessages(['valid_until' => __('application.validity_date_cannot_be_in_the_past_6a780529')]);
        }
    }

    private function authorizeStaff(User $staff, int $companyId, int $branchId, string $permission, string $scopeColumn = 'report_scope'): void
    {
        if ((int) $staff->company_id !== $companyId || ! $staff->can($permission)) {
            throw new AuthorizationException;
        }
        if (! BranchAccess::canAccessBranch($staff, $branchId)) {
            throw new AuthorizationException;
        }
    }
}
