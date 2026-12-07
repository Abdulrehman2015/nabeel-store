<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>404 - Page Not Found | {{ store_name() }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen flex items-center justify-center p-4">
    <div class="max-w-md w-full bg-slate-900/90 border border-slate-800 rounded-3xl p-8 text-center shadow-2xl space-y-5">
        <div class="text-6xl font-black text-amber-400 tracking-tight">404</div>
        <div class="inline-block px-3 py-1 rounded-full bg-slate-800 border border-slate-700 text-[11px] font-bold uppercase tracking-wider text-slate-300">
            Page Not Found
        </div>
        <h1 class="text-xl font-bold text-white">The page you are looking for could not be found.</h1>
        <p class="text-xs text-slate-400 leading-relaxed">
            It may have been moved or removed. Your shopping cart and account data remain completely safe.
        </p>
        <div class="flex flex-wrap items-center justify-center gap-3 pt-2">
            <a href="{{ url('/') }}" class="px-4 py-2.5 bg-amber-400 hover:bg-amber-300 text-slate-950 rounded-xl text-xs font-black transition">
                Back to Home
            </a>
            <a href="{{ route('products.index') }}" class="px-4 py-2.5 bg-slate-800 hover:bg-slate-700 text-white border border-slate-700 rounded-xl text-xs font-bold transition">
                Browse Products
            </a>
            @if(auth()->check() && auth()->user()->isStaff())
                <a href="{{ route('admin.products.index') }}" class="px-4 py-2.5 bg-sky-600 hover:bg-sky-500 text-white rounded-xl text-xs font-bold transition">
                    Admin Products
                </a>
            @endif
        </div>
    </div>
</body>
</html>
