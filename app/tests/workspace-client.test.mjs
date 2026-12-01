import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../public/workspace.js', import.meta.url), 'utf8');

function response(data, status = 200) {
    return { ok: status >= 200 && status < 300, status, json: async () => structuredClone(data) };
}

function workspace(overrides = {}) {
    return {
        installed: true, csrfToken: 'csrf-initial', workspace: 'Test workspace',
        user: { id: '1', name: 'Test Admin', email: 'admin@example.test' },
        projects: [{ id: '7', name: 'Server project', description: 'From API', deadline: '2026-12-20', color: 'teal', members: ['Test Admin'] }],
        tasks: [{ id: '7:12', projectId: '7', name: 'Server task', description: '', deadline: '2026-12-15', assigneeId: '2', assignee: 'Team Member', priority: 'High', status: 'Not Started' }],
        users: [{ id: '1', name: 'Test Admin' }, { id: '2', name: 'Team Member' }],
        activity: [], ...overrides
    };
}

function deferred() {
    let resolve;
    const promise = new Promise((complete) => { resolve = complete; });
    return { promise, resolve };
}

function harness(initial = workspace(), hash = '#/dashboard') {
    const events = {};
    const requests = [];
    const replies = [response(initial)];
    const controls = [];
    const location = { hash };
    let focused = '';
    let alert = null;
    function element(id) {
        return {
            id, innerHTML: '', dataset: {}, disabled: false,
            focus() { focused = id; },
            insertAdjacentHTML(position, html) {
                alert = { html, focus() { focused = 'workspace-alert'; }, remove() { alert = null; } };
            },
            querySelector() { return this.form || null; },
            addEventListener(name, callback) { events[`editor:${name}`] = callback; }
        };
    }
    const app = element('app');
    const main = element('main');
    const editor = Object.assign(element('editor'), {
        open: false, showModal() { this.open = true; }, close() { this.open = false; }
    });
    const document = {
        title: '',
        querySelector(selector) {
            if (selector === '#app') return app;
            if (selector === '#editor') return editor;
            if (selector === '#workspace-alert') return alert;
            if (selector === '#main') return main;
            return null;
        },
        querySelectorAll(selector) {
            return selector === '[data-busy-disabled]' ? controls.filter((control) => control.dataset.busyDisabled) : controls;
        },
        addEventListener(name, callback) { events[name] = callback; }
    };
    const context = vm.createContext({
        document, location,
        history: { replaceState(state, unused, next) { location.hash = next; } },
        window: { addEventListener(name, callback) { events[name] = callback; } },
        FormData: class { constructor(form) { return Object.entries(form.values); } },
        fetch: async (url, options) => {
            requests.push({ url, ...options });
            const reply = replies.shift();
            if (!reply) throw new Error(`Unexpected request: ${url}`);
            return typeof reply === 'function' ? reply(url, options) : await reply;
        },
        console
    });
    vm.runInContext(source, context, { filename: 'workspace.js' });
    const evaluate = (code) => vm.runInContext(code, context);
    const flush = async () => { await new Promise((resolve) => setImmediate(resolve)); };
    function form(id, values, dataset = {}) {
        const fields = Object.fromEntries(Object.entries(values).map(([name, value]) => [name, { value, dataset: {}, disabled: false }]));
        const node = Object.assign(element(id), {
            values, dataset, elements: fields, reportValidity: () => true,
            querySelectorAll: () => Object.entries(fields)
                .filter(([name]) => ['workspace', 'name', 'email', 'password', 'password_confirmation', 'deadline'].includes(name))
                .map(([, field]) => field)
        });
        controls.push(...Object.values(fields));
        if (id === 'editor-form') { editor.form = node; editor.open = true; }
        return node;
    }
    const submit = (target) => events.submit({ target, preventDefault() {} });
    const click = (action) => events.click({ target: { closest(selector) { return selector === '[data-action]' ? { dataset: { action } } : null; } }, preventDefault() {} });
    return { app, editor, location, requests, replies, controls, events, evaluate, flush, form, submit, click, alert: () => alert?.html, focused: () => focused };
}

test('CLIENT ONLY (mocked API): boot loads server state and same-origin JSON headers without browser storage', async () => {
    const client = harness();
    await client.flush();
    assert.equal(client.requests[0].url, '/api/workspace');
    assert.equal(client.requests[0].credentials, 'same-origin');
    assert.equal(client.requests[0].headers.Accept, 'application/json');
    assert.match(client.app.innerHTML, /Server project/);
    assert.doesNotMatch(client.app.innerHTML, /LOCAL PREVIEW|Template preview/);
    assert.doesNotMatch(source, /sessionStorage|localStorage|seedWorkspace|crypto\.randomUUID/);
});

