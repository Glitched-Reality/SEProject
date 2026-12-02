import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';

const schema = readFileSync(new URL('../../private/dbsetupWithLinkTables.sql', import.meta.url), 'utf8');

function createTableSql(tableName) {
    const statement = schema.match(new RegExp(`create table ${tableName}\\s*\\([\\s\\S]*?\\);`, 'i'))?.[0];
    assert.ok(statement, `The supplied SQL must define ${tableName}.`);
    return statement;
}

test('Native task status links have no project key and enforce FKs with a unique-task fixture', () => {
    const database = new DatabaseSync(':memory:');
    try {
        database.exec(`
            PRAGMA foreign_keys = ON;
            CREATE TABLE users (user_id INTEGER PRIMARY KEY);
            CREATE TABLE tasks (task_id INTEGER UNIQUE);
            CREATE TABLE statuses (status_id INTEGER PRIMARY KEY);
            INSERT INTO users VALUES (0);
            INSERT INTO tasks VALUES (1);
            INSERT INTO statuses VALUES (1);
        `);
        database.exec(createTableSql('link_tasks_statuses'));
        const columns = database.prepare('PRAGMA table_info(link_tasks_statuses)').all();
        assert.deepEqual(columns.map(column => column.name), [
            'task_id', 'status_id', 'created_by_id', 'created_on', 'modified_by_id', 'modified_on',
        ]);
        assert.deepEqual(columns.filter(column => column.pk).map(column => column.name), ['task_id', 'status_id']);
        const taskForeignKey = database.prepare('PRAGMA foreign_key_list(link_tasks_statuses)').all()
            .filter(foreignKey => foreignKey.table === 'tasks');
        assert.deepEqual(taskForeignKey.map(foreignKey => [foreignKey.from, foreignKey.to]), [['task_id', 'task_id']]);
        database.exec('INSERT INTO link_tasks_statuses (task_id, status_id) VALUES (1, 1)');
        const link = database.prepare('SELECT * FROM link_tasks_statuses').get();
        assert.equal(link.created_by_id, 0);
        assert.equal(link.modified_by_id, 0);
        assert.ok(link.created_on);
        assert.ok(link.modified_on);
        for (const columnName of ['created_on', 'modified_on']) {
            assert.equal(columns.find(column => column.name === columnName).type, 'timestamp');
        }
        assert.throws(() => database.exec('INSERT INTO link_tasks_statuses (task_id, status_id) VALUES (1, 1)'), /UNIQUE/);
        assert.throws(() => database.exec('INSERT INTO link_tasks_statuses (task_id, status_id) VALUES (2, 1)'), /FOREIGN KEY/);
        assert.throws(() => database.exec('INSERT INTO link_tasks_statuses (task_id, status_id) VALUES (1, 2)'), /FOREIGN KEY/);
        assert.throws(() => database.exec('UPDATE link_tasks_statuses SET created_by_id = 99'), /FOREIGN KEY/);
        assert.throws(() => database.exec('UPDATE link_tasks_statuses SET modified_by_id = 99'), /FOREIGN KEY/);
        assert.equal(database.prepare('PRAGMA foreign_key_check').all().length, 0);
    } finally {
        database.close();
    }
});

test('Native status links cannot distinguish duplicate task IDs across actual composite task keys', () => {
    const database = new DatabaseSync(':memory:');
    try {
        const taskKey = createTableSql('tasks').match(/primary key\s*\(([^)]+)\)/i)?.[1];
        assert.ok(taskKey);
        assert.deepEqual(taskKey.split(',').map(column => column.trim()), ['task_id', 'project_id']);
        database.exec(`
            CREATE TABLE tasks (task_id INTEGER, project_id INTEGER, PRIMARY KEY (${taskKey}));
            INSERT INTO tasks VALUES (1, 10), (1, 20);
        `);
        database.exec(createTableSql('link_tasks_statuses'));
        const columns = database.prepare('PRAGMA table_info(link_tasks_statuses)').all();
        assert.equal(columns.some(column => column.name === 'project_id'), false);
        const taskForeignKey = database.prepare('PRAGMA foreign_key_list(link_tasks_statuses)').all()
            .filter(foreignKey => foreignKey.table === 'tasks');
        assert.deepEqual(taskForeignKey.map(foreignKey => [foreignKey.from, foreignKey.to]), [['task_id', 'task_id']]);
        const candidateProjects = database.prepare('SELECT project_id FROM tasks WHERE task_id = ? ORDER BY project_id').all(1);
        assert.deepEqual(candidateProjects.map(task => task.project_id), [10, 20]);
    } finally {
        database.close();
    }
});

