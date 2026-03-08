<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'Audit Log') — Auditor</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: system-ui, -apple-system, sans-serif; background: #f8fafc; color: #1e293b; }
        .container { max-width: 1200px; margin: 0 auto; padding: 1.5rem; }
        nav { background: #1e293b; padding: 1rem 1.5rem; }
        nav a { color: #94a3b8; text-decoration: none; font-weight: 500; }
        nav a:hover { color: #fff; }
        nav .brand { color: #fff; font-size: 1.1rem; font-weight: 700; margin-right: 1.5rem; }
        h1 { font-size: 1.5rem; font-weight: 700; margin-bottom: 1.25rem; }
        h2 { font-size: 1.15rem; font-weight: 600; margin-bottom: 0.75rem; }
        table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 0.5rem; overflow: hidden; box-shadow: 0 1px 3px rgba(0,0,0,.07); }
        th { background: #f1f5f9; text-align: left; padding: 0.75rem 1rem; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b; }
        td { padding: 0.75rem 1rem; border-top: 1px solid #e2e8f0; font-size: 0.9rem; vertical-align: top; }
        tr:hover td { background: #f8fafc; }
        a { color: #2563eb; text-decoration: none; }
        a:hover { text-decoration: underline; }
        .badge { display: inline-block; padding: 0.2em 0.55em; border-radius: 0.3rem; font-size: 0.75rem; font-weight: 600; }
        .badge-insert { background: #dcfce7; color: #15803d; }
        .badge-update { background: #fef9c3; color: #854d0e; }
        .badge-remove { background: #fee2e2; color: #b91c1c; }
        .badge-associate { background: #dbeafe; color: #1d4ed8; }
        .badge-dissociate { background: #ede9fe; color: #6d28d9; }
        .pagination { display: flex; gap: 0.5rem; align-items: center; margin-top: 1.25rem; }
        .pagination a, .pagination span { padding: 0.4rem 0.8rem; border: 1px solid #e2e8f0; border-radius: 0.375rem; font-size: 0.875rem; }
        .pagination a:hover { background: #f1f5f9; text-decoration: none; }
        .pagination .current { background: #2563eb; color: #fff; border-color: #2563eb; }
        .empty { text-align: center; color: #64748b; padding: 3rem 1rem; }
        .breadcrumb { font-size: 0.875rem; color: #64748b; margin-bottom: 1rem; }
        .breadcrumb a { color: #2563eb; }
        pre { white-space: pre-wrap; word-break: break-all; font-size: 0.8rem; }
    </style>
</head>
<body>
<nav>
    <a href="{{ route('auditor.index') }}" class="brand">Auditor</a>
    <a href="{{ route('auditor.index') }}">Entities</a>
</nav>
<div class="container">
    @yield('content')
</div>
</body>
</html>
