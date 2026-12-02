import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const source = await readFile(new URL('../public/workspace.js', import.meta.url), 'utf8');

const restricted = (system = {}, projects = {}) => ({
    user: { id: '2', name: 'Team Member', email: 'member@example.test', isSuperuser: false },
    capabilities: { system, projects }
});

function response(data, status = 200) {
    return { ok: status >= 200 && status < 300, status, json: async () => structuredClone(data) };
}

function workspace(overrides = {}) {
    return {
        installed: true, csrfToken: 'csrf-initial', workspace: 'Test workspace',
        user: { id: '1', name: 'Test Admin', email: 'admin@example.test', isSuperuser: true },
        capabilities: { system: {}, projects: {} }, roles: [], teams: [],
        projects: [{ id: '7', name: 'Server project', description: 'From API', deadline: '2026-12-20', color: 'teal', members: ['Test Admin'] }],
        tasks: [{ id: '7:12', projectId: '7', name: 'Server task', description: '', deadline: '2026-12-15', assigneeIds: ['2'], assignee: 'Team Member', linkedAssignments: [], status: 'Queued', statusId: 'queue-id', statusAmbiguous: false }],
        statuses: [
            { id: 'queue-id', name: 'Queued', projectId: null, scope: 0 },
            { id: 'review-id', name: 'Editorial review', projectId: '7', scope: 1 },
            { id: 'done-id', name: 'Completed', projectId: null, scope: 0 }
        ],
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
        FormData: class {
            constructor(form) {
                this.entries = Object.entries(form.values)
                    .filter(([name]) => !form.elements[name].disabled)
                    .flatMap(([name, value]) => (Array.isArray(value) ? value : [value]).map((entry) => [name, entry]));
            }
            [Symbol.iterator]() { return this.entries[Symbol.iterator](); }
            getAll(name) { return this.entries.filter(([key]) => key === name).map(([, value]) => value); }
        },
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
        if (id === 'editor-form' || id === 'management-form') { editor.form = node; editor.open = true; }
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
    for (const [taskId, assigneeIds, statusId, method, url] of [
        ['', [], '', 'POST', '/api/projects/7/tasks'],
        ['7:12', ['1', '2'], 'review-id', 'PUT', '/api/projects/7/tasks/12']
    ]) {
        const client = harness();
        await client.flush();
        const values = { name: 'Changed task', description: 'Changed', deadline: '2026-12-21', assigneeIds, statusId };
        const form = client.form('editor-form', values, { type: 'task', project: '7', task: taskId });
        client.replies.push(response({ id: '7:12' }), response(workspace()));
        await client.submit(form);
        assert.equal(client.requests[1].method, method);
        assert.equal(client.requests[1].url, url);
        assert.deepEqual(JSON.parse(client.requests[1].body), { ...values, statusId: statusId || null });
        assert.equal(client.requests[2].url, '/api/workspace');
    }
});

test('CLIENT ONLY (mocked API): task editor exposes server user IDs and required field limits', async () => {
    const client = harness();
    await client.flush();
    client.evaluate("openEditor('task', '7', '7:12')");
    assert.match(client.editor.innerHTML, /name="assigneeIds" multiple/);
    assert.match(client.editor.innerHTML, /value="2" selected>Team Member/);
    assert.match(client.editor.innerHTML, /name="deadline" type="date" required/);
    assert.equal((client.editor.innerHTML.match(/maxlength="255"/g) || []).length, 2);
});

test('CLIENT ONLY (mocked API): status waits for PATCH and refetch, blocks concurrent changes, and rolls back failures', async () => {
    const client = harness();
    await client.flush();
    const pending = deferred();
    const control = { dataset: { taskStatus: '7:12' }, value: 'done-id', disabled: false };
    client.controls.push(control);
    client.replies.push(pending.promise, response(workspace({ tasks: [{ ...workspace().tasks[0], status: 'Completed', statusId: 'done-id' }] })));
    const change = client.events.change({ target: control });
    assert.equal(client.evaluate('state.tasks[0].status'), 'Queued');
    assert.equal(control.value, 'queue-id');
    await client.events.change({ target: control });
    assert.equal(client.requests.length, 2);
    pending.resolve(response({ ok: true }));
    await change;
    assert.equal(client.requests[1].url, '/api/projects/7/tasks/12/status');
    assert.equal(client.requests[1].method, 'PATCH');
    assert.deepEqual(JSON.parse(client.requests[1].body), { statusId: 'done-id' });
    assert.equal(client.evaluate('state.tasks[0].status'), 'Completed');
    control.value = 'review-id';
    client.replies.push(response({ message: 'Status denied.' }, 403));
    await client.events.change({ target: control });
    assert.equal(control.value, 'done-id');
    assert.equal(client.evaluate('state.tasks[0].status'), 'Completed');
    assert.match(client.alert(), /Status denied/);
});

