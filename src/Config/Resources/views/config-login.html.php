<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ pageTitle }}</title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #101418; --panel: #161c22; --panel-2: #1c242c;
            --border: #2a333d; --text: #e6ebf0; --muted: #8b98a5;
            --accent: #4f9cf7; --danger: #e05d5d; --radius: 12px;
        }
        [data-theme="light"] {
            color-scheme: light;
            --bg: #f2f5f8; --panel: #ffffff; --panel-2: #eef2f6;
            --border: #d4dce4; --text: #1c2530; --muted: #5c6b7a;
            --accent: #2b7fd4; --danger: #c74a4a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            background: var(--bg); color: var(--text);
            font: 14px/1.5 "Segoe UI", system-ui, sans-serif;
        }
        .login-card {
            background: var(--panel); border: 1px solid var(--border); border-radius: var(--radius);
            width: 340px; padding: 28px 26px; box-shadow: 0 12px 32px rgba(0,0,0,.25);
        }
        .brand { display: flex; align-items: center; gap: 8px; margin-bottom: 4px; }
        .brand b { font-weight: 600; font-size: 16px; }
        .brand span { color: var(--accent); }
        .badge { background: var(--panel-2); border: 1px solid var(--border);
            color: var(--muted); border-radius: 999px; padding: 1px 9px; font-size: 11px; }
        .login-card h1 { font-size: 15px; font-weight: 500; color: var(--muted); margin: 0 0 18px; }
        label { display: block; color: var(--muted); font-size: 12.5px; margin-bottom: 4px; }
        input {
            width: 100%; background: var(--panel-2); border: 1px solid var(--border); color: var(--text);
            border-radius: 8px; padding: 9px 11px; font: inherit; margin-bottom: 14px;
        }
        input:focus { outline: 1px solid var(--accent); }
        .btn {
            width: 100%; background: var(--accent); color: #fff; border: none;
            border-radius: 8px; padding: 10px; font: inherit; cursor: pointer;
        }
        .btn:hover { filter: brightness(1.08); }
        .flash { border: 1px solid var(--border); border-left: 3px solid var(--danger);
            border-radius: 8px; padding: 8px 12px; margin-bottom: 14px; font-size: 13px; }
        .theme-toggle { display: inline-flex; align-items: center; gap: 7px; cursor: pointer;
            color: var(--muted); font-size: 12.5px; user-select: none; margin-top: 16px; }
        .theme-toggle .switch { width: 34px; height: 18px; border-radius: 999px;
            background: var(--border); position: relative; transition: background .15s; }
        .theme-toggle .switch::after { content: ""; position: absolute; top: 2px; left: 2px;
            width: 14px; height: 14px; border-radius: 50%; background: var(--text); transition: left .15s; }
        [data-theme="light"] .theme-toggle .switch { background: var(--accent); }
        [data-theme="light"] .theme-toggle .switch::after { left: 18px; }
        .theme-row { text-align: center; }
    </style>
</head>
<body>
<script>
(function () {
    var stored = null;
    try { stored = localStorage.getItem('zara-theme'); } catch (e) {}
    if (stored === 'light' || stored === 'dark') {
        document.documentElement.setAttribute('data-theme', stored);
    }
})();
</script>
<div class="login-card">
    <div class="brand"><b><span>Zara</span> Config</b><span class="badge">DEV</span></div>
    <h1>Sign in with your Studio credentials</h1>

    {% if flashError is not empty %}
        <div class="flash"><span>{{ flashError }}</span></div>
    {% endif %}

    <form method="post" action="{{ loginUrl }}">
        <input type="hidden" name="{{ csrfFieldName }}" value="{{ csrfToken }}">
        <label for="username">Username</label>
        <input id="username" name="username" autocomplete="username" required>
        <label for="password">Password</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button class="btn" type="submit">Sign in</button>
    </form>
    <div class="theme-row">
        <label class="theme-toggle">
            <span>Light</span><span class="switch"></span><span>Dark</span>
        </label>
    </div>
</div>
<script>
(function () {
    var toggle = document.querySelector('.theme-toggle');
    if (!toggle) { return; }
    toggle.addEventListener('click', function () {
        var el = document.documentElement;
        var next = el.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
        el.setAttribute('data-theme', next);
        try { localStorage.setItem('zara-theme', next); } catch (e) {}
    });
})();
</script>
</body>
</html>
