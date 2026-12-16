use anyhow::Result;
use koux_core::auth::verify_django_password;
use serde::Serialize;
use sqlx::{MySqlPool, Row};

#[derive(Debug, Clone, Serialize)]
pub struct AuthUserInfo {
    pub id: i32,
    pub username: String,
    pub is_staff: bool,
    pub is_superuser: bool,
}

pub async fn authenticate_user(
    pool: &MySqlPool,
    username: &str,
    password: &str,
) -> Result<Option<AuthUserInfo>> {
    let row = sqlx::query(
        "SELECT id, username, password, is_active, is_staff, is_superuser \
         FROM auth_user WHERE username = ? LIMIT 1",
    )
    .bind(username)
    .fetch_optional(pool)
    .await?;

    let Some(r) = row else {
        return Ok(None);
    };
    let is_active: bool = r.get("is_active");
    if !is_active {
        return Ok(None);
    }
    let encoded: String = r.get("password");
    let pw = password.to_string();
    let ok = tokio::task::spawn_blocking(move || verify_django_password(&pw, &encoded)).await?;
    if !ok {
        return Ok(None);
    }

    Ok(Some(AuthUserInfo {
        id: r.get("id"),
        username: r.get("username"),
        is_staff: r.get("is_staff"),
        is_superuser: r.get("is_superuser"),
    }))
}

pub async fn get_user_permissions(pool: &MySqlPool, user_id: i32) -> Result<Vec<String>> {
    let row = sqlx::query("SELECT is_active, is_superuser FROM auth_user WHERE id = ? LIMIT 1")
        .bind(user_id)
        .fetch_optional(pool)
        .await?;
    let Some(r) = row else {
        return Ok(Vec::new());
    };
    let is_active: bool = r.get("is_active");
    if !is_active {
        return Ok(Vec::new());
    }
    let is_superuser: bool = r.get("is_superuser");
    let perms: Vec<String> = if is_superuser {
        sqlx::query_scalar(
            "SELECT CONCAT(ct.app_label, '.', p.codename) AS perm \
             FROM auth_permission p \
             JOIN django_content_type ct ON ct.id = p.content_type_id \
             ORDER BY perm ASC",
        )
        .fetch_all(pool)
        .await?
    } else {
        sqlx::query_scalar(
            "SELECT DISTINCT CONCAT(ct.app_label, '.', p.codename) AS perm \
             FROM auth_permission p \
             JOIN django_content_type ct ON ct.id = p.content_type_id \
             WHERE p.id IN ( \
                 SELECT permission_id FROM auth_user_user_permissions WHERE user_id = ? \
                 UNION \
                 SELECT gp.permission_id FROM auth_group_permissions gp \
                 JOIN auth_user_groups ug ON ug.group_id = gp.group_id \
                 WHERE ug.user_id = ? \
             ) \
             ORDER BY perm ASC",
        )
        .bind(user_id)
        .bind(user_id)
        .fetch_all(pool)
        .await?
    };
    Ok(perms)
}
