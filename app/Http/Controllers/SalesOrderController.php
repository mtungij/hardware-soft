<?php

namespace App\Http\Controllers;

use App\Services\QuotationLogo;
use App\Services\SalesOrderService;
use App\Support\AuthorizationScope;
use App\Support\BranchAccess;
use App\Support\InventorySettings;
use App\Support\QuotationPresentation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Mpdf\Barcode\Code128;

class SalesOrderController extends Controller
{
    public function index(Request $request, SalesOrderService $orders): View
    {
        $user = $request->user();
        abort_unless($user->can('sales_orders.view'), 403);
        $filters = $request->validate([
            'reference' => 'nullable|string|max:64', 'customer' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:30',
            'salesperson' => 'nullable|string|max:100', 'branch' => 'nullable|integer',
            'status' => 'nullable|in:awaiting_payment,completed,cancelled',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d',
        ]);
        $query = $orders->visible($user);
        $stats = (clone $query)->selectRaw('status, COUNT(*) AS count, SUM(total_amount) AS amount')
            ->groupBy('status')->get()->keyBy('status');
        foreach (['reference' => 'reference', 'customer' => 'customer_name', 'phone' => 'customer_phone', 'salesperson' => 'salesperson'] as $filter => $column) {
            if (filled($filters[$filter] ?? null)) {
                $query->where($column, 'like', '%'.trim($filters[$filter]).'%');
            }
        }

        $page = $query->with('branch:id,name')
            ->withExists(['sale as has_linked_sale' => fn ($query) => $query->withoutGlobalScopes()])
            ->when($filters['branch'] ?? null, fn ($rows, $branch) => $rows->where('branch_id', $branch))
            ->when($filters['status'] ?? null, fn ($rows, $status) => $rows->where('status', $status))
            ->when($filters['from'] ?? null, fn ($rows, $date) => $rows->where('created_at', '>=', $date.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($rows, $date) => $rows->where('created_at', '<', Carbon::parse($date)->addDay()->startOfDay()))
            ->latest('id')->simplePaginate(20)->withQueryString();
        $branches = BranchAccess::branches($user)->orderBy('name')->get(['id', 'name']);

        return view('sales-orders.index', compact('page', 'stats', 'branches', 'filters'));
    }

    public function show(Request $request, int $order, SalesOrderService $orders): View
    {
        $order = $orders->find($request->user(), $order, 'sales_orders.view');
        $order->load(['branch', 'sale']);
        $lines = $orders->lines($order);
        $sale = $order->sale;
        $showSale = $sale && $request->user()->can('sales.view') && AuthorizationScope::canAccessSale($request->user(), $sale);

        return view('sales-orders.show', compact('order', 'lines', 'showSale'));
    }

    public function cancel(Request $request, int $order, SalesOrderService $orders): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500']);
        $orders->cancel($request->user(), $order, $data['reason']);

        return redirect()->route('sales-orders.index');
    }

    public function destroy(Request $request, int $order, SalesOrderService $orders): RedirectResponse
    {
        $orders->delete($request->user(), $order);

        return redirect()->route('sales-orders.index')->with('success', __('sales_orders.deleted'));
    }

    public function print(Request $request, int $order, SalesOrderService $orders, QuotationLogo $logos): View
    {
        $order = $orders->find($request->user(), $order, 'sales_orders.print');
        $order->load(['company', 'branch']);
        $settings = InventorySettings::forCompany($order->company_id);
        $brand = QuotationPresentation::company($order->company, $settings);
        $logo = $logos->load($order->company->logo) ?? $logos->load($settings?->company_logo);
        $paper = InventorySettings::receiptPaperSize($settings, $request->query('paper'));
        $lines = $orders->lines($order);
        $barcode = $this->barcode($order->reference);

        return view('sales-orders.print', compact('order', 'settings', 'brand', 'logo', 'paper', 'lines', 'barcode'));
    }

    private function barcode(string $reference): array
    {
        // Use Code B for the prefix and Code C for digit pairs to fit two dots per module on 58 mm thermal paper.
        preg_match('/^ORD-([0-9]{4})-([0-9]{6,})$/D', $reference, $parts);
        $sequence = $parts[2];
        $tokens = [104, 47, 50, 36, 13, 99, (int) substr($parts[1], 0, 2), (int) substr($parts[1], 2), 100, 13, 99];
        foreach (str_split(substr($sequence, 0, strlen($sequence) - strlen($sequence) % 2), 2) as $pair) {
            $tokens[] = (int) $pair;
        }
        if (strlen($sequence) % 2) {
            $tokens[] = 100;
            $tokens[] = ord(substr($sequence, -1)) - 32;
        }
        $barcode = (new Code128(implode(' ', $tokens), 'RAW'))->getData();
        $modules = $barcode['maxw'] + 20;
        $canvas = imagecreate($modules * 4, 96);
        imagecolorallocate($canvas, 255, 255, 255);
        $black = imagecolorallocate($canvas, 0, 0, 0);
        $offset = 40;
        foreach ($barcode['bcode'] as $bar) {
            $width = (int) $bar['w'] * 4;
            if ($width > 0 && $bar['t']) {
                imagefilledrectangle($canvas, $offset, 4, $offset + $width - 1, 91, $black);
            }
            $offset += $width;
        }
        ob_start();
        try {
            imagepng($canvas);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return ['src' => 'data:image/png;base64,'.base64_encode($bytes), 'width_mm' => round($modules * 2 * 25.4 / 203, 4)];
    }
}
