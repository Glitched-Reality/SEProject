const app = document.querySelector('#app');
const editor = document.querySelector('#editor');
let state = null;
let csrfToken = '';
let loading = true;
let loadError = '';
let alertMessage = '';
let busy = false;
let needsRefresh = false;
let search = '';
let statusFilter = '';
let setupStep = 1;
let setupDraft = { name: '', email: '' };

class ApiError extends Error {
    constructor(message, status = 0) {
        super(message);
        this.status = status;
    }
}

async function api(path, { method = 'GET', body } = {}) {
    let response;
    try {
        response = await fetch(path, {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, ...(body ? { 'Content-Type': 'application/json' } : {}) },
            ...(body ? { body: JSON.stringify(body) } : {})
        });
    } catch {
        throw new ApiError('Cannot reach the API. A running PHP/Laravel backend is required; the Node preview server is not a real database.');
    }
    let data;
    try { data = await response.json(); }
    catch {
        if (response.status >= 500) {
            throw new ApiError(`The server could not load the workspace (HTTP ${response.status}). Check the latest exception in storage/logs/laravel.log on the server.`, response.status);
        }
        throw new ApiError('The API did not return JSON. A running PHP/Laravel backend is required; the Node preview server is not a real database.', response.status);
    }
    if (typeof data?.csrfToken === 'string') csrfToken = data.csrfToken;
    if (!response.ok) {
        if (response.status >= 500) {
            throw new ApiError(`The server could not load the workspace (HTTP ${response.status}). Check the latest exception in storage/logs/laravel.log on the server.`, response.status);
        }
        const messages = Object.values(data?.errors || {}).flat().filter((message) => typeof message === 'string');
        throw new ApiError(messages.join(' ') || data?.message || `Request failed (${response.status}).`, response.status);
    }
    return data;
}

async function loadWorkspace() {
    const workspace = await api('/api/workspace');
    if (typeof workspace?.installed !== 'boolean' || typeof workspace.csrfToken !== 'string' ||
        !['projects', 'tasks', 'users', 'activity', 'statuses'].every((key) => Array.isArray(workspace[key]))) {
        throw new ApiError('Invalid workspace API response. A running PHP/Laravel backend is required; the Node preview server is not a real database.');
    }
    state = workspace;
    csrfToken = workspace.csrfToken;
    needsRefresh = false;
}

async function load(requireLogin = false) {
    loading = true;
    loadError = '';
    render();
    try {
        await loadWorkspace();
        if (requireLogin && state.installed) state = { ...state, user: null, projects: [], tasks: [], users: [], activity: [], statuses: [] };
    }
    catch (error) { state = null; loadError = error.message; }
    finally { loading = false; render(); }
}

function showError(message) {
    alertMessage = message;
    document.querySelector('#workspace-alert')?.remove();
    const container = editor.open ? editor.querySelector('form') : document.querySelector('#main');
    if (!container) return;
    container.insertAdjacentHTML('afterbegin', `<div id="workspace-alert" class="notice" role="alert" tabindex="-1">${escapeHtml(message)}${needsRefresh ? '<p>The write succeeded, but the latest workspace could not be loaded. Reload before making more changes.</p><button type="button" class="button secondary" data-action="retry">Retry loading workspace</button>' : ''}</div>`);
    document.querySelector('#workspace-alert')?.focus();
}

function setBusy(value) {
    busy = value;
    if (value) {
        document.querySelectorAll('button, input, select, textarea').forEach((control) => {
            if (!control.disabled) { control.dataset.busyDisabled = 'true'; control.disabled = true; }
        });
    } else {
        document.querySelectorAll('[data-busy-disabled]').forEach((control) => {
            control.disabled = false;
            delete control.dataset.busyDisabled;
        });
    }
}

async function handleFailure(error) {
    if ([401, 419].includes(error.status)) {
        state = null;
        csrfToken = '';
        needsRefresh = false;
        setupDraft = { name: '', email: '' };
        setupStep = 1;
        search = '';
        statusFilter = '';
        if (editor.open) editor.close();
        history.replaceState(null, '', '#/login');
        await load(true);
        showError('Your session expired. Please sign in again.');
    } else showError(error.message);
}

