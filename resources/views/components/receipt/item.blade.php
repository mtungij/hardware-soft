@props(['name', 'quantity', 'unit', 'unitPrice', 'total', 'location' => null, 'adjustment' => null, 'sku' => null])

<div class="receipt-item border-b border-dashed border-slate-400 py-[2mm]">
    <p class="product-name receipt-item-name">{{ $name }}</p>
    @if (filled($sku))
        <p>{{ $sku }}</p>
    @endif
    <div class="item-values receipt-item-detail mt-0.5">
        <span class="receipt-item-pricing">{{ $quantity }} {{ $unit }} x {{ $unitPrice }}</span>
        <span class="receipt-item-total">{{ $total }}</span>
    </div>
    @if (filled($location))
        <p class="receipt-item-location mt-0.5">{{ $location }}</p>
    @endif
    @if (filled($adjustment))
        <p class="receipt-item-discount mt-0.5">{{ $adjustment }}</p>
    @endif
</div>
