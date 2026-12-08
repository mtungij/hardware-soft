@props([
    'paperSize',
    'paperRoute',
    'paperParameters',
    'reference',
    'heading',
    'status',
    'printLabel',
    'returnUrl',
    'returnLabel',
    'secondaryUrl' => null,
    'secondaryLabel' => null,
    'widthLabel' => __('application.receipt_width_f3a0c18d'),
    'autoPrint' => false,
    'orderDocument' => false,
    'a4PrinterHelp' => null,
])

<div class="receipt-page">
    <style>
        html,
        body {
            margin: 0 !important;
            padding: 0 !important;
            overflow-x: hidden;
        }

        .receipt-page {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(280px, 360px);
            grid-template-areas: "preview actions";
            align-items: start;
            gap: 24px;
            width: 100%;
            min-height: 100dvh;
            box-sizing: border-box;
            padding: 24px;
            background: #f1f5f9;
        }

        .receipt-no-print {
            grid-area: actions;
            min-width: 0;
        }

        .receipt-actions {
            position: sticky;
            top: 24px;
            min-width: 0;
        }

        .receipt-action-card {
            overflow: hidden;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 18px 45px rgba(15, 23, 42, 0.1);
        }

        .receipt-paper {
            --receipt-width: 72mm;
            --receipt-preview-width: 320px;
            grid-area: preview;
            justify-self: center;
            box-sizing: border-box;
            position: static;
            width: min(100%, var(--receipt-preview-width));
            max-width: var(--receipt-preview-width);
            height: auto;
            min-height: 0;
            margin: 0;
            padding: 16px 12px;
            color: #000;
            background: #fff;
            font-family: "Courier New", Courier, monospace;
            font-size: 11px;
            line-height: 1.35;
            font-weight: 500;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        .receipt-paper[data-paper-size="a4"] { --receipt-width: 188mm; --receipt-preview-width: 760px; }
        .receipt-item { break-inside: avoid; }

        .receipt-paper[data-paper-size="58"] {
            --receipt-width: 48mm;
            --receipt-preview-width: 240px;
            font-size: 10.5px;
        }

        .receipt-logo {
            display: block !important;
            width: auto;
            max-width: 28mm;
            height: auto;
            max-height: 16mm;
            margin: 0 auto 1.5mm;
            object-fit: contain;
        }

        .company-name {
            font-size: 15px;
            font-weight: 700;
        }

        .receipt-title {
            font-size: 12.5px;
            font-weight: 700;
        }

        .receipt-header,
        .receipt-summary {
            font-weight: 600;
        }

        .receipt-item-name {
            color: #000 !important;
            font-size: 13px;
            font-weight: 700 !important;
            line-height: 1.25;
            overflow-wrap: anywhere;
            white-space: normal;
        }

        .receipt-item-detail {
            display: grid;
            grid-template-columns: minmax(0, 1fr) max-content;
            align-items: baseline;
            column-gap: 2mm;
            color: #000 !important;
            font-size: 11.5px;
            font-weight: 600 !important;
            line-height: 1.3;
            font-variant-numeric: tabular-nums;
        }

        .receipt-item-pricing {
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .receipt-item-total {
            color: #000 !important;
            font-weight: 700 !important;
            text-align: right;
            white-space: nowrap;
        }

        .receipt-item-location,
        .receipt-item-discount {
            color: #000 !important;
            font-size: 11px;
            font-weight: 600 !important;
            line-height: 1.25;
        }

        .summary-row {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 4px;
        }

        .summary-row span:last-child {
            flex-shrink: 0;
            text-align: right;
            white-space: nowrap;
        }

        .summary-total {
            font-size: 12px;
            font-weight: 700;
        }

        .receipt-paper .receipt-header,
        .receipt-paper .receipt-item,
        .receipt-paper .receipt-title,
        .receipt-paper .summary-total,
        .receipt-paper .receipt-footer {
            border-color: #000 !important;
        }

        .receipt-item,
        .receipt-body,
        .receipt-summary,
        .receipt-header,
        .receipt-footer {
            position: static;
            float: none;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .receipt-footer {
            margin-top: 10px;
            text-align: center;
        }

        .order-document {
            overflow-wrap: anywhere;
        }

        .order-document .receipt-body {
            break-inside: auto;
            page-break-inside: auto;
        }

        .order-document .barcode {
            display: block;
            max-width: 100%;
            height: 12mm;
            margin: 0 auto;
            background: #fff;
            image-rendering: pixelated;
        }

        @media (max-width: 767px) {
            .receipt-page {
                grid-template-columns: minmax(0, 1fr);
                grid-template-areas:
                    "actions"
                    "preview";
                gap: 16px;
                padding: 12px;
            }

            .receipt-actions {
                position: static;
            }
        }


        /* HARDEX receipt wrapping and pagination */

        .receipt-paper,
        .receipt-paper * {
            box-sizing: border-box;
        }

        .receipt-paper {
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .receipt-paper p,
        .receipt-paper span {
            min-width: 0;
            max-width: 100%;
            overflow-wrap: anywhere;
        }

        .receipt-paper img {
            max-width: 100%;
        }

        .receipt-item-name {
            display: block;
            max-width: 100%;
            white-space: normal;
            overflow: visible;
            text-overflow: clip;
            overflow-wrap: anywhere;
            word-break: normal;
        }

        .receipt-item-detail {
            grid-template-columns: minmax(0, 1fr)
                minmax(0, auto);
        }

        .receipt-item-pricing,
        .receipt-item-total {
            min-width: 0;
            max-width: 100%;
            white-space: normal;
            overflow-wrap: anywhere;
        }

        .summary-row {
            flex-wrap: wrap;
        }

        .summary-row span:first-child {
            flex: 1 1 35%;
            min-width: 0;
        }

        .summary-row span:last-child {
            flex: 0 1 auto;
            min-width: 0;
            max-width: 100%;
            white-space: normal;
            overflow-wrap: anywhere;
            margin-left: auto;
        }

        .receipt-body,
        .receipt-summary,
        .receipt-footer {
            break-inside: auto;
            page-break-inside: auto;
        }

        .receipt-paper[data-paper-size="58"] .receipt-item-detail {
            column-gap: 1mm;
        }

        .receipt-paper[data-paper-size="58"] .receipt-item-name {
            font-size: 12px;
        }

        .receipt-paper[data-paper-size="58"] .receipt-item-detail {
            font-size: 10.5px;
        }

        @media print {
            @page {
                size: {{ $paperSize === 'a4' ? 'A4' : $paperSize.'mm 297mm' }};
                margin: 0;
            }

            html,
            body {
                width: auto;
                height: auto;
                min-height: 0;
                margin: 0 !important;
                padding: 0 !important;
                color: #000 !important;
                background: #fff !important;
            }

            .receipt-page {
                display: block;
                width: auto;
                min-height: 0;
                margin: 0;
                padding: 0;
                background: #fff;
            }

            #customer-receipt {
                position: static;
                float: none;
                display: block;
                width: var(--receipt-width);
                max-width: var(--receipt-width);
                height: auto;
                min-height: 0;
                margin: 0 auto;
                padding: 1.5mm 1mm;
                color: #000 !important;
                background: #fff !important;
                border: 0;
                border-radius: 0;
                box-shadow: none;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }


            html,
            body,
            .receipt-page,
            #customer-receipt {
                overflow: visible !important;
                max-height: none !important;
            }

            #customer-receipt .receipt-body,
            #customer-receipt .receipt-summary,
            #customer-receipt .receipt-footer {
                break-inside: auto;
                page-break-inside: auto;
            }

            #customer-receipt .receipt-item {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            #customer-receipt .summary-row {
                break-inside: avoid;
            }

            #customer-receipt *,
            #customer-receipt img {
                color: #000 !important;
                visibility: visible !important;
            }

            #customer-receipt .receipt-item-name {
                color: #000 !important;
                font-size: 13px !important;
                font-weight: 700 !important;
            }

            #customer-receipt .receipt-item-detail {
                color: #000 !important;
                font-size: 11.5px !important;
                font-weight: 600 !important;
            }

            #customer-receipt .receipt-item-location,
            #customer-receipt .receipt-item-discount {
                color: #000 !important;
                font-size: 11px !important;
                font-weight: 600 !important;
            }

            #customer-receipt .receipt-item-total {
                color: #000 !important;
                font-weight: 700 !important;
            }


            #customer-receipt[data-paper-size="58"] .receipt-item-name {
                font-size: 12px !important;
            }

            #customer-receipt[data-paper-size="58"] .receipt-item-detail {
                font-size: 10.5px !important;
            }

            .no-print,
            .receipt-no-print {
                display: none !important;
            }
        }
    </style>

    <div id="customer-receipt" data-paper-size="{{ $paperSize }}"
        @if ($orderDocument) data-paper="{{ $paperSize }}" @endif
        class="receipt-paper customer-receipt shadow-soft{{ $orderDocument ? ' order-document' : '' }}">
        {{ $slot }}
    </div>

    <aside class="no-print receipt-no-print" data-receipt-actions>
        <div class="receipt-actions">
            <div class="receipt-action-card">
                <div class="border-b border-slate-200 p-5">
                    <span class="inline-flex rounded-full bg-emerald-100 px-3 py-1 text-xs font-black text-emerald-700">{{ $status }}</span>
                    <h1 class="mt-3 text-2xl font-black text-slate-950">{{ $heading }}</h1>
                    <p class="mt-1 text-sm text-slate-500">{{ $reference }}</p>
                </div>

                <div class="space-y-5 p-5">
                    <fieldset>
                        <legend class="text-xs font-black uppercase tracking-wide text-slate-500">{{ $widthLabel }}</legend>
                        <div class="mt-2 grid grid-cols-2 gap-2">
                            @foreach (['58' => '58mm', '80' => '80mm', 'a4' => 'A4'] as $width => $label)
                                <a href="{{ route($paperRoute, $paperParameters + ['paper' => $width]) }}" data-paper-selector="{{ $width }}"
                                    @if ($paperSize === (string) $width) aria-current="page" @endif
                                    class="{{ $paperSize === (string) $width ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-700' }} rounded-xl border px-3 py-3 text-center text-sm font-black">{{ $label }}</a>
                            @endforeach
                        </div>
                    </fieldset>

                    <button type="button" onclick="printCustomerReceipt()" class="w-full rounded-xl bg-build-orange px-4 py-3 text-sm font-black text-white shadow-lg shadow-orange-500/20">
                        {{ $printLabel }}
                    </button>

                    <a href="{{ $returnUrl }}" data-skip-printing class="block w-full rounded-xl border border-slate-300 px-4 py-3 text-center text-sm font-black text-slate-800">
                        {{ $returnLabel }}
                    </a>

                    @if ($secondaryUrl)
                        <a href="{{ $secondaryUrl }}" @unless ($orderDocument) data-start-new-sale @endunless class="block text-center text-sm font-bold text-build-orange">
                            {{ $secondaryLabel }}
                        </a>
                    @endif

                    @if ($paperSize !== 'a4' || $a4PrinterHelp)
                        <div class="rounded-xl bg-slate-50 p-4 text-xs leading-5 text-slate-600" data-printer-help>
                            @if ($paperSize === 'a4')
                                <p class="font-black text-slate-900">{{ __('sales_orders.printer_settings') }}</p>
                                <p class="mt-1">{{ $a4PrinterHelp }}</p>
                            @else
                                <p class="font-black text-slate-900">{{ __('application.recommended_thermal_printer_settings_1293392a') }}</p>
                                <p class="mt-1">{{ __('application.paper_79bb6b33') }} {{ $paperSize }}{{ __('application.mm_margins_none_scale_100_browser_headers_footers_off_3509c7a9') }}</p>
                            @endif
                            <p class="mt-2">{{ __('application.if_your_browser_does_not_return_automatically_after_printing_use_the_back_t_52bd3d66') }}</p>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </aside>
    <script>
        window.hardexReceiptReturnUrl = @js($returnUrl);
        window.hardexReceiptPrintStarted = false;

        window.addEventListener('afterprint', () => {
            if (! window.hardexReceiptPrintStarted) {
                return;
            }

            window.hardexReceiptPrintStarted = false;
            window.location.assign(window.hardexReceiptReturnUrl);
        });

        window.hardexFitThermalPaper = function () {
            const receipt = document.getElementById('customer-receipt');

            if (!receipt) {
                return null;
            }

            const paper = receipt.dataset.paperSize;

            if (!['58', '80'].includes(paper)) {
                return null;
            }

            let pageRule = null;

            for (const sheet of document.styleSheets) {
                try {
                    for (const rule of sheet.cssRules) {
                        if (
                            rule instanceof CSSMediaRule
                            && rule.conditionText.trim() === 'print'
                            && rule.cssText.includes('#customer-receipt')
                        ) {
                            for (const child of rule.cssRules) {
                                if (child instanceof CSSPageRule) {
                                    pageRule = child;
                                    break;
                                }
                            }
                        }

                        if (pageRule) break;
                    }
                } catch (error) {
                    // Ignore inaccessible stylesheets.
                }

                if (pageRule) break;
            }

            if (!pageRule) {
                return null;
            }

            const cssPixelsPerMm = 96 / 25.4;
            const measuringStyle = document.createElement('style');

            // Reuse the receipt print rules at their actual print width.
            const printRules = [];

            for (const sheet of document.styleSheets) {
                try {
                    for (const rule of sheet.cssRules) {
                        if (
                            rule instanceof CSSMediaRule
                            && rule.conditionText.trim() === 'print'
                            && rule.cssText.includes('#customer-receipt')
                        ) {
                            for (const child of rule.cssRules) {
                                if (!(child instanceof CSSPageRule)) {
                                    printRules.push(child.cssText);
                                }
                            }
                        }
                    }
                } catch (error) {
                    // Ignore inaccessible external stylesheets.
                }
            }

            if (!printRules.length) {
                return null;
            }

            measuringStyle.textContent = printRules.join('\n');
            document.head.appendChild(measuringStyle);

            let height;

            try {
                const contentHeight = Math.max(
                    receipt.scrollHeight,
                    receipt.getBoundingClientRect().height
                );

                // Allow a small bottom feed margin.
                height = Math.max(
                    40,
                    Math.ceil(contentHeight / cssPixelsPerMm + 3)
                );
            } finally {
                measuringStyle.remove();
            }

            if (!Number.isFinite(height)) {
                return null;
            }

            // Avoid oversized pages on printers and browsers
            // that cannot handle very long custom paper.
            if (height > 1000) {
                pageRule.style.setProperty(
                    'size', `${paper}mm 297mm`
                );
                return {
                    paper,
                    height: 297,
                    paginated: true
                };
            }

            pageRule.style.setProperty(
                'size', `${paper}mm ${height}mm`
            );

            pageRule.style.setProperty('margin', '0');

            return {
                paper,
                height,
                paginated: false
            };
        };

        window.addEventListener('beforeprint', () => {
            window.hardexFitThermalPaper();
        });

        window.printCustomerReceipt = async function () {
            const receipt = document.getElementById('customer-receipt');
            const images = receipt ? Array.from(receipt.querySelectorAll('img')) : Array.of();

            await Promise.all(images.map((image) => new Promise((resolve) => {
                let settled = false;
                const finish = async () => {
                    if (settled) {
                        return;
                    }

                    settled = true;

                    if (image.naturalWidth) {
                        try {
                            await image.decode();
                        } catch (error) {
                            // A loaded image may not implement decode on older browsers.
                        }
                    } else {
                        image.remove();
                    }

                    resolve();
                };

                if (image.complete) {
                    finish();
                    return;
                }

                image.addEventListener('load', finish, { once: true });
                image.addEventListener('error', finish, { once: true });
                window.setTimeout(finish, 5000);
            })));

            if (document.fonts?.ready) {
                await document.fonts.ready;
            }

            window.hardexFitThermalPaper();

            window.hardexReceiptPrintStarted = true;
            window.print();
        };

        @if ($autoPrint)
            if (document.readyState === 'complete') {
                window.printCustomerReceipt();
            } else {
                window.addEventListener('load', window.printCustomerReceipt, { once: true });
            }
        @endif
    </script>
</div>
