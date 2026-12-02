/**
 * Zara Studio — native SQL syntax analyzer.
 *
 * Runs entirely in the browser: a small hand-written lexer and a recursive-
 * descent parser that produce diagnostics (code, severity, message, position,
 * suggestion) for the SQL editor. No third-party libraries, no network calls,
 * no eval — analysis is strictly local and never touches the SQL engine.
 *
 * Scope: an assistance layer for SELECT, INSERT, UPDATE, DELETE, CREATE,
 * ALTER, DROP, TRUNCATE, SHOW, DESCRIBE, EXPLAIN, USE, CTEs and common
 * expressions. It validates structure, not semantics: unknown tables/columns
 * are the database's job.
 *
 * Exposed API:
 *   StudioSqlAnalyzer.analyze(text, { dialect }) -> { diagnostics: [...] }
 *   StudioSqlAnalyzer.tokenize(text, { dialect }) -> { tokens, errors }
 */
(() => {
    'use strict';

    // ------------------------------------------------------------------
    // Dialects
    // ------------------------------------------------------------------
    const DIALECTS = {
        mysql: {
            hashComments: true,
            backslashEscapes: true,
            backtickQuotes: true,
            positionalParams: true,
            namedParams: false,
            atVars: true,
            doubleColons: false,
        },
        postgres: {
            hashComments: false,
            backslashEscapes: false,
            backtickQuotes: false,
            positionalParams: true,
            namedParams: false,
            atVars: false,
            doubleColons: true,
        },
        sqlite: {
            hashComments: false,
            backslashEscapes: false,
            backtickQuotes: true,
            positionalParams: true,
            namedParams: true,
            atVars: false,
            doubleColons: false,
        },
    };

    const KEYWORDS = new Set((
        'SELECT FROM WHERE INSERT INTO VALUES UPDATE SET DELETE CREATE TABLE INDEX VIEW DATABASE SCHEMA '
        + 'ALTER DROP TRUNCATE SHOW DESCRIBE DESC EXPLAIN ANALYZE USE AS ON JOIN INNER LEFT RIGHT FULL '
        + 'OUTER CROSS UNION ALL DISTINCT AND OR NOT NULL LIKE BETWEEN IN IS EXISTS CASE WHEN THEN ELSE END '
        + 'CAST ASC ORDER GROUP BY HAVING LIMIT OFFSET WITH RECURSIVE PRIMARY KEY FOREIGN REFERENCES '
        + 'CONSTRAINT UNIQUE DEFAULT CHECK AUTO_INCREMENT COLLATE CHARACTER CHARSET COMMENT ENGINE UNSIGNED '
        + 'ZEROFILL IF IGNORE COLUMN REPLACE BEGIN COMMIT WORK TRANSACTION ROLLBACK SAVEPOINT '
        + 'RELEASE START TRUE FALSE USING EXCEPT INTERSECT ADD MODIFY CHANGE RENAME TO PRAGMA RETURNING '
        + 'GRANT REVOKE CALL '
        + 'OVER PARTITION ROWS RANGE CURRENT_DATE CURRENT_TIME CURRENT_TIMESTAMP DATABASES TABLES '
        + 'LOCK SHARE MODE NOTHING DO CONFLICT TEMPORARY TEMP SEQUENCE TRIGGER '
        + 'INTERVAL YEAR MONTH DAY HOUR MINUTE SECOND MICROSECOND WEEK QUARTER'
    ).split(/\s+/).filter(Boolean));

    // Keywords that close an expression / end a clause, so an implicit alias is
    // never swallowed.
    const CLAUSE_WORDS = new Set([
        'FROM', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'OFFSET', 'UNION', 'EXCEPT',
        'INTERSECT', 'ON', 'JOIN', 'LEFT', 'RIGHT', 'INNER', 'CROSS', 'OUTER', 'FULL',
        'SET', 'VALUES', 'SELECT', 'RETURNING', 'USING', 'WINDOW', 'INTO', 'FOR',
    ]);
    const STATEMENT_STARTS = new Set([
        'SELECT', 'WITH', 'INSERT', 'REPLACE', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP',
        'TRUNCATE', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'USE', 'BEGIN', 'START', 'COMMIT',
        'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'SET', 'PRAGMA',
    ]);
    const MAX_DIAGNOSTICS = 25;
    const MAX_TOKENS = 200000;
    const MAX_INPUT_BYTES = 262144;

    // ------------------------------------------------------------------
    // Stage A — Lexer
    // ------------------------------------------------------------------
    const OPERATORS = [
        '<=>', '->>', '->', '<<', '>>', '<>', '!=', '>=', '<=', ':=', '||',
        '+', '-', '*', '/', '%', '=', '<', '>', '~', '^', '&', '|', '!',
    ];
    const isIdentStart = (code) =>
        (code >= 97 && code <= 122) || (code >= 65 && code <= 90) || code === 95 || code === 36 || code >= 128;
    const isIdentPart = (code) => isIdentStart(code) || (code >= 48 && code <= 57);

    function lexDiagnostic(code, severity, message, start, end, suggestion) {
        return { code, severity, message, start, end, suggestion: suggestion || null };
    }

    /** Hand-written scanner. Returns tokens plus lexical diagnostics. */
    function tokenize(text, dialect) {
        const tokens = [];
        const errors = [];
        const n = text.length;
        const push = (type, value, start, end, extra) => {
            tokens.push(Object.assign({
                type,
                value,
                upper: value.toUpperCase(),
                start,
                end,
            }, extra || {}));
        };
        let i = 0;
        while (i < n) {
            if (tokens.length > MAX_TOKENS) {
                errors.push(lexDiagnostic('SQL_TOO_COMPLEX', 'information',
                    'The statement is too large for real-time analysis; execution is unaffected.', i, i + 1));
                break;
            }
            const code = text.charCodeAt(i);
            // Whitespace
            if (code === 32 || code === 9 || code === 10 || code === 13 || code === 12 || code === 11) {
                i += 1;
                continue;
            }
            // Line comments: "-- …" (SQL) and "# …" (MySQL)
            if ((code === 45 && text[i + 1] === '-' && (text[i + 2] === undefined || text[i + 2] === ' ' || text[i + 2] === '\t' || text[i + 2] === '\n' || text[i + 2] === '\r'))
                || (dialect.hashComments && code === 35)) {
                const end = text.indexOf('\n', i);
                i = end === -1 ? n : end + 1;
                continue;
            }
            // Block comment
            if (code === 47 && text[i + 1] === '*') {
                const close = text.indexOf('*/', i + 2);
                if (close === -1) {
                    errors.push(lexDiagnostic('SQL_UNCLOSED_COMMENT', 'error',
                        'A block comment is missing its closing "*/".', i, n, 'Block comments end with */'));
                    break;
                }
                i = close + 2;
                continue;
            }
            // Single-quoted string. Also SQLite/Postgres E'' strings (backslash only for MySQL).
            if (code === 39) {
                const start = i;
                i += 1;
                let closed = false;
                while (i < n) {
                    const c = text[i];
                    if (c === '\\' && dialect.backslashEscapes) { i += 2; continue; }
                    if (c === '\'') {
                        if (text[i + 1] === '\'') { i += 2; continue; }
                        i += 1;
                        closed = true;
                        break;
                    }
                    i += 1;
                }
                if (!closed) {
                    errors.push(lexDiagnostic('SQL_UNCLOSED_STRING', 'error',
                        'A string literal is missing its closing quote.', start, n,
                        'String literals end with a single quote: \'value\''));
                    push('string', text.slice(start, n), start, n, { unclosed: true });
                } else {
                    push('string', text.slice(start, i), start, i);
                }
                continue;
            }
            // Double-quoted string (SQLite) / quoted identifier (all dialects).
            if (code === 34) {
                const start = i;
                i += 1;
                let closed = false;
                while (i < n) {
                    if (text[i] === '"') {
                        if (text[i + 1] === '"') { i += 2; continue; }
                        i += 1;
                        closed = true;
                        break;
                    }
                    i += 1;
                }
                if (!closed) {
                    errors.push(lexDiagnostic('SQL_UNCLOSED_IDENTIFIER', 'error',
                        'A double-quoted identifier is missing its closing quote.', start, n,
                        'Quoted names end with a double quote: "name"'));
                    push('identifier', text.slice(start, n), start, n, { unclosed: true });
                } else {
                    push('identifier', text.slice(start, i), start, i);
                }
                continue;
            }
            // Backtick-quoted identifier (MySQL / SQLite)
            if (code === 96 && dialect.backtickQuotes) {
                const start = i;
                i += 1;
                let closed = false;
                while (i < n) {
                    if (text[i] === '`') {
                        if (text[i + 1] === '`') { i += 2; continue; }
                        i += 1;
                        closed = true;
                        break;
                    }
                    i += 1;
                }
                if (!closed) {
                    errors.push(lexDiagnostic('SQL_UNCLOSED_IDENTIFIER', 'error',
                        'A backtick-quoted identifier is missing its closing backtick.', start, n,
                        'Quoted names end with a backtick: `name`'));
                    push('identifier', text.slice(start, n), start, n, { unclosed: true });
                } else {
                    push('identifier', text.slice(start, i), start, i);
                }
                continue;
            }
            // MySQL @variables
            if (code === 64 && dialect.atVars) {
                const start = i;
                i += 1;
                if (text[i] === '@') i += 1;
                while (i < n && isIdentPart(text.charCodeAt(i))) i += 1;
                push('parameter', text.slice(start, i), start, i);
                continue;
            }
            // Positional parameter '?' (MySQL, SQLite)
            if (code === 63 && dialect.positionalParams) {
                push('parameter', '?', i, i + 1);
                i += 1;
                continue;
            }
            // PostgreSQL dollar-quoted strings and positional parameters ($1)
            if (code === 36 && (dialect.positionalParams || dialect.dollarStrings)) {
                if (dialect.positionalParams) {
                    let j = i + 1;
                    while (j < n && text.charCodeAt(j) >= 48 && text.charCodeAt(j) <= 57) j += 1;
                    if (j > i + 1) {
                        push('parameter', text.slice(i, j), i, j);
                        i = j;
                        continue;
                    }
                }
                let j = i + 1;
                while (j < n && isIdentPart(text.charCodeAt(j))) j += 1;
                if (dialect.dollarStrings && text[j] === '$') {
                    const closeTag = '$' + text.slice(i + 1, j) + '$';
                    const close = text.indexOf(closeTag, j + 1);
                    if (close === -1) {
                        errors.push(lexDiagnostic('SQL_UNCLOSED_STRING', 'error',
                            'A dollar-quoted string is missing its closing tag.', i, n,
                            'Dollar-quoted strings repeat their opening tag: $$value$$ or $tag$value$tag$'));
                        push('string', text.slice(i, n), i, n, { unclosed: true });
                        break;
                    }
                    const end = close + closeTag.length;
                    push('string', text.slice(i, end), i, end);
                    i = end;
                    continue;
                }
            }
            // Named parameters :name (SQLite, PostgreSQL protocols)
            if (code === 58 && dialect.namedParams && isIdentStart(text.charCodeAt(i + 1) || 0)) {
                const start = i;
                i += 1;
                while (i < n && isIdentPart(text.charCodeAt(i))) i += 1;
                push('parameter', text.slice(start, i), start, i);
                continue;
            }
            // PostgreSQL type cast ::
            if (code === 58 && text.charCodeAt(i + 1) === 58) {
                push('operator', '::', i, i + 2);
                i += 2;
                continue;
            }
            // Numbers
            if (code >= 48 && code <= 57) {
                const start = i;
                if (text[i] === '0' && (text[i + 1] === 'x' || text[i + 1] === 'X')) {
                    i += 2;
                    while (i < n && /[0-9a-fA-F]/.test(text[i])) i += 1;
                    push('number', text.slice(start, i), start, i);
                    continue;
                }
                while (i < n && text.charCodeAt(i) >= 48 && text.charCodeAt(i) <= 57) i += 1;
                if (text[i] === '.' && text.charCodeAt(i + 1) >= 48 && text.charCodeAt(i + 1) <= 57) {
                    i += 1;
                    while (i < n && text.charCodeAt(i) >= 48 && text.charCodeAt(i) <= 57) i += 1;
                }
                if (text[i] === 'e' || text[i] === 'E') {
                    let j = i + 1;
                    if (text[j] === '+' || text[j] === '-') j += 1;
                    if (text.charCodeAt(j) >= 48 && text.charCodeAt(j) <= 57) {
                        i = j;
                        while (i < n && text.charCodeAt(i) >= 48 && text.charCodeAt(i) <= 57) i += 1;
                    }
                }
                push('number', text.slice(start, i), start, i);
                continue;
            }
            // Identifiers / keywords (Unicode letters included)
            if (isIdentStart(code)) {
                const start = i;
                while (i < n && isIdentPart(text.charCodeAt(i))) i += 1;
                const value = text.slice(start, i);
                push(KEYWORDS.has(value.toUpperCase()) ? 'keyword' : 'identifier', value, start, i);
                continue;
            }
            // Multi-character operators, then single characters
            let matched = null;
            for (const operator of OPERATORS) {
                if (text.startsWith(operator, i)) { matched = operator; break; }
            }
            if (matched) {
                push('operator', matched, i, i + matched.length);
                i += matched.length;
                continue;
            }
            if (code === 40 || code === 41 || code === 44 || code === 46 || code === 59) {
                push('punct', text[i], i, i + 1);
                i += 1;
                continue;
            }
            // Unknown character
            errors.push(lexDiagnostic('SQL_UNEXPECTED_CHARACTER', 'error',
                'The character "' + text[i] + '" is not valid in an SQL statement.', i, i + 1));
            i += 1;
        }
        return { tokens, errors };
    }

    // ------------------------------------------------------------------
    // Line / column helper
    // ------------------------------------------------------------------
    function lineStarts(text) {
        const starts = [0];
        for (let i = 0; i < text.length; i += 1) {
            if (text[i] === '\n') starts.push(i + 1);
        }
        return starts;
    }
    function positionOf(starts, index) {
        let lo = 0;
        let hi = starts.length - 1;
        while (lo < hi) {
            const mid = (lo + hi + 1) >> 1;
            if (starts[mid] <= index) lo = mid; else hi = mid - 1;
        }
        return { line: lo + 1, column: index - starts[lo] + 1 };
    }

    // ------------------------------------------------------------------
    // Stage B — Parser (recursive descent with recovery)
    // ------------------------------------------------------------------
    const EOF_TOKEN = { type: 'eof', value: '', upper: '', start: 0, end: 0 };

    function valueEnd(token) {
        return token && token.end ? token.end : (token && token.start ? token.start + 1 : 0);
    }
    function describe(token) {
        if (!token) return 'nothing';
        if (token.type === 'eof') return 'the end of the statement';
        const value = token.value.length > 18 ? token.value.slice(0, 15) + '…' : token.value;
        return value;
    }
    function normaliseCode(expected) {
        return String(expected).replace(/[^A-Za-z0-9]+/g, '_').toUpperCase().slice(0, 28);
    }

    class ParseError extends Error {
        constructor(token, code, message, incomplete, suggestion) {
            super(message);
            this.token = token;
            this.code = code;
            this.end = valueEnd(token);
            this.incomplete = incomplete === true;
            this.suggestion = suggestion || null;
        }
    }

    class Parser {
        constructor(text, tokens, dialect) {
            this.text = text;
            this.tokens = tokens;
            this.dialect = dialect;
            this.diagnostics = [];
            this.pos = 0;
            this.parenOpen = new Map(); // start index -> true, for unclosed error context
            this.lineStartsValue = lineStarts(text);
        }

        // --- token stream helpers ----------------------------------------
        peek(offset) {
            return this.tokens[this.pos + (offset || 0)] || EOF_TOKEN;
        }
        next() {
            const token = this.tokens[this.pos];
            if (token) this.pos += 1;
            return token || EOF_TOKEN;
        }
        is(type, value, offset) {
            const token = this.peek(offset);
            if (token.type !== type) return false;
            return value === undefined || token.upper === value || token.value === value;
        }
        isKeyword(value, offset) {
            return this.is('keyword', value, offset);
        }
        isPunct(value, offset) {
            // The single "=" is lexed as an operator; assignments still treat
            // it as structural punctuation.
            return this.is('punct', value, offset) || this.is('operator', value, offset);
        }
        atStatementBoundary() {
            const token = this.peek();
            if (token.type === 'eof') return true;
            if (token.type === 'punct' && token.value === ';') return true;
            return token.type === 'keyword' && STATEMENT_STARTS.has(token.upper);
        }
        atExpressionEnd() {
            const token = this.peek();
            if (token.type === 'eof') return true;
            if (token.type === 'punct' && (token.value === ',' || token.value === ';' || token.value === ')')) return true;
            return token.type === 'keyword' && (CLAUSE_WORDS.has(token.upper)
                || token.upper === 'AND' || token.upper === 'OR' || token.upper === 'THEN'
                || token.upper === 'ELSE' || token.upper === 'WHEN' || token.upper === 'AS' || token.upper === 'END');
        }

        record(error) {
            if (this.diagnostics.length >= MAX_DIAGNOSTICS) return;
            const token = error.token || EOF_TOKEN;
            const position = positionOf(this.lineStartsValue, token.start || 0);
            this.diagnostics.push({
                code: error.code || 'SQL_SYNTAX_ERROR',
                severity: error.incomplete ? 'information' : 'error',
                message: error.message,
                start: token.start || 0,
                end: error.end || (token.start || 0) + 1,
                line: position.line,
                column: position.column,
                suggestion: error.suggestion || null,
            });
        }

        failIncomplete(token, code, message) {
            throw new ParseError(token || this.peek(), code, message, true);
        }
        fail(token, code, message, suggestion) {
            throw new ParseError(token || this.peek(), code, message, false, suggestion);
        }
        expectKeyword(value) {
            if (this.isKeyword(value)) return this.next();
            const token = this.peek();
            if (token.type === 'eof') {
                this.failIncomplete(token, 'SQL_INCOMPLETE', 'The statement ends before the expected ' + value + ' keyword.');
            }
            this.fail(token, 'SQL_EXPECTED_KEYWORD', 'Expected the ' + value + ' keyword but found "' + describe(token) + '".');
        }
        expectPunct(value) {
            if (this.isPunct(value)) return this.next();
            const token = this.peek();
            if (token.type === 'eof') {
                const openParen = value === ')' ? ' that closes the opened "("' : '';
                this.failIncomplete(token, value === ')' ? 'SQL_UNBALANCED_PAREN' : 'SQL_INCOMPLETE',
                    'The statement ends before the "' + value + '"' + openParen + ' it needs.');
            }
            this.fail(token, 'SQL_EXPECTED_TOKEN', 'Expected "' + value + '" but found "' + describe(token) + '".');
        }
        expectName(what) {
            const token = this.peek();
            if (token.type === 'identifier' || token.type === 'string'
                || (token.type === 'keyword' && !STATEMENT_STARTS.has(token.upper) && !CLAUSE_WORDS.has(token.upper))) {
                return this.next().value;
            }
            if (token.type === 'eof') {
                this.failIncomplete(token, 'SQL_INCOMPLETE', 'The statement ends before the expected ' + (what || 'name') + '.');
            }
            this.fail(token, 'SQL_EXPECTED_NAME', 'A ' + (what || 'name') + ' is expected but found "' + describe(token) + '".');
        }
        parseQualifiedName(what) {
            let name = this.expectName(what);
            while (this.isPunct('.') && (this.peek(1).type === 'identifier' || this.peek(1).type === 'string')) {
                this.next();
                name += '.' + this.expectName(what);
            }
            return name;
        }
        skipOptional(value) {
            if (this.isKeyword(value)) this.next();
        }
        skipPair(first, second) {
            if (this.isKeyword(first) && this.isKeyword(second, 1)) {
                this.next();
                this.next();
                return true;
            }
            return false;
        }

        /**
         * Parses every statement in the text. After an error it records its
         * diagnostic and resynchronises so several mistakes can be reported.
         */
        analyzeAll() {
            for (let guard = 0; guard < 5000; guard += 1) {
                while (this.isPunct(';')) this.next();
                if (this.peek().type === 'eof') break;
                const token = this.peek();
                if (token.type === 'keyword' && !STATEMENT_STARTS.has(token.upper)) {
                    this.record(new ParseError(token, 'SQL_UNSUPPORTED_STATEMENT',
                        'The statement "' + token.upper + '" is not recognized by the Studio analyzer yet; execution is unaffected.', false));
                    if (!this.resync()) break;
                    continue;
                }
                const startPosition = this.pos;
                try {
                    this.parseStatement();
                } catch (error) {
                    if (error instanceof ParseError) {
                        if (!this.diagnostics.some((existing) => existing.start === (error.token ? error.token.start : -1) && existing.message === error.message)) {
                            this.record(error);
                        }
                        if (!this.resync()) break;
                    } else {
                        // Analyzer bug or resource limit: stop quietly, the
                        // editor stays usable and execution is unaffected.
                        this.diagnostics.push(lexDiagnostic('SQL_ANALYZER_LIMIT', 'information',
                            'Studio could not check this statement automatically. It can still be executed.', 0, 1));
                        break;
                    }
                }
                if (this.pos === startPosition && this.peek().type !== 'eof') this.next();
            }
            return this.diagnostics;
        }

        /**
         * Skips to the next statement boundary; returns true if anything
         * remains to parse.
         */
        resync() {
            let depth = 0;
            while (this.peek().type !== 'eof') {
                const token = this.peek();
                if (token.type === 'punct') {
                    if (token.value === '(') { depth += 1; this.next(); continue; }
                    if (token.value === ')') { if (depth === 0) { this.next(); continue; } depth -= 1; this.next(); continue; }
                    if (token.value === ';' && depth === 0) { this.next(); return true; }
                    this.next();
                    continue;
                }
                if (depth === 0 && token.type === 'keyword' && STATEMENT_STARTS.has(token.upper)) return true;
                this.next();
            }
            return false;
        }

        // --- statement dispatch ------------------------------------------
        parseStatement() {
            const token = this.peek();
            if (token.type === 'punct' && token.value === '(') {
                this.next();
                this.parseStatementContent();
                this.expectPunct(')');
                this.finishStatement();
                return;
            }
            this.parseStatementContent();
            this.finishStatement();
        }

        /**
         * Dispatches one statement without its terminator. Subquery callers
         * ( IN (SELECT …), EXISTS, derived tables, CTE bodies ) use this
         * directly because they consume the closing ")" themselves.
         */
        parseStatementContent() {
            const token = this.peek();
            const keyword = token.type === 'keyword' ? token.upper : '';
            switch (keyword) {
                case 'SELECT': this.parseSelect(); break;
                case 'WITH': this.parseCteSelect(); break;
                case 'INSERT':
                case 'REPLACE': this.parseInsert(); break;
                case 'UPDATE': this.parseUpdate(); break;
                case 'DELETE': this.parseDelete(); break;
                case 'CREATE': this.parseCreate(); break;
                case 'ALTER': this.parseAlter(); break;
                case 'DROP': this.parseDrop(); break;
                case 'TRUNCATE': this.parseTruncate(); break;
                case 'SHOW': this.parseShow(); break;
                case 'DESCRIBE':
                case 'DESC': this.parseDescribe(); break;
                case 'EXPLAIN': this.parseExplain(); break;
                case 'USE': this.parseUse(); break;
                case 'SET': this.parseSetStatement(); break;
                case 'BEGIN':
                case 'START': this.parseTransactionStart(); break;
                case 'COMMIT':
                case 'ROLLBACK': this.parseTransactionEnd(); break;
                case 'SAVEPOINT': this.next(); this.expectName('savepoint name'); break;
                case 'RELEASE':
                    this.next();
                    this.skipOptional('SAVEPOINT');
                    this.expectName('savepoint name');
                    break;
                case 'PRAGMA': this.parsePragma(); break;
                case '':
                    this.parseExpression();
                    break;
                default:
                    this.next();
                    while (!this.atStatementBoundary()) this.next();
                    break;
            }
        }

        finishStatement() {
            if (this.isPunct(';')) { this.next(); return; }
            if (this.peek().type === 'eof') return;
            const token = this.peek();
            this.fail(token, 'SQL_STRAY_TOKEN', 'Unexpected "' + describe(token) + '" after the end of the statement.');
        }

        parseTransactionStart() {
            this.next();
            this.skipOptional('TRANSACTION');
            this.skipOptional('WORK');
            while (this.peek().type === 'keyword' && !this.atStatementBoundary()) this.next();
        }
        parseTransactionEnd() {
            this.next();
            while (!this.atStatementBoundary()) this.next();
        }
        parsePragma() {
            this.next();
            this.expectName('pragma name');
            if (this.isPunct('(')) {
                this.next();
                if (this.isPunct(')')) {
                    this.fail(this.peek(), 'SQL_EMPTY_PAREN', 'An expression is expected inside the parentheses.');
                }
                this.parseExpression();
                this.expectPunct(')');
            } else if (this.isPunct('=')) {
                this.next();
                this.parseExpression();
            } else if (this.isKeyword('ON') || this.isKeyword('OFF')) {
                this.next();
            }
        }
        parseUse() {
            this.next();
            this.expectName('database name');
            while (!this.atStatementBoundary()) this.next();
        }
        parseDescribe() {
            this.next();
            this.parseQualifiedName('table or column name');
            while (!this.atStatementBoundary()) this.next();
        }
        parseExplain() {
            this.next();
            while (this.isKeyword('ANALYZE') || this.isKeyword('VERBOSE') || this.isKeyword('FORMAT') || this.isKeyword('JSON')) this.next();
            const token = this.peek();
            if (this.isKeyword('SELECT') || this.isKeyword('WITH') || this.isKeyword('INSERT')
                || this.isKeyword('UPDATE') || this.isKeyword('DELETE') || this.isPunct('(')) {
                this.parseStatement();
                return;
            }
            if (token.type === 'eof') {
                this.failIncomplete(token, 'SQL_INCOMPLETE', 'The statement to explain is missing after EXPLAIN.');
            }
            // EXPLAIN table_name (DESCRIBE form).
            this.parseQualifiedName('table name');
            while (!this.atStatementBoundary()) this.next();
        }
        parseShow() {
            // Deliberately permissive: SHOW syntax varies by driver.
            this.next();
            let words = 0;
            while (!this.atStatementBoundary()) {
                const token = this.next();
                if (token.type !== 'identifier' && token.type !== 'keyword' && token.type !== 'string' && token.type !== 'number') {
                    this.fail(token, 'SQL_SHOW_SYNTAX', 'Unexpected "' + describe(token) + '" in the SHOW statement.');
                }
                words += 1;
            }
            void this;
        }
        parseTruncate() {
            this.next();
            this.skipOptional('TABLE');
            this.expectName('table name');
            while (!this.atStatementBoundary()) this.next();
        }

        parseDrop() {
            this.next();
            if (!this.isKeyword('TABLE') && !this.isKeyword('INDEX') && !this.isKeyword('VIEW')
                && !this.isKeyword('DATABASE') && !this.isKeyword('SCHEMA') && !this.isKeyword('TRIGGER')
                && !this.isKeyword('SEQUENCE') && !this.isKeyword('TEMPORARY') && !this.isKeyword('MATERIALIZED')) {
                this.fail(this.peek(), 'SQL_DROP_TARGET',
                    'DROP needs a target such as TABLE, INDEX, VIEW or DATABASE, but found "' + describe(this.peek()) + '".');
            }
            this.skipOptional('TABLE');
            this.skipOptional('INDEX');
            this.skipOptional('VIEW');
            this.skipOptional('DATABASE');
            this.skipOptional('SCHEMA');
            this.skipOptional('TRIGGER');
            this.skipOptional('SEQUENCE');
            if (this.isKeyword('IF')) {
                this.next();
                this.skipOptional('NOT');
                this.skipOptional('EXISTS');
            }
            for (;;) {
                if (this.atStatementBoundary()) {
                    this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'The DROP statement needs a name.');
                }
                this.parseQualifiedName('object name');
                if (this.isKeyword('ON')) { // DROP INDEX name ON table
                    this.next();
                    this.parseQualifiedName('table name');
                }
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
            while (!this.atStatementBoundary()) this.next();
        }

        parseCreate() {
            this.next();
            while (this.isKeyword('TEMPORARY') || this.isKeyword('MATERIALIZED')) this.next();
            if (this.isKeyword('OR')) {
                this.next();
                if (!this.isKeyword('REPLACE')) {
                    this.fail(this.peek(), 'SQL_EXPECTED_KEYWORD', 'Expected REPLACE after OR in CREATE OR REPLACE.');
                }
                this.next();
            }
            if (this.isKeyword('TABLE')) { this.next(); this.parseCreateTable(); return; }
            if (this.isKeyword('UNIQUE') || this.isKeyword('INDEX')) {
                this.skipOptional('UNIQUE');
                this.skipOptional('INDEX'); // consumes UNIQUE INDEX / INDEX
                this.parseQualifiedName('index name');
                this.expectKeyword('ON');
                this.parseQualifiedName('table name');
                if (this.isPunct('(')) this.parseParenthesisedList(() => this.parseIndexedColumn());
                while (!this.atStatementBoundary()) this.next();
                return;
            }
            if (this.isKeyword('VIEW')) {
                this.next();
                this.parseQualifiedName('view name');
                if (this.isPunct('(')) this.parseParenthesisedList(() => this.expectName('column name'));
                this.expectKeyword('AS');
                this.parseStatement();
                return;
            }
            if (this.isKeyword('DATABASE') || this.isKeyword('SCHEMA')) {
                this.next();
                if (this.skipPair('IF', 'NOT')) this.skipOptional('EXISTS');
                this.skipOptional('IF');
                this.skipOptional('EXISTS');
                this.expectName('database name');
                while (!this.atStatementBoundary()) this.next();
                return;
            }
            if (this.isKeyword('TRIGGER') || this.isKeyword('SEQUENCE')) {
                // Permissive: triggers vary heavily across dialects.
                while (!this.atStatementBoundary()) this.next();
                return;
            }
            this.fail(this.peek(), 'SQL_CREATE_TARGET',
                'CREATE needs a target such as TABLE, INDEX, VIEW or DATABASE, but found "' + describe(this.peek()) + '".');
        }

        parseCreateTable() {
            if (this.skipPair('IF', 'NOT')) this.skipOptional('EXISTS');
            this.skipOptional('IF');
            this.skipOptional('EXISTS');
            this.parseQualifiedName('table name');
            if (this.isKeyword('AS')) {
                this.next();
                this.parseStatement();
                return;
            }
            if (!this.isPunct('(')) {
                this.failUnexpected('the column list "( … )" of CREATE TABLE');
            }
            this.next();
            if (this.isPunct(')')) {
                this.fail(this.peek(), 'SQL_EMPTY_TABLE', 'A CREATE TABLE statement needs at least one column definition.');
            }
            for (;;) {
                this.parseTableItem();
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
            this.expectPunct(')');
            while (!this.atStatementBoundary()) this.next();
        }

        parseTableItem() {
            if (this.isKeyword('PRIMARY') || this.isKeyword('FOREIGN') || this.isKeyword('CONSTRAINT')
                || this.isKeyword('UNIQUE') || this.isKeyword('KEY') || this.isKeyword('INDEX')
                || this.isKeyword('FULLTEXT') || this.isKeyword('CHECK') || this.isKeyword('SPATIAL')) {
                this.next();
                if (this.isKeyword('KEY')) this.next();
                if (this.isKeyword('UNIQUE') || this.isKeyword('FOREIGN') || this.isKeyword('PRIMARY')) this.next();
                if (this.peek().type === 'identifier') this.next(); // optional constraint name
                if (this.isPunct('(')) this.parseParenthesisedList(() => this.parseIndexedColumn());
                if (this.isKeyword('REFERENCES')) {
                    this.next();
                    this.parseQualifiedName('table name');
                    if (this.isPunct('(')) this.parseParenthesisedList(() => this.expectName('column name'));
                    while (this.isKeyword('ON')) {
                        this.next(); // ON
                        this.next(); // DELETE / UPDATE
                        this.next(); // CASCADE / SET / NO / RESTRICT
                        this.skipOptional('ACTION');
                        if (this.isKeyword('NULL') || this.isKeyword('DEFAULT')) this.next();
                    }
                }
                while (!this.atStatementBoundary() && !this.isPunct(',') && !this.isPunct(')')) {
                    if (this.isPunct('(')) { this.parseParenthesisedList(() => this.parseIndexedColumn()); continue; }
                    this.next();
                }
                return;
            }
            // Column definition: name type [ (args) ] [options]
            this.expectName('column name');
            if (this.peek().type === 'identifier') {
                this.next(); // the data type
                if (this.isPunct('(')) {
                    this.next();
                    while (!this.isPunct(')') && !this.atStatementBoundary()) this.next();
                    this.expectPunct(')');
                }
                this.skipOptional('UNSIGNED');
                this.skipOptional('ZEROFILL');
            }
            for (let guard = 0; guard < 200; guard += 1) {
                if (this.atStatementBoundary() || this.isPunct(',') || this.isPunct(')')) return;
                if (this.isKeyword('DEFAULT')) {
                    this.next();
                    if (this.isPunct('(')) {
                        this.next();
                        this.parseExpression();
                        this.expectPunct(')');
                    } else if (this.atExpressionEnd()) {
                        this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'A value is expected after DEFAULT.');
                    } else {
                        this.parseExpression();
                    }
                    continue;
                }
                if (this.isKeyword('REFERENCES')) {
                    this.next();
                    this.parseQualifiedName('table name');
                    if (this.isPunct('(')) this.parseParenthesisedList(() => this.expectName('column name'));
                    while (this.isKeyword('ON')) {
                        this.next();
                        this.next();
                        this.next();
                        this.skipOptional('ACTION');
                        if (this.isKeyword('NULL') || this.isKeyword('DEFAULT')) this.next();
                    }
                    continue;
                }
                if (this.isKeyword('CHECK') && this.isPunct('(', 1)) {
                    this.next();
                    this.next();
                    this.parseExpression();
                    this.expectPunct(')');
                    continue;
                }
                this.next();
            }
        }

        parseAlter() {
            this.next();
            if (!this.isKeyword('TABLE')) {
                // ALTER INDEX/USER … — permissive
                while (!this.atStatementBoundary()) this.next();
                return;
            }
            this.next();
            this.skipOptional('ONLY');
            this.parseQualifiedName('table name');
            for (let guard = 0; guard < 200; guard += 1) {
                // DROP is both an ALTER action and a statement start.
                if (this.atStatementBoundary() && !this.isKeyword('DROP')) {
                    if (this.peek().type === 'eof') {
                        // "ALTER TABLE users" while typing — incomplete, tolerable
                        return;
                    }
                    break;
                }
                if (this.isPunct(',')) { this.next(); continue; }
                if (this.isKeyword('ADD')) {
                    this.next();
                    if (this.isKeyword('COLUMN') || this.isKeyword('CONSTRAINT') || this.isKeyword('PRIMARY')
                        || this.isKeyword('FOREIGN') || this.isKeyword('UNIQUE') || this.isKeyword('KEY')
                        || this.isKeyword('INDEX') || this.isKeyword('FULLTEXT') || this.isKeyword('CHECK')) {
                        if (this.isKeyword('CONSTRAINT') || this.isKeyword('PRIMARY') || this.isKeyword('FOREIGN')) {
                            this.skipOptional('COLUMN');
                            this.parseTableItem();
                            continue;
                        }
                        this.next();
                        this.parseTableItem();
                        continue;
                    }
                    this.parseTableItem();
                    continue;
                }
                if (this.isKeyword('DROP')) {
                    this.next();
                    this.skipOptional('COLUMN');
                    this.skipOptional('KEY');
                    this.skipOptional('INDEX');
                    this.skipOptional('CONSTRAINT');
                    this.skipOptional('PRIMARY');
                    this.skipOptional('FOREIGN');
                    if (this.isKeyword('KEY')) this.next();
                    if (this.isKeyword('UNIQUE')) this.next();
                    this.expectName('the name of the element to drop');
                    continue;
                }
                if (this.isKeyword('RENAME')) {
                    this.next();
                    this.skipOptional('COLUMN');
                    this.skipOptional('TO');
                    this.skipOptional('AS');
                    this.expectName('the new name');
                    continue;
                }
                if (this.isKeyword('MODIFY') || this.isKeyword('CHANGE')) {
                    this.next();
                    this.skipOptional('COLUMN');
                    this.parseTableItem();
                    continue;
                }
                if (this.isKeyword('ALTER')) {
                    this.next();
                    this.skipOptional('COLUMN');
                    this.expectName('column name');
                    if (this.isKeyword('SET') || this.isKeyword('DROP')) this.next();
                    if (this.isKeyword('DEFAULT')) this.next();
                    continue;
                }
                this.fail(this.peek(), 'SQL_ALTER_ACTION',
                    '"' + describe(this.peek()) + '" is not a supported ALTER TABLE action.');
            }
        }

        parseInsert() {
            this.next();
            this.skipOptional('IGNORE');
            this.skipOptional('INTO');
            this.expectName('table name');
            while (this.isPunct('.') && this.peek(1).type === 'identifier') { this.next(); this.expectName('table name'); }
            if (this.isPunct('(')) this.parseParenthesisedList(() => this.expectName('column name'));
            if (this.isKeyword('VALUES')) {
                this.next();
                do {
                    if (!this.isPunct('(')) {
                        this.fail(this.peek(), 'SQL_VALUES_PAREN',
                            'Expected "( " before the VALUES list — each row is a parenthesised list.');
                    }
                    this.next();
                    if (this.isPunct(')')) {
                        this.fail(this.peek(), 'SQL_VALUES_EMPTY', 'A VALUES row needs at least one value.');
                    }
                    for (;;) {
                        this.parseExpression();
                        if (this.isPunct(',')) { this.next(); continue; }
                        break;
                    }
                    this.expectPunct(')');
                } while (this.isPunct(',') && (this.next(), true));
            } else if (this.isKeyword('SELECT') || this.isKeyword('WITH')) {
                this.parseStatement();
            } else if (this.isKeyword('SET')) {
                this.next();
                this.parseAssignments();
            } else {
                const token = this.peek();
                if (token.type === 'eof') {
                    this.failIncomplete(token, 'SQL_INCOMPLETE',
                        'The INSERT statement needs a VALUES list or a SELECT clause.');
                }
                this.fail(token, 'SQL_INSERT_VALUES',
                    'Expected VALUES or SELECT but found "' + describe(token) + '" in the INSERT statement.');
            }
            while (this.isKeyword('ON')) {
                this.next();
                while (!this.atStatementBoundary() && !this.isKeyword('UPDATE') && !this.isKeyword('DO') && !this.isKeyword('SELECT')) this.next();
                if (this.isKeyword('UPDATE')) {
                    this.next();
                    this.parseAssignments();
                } else if (this.isKeyword('DO') || this.atStatementBoundary()) {
                    while (!this.atStatementBoundary()) this.next();
                }
            }
            while (!this.atStatementBoundary()) this.next();
        }

        parseAssignments() {
            for (let guard = 0; guard < 500; guard += 1) {
                // SET @total = 0 / SET sort_order = "x" — MySQL allows variables here.
                if (this.peek().type === 'parameter') this.next();
                else this.parseQualifiedName('column name');
                if (this.peek().type === 'eof') {
                    this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'A value is expected after "=" in the SET clause.');
                }
                this.expectPunct('=');
                this.parseExpression();
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
        }

        parseUpdate() {
            this.next();
            this.parseQualifiedName('table name');
            if (this.isKeyword('AS')) { this.next(); this.expectName('alias'); }
            while (!this.atStatementBoundary() && !this.isKeyword('SET') && !this.isKeyword('WHERE')) this.next();
            if (!this.isKeyword('SET')) {
                if (this.isKeyword('WHERE')) {
                    // "UPDATE users WHERE …" — the SET clause can no longer follow.
                    this.fail(this.peek(), 'SQL_EXPECTED_SET',
                        'The UPDATE statement is missing its SET clause before WHERE.');
                }
                this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'The UPDATE statement needs a SET clause.');
            }
            this.next();
            this.parseAssignments();
            if (this.isKeyword('WHERE')) {
                this.next();
                this.parseExpression();
            }
            while (!this.atStatementBoundary()) this.next();
        }

        parseDelete() {
            this.next();
            this.expectKeyword('FROM');
            this.parseQualifiedName('table name');
            if (this.isKeyword('AS')) { this.next(); this.expectName('alias'); }
            if (this.isKeyword('WHERE')) {
                this.next();
                this.parseExpression();
            }
            while (!this.atStatementBoundary()) this.next();
        }

        parseSetStatement() {
            this.next();
            this.parseAssignments();
            while (!this.atStatementBoundary()) this.next();
        }

        // --- SELECT ------------------------------------------------------
        parseCteSelect() {
            this.next(); // WITH
            this.skipOptional('RECURSIVE');
            for (let guard = 0; guard < 200; guard += 1) {
                this.expectName('the name of the common table expression');
                if (this.isPunct('(')) this.parseParenthesisedList(() => this.expectName('column name'));
                this.expectKeyword('AS');
                if (!this.isPunct('(')) {
                    this.failUnexpected('the "( … )" body of the common table expression');
                }
                this.next();
                const inner = this.peek();
                if (inner.type === 'keyword' && STATEMENT_STARTS.has(inner.upper) && (inner.upper === 'SELECT' || inner.upper === 'WITH')) {
                    this.parseStatementContent();
                } else {
                    this.fail(inner, 'SQL_EXPECTED_KEYWORD', 'Expected SELECT inside the common table expression.');
                }
                this.expectPunct(')');
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
            if (this.isKeyword('SELECT') || this.isKeyword('WITH')) {
                this.parseStatement();
            } else {
                this.failUnexpected('a SELECT statement after the common table expression');
            }
        }

        parseSelect() {
            this.next(); // SELECT
            this.skipOptional('DISTINCT');
            this.skipOptional('ALL');
            this.parseSelectList();
            this.parseSelectClauses();
        }

        parseSelectList() {
            for (let guard = 0; guard < 1000; guard += 1) {
                const token = this.peek();
                if (token.type === 'eof') {
                    this.failIncomplete(token, 'SQL_INCOMPLETE', 'A column or expression is expected in the SELECT list.');
                }
                if (token.type === 'punct' && token.value === ')') {
                    this.fail(token, 'SQL_EXPECTED_EXPRESSION', 'An expression is expected here.');
                }
                if (token.type === 'keyword' && CLAUSE_WORDS.has(token.upper)) {
                    this.fail(token, 'SQL_EXPECTED_EXPRESSION',
                        'An expression is expected before "' + describe(token) + '" in the SELECT list.');
                }
                this.parseExpression();
                this.parseOptionalAlias();
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
        }

        parseOptionalAlias() {
            if (this.isKeyword('AS')) {
                this.next();
                this.expectName('alias name');
                return;
            }
            const token = this.peek();
            if (token.type === 'identifier') {
                this.next();
                void token;
            }
        }

        parseSelectClauses() {
            for (let guard = 0; guard < 300; guard += 1) {
                if (this.atStatementBoundary() || this.isPunct(')')) return;
                if (this.isKeyword('FROM')) { this.next(); this.parseFromClause(); continue; }
                if (this.isKeyword('WHERE')) { this.next(); this.parseExpression(); continue; }
                if (this.isKeyword('GROUP')) {
                    this.next();
                    this.expectKeyword('BY');
                    this.parseIndexedColumnList();
                    continue;
                }
                if (this.isKeyword('HAVING')) { this.next(); this.parseExpression(); continue; }
                if (this.isKeyword('ORDER')) {
                    this.next();
                    this.expectKeyword('BY');
                    this.parseIndexedColumnList();
                    continue;
                }
                if (this.isKeyword('LIMIT')) { this.next(); this.parseLimit(); continue; }
                if (this.isKeyword('OFFSET')) { this.next(); this.parseExpression(); continue; }
                if (this.isKeyword('UNION') || this.isKeyword('EXCEPT') || this.isKeyword('INTERSECT')) {
                    this.next();
                    this.skipOptional('ALL');
                    this.skipOptional('DISTINCT');
                    if (this.isKeyword('SELECT') || this.isKeyword('WITH') || this.isPunct('(')) {
                        this.parseStatementContent();
                    } else {
                        this.failUnexpected('a SELECT statement after ' + this.tokens[this.pos - 1].upper);
                    }
                    continue;
                }
                if (this.isKeyword('WINDOW')) { this.next(); this.expectName('window name'); this.expectKeyword('AS'); this.parseParenthesisedExpression(); continue; }
                if (this.isKeyword('INTO')) { this.next(); this.parseQualifiedName('table name'); continue; }
                if (this.isKeyword('RETURNING')) { this.next(); this.parseSelectList(); continue; }
                const token = this.peek();
                if (token.type === 'keyword') {
                    this.fail(token, 'SQL_CLAUSE_ORDER', '"' + describe(token) + '" is not a valid position in this query.');
                }
                this.fail(token, 'SQL_UNEXPECTED_TOKEN', 'Unexpected "' + describe(token) + '" in the query.');
            }
        }

        parseFromClause() {
            this.parseTableReference();
            for (let guard = 0; guard < 300; guard += 1) {
                if (this.atStatementBoundary() || this.isPunct(')')) return;
                for (;;) {
                    if (this.isPunct(',')) {
                        this.next();
                        this.parseTableReference();
                        continue;
                    }
                    let joinKind = '';
                    if (this.isKeyword('JOIN')) { this.next(); joinKind = 'JOIN'; }
                    else if (this.isKeyword('INNER')) {
                        if (this.isKeyword('JOIN', 1)) { this.next(); this.next(); joinKind = 'JOIN'; }
                        else break;
                    }
                    else if (this.isKeyword('LEFT') || this.isKeyword('RIGHT') || this.isKeyword('FULL')) {
                        if (this.isKeyword('JOIN', 1)) { this.next(); this.next(); joinKind = 'JOIN'; }
                        else if (this.isKeyword('OUTER', 1) && this.isKeyword('JOIN', 2)) { this.next(); this.next(); this.next(); joinKind = 'JOIN'; }
                        else break;
                    }
                    else if (this.isKeyword('CROSS')) {
                        if (this.isKeyword('JOIN', 1)) { this.next(); this.next(); joinKind = 'CROSS'; }
                        else break;
                    }
                    if (!joinKind) break;
                    if (joinKind === 'CROSS') { this.parseTableReference(); continue; }
                    this.parseTableReference();
                    if (this.isKeyword('ON')) {
                        this.next();
                        this.parseExpression();
                    } else if (this.isKeyword('USING')) {
                        this.next();
                        this.parseParenthesisedList(() => this.expectName('column name'));
                    } else {
                        this.fail(this.peek(), 'SQL_EXPECTED_ON', 'The join needs an ON condition between the two tables.');
                    }
                }
            }
        }

        parseTableReference() {
            if (this.isPunct('(')) {
                this.next();
                const inner = this.peek();
                if (inner.type === 'keyword' && (inner.upper === 'SELECT' || inner.upper === 'WITH')) {
                    this.parseStatementContent();
                    this.expectPunct(')');
                    this.parseOptionalTableAlias();
                    return;
                }
                this.parseTableReference();
                this.expectPunct(')');
                this.parseOptionalTableAlias();
                return;
            }
            const token = this.peek();
            if (token.type === 'keyword' && (token.upper === 'SELECT' || token.upper === 'WITH')) {
                this.fail(token, 'SQL_EXPECTED_TABLE', 'Expected a table name but found the keyword ' + token.upper + '.');
            }
            if (token.type === 'eof') {
                this.failIncomplete(token, 'SQL_INCOMPLETE', 'A table name is expected here.');
            }
            this.parseQualifiedName('table name');
            this.parseOptionalTableAlias();
        }

        parseOptionalTableAlias() {
            if (this.isKeyword('AS')) {
                this.next();
                this.expectName('table alias');
                return;
            }
            const token = this.peek();
            if (token.type === 'identifier') this.next();
        }

        parseIndexedColumnList() {
            for (let guard = 0; guard < 500; guard += 1) {
                this.parseIndexedColumn();
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
        }
        parseIndexedColumn() {
            if (this.atExpressionEnd()) {
                this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'An expression is expected here.');
            }
            this.parseExpression();
            this.skipOptional('COLLATE');
            if (this.isKeyword('ASC') || this.isKeyword('DESC')) this.next();
        }

        parseLimit() {
            if (this.peek().type === 'eof') {
                this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'A number is expected after LIMIT.');
            }
            this.parseExpression();
            if (this.isPunct(',')) {
                this.next();
                this.parseExpression();
            }
        }

        // --- expressions -------------------------------------------------
        parseExpression() {
            this.parseOrExpression();
        }
        parseOrExpression() {
            this.parseAndExpression();
            while (this.isKeyword('OR')) {
                this.next();
                this.parseAndExpression();
            }
        }
        parseAndExpression() {
            this.parseNotExpression();
            while (this.isKeyword('AND')) {
                this.next();
                this.parseNotExpression();
            }
        }
        parseNotExpression() {
            if (this.isKeyword('NOT') && !this.isKeyword('NULL', 1)) {
                this.next();
                this.parseNotExpression();
                return;
            }
            this.parseComparisonChain();
        }

        parseComparisonChain() {
            this.parseAdditive();
            for (let guard = 0; guard < 100; guard += 1) {
                if (this.is('operator', '=') || this.is('operator', '!=') || this.is('operator', '<>')
                    || this.is('operator', '<') || this.is('operator', '>') || this.is('operator', '<=')
                    || this.is('operator', '>=') || this.is('operator', '<=>')) {
                    const operator = this.next();
                    if (this.atExpressionEnd()) {
                        this.failIncomplete(this.peek(), 'SQL_EXPECTED_EXPRESSION',
                            'An expression is expected after the "' + operator.value + '" operator.');
                    }
                    this.parseAdditive();
                    continue;
                }
                if (this.is('operator', '::')) {
                    this.next();
                    this.expectName('a type name');
                    continue;
                }
                if (this.isKeyword('IS')) {
                    this.next();
                    this.skipOptional('NOT');
                    if (this.isKeyword('NULL') || this.isKeyword('TRUE') || this.isKeyword('FALSE')) { this.next(); continue; }
                    if (this.isKeyword('DISTINCT')) {
                        this.next();
                        this.expectKeyword('FROM');
                        this.parseAdditive();
                        continue;
                    }
                    this.expectKeyword('NULL');
                    continue;
                }
                if (this.isKeyword('BETWEEN')) {
                    this.next();
                    this.parseAdditive();
                    if (!this.isKeyword('AND')) {
                        const token = this.peek();
                        if (token.type === 'eof') {
                            this.failIncomplete(token, 'SQL_INCOMPLETE', 'The upper bound of a BETWEEN expression is missing.');
                        }
                        this.fail(token, 'SQL_EXPECTED_AND', 'BETWEEN needs the AND keyword before its upper bound, found "' + describe(token) + '".');
                    }
                    this.next();
                    this.parseAdditive();
                    continue;
                }
                if (this.isKeyword('LIKE') || this.isKeyword('ILIKE') || this.isKeyword('RLIKE') || this.isKeyword('REGEXP')) {
                    const operator = this.next();
                    if (this.atExpressionEnd()) {
                        this.failIncomplete(this.peek(), 'SQL_EXPECTED_EXPRESSION',
                            'An expression is expected after the ' + operator.upper + ' operator.');
                    }
                    this.parseAdditive();
                    continue;
                }
                if (this.isKeyword('IN')) {
                    this.next();
                    if (!this.isPunct('(')) {
                        const token = this.peek();
                        if (token.type === 'eof') {
                            this.failIncomplete(token, 'SQL_INCOMPLETE', 'The IN comparison needs its "( … )" list or subquery.');
                        }
                        this.fail(token, 'SQL_EXPECTED_TOKEN', 'Expected "( " after IN but found "' + describe(token) + '".');
                    }
                    this.next();
                    if (this.isKeyword('SELECT') || this.isKeyword('WITH')) {
                        this.parseStatementContent();
                    } else if (this.isPunct(')')) {
                        this.fail(this.peek(), 'SQL_EMPTY_LIST', 'The IN list needs at least one value.');
                    } else {
                        for (;;) {
                            this.parseExpression();
                            if (this.isPunct(',')) { this.next(); continue; }
                            if (this.isKeyword('SELECT')) { this.parseStatement(); break; }
                            break;
                        }
                    }
                    this.expectPunct(')');
                    continue;
                }
                const token = this.peek();
                if (token.type === 'operator' && /^[=<>!]$/.test(token.value) && token.value !== '!') {
                    const previous = this.tokens[this.pos - 1];
                    if (previous && previous.type === 'operator' && previous.value !== '::' && /^[=<>!]$/.test(previous.value)) {
                        this.fail(previous, 'SQL_INVALID_OPERATOR',
                            '"' + previous.value + token.value + '" is not a valid comparison operator.',
                            previous.value === '=' ? '>=' : previous.value + '=');
                    }
                    this.fail(token, 'SQL_UNEXPECTED_OPERATOR',
                        'The operator "' + token.value + '" cannot be used in this position.');
                }
                break;
            }
        }

        parseAdditive() {
            this.parseMultiplicative();
            for (let guard = 0; guard < 2000; guard += 1) {
                if (this.is('operator', '+') || this.is('operator', '-') || this.is('operator', '||')) {
                    this.next();
                    this.parseMultiplicative();
                    continue;
                }
                break;
            }
        }
        parseMultiplicative() {
            this.parseUnary();
            for (let guard = 0; guard < 2000; guard += 1) {
                if (this.is('operator', '*') || this.is('operator', '/') || this.is('operator', '%')) {
                    this.next();
                    this.parseUnary();
                    continue;
                }
                break;
            }
        }
        parseUnary() {
            if (this.is('operator', '-') || this.is('operator', '+') || this.is('operator', '~')) {
                this.next();
                this.parseUnary();
                return;
            }
            this.parsePostfix();
        }

        parsePostfix() {
            const token = this.peek();
            if (token.type === 'eof') {
                this.failIncomplete(token, 'SQL_INCOMPLETE', 'The expression is incomplete.');
            }
            if (token.type === 'number' || token.type === 'string' || token.type === 'parameter') {
                this.next();
                return;
            }
            if (token.type === 'punct' && token.value === '(') {
                this.parseParenthesisedExpression();
                return;
            }
            if (token.type === 'keyword') {
                switch (token.upper) {
                    case 'NULL':
                    case 'TRUE':
                    case 'FALSE':
                    case 'CURRENT_DATE':
                    case 'CURRENT_TIME':
                    case 'CURRENT_TIMESTAMP':
                        this.next();
                        return;
                    case 'CASE':
                        this.parseCaseExpression();
                        return;
                    case 'CAST':
                        this.parseCastExpression();
                        return;
                    case 'EXISTS':
                        this.next();
                        this.expectPunct('(');
                        if (this.isKeyword('SELECT') || this.isKeyword('WITH') || this.isPunct('(')) {
                            this.parseStatementContent();
                        } else {
                            this.failUnexpected('a SELECT subquery inside EXISTS');
                        }
                        this.expectPunct(')');
                        return;
                    case 'INTERVAL':
                        this.next();
                        if (this.peek().type === 'string' || this.peek().type === 'number') this.next();
                        while (this.peek().type === 'keyword') this.next();
                        return;
                    case 'FROM':
                        this.fail(token, 'SQL_EXPECTED_EXPRESSION',
                            'The keyword FROM cannot be used as a value here.');
                        return;
                    default:
                        if (CLAUSE_WORDS.has(token.upper) || token.upper === 'END') {
                            if (STATEMENT_STARTS.has(token.upper)) return;
                            this.fail(token, 'SQL_EXPECTED_EXPRESSION',
                                'The keyword ' + token.upper + ' cannot be used as a value here.');
                        }
                        this.fail(token, 'SQL_EXPECTED_EXPRESSION',
                            'The keyword ' + token.upper + ' cannot be used as a value here.');
                }
            }
            if (token.type === 'identifier') {
                if (this.isPunct('(', 1)) {
                    this.next(); // name
                    this.next(); // (
                    if (!this.isPunct(')')) {
                        if (this.isKeyword('DISTINCT')) this.next();
                        if (this.isPunct('*')) this.next();
                        else {
                            for (;;) {
                                this.parseExpression();
                                this.parseOptionalAlias();
                                if (this.isPunct(',')) { this.next(); continue; }
                                break;
                            }
                        }
                    }
                    this.expectPunct(')');
                    if (this.isKeyword('OVER')) {
                        this.next();
                        if (this.isPunct('(')) this.parseParenthesisedExpression();
                        else this.expectName('window name');
                    }
                    return;
                }
                // Plain (possibly qualified) column reference.
                this.next();
                while (this.isPunct('.') && (this.peek(1).type === 'identifier' || this.peek(1).type === 'keyword' || (this.peek(1).type === 'operator' && this.peek(1).value === '*'))) {
                    this.next();
                    this.next();
                }
                return;
            }
            if (token.type === 'operator') {
                if (token.value === '*') {
                    this.next();
                    return;
                }
                const previous = this.tokens[this.pos - 1];
                if (previous && previous.type === 'operator' && /^[=<>!]$/.test(previous.value)) {
                    this.fail(previous, 'SQL_INVALID_OPERATOR',
                        '"' + previous.value + token.value + '" is not a valid comparison operator.',
                        previous.value === '=' ? '>=' : previous.value + '=');
                }
                this.fail(token, 'SQL_UNEXPECTED_OPERATOR',
                    'The operator "' + token.value + '" cannot be used in this position.');
            }
            if (token.type === 'punct' && token.value === ',') {
                this.fail(token, 'SQL_EXPECTED_EXPRESSION', 'An expression is expected after this comma.');
            }
            this.fail(token, 'SQL_UNEXPECTED_TOKEN', 'Unexpected "' + describe(token) + '" — an expression was expected.');
        }

        parseCastExpression() {
            this.next(); // CAST
            this.expectPunct('(');
            this.parseExpression();
            this.expectKeyword('AS');
            // The type name and its arguments: scan to the matching ")".
            let depth = 0;
            for (let guard = 0; guard < 200; guard += 1) {
                const token = this.peek();
                if (token.type === 'eof') {
                    this.failIncomplete(token, 'SQL_INCOMPLETE', 'The CAST expression is missing its closing parenthesis.');
                }
                if (token.type === 'punct' && token.value === ')' && depth === 0) break;
                if (token.type === 'punct' && token.value === '(') depth += 1;
                if (token.type === 'punct' && token.value === ')' && depth > 0) depth -= 1;
                this.next();
            }
            this.expectPunct(')');
        }

        parseCaseExpression() {
            this.next(); // CASE
            if (!this.isKeyword('WHEN')) {
                this.parseExpression();
            }
            let matchedWhen = false;
            for (let guard = 0; guard < 1000; guard += 1) {
                if (this.isKeyword('WHEN')) {
                    matchedWhen = true;
                    this.next();
                    this.parseExpression();
                    this.expectKeyword('THEN');
                    if (this.atExpressionEnd()) {
                        this.failIncomplete(this.peek(), 'SQL_INCOMPLETE', 'A result value is expected after THEN.');
                    }
                    this.parseExpression();
                    continue;
                }
                if (this.isKeyword('ELSE')) {
                    this.next();
                    this.parseExpression();
                    continue;
                }
                break;
            }
            if (!matchedWhen) {
                this.fail(this.peek(), 'SQL_CASE_WHEN', 'A CASE expression needs at least one WHEN clause.');
            }
            if (!this.isKeyword('END')) {
                const token = this.peek();
                if (token.type === 'eof') {
                    this.failIncomplete(token, 'SQL_INCOMPLETE', 'The CASE expression is missing its END keyword.');
                }
                this.fail(token, 'SQL_CASE_END', 'Expected END but found "' + describe(token) + '".');
            }
            this.next();
        }

        parseParenthesisedExpression() {
            // Guard against run-away recursion on pathological input (a few
            // thousand open parentheses would overflow the call stack). The
            // limit is far above anything a human writes by hand.
            this.parenDepth = (this.parenDepth || 0) + 1;
            if (this.parenDepth > 300) {
                this.parenDepth -= 1;
                this.fail(this.peek(), 'SQL_TOO_NESTED',
                    'The expression is nested too deeply for real-time checking; the query can still be executed.');
            }
            try {
                this.parseParenthesisedExpressionInner();
            } finally {
                this.parenDepth -= 1;
            }
        }

        parseParenthesisedExpressionInner() {
            const openToken = this.next(); // (
            if ((this.isKeyword('SELECT') || this.isKeyword('WITH'))) {
                this.parseStatementContent();
            } else {
                if (this.isPunct(')') || (this.isPunct(',') && (this.record(new ParseError(this.peek(), 'SQL_EXPECTED_EXPRESSION', 'An expression is expected inside the parentheses.')), true))) {
                    if (this.isPunct(')')) {
                        this.fail(this.peek(), 'SQL_EXPECTED_EXPRESSION', 'An expression is expected inside the parentheses.');
                    }
                } else {
                    for (;;) {
                        this.parseExpression();
                        this.parseOptionalAlias();
                        if (this.isPunct(',')) { this.next(); continue; }
                        break;
                    }
                }
            }
            if (this.isPunct(')')) { this.next(); return; }
            const token = this.peek();
            if (token.type === 'eof') {
                this.failIncomplete(token, 'SQL_UNBALANCED_PAREN',
                    'The closing parenthesis that matches the "(" on line ' + openToken.start + ' is missing.');
            }
            this.fail(token, 'SQL_EXPECTED_TOKEN', 'Expected ")" but found "' + describe(token) + '".');
        }

        parseParenthesisedList(parseItem) {
            this.next(); // (
            if (this.isPunct(')')) {
                this.fail(this.peek(), 'SQL_EMPTY_LIST', 'This list is empty.');
            }
            for (let guard = 0; guard < 5000; guard += 1) {
                if (this.atStatementBoundary()) break;
                parseItem();
                if (this.isPunct(',')) { this.next(); continue; }
                break;
            }
            this.expectPunct(')');
        }
    }

    // ------------------------------------------------------------------
    // Public entry point
    // ------------------------------------------------------------------
    function analyze(text, options) {
        const dialectName = String((options && options.dialect) || 'mysql').toLowerCase();
        if (dialectName === 'pgsql' || dialectName === 'postgresql') { /* mapped below */ }
        const dialect = DIALECTS[dialectName === 'postgresql' || dialectName === 'pgsql' ? 'postgres' : dialectName] || DIALECTS.mysql;
        const clean = text === null || text === undefined ? '' : String(text);
        if (clean.trim() === '') return { diagnostics: [] };
        if (clean.length > MAX_INPUT_BYTES) {
            return { diagnostics: [lexDiagnostic('SQL_TOO_LARGE', 'information',
                'The statement is too large for real-time checking; execution is unaffected.', 0, 1)] };
        }
        const lexed = tokenize(clean, dialect);
        const parser = new Parser(clean, lexed.tokens, dialect);
        const diagnostics = lexed.errors.slice();
        try {
            const parsed = parser.analyzeAll();
            for (const diagnostic of parsed) if (diagnostics.length < MAX_DIAGNOSTICS + 1) diagnostics.push(diagnostic);
        } catch (error) {
            // The analyzer must never throw toward the editor.
            diagnostics.push(lexDiagnostic('SQL_ANALYZER_LIMIT', 'information',
                'Studio could not check this statement automatically. It can still be executed.', 0, 1));
        }
        const seen = new Set();
        const starts = lineStarts(clean);
        for (const diagnostic of diagnostics) {
            if (diagnostic.line === undefined) {
                const position = positionOf(starts, diagnostic.start);
                diagnostic.line = position.line;
                diagnostic.column = position.column;
            }
        }
        const unique = [];
        for (const diagnostic of diagnostics) {
            const key = diagnostic.code + ':' + diagnostic.start + ':' + diagnostic.message;
            if (seen.has(key)) continue;
            seen.add(key);
            unique.push(diagnostic);
        }
        return { diagnostics: unique.slice(0, MAX_DIAGNOSTICS) };
    }

    // ------------------------------------------------------------------
    // Editor integration
    // ------------------------------------------------------------------
    const EDITOR_ID = 'studio-sql';
    const HIGHLIGHT_NAME = 'studio-sql-diagnostic';

    function installEditor() {
        const textarea = document.getElementById(EDITOR_ID);
        if (!textarea || textarea.dataset.sqlAnalyzerWired === '1') return;
        textarea.dataset.sqlAnalyzerWired = '1';

        const editorBox = textarea.closest('.sql-highlight-editor');
        const dialectAttr = (editorBox && editorBox.dataset.sqlDialect) || (textarea.form && textarea.form.dataset.sqlDialect);
        let dialect = String(dialectAttr || 'mysql').toLowerCase();
        if (dialect === 'postgresql' || dialect === 'pgsql') dialect = 'postgres';

        const anchor = document.createElement('div');
        anchor.className = 'sql-diagnostics';
        anchor.id = 'sql-diagnostics';
        anchor.hidden = true;
        anchor.setAttribute('aria-live', 'polite');
        const target = editorBox && editorBox.parentNode ? editorBox.parentNode : textarea.parentNode;
        const footer = editorBox && editorBox.nextElementSibling && editorBox.nextElementSibling.classList.contains('query-editor-footer')
            ? editorBox.nextElementSibling : null;
        target.insertBefore(anchor, footer || (editorBox ? editorBox.nextSibling : null));

        const overlay = editorBox ? editorBox.querySelector('pre') : null;

        function clearCssHighlights() {
            if (window.CSS && CSS.highlights) CSS.highlights.delete(HIGHLIGHT_NAME);
        }

        function markErrors(ranges) {
            // Progressive enhancement via the CSS Custom Highlight API; the
            // fallback is the diagnostics list, which works everywhere.
            if (!overlay || !(window.CSS && CSS.highlights && typeof Highlight === 'function')) return;
            clearCssHighlights();
            if (ranges.length === 0) return;
            const walker = document.createTreeWalker(overlay, NodeFilter.SHOW_TEXT);
            const segments = [];
            let offset = 0;
            let node;
            while ((node = walker.nextNode())) {
                segments.push([node, offset, offset + node.textContent.length]);
                offset += node.textContent.length;
            }
            if (segments.length === 0) return;
            // The overlay renders the same text as the textarea (plus one
            // trailing "\n"), so flat offsets can be mapped directly onto it.
            const total = segments[segments.length - 1][2] - 1; // remove the appended '\n'
            const highlightRanges = [];
            for (const range of ranges) {
                if (range.start >= total || range.end > total + 1) continue;
                let startNode = null;
                let endNode = null;
                for (const [n, from, to] of segments) {
                    if (!startNode && range.start < to) startNode = n;
                    if (range.end > from && range.end <= to) endNode = n;
                    if (startNode && endNode) break;
                }
                if (!startNode || !endNode) continue;
                try {
                    const domRange = document.createRange();
                    domRange.setStart(startNode, Math.max(0, range.start - segmentOf(segments, startNode)));
                    domRange.setEnd(endNode, Math.max(0, Math.min(endNode.textContent.length, range.end - segmentOf(segments, endNode))));
                    highlightRanges.push(domRange);
                } catch (error) {
                    // Layout raced with editing — the list still shows the error.
                }
            }
            if (highlightRanges.length > 0) {
                CSS.highlights.set(HIGHLIGHT_NAME, new Highlight(...highlightRanges));
            }
        }
        function segmentOf(segments, node) {
            for (const segment of segments) {
                if (segment[0] === node) return segment[1];
            }
            return 0;
        }

        function render(diagnostics) {
            if (diagnostics.length === 0) {
                anchor.hidden = true;
                anchor.textContent = '';
                clearCssHighlights();
                markErrors([]);
                return;
            }
            anchor.hidden = false;
            anchor.textContent = '';
            const head = document.createElement('div');
            head.className = 'sql-diagnostics-head';
            const errorCount = diagnostics.filter((d) => d.severity === 'error').length;
            const noticeCount = diagnostics.length - errorCount;
            head.textContent = (errorCount > 0 ? (errorCount === 1 ? '1 syntax issue' : errorCount + ' syntax issues') : '')
                + (errorCount > 0 && noticeCount > 0 ? ' · ' : '')
                + (noticeCount > 0 ? (noticeCount === 1 ? '1 notice' : noticeCount + ' notices') : '')
                + (errorCount === 0 && noticeCount === 0 ? '' : '');
            anchor.append(head);
            const list = document.createElement('ul');
            list.className = 'sql-diagnostics-list';
            const errorRanges = [];
            for (const diagnostic of diagnostics) {
                const item = document.createElement('li');
                item.className = 'sql-diagnostic is-' + diagnostic.severity;
                const message = document.createElement('span');
                message.className = 'sql-diagnostic-msg';
                message.textContent = diagnostic.message + (diagnostic.suggestion ? ' Did you mean "' + diagnostic.suggestion + '"?' : '');
                const location = document.createElement('span');
                location.className = 'sql-diagnostic-loc';
                location.textContent = 'line ' + diagnostic.line + ', col ' + diagnostic.column;
                item.append(message, location);
                if (diagnostic.end > diagnostic.start) {
                    item.setAttribute('title', 'Click to select the problem area');
                    item.classList.add('is-goto');
                    item.setAttribute('role', 'button');
                    item.tabIndex = 0;
                    const goto_ = () => {
                        textarea.focus();
                        try { textarea.setSelectionRange(diagnostic.start, diagnostic.end); } catch (error) { /* ignore */ }
                    };
                    item.addEventListener('click', goto_);
                    item.addEventListener('keydown', (event) => {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            goto_();
                        }
                    });
                }
                if (diagnostic.severity === 'error' && diagnostic.end > diagnostic.start) {
                    errorRanges.push({ start: diagnostic.start, end: diagnostic.end });
                }
                list.append(item);
            }
            anchor.append(list);
            markErrors(errorRanges);
        }

        let timer = 0;
        let lastText = null;
        function run() {
            const text = textarea.value;
            if (text === lastText) return;
            lastText = text;
            let diagnostics = [];
            try {
                diagnostics = analyze(text, { dialect }).diagnostics;
            } catch (error) {
                diagnostics = [];
            }
            render(diagnostics);
        }
        function schedule() {
            if (timer) window.clearTimeout(timer);
            timer = window.setTimeout(run, 250);
        }

        textarea.addEventListener('input', schedule);
        textarea.addEventListener('change', schedule);
        // Restore SQL from history / builder goes through a synthetic 'input':
        // already covered above; nothing else to hook.
        run();
    }

    // ------------------------------------------------------------------
    // Export (analysis is strictly local: no eval, no network, no storage)
    // ------------------------------------------------------------------
    const api = { analyze, tokenize, DIALECTS };
    if (typeof globalThis !== 'undefined' && !globalThis.StudioSqlAnalyzer) {
        globalThis.StudioSqlAnalyzer = api;
    }
    if (typeof document !== 'undefined' && typeof window !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', installEditor);
        } else {
            try { installEditor(); } catch (error) { /* never break the page */ }
        }
    }
})();
