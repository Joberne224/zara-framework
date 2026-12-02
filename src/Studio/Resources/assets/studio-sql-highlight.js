(() => {
    'use strict';

    const keywords = new Set((
        'ALL AND ANY AS ASC BETWEEN BY CASE CAST CHECK COLLATE COLUMN CONSTRAINT CREATE CROSS CURRENT_DATE '
        + 'CURRENT_TIME CURRENT_TIMESTAMP DATABASE DEFAULT DELETE DESC DISTINCT DROP ELSE END EXISTS FALSE FETCH '
        + 'FOR FOREIGN FROM FULL GRANT GROUP HAVING IN INDEX INNER INSERT INTERSECT INTO IS JOIN KEY LEFT LIKE LIMIT '
        + 'NOT NULL OFFSET ON OR ORDER OUTER OVER PARTITION PRIMARY REFERENCES RIGHT ROLLBACK ROW SELECT SET TABLE '
        + 'THEN TRUE UNION UNIQUE UPDATE USING VALUES WHEN WHERE WITH RETURNING CONFLICT DO TRUNCATE ALTER ADD DATABASE '
        + 'REPLACE SHOW DESCRIBE EXPLAIN BEGIN COMMIT TRANSACTION SAVEPOINT RELEASE CASCADE RESTRICT MATERIALIZED VIEW '
        + 'BOOLEAN INT INTEGER BIGINT DECIMAL NUMERIC REAL TEXT VARCHAR CHAR DATE TIME TIMESTAMP JSON JSONB SERIAL'
    ).split(/\s+/));

    const escapeHtml = value => value.replace(/[&<>]/g, character => ({'&': '&amp;', '<': '&lt;', '>': '&gt;'}[character]));
    const tokenPattern = /--[^\r\n]*|#[^\r\n]*|\/\*[\s\S]*?\*\/|\$[A-Za-z_][A-Za-z0-9_]*\$[\s\S]*?\$[A-Za-z_][A-Za-z0-9_]*\$|'(?:''|\\.|[^'])*'|"(?:""|\\.|[^"])*"|`(?:``|[^`])*`|\b[A-Za-z_][A-Za-z0-9_$]*\b|\b\d+(?:\.\d+)?\b|<>|!=|<=|>=|:=|[-+*/%=<>]/g;

    const highlight = text => {
        let html = '', position = 0, match;
        tokenPattern.lastIndex = 0;
        while ((match = tokenPattern.exec(text)) !== null) {
            html += escapeHtml(text.slice(position, match.index));
            const token = match[0];
            let kind = '';
            if (/^(?:--|#|\/\*)/.test(token)) kind = 'comment';
            else if (/^(?:'|"|`|\$[A-Za-z_])/.test(token)) kind = 'string';
            else if (/^\d/.test(token)) kind = 'number';
            else if (/^(?:<>|!=|<=|>=|:=|[-+*/%=<>])$/.test(token)) kind = 'operator';
            else if (keywords.has(token.toUpperCase())) kind = 'keyword';
            else if (/^[A-Za-z_][A-Za-z0-9_$]*$/.test(token) && /^\s*\(/.test(text.slice(tokenPattern.lastIndex))) kind = 'function';
            html += kind ? `<span class="sql-${kind}">${escapeHtml(token)}</span>` : escapeHtml(token);
            position = tokenPattern.lastIndex;
        }
        return html + escapeHtml(text.slice(position)) + '\n';
    };

    document.querySelectorAll('[data-sql-highlight]').forEach(editor => {
        const textarea = editor.querySelector('textarea');
        const pre = editor.querySelector('pre');
        if (!textarea || !pre) return;

        const render = () => {
            const language = editor.dataset.sqlHighlight;
            const format = document.getElementById('import-format')?.value;
            const sqlLike = /^\s*(?:(?:--|#)[^\r\n]*(?:\r?\n|$)|\/\*[\s\S]*?\*\/\s*)*(?:SELECT|INSERT|UPDATE|DELETE|WITH|CREATE|ALTER|DROP|TRUNCATE|REPLACE|BEGIN|COMMIT|PRAGMA|EXPLAIN)\b/i.test(textarea.value);
            const active = language === 'always' || (language === 'auto' && (format === 'sql' || (format === 'auto' && sqlLike)));
            editor.classList.toggle('is-sql', active);
            if (active) pre.innerHTML = highlight(textarea.value);
        };

        render();
        textarea.addEventListener('input', render);
        document.getElementById('import-format')?.addEventListener('change', render);
        textarea.addEventListener('scroll', () => {
            pre.scrollTop = textarea.scrollTop;
            pre.scrollLeft = textarea.scrollLeft;
        });
        textarea.addEventListener('keydown', event => {
            if (!editor.classList.contains('is-sql') || event.key !== 'Tab' || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) return;
            event.preventDefault();
            const start = textarea.selectionStart, end = textarea.selectionEnd;
            textarea.setRangeText('    ', start, end, 'end');
            textarea.dispatchEvent(new Event('input', {bubbles: true}));
        });
    });
})();