test('CLIENT ONLY (mocked API): routes setup, anonymous login, and authenticated login correctly', async () => {
    for (const [data, hash, expected, route] of [
        [workspace({ installed: false, user: null }), '#/dashboard', /id="setup-form"/, '#/setup'],
        [workspace({ user: null }), '#/projects/7', /id="login-form"/, '#/login'],
        [workspace(), '#/login', /WORKSPACE OVERVIEW/, '#/dashboard'],
        [workspace(), '#/setup', /WORKSPACE OVERVIEW/, '#/dashboard']
    ]) {
        const client = harness(data, hash);
        await client.flush();
        assert.match(client.app.innerHTML, expected);
        assert.equal(client.location.hash, route);
    }
});

test('CLIENT ONLY (mocked API): unavailable/non-JSON API explains backend requirement and retry loads server', async () => {
    const client = harness();
    await client.flush();
    client.replies.push({ ok: false, status: 404, json: async () => { throw new Error('HTML'); } });
    await client.click('retry');
    assert.match(client.app.innerHTML, /PHP\/Laravel backend is required/);
    assert.match(client.app.innerHTML, /Node preview server is not a real database/);
    assert.match(client.app.innerHTML, /data-action="retry"/);
    client.replies.push(response(workspace()));
    await client.click('retry');
    assert.match(client.app.innerHTML, /Server project/);
});

test('CLIENT ONLY (mocked API): HTTP 500 points to server logs, not the Node preview', async () => {
    const client = harness();
    await client.flush();
    for (const reply of [response({ message: 'Server Error' }, 500), {
        ok: false, status: 500, json: async () => { throw new Error('HTML'); }
    }]) {
        client.replies.push(reply);
        await client.click('retry');
        assert.match(client.app.innerHTML, /HTTP 500/);
        assert.match(client.app.innerHTML, /storage\/logs\/laravel\.log/);
        assert.doesNotMatch(client.app.innerHTML, /Node preview|backend is required/);
    }
});

test('CLIENT ONLY (mocked API): login posts credentials and rotates CSRF before loading the authenticated workspace', async () => {
    const client = harness(workspace({ user: null }));
    await client.flush();
    const login = client.form('login-form', { email: 'admin@example.test', password: 'a-real-test-password' });
    client.replies.push(response({ ok: true, csrfToken: 'csrf-login' }), response(workspace({ csrfToken: 'csrf-new' })));
    await client.submit(login);
    assert.equal(client.requests[1].url, '/api/login');
    assert.equal(client.requests[1].headers['X-CSRF-TOKEN'], 'csrf-initial');
    assert.deepEqual(JSON.parse(client.requests[1].body), login.values);
    assert.equal(client.requests[2].headers['X-CSRF-TOKEN'], 'csrf-login');
    assert.equal(client.evaluate('csrfToken'), 'csrf-new');
    assert.equal(login.elements.password.value, '');
    assert.equal(client.location.hash, '#/dashboard');
});

test('CLIENT ONLY (mocked API): validation errors stay visible/focused and preserve unsaved editor values', async () => {
    const client = harness();
    await client.flush();
    const values = { name: 'Unsaved name', description: 'Unsaved description', deadline: '2026-12-20' };
    const form = client.form('editor-form', values, { type: 'project' });
    client.replies.push(response({ errors: { deadline: ['The deadline is invalid.'], name: ['Name rejected.'] } }, 422));
    await client.submit(form);
    assert.equal(client.editor.open, true);
    assert.deepEqual(form.values, values);
    assert.match(client.alert(), /role="alert"/);
    assert.match(client.alert(), /The deadline is invalid\. Name rejected\./);
    assert.equal(client.focused(), 'workspace-alert');
    assert.equal(client.evaluate('state.projects.length'), 1);
    assert.equal(client.evaluate('busy'), false);
});

test('CLIENT ONLY (mocked API): project creation blocks double submits and reloads the returned numeric string ID', async () => {
    const client = harness();
    await client.flush();
    const pending = deferred();
    const form = client.form('editor-form', { name: 'New project', description: '', deadline: '2026-12-20' }, { type: 'project' });
    client.replies.push(pending.promise, response(workspace()));
    const saving = client.submit(form);
    await client.submit(form);
    assert.equal(client.requests.length, 2);
    assert.equal(form.elements.name.disabled, true);
    assert.equal(client.evaluate('state.projects.length'), 1);
    pending.resolve(response({ id: '8' }));
    await saving;
    assert.equal(client.requests[1].method, 'POST');
    assert.deepEqual(JSON.parse(client.requests[1].body), form.values);
    assert.equal(client.requests[2].url, '/api/workspace');
    assert.equal(client.location.hash, '#/projects/8');
    assert.equal(form.elements.name.disabled, false);
});

