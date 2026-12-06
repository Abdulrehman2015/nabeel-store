@extends('layouts.admin')

@section('title', 'Customer Profile: ' . $user->name)

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <!-- Top Action Bar -->
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 pb-4 border-b border-slate-200">
        <div>
            <nav class="flex items-center gap-2 text-xs font-semibold text-slate-500 mb-1">
                <a href="{{ route('admin.customers.index') }}" class="hover:text-sky-600 transition flex items-center gap-1">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                    <span>Customers</span>
                </a>
                <span class="text-slate-300">/</span>
                <span class="text-slate-700 truncate max-w-xs">{{ $user->name }}</span>
            </nav>
            <div class="flex items-center gap-3">
                <h1 class="text-2xl font-black text-slate-900 tracking-tight">{{ $user->name }}</h1>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold {{ $user->is_active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200' }}">
                    <span class="w-1.5 h-1.5 rounded-full {{ $user->is_active ? 'bg-emerald-500 animate-pulse' : 'bg-rose-500' }}"></span>
                    <span>{{ $user->is_active ? 'Active Customer' : 'Account Suspended' }}</span>
                </span>
            </div>
            <p class="text-xs text-slate-500 mt-0.5">Shopper ID #{{ $user->id }} &bull; Registered {{ $user->created_at->format('F d, Y') }} ({{ $user->created_at->diffForHumans() }})</p>
        </div>

        <div class="flex items-center gap-2.5">
            {{-- Toggle Suspend / Unlock --}}
            <form action="{{ route('admin.customers.toggle-status', $user) }}" method="POST" onsubmit="return confirm('{{ $user->is_active ? 'Suspend customer account for ' . addslashes($user->name) . '?' : 'Unlock customer ' . addslashes($user->name) . '? A new login password will be generated and emailed to them immediately.' }}');">
                @csrf
                @if($user->is_active)
                    <button type="submit" class="px-4 py-2 bg-white hover:bg-amber-50 border border-slate-300 hover:border-amber-400 text-amber-700 rounded-xl text-xs font-bold transition shadow-2xs cursor-pointer flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m0 0v2m0-2h2m-2 0H10m12-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span>Suspend Account</span>
                    </button>
                @else
                    <button type="submit" class="px-4 py-2 bg-emerald-600 hover:bg-emerald-500 text-white rounded-xl text-xs font-bold transition shadow-xs cursor-pointer flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2z"/></svg>
                        <span>Unlock & Email Password</span>
                    </button>
                @endif
            </form>

            {{-- Delete Customer --}}
            <form action="{{ route('admin.customers.destroy', $user) }}" method="POST" onsubmit="return confirm('Are you sure you want to permanently delete customer {{ addslashes($user->name) }}? All customer addresses will be removed. Past orders will be retained for bookkeeping.');">
                @csrf
                @method('DELETE')
                <button type="submit" class="px-3.5 py-2 bg-white hover:bg-rose-50 border border-slate-200 hover:border-rose-300 text-rose-600 rounded-xl text-xs font-bold transition shadow-2xs cursor-pointer flex items-center gap-1.5">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    <span>Delete</span>
                </button>
            </form>
        </div>
    </div>

    @php
        $initials = collect(explode(' ', trim($user->name)))
            ->filter()
            ->map(fn($w) => strtoupper(substr($w, 0, 1)))
            ->take(2)
            ->join('') ?: 'CU';
        $hasPendingUdhar = ($allTimeStats['pending_udhar'] ?? 0) > 0;
        $periodLabel = match ($filter) {
            'monthly' => \Carbon\Carbon::createFromFormat('Y-m', $month)->format('F Y'),
            'date_range' => ($startDate ?: 'Start') . ' to ' . ($endDate ?: 'Today'),
            default => 'All Time',
        };
    @endphp

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Left Col: Profile, Receive Udhar Payment & Address Details -->
        <div class="space-y-6">
            
            <!-- Customer Card -->
            <div class="bg-white rounded-2xl shadow-xs border border-slate-200/90 p-5 sm:p-6 space-y-5">
                <div class="flex items-center gap-3.5 border-b border-slate-100 pb-4">
                    <div class="w-14 h-14 rounded-2xl bg-gradient-to-tr from-sky-500 to-indigo-600 text-white font-black text-lg flex items-center justify-center shrink-0 shadow-md shadow-sky-500/20 uppercase tracking-wider">
                        {{ $initials }}
                    </div>
                    <div class="min-w-0">
                        <h3 class="text-base font-black text-slate-900 leading-tight truncate">{{ $user->name }}</h3>
                        <p class="text-xs text-slate-400 font-mono truncate mt-0.5">{{ $user->email }}</p>
                    </div>
                </div>

                <div class="space-y-3.5 text-xs">
                    <div>
                        <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mb-0.5">Email Address</span>
                        <a href="mailto:{{ $user->email }}" class="font-bold text-sky-600 hover:underline flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                            <span class="truncate">{{ $user->email }}</span>
                        </a>
                    </div>

                    <div>
                        <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mb-0.5">Contact Phone</span>
                        @if($user->phone)
                            <a href="tel:{{ $user->phone }}" class="font-bold text-slate-800 hover:text-sky-600 flex items-center gap-1.5 font-mono">
                                <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                                <span>{{ $user->phone }}</span>
                            </a>
                        @else
                            <span class="text-slate-400 font-medium">Not provided</span>
                        @endif
                    </div>

                    <div>
                        <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mb-0.5">Registration Date</span>
                        <span class="font-bold text-slate-800">{{ $user->created_at->format('M d, Y • h:i A') }}</span>
                    </div>

                    <div>
                        <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mb-0.5">Account Status</span>
                        @if($user->is_active)
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                Active (Can Login & Place Orders)
                            </span>
                        @else
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-xs font-bold bg-rose-50 text-rose-700 border border-rose-200">
                                <span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span>
                                Account Locked / Suspended
                            </span>
                        @endif
                    </div>
                </div>
            </div>

            <!-- Receive Udhar Payment (Deduct Udhar) Card -->
            <div class="bg-white rounded-2xl shadow-xs border {{ $hasPendingUdhar ? 'border-rose-200 ring-1 ring-rose-500/10' : 'border-slate-200/90' }} p-5 sm:p-6 space-y-4">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div>
                        <h4 class="text-xs font-black text-slate-900 uppercase tracking-wider">Receive Udhar Payment</h4>
                        <p class="text-[11px] text-slate-400 mt-0.5">Deduct returned amount &amp; log payment record</p>
                    </div>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-black {{ $hasPendingUdhar ? 'bg-rose-50 text-rose-700 border border-rose-200' : 'bg-emerald-50 text-emerald-700 border border-emerald-200' }}">
                        {{ $hasPendingUdhar ? 'Due: ' . format_currency($allTimeStats['pending_udhar']) : 'Settled' }}
                    </span>
                </div>

                @if($hasPendingUdhar)
                    <form action="{{ route('admin.customers.udhar-payment', $user) }}" method="POST" class="space-y-3" x-data="{ payAmount: '' }">
                        @csrf
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="text-[11px] font-bold text-slate-700">Amount Returned (RM)</label>
                                <button type="button" @click="payAmount = '{{ number_format($allTimeStats['pending_udhar'], 2, '.', '') }}'" class="text-[10px] font-extrabold text-sky-600 hover:text-sky-700 cursor-pointer">
                                    Pay Full ({{ format_currency($allTimeStats['pending_udhar']) }})
                                </button>
                            </div>
                            <input
                                type="number"
                                name="amount"
                                x-model="payAmount"
                                step="0.01"
                                min="0.01"
                                max="{{ number_format($allTimeStats['pending_udhar'], 2, '.', '') }}"
                                required
                                placeholder="e.g. 50.00"
                                class="w-full text-sm font-black text-slate-900 border-slate-300 rounded-xl py-2 px-3 focus:ring-4 focus:ring-emerald-500/10 focus:border-emerald-500"
                            >
                        </div>

                        <div>
                            <label class="text-[11px] font-bold text-slate-700 block mb-1">Deduct Against Order</label>
                            <select name="order_id" class="w-full text-xs font-semibold border-slate-300 rounded-xl py-2 px-3 focus:ring-sky-500">
                                <option value="">Auto-deduct Oldest Pending Orders (FIFO)</option>
                                @foreach($pendingOrders as $po)
                                    <option value="{{ $po->id }}">
                                        {{ $po->order_number }} — Pending {{ format_currency($po->balance_amount) }} ({{ $po->created_at->format('M d') }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="text-[11px] font-bold text-slate-700 block mb-1">Method</label>
                                <select name="payment_method" class="w-full text-xs font-semibold border-slate-300 rounded-xl py-2 px-2.5">
                                    <option value="cash">Cash</option>
                                    <option value="duitnow_qr">DuitNow QR</option>
                                    <option value="bank_transfer">Bank Transfer</option>
                                    <option value="card">Card</option>
                                </select>
                            </div>
                            <div>
                                <label class="text-[11px] font-bold text-slate-700 block mb-1">Date</label>
                                <input type="date" name="payment_date" value="{{ now()->format('Y-m-d') }}" class="w-full text-xs font-semibold border-slate-300 rounded-xl py-2 px-2.5">
                            </div>
                        </div>

                        <div>
                            <label class="text-[11px] font-bold text-slate-700 block mb-1">Note (Optional)</label>
                            <input type="text" name="notes" placeholder="e.g. Customer paid cash at counter" class="w-full text-xs border-slate-300 rounded-xl py-2 px-3">
                        </div>

                        <button type="submit" class="w-full py-2.5 px-4 bg-emerald-600 hover:bg-emerald-500 text-white rounded-xl text-xs font-black shadow-sm transition cursor-pointer flex items-center justify-center gap-1.5">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                            <span>Deduct Udhar &amp; Save Record</span>
                        </button>
                    </form>
                @else
                    <div class="p-4 bg-emerald-50/70 border border-emerald-200 rounded-xl text-center text-xs text-emerald-800 font-semibold">
                        No pending udhar remaining for this customer.
                    </div>
                @endif
            </div>

            <!-- Saved Delivery Addresses Card -->
            <div class="bg-white rounded-2xl shadow-xs border border-slate-200/90 p-5 sm:p-6 space-y-4">
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div class="flex items-center gap-2">
                        <span class="w-7 h-7 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center font-bold">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                        </span>
                        <h4 class="text-xs font-bold text-slate-900 uppercase tracking-wider">Saved Addresses ({{ $user->addresses->count() }})</h4>
                    </div>
                </div>

                <div class="space-y-3">
                    @forelse($user->addresses as $addr)
                        <div class="p-3 bg-slate-50/70 rounded-xl border border-slate-200/70 text-xs space-y-1">
                            <div class="flex items-center justify-between">
                                <span class="font-black text-slate-900">{{ $addr->label ?? 'Home / Mart Dropoff' }}</span>
                                @if($addr->is_default)
                                    <span class="px-1.5 py-0.2 rounded text-[9px] font-black bg-sky-100 text-sky-800">DEFAULT</span>
                                @endif
                            </div>
                            <p class="text-slate-600 leading-relaxed">{{ $addr->full_address }}</p>
                            <div class="flex items-center gap-3 text-[11px] text-slate-400 pt-1 border-t border-slate-200/40 font-medium">
                                <span>Floor: <strong>{{ $addr->floor_number ?? 'Ground' }}</strong></span>
                                <span>&bull;</span>
                                <span>Elevator: <strong>{{ $addr->has_lift ? 'Yes' : 'No Lift' }}</strong></span>
                            </div>
                        </div>
                    @empty
                        <div class="p-4 bg-slate-50 rounded-xl text-center text-slate-400 text-xs">
                            <span>No delivery addresses saved by customer.</span>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>

        <!-- Right Col: Filters, Udhar KPI Cards, Order History & Udhar Ledger -->
        <div class="lg:col-span-2 space-y-6">

            <!-- Filter Bar: All Time, Monthly, Date Range, Pending Udhar Only -->
            <form method="GET" action="{{ route('admin.customers.show', $user) }}" class="bg-white rounded-2xl shadow-xs border border-slate-200/90 p-4 space-y-3" x-data="{ mode: '{{ $filter }}' }">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <button type="button" @click="mode = 'all_time'" :class="mode === 'all_time' ? 'bg-slate-900 text-white shadow-2xs' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="px-3 py-1.5 rounded-xl text-xs font-bold transition cursor-pointer">
                            All Time
                        </button>
                        <button type="button" @click="mode = 'monthly'" :class="mode === 'monthly' ? 'bg-sky-600 text-white shadow-2xs' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="px-3 py-1.5 rounded-xl text-xs font-bold transition cursor-pointer">
                            Monthly Udhar
                        </button>
                        <button type="button" @click="mode = 'date_range'" :class="mode === 'date_range' ? 'bg-indigo-600 text-white shadow-2xs' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'" class="px-3 py-1.5 rounded-xl text-xs font-bold transition cursor-pointer">
                            Date Range
                        </button>
                        <input type="hidden" name="filter" :value="mode">
                    </div>

                    <label class="inline-flex items-center gap-2 text-xs font-bold text-rose-700 bg-rose-50 px-3 py-1.5 rounded-xl border border-rose-200 cursor-pointer">
                        <input type="checkbox" name="only_pending" value="1" {{ $onlyPending ? 'checked' : '' }} class="rounded border-rose-300 text-rose-600 focus:ring-rose-500">
                        <span>Pending Udhar Only</span>
                    </label>
                </div>

                <div class="flex flex-wrap items-end gap-3 pt-1">
                    <div x-show="mode === 'monthly'" class="flex items-center gap-2">
                        <div>
                            <label class="text-[10px] font-bold text-slate-500 uppercase block mb-1">Select Month</label>
                            <input type="month" name="month" value="{{ $month }}" class="text-xs font-bold border-slate-300 rounded-xl py-1.5 px-3">
                        </div>
                    </div>

                    <div x-show="mode === 'date_range'" class="flex flex-wrap items-center gap-2">
                        <div>
                            <label class="text-[10px] font-bold text-slate-500 uppercase block mb-1">From Date</label>
                            <input type="date" name="start_date" value="{{ $startDate }}" class="text-xs font-bold border-slate-300 rounded-xl py-1.5 px-3">
                        </div>
                        <div>
                            <label class="text-[10px] font-bold text-slate-500 uppercase block mb-1">To Date</label>
                            <input type="date" name="end_date" value="{{ $endDate }}" class="text-xs font-bold border-slate-300 rounded-xl py-1.5 px-3">
                        </div>
                    </div>

                    <button type="submit" class="px-4 py-1.5 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-bold transition cursor-pointer">
                        Apply Filter
                    </button>

                    @if($filter !== 'all_time' || $onlyPending)
                        <a href="{{ route('admin.customers.show', $user) }}" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-xs font-bold transition">
                            Reset
                        </a>
                    @endif
                </div>
            </form>

            <!-- Udhar & Spending Summary Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                {{-- Total Pending Udhar (All-Time + Filtered if different) --}}
                <div class="p-4 rounded-2xl border shadow-xs {{ $hasPendingUdhar ? 'bg-rose-50/70 border-rose-200' : 'bg-emerald-50/60 border-emerald-200' }}">
                    <span class="text-[10px] font-bold uppercase tracking-wider block mb-1 {{ $hasPendingUdhar ? 'text-rose-700' : 'text-emerald-700' }}">
                        Pending Udhar (Payable)
                    </span>
                    <div class="text-2xl font-black {{ $hasPendingUdhar ? 'text-rose-700' : 'text-emerald-700' }}">
                        {{ format_currency($allTimeStats['pending_udhar']) }}
                    </div>
                    <span class="text-[10px] mt-1 block {{ $hasPendingUdhar ? 'text-rose-600' : 'text-emerald-600' }}">
                        @if($filter !== 'all_time')
                            {{ $periodLabel }}: {{ format_currency($filteredStats['pending_udhar']) }}
                        @else
                            All-time remaining balance
                        @endif
                    </span>
                </div>

                {{-- Total Bill Amount --}}
                <div class="p-4 bg-white rounded-2xl border border-slate-200/80 shadow-xs">
                    <span class="text-[10px] font-bold text-slate-500 uppercase tracking-wider block mb-1">Total Bill ({{ $periodLabel }})</span>
                    <div class="text-2xl font-black text-slate-900">{{ format_currency($filteredStats['total_bill']) }}</div>
                    <span class="text-[10px] text-slate-400 mt-1 block">All-time bill: {{ format_currency($allTimeStats['total_bill']) }}</span>
                </div>

                {{-- Total Paid Amount --}}
                <div class="p-4 bg-white rounded-2xl border border-slate-200/80 shadow-xs">
                    <span class="text-[10px] font-bold text-emerald-600 uppercase tracking-wider block mb-1">Total Paid ({{ $periodLabel }})</span>
                    <div class="text-2xl font-black text-emerald-700">{{ format_currency($filteredStats['total_paid']) }}</div>
                    <span class="text-[10px] text-emerald-600/80 mt-1 block">Udhar returned: {{ format_currency($allTimeStats['udhar_returned']) }}</span>
                </div>

                {{-- Total Orders --}}
                <div class="p-4 bg-white rounded-2xl border border-slate-200/80 shadow-xs">
                    <span class="text-[10px] font-bold text-slate-400 uppercase tracking-wider block mb-1">Total Orders</span>
                    <div class="text-2xl font-black text-slate-900">{{ $filteredStats['orders_count'] }}</div>
                    <span class="text-[10px] text-slate-400 mt-1 block">All-time valid orders: {{ $allTimeStats['orders_count'] }}</span>
                </div>
            </div>

            <!-- Orders History Table -->
            <div class="bg-white rounded-2xl shadow-xs border border-slate-200/90 overflow-hidden">
                <div class="p-5 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold text-slate-900 uppercase tracking-wide">Purchase &amp; Udhar History</h3>
                        <p class="text-[11px] text-slate-400">POS &amp; online orders with Total Bill, Paid Amount, and Pending Udhar per order</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-slate-100 text-slate-700">
                        {{ $orders->count() }} Orders
                    </span>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs text-slate-600">
                        <thead class="bg-slate-50/80 uppercase text-[10px] text-slate-500 font-bold tracking-wider border-b border-slate-200/80">
                            <tr>
                                <th class="px-4 py-3">Order #</th>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3">Items</th>
                                <th class="px-4 py-3 text-right">Total Bill Amount</th>
                                <th class="px-4 py-3 text-right">Paid Amount</th>
                                <th class="px-4 py-3 text-right">Pending Amount</th>
                                <th class="px-4 py-3">Payment</th>
                                <th class="px-4 py-3 text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($orders as $o)
                                @php
                                    $billAmount = (float) $o->grand_total;
                                    $paidAmount = (float) $o->advance_amount;
                                    $pendingAmount = (float) $o->balance_amount;
                                @endphp
                                <tr class="hover:bg-slate-50/60 transition">
                                    <td class="px-4 py-3.5 font-mono font-bold text-sky-600 whitespace-nowrap">
                                        <a href="{{ route('admin.orders.show', $o) }}" class="hover:underline">
                                            {{ $o->order_number }}
                                        </a>
                                        @if($o->delivery_zone === 'pos_counter')
                                            <span class="ml-1 px-1.5 py-0.5 rounded text-[9px] font-black bg-indigo-50 text-indigo-700 border border-indigo-200">POS</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3.5 text-slate-500 whitespace-nowrap">
                                        {{ $o->created_at->format('M d, Y') }}
                                        <span class="block text-[10px] text-slate-400">{{ $o->created_at->format('h:i A') }}</span>
                                    </td>
                                    <td class="px-4 py-3.5 font-semibold text-slate-800 whitespace-nowrap">
                                        {{ $o->items->sum('quantity') }} items
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-black text-slate-900 whitespace-nowrap">
                                        {{ format_currency($billAmount) }}
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-bold text-emerald-700 whitespace-nowrap">
                                        {{ format_currency($paidAmount) }}
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-black whitespace-nowrap {{ $pendingAmount > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                                        {{ format_currency($pendingAmount) }}
                                    </td>
                                    <td class="px-4 py-3.5 whitespace-nowrap">
                                        @if($o->payment_status === 'verified')
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                Paid
                                            </span>
                                        @elseif($o->payment_status === 'partial')
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                                Partial Udhar
                                            </span>
                                        @elseif($o->payment_status === 'unpaid')
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-50 text-rose-700 border border-rose-200">
                                                Full Udhar
                                            </span>
                                        @elseif($o->payment_status === 'pending_verification')
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                                Pending Review
                                            </span>
                                        @else
                                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600">
                                                {{ ucfirst($o->payment_status ?? 'Unpaid') }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3.5 text-right whitespace-nowrap">
                                        <a href="{{ route('admin.orders.show', $o) }}" class="px-2.5 py-1 bg-white hover:bg-slate-50 border border-slate-300 rounded-lg text-xs font-bold text-slate-700 hover:text-sky-600 transition shadow-2xs">
                                            View
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="px-5 py-12 text-center text-slate-400">
                                        No orders recorded for this customer in the selected filter.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Udhar Repayment Ledger Table -->
            <div class="bg-white rounded-2xl shadow-xs border border-slate-200/90 overflow-hidden">
                <div class="p-5 border-b border-slate-100 flex items-center justify-between">
                    <div>
                        <h3 class="text-sm font-bold text-slate-900 uppercase tracking-wide">Udhar Repayment History</h3>
                        <p class="text-[11px] text-slate-400">Record of every udhar payment returned by this customer</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        {{ $udharPayments->count() }} Payments
                    </span>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs text-slate-600">
                        <thead class="bg-slate-50/80 uppercase text-[10px] text-slate-500 font-bold tracking-wider border-b border-slate-200/80">
                            <tr>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3 text-right">Amount Returned</th>
                                <th class="px-4 py-3">Method</th>
                                <th class="px-4 py-3">Balance Change</th>
                                <th class="px-4 py-3">Applied Orders</th>
                                <th class="px-4 py-3">Received By</th>
                                <th class="px-4 py-3">Notes</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse($udharPayments as $p)
                                <tr class="hover:bg-slate-50/60 transition">
                                    <td class="px-4 py-3.5 font-semibold text-slate-800 whitespace-nowrap">
                                        {{ $p->payment_date?->format('M d, Y') ?? $p->created_at->format('M d, Y') }}
                                        <span class="block text-[10px] text-slate-400">{{ $p->created_at->format('h:i A') }}</span>
                                    </td>
                                    <td class="px-4 py-3.5 text-right font-black text-emerald-700 whitespace-nowrap">
                                        + {{ format_currency($p->amount) }}
                                    </td>
                                    <td class="px-4 py-3.5 whitespace-nowrap">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-700 uppercase">
                                            {{ str_replace('_', ' ', $p->payment_method) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3.5 whitespace-nowrap text-[11px]">
                                        <span class="text-slate-500">{{ format_currency($p->previous_pending) }}</span>
                                        <span class="mx-1 text-slate-400">&rarr;</span>
                                        <span class="font-black {{ (float) $p->remaining_pending > 0 ? 'text-rose-600' : 'text-emerald-600' }}">
                                            {{ format_currency($p->remaining_pending) }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3.5 text-[11px]">
                                        @if(!empty($p->allocated_orders))
                                            <div class="flex flex-wrap gap-1">
                                                @foreach($p->allocated_orders as $alloc)
                                                    <span class="px-1.5 py-0.5 rounded bg-sky-50 text-sky-700 border border-sky-200 font-mono text-[10px]">
                                                        {{ $alloc['order_number'] ?? ('#' . ($alloc['order_id'] ?? '')) }}: {{ format_currency($alloc['applied'] ?? 0) }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        @elseif($p->order)
                                            <span class="font-mono text-sky-600 font-bold">{{ $p->order->order_number }}</span>
                                        @else
                                            <span class="text-slate-400">-</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3.5 text-slate-700 font-semibold whitespace-nowrap">
                                        {{ $p->receivedBy?->name ?? 'System' }}
                                    </td>
                                    <td class="px-4 py-3.5 text-slate-500 max-w-xs truncate">
                                        {{ $p->notes ?: '-' }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-5 py-10 text-center text-slate-400">
                                        No udhar repayments recorded yet.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

        </div>
    </div>
</div>
@endsection
