<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\LowStockNotification;
use App\Notifications\NewOrderNotification;
use App\Services\PushNotificationService;
use App\Services\StockMovementService;
use App\Services\VatService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $orders = $this->filteredQuery($request)
            ->with(['customer', 'user'])
            ->latest()
            ->paginate(min(100, $request->per_page ?? 15));

        return response()->json([
            'orders' => $orders->items(),
            'meta'   => [
                'current_page' => $orders->currentPage(),
                'last_page'    => $orders->lastPage(),
                'total'        => $orders->total(),
            ]
        ]);
    }

    /**
     * Ventes regroupées par jour (paginé par jour) : nombre de ventes et total encaissable,
     * hors ventes annulées. Le détail d'un jour se charge via index(start_date = end_date = jour).
     */
    public function days(Request $request)
    {
        $days = $this->filteredQuery($request)
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw("SUM(CASE WHEN status <> 'cancelled' THEN 1 ELSE 0 END) as sales_count")
            ->selectRaw("SUM(CASE WHEN status <> 'cancelled' THEN total_amount ELSE 0 END) as total_amount")
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count")
            ->groupByRaw('DATE(created_at)')
            ->orderByDesc('day')
            ->paginate(min(60, $request->per_page ?? 10));

        return response()->json([
            'days' => collect($days->items())->map(fn ($d) => [
                'date'            => (string) $d->day,
                'sales_count'     => (int) $d->sales_count,
                'total_amount'    => (float) $d->total_amount,
                'cancelled_count' => (int) $d->cancelled_count,
            ]),
            'meta' => [
                'current_page' => $days->currentPage(),
                'last_page'    => $days->lastPage(),
                'total'        => $days->total(),
            ],
        ]);
    }

    /** Filtres communs à la liste et au regroupement par jour. */
    private function filteredQuery(Request $request)
    {
        $user  = Auth::user();
        $query = Order::where('tenant_id', $user->tenant_id);

        // Employees only see their own orders
        if (!$user->isTenantAdmin()) {
            $query->where('user_id', $user->id);
        }

        if ($request->search) {
            $query->where('reference', 'like', "%{$request->search}%");
        }

        if ($request->status) {
            $query->where('status', $request->status);
        }

        if ($request->filled('start_date')) {
            // Bornes explicites (et non whereDate) pour que l'index (tenant_id, created_at) soit utilisé
            $query->where('created_at', '>=', \Illuminate\Support\Carbon::parse($request->start_date)->startOfDay());
        }

        if ($request->filled('end_date')) {
            $query->where('created_at', '<=', \Illuminate\Support\Carbon::parse($request->end_date)->endOfDay());
        }

        return $query;
    }

    public function store(Request $request)
    {
        abort_unless(Auth::user()->canDo('orders', 'create'), 403, 'Permission refusée : créer une commande.');
        $request->validate([
            'customer_id'    => ['nullable', \Illuminate\Validation\Rule::exists('customers', 'id')
                                    ->where('tenant_id', Auth::user()->tenant_id)->whereNull('deleted_at')],
            'items'          => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity'   => 'required|numeric|min:0.001',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'payments'       => 'nullable|array',
            'payments.*.method'  => 'required|string',
            'payments.*.amount'  => 'required|numeric|min:0',
            'payments.*.reference' => 'nullable|string',
            'payment_mode'   => 'nullable|in:cash,credit,deposit', // cash (défaut), crédit (ardoise), avance
            'due_date'       => 'nullable|date',                   // échéance du crédit (null = indéfinie)
            'discount_amount'=> 'nullable|numeric|min:0',
            'tax_amount'     => 'nullable|numeric|min:0',
            'vat_rate'       => 'nullable|numeric|min:0|max:100',
            'notes'          => 'nullable|string',
        ]);

        $mode = $request->get('payment_mode', 'cash');

        // Le crédit/avance est une fonctionnalité optionnelle de l'abonnement
        if (in_array($mode, ['credit', 'deposit'], true) && ! Auth::user()->tenant?->hasFeature('credit')) {
            return response()->json([
                'message' => 'La vente à crédit n\'est pas activée sur votre abonnement.',
                'code'    => 'FEATURE_DISABLED',
            ], 403);
        }

        // Crédit et avance exigent un client identifié
        if (in_array($mode, ['credit', 'deposit'], true) && ! $request->customer_id) {
            return response()->json([
                'message' => 'Un client doit être sélectionné pour une vente à crédit ou sur avance.',
            ], 422);
        }
        // Le mode comptant exige au moins un paiement
        if ($mode === 'cash' && empty($request->payments)) {
            return response()->json(['message' => 'Aucun paiement fourni.'], 422);
        }

        $tenantId = Auth::user()->tenant_id;
        $userId   = Auth::id();

        return DB::transaction(function () use ($request, $tenantId, $userId, $mode) {
            $subtotal = 0;
            $orderItemsData = [];
            $stockMovementIds = [];

            foreach ($request->items as $item) {
                $product = Product::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($item['product_id']);

                if ($product->stock_quantity < $item['quantity']) {
                    throw new \Exception("Stock insuffisant pour le produit : {$product->name}");
                }

                $unitPrice = isset($item['unit_price']) ? (float) $item['unit_price'] : $product->selling_price;

                // Enforce minimum price floor
                if ($product->min_price > 0 && $unitPrice < $product->min_price) {
                    throw new \Exception(
                        "Prix trop bas pour « {$product->name} ». Prix minimal : " . number_format($product->min_price, 0, ',', ' ') . ' FCFA.'
                    );
                }

                $itemSubtotal = $item['quantity'] * $unitPrice;
                $subtotal += $itemSubtotal;

                $orderItemsData[] = [
                    'product_id'  => $product->id,
                    'description' => $product->name,
                    'quantity'    => $item['quantity'],
                    'unit_price'  => $unitPrice,
                    'subtotal'    => $itemSubtotal,
                ];

                $stockMovementIds[] = app(StockMovementService::class)
                    ->record($product, -(float) $item['quantity'], StockMovement::TYPE_SALE, [
                        'unit_cost' => (float) $product->cost_price,
                    ])->id;

                // Notify owner if stock just crossed the alert threshold
                $freshQty = $product->stock_quantity;
                if ($product->type !== 'service' && $freshQty <= $product->stock_alert && $freshQty >= 0) {
                    $ownerId = Tenant::find($tenantId)?->owner_id;
                    $owner = $ownerId ? User::find($ownerId) : null;
                    if ($owner) {
                        $owner->notify(new LowStockNotification($product->fresh()));
                        try {
                            app(PushNotificationService::class)->sendToUser(
                                $owner,
                                '⚠️ Stock faible',
                                "« {$product->name} » — {$freshQty} restant(s).",
                                ['url' => '/products/' . $product->id]
                            );
                        } catch (\Throwable) {}
                    }
                }
            }

            $discount = $request->discount_amount ?? 0;

            // SEC-006 : une remise ne peut pas dépasser le montant des articles
            if ($discount > $subtotal) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'discount_amount' => ['La remise ne peut pas dépasser le montant de la vente.'],
                ]);
            }
            $tax      = $request->tax_amount ?? 0; // montant taxe libre (hors TVA structurée)

            $payments  = $request->payments ?? [];
            $cashPaid  = collect($payments)->sum('amount'); // argent réel reçu maintenant

            $customer = $request->customer_id
                ? \App\Models\Customer::where('tenant_id', $tenantId)->lockForUpdate()->find($request->customer_id)
                : null;

            // TVA structurée (cascade : override > client > tenant)
            $tenant     = \App\Models\Tenant::find($tenantId);
            $vatSvc     = app(VatService::class);
            $vatRate    = $vatSvc->resolveRate(
                $request->has('vat_rate') ? (float) $request->vat_rate : null,
                $customer,
                $tenant
            );
            $subtotalHt = round($subtotal - $discount, 2);
            $vatAmount  = $vatSvc->computeAmount($subtotalHt, $vatRate);
            $total      = $subtotalHt + $vatAmount + $tax;

            // ── Vente sur AVANCE : on pioche dans le dépôt du client ──
            if ($mode === 'deposit') {
                if (! $customer || $customer->deposit < $total) {
                    throw new \Exception("Avance insuffisante. Disponible : " . number_format($customer?->deposit ?? 0, 0, ',', ' ') . " FCFA.");
                }
                $paidAmount    = $total; // payé via l'avance
                $change        = 0;
                $paymentStatus = 'paid';
                $primaryMethod = 'avance';
            }
            // ── Vente à CRÉDIT : le reste devient une dette ──
            elseif ($mode === 'credit') {
                $paidAmount    = min($cashPaid, $total);
                $change        = 0;
                $paymentStatus = $paidAmount > 0 ? 'partial' : 'unpaid';
                $primaryMethod = $paidAmount > 0 ? 'credit_partial' : 'credit';
            }
            // ── Vente au COMPTANT (comportement habituel) ──
            else {
                $paidAmount    = $cashPaid;
                $change        = max(0, $paidAmount - $total);
                $paymentStatus = $paidAmount < $total ? ($paidAmount > 0 ? 'partial' : 'unpaid') : 'paid';
                $primaryMethod = count($payments) > 1 ? 'multiple' : ($payments[0]['method'] ?? 'cash');
            }

            $order = Order::create([
                'tenant_id'       => $tenantId,
                'customer_id'     => $request->customer_id,
                'user_id'         => $userId,
                'reference'       => $this->generateReference(),
                'status'          => 'completed',
                'payment_status'  => $paymentStatus,
                'payment_method'  => $primaryMethod,
                'subtotal'        => $subtotal,
                'subtotal_ht'     => $subtotalHt,
                'tax_amount'      => $tax,
                'vat_rate'        => $vatRate,
                'vat_amount'      => $vatAmount,
                'discount_amount' => $discount,
                'total_amount'    => $total,
                'paid_amount'     => $paidAmount,
                'change_amount'   => $change,
                'notes'           => $request->notes,
            ]);

            $order->items()->createMany($orderItemsData);

            // Rattacher les mouvements de stock à la commande désormais créée
            StockMovement::whereIn('id', $stockMovementIds)->update([
                'reference'   => $order->reference,
                'source_type' => $order->getMorphClass(),
                'source_id'   => $order->id,
            ]);

            // Paiements réels détaillés
            foreach ($payments as $p) {
                $order->payments()->create([
                    'payment_method' => $p['method'],
                    'amount'         => $p['amount'],
                    'reference'      => $p['reference'] ?? null,
                ]);
            }

            // ── Mouvements de compte client ──
            $accountService = app(\App\Services\CustomerAccountService::class);
            if ($mode === 'deposit') {
                $accountService->record($customer, 'withdrawal', $total, $userId, $order, null, 'avance',
                    "Achat payé sur avance — commande {$order->reference}");
            } elseif ($mode === 'credit') {
                $creditAmount = round($total - $paidAmount, 2);
                if ($creditAmount > 0) {
                    $accountService->record($customer, 'credit', $creditAmount, $userId, $order,
                        $request->due_date, null, "Vente à crédit — commande {$order->reference}");
                }
            }

            // Notify owner of new sale
            $ownerId = Tenant::find($tenantId)?->owner_id;
            $owner   = $ownerId ? User::find($ownerId) : null;
            if ($owner && $owner->id !== $userId) {
                $owner->notify(new NewOrderNotification($order->reference, $total));
                try {
                    app(PushNotificationService::class)->sendToUser(
                        $owner,
                        '🛒 Nouvelle vente',
                        "Commande {$order->reference} — " . number_format($total, 0, ',', ' ') . ' FCFA.',
                        ['url' => '/orders']
                    );
                } catch (\Throwable) {}
            }

            return response()->json([
                'message' => 'Commande créée avec succès.',
                'order'   => $order->load(['items', 'payments', 'customer']),
            ], 201);
        });
    }

    public function show($id)
    {
        $tenantId = Auth::user()->tenant_id;
        $order = Order::where('tenant_id', $tenantId)
            ->with(['items.product', 'customer', 'user'])
            ->findOrFail($id);

        return response()->json(['order' => $order]);
    }

    public function destroy($id)
    {
        abort_unless(Auth::user()->canDo('orders', 'delete'), 403, 'Permission refusée : supprimer une commande.');
        $tenantId = Auth::user()->tenant_id;
        $order = Order::where('tenant_id', $tenantId)->findOrFail($id);

        return DB::transaction(function () use ($order) {
            $movements = app(StockMovementService::class);
            foreach ($order->items as $item) {
                $product = $item->product_id
                    ? Product::withTrashed()->lockForUpdate()->find($item->product_id)
                    : null;
                if ($product) {
                    $movements->record($product, (float) $item->quantity, StockMovement::TYPE_SALE_CANCEL, [
                        'reference' => $order->reference,
                        'source'    => $order,
                    ]);
                }
            }

            $order->delete();

            return response()->json(['message' => 'Commande annulée et stock restauré.']);
        });
    }

    public function downloadInvoice($id)
    {
        $user = Auth::user();

        $order = Order::where('tenant_id', $user->tenant_id)
            ->with(['items', 'payments', 'customer', 'tenant'])
            ->findOrFail($id);

        $pdf = Pdf::loadView('pdf.invoice', compact('order'));

        return $pdf->download("facture-{$order->reference}.pdf");
    }

    private function generateReference(): string
    {
        $date = now()->format('Ymd');
        do {
            $ref = 'ORD-' . $date . '-' . strtoupper(Str::random(5));
        } while (Order::where('reference', $ref)->exists());

        return $ref;
    }

    public function meta()
    {
        // Utile pour les listes de sélection (clients, produits dispos, etc)
        $tenantId = Auth::user()->tenant_id;
        return response()->json([
            'payment_methods' => [
                ['value' => 'cash', 'label' => 'Espèces'],
                ['value' => 'wave', 'label' => 'Wave'],
                ['value' => 'orange_money', 'label' => 'Orange Money'],
                ['value' => 'card', 'label' => 'Carte Bancaire'],
                ['value' => 'check', 'label' => 'Chèque'],
            ],
            'statuses' => [
                ['value' => 'completed', 'label' => 'Terminée'],
                ['value' => 'pending',   'label' => 'En attente'],
                ['value' => 'cancelled', 'label' => 'Annulée'],
            ]
        ]);
    }
}
