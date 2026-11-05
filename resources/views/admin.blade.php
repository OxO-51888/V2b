<!DOCTYPE html>
<html>

<head>
    <link rel="stylesheet" href="/assets/admin/components.chunk.css?v={{$version}}">
    <link rel="stylesheet" href="/assets/admin/umi.css?v={{$version}}">
    <link rel="stylesheet" href="/assets/admin/custom.css?v={{$version}}-{{filemtime(public_path('assets/admin/custom.css'))}}">
    <link rel="stylesheet" href="/assets/admin/rule-cards.css?v={{$version}}-{{filemtime(public_path('assets/admin/rule-cards.css'))}}">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no">
    <title>{{$title}}</title>
    <!-- <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Nunito+Sans:300,400,400i,600,700"> -->
    <script>window.routerBase = "/";</script>
    <script>
        window.settings = {
            title: @json($title),
            theme: {
                sidebar: '{{$theme_sidebar}}',
                header: '{{$theme_header}}',
                color: '{{$theme_color}}',
            },
            version: '{{$version}}',
            background_url: '{{$background_url}}',
            logo: '{{$logo}}',
            secure_path: '{{$secure_path}}',
            admin_dashboard_privacy: {{ (int) config('v2board.admin_dashboard_privacy', 0) }}
        }
    </script>
</head>

<body>
<div id="root"></div>
<script src="/assets/admin/dashboard-privacy.js?v={{filemtime(public_path('assets/admin/dashboard-privacy.js'))}}"></script>
<script src="/assets/admin/admin-branding.js?v={{filemtime(public_path('assets/admin/admin-branding.js'))}}"></script>
<script src="/assets/admin/vendors.async.js?v={{$version}}"></script>
<script src="/assets/admin/components.async.js?v={{$version}}"></script>
@if(config('panel_modules.enabled'))
<link rel="stylesheet" href="/assets/admin/panel-modules.css?v={{filemtime(public_path('assets/admin/panel-modules.css'))}}">
<script src="/assets/admin/panel-modules.js?v={{filemtime(public_path('assets/admin/panel-modules.js'))}}"></script>
@endif
    <link rel="stylesheet" href="/assets/admin/runtime-monitor.css?v={{ filemtime(public_path('assets/admin/runtime-monitor.css')) }}">
    <script src="/assets/admin/runtime-monitor.js?v={{ filemtime(public_path('assets/admin/runtime-monitor.js')) }}"></script>
<script src="/assets/admin/umi.js?v={{$version}}-{{filemtime(public_path('assets/admin/umi.js'))}}"></script>
</body>

</html>

