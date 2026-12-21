// js/actions.js - Inline handlers without inline script (2026-12-20). HomeIO's Content-Security-Policy forbids inline
// JavaScript (no 'unsafe-inline'), so markup says data-onclick="toggleRoomCard(3)" instead of onclick="...". This file,
// loaded first on every page, binds those attributes as real event listeners and runs them with a small interpreter -
// never eval or new Function, which the policy also forbids. What a handler can do is limited on purpose:
//   - call HomeIO's own global functions (the ones its scripts define; captured below, before any of them load);
//   - call a short list of DOM methods (ALLOWED_METHODS) on this, event, or what they lead to;
//   - read properties (not ones that lead out to the window or to object internals);
//   - set a few element properties (ALLOWED_WRITES).
// The language is the small subset HomeIO's handlers use: statements split by ';', if (...) with or without { },
// calls, member access (. ?. [ ]), = assignment, ! + -, === !== == !=, && ||, + -, and string/number/object/array
// literals. A handler string is parsed once and cached.
(function () {
    'use strict';

    // Globals that exist before HomeIO's scripts run: these are the browser's, never callable from a handler
    const BUILTIN_GLOBALS = new Set(Object.getOwnPropertyNames(window));
    const ROOTS = { document, navigator };  // readable roots besides this and event
    const ALLOWED_METHODS = new Set(['closest', 'remove', 'select', 'blur', 'focus', 'stopPropagation', 'preventDefault',
        'querySelector', 'getElementById', 'trim', 'writeText', 'toggle', 'contains', 'includes']);
    const ALLOWED_WRITES = new Set(['hidden', 'disabled', 'value', 'checked', 'textContent']);
    const BLOCKED_PROPS = new Set(['__proto__', 'constructor', 'prototype', 'defaultView', 'ownerDocument', 'contentWindow',
        'contentDocument', 'parent', 'top', 'opener', 'self', 'frames', 'window', 'globalThis', 'cookie', 'domain',
        'innerHTML', 'outerHTML', 'srcdoc', 'location']);
    const EVENTS = ['click', 'change', 'input', 'keydown', 'keyup', 'submit', 'pointerdown', 'error', 'load', 'focus', 'blur', 'dblclick'];

    // ---- Tokenizer
    function tokenize(src) {
        const tokens = [];
        let i = 0;
        const punct = ['===', '!==', '?.', '==', '!=', '&&', '||', '(', ')', '{', '}', '[', ']', ',', ';', '.', ':', '=', '!', '+', '-'];
        while (i < src.length) {
            const c = src[i];
            if (/\s/.test(c)) { i++; continue; }
            if (c === "'" || c === '"') {
                let j = i + 1, out = '';
                while (j < src.length && src[j] !== c) {
                    if (src[j] === '\\') {
                        const n = src[++j];
                        out += n === 'n' ? '\n' : n === 't' ? '\t' : n;
                    } else out += src[j];
                    j++;
                }
                if (j >= src.length) throw new Error('unterminated string');
                tokens.push({ t: 'str', v: out });
                i = j + 1;
                continue;
            }
            const num = /^\d+(\.\d+)?/.exec(src.slice(i));
            if (num) { tokens.push({ t: 'num', v: parseFloat(num[0]) }); i += num[0].length; continue; }
            const id = /^[A-Za-z_$][\w$]*/.exec(src.slice(i));
            if (id) { tokens.push({ t: 'id', v: id[0] }); i += id[0].length; continue; }
            const p = punct.find(x => src.startsWith(x, i));
            if (!p) throw new Error(`unexpected "${c}"`);
            tokens.push({ t: 'p', v: p });
            i += p.length;
        }
        tokens.push({ t: 'end' });
        return tokens;
    }

    // ---- Parser (recursive descent) -> a small AST
    function parse(src) {
        const tk = tokenize(src);
        let k = 0;
        const peek = (v) => tk[k].t === 'p' && tk[k].v === v;
        const eat = (v) => { if (!peek(v)) throw new Error(`expected "${v}"`); k++; };
        function program(stop) {
            const body = [];
            while (tk[k].t !== 'end' && !(stop && peek(stop))) {
                if (peek(';')) { k++; continue; }
                body.push(statement());
            }
            return body;
        }
        function statement() {
            if (tk[k].t === 'id' && tk[k].v === 'if') {
                k++; eat('(');
                const test = expr();
                eat(')');
                return { type: 'if', test, then: block() };
            }
            if (peek('{')) return { type: 'block', body: block().body };
            return { type: 'expr', expr: expr() };
        }
        function block() {
            if (peek('{')) { k++; const body = program('}'); eat('}'); return { type: 'block', body }; }
            return { type: 'block', body: [statement()] };
        }
        function expr() { return assignment(); }
        function assignment() {
            const left = or();
            if (peek('=')) {
                k++;
                if (left.type !== 'id' && left.type !== 'member') throw new Error('bad assignment');
                return { type: 'assign', left, right: assignment() };
            }
            return left;
        }
        function binary(next, ops) {
            return function () {
                let left = next();
                while (tk[k].t === 'p' && ops.includes(tk[k].v)) { const op = tk[k++].v; left = { type: 'bin', op, left, right: next() }; }
                return left;
            };
        }
        const additive = binary(unary, ['+', '-']);
        const equality = binary(additive, ['===', '!==', '==', '!=']);
        const and = binary(equality, ['&&']);
        const or = binary(and, ['||']);
        function unary() {
            if (tk[k].t === 'p' && ['!', '+', '-'].includes(tk[k].v)) { const op = tk[k++].v; return { type: 'unary', op, arg: unary() }; }
            return postfix();
        }
        function postfix() {
            let node = primary();
            for (;;) {
                if (peek('.') || peek('?.')) {
                    const optional = tk[k++].v === '?.';
                    if (peek('(')) { node = call(node, optional); continue; }
                    if (tk[k].t !== 'id') throw new Error('expected a name');
                    node = { type: 'member', obj: node, prop: { type: 'lit', v: tk[k++].v }, optional };
                } else if (peek('[')) {
                    k++; const prop = expr(); eat(']');
                    node = { type: 'member', obj: node, prop, optional: false };
                } else if (peek('(')) {
                    node = call(node, false);
                } else return node;
            }
        }
        function call(callee, optional) {
            eat('(');
            const args = [];
            while (!peek(')')) { args.push(expr()); if (!peek(')')) eat(','); }
            eat(')');
            return { type: 'call', callee, args, optional };
        }
        function primary() {
            const t = tk[k++];
            if (t.t === 'num' || t.t === 'str') return { type: 'lit', v: t.v };
            if (t.t === 'id') {
                if (t.v === 'true') return { type: 'lit', v: true };
                if (t.v === 'false') return { type: 'lit', v: false };
                if (t.v === 'null') return { type: 'lit', v: null };
                if (t.v === 'undefined') return { type: 'lit', v: undefined };
                return { type: 'id', name: t.v };
            }
            if (t.t === 'p' && t.v === '(') { const e = expr(); eat(')'); return e; }
            if (t.t === 'p' && t.v === '[') {
                const items = [];
                while (!peek(']')) { items.push(expr()); if (!peek(']')) eat(','); }
                eat(']');
                return { type: 'array', items };
            }
            if (t.t === 'p' && t.v === '{') {
                const props = [];
                while (!peek('}')) {
                    const key = tk[k++];
                    if (key.t !== 'id' && key.t !== 'str') throw new Error('bad object key');
                    eat(':');
                    props.push([key.v, expr()]);
                    if (!peek('}')) eat(',');
                }
                eat('}');
                return { type: 'object', props };
            }
            throw new Error('unexpected token');
        }
        const body = program();
        return { type: 'block', body };
    }

    // ---- Evaluator
    const appGlobal = (name) => !BUILTIN_GLOBALS.has(name) && Object.prototype.hasOwnProperty.call(window, name);
    function readProp(obj, prop) {
        if (obj === null || obj === undefined) throw new TypeError(`can't read ${prop}`);
        if (typeof prop !== 'string' && typeof prop !== 'number') throw new Error('bad property');
        if (BLOCKED_PROPS.has(String(prop)) || obj === window) throw new Error(`"${prop}" isn't available to handlers`);
        const value = obj[prop];
        if (value === window || value === document.defaultView) throw new Error('blocked');
        return value;
    }
    function run(node, ctx) {
        switch (node.type) {
            case 'block': { let last; for (const s of node.body) last = run(s, ctx); return last; }
            case 'expr': return run(node.expr, ctx);
            case 'if': return run(node.test, ctx) ? run(node.then, ctx) : undefined;
            case 'lit': return node.v;
            case 'array': return node.items.map(i => run(i, ctx));
            case 'object': return Object.fromEntries(node.props.map(([key, v]) => [key, run(v, ctx)]));
            case 'id':
                if (node.name === 'this') return ctx.el;
                if (node.name === 'event') return ctx.event;
                if (node.name in ROOTS) return ROOTS[node.name];
                if (appGlobal(node.name)) return window[node.name];
                throw new ReferenceError(`${node.name} isn't available to handlers`);
            case 'member': {
                const obj = run(node.obj, ctx);
                if (node.optional && (obj === null || obj === undefined)) return undefined;
                return readProp(obj, run(node.prop, ctx));
            }
            case 'unary': {
                const v = run(node.arg, ctx);
                return node.op === '!' ? !v : node.op === '-' ? -v : +v;
            }
            case 'bin': {
                if (node.op === '&&') return run(node.left, ctx) && run(node.right, ctx);
                if (node.op === '||') return run(node.left, ctx) || run(node.right, ctx);
                const a = run(node.left, ctx), b = run(node.right, ctx);
                switch (node.op) {
                    case '+': return a + b;
                    case '-': return a - b;
                    case '===': return a === b;
                    case '!==': return a !== b;
                    case '==': return a == b;  // eslint-disable-line eqeqeq
                    case '!=': return a != b;  // eslint-disable-line eqeqeq
                }
                throw new Error('bad operator');
            }
            case 'assign': {
                const value = run(node.right, ctx);
                if (node.left.type === 'id') {
                    // Only HomeIO's own window-level variables, never functions or the browser's
                    if (!appGlobal(node.left.name) || typeof window[node.left.name] === 'function') throw new Error(`can't set ${node.left.name}`);
                    window[node.left.name] = value;
                    return value;
                }
                const obj = run(node.left.obj, ctx);
                const prop = run(node.left.prop, ctx);
                if (!(obj instanceof Element) || !ALLOWED_WRITES.has(prop)) throw new Error(`can't set ${prop}`);
                obj[prop] = value;
                return value;
            }
            case 'call': {
                const args = () => node.args.map(a => run(a, ctx));
                if (node.callee.type === 'id') {
                    const name = node.callee.name;
                    if (!appGlobal(name) || typeof window[name] !== 'function') throw new Error(`${name} isn't callable from handlers`);
                    return window[name](...args());
                }
                if (node.callee.type === 'member') {
                    const obj = run(node.callee.obj, ctx);
                    if (node.callee.optional && (obj === null || obj === undefined)) return undefined;
                    const name = run(node.callee.prop, ctx);
                    if (!ALLOWED_METHODS.has(name)) throw new Error(`${name}() isn't callable from handlers`);
                    const fn = readProp(obj, name);
                    if (node.optional && (fn === null || fn === undefined)) return undefined;
                    if (typeof fn !== 'function') throw new TypeError(`${name} is not a function`);
                    return fn.apply(obj, args());
                }
                throw new Error('bad call');
            }
        }
        throw new Error('bad node');
    }

    const cache = new Map();
    function compile(src) {
        let ast = cache.get(src);
        if (!ast) {
            ast = parse(src);
            if (cache.size > 2000) cache.clear();
            cache.set(src, ast);
        }
        return ast;
    }

    // ---- Binding: each element with data-on<event> gets a real listener (so bubbling, stopPropagation and order
    // behave as they did with inline handlers); new elements are found by a MutationObserver
    const bound = new WeakMap();
    const selector = EVENTS.map(e => `[data-on${e}]`).join(',');
    function bindElement(el) {
        let events = bound.get(el);
        if (!events) bound.set(el, events = new Set());
        for (const type of EVENTS) {
            if (events.has(type) || !el.hasAttribute(`data-on${type}`)) continue;
            events.add(type);
            el.addEventListener(type, function (event) {
                const src = el.getAttribute(`data-on${type}`);
                if (!src) return;
                try {
                    const result = run(compile(src), { el, event });
                    if (result === false) event.preventDefault();
                } catch (error) {
                    console.error(`HomeIO handler failed (data-on${type}="${src}"):`, error);
                }
            });
        }
    }
    function bindTree(root) {
        if (root.nodeType !== 1) return;
        if (root.matches(selector)) bindElement(root);
        root.querySelectorAll(selector).forEach(bindElement);
    }
    new MutationObserver(records => {
        for (const r of records) {
            if (r.type === 'attributes') bindElement(r.target);
            else r.addedNodes.forEach(bindTree);
        }
    }).observe(document.documentElement, { childList: true, subtree: true, attributes: true,
        attributeFilter: EVENTS.map(e => `data-on${e}`) });
    if (document.body) bindTree(document.body);
    document.addEventListener('DOMContentLoaded', () => bindTree(document.documentElement));

    window.homeioActions = { parse, compile, isAppGlobal: appGlobal, roots: Object.keys(ROOTS) };  // for tests
})();
