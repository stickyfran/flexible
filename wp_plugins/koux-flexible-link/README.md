# Koux Flexible WooCommerce Integration

Plugin de WordPress que integra Koux Flexible (sistema de gestión Django) con WooCommerce.

## Funcionalidades

### 1. Sincronización de Precios
Recibe pushes de precios desde Koux Flexible vía REST API y actualiza `regular_price` de productos/variaciones en WooCommerce por SKU.

- **Endpoint**: `POST /wp-json/koux-sync/v1/prices`
- **Auth**: HMAC-SHA256 con API Key + API Secret + Timestamp

### 2. Seguimiento Público de Pedidos
Página pública donde los clientes pueden consultar el estado completo de su pedido:

- **URL**: `www.koux.com.ar/pedidos/AA{nro}` (ej: `/pedidos/26130/` para año 2026, orden #130)
- **Muestra**:
  - Resumen del pedido (fecha, estado, total, método de pago)
  - Datos del cliente
  - Productos con estado de producción individual (Pendiente → Corte → Confección → Stock → Vendido)
  - Timeline de seguimiento de envío (tracking, Correo Argentino)
  - Pagos (total, pagado, pendiente)
  - Garantía (vigencia, vencimiento, bases y condiciones)

El plugin se conecta directamente a la base de datos MySQL remota de Django para obtener datos enriquecidos de producción y tracking.

## Instalación

1. Copiar la carpeta `koux-flexible-woocommerce-price-sync` a:
   `wp-content/plugins/koux-flexible-woocommerce-price-sync/`

2. Activar el plugin desde WordPress Admin → Plugins.

3. Ir a WooCommerce → **Koux Flexible Sync**.

## Configuración

### Pestaña "Sincronización de Precios"
- **API Key / API Secret**: Credenciales para el handshake HMAC. Generar con el botón "Generar nuevas credenciales".
- **Ventana timestamp**: Tolerancia en segundos para requests (default: 300).

Copiá estas credenciales en Koux Flexible (Configuración → Integraciones).

### Pestaña "Seguimiento de Pedidos"
- **Conexión MySQL**: Host, puerto, base de datos, usuario y contraseña de la base MySQL remota donde corre Django.
- **Probar conexión**: Botón para verificar conectividad.
- **Garantía**: Duración en años (default: 1) y Bases y Condiciones (editor HTML).
- **URLs de ejemplo**: Se muestran ejemplos del formato `/pedidos/AA{nro}`.

### Pestaña "Mercado Libre"
El plugin actúa como proxy entre Mercado Libre y Koux Flexible (Django). Para conectarlo:

1. Creá una aplicación en [developers.mercadolibre.com.ar](https://developers.mercadolibre.com.ar/)
2. Configurá estas dos **URLs exactas** en tu aplicación:

   | Campo en ML | URL |
   |-------------|-----|
   | **Redirect URI** | `https://www.koux.com.ar/wp-json/koux-sync/v1/ml/oauth/callback` |
   | **Notifications URL** | `https://www.koux.com.ar/wp-json/koux-sync/v1/ml/webhooks` |

   - **Redirect URI**: Para el flujo OAuth (autorizar la app).
   - **Notifications URL**: Para que ML envíe notificaciones de eventos (órdenes nuevas, cambios de estado, reclamos).

3. En WooCommerce → Koux Flexible Sync → Mercado Libre, ingresá el **App ID** y **Client Secret** de tu app.
4. Hacé clic en **"Conectar Mercado Libre"** para autorizar el acceso.

> ⚠️ ML requiere **HTTPS** para entornos productivos. Asegurate de que `koux.com.ar` tenga SSL activo.

## Requisitos

- WordPress 5.0+
- WooCommerce 5.0+
- PHP 7.4+ con extensión `mysqli`
- Acceso de red desde el servidor WordPress a la base de datos MySQL de Django

## Cómo compartir el enlace con tus clientes

El formato de URL es: `https://www.koux.com.ar/pedidos/AA{número_de_orden}`

Donde:
- **AA**: últimos 2 dígitos del año (ej: `26` para 2026)
- **{número_de_orden}**: ID de la orden en WooCommerce

Ejemplos:
- Orden #130 del 2026 → `https://www.koux.com.ar/pedidos/26130/`
- Orden #487 del 2025 → `https://www.koux.com.ar/pedidos/25487/`

Podés incluir este link en los emails de WooCommerce (ej: email de "Pedido Completado") usando el shortcode o editando las plantillas de email.

## Handshake (precios)

Koux Flexible envía:
- `X-Koux-ApiKey`
- `X-Koux-Timestamp`
- `X-Koux-Signature` = `HMAC_SHA256(timestamp + "\n" + body, api_secret)`

Body:
```json
{
  "dry_run": false,
  "items": [
    { "product_id": 123, "sku": "SKU-XXX", "regular_price": "19999.00" }
  ]
}
```

## Estructura del plugin

```
koux-flexible-woocommerce-price-sync/
├── koux-flexible-woocommerce-price-sync.php   # Plugin principal (clase KouxFlexible_WC_Integration)
├── templates/
│   └── order-tracking.php                  # Template público de seguimiento
└── README.md                               # Este archivo
```

## Migración desde KouXinator

Si estás actualizando desde el plugin anterior `kouxinator-woocommerce-price-sync`:

1. **Opciones de WordPress**: Se mantienen automáticamente. La clave de opciones (`koux_wc_sync_options`) es la misma que antes. Simplemente desactivá el plugin viejo y activá el nuevo.

2. **Tablas de Mercado Libre**: Las tablas `wp_koux_ml_orders` y `wp_koux_ml_claims` se conservan y reutilizan sin migración adicional.

3. **Conexión MySQL (Django)**: La configuración de host/puerto/base/usuario/contraseña se preserva en las opciones de WordPress.

> ⚠️ **Importante**: Si activaste el nuevo plugin y falló, desactiválo y activálo de nuevo después de actualizar los archivos para que el hook de activación se ejecute correctamente.

## Catálogo Mayorista / Wholesale

El plugin permite crear una vista alternativa del catálogo completo con **precios con descuento** y **sin mostrar cuotas / precio en tarjeta**.

### Configuración

1. Ir a WooCommerce → **Koux Flexible Sync** → **Precios y Descuentos**.
2. En la sección **"Mayorista / Wholesale"**, activar la opción y configurar:
   - **% de descuento**: Porcentaje de descuento sobre el precio de lista (default: 20%)
   - **URL Slug**: Prefijo de URL (default: `mayorista`)
   - **Etiqueta**: Texto que acompaña al precio (default: "Precio mayorista")
   - **Color**: Color del precio mayorista

### URLs

| URL | Descripción |
|-----|-------------|
| `https://www.koux.com.ar/mayorista/` | Catálogo completo con precios mayoristas |
| `https://www.koux.com.ar/mayorista/masculino/` | Categoría "Masculino" con precios mayoristas |
| `https://www.koux.com.ar/mayorista/femenino/` | Categoría "Femenino" con precios mayoristas |

### Comportamiento

- Los precios se muestran con el descuento configurado aplicado
- **No se muestra** el precio en tarjeta, cuotas ni el inflado de Mercado Pago
- Los links de categorías se reescriben automáticamente a `/mayorista/{categoria}/`
- Los breadcrumbs muestran "Mayorista" como raíz
- El carrito **no** se modifica (los productos se agregan con el precio original)

## Fragmentos WooCommerce / Snippets

El plugin incluye una pestaña **"Fragmentos WooCommerce"** que agrupa pequeños fragmentos de código que antes necesitabas gestionar con un plugin de snippets externo.

### Cómo usarlo

1. Ir a WooCommerce → **Koux Flexible Sync** → **Fragmentos WooCommerce**.
2. Activá o desactivá cada fragmento según necesites.
3. **Desactivá los mismos fragmentos en tu plugin de snippets** para evitar duplicación.

### Fragmentos incluidos

#### 1. Reemplazar tabs de producto por descripción larga
Reemplaza los tabs nativos de WooCommerce (descripción, información adicional, reseñas) por el contenido completo del producto mediante `the_content()`.

```php
remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_output_product_data_tabs', 10 );
add_action( 'woocommerce_after_single_product_summary', 'snippet_output_long_description', 10 );
```

#### 2. Ocultar etiqueta de oferta (Sale Flash)
Oculta el badge/sello "¡Oferta!" que aparece en los productos con precio rebajado.

```php
add_filter( 'woocommerce_sale_flash', '__return_false' );
```

#### 3. Ocultar link "Limpiar" de variaciones
Oculta el link "Limpiar" que permite reiniciar las variaciones seleccionadas en los productos variables.

```php
add_filter( 'woocommerce_reset_variations_link', '__return_empty_string', 9999 );
```

## Botón Flotante de WhatsApp

El plugin incluye un botón flotante de WhatsApp que se muestra en la esquina inferior de todas las páginas del sitio.

### Configuración

1. Ir a WooCommerce → **Koux Flexible Sync** → **WhatsApp**.
2. Activar el botón flotante.
3. Configurar:
   - **Número de WhatsApp**: Código de país + código de área + número, solo dígitos (ej: `5491123977082`).
   - **Mensaje predefinido**: Texto que se precarga en el chat (opcional).
   - **Posición**: Esquina inferior derecha o izquierda.
   - **Color de fondo**: Color del botón (default: verde WhatsApp `#25D366`).
   - **Color del ícono**: Color del ícono de WhatsApp (default: blanco `#ffffff`).
   - **Tamaño**: Entre 32 y 120 px (default: 56 px).
   - **Demora**: Segundos de espera antes de mostrar el botón.
   - **Solo en móviles**: Opción para ocultar en desktop.

### Reemplazo de Join.chat

Si tenés activo el plugin **Join.chat** (Creame WhatsApp), desactiválo después de configurar este botón para evitar duplicados. El comportamiento visual es equivalente.

### Estructura

- **Admin**: Pestaña `WhatsApp` en WooCommerce → Koux Flexible Sync.
- **Frontend**: Botón circular flotante con ícono SVG de WhatsApp. Se inyecta mediante `wp_footer` con CSS inline (`wp_add_inline_style`).
- **Animación**: Efecto fade-in + scale con demora configurable. Sin dependencias JavaScript.
