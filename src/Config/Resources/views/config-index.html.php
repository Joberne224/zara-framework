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
            --accent: #4f9cf7; --ok: #3fbf7f; --warn: #e0a63c; --danger: #e05d5d;
            --radius: 10px;
        }
        [data-theme="light"] {
            color-scheme: light;
            --bg: #f2f5f8; --panel: #ffffff; --panel-2: #eef2f6;
            --border: #d4dce4; --text: #1c2530; --muted: #5c6b7a;
            --accent: #2b7fd4; --ok: #1f9d5b; --warn: #b7791f; --danger: #c74a4a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; background: var(--bg); color: var(--text);
            font: 14px/1.5 "Segoe UI", system-ui, sans-serif;
            display: flex; min-height: 100vh;
        }
        aside {
            width: 220px; background: var(--panel); border-right: 1px solid var(--border);
            padding: 18px 16px; display: flex; flex-direction: column; gap: 12px;
            position: sticky; top: 0; height: 100vh;
        }
        .brand { display: flex; align-items: center; gap: 8px; font-size: 15px; }
        .brand b { font-weight: 600; }
        .brand span { color: var(--accent); }
        .badge { background: var(--panel-2); border: 1px solid var(--border);
            color: var(--muted); border-radius: 999px; padding: 1px 9px; font-size: 11px; }
        .sidebar-footer { margin-top: auto; color: var(--muted); font-size: 12.5px; }
        .sidebar-footer a { color: var(--muted); }
        .theme-toggle { display: inline-flex; align-items: center; gap: 8px; cursor: pointer;
            color: var(--muted); font-size: 13px; user-select: none; }
        .theme-toggle .switch { width: 34px; height: 18px; border-radius: 999px;
            background: var(--border); position: relative; transition: background .15s; }
        .theme-toggle .switch::after { content: ""; position: absolute; top: 2px; left: 2px;
            width: 14px; height: 14px; border-radius: 50%; background: var(--text); transition: left .15s; }
        [data-theme="light"] .theme-toggle .switch { background: var(--accent); }
        [data-theme="light"] .theme-toggle .switch::after { left: 18px; }
        main { flex: 1; padding: 24px 28px 64px; max-width: 980px; }
        header.page { display: flex; align-items: center; gap: 12px; margin-bottom: 6px; }
        header.page h1 { font-size: 20px; font-weight: 600; margin: 0; }
        p.sub { color: var(--muted); margin: 0 0 20px; font-size: 13px; }
        .env-path { font-family: Consolas, "Cascadia Mono", monospace; font-size: 12px;
            background: var(--panel-2); border: 1px solid var(--border); border-radius: 6px; padding: 1px 6px; }
        .flash { background: var(--panel); border: 1px solid var(--border);
            border-left: 3px solid var(--ok); border-radius: var(--radius);
            padding: 10px 14px; margin-bottom: 16px; }
        .flash-error { border-left-color: var(--danger); }
        .file-errors { background: var(--panel); border: 1px solid var(--border);
            border-left: 3px solid var(--warn); border-radius: var(--radius);
            padding: 12px 14px; margin-bottom: 16px; }
        .file-errors h2 { font-size: 13px; margin: 0 0 6px; }
        .file-errors p { margin: 2px 0; font-size: 13px; }
        .group { margin-bottom: 26px; }
        .group-head { display: flex; justify-content: space-between; align-items: baseline; margin-bottom: 8px; }
        .group-head h2 { font-size: 15px; font-weight: 600; margin: 0; }
        .group-head .count { color: var(--muted); font-size: 12px; }
        .card { background: var(--panel); border: 1px solid var(--border);
            border-radius: var(--radius); overflow: hidden; }
        .row { display: flex; align-items: center; gap: 12px; padding: 9px 14px;
            border-bottom: 1px solid var(--border); }
        .row:last-child { border-bottom: 0; }
        .row .key { font-family: Consolas, "Cascadia Mono", monospace; font-size: 12.5px;
            min-width: 220px; }
        .row.readonly .key { color: var(--muted); }
        .row .val { flex: 1; display: flex; align-items: center; gap: 8px; }
        .masked { color: var(--muted); letter-spacing: 2px; }
        input[type="text"], input[name="value"], input[name="key"], input[name="confirmation"], input[name="username"], input[name="password"] {
            background: var(--panel-2); border: 1px solid var(--border); color: var(--text);
            border-radius: 8px; padding: 7px 10px; font: inherit;
        }
        input:focus { outline: 1px solid var(--accent); }
        .btn { background: var(--panel-2); color: var(--text); border: 1px solid var(--border);
            border-radius: 8px; padding: 7px 13px; font: inherit; cursor: pointer; }
        .btn:hover { border-color: var(--accent); }
        .btn-save { background: var(--accent); border-color: var(--accent); color: #fff; }
        .btn-danger { background: transparent; border-color: var(--danger); color: var(--danger); }
        .tag { display: inline-block; border-radius: 999px; padding: 1px 9px; font-size: 11.5px;
            background: var(--panel-2); color: var(--muted); border: 1px solid var(--border); white-space: nowrap; }
        .tag-secret { color: var(--warn); }
        .tag-enum, .tag-url, .tag-int, .tag-bool, .tag-string { color: var(--accent); }
        .tag-commented { color: var(--muted); font-style: italic; }
        .danger-zone { background: var(--panel); border: 1px solid var(--border);
            border-left: 3px solid var(--danger); border-radius: var(--radius); padding: 14px; }
        .danger-zone h2 { font-size: 14px; margin: 0 0 6px; }
        .danger-zone p { color: var(--muted); font-size: 13px; margin: 0 0 10px; }
        .backup-list { margin: 10px 0 0; padding-left: 18px; color: var(--muted); font-size: 12px; }
        .backup-list li { font-family: Consolas, "Cascadia Mono", monospace; }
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
<aside>
    <div class="brand"><b><span>Zara</span> Config</b><span class="badge">DEV</span></div>
    <label class="theme-toggle">
        <span>Light</span><span class="switch"></span><span>Dark</span>
    </label>
    <div class="sidebar-footer">
        Signed in as <b>{{ signedInAs }}</b><br>
        <a href="{{ logoutUrl }}">Sign out</a>
    </div>
</aside>
<main>
    <header class="page">
        <h1>Configuration</h1>
        <span class="badge">development environment</span>
    </header>
    <p class="sub">
        File <span class="env-path">.env</span> — atomic writes, automatic backup before
        every change, sensitive values masked.
    </p>

    {% if flashSuccess is not empty %}
        <div class="flash"><span>{{ flashSuccess }}</span></div>
    {% endif %}
    {% if flashError is not empty %}
        <div class="flash flash-error"><span>{{ flashError }}</span></div>
    {% endif %}

    {% if fileErrors is not empty %}
        <div class="file-errors">
            <h2>File validation</h2>
            {% for error in fileErrors %}<p>{{ error }}</p>{% endfor %}
        </div>
    {% endif %}

    {% for section in sections %}
        <section class="group">
            <div class="group-head">
                <h2>{{ section.name }}</h2>
                <span class="count">{{ section.count }} keys</span>
            </div>
            <div class="card">
                {% for row in section.rows %}
                    <div class="row {% if row.masked %}secret{% endif %} {% if not row.editable %}readonly{% endif %}">
                        <span class="key">{{ row.key }}</span>
                        <span class="val">
                            {% if row.masked %}
                                <span class="masked">••••••••••••</span>
                                {% if row.editable %}
                                    <form method="post" action="{{ row.url }}" style="display:flex;gap:8px;">
                                        <input type="hidden" name="{{ csrfFieldName }}" value="{{ csrfToken }}">
                                        <input type="hidden" name="key" value="{{ row.key }}">
                                        <input type="password" name="value" placeholder="new value" autocomplete="off">
                                        <button class="btn" type="submit">Replace</button>
                                    </form>
                                {% endif %}
                            {% elseif row.editable %}
                                <form method="post" action="{{ row.url }}" style="display:flex;gap:8px;">
                                    <input type="hidden" name="{{ csrfFieldName }}" value="{{ csrfToken }}">
                                    <input type="hidden" name="key" value="{{ row.key }}">
                                    <input type="text" name="value" value="{{ row.value }}">
                                    <button class="btn btn-save" type="submit">Save</button>
                                </form>
                            {% else %}
                                {% if row.commented %}(commented out){% else %}{{ row.value }}{% endif %}
                            {% endif %}
                        </span>
                        <span class="tag tag-{{ row.typeTag }}">{{ row.typeLabel }}</span>
                    </div>
                {% endfor %}
            </div>
        </section>
    {% endfor %}

    <section class="group">
        <div class="group-head"><h2>Add a key</h2></div>
        <form method="post" action="{{ createUrl }}" class="card" style="padding:12px;display:flex;gap:8px;">
            <input type="hidden" name="{{ csrfFieldName }}" value="{{ csrfToken }}">
            <input name="key" placeholder="KEY_NAME" pattern="[A-Za-z_][A-Za-z0-9_]{0,62}" required>
            <input name="value" placeholder="value" required>
            <button class="btn btn-save" type="submit">Create</button>
        </form>
    </section>

    <section class="danger-zone">
        <h2>Restore the latest backup</h2>
        <p>
            Overwrites the current <span class="env-path">.env</span> with the most recent
            backup. A backup of the current file is taken before restoring.
        </p>
        <form method="post" action="{{ restoreUrl }}" style="display:flex;gap:8px;">
            <input type="hidden" name="{{ csrfFieldName }}" value="{{ csrfToken }}">
            <input name="confirmation" placeholder='type "restore"' required autocomplete="off">
            <button class="btn btn-danger" type="submit">Restore</button>
        </form>
        {% if backups is not empty %}
            <ul class="backup-list">
                {% for backup in backups %}<li>{{ backup }}</li>{% endfor %}
            </ul>
        {% endif %}
    </section>
</main>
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
