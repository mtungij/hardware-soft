<?php

namespace App\Services;

use App\Models\CompanyWhatsAppSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PosQuotationDelivery
{
    public function __construct(
        private PosQuotationService $quotations,
        private WhatsAppNotificationService $outbox,
        private B2bDocumentPdfService $pdfs,
        private QuotationDocumentService $documents,
        private QuotationWhatsAppMessage $messages,
        private B2bAuditService $audit,
    ) {}

    public function send(User $user, int $id, string $format, string $key): string
    {
        abort_unless(Str::isUuid($key), 403);
        $quote = $this->quotations->find($user, $id, 'quotations.send');
        $quote->load(['whatsappText', 'whatsappPdf']);
        $this->quotations->ensureOpen($quote);
        if ($quote->delivery_key === $key || in_array($quote->whatsappStatus(), ['pending', 'sending'], true)) {
            return $quote->whatsappStatus();
        }

        $setting = CompanyWhatsAppSetting::withoutGlobalScopes()->where('company_id', $quote->company_id)->first();
        $this->validateSetting($setting);
        $retry = $format === 'retry';
        if ($retry) {
            $text = $quote->whatsappText && $quote->whatsappText->status !== 'sent';
            $pdf = $quote->whatsappPdf && $quote->whatsappPdf->status !== 'sent';
        } else {
            if (! in_array($format, ['text', 'pdf', 'both'], true)) {
                throw ValidationException::withMessages(['quote_format' => __('pos_quotations.invalid_format')]);
            }
            $text = $format !== 'pdf';
            $pdf = $format !== 'text';
        }
        if (! $text && ! $pdf) {
            return $quote->whatsappStatus();
        }
        if ($pdf && ! config('gowa.quotation_documents')) {
            throw ValidationException::withMessages(['quote_format' => __('pos_quotations.pdf_unsupported')]);
        }

        $language = $this->documents->locale($quote);
        $message = $text ? $this->messages->text($quote, $language) : null;
        if ($message !== null && strlen($message) > 60000) {
            throw ValidationException::withMessages(['quote_format' => __('pos_quotations.text_too_long')]);
        }
        $path = $pdf ? $this->pdfs->quotation($quote, $language) : null;
        $caption = $pdf ? $this->messages->caption($quote, $language) : null;

        DB::transaction(function () use ($user, $id, $key, $text, $pdf, $message, $caption, $path, $retry, $quote, $language) {
            $current = $this->quotations->find($user, $id, 'quotations.send', lock: true);
            $this->quotations->ensureOpen($current);
            if ($current->delivery_key === $key || $current->delivery_key !== $quote->delivery_key
                || in_array($current->whatsappStatus(), ['pending', 'sending'], true)) {
                return;
            }
            $setting = CompanyWhatsAppSetting::withoutGlobalScopes()->where('company_id', $current->company_id)->first();
            $this->validateSetting($setting);

            $updates = ['delivery_key' => $key, 'status' => $current->status === 'draft' ? 'sent' : $current->status, 'sent_at' => $current->sent_at ?: now()];
            if (! $retry) {
                $updates += ['whatsapp_text_id' => null, 'whatsapp_pdf_id' => null];
            }
            foreach (['text' => $text, 'pdf' => $pdf] as $part => $selected) {
                if (! $selected) {
                    continue;
                }

                $notification = $this->outbox->queuePhone(
                    $current->company, $setting, $current->recipient_phone, 'quotations', 'pos_quotation_'.$part,
                    "pos-quotation:{$id}:{$key}:{$part}", $part === 'text' ? $message : $caption,
                    $current->branch_id, ['quotation_id' => $id, 'requested_by' => $user->id, 'quotation_locale' => $language],
                    $part === 'pdf' ? $path : null, $part === 'pdf' ? 'file' : null,
                );
                $updates['whatsapp_'.$part.'_id'] = $notification->id;
            }

            $current->update($updates);
            $this->audit->record($current, 'quotation', 'whatsapp_queued', $user, metadata: ['delivery_key' => $key]);
        });

        return $quote->refresh()->whatsappStatus();
    }

    private function validateSetting(?CompanyWhatsAppSetting $setting): void
    {
        if (! $setting?->ready() || ! $setting->categoryEnabled('quotations')) {
            throw ValidationException::withMessages(['quote_format' => __('pos_quotations.whatsapp_unavailable')]);
        }
    }
}
