# AGENTS.md — `flexible` (Fuente de verdad del servidor web Rust)

Este repositorio (`/home/kes/Documentos/Programando/flexible/`, `https://github.com/stickyfran/flexible.git`) es la **única fuente de verdad** de la aplicación web **Koux Flexible** en Rust (`koux-api`).

## Reglas de Deploy y Separación de Repos
- **`koux-api` y sus templates (`templates/`):**
  - Compilar siempre **desde este repo** (`cargo build --release -p koux-api`).
  - Desplegar binario en Oracle (`ubuntu@168.75.84.79`): `/home/ubuntu/kouxinator/rust/target/release/koux-api`.
  - Desplegar templates en Oracle: `/home/ubuntu/kouxinator/rust/templates/...`.
  - Servicio systemd: `koux-api` (detrás de `ferron` en `https://flexible.koux.com.ar`).
  - Incluye `channels_routes` (`/partials/channels/*`: Meta/IG, Meta Ads, ML, Woo), `chat2_routes` (SSE, `marcar-visto`, `prioritize-ml`, auto-reply) y `avatar_url` en `api_chat_conversaciones`.
- **NO desplegar `koux-api` desde `/home/kes/Documentos/Programando/kouxflexible/kouxinator/rust/`.** Ese otro repo contiene únicamente Django legacy y el worker standalone `crates/koux-meta-fallback` (`/home/ubuntu/kouxinator/bin/koux-meta-fallback`). Si se despliega `koux-api` desde allí, se pisa el binario de `25M` y se rompen `/partials/channels/*`.

## Notas del Chat (`/chat`)
- `templates/chat_center/bandeja.html` renderiza `avatar_url` con `referrerpolicy="no-referrer"` y fallback a iniciales.
- Los ajustes (`ML arriba`, `Auto-visto`, `Sincro ML`, `Ajustes Meta`) viven en la barra inferior `#chat-bottom-settings` (desktop y móvil).
- En móvil usa patrón master-detail: `#pane-chat` arranca `hidden md:flex` y `volverAListaMobile()` vuelve a `#pane-conversaciones`.
- Al verificar un deploy de `koux-api`, comprobar siempre:
  - `systemctl is-active koux-api ferron`
  - `/partials/channels/ml-publicaciones`, `woo-publicaciones`, `meta-publicaciones`, `meta-ads` → `303` (sin sesión, nunca `404`).
