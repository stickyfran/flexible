# Guía de Temas y Tokens Semánticos (`THEMING.md`)

Koux Flexible introduce un sistema de diseño basado en **CSS Custom Properties (`--koux-*`)** definido en [`static/css/themes.css`](static/css/themes.css) para reemplazar progresivamente las clases Tailwind hardcodeadas (`bg-white`, `bg-slate-900`, `text-slate-800`) y los overrides `!important` de `dark-mode.css`.

## Temas disponibles

Los temas se activan mediante el atributo `data-theme` en `<html>` (guardado en `localStorage` desde el selector del header):

| Tema (`data-theme`) | Tipo | Descripción |
|---|---|---|
| `flexiblebeta` / `light` | Claro | Tema por defecto claro de Koux |
| `dark` | Oscuro | Modo oscuro estándar |
| `midnight` | Oscuro | Azul profundo con acento cyan |
| `warm-leather` | Oscuro | Paleta cálida inspirada en cuero / marroquinería |

## Tokens semánticos

| Token | Uso |
|---|---|
| `--koux-bg-page` | Fondo general de la página (`<body>`) |
| `--koux-bg-surface` | Tarjetas, paneles, tablas, modales |
| `--koux-bg-elevated` | Sub-paneles, chips, headers de tabla |
| `--koux-bg-hover` | Estados hover en filas y botones secundarios |
| `--koux-text-primary` | Títulos y texto principal |
| `--koux-text-secondary` | Texto de cuerpo y etiquetas |
| `--koux-text-muted` | Metadatos, fechas, placeholders |
| `--koux-border-subtle` | Bordes suaves de cards y divisores |
| `--koux-border-strong` | Bordes de inputs y controles activos |
| `--koux-accent` / `--koux-accent-hover` | Color de acción primaria |
| `--koux-sidebar-bg` / `--koux-sidebar-border` | Shell del menú lateral |
| `--koux-header-bg` / `--koux-header-border` | Shell de la barra superior |

## Clases utilitarias semánticas

Para migrar vistas de forma incremental sin romper la UI actual:

- `.koux-page` → reemplaza `bg-slate-50 dark:bg-slate-950 text-slate-900 dark:text-slate-100`
- `.koux-surface` → reemplaza `bg-white dark:bg-slate-900 border-slate-200 dark:border-slate-800`
- `.koux-elevated` → reemplaza `bg-slate-100 dark:bg-slate-800`
- `.koux-card` → tarjeta completa con fondo, borde, radio y sombra semántica
- `.koux-input` → inputs y selects temáticos con focus ring semántico
- `.koux-btn-accent` → botón primario usando `--koux-accent`
- `.koux-text-primary`, `.koux-text-secondary`, `.koux-text-muted`

## Cómo agregar un tema nuevo

1. En `static/css/themes.css`, agregá un bloque `html[data-theme="mi-tema"] { ... }` redefiniendo los tokens `--koux-*`.
2. En `templates/base.html`, agregá `<option value="mi-tema">Mi Tema</option>` al `<select aria-label="Tema DaisyUI">`.
3. Si es un tema oscuro, incluí `"mi-tema": 1` en `darkThemes` / `darks` en `templates/base.html` para que las vistas heredadas que aún usan `dark:` de Tailwind sigan siendo legibles.
