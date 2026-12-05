<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Services\NotificationService;
use App\Services\OrderService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminOrderController extends Controller
{
    public function __construct(
        protected OrderService $orderService,
        protected NotificationService $notificationService
    ) {}

    public function index(Request $request)
    {
        $user = auth()->user();
        $isCashier = !$user->isAdmin();

        $query = Order::excludeStaffConsumption()->with(['items', 'cashier'])->latest();

        if ($isCashier) {
            // Cashier sees only their own assigned sales
            $query->where(function ($q) use ($user) {
                $q->where('cashier_id', $user->id)
                  ->orWhere('payment_verified_by', $user->id);
            });
        } elseif ($request->filled('cashier_id')) {
            $query->where('cashier_id', $request->query('cashier_id'));
        }

        if ($request->filled('status')) {
            $query->where('order_status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $s = trim($request->query('search'));
            $query->where(function ($q) use ($s) {
                $q->where('order_number', 'LIKE', "%{$s}%")
                    ->orWhere('customer_name', 'LIKE', "%{$s}%")
                    ->orWhere('customer_phone', 'LIKE', "%{$s}%")
                    ->orWhere('payment_reference', 'LIKE', "%{$s}%");
            });
        }

        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->query('date'));
        }

        $orders = $query->paginate(15)->withQueryString();

        $countsBaseQuery = $isCashier
            ? Order::excludeStaffConsumption()->where(function ($q) use ($user) {
                $q->where('cashier_id', $user->id)
                  ->orWhere('payment_verified_by', $user->id);
            })
            : Order::excludeStaffConsumption();

        $counts = [
            'pending_payment_verification' => (clone $countsBaseQuery)->where('order_status', 'pending_payment_verification')->count(),
            'confirmed' => (clone $countsBaseQuery)->where('order_status', 'confirmed')->count(),
            'processing' => (clone $countsBaseQuery)->where('order_status', 'processing')->count(),
            'out_for_delivery' => (clone $countsBaseQuery)->where('order_status', 'out_for_delivery')->count(),
            'delivered' => (clone $countsBaseQuery)->where('order_status', 'delivered')->count(),
        ];

        $stats = [
            'total_orders' => (clone $countsBaseQuery)->count(),
            'pending_count' => $counts['pending_payment_verification'],
            'pending_amount' => (clone $countsBaseQuery)->where('order_status', 'pending_payment_verification')->sum('advance_amount'),
            'ready_for_dispatch' => (clone $countsBaseQuery)->whereIn('order_status', ['confirmed', 'processing'])->count(),
            'out_for_delivery' => $counts['out_for_delivery'],
            'total_revenue' => (clone $countsBaseQuery)->whereIn('order_status', ['confirmed', 'processing', 'out_for_delivery', 'delivered'])->sum('grand_total'),
        ];

        $cashiers = !$isCashier ? \App\Models\User::whereIn('role', ['admin', 'staff', 'cashier'])->select('id', 'name', 'role')->orderBy('name')->get() : collect();

        return view('admin.orders.index', compact('orders', 'counts', 'stats', 'cashiers', 'isCashier'));
    }

    public function show(Order $order)
    {
        $order->load(['items', 'histories.user', 'verifiedBy']);
        $whatsAppUrl = $this->notificationService->getWhatsAppClickUrl($order);

        return view('admin.orders.show', compact('order', 'whatsAppUrl'));
    }

    /**
     * Admin approves/verifies the advance payment.
     * Order becomes 'confirmed' and stock is officially decremented.
     */
    public function verifyPayment(Request $request, Order $order)
    {
        $request->validate(['note' => 'nullable|string|max:500']);

        try {
            $this->orderService->verifyPayment($order, auth()->id(), $request->input('note'));
            $this->notificationService->sendStatusUpdateEmail($order);

            return redirect()->back()->with('success', 'Advance payment verified! Order #' . $order->order_number . ' is now Confirmed and warehouse stock is reserved.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Admin rejects the advance payment screenshot.
     */
    public function rejectPayment(Request $request, Order $order)
    {
        $request->validate([
            'reason' => 'required|string|min:4|max:500',
        ]);

        try {
            $this->orderService->rejectPayment($order, auth()->id(), $request->input('reason'));
            $this->notificationService->sendStatusUpdateEmail($order);

            return redirect()->back()->with('success', 'Payment proof marked as rejected. Customer has been alerted.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Change operational status (Processing, Out for Delivery, Delivered, Cancelled).
     */
    public function updateStatus(Request $request, Order $order)
    {
        $request->validate([
            'status' => 'required|in:confirmed,processing,out_for_delivery,delivered,cancelled,refunded',
            'comment' => 'nullable|string|max:500',
        ]);

        try {
            $this->orderService->updateStatus($order, $request->input('status'), auth()->id(), $request->input('comment'));
            $this->notificationService->sendStatusUpdateEmail($order);

            return redirect()->back()->with('success', 'Order status updated to ' . ucfirst(str_replace('_', ' ', $request->input('status'))) . '.');
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    /**
     * Add administrative note to order.
     */
    public function addInternalNote(Request $request, Order $order)
    {
        $request->validate(['internal_note' => 'required|string|max:1000']);

        $note = '[' . now()->format('Y-m-d H:i') . ' by ' . auth()->user()->name . ']: ' . trim($request->input('internal_note'));
        $newNotes = $order->internal_notes ? $order->internal_notes . "\n" . $note : $note;

        $order->update(['internal_notes' => $newNotes]);
        ActivityLog::log('order.note_added', $order, ['note' => $note]);

        return redirect()->back()->with('success', 'Internal note recorded.');
    }

    /**
     * Print PDF Invoice using Barryvdh DomPDF.
     */
    public function printInvoice(Order $order)
    {
        $order->load(['items', 'verifiedBy']);

        $pdf = Pdf::loadView('admin.orders.invoice', compact('order'))
            ->setPaper('a4', 'portrait');

        ActivityLog::log('order.invoice_printed', $order);

        return $pdf->stream('Invoice-' . $order->order_number . '.pdf');
    }

    /**
     * Serve private payment screenshot securely through authorized admin route (Phase 7.1).
     */
    public function viewPaymentProof(Request $request, Order $order)
    {
        if (!auth()->check() || !auth()->user()->isStaff()) {
            abort(403, 'Unauthorized access to payment proof.');
        }

        if (!$order->payment_proof_path || !Storage::disk('local')->exists($order->payment_proof_path)) {
            abort(404, 'Payment proof file not found.');
        }

        return Storage::disk('local')->response($order->payment_proof_path);
    }
}

