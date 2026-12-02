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

