<?php

namespace App\Services\Sms;

use App\Models\Quotation;
use App\Models\SmsNotification;
use App\Models\User;
use App\Services\B2bAuditService;
use App\Services\PosQuotationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class QuotationSmsDelivery
{
    public function __construct(
        private PosQuotationService $quotations,
        private SmsGatewayService $gateway,
        private SmsMessageFormatter $formatter,
        private B2bAuditService $audit,
    ) {}

    public function send(User $user, int $id, string $phone, string $mode, string $key, ?string $previewHash = null): SmsNotification
    {
        abort_unless($user->can('sms.send') && in_array($mode, ['detailed', 'summary'], true), 403);

        return DB::transaction(function () use ($user, $id, $phone, $mode, $key, $previewHash) {
            $quote = $this->quotations->find($user, $id, 'quotations.send', lock: true);
            $this->quotations->ensureOpen($quote);
            $setting = $this->gateway->requireSettings($quote->company_id);
            $preview = $this->formatter->saved($quote, $setting, $mode);
            if ($previewHash !== null && ! hash_equals($previewHash, hash('sha256', $preview['message']))) {
                throw ValidationException::withMessages(['sms_message' => __('sms.preview_changed')]);
            }

            $latest = $this->latest($user, $quote);
            if ($latest && in_array($latest->status, ['queued', 'sending'], true)) {
                return $latest;
            }

            $record = $this->gateway->queue($user, $quote->branch_id, $phone, $preview['message'], 'quotation', $key, $quote->id, $quote->customer_id);
            if ($record->wasRecentlyCreated) {
                $this->audit->record($quote, 'quotation', 'sms_queued', $user, metadata: ['sms_notification_id' => $record->id]);
            }

            return $record;
        });
    }

    public function latest(User $user, Quotation $quote): ?SmsNotification
    {
        return $this->gateway->visible($user)->where('related_model_type', 'quotation')
            ->where('related_model_id', $quote->id)->latest('id')->first();
    }
}