const taskPath = (task) => `/api/projects/${encodeURIComponent(task.projectId)}/tasks/${encodeURIComponent(task.id.split(':').pop())}`;

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character]));
const icon = (name) => `<i class="bi bi-${name}" aria-hidden="true"></i>`;
const today = () => new Date().toLocaleDateString('en-CA');
const dateLabel = (date) => date ? new Date(`${date}T12:00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : 'No deadline';
const initials = (name) => name.split(/\s+/).filter(Boolean).map((part) => part[0]).slice(0, 2).join('').toUpperCase();
const can = (code, level = 'read', projectId = null) => {
    if (!state?.user) return false;
    if (state.user.isSuperuser === true) return true;
    const actual = projectId === null ? state.capabilities?.system?.[code] : state.capabilities?.projects?.[projectId]?.[code];
    return level === 'write' ? actual === 'write' : actual === 'read' || actual === 'write';
};
const permissionCodes = ['system.users', 'system.roles', 'system.teams', 'system.projects', 'system.audit', 'project.projects', 'project.tasks', 'project.teams', 'project.roles'];
const roles = () => state.roles || [];
const teams = () => state.teams || [];
const canSeeTeams = () => can('system.teams') && can('system.users') && can('system.roles');
const canWriteTeams = () => canSeeTeams() && can('system.teams', 'write');
const canWriteTask = (projectId) => can('project.projects', 'read', projectId) && can('project.tasks', 'write', projectId);
const canWriteTaskTeams = (projectId) => canSeeTeams() && can('project.teams', 'write', projectId);
const roleScopeWritable = (projectId) => projectId === null ? can('system.roles', 'write') : can('project.projects', 'read', projectId) && can('project.roles', 'write', projectId);
const delegableLevel = (code, projectId) => {
    if (state.user.isSuperuser) return 'write';
    if (projectId === null && code.startsWith('project.')) return 'none';
    return projectId === null ? state.capabilities?.system?.[code] || 'none' : state.capabilities?.projects?.[projectId]?.[code] || 'none';
};
const delegableRole = (role) => {
    if (!['global', 'project'].includes(role.scope) || !roleScopeWritable(role.projectId)) return false;
    return Object.entries(role.permissions || {}).every(([code, level]) => permissionCodes.includes(code) && ['none', 'read', 'write'].includes(level) && (role.scope !== 'project' || code.startsWith('project.')) && (level === 'none' || delegableLevel(code, role.projectId) === 'write' || (level === 'read' && delegableLevel(code, role.projectId) === 'read')));
};
const selectOptions = (items, selected = []) => items.map((item) => `<option value="${escapeHtml(item.id)}" ${selected.includes(item.id) ? 'selected' : ''}>${escapeHtml(item.name)}</option>`).join('');
const canManage = (page) => page === 'users' ? can('system.users') : page === 'roles' ? can('system.roles') || state.projects.some((project) => roleScopeWritable(project.id)) : page === 'teams' ? canSeeTeams() : page === 'audit' ? can('system.audit') : true;
const tasksFor = (id) => state.tasks.filter((task) => task.projectId === id);
// The native schema has no completion flag; only the exact name Completed (case-insensitive) counts.
const isCompleted = (task) => task.status.toLowerCase() === 'completed';
const statusesFor = (projectId) => state.statuses.filter((status) => status.projectId === null || status.projectId === projectId);
const statusOptions = (projectId, selectedId = null) => [{ id: '', name: 'No status' }, ...statusesFor(projectId)].map((status) => `<option value="${escapeHtml(status.id)}" ${(selectedId ?? '') === status.id ? 'selected' : ''}>${escapeHtml(status.name)}</option>`).join('');
const progress = (id) => { const tasks = tasksFor(id); return tasks.length ? Math.round(tasks.filter(isCompleted).length / tasks.length * 100) : 0; };
const statusClass = (value) => escapeHtml(value.toLowerCase().replace(/[^a-z0-9_-]+/g, '-'));
const statusLabel = (task) => task.status || 'No status';
const ambiguityWarning = (task, warningId) => task.statusAmbiguous ? `<small id="${escapeHtml(warningId)}" class="notice" role="note">Status cannot be changed because this task has duplicate IDs or multiple status links. Existing status links will be preserved.</small>` : '';
const linkedAssignments = (task) => task?.linkedAssignments?.length ? `<div><span class="muted">Linked assignments (read-only)</span><ul>${task.linkedAssignments.map((assignment) => `<li>${escapeHtml(typeof assignment === 'string' ? assignment : [assignment.role, assignment.team].filter(Boolean).join(' / ') || 'Linked assignment')}</li>`).join('')}</ul></div>` : '';
const projectLink = (project) => `#/projects/${encodeURIComponent(project.id)}`;

function pageHeader(eyebrow, title, subtitle, action = '') {
    return `<div class="page-heading"><div><div class="eyebrow">${eyebrow}</div><h1>${escapeHtml(title)}</h1><p>${escapeHtml(subtitle)}</p></div>${action}</div>`;
}

function shell(content, page) {
    const navigation = [['dashboard', 'grid-1x2', 'Dashboard'], ['projects', 'collection', 'Projects'], ['users', 'people', 'Users'], ['roles', 'shield-lock', 'Roles'], ['teams', 'people-fill', 'Teams'], ['audit', 'clock-history', 'Audit log']].filter(([id]) => canManage(id));
    return `<div class="workspace-shell"><aside class="sidebar"><a href="#/dashboard" class="brand"><span class="brand-mark">${icon('intersect')}</span><span>Multi Project<span class="brand-subtitle">MANAGER</span></span></a><div class="workspace-label"><span class="workspace-avatar">${escapeHtml(initials(state.workspace))}</span><span>${escapeHtml(state.workspace)}<small>Team workspace</small></span></div><div class="nav-label">WORKSPACE</div><nav aria-label="Main navigation">${navigation.map(([id, symbol, label]) => `<a href="#/${id}" ${page === id ? 'class="active" aria-current="page"' : ''}>${icon(symbol)}${label}${id === 'projects' ? `<span class="count">${state.projects.length}</span>` : ''}</a>`).join('')}</nav><div class="sidebar-projects"><div class="nav-label">YOUR PROJECTS<button class="icon-button" data-action="new-project" title="New project" aria-label="New project">${icon('plus-lg')}</button></div>${state.projects.map((project) => `<a href="${projectLink(project)}"><span class="project-dot ${project.color}"></span><span>${escapeHtml(project.name)}</span></a>`).join('')}</div><div class="sidebar-bottom"><span class="connection"><span></span>Database workspace</span><div class="profile"><span class="avatar">${escapeHtml(initials(state.user.name))}</span><span class="profile-name">${escapeHtml(state.user.name)}<small>${state.user.isSuperuser ? 'Superuser' : 'User'}</small></span><button type="button" class="icon-button" data-action="logout" title="Sign out" aria-label="Sign out">${icon('box-arrow-right')}</button></div></div></aside><div class="main-area"><header class="topbar"><div class="breadcrumb">Workspace ${icon('chevron-right')} <strong>${navigation.find(([id]) => id === page)?.[2] || 'Overview'}</strong></div><div class="topbar-right"><span class="topbar-date">${new Date().toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}</span><span class="avatar small">${escapeHtml(initials(state.user.name))}</span></div></header><main id="main" tabindex="-1">${content}<footer class="page-footer"><span>Multi Project Manager</span><span>Trine University / Software Engineering</span></footer></main></div></div>`;
}

function projectTableFull(projects) {
    return `<div class="table-scroll"><table><thead><tr><th>Project name</th><th>Team</th><th>Deadline</th><th>Progress</th><th><span class="sr-only">Open project</span></th></tr></thead><tbody>${projects.map((project) => `<tr><td><a class="project-name" href="${projectLink(project)}"><span class="project-symbol ${project.color}">${icon('folder2')}</span><span>${escapeHtml(project.name)}<small>${escapeHtml(project.description)}</small></span></a></td><td><div class="avatar-stack">${project.members.map((member) => `<span class="avatar small" title="${escapeHtml(member)}">${escapeHtml(initials(member))}</span>`).join('') || '<span class="muted">No members</span>'}</div></td><td class="nowrap">${dateLabel(project.deadline)}</td><td><div class="progress-cell"><progress max="100" value="${progress(project.id)}" aria-label="${escapeHtml(project.name)} progress"></progress><span>${progress(project.id)}%</span></div></td><td><a class="icon-button" href="${projectLink(project)}" title="Open ${escapeHtml(project.name)}" aria-label="Open ${escapeHtml(project.name)}">${icon('arrow-up-right')}</a></td></tr>`).join('') || '<tr><td colspan="5" class="empty">No projects found.</td></tr>'}</tbody></table></div>`;
}

function projectTable(projects) {
    if (projects.every((project) => can('project.tasks', 'read', project.id))) return projectTableFull(projects);
    return `<div class="table-scroll"><table><thead><tr><th>Project name</th><th>Team</th><th>Deadline</th><th>Progress</th><th><span class="sr-only">Open project</span></th></tr></thead><tbody>${projects.map((project) => `<tr><td><a class="project-name" href="${projectLink(project)}"><span class="project-symbol ${project.color}">${icon('folder2')}</span><span>${escapeHtml(project.name)}<small>${escapeHtml(project.description)}</small></span></a></td><td>${escapeHtml(project.members.join(', ') || 'No members visible')}</td><td>${dateLabel(project.deadline)}</td><td>${can('project.tasks', 'read', project.id) ? `${progress(project.id)}%` : 'Unavailable'}</td><td><a class="icon-button" href="${projectLink(project)}" aria-label="Open ${escapeHtml(project.name)}">${icon('arrow-up-right')}</a></td></tr>`).join('') || '<tr><td colspan="5" class="empty">No projects found.</td></tr>'}</tbody></table></div>`;
}

function dashboardWithAudit() {
    const completed = state.tasks.filter(isCompleted).length;
    const overdue = state.tasks.filter((task) => !isCompleted(task) && task.deadline && task.deadline < today()).length;
    const upcoming = state.tasks.filter((task) => !isCompleted(task) && task.deadline).sort((first, second) => first.deadline.localeCompare(second.deadline)).slice(0, 4);
    return shell(`${pageHeader('WORKSPACE OVERVIEW', 'Dashboard', `Welcome back, ${state.user.name.split(' ')[0]}. Here is where things stand.`, can('system.projects', 'write') ? '<button class="button primary" data-action="new-project">' + icon('plus-lg') + 'New project</button>' : '')}<div class="stats">${[['Total projects', state.projects.length, 'collection', 'teal', 'Across your workspace'], ['Active tasks', state.tasks.length - completed, 'list-check', 'blue', 'Ready or in progress'], ['Completed tasks', completed, 'check2-circle', 'green', 'One step closer'], ['Overdue tasks', overdue, 'exclamation-circle', 'red', 'Need your attention']].map(([label, count, symbol, color, detail]) => `<div class="stat"><div class="stat-label">${label}<span class="stat-icon ${color}">${icon(symbol)}</span></div><strong>${count}</strong><small>${detail}</small></div>`).join('')}</div><section class="section"><div class="section-heading"><div><h2>Current projects <span class="inline-count">${state.projects.length}</span></h2><p>The big picture, all in one place.</p></div><a class="text-link" href="#/projects">All projects ${icon('arrow-right')}</a></div>${projectTable(state.projects)}</section><div class="dashboard-bottom"><section class="section"><div class="section-heading"><div><h2>Upcoming deadlines</h2><p>What is next on the calendar.</p></div>${icon('calendar3')}</div><div class="deadline-list">${upcoming.map((task) => { const project = state.projects.find((item) => item.id === task.projectId); return `<a class="deadline-item" href="${projectLink(project)}"><span class="date-tile ${task.deadline < today() ? 'late' : ''}"><small>${new Date(`${task.deadline}T12:00:00`).toLocaleDateString('en-US', { month: 'short' })}</small>${new Date(`${task.deadline}T12:00:00`).getDate()}</span><span class="deadline-name">${escapeHtml(task.name)}<small>${escapeHtml(project.name)}</small></span><span class="muted">${escapeHtml(statusLabel(task))}</span></a>`; }).join('') || '<p class="empty">No upcoming deadlines.</p>'}</div></section><section class="section"><div class="section-heading"><div><h2>Recent activity</h2><p>The latest from your workspace.</p></div><a href="#/audit" class="text-link">View log ${icon('arrow-right')}</a></div><div class="activity-list">${state.activity.slice(0, 4).map((entry) => `<div class="activity-item"><span class="activity-symbol">${icon('clock-history')}</span><div><strong>${escapeHtml(entry.action)}</strong><p>${escapeHtml(entry.details)}</p><small>${escapeHtml(entry.user)} &middot; ${dateLabel(entry.at.slice(0, 10))}</small></div></div>`).join('')}</div></section></div>`, 'dashboard');
}

function projectsPage() {
    const filtered = state.projects.filter((project) => `${project.name} ${project.description}`.toLowerCase().includes(search.toLowerCase()));
    return shell(`${pageHeader('WORKSPACE', 'Projects', 'A shared space for every moving part.', can('system.projects', 'write') ? '<button class="button primary" data-action="new-project">' + icon('plus-lg') + 'New project</button>' : '')}<div class="toolbar"><label class="search">${icon('search')}<input id="project-search" type="search" placeholder="Search projects..." aria-label="Search projects" value="${escapeHtml(search)}"></label><span class="muted">${filtered.length} projects</span></div><section class="section">${projectTable(filtered)}</section>`, 'projects');
}

function writableProjectPage(id) {
    const project = state.projects.find((item) => item.id === id);
    if (!project) return shell(`${pageHeader('PROJECTS', 'Project not found', 'This project is no longer available.')}<a class="button secondary" href="#/projects">Back to projects</a>`, 'projects');
    const filters = [{ value: '', name: 'All statuses' }, { value: 'none', name: 'No status' }, ...[...new Set(statusesFor(id).map((status) => status.name))].map((name) => ({ value: `status:${name}`, name }))];
    if (!filters.some((filter) => filter.value === statusFilter)) statusFilter = '';
    const tasks = tasksFor(id).filter((task) => !statusFilter || (statusFilter === 'none' ? task.statusId === null && !task.statusAmbiguous : task.status === statusFilter.slice(7)));
    const rows = tasks.map((task, index) => {
        const warningId = `task-status-warning-${index}`;
        return `<tr><td><button class="task-name" data-action="edit-task" data-id="${escapeHtml(task.id)}">${escapeHtml(task.name)}</button><small class="task-description">${escapeHtml(task.description)}</small></td><td>${escapeHtml(task.assignee || 'Unassigned')}${linkedAssignments(task)}</td><td class="nowrap ${task.deadline && task.deadline < today() && !isCompleted(task) ? 'overdue-text' : ''}">${dateLabel(task.deadline)}</td><td><label><span class="sr-only">Status for ${escapeHtml(task.name)}</span><select class="status-select ${statusClass(task.status)}" data-task-status="${escapeHtml(task.id)}" ${task.statusAmbiguous ? `disabled aria-describedby="${warningId}"` : ''}>${statusOptions(id, task.statusId)}</select></label>${task.statusAmbiguous ? `<span>${escapeHtml(statusLabel(task))}</span>` : ''}${ambiguityWarning(task, warningId)}</td><td><button class="icon-button" data-action="edit-task" data-id="${escapeHtml(task.id)}" title="Edit task" aria-label="Edit ${escapeHtml(task.name)}">${icon('pencil')}</button></td></tr>`;
    }).join('');
    return shell(`<a href="#/projects" class="back-link">${icon('arrow-left')} All projects</a>${pageHeader('PROJECT WORKSPACE', project.name, project.description, `<button class="button primary" data-action="new-task" data-project="${escapeHtml(project.id)}">${icon('plus-lg')}New task</button>`)}<div class="project-summary"><div><span class="muted">Deadline</span><strong>${icon('calendar3')} ${dateLabel(project.deadline)}</strong></div><div><span class="muted">Project progress</span><strong>${tasksFor(id).filter(isCompleted).length} of ${tasksFor(id).length} tasks complete</strong><progress max="100" value="${progress(id)}" aria-label="Project progress"></progress></div><div><span class="muted">Team</span><strong>${escapeHtml(project.members.join(', ') || 'No members yet')}</strong></div></div><section class="section"><div class="section-heading"><div><h2>Tasks <span class="inline-count">${tasksFor(id).length}</span></h2><p>From the first idea to the final check.</p></div><label class="filter"><span class="sr-only">Filter task status</span><select id="status-filter">${filters.map((filter) => `<option value="${escapeHtml(filter.value)}" ${statusFilter === filter.value ? 'selected' : ''}>${escapeHtml(filter.name)}</option>`).join('')}</select></label></div><div class="table-scroll"><table class="task-table"><thead><tr><th>Task name</th><th>Assigned to</th><th>Deadline</th><th>Status</th><th><span class="sr-only">Edit</span></th></tr></thead><tbody>${rows || '<tr><td colspan="5" class="empty">No tasks here yet.</td></tr>'}</tbody></table></div></section><section class="section"><div class="section-heading"><h2>Project calendar</h2>${icon('calendar3')}</div><div class="calendar-events">${tasksFor(id).filter((task) => task.deadline && !isCompleted(task)).sort((first, second) => first.deadline.localeCompare(second.deadline)).map((task) => `<div><span class="project-dot ${project.color}"></span><time datetime="${task.deadline}">${dateLabel(task.deadline)}</time><span>${escapeHtml(task.name)}</span></div>`).join('') || '<p class="muted">No pending deadlines.</p>'}</div></section>`, 'projects');
}

function auditPage() {
    return shell(`${pageHeader('WORKSPACE', 'Audit log', 'A record of the changes that move work forward.')}<section class="section"><div class="table-scroll"><table><thead><tr><th>Date</th><th>User</th><th>Project</th><th>Action</th><th>Details</th></tr></thead><tbody>${state.activity.map((entry) => `<tr><td class="nowrap">${dateLabel(entry.at.slice(0, 10))}</td><td>${escapeHtml(entry.user)}</td><td>${escapeHtml(entry.project)}</td><td>${escapeHtml(entry.action)}</td><td>${escapeHtml(entry.details)}</td></tr>`).join('')}</tbody></table></div></section>`, 'audit');
}

function dashboard() {
    if (canManage('audit')) return dashboardWithAudit();
    const action = can('system.projects', 'write') ? `<button class="button primary" data-action="new-project">${icon('plus-lg')}New project</button>` : '';
    return shell(`${pageHeader('WORKSPACE OVERVIEW', 'Dashboard', `Welcome back, ${state.user.name.split(' ')[0]}.`, action)}<section class="section"><div class="section-heading"><h2>Current projects <span class="inline-count">${state.projects.length}</span></h2><a class="text-link" href="#/projects">All projects ${icon('arrow-right')}</a></div>${projectTable(state.projects)}</section>`, 'dashboard');
}

function projectPage(id) {
    if (canWriteTask(id)) return writableProjectPage(id);
    const project = state.projects.find((item) => item.id === id);
    if (!project) return shell(`${pageHeader('PROJECTS', 'Project not found', 'This project is no longer available.')}<a class="button secondary" href="#/projects">Back to projects</a>`, 'projects');
    const readable = can('project.tasks', 'read', id);
    const filters = [{ value: '', name: 'All statuses' }, { value: 'none', name: 'No status' }, ...[...new Set(statusesFor(id).map((status) => status.name))].map((name) => ({ value: `status:${name}`, name }))];
    if (!filters.some((filter) => filter.value === statusFilter)) statusFilter = '';
    const rows = tasksFor(id).filter((task) => !statusFilter || (statusFilter === 'none' ? task.statusId === null && !task.statusAmbiguous : task.status === statusFilter.slice(7))).map((task) => `<tr><td>${escapeHtml(task.name)}<small class="task-description">${escapeHtml(task.description)}</small></td><td>${escapeHtml(task.assignee || 'Unassigned')}${linkedAssignments(task)}</td><td>${dateLabel(task.deadline)}</td><td>${escapeHtml(statusLabel(task))}${ambiguityWarning(task, `warning-${task.id}`)}</td></tr>`).join('');
    const tasks = readable ? `<section class="section"><div class="section-heading"><h2>Tasks</h2><label class="filter"><span class="sr-only">Filter task status</span><select id="status-filter">${filters.map((filter) => `<option value="${escapeHtml(filter.value)}" ${statusFilter === filter.value ? 'selected' : ''}>${escapeHtml(filter.name)}</option>`).join('')}</select></label></div><div class="table-scroll"><table class="task-table"><thead><tr><th>Task</th><th>Assigned to</th><th>Deadline</th><th>Status</th></tr></thead><tbody>${rows || '<tr><td colspan="4" class="empty">No tasks here yet.</td></tr>'}</tbody></table></div></section>` : '<p class="notice">Task access is unavailable for this project.</p>';
    return shell(`<a href="#/projects" class="back-link">${icon('arrow-left')} All projects</a>${pageHeader('PROJECT WORKSPACE', project.name, project.description)}<div class="project-summary"><div><span class="muted">Deadline</span><strong>${dateLabel(project.deadline)}</strong></div><div><span class="muted">Team</span><strong>${escapeHtml(project.members.join(', ') || 'No members visible')}</strong></div></div>${tasks}`, 'projects');
}

function managementPage(page) {
    const items = page === 'users' ? state.users : page === 'roles' ? roles() : teams();
    const singular = { users: 'user', roles: 'role', teams: 'team' }[page];
    const writable = page === 'users' ? can('system.users', 'write') : page === 'roles' ? can('system.roles', 'write') || state.projects.some((project) => roleScopeWritable(project.id)) : canWriteTeams();
    const action = writable ? `<button class="button primary" data-action="new-${singular}">${icon('plus-lg')}New ${singular}</button>` : '';
    const rows = items.map((item) => {
        const detail = page === 'users' ? item.email : page === 'roles' ? item.scope === 'project' ? `Project: ${state.projects.find((project) => project.id === item.projectId)?.name || 'Unavailable'}` : item.scope : state.users.find((user) => user.id === item.managerId)?.name || 'Unavailable';
        const editable = page === 'users' ? writable && state.user.isSuperuser && can('system.roles') : page === 'roles' ? delegableRole(item) : writable && state.user.isSuperuser;
        return `<tr><td>${escapeHtml(item.name)}</td><td>${escapeHtml(detail)}</td><td>${editable ? `<button type="button" class="icon-button" data-action="edit-${singular}" data-id="${escapeHtml(item.id)}" title="Edit ${escapeHtml(item.name)}" aria-label="Edit ${escapeHtml(item.name)}">${icon('pencil')}</button>` : ''}</td></tr>`;
    }).join('');
    const notice = page === 'teams' && writable && !state.user.isSuperuser ? '<p class="notice">Existing teams can only be edited by a superuser because role assignments may be hidden.</p>' : page === 'users' && writable && !state.user.isSuperuser ? '<p class="notice">Existing user roles can only be edited by a superuser because assignments may be hidden.</p>' : '';
    return shell(`${pageHeader('WORKSPACE', page[0].toUpperCase() + page.slice(1), '', action)}${notice}<section class="section"><div class="table-scroll"><table><thead><tr><th>Name</th><th>${page === 'users' ? 'Email' : page === 'roles' ? 'Scope' : 'Manager'}</th><th><span class="sr-only">Edit</span></th></tr></thead><tbody>${rows || '<tr><td colspan="3" class="empty">No records available.</td></tr>'}</tbody></table></div></section>`, page);
}

function permissionTable(scope, projectId, existing = {}) {
    const codes = permissionCodes.filter((code) => scope === 'global' || (scope === 'system' ? code.startsWith('system.') : code.startsWith('project.')));
    return `<div class="table-scroll permission-table"><table><thead><tr><th>Permission</th><th>Access</th></tr></thead><tbody>${codes.map((code) => {
        const level = delegableLevel(code, projectId);
        const current = existing[code] || 'none';
        return `<tr><td>${escapeHtml(code)}</td><td><label><span class="sr-only">${escapeHtml(code)} access</span><select name="permission:${escapeHtml(code)}"><option value="none" ${current === 'none' ? 'selected' : ''}>None</option>${level !== 'none' ? `<option value="read" ${current === 'read' ? 'selected' : ''}>Read</option>` : ''}${level === 'write' ? `<option value="write" ${current === 'write' ? 'selected' : ''}>Read + write</option>` : ''}</select></label></td></tr>`;
    }).join('')}</tbody></table></div>${projectId === null && !state.user.isSuperuser && scope !== 'system' ? '<p class="notice">Global project permissions cannot be delegated because their global levels are not available.</p>' : ''}`;
}

function openManagement(type, id = '') {
    const existing = type === 'user' ? state.users.find((item) => item.id === id) : type === 'role' ? roles().find((item) => item.id === id) : teams().find((item) => item.id === id);
    if (id && !existing) return;
    if (type === 'user' && (!can('system.users', 'write') || (existing && (!state.user.isSuperuser || !can('system.roles'))))) return;
    if (type === 'role' && (existing ? !delegableRole(existing) : !(roleScopeWritable(null) || state.projects.some((project) => roleScopeWritable(project.id))))) return;
    if (type === 'team' && (!canWriteTeams() || (existing && !state.user.isSuperuser))) return;
    const availableRoles = roles().filter(delegableRole);
    let fields = '';
    if (type === 'user') {
        fields = existing ? `<p>${escapeHtml(existing.name)} (${escapeHtml(existing.email)})</p>` : '<div class="form-grid"><label>First name<input name="firstName" required maxlength="100"></label><label>Last name<input name="lastName" required maxlength="100"></label></div><label>Email<input name="email" type="email" required maxlength="255"></label><label>Password<input name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label>';
        fields += can('system.roles') ? `<label>Roles<select name="roleIds" multiple>${selectOptions(availableRoles, existing?.roleIds || [])}</select></label>${existing ? '<p class="notice">Saving replaces all role assignments. The server may omit roles with invalid scopes from this list.</p>' : ''}` : '<p class="notice">Role assignments are unavailable without role visibility. The user will be created without roles.</p>';
    } else if (type === 'team') {
        fields = `<label>Team name<input name="name" required maxlength="255" value="${escapeHtml(existing?.name || '')}"></label><label>Description<textarea name="description" maxlength="255">${escapeHtml(existing?.description || '')}</textarea></label><label>Manager<select name="managerId" required><option value="">Choose a manager</option>${selectOptions(state.users, existing ? [existing.managerId] : [])}</select></label><label>Members<select name="memberIds" multiple>${selectOptions(state.users, existing?.memberIds || [])}</select></label>${state.user.isSuperuser ? `<label>Roles<select name="roleIds" multiple>${selectOptions(roles(), existing?.roleIds || [])}</select></label>${existing ? '<p class="notice">Saving replaces all role assignments. The server may omit roles with invalid scopes from this list.</p>' : ''}` : '<p class="notice">Only a superuser can assign roles to teams.</p>'}`;
    } else {
        const projectChoices = state.projects.filter((project) => roleScopeWritable(project.id));
        const initialScope = existing?.scope || (roleScopeWritable(null) ? 'global' : 'project');
        const projectId = existing?.projectId || (initialScope === 'project' ? projectChoices[0]?.id : null);
        fields = `<label>Role name<input name="name" required maxlength="255" value="${escapeHtml(existing?.name || '')}"></label>${existing ? `<p class="muted">Scope: ${escapeHtml(existing.scope)}${existing.projectId ? ` / ${escapeHtml(state.projects.find((project) => project.id === existing.projectId)?.name || 'Unavailable')}` : ''}</p>` : `<label>Scope<select name="scope" id="role-scope">${roleScopeWritable(null) ? '<option value="global">Global</option><option value="system">System permissions (global)</option><option value="all-projects">All projects (global)</option>' : ''}${projectChoices.length ? '<option value="project">Specific project</option>' : ''}</select></label><label id="role-project-label" ${initialScope === 'project' ? '' : 'hidden'}>Project<select name="projectId" id="role-project">${selectOptions(projectChoices, projectId ? [projectId] : [])}</select></label>`}<div id="role-permissions">${permissionTable(initialScope, projectId || null, existing?.permissions)}</div>`;
    }
    editor.innerHTML = `<form id="management-form" data-type="${type}" data-id="${escapeHtml(id)}"><div class="dialog-heading"><h2 id="editor-title">${existing ? 'Edit' : 'New'} ${type}</h2><button type="button" class="icon-button" data-action="close-editor" title="Close" aria-label="Close">${icon('x-lg')}</button></div>${fields}<div class="form-actions"><button type="button" class="button secondary" data-action="close-editor">Cancel</button><button type="submit" class="button primary">${existing ? 'Save changes' : `Create ${type}`}</button></div></form>`;
    editor.showModal();
}

function setupPage() {
    const steps = ['Superuser', 'Review'];
    const fields = setupStep === 1
        ? `<label>Full name<input name="name" value="${escapeHtml(setupDraft.name)}" required maxlength="201" autocomplete="name"></label><label>Email address<input name="email" type="email" value="${escapeHtml(setupDraft.email)}" required maxlength="255" autocomplete="email"></label><div class="form-grid"><label>Password<input name="password" type="password" minlength="12" required autocomplete="new-password"></label><label>Confirm password<input name="password_confirmation" type="password" minlength="12" required autocomplete="new-password"></label></div>`
        : `<dl class="review"><div><dt>Workspace</dt><dd>${escapeHtml(state.workspace)}</dd></div><div><dt>Superuser</dt><dd>${escapeHtml(setupDraft.name)}</dd></div><div><dt>Email</dt><dd>${escapeHtml(setupDraft.email)}</dd></div></dl>`;
    return `<div class="setup-shell"><aside class="setup-aside"><a class="brand" href="#/setup"><span class="brand-mark">${icon('intersect')}</span><span>Multi Project<span class="brand-subtitle">MANAGER</span></span></a><div><div class="eyebrow">A PLACE FOR THE WHOLE PICTURE</div><h1>Good work starts<br>with a little order.</h1><p>Projects, people, and everything in between.</p><div class="setup-art" aria-hidden="true"><div class="art-top"><span></span><span></span><span></span></div><div class="art-content"><span class="art-line wide"></span><div class="art-stats"><span></span><span></span><span></span></div><div class="art-row">${icon('check2-circle')}<span></span><b></b></div><div class="art-row">${icon('circle')}<span></span><b></b></div></div></div></div><small>Multi Project Manager / Trine University</small></aside><main id="main" class="setup-main" tabindex="-1"><span class="preview-label">FIRST-TIME SETUP</span><ol class="steps">${steps.map((step, index) => `<li class="${index + 1 <= setupStep ? 'current' : ''}" ${index + 1 === setupStep ? 'aria-current="step"' : ''}><span>${index + 1 < setupStep ? icon('check-lg') : index + 1}</span>${step}</li>`).join('')}</ol><form id="setup-form"><div class="eyebrow">STEP ${setupStep} OF 2</div><h2>${['Meet your superuser.', 'Everything in place.'][setupStep - 1]}</h2><p class="form-intro">${escapeHtml(state.workspace)}</p>${fields}<div class="form-actions">${setupStep > 1 ? `<button type="button" class="button secondary" data-action="setup-back">${icon('arrow-left')}Back</button>` : ''}<button class="button primary" type="submit">${setupStep === 2 ? 'Create workspace' : 'Continue'}${icon('arrow-right')}</button></div></form></main></div>`;
}

function loginPage() {
    return `<main id="main" class="login-page" tabindex="-1"><a class="brand" href="#/login"><span class="brand-mark">${icon('intersect')}</span><span>Multi Project<span class="brand-subtitle">MANAGER</span></span></a><form id="login-form" class="login-form"><div class="eyebrow">YOUR WORKSPACE</div><h1>Welcome back.</h1><p class="muted">${escapeHtml(state.workspace)}</p><label>Email address<input name="email" type="email" required maxlength="255" autocomplete="username"></label><label>Password<input name="password" type="password" required autocomplete="current-password"></label><button type="submit" class="button primary">Sign in ${icon('arrow-right')}</button></form></main>`;
}

function render() {
    if (editor.open) editor.close();
    if (loading || loadError) {
        app.innerHTML = `<main id="main" class="login-page" tabindex="-1"><div class="login-form"><h1>${loading ? 'Loading workspace' : 'Workspace unavailable'}</h1>${loading ? '<p role="status">Connecting to the server...</p>' : `<p role="alert" tabindex="-1" id="workspace-alert">${escapeHtml(loadError)}</p><button type="button" class="button primary" data-action="retry">Retry</button>`}</div></main>`;
        document.title = 'Workspace | Multi Project Manager';
        if (loadError) document.querySelector('#workspace-alert')?.focus();
        return;
    }
    const route = location.hash.slice(2).split('/');
    let page = route[0] || 'dashboard';
    if (!state.installed) page = 'setup';
    else if (!state.user) page = 'login';
    else if (['setup', 'login'].includes(page)) page = 'dashboard';
    else if (!canManage(page)) page = 'dashboard';
    if (page !== route[0]) history.replaceState(null, '', `#/${page}`);
    app.innerHTML = page === 'setup' ? setupPage() : page === 'login' ? loginPage() : page === 'projects' ? (route[1] ? projectPage(decodeURIComponent(route[1])) : projectsPage()) : page === 'audit' ? auditPage() : ['users', 'roles', 'teams'].includes(page) ? managementPage(page) : dashboard();
    if (state.user && !can('system.projects', 'write')) app.innerHTML = app.innerHTML.replace(/<button class="icon-button" data-action="new-project"[^>]*>.*?<\/button>/g, '');
    document.title = `${{ setup: 'Setup', projects: 'Projects', audit: 'Audit log', login: 'Welcome back', users: 'Users', roles: 'Roles', teams: 'Teams' }[page] || 'Dashboard'} | Multi Project Manager`;
    if (alertMessage) showError(alertMessage);
}

function openEditor(type, projectId, taskId) {
    const task = state.tasks.find((item) => item.id === taskId);
    const isTask = type === 'task';
    const project = state.projects.find((item) => item.id === (task?.projectId || projectId));
    if (isTask ? !project || !canWriteTask(project.id) : !can('system.projects', 'write')) return;
    editor.innerHTML = `<form id="editor-form" data-type="${type}" data-project="${escapeHtml(project?.id || '')}" data-task="${escapeHtml(task?.id || '')}"><div class="dialog-heading"><div><div class="eyebrow">${isTask ? escapeHtml(project.name) : 'WORKSPACE'}</div><h2 id="editor-title">${task ? 'Edit task' : isTask ? 'New task' : 'New project'}</h2></div><button type="button" class="icon-button" data-action="close-editor" title="Close" aria-label="Close">${icon('x-lg')}</button></div><label>${isTask ? 'Task' : 'Project'} name<input name="name" required maxlength="255" value="${escapeHtml(task?.name || '')}" autofocus></label><label>Description<textarea name="description" rows="3" maxlength="255">${escapeHtml(task?.description || '')}</textarea></label>${isTask ? `<label>Assign to<select name="assigneeIds" multiple>${state.users.map((user) => `<option value="${escapeHtml(user.id)}" ${task?.assigneeIds.includes(user.id) ? 'selected' : ''}>${escapeHtml(user.name)}</option>`).join('')}</select></label>${linkedAssignments(task)}` : ''}<div class="form-grid"><label>Deadline<input name="deadline" type="date" required value="${escapeHtml(task?.deadline || '')}"></label>${isTask ? `<label>Status<select name="statusId" ${task?.statusAmbiguous ? 'disabled aria-describedby="editor-status-warning"' : ''}>${statusOptions(project.id, task?.statusId)}</select></label>${task ? ambiguityWarning(task, 'editor-status-warning') : ''}` : ''}</div><div class="form-actions"><button type="button" class="button secondary" data-action="close-editor">Cancel</button><button type="submit" class="button primary">${icon(task ? 'check2' : 'plus-lg')}${task ? 'Save changes' : isTask ? 'Create task' : 'Create project'}</button></div></form>`;
    if (isTask && !can('system.users')) editor.innerHTML = editor.innerHTML.replace(/<label>Assign to<select name="assigneeIds" multiple>.*?<\/select><\/label>/, '<p class="notice">User assignments are unavailable and will be preserved.</p>');
    if (isTask && canWriteTaskTeams(project.id)) editor.innerHTML = editor.innerHTML.replace('<div class="form-grid"><label>Deadline', `<label>Teams<select name="teamIds" multiple>${selectOptions(teams(), task?.teamIds || [])}</select></label><div class="form-grid"><label>Deadline`);
    else if (isTask) editor.innerHTML = editor.innerHTML.replace('<div class="form-grid"><label>Deadline', '<p class="notice">Team assignments are unavailable and will be preserved.</p><div class="form-grid"><label>Deadline');
    editor.showModal();
    if (alertMessage) showError(alertMessage);
}

document.addEventListener('click', async (event) => {
    if (busy) { event.preventDefault(); return; }
    if (event.target.closest('.skip-link')) {
        event.preventDefault();
        document.querySelector('#main')?.focus();
        return;
    }
    const button = event.target.closest('[data-action]');
    if (!button) return;
    if (button.dataset.action === 'retry') {
        setBusy(true);
        alertMessage = '';
        try { await load(); } finally { setBusy(false); }
        return;
    }
    if (button.dataset.action === 'logout') {
        setBusy(true);
        try {
            await api('/api/logout', { method: 'POST' });
            state = null;
            setupDraft = { name: '', email: '' };
            search = '';
            statusFilter = '';
            alertMessage = '';
            history.replaceState(null, '', '#/login');
            await load();
        } catch (error) { await handleFailure(error); }
        finally { setBusy(false); }
        return;
    }
    if (needsRefresh && button.dataset.action !== 'close-editor') {
        showError('Reload the workspace before making more changes.');
        return;
    }
    if (button.dataset.action === 'new-project') openEditor('project');
    if (button.dataset.action === 'new-task') openEditor('task', button.dataset.project);
    if (button.dataset.action === 'edit-task') openEditor('task', null, button.dataset.id);
    if (/^(new|edit)-(user|role|team)$/.test(button.dataset.action)) openManagement(button.dataset.action.split('-')[1], button.dataset.id || '');
    if (button.dataset.action === 'close-editor') editor.close();
    if (button.dataset.action === 'setup-back') { setupStep--; render(); }
});

document.addEventListener('submit', async (event) => {
    if (!['setup-form', 'editor-form', 'login-form', 'management-form'].includes(event.target.id)) return;
    event.preventDefault();
    if (busy) return;
    if (needsRefresh) { showError('Reload the workspace before making more changes.'); return; }
    const form = event.target;
    if (!form.reportValidity()) return;
    const formData = new FormData(form);
    const values = Object.fromEntries(formData);
    for (const input of form.querySelectorAll('input[required]')) {
        if (!input.value.trim()) { showError('Please enter a value for every required field.'); return; }
    }
    for (const key of ['name', 'firstName', 'lastName', 'email', 'description']) {
        if (typeof values[key] === 'string') {
            values[key] = values[key].trim();
            if (!(form.id === 'setup-form' && key === 'name') && [...values[key]].length > 255) { showError('Names, email, and descriptions must not exceed 255 characters.'); return; }
        }
    }
    if (form.id === 'setup-form') {
        if (setupStep === 1) {
            const nameParts = values.name.split(/\s(.*)/s);
            if ([...values.name].length > 201) { showError('Full name must not exceed 201 characters.'); return; }
            if ([...nameParts[0]].length > 100 || [...(nameParts[1] || '').trimStart()].length > 100) { showError('First and last names must each be at most 100 characters.'); return; }
            if (values.password.length < 12) { showError('Password must be at least 12 characters.'); return; }
            if (values.password !== values.password_confirmation) { showError('Passwords must match.'); return; }
            setupDraft = { name: values.name, email: values.email, password: values.password, password_confirmation: values.password_confirmation };
        }
        if (setupStep < 2) { setupStep++; alertMessage = ''; render(); }
        else if (!setupDraft.password) { setupStep = 1; render(); return; }
        else {
            setBusy(true);
            try {
                try { await api('/api/setup', { method: 'POST', body: { ...setupDraft } }); }
                catch (error) {
                    if (error.status !== 409) { delete setupDraft.password; delete setupDraft.password_confirmation; }
                    throw error;
                }
                delete setupDraft.password;
                delete setupDraft.password_confirmation;
                needsRefresh = true;
                await loadWorkspace();
                setupDraft = { name: '', email: '' };
                alertMessage = '';
                render();
            } catch (error) {
                if (!needsRefresh && error.status !== 409) { setupStep = 1; render(); }
                await handleFailure(error);
            } finally { setBusy(false); }
        }
        return;
    }
    setBusy(true);
    try {
        let projectId;
        if (form.id === 'login-form') {
            await api('/api/login', { method: 'POST', body: { email: values.email, password: values.password } });
            form.elements.password.value = '';
        } else if (form.id === 'management-form') {
            const type = form.dataset.type;
            const id = form.dataset.id;
            let body;
            let path = `/api/${type === 'user' ? 'users' : type === 'role' ? 'roles' : 'teams'}`;
            if (type === 'user') {
                if (!can('system.users', 'write') || (id && (!state.user.isSuperuser || !can('system.roles')))) throw new ApiError('User management is unavailable.');
                body = id ? { roleIds: formData.getAll('roleIds') } : { firstName: values.firstName, lastName: values.lastName, email: values.email, password: values.password, roleIds: can('system.roles') ? formData.getAll('roleIds') : [] };
                if (id) path += `/${encodeURIComponent(id)}/roles`;
            } else if (type === 'team') {
                if (!canWriteTeams() || (id && !state.user.isSuperuser)) throw new ApiError('Team management is unavailable.');
                body = { name: values.name, description: values.description || null, managerId: values.managerId, memberIds: formData.getAll('memberIds'), roleIds: state.user.isSuperuser ? formData.getAll('roleIds') : [] };
                if (id) path += `/${encodeURIComponent(id)}`;
            } else if (type === 'role') {
                const role = id ? roles().find((item) => item.id === id) : null;
                const scope = role?.scope || values.scope;
                const roleProject = role ? role.projectId : scope === 'project' ? values.projectId : null;
                if ((id && (!role || !delegableRole(role))) || !roleScopeWritable(roleProject) || (scope === 'project' && !state.projects.some((project) => project.id === roleProject))) throw new ApiError('Role scope is unavailable.');
                const permissions = Object.fromEntries([...formData].filter(([key]) => key.startsWith('permission:')).map(([key, value]) => [key.slice(11), value]));
                body = { name: values.name, permissions, ...(id ? {} : { scope, projectId: roleProject }) };
                if (id) path += `/${encodeURIComponent(id)}`;
            } else throw new ApiError('Unknown management form.');
            await api(path, { method: id ? 'PUT' : 'POST', body });
        } else if (form.dataset.type === 'project') {
            if (!can('system.projects', 'write')) throw new ApiError('Project creation is unavailable.');
            const result = await api('/api/projects', { method: 'POST', body: { name: values.name, description: values.description, deadline: values.deadline } });
            projectId = result.id;
        } else {
            const existing = state.tasks.find((task) => task.id === form.dataset.task);
            if (!canWriteTask(form.dataset.project) || (existing && existing.projectId !== form.dataset.project)) throw new ApiError('Task editing is unavailable.');
            await api(existing ? taskPath(existing) : `/api/projects/${encodeURIComponent(form.dataset.project)}/tasks`, {
                method: existing ? 'PUT' : 'POST',
                body: { name: values.name, description: values.description, deadline: values.deadline, statusId: existing?.statusAmbiguous ? null : values.statusId || null, assigneeIds: can('system.users') ? formData.getAll('assigneeIds') : [], ...(canWriteTaskTeams(form.dataset.project) && form.elements.teamIds ? { teamIds: formData.getAll('teamIds') } : {}) }
            });
        }
        needsRefresh = true;
        await loadWorkspace();
        alertMessage = '';
        if (projectId) history.replaceState(null, '', `#/projects/${encodeURIComponent(projectId)}`);
        render();
    } catch (error) { await handleFailure(error); }
    finally { setBusy(false); }
});

document.addEventListener('invalid', (event) => {
    if (!event.target.closest('#setup-form, #login-form, #editor-form, #management-form')) return;
    event.preventDefault();
    showError(event.target.validationMessage || 'Please check the required fields.');
}, true);

document.addEventListener('input', (event) => {
    event.target.setCustomValidity?.('');
    if (event.target.id === 'project-search') {
        const position = event.target.selectionStart;
        search = event.target.value;
        render();
        const field = document.querySelector('#project-search');
        field.focus();
        try { field.setSelectionRange(position, position); } catch {}
    }
});

document.addEventListener('change', async (event) => {
    if (busy) return;
    if (event.target.id === 'role-scope' || event.target.id === 'role-project') {
        const scope = editor.querySelector('#role-scope').value;
        const project = editor.querySelector('#role-project');
        editor.querySelector('#role-project-label').hidden = scope !== 'project';
        editor.querySelector('#role-permissions').innerHTML = permissionTable(scope, scope === 'project' ? project.value : null);
    }
    if (event.target.id === 'status-filter') { statusFilter = event.target.value; render(); }
    if (event.target.dataset.taskStatus) {
        const control = event.target;
        const task = state.tasks.find((item) => item.id === control.dataset.taskStatus);
        if (!task) return;
        const statusId = control.value || null;
        control.value = task.statusId ?? '';
        if (task.statusAmbiguous || !canWriteTask(task.projectId)) return;
        if (needsRefresh) { showError('Reload the workspace before making more changes.'); return; }
        setBusy(true);
        try {
            await api(`${taskPath(task)}/status`, { method: 'PATCH', body: { statusId } });
            needsRefresh = true;
            await loadWorkspace();
            alertMessage = '';
            render();
            document.querySelector(`[data-task-status="${task.id}"]`)?.focus();
        } catch (error) { await handleFailure(error); }
        finally { setBusy(false); }
    }
});

editor.addEventListener('cancel', (event) => { if (busy) event.preventDefault(); });
window.addEventListener('hashchange', () => { if (busy) return; search = ''; statusFilter = ''; render(); if (!alertMessage && !loadError) document.querySelector('#main')?.focus(); });
load();