test('CLIENT ONLY (mocked API): task create/update use real assignee IDs, full payload, and raw task URL ID', async () => {
    for (const [taskId, assigneeId, method, url] of [
        ['', '', 'POST', '/api/projects/7/tasks'],
        ['7:12', '2', 'PUT', '/api/projects/7/tasks/12']
    ]) {
        const client = harness();
        await client.flush();
        const values = { name: 'Changed task', description: 'Changed', deadline: '2026-12-21', assigneeId, priority: 'Low', status: 'In Progress' };
        const form = client.form('editor-form', values, { type: 'task', project: '7', task: taskId });
        client.replies.push(response({ id: '7:12' }), response(workspace()));
        await client.submit(form);
        assert.equal(client.requests[1].method, method);
        assert.equal(client.requests[1].url, url);
        assert.deepEqual(JSON.parse(client.requests[1].body), { ...values, assigneeId: assigneeId || null });
        assert.equal(client.requests[2].url, '/api/workspace');
    }
});

test('CLIENT ONLY (mocked API): task editor exposes server user IDs and required field limits', async () => {
    const client = harness();
    await client.flush();
    client.evaluate("openEditor('task', '7', '7:12')");
    assert.match(client.editor.innerHTML, /name="assigneeId"/);
    assert.match(client.editor.innerHTML, /value="2" selected>Team Member/);
    assert.match(client.editor.innerHTML, /name="deadline" type="date" required/);
    assert.equal((client.editor.innerHTML.match(/maxlength="255"/g) || []).length, 2);
});

test('CLIENT ONLY (mocked API): status waits for PATCH and refetch, blocks concurrent changes, and rolls back failures', async () => {
    const client = harness();
    await client.flush();
    const pending = deferred();
    const control = { dataset: { taskStatus: '7:12' }, value: 'Completed', disabled: false };
    client.controls.push(control);
    client.replies.push(pending.promise, response(workspace({ tasks: [{ ...workspace().tasks[0], status: 'Completed' }] })));
    const change = client.events.change({ target: control });
    assert.equal(client.evaluate('state.tasks[0].status'), 'Not Started');
    assert.equal(control.value, 'Not Started');
    await client.events.change({ target: control });
    assert.equal(client.requests.length, 2);
    pending.resolve(response({ ok: true }));
    await change;
    assert.equal(client.requests[1].url, '/api/projects/7/tasks/12/status');
    assert.equal(client.requests[1].method, 'PATCH');
    assert.deepEqual(JSON.parse(client.requests[1].body), { status: 'Completed' });
    assert.equal(client.evaluate('state.tasks[0].status'), 'Completed');
    control.value = 'In Progress';
    client.replies.push(response({ message: 'Status denied.' }, 403));
    await client.events.change({ target: control });
    assert.equal(control.value, 'Completed');
    assert.equal(client.evaluate('state.tasks[0].status'), 'Completed');
    assert.match(client.alert(), /Status denied/);
});

test('CLIENT ONLY (mocked API): setup retains passwords only in draft, validates 12 characters, and clears on success/failure', async () => {
    for (const success of [true, false]) {
        const client = harness(workspace({ installed: false, user: null }));
        await client.flush();
        await client.submit(client.form('setup-form', { workspace: 'New workspace' }));
        const details = { name: 'Admin', email: 'admin@example.test', password: 'short', password_confirmation: 'short' };
        await client.submit(client.form('setup-form', details));
        assert.equal(client.evaluate('setupStep'), 2);
        assert.match(client.alert(), /at least 12/);
        details.password = 'a-test-password';
        details.password_confirmation = 'different-password';
        await client.submit(client.form('setup-form', details));
        assert.match(client.alert(), /Passwords must match/);
        details.password_confirmation = details.password;
        await client.submit(client.form('setup-form', details));
        assert.equal(client.evaluate('setupStep'), 3);
        assert.equal(client.evaluate('setupDraft.password'), details.password);
        assert.doesNotMatch(client.app.innerHTML, /a-test-password|Starting projects|Preview password/);
        client.replies.push(success ? response({ ok: true, csrfToken: 'setup-token' }) : response({ errors: { email: ['Email rejected.'] } }, 422));
        if (success) client.replies.push(response(workspace()));
        await client.submit(client.form('setup-form', {}));
        assert.deepEqual(JSON.parse(client.requests[1].body), { workspace: 'New workspace', ...details });
        assert.equal(client.evaluate('setupDraft.password'), undefined);
        assert.equal(client.evaluate('setupDraft.password_confirmation'), undefined);
        if (success) assert.equal(client.requests[2].headers['X-CSRF-TOKEN'], 'setup-token');
        else {
            assert.equal(client.evaluate('setupStep'), 2);
            assert.match(client.alert(), /Email rejected/);
            assert.match(client.app.innerHTML, /admin@example.test/);
        }
    }
});