test('CLIENT ONLY (mocked API): setup retains passwords only in draft, validates 12 characters, and clears on success/failure', async () => {
    for (const success of [true, false]) {
        const client = harness(workspace({ installed: false, user: null }));
        await client.flush();
        const details = { name: 'Admin', email: 'admin@example.test', password: 'short', password_confirmation: 'short' };
        await client.submit(client.form('setup-form', details));
        assert.equal(client.evaluate('setupStep'), 1);
        assert.match(client.alert(), /at least 12/);
        details.password = 'a-test-password';
        details.password_confirmation = 'different-password';
        await client.submit(client.form('setup-form', details));
        assert.match(client.alert(), /Passwords must match/);
        details.password_confirmation = details.password;
        await client.submit(client.form('setup-form', details));
        assert.equal(client.evaluate('setupStep'), 2);
        assert.equal(client.evaluate('setupDraft.password'), details.password);
        assert.doesNotMatch(client.app.innerHTML, /a-test-password|Starting projects|Preview password/);
        client.replies.push(success ? response({ ok: true, csrfToken: 'setup-token' }) : response({ errors: { email: ['Email rejected.'] } }, 422));
        if (success) client.replies.push(response(workspace()));
        await client.submit(client.form('setup-form', {}));
        assert.deepEqual(JSON.parse(client.requests[1].body), details);
        assert.equal(client.evaluate('setupDraft.password'), undefined);
        assert.equal(client.evaluate('setupDraft.password_confirmation'), undefined);
        if (success) assert.equal(client.requests[2].headers['X-CSRF-TOKEN'], 'setup-token');
        else {
            assert.equal(client.evaluate('setupStep'), 1);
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

test('CLIENT ONLY (mocked API): status options use scoped string IDs and default to no status', async () => {
    const client = harness(workspace({ statuses: [
        { id: 'global-id', name: 'Awaiting <review>', projectId: null, scope: 0 },
        { id: 'local-id', name: 'Published', projectId: '7', scope: 1 },
        { id: 'other-id', name: 'Other project', projectId: '8', scope: 1 }
    ] }));
    await client.flush();
    const options = client.evaluate("statusOptions('7')");
    assert.match(options, /value="" selected>No status/);
    assert.match(options, /value="global-id" >Awaiting &lt;review&gt;/);
    assert.match(options, /value="local-id" >Published/);
    assert.doesNotMatch(options, /other-id|Not Started|In Progress|Completed/);
    assert.equal(client.evaluate("isCompleted({ status: 'cOmPlEtEd' })"), true);
    assert.equal(client.evaluate("isCompleted({ status: 'Completed review' })"), false);
});

test('CLIENT ONLY (mocked API): arbitrary status names filter tasks and exclude other project statuses', async () => {
    const data = workspace();
    data.statuses.push({ id: 'foreign-id', name: 'Foreign status', projectId: '8', scope: 1 });
    data.tasks.push(
        { ...data.tasks[0], id: '7:13', name: 'No status task', statusId: null, status: '' },
        { ...data.tasks[0], id: '7:14', name: 'Review task', statusId: 'review-id', status: 'Editorial review' }
    );
    const client = harness(data, '#/projects/7');
    await client.flush();
    const filter = client.app.innerHTML.match(/<select id="status-filter">(.*?)<\/select>/s)[1];
    assert.match(filter, /Queued|Editorial review/);
    assert.match(filter, /No status/);
    assert.doesNotMatch(filter, /Foreign status|Not Started|In Progress/);
    assert.match(client.app.innerHTML, /value="queue-id" selected>Queued/);
    assert.doesNotMatch(client.app.innerHTML, /Priority|priority/);
    await client.events.change({ target: { id: 'status-filter', value: 'status:Editorial review', dataset: {} } });
    let table = client.app.innerHTML.match(/<table class="task-table">(.*?)<\/table>/s)[1];
    assert.match(table, /Review task/);
    assert.doesNotMatch(table, /Server task|No status task/);
    await client.events.change({ target: { id: 'status-filter', value: 'none', dataset: {} } });
    table = client.app.innerHTML.match(/<table class="task-table">(.*?)<\/table>/s)[1];
    assert.match(table, /No status task/);
    assert.doesNotMatch(table, /Server task|Review task/);
    client.evaluate("openEditor('task', '7')");
    assert.match(client.editor.innerHTML, /name="statusId"[^>]*><option value="" selected>No status/);
    assert.doesNotMatch(client.editor.innerHTML, /foreign-id|priority|assigneeId"/);
});

test('CLIENT ONLY (mocked API): multiple standalone assignees and read-only linked roles survive full task editing', async () => {
    const data = workspace();
    data.tasks[0] = { ...data.tasks[0], assigneeIds: ['1', '2'], assignee: 'Test Admin, Team Member, Role User', linkedAssignments: ['Role: Reviewer', 'Team: Design', 'Mixed: User & Role'] };
    const client = harness(data, '#/projects/7');
    await client.flush();
    assert.match(client.app.innerHTML, /Test Admin, Team Member, Role User/);
    client.evaluate("openEditor('task', '7', '7:12')");
    assert.match(client.editor.innerHTML, /name="assigneeIds" multiple/);
    assert.match(client.editor.innerHTML, /value="1" selected>Test Admin/);
    assert.match(client.editor.innerHTML, /value="2" selected>Team Member/);
    assert.match(client.editor.innerHTML, /Linked assignments \(read-only\)/);
    assert.match(client.editor.innerHTML, /Role: Reviewer|Team: Design|Mixed: User &amp; Role/);
    assert.doesNotMatch(client.editor.innerHTML, /name="linkedAssignments"|<option[^>]*>Role User/);
    const values = { name: 'Edited', description: 'Preserve links', deadline: '2026-12-20', statusId: 'queue-id', assigneeIds: ['1', '2'] };
    client.replies.push(response({ ok: true }), response(data));
    await client.submit(client.form('editor-form', values, { type: 'task', project: '7', task: '7:12' }));
    assert.deepEqual(JSON.parse(client.requests[1].body), values);
    assert.deepEqual(JSON.parse(client.evaluate('JSON.stringify(state.tasks[0].linkedAssignments)')), data.tasks[0].linkedAssignments);
    assert.match(client.app.innerHTML, /Team: Design/);
});

test('CLIENT ONLY (mocked API): ambiguous tasks disable both status selectors and PUT null to preserve native links', async () => {
    for (const status of ['Queued, Editorial review', 'Queued']) {
        const data = workspace();
        data.tasks[0] = { ...data.tasks[0], status, statusId: null, statusAmbiguous: true };
        const client = harness(data, '#/projects/7');
        await client.flush();
        assert.match(client.app.innerHTML, /data-task-status="7:12" disabled aria-describedby="task-status-warning-0"/);
        assert.match(client.app.innerHTML, /id="task-status-warning-0"[^>]*role="note"/);
        assert.match(client.app.innerHTML, /duplicate IDs or multiple status links/);
        client.evaluate("openEditor('task', '7', '7:12')");
        assert.match(client.editor.innerHTML, /name="statusId" disabled aria-describedby="editor-status-warning"/);
        assert.match(client.editor.innerHTML, /id="editor-status-warning"[^>]*role="note"/);
        const disabled = { dataset: { taskStatus: '7:12' }, value: 'done-id' };
        await client.events.change({ target: disabled });
        assert.equal(client.requests.length, 1);
        const values = { name: 'Safe edit', description: '', deadline: '2026-12-20', statusId: 'done-id', assigneeIds: ['2'] };
        const form = client.form('editor-form', values, { type: 'task', project: '7', task: '7:12' });
        form.elements.statusId.disabled = true;
        client.replies.push(response({ ok: true }), response(data));
        await client.submit(form);
        assert.deepEqual(JSON.parse(client.requests[1].body), { ...values, statusId: null });
        assert.equal(form.elements.statusId.disabled, true);
        assert.equal(client.evaluate('state.tasks[0].status'), status);
    }
});

test('CLIENT ONLY (mocked API): status clearing PATCH sends null without guessing a status name', async () => {
    const data = workspace();
    data.tasks[0] = { ...data.tasks[0], status: '', statusId: null };
    const client = harness();
    await client.flush();
    client.replies.push(response({ ok: true }), response(data));
    await client.events.change({ target: { dataset: { taskStatus: '7:12' }, value: '' } });
    assert.deepEqual(JSON.parse(client.requests[1].body), { statusId: null });
    assert.equal(client.evaluate('state.tasks[0].statusId'), null);
    assert.match(client.app.innerHTML, /class="muted">No status<\/span>/);
});

test('CLIENT ONLY (mocked API): completion progress uses only the exact case-insensitive Completed name', async () => {
    const data = workspace();
    data.tasks = ['COMPLETED', 'completed', 'Completed review', 'Done', ''].map((status, index) => ({
        ...data.tasks[0], id: `7:${index}`, name: `Task ${index}`, status, statusId: status ? `status-${index}` : null
    }));
    const client = harness(data);
    await client.flush();
    assert.equal(client.evaluate("progress('7')"), 40);
    assert.match(client.app.innerHTML, /Completed tasks[\s\S]*?<strong>2<\/strong>/);
    const deadlines = client.app.innerHTML.match(/<div class="deadline-list">(.*?)<\/section>/s)[1];
    assert.doesNotMatch(deadlines, /Task 0|Task 1|priority|badge/);
    assert.match(deadlines, /Completed review/);
    assert.match(deadlines, /No status/);
    assert.match(source, /native schema has no completion flag/);
});

test('CLIENT ONLY (mocked API): setup uses APP_NAME with two steps and native full-name limits', async () => {
    const client = harness(workspace({ installed: false, user: null, workspace: 'Configured APP_NAME' }));
    await client.flush();
    assert.match(client.app.innerHTML, /Configured APP_NAME/);
    assert.match(client.app.innerHTML, /STEP 1 OF 2/);
    assert.match(client.app.innerHTML, /name="name"[^>]*maxlength="201"/);
    assert.doesNotMatch(client.app.innerHTML, /name="workspace"|Trine Workspace/);
    assert.doesNotMatch(source, /Trine Workspace|name="workspace"|priority|assigneeId[^s]/);
    for (const [name, error] of [
        ['a'.repeat(202), /201 characters/],
        ['a'.repeat(101), /each be at most 100/],
        [`First ${'b'.repeat(101)}`, /each be at most 100/]
    ]) {
        await client.submit(client.form('setup-form', { name, email: 'admin@example.test', password: 'a-test-password', password_confirmation: 'a-test-password' }));
        assert.match(client.alert(), error);
        assert.equal(client.evaluate('setupStep'), 1);
        assert.equal(client.requests.length, 1);
    }
    const name = `${'a'.repeat(100)} ${'b'.repeat(100)}`;
    await client.submit(client.form('setup-form', { name, email: 'admin@example.test', password: 'a-test-password', password_confirmation: 'a-test-password' }));
    assert.equal(client.evaluate('setupStep'), 2);
    assert.match(client.app.innerHTML, /STEP 2 OF 2/);
    assert.match(client.app.innerHTML, /Configured APP_NAME/);
    assert.equal(client.evaluate('setupDraft.name'), name);
});

test('CLIENT ONLY (mocked API): write conflicts display errors and retain task, project, and login entries without retries', async () => {
    for (const [id, values, dataset] of [
        ['editor-form', { name: 'Unsaved', description: 'Keep me', deadline: '2026-12-20' }, { type: 'project' }],
        ['editor-form', { name: 'Unsaved', description: '', deadline: '2026-12-20', assigneeIds: ['1', '2'], statusId: 'queue-id' }, { type: 'task', project: '7', task: '7:12' }],
        ['login-form', { email: 'admin@example.test', password: 'a-test-password' }, {}]
    ]) {
        const client = harness();
        await client.flush();
        const form = client.form(id, values, dataset);
        client.replies.push(response({ message: 'Native audit collision. Please submit again later.' }, 409));
        await client.submit(form);
        assert.equal(client.requests.length, 2);
        assert.match(client.alert(), /Native audit collision/);
        assert.deepEqual(form.values, values);
        assert.equal(form.elements.password?.value, values.password);
        assert.equal(client.evaluate('needsRefresh'), false);
        assert.equal(client.evaluate('busy'), false);
        if (id === 'editor-form') assert.equal(client.editor.open, true);
    }
});

test('CLIENT ONLY (mocked API): setup, status, and logout conflicts are visible without automatic retry or state loss', async () => {
    const client = harness(workspace({ installed: false, user: null }));
    await client.flush();
    const details = { name: 'Admin', email: 'admin@example.test', password: 'a-test-password', password_confirmation: 'a-test-password' };
    await client.submit(client.form('setup-form', details));
    client.replies.push(response({ message: 'Audit collision' }, 409));
    await client.submit(client.form('setup-form', {}));
    assert.equal(client.requests.length, 2);
    assert.equal(client.evaluate('setupStep'), 2);
    assert.deepEqual(JSON.parse(client.evaluate('JSON.stringify(setupDraft)')), details);
    assert.doesNotMatch(client.app.innerHTML, /a-test-password/);
    assert.match(client.alert(), /Audit collision/);
    const authenticated = harness();
    await authenticated.flush();
    const control = { dataset: { taskStatus: '7:12' }, value: 'review-id' };
    authenticated.replies.push(response({ message: 'Status audit collision' }, 409));
    await authenticated.events.change({ target: control });
    assert.equal(authenticated.requests.length, 2);
    assert.equal(control.value, 'queue-id');
    assert.match(authenticated.alert(), /Status audit collision/);
    authenticated.replies.push(response({ message: 'Logout audit collision' }, 409));
    await authenticated.click('logout');
    assert.equal(authenticated.requests.length, 3);
    assert.equal(authenticated.evaluate('state.user.id'), '1');
    assert.match(authenticated.alert(), /Logout audit collision/);
});

test('CLIENT ONLY: capability-aware navigation and audit routes never expose filtered data', async () => {
    const data = workspace({ ...restricted(), activity: [{ action: 'SECRET AUDIT', details: '', user: 'Admin', at: '2026-12-01' }] });
    for (const route of ['dashboard', 'audit', 'users', 'roles', 'teams']) {
        const client = harness(data, `#/${route}`);
        await client.flush();
        assert.doesNotMatch(client.app.innerHTML, /SECRET AUDIT|Recent activity|#\/audit|#\/users|#\/roles|#\/teams|data-action="new-project"/);
        assert.match(client.app.innerHTML, /<small>User<\/small>/);
        if (route !== 'dashboard') assert.equal(client.location.hash, '#/dashboard');
    }
    const allowed = harness(workspace({ ...restricted({ 'system.users': 'read', 'system.roles': 'read', 'system.teams': 'read', 'system.audit': 'read' }) }));
    await allowed.flush();
    for (const page of ['users', 'roles', 'teams', 'audit']) assert.match(allowed.app.innerHTML, new RegExp(`#/${page}`));
});

test('CLIENT ONLY: project task access is scoped and read-only views have no write controls', async () => {
    for (const level of ['none', 'read']) {
        const client = harness(workspace({ ...restricted({}, { '7': { 'project.projects': 'read', 'project.tasks': level } }) }), '#/projects/7');
        await client.flush();
        assert.doesNotMatch(client.app.innerHTML, /data-action="(?:new-task|edit-task)"|data-task-status=/);
        if (level === 'none') assert.doesNotMatch(client.app.innerHTML, /Server task/);
        else assert.match(client.app.innerHTML, /Server task/);
    }
});

test('CLIENT ONLY: user creation works without role visibility and retains values on validation failure', async () => {
    const client = harness(workspace({ ...restricted({ 'system.users': 'write' }) }), '#/users');
    await client.flush();
    client.evaluate("openManagement('user')");
    assert.match(client.editor.innerHTML, /name="firstName"/);
    assert.match(client.editor.innerHTML, /Role assignments are unavailable/);
    assert.doesNotMatch(client.editor.innerHTML, /name="roleIds"/);
    const values = { firstName: 'New', lastName: 'Person', email: 'new@example.test', password: 'a-secure-password' };
    const form = client.form('management-form', values, { type: 'user', id: '' });
    client.replies.push(response({ errors: { email: ['Email is already taken.'] } }, 422));
    await client.submit(form);
    assert.equal(client.editor.open, true);
    assert.deepEqual(form.values, values);
    assert.match(client.alert(), /Email is already taken/);
    assert.deepEqual(JSON.parse(client.requests[1].body), { ...values, roleIds: [] });
    client.replies.push(response({ id: '3' }, 201), response(workspace({ ...restricted({ 'system.users': 'write' }) })));
    await client.submit(form);
    assert.equal(client.requests[2].url, '/api/users');
    assert.equal(client.requests[3].url, '/api/workspace');
});

test('CLIENT ONLY: role scopes use native global and project contracts with bounded permission options', async () => {
    const client = harness(workspace({ ...restricted({ 'system.roles': 'write', 'system.users': 'read' }, { '7': { 'project.projects': 'read', 'project.roles': 'write', 'project.tasks': 'read' } }) }), '#/roles');
    await client.flush();
    client.evaluate("openManagement('role')");
    assert.match(client.editor.innerHTML, /value="global"/);
    assert.match(client.editor.innerHTML, /value="system"/);
    assert.match(client.editor.innerHTML, /value="all-projects"/);
    assert.match(client.editor.innerHTML, /value="project"/);
    const global = client.evaluate("permissionTable('global', null)");
    assert.match(global, /Global project permissions cannot be delegated/);
    assert.doesNotMatch(global.match(/name="permission:project.tasks"[\s\S]*?<\/select>/)[0], /value="read"|value="write"/);
    const project = client.evaluate("permissionTable('project', '7')");
    assert.doesNotMatch(project, /system\.users/);
    assert.match(project.match(/name="permission:project.tasks"[\s\S]*?<\/select>/)[0], /value="read"/);
    assert.doesNotMatch(project.match(/name="permission:project.tasks"[\s\S]*?<\/select>/)[0], /value="write"/);
    const values = { name: 'Project reviewer', scope: 'project', projectId: '7', 'permission:project.tasks': 'read' };
    const form = client.form('management-form', values, { type: 'role', id: '' });
    client.replies.push(response({ id: '4' }, 201), response(workspace({ ...restricted({ 'system.roles': 'write', 'system.users': 'read' }, { '7': { 'project.projects': 'read', 'project.roles': 'write', 'project.tasks': 'read' } }) })));
    await client.submit(form);
    assert.deepEqual(JSON.parse(client.requests[1].body), { name: 'Project reviewer', scope: 'project', projectId: '7', permissions: { 'project.tasks': 'read' } });
});

test('CLIENT ONLY: superuser edits role, user roles and team using exact endpoints', async () => {
    const data = workspace({ roles: [{ id: '4', name: 'Reviewer', scope: 'global', projectId: null, permissions: { 'system.users': 'read' } }], teams: [{ id: '6', name: 'Team', description: '', managerId: '1', memberIds: ['2'], roleIds: ['4'] }] });
    for (const [type, id, values, url, expected] of [
        ['role', '4', { name: 'Updated', 'permission:system.users': 'write' }, '/api/roles/4', { name: 'Updated', permissions: { 'system.users': 'write' } }],
        ['user', '2', { roleIds: ['4'] }, '/api/users/2/roles', { roleIds: ['4'] }],
        ['team', '6', { name: 'Updated', description: '', managerId: '1', memberIds: ['2'], roleIds: ['4'] }, '/api/teams/6', { name: 'Updated', description: null, managerId: '1', memberIds: ['2'], roleIds: ['4'] }]
    ]) {
        const client = harness(data);
        await client.flush();
        const form = client.form('management-form', values, { type, id });
        client.replies.push(response({ ok: true }), response(data));
        await client.submit(form);
        assert.equal(client.requests[1].method, 'PUT');
        assert.equal(client.requests[1].url, url);
        assert.deepEqual(JSON.parse(client.requests[1].body), expected);
        assert.equal(client.requests[2].url, '/api/workspace');
    }
});

test('CLIENT ONLY: team creation requires all visibility and non-superusers cannot replace hidden roles', async () => {
    const system = { 'system.users': 'read', 'system.roles': 'read', 'system.teams': 'write' };
    const data = workspace({ ...restricted(system), teams: [{ id: '6', name: 'Existing', managerId: '1', memberIds: [], roleIds: [] }] });
    const client = harness(data, '#/teams');
    await client.flush();
    assert.match(client.app.innerHTML, /only be edited by a superuser/);
    assert.doesNotMatch(client.app.innerHTML, /data-action="edit-team"/);
    client.evaluate("openManagement('team')");
    assert.match(client.editor.innerHTML, /Only a superuser can assign roles/);
    const values = { name: 'New team', description: '', managerId: '1', memberIds: ['2'] };
    const form = client.form('management-form', values, { type: 'team', id: '' });
    client.replies.push(response({ id: '8' }), response(data));
    await client.submit(form);
    assert.deepEqual(JSON.parse(client.requests[1].body), { ...values, description: null, roleIds: [] });
});

test('CLIENT ONLY: task updates preserve hidden team and user links and send team IDs only with full access', async () => {
    for (const visible of [false, true]) {
        const system = visible ? { 'system.users': 'read', 'system.roles': 'read', 'system.teams': 'read' } : {};
        const data = workspace({ ...restricted(system, { '7': { 'project.projects': 'read', 'project.tasks': 'write', 'project.teams': 'write' } }), teams: [{ id: '6', name: 'Team' }] });
        const client = harness(data);
        await client.flush();
        client.evaluate("openEditor('task', '7', '7:12')");
        assert.equal(client.editor.innerHTML.includes('name="teamIds"'), visible);
        const values = { name: 'Task', description: '', deadline: '2026-12-20', statusId: '', assigneeIds: ['2'], teamIds: ['6'] };
        const form = client.form('editor-form', values, { type: 'task', project: '7', task: '7:12' });
        client.replies.push(response({ ok: true }), response(data));
        await client.submit(form);
        const body = JSON.parse(client.requests[1].body);
        assert.deepEqual(body.assigneeIds, visible ? ['2'] : []);
        if (visible) assert.deepEqual(body.teamIds, ['6']);
        else assert.equal('teamIds' in body, false);
    }
});

test('CLIENT ONLY: project-role writers can create project roles without system role visibility', async () => {
    const data = workspace({ ...restricted({}, { '7': { 'project.projects': 'read', 'project.roles': 'write', 'project.tasks': 'write' } }), roles: [] });
    const client = harness(data, '#/roles');
    await client.flush();
    assert.match(client.app.innerHTML, /data-action="new-role"/);
    client.evaluate("openManagement('role')");
    assert.match(client.editor.innerHTML, /value="project"/);
    assert.doesNotMatch(client.editor.innerHTML, /value="global"|permission:system\.users/);
    assert.match(client.editor.innerHTML, /permission:project\.tasks/);
});

test('CLIENT ONLY: all-projects and system role creation send the selected native scope and null project', async () => {
    for (const [scope, code] of [['system', 'system.users'], ['all-projects', 'project.tasks']]) {
        const client = harness();
        await client.flush();
        const form = client.form('management-form', { name: 'Role', scope, projectId: '7', [`permission:${code}`]: 'write' }, { type: 'role', id: '' });
        client.replies.push(response({ id: '4' }), response(workspace()));
        await client.submit(form);
        assert.deepEqual(JSON.parse(client.requests[1].body), { name: 'Role', scope, projectId: null, permissions: { [code]: 'write' } });
        assert.equal(client.requests[1].headers['X-CSRF-TOKEN'], 'csrf-initial');
    }
});