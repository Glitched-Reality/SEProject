START TRANSACTION;

SET @catalog_ready = (
    (SELECT COUNT(*) FROM enum_scopes WHERE name = 'global') = 1
    AND (SELECT COUNT(*) FROM enum_scopes WHERE name = 'global' AND enum_id = 1) = 1
    AND (SELECT COUNT(*) FROM enum_scopes WHERE name = 'project') = 1
    AND (SELECT COUNT(*) FROM enum_scopes WHERE name = 'project' AND enum_id = 2) = 1
    AND (SELECT COUNT(*) FROM enum_permission_flags WHERE name = 'none') = 1
    AND (SELECT COUNT(*) FROM enum_permission_flags WHERE name = 'read') = 1
    AND (SELECT COUNT(*) FROM enum_permission_flags WHERE name = 'write') = 1
    AND (SELECT COALESCE(MAX(enum_id), 0) FROM enum_list_permissions) <= 2147483638
    AND NOT EXISTS (
        SELECT name FROM enum_list_permissions
        WHERE name IN ('system.users', 'system.roles', 'system.teams', 'system.projects', 'system.audit', 'project.projects', 'project.tasks', 'project.teams', 'project.roles')
        GROUP BY name HAVING COUNT(*) > 1 OR MIN(scope) <> CASE WHEN name LIKE 'system.%' THEN 1 ELSE 2 END
    )
);

SELECT @catalog_ready AS catalog_preflight_passed;

SET @next_permission_id = (SELECT COALESCE(MAX(enum_id), 0) FROM enum_list_permissions);

INSERT INTO enum_list_permissions (enum_id, scope, name)
SELECT (@next_permission_id := @next_permission_id + 1), catalog.scope, catalog.name
FROM (
    SELECT 1 AS scope, 'system.users' AS name UNION ALL
    SELECT 1, 'system.roles' UNION ALL
    SELECT 1, 'system.teams' UNION ALL
    SELECT 1, 'system.projects' UNION ALL
    SELECT 1, 'system.audit' UNION ALL
    SELECT 2, 'project.projects' UNION ALL
    SELECT 2, 'project.tasks' UNION ALL
    SELECT 2, 'project.teams' UNION ALL
    SELECT 2, 'project.roles'
) AS catalog
WHERE @catalog_ready = 1
AND NOT EXISTS (SELECT 1 FROM enum_list_permissions AS existing WHERE existing.name = catalog.name);

COMMIT;