test('CLIENT ONLY (mocked API): 401/419 clears workspace/draft and reloads anonymous login with a fresh CSRF token', async () => {
    for (const status of [401, 419]) {
        const client = harness();
        await client.flush();
        client.evaluate("setupDraft.password = 'temporary-password'");
        const form = client.form('editor-form', { name: 'Changed', description: '', deadline: '2026-12-20' }, { type: 'project' });
        client.replies.push(response({ message: 'Expired' }, status), response(workspace({ user: null, projects: [], tasks: [], users: [], csrfToken: 'fresh-token' })));
        await client.submit(form);
        assert.equal(client.location.hash, '#/login');
        assert.match(client.app.innerHTML, /id="login-form"/);
        assert.equal(client.evaluate('state.user'), null);
        assert.equal(client.evaluate('state.projects.length'), 0);
        assert.equal(client.evaluate('csrfToken'), 'fresh-token');
        assert.equal(client.evaluate('setupDraft.password'), undefined);
        assert.equal(client.editor.open, false);
        assert.equal(client.focused(), 'workspace-alert');
    }
});

test('CLIENT ONLY (mocked API): successful write plus failed refresh cannot be submitted twice, and retry recovers', async () => {
    const client = harness();
    await client.flush();
    const form = client.form('editor-form', { name: 'New', description: '', deadline: '2026-12-20' }, { type: 'project' });
    client.replies.push(response({ id: '8' }), () => { throw new Error('Offline'); });
    await client.submit(form);
    assert.equal(client.editor.open, true);
    assert.match(client.alert(), /write succeeded/);
    assert.equal(client.evaluate('needsRefresh'), true);
    await client.submit(form);
    assert.equal(client.requests.length, 3);
    client.replies.push(response(workspace()));
    await client.click('retry');
    assert.equal(client.evaluate('needsRefresh'), false);
});

test('CLIENT ONLY (mocked API): logout really posts and reloads an anonymous workspace', async () => {
    const client = harness();
    await client.flush();
    assert.match(client.app.innerHTML, /button[^>]+data-action="logout"/);
    client.replies.push(response({ ok: true, csrfToken: 'logout-token' }), response(workspace({ user: null, projects: [], tasks: [], users: [] })));
    await client.click('logout');
    assert.equal(client.requests[1].url, '/api/logout');
    assert.equal(client.requests[1].method, 'POST');
    assert.equal(client.requests[2].headers['X-CSRF-TOKEN'], 'logout-token');
    assert.equal(client.evaluate('state.user'), null);
    assert.equal(client.location.hash, '#/login');
});

test('CLIENT ONLY (mocked API): 419 requires login even if the server still reports an authenticated session', async () => {
    const client = harness();
    await client.flush();
    const form = client.form('editor-form', { name: 'Changed', description: '', deadline: '2026-12-20' }, { type: 'project' });
    client.replies.push(response({ message: 'Token mismatch' }, 419), response(workspace({ csrfToken: 'replacement-token' })));
    await client.submit(form);
    assert.match(client.app.innerHTML, /id="login-form"/);
    assert.equal(client.evaluate('state.user'), null);
    assert.equal(client.evaluate('state.tasks.length'), 0);
    assert.equal(client.evaluate('csrfToken'), 'replacement-token');
});

test('CLIENT ONLY (mocked API): native required/minlength errors use a persistent focused alert', async () => {
    const client = harness(workspace({ user: null }));
    await client.flush();
    let prevented = false;
    client.events.invalid({
        target: { closest: () => true, validationMessage: 'Please fill out this field.' },
        preventDefault() { prevented = true; }
    });
    assert.equal(prevented, true);
    assert.match(client.alert(), /role="alert"/);
    assert.match(client.alert(), /Please fill out this field/);
    assert.equal(client.focused(), 'workspace-alert');
    client.evaluate('render()');
    assert.match(client.alert(), /Please fill out this field/);
});