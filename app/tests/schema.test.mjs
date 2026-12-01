import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DatabaseSync } from 'node:sqlite';

test('Schema constraints (SQLite only): task status links respect both task key columns', () => {
    const database = new DatabaseSync(':memory:');
    try {
        database.exec('PRAGMA foreign_keys = ON');
        const schema = readFileSync(new URL('../../private/dbsetupWithLinkTables.sql', import.meta.url), 'utf8');
        const linkTable = schema.match(/create table link_tasks_statuses\s*\([\s\S]*?\);/i)?.[0];
        assert.ok(linkTable, 'The supplied SQL must define task-status links.');
        database.exec(`
            CREATE TABLE enum_scopes (enum_id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE users (user_id INTEGER PRIMARY KEY, email TEXT, first_name TEXT, last_name TEXT,
                password TEXT, created_by_id INTEGER, modified_by_id INTEGER);
            CREATE TABLE projects (project_id INTEGER PRIMARY KEY, name TEXT, deadline TEXT,
                created_by_id INTEGER, modified_by_id INTEGER);
            CREATE TABLE tasks (task_id INTEGER, project_id INTEGER, name TEXT, deadline TEXT,
                created_by_id INTEGER, modified_by_id INTEGER, PRIMARY KEY (task_id, project_id));
            CREATE TABLE statuses (status_id INTEGER PRIMARY KEY, name TEXT,
                created_by_id INTEGER, modified_by_id INTEGER);
        `);
        database.exec(linkTable);
        database.exec(`
            INSERT INTO enum_scopes (enum_id, name) VALUES (0, 'undefined');
            INSERT INTO users (user_id, email, first_name, last_name, password, created_by_id, modified_by_id)
                VALUES (1, 'test@example.test', 'Test', 'User', 'not-a-login-hash', 1, 1);
            INSERT INTO projects (project_id, name, deadline, created_by_id, modified_by_id)
                VALUES (1, 'First', '2026-12-20', 1, 1), (2, 'Second', '2026-12-20', 1, 1);
            INSERT INTO tasks (task_id, project_id, name, deadline, created_by_id, modified_by_id)
                VALUES (1, 1, 'First task', '2026-12-20', 1, 1), (1, 2, 'Second task', '2026-12-20', 1, 1);
            INSERT INTO statuses (status_id, name, created_by_id, modified_by_id) VALUES (1, 'Active', 1, 1);
            INSERT INTO link_tasks_statuses (task_id, project_id, status_id, created_by_id, modified_by_id)
                VALUES (1, 1, 1, 1, 1), (1, 2, 1, 1, 1);
        `);
        assert.equal(database.prepare('SELECT COUNT(*) AS count FROM link_tasks_statuses').get().count, 2);
        assert.throws(() => database.exec(`INSERT INTO link_tasks_statuses
            (task_id, project_id, status_id, created_by_id, modified_by_id) VALUES (2, 1, 1, 1, 1)`), /FOREIGN KEY/);
        assert.equal(database.prepare('PRAGMA foreign_key_check').all().length, 0);
    } finally {
        database.close();
    }
});