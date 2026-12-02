-- Written by James Willmore
-- For Software Engineering SE-353-01-FA-2026
-- Class Taught By Professor Khadka

-- views

create view users_clean_v as
    select * from users
    where user_id not in (0);

create view users_name_list_v as
    select u.user_id, CONCAT(u.first_name, ' ' , u.last_name) as full_name
    from users_clean_v u;

create view users_everything_v as
    select * from users_clean_v natural join users_name_list_v;


create view team_members_list_v as
    select
        m.user_id as manager_id,
        t.team_id as team_id,
        u.user_id as member_id,
        m.full_name as manager_full_name,
        t.name as team_name,
        u.full_name as member_full_name
    from users_everything_v as m
    right outer join teams as t
    on m.user_id = t.manager_id
    left outer join link_teams_users as l
    on t.team_id = l.team_id
    left outer join users_everything_v as u
    on u.user_id = l.user_id
    group by m.user_id, t.team_id, u.user_id;