test('Native audit links enforce composite event, task, comment, and permission references', () => {
    const database = new DatabaseSync(':memory:');
    try {
        database.exec(`
            PRAGMA foreign_keys = ON;
            CREATE TABLE users (user_id INTEGER PRIMARY KEY);
            CREATE TABLE projects (project_id INTEGER PRIMARY KEY);
            CREATE TABLE tasks (task_id INTEGER, project_id INTEGER, PRIMARY KEY (task_id, project_id));
            CREATE TABLE task_comments (comment_id INTEGER, task_id INTEGER, project_id INTEGER,
                PRIMARY KEY (comment_id, task_id, project_id));
            CREATE TABLE statuses (status_id INTEGER PRIMARY KEY);
            CREATE TABLE teams (team_id INTEGER PRIMARY KEY);
            CREATE TABLE roles (role_id INTEGER PRIMARY KEY);
            CREATE TABLE role_permissions (permission_num INTEGER, role_id INTEGER, PRIMARY KEY (permission_num, role_id));
            CREATE TABLE enum_audit_reference_types (enum_id INTEGER PRIMARY KEY);
            CREATE TABLE enum_audit_reasons (enum_id INTEGER PRIMARY KEY);
            INSERT INTO users VALUES (1), (2);
            INSERT INTO projects VALUES (10), (20);
            INSERT INTO tasks VALUES (1, 10), (2, 20);
            INSERT INTO task_comments VALUES (1, 1, 10), (2, 2, 20);
            INSERT INTO statuses VALUES (1);
            INSERT INTO teams VALUES (1);
            INSERT INTO roles VALUES (1), (2);
            INSERT INTO role_permissions VALUES (1, 1), (2, 2);
            INSERT INTO enum_audit_reference_types VALUES (0), (1);
            INSERT INTO enum_audit_reasons VALUES (0), (1);
        `);
        database.exec(createTableSql('audit_log'));
        const auditLinkSql = createTableSql('link_audit_log_all');
        assert.ok(schema.trimEnd().endsWith(auditLinkSql), 'The native audit link must be the final table.');
        database.exec(auditLinkSql);
        database.exec(`
            INSERT INTO audit_log (time_logged, user_id) VALUES ('2026-12-01 10:00:00', 1), ('2026-12-01 11:00:00', 2);
            INSERT INTO link_audit_log_all (audit_link_num, time_logged, creator_user_id)
                VALUES (1, '2026-12-01 10:00:00', 1);
        `);
        const columns = database.prepare('PRAGMA table_info(link_audit_log_all)').all();
        assert.deepEqual(columns.map(column => column.name), [
            'audit_link_num', 'time_logged', 'creator_user_id', 'reference_type', 'user_id', 'project_id',
            'task_id', 'comment_id', 'status_id', 'team_id', 'role_id', 'permission_num',
        ]);
        assert.deepEqual(columns.filter(column => column.pk).map(column => column.name), [
            'audit_link_num', 'time_logged', 'creator_user_id',
        ]);
        assert.deepEqual(columns.filter(column => column.notnull).map(column => column.name), [
            'audit_link_num', 'time_logged', 'creator_user_id', 'reference_type',
        ]);
        const minimalLink = database.prepare('SELECT * FROM link_audit_log_all').get();
        assert.equal(minimalLink.reference_type, 0);
        for (const column of columns.slice(4)) {
            assert.equal(minimalLink[column.name], null);
        }
        const validLink = {
            audit_link_num: 2, time_logged: '2026-12-01 10:00:00', creator_user_id: 1,
            reference_type: 1, user_id: 2, project_id: 10, task_id: 1, comment_id: 1,
            status_id: 1, team_id: 1, role_id: 1, permission_num: 1,
        };
        const insert = database.prepare(`INSERT INTO link_audit_log_all (${Object.keys(validLink).join(', ')})
            VALUES (${Object.keys(validLink).map(() => '?').join(', ')})`);
        insert.run(...Object.values(validLink));
        assert.throws(() => insert.run(...Object.values(validLink)), /UNIQUE/);
        const invalidReferences = [
            { time_logged: '2026-12-01 12:00:00' },
            { creator_user_id: 2 },
            { creator_user_id: 99 },
            { user_id: 99 },
            { project_id: 99 },
            { project_id: 20, comment_id: null },
            { task_id: 2, project_id: 20 },
            { comment_id: 99 },
            { status_id: 99 },
            { team_id: 99 },
            { role_id: 99 },
            { permission_num: 2 },
            { reference_type: 99 },
        ];
        for (const invalidReference of invalidReferences) {
            const invalidLink = { ...validLink, audit_link_num: 3, ...invalidReference };
            assert.throws(() => insert.run(...Object.values(invalidLink)), /FOREIGN KEY/,
                `Must reject ${JSON.stringify(invalidReference)}`);
        }
        for (const column of columns.filter(column => column.notnull)) {
            const invalidLink = { ...validLink, audit_link_num: 3, [column.name]: null };
            assert.throws(() => insert.run(...Object.values(invalidLink)), /NOT NULL/);
        }
        assert.throws(() => database.exec(`INSERT INTO audit_log (time_logged, user_id, audit_reason)
            VALUES ('2026-12-01 10:00:00', 1, 1)`), /UNIQUE/);
        assert.equal(database.prepare('SELECT COUNT(*) AS count FROM audit_log').get().count, 2);
        assert.equal(database.prepare('SELECT COUNT(*) AS count FROM link_audit_log_all').get().count, 2);
        assert.equal(database.prepare('PRAGMA foreign_key_check').all().length, 0);
    } finally {
        database.close();
    }
});