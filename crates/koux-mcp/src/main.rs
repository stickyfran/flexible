#![recursion_limit = "256"]

use anyhow::{Context, Result};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::MySqlPool;
use tokio::io::{AsyncBufReadExt, AsyncWriteExt, BufReader};

#[derive(Deserialize)]
struct JsonRpcRequest {
    #[allow(dead_code)]
    jsonrpc: Option<String>,
    id: Option<Value>,
    method: String,
    #[serde(default)]
    params: Value,
}

#[derive(Serialize)]
struct JsonRpcResponse {
    jsonrpc: &'static str,
    id: Value,
    #[serde(skip_serializing_if = "Option::is_none")]
    result: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    error: Option<Value>,
}

fn tools_list() -> Value {
    json!({
        "tools": [
            {
                "name": "stock_resumen_inventario",
                "description": "Unidades activas agrupadas por estado productivo.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "stock_valorizado",
                "description": "Valorización del stock no vendido a costo de fabricación y a PVP.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "stock_audit",
                "description": "Auditoría de consistencia de stock y pedidos (reconciliar_stock --audit).",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limit": { "type": "integer", "default": 25 } }
                }
            },
            {
                "name": "ventas_desglose_por_canal",
                "description": "Pedidos y facturación acumulada por canal de venta.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "competencia_resumen_mercado",
                "description": "KPIs de publicaciones monitoreadas por segmento y tipo de modelo.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "fiscal_resumen_sifere",
                "description": "Prorrateo de IIBB por jurisdicción para un período YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "fiscal_calendario_vencimientos",
                "description": "Vencimientos fiscales del período YYYY-MM según CUIT.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "fiscal_libro_iva_preview",
                "description": "Preview de débito, crédito y saldo de IVA para YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "costos_precios_desactualizados",
                "description": "Modelos cuyo costo subió por encima del umbral desde el último ajuste.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "umbral_aumento_pct": { "type": "number", "default": 5.0 },
                        "limite": { "type": "integer", "default": 25 }
                    }
                }
            },
            {
                "name": "fiscal_posicion_iva",
                "description": "Posición de IVA (débito, crédito, retenciones, saldo) para YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "ventas_metricas_periodo",
                "description": "Métricas comerciales (pedidos, facturación, ticket promedio, cobrado) para YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "ventas_top_productos",
                "description": "Ranking de modelos más vendidos en el período YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "periodo": { "type": "string" },
                        "limite": { "type": "integer", "default": 10 }
                    },
                    "required": ["periodo"]
                }
            },
            {
                "name": "prod_estado_talleres",
                "description": "Carga de trabajo, deuda pendiente y remitos por taller.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "prod_insumos_criticos",
                "description": "Insumos por debajo del stock mínimo configurado.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "stock_alertas_quiebre",
                "description": "Modelos y talles con stock local menor o igual al umbral.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "umbral_minimo": { "type": "integer", "default": 2 } }
                }
            },
            {
                "name": "ml_resumen_operacion",
                "description": "Resumen de publicaciones vinculadas, preguntas, reclamos e ítems pendientes en ML.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "prod_pipeline_resumen",
                "description": "Prendas activas en pipeline de fabricación por estado.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "mkt_analisis_clientes",
                "description": "Ranking de mejores clientes por LTV histórico.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 15 } }
                }
            },
            {
                "name": "auditoria_ultimos_cambios",
                "description": "Últimos registros de auditoría del sistema.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 15 } }
                }
            },
            {
                "name": "notificaciones_listar_alertas",
                "description": "Resumen de notificaciones y alertas no leídas.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 15 } }
                }
            },
            {
                "name": "costos_punto_equilibrio",
                "description": "Facturación y pedidos mínimos mensuales para cubrir costos fijos.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "costos_estado_resultados",
                "description": "Estado de Resultados (P&L) mensual: Ventas - CMV - Costos Fijos.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "costos_impacto_devaluacion",
                "description": "Simula impacto de variación del dólar oficial sobre insumos USD.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "nuevo_dolar_ars": { "type": "number" } },
                    "required": ["nuevo_dolar_ars"]
                }
            },
            {
                "name": "copilot_resumen_general",
                "description": "Diagnóstico 360° de ventas, IVA, P&L y stock para un período YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "logistica_panel_envios",
                "description": "Panel de envíos, gasto total, tracking y tarifas estándar por tramo.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "chat_resumen_bandeja",
                "description": "Resumen de bandeja omnicanal (conversaciones, mensajes, configuración Meta).",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "mkt_clientes_inactivos",
                "description": "Clientes fidelizados sin compras hace más de N días.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "dias_sin_comprar": { "type": "integer", "default": 90 },
                        "limite": { "type": "integer", "default": 20 }
                    }
                }
            },
            {
                "name": "ventas_devoluciones_cambios",
                "description": "Tasa de devoluciones/cambios y costo logístico en YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "competencia_top_competidores",
                "description": "Ranking de competidores por publicaciones exitosas (+100 ventas).",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 15 } }
                }
            },
            {
                "name": "competencia_explorar_publicaciones",
                "description": "Explorador de publicaciones activas de competidores filtrable por segmento.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "segmento": { "type": "string" },
                        "limite": { "type": "integer", "default": 20 }
                    }
                }
            },
            {
                "name": "fiscal_auditar_comprobantes",
                "description": "Audita comprobantes pendientes de CAE, rechazados y saltos de numeración.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "fiscal_estado_monotributo",
                "description": "Facturación móvil 12 meses y escalas de Monotributo.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "ventas_remitos_mayoristas",
                "description": "Listado de remitos de entrega mayorista y montos cobrados.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 20 } }
                }
            },
            {
                "name": "ventas_seguimiento_pedidos",
                "description": "Pedidos recientes o con entregas/saldos pendientes.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "solo_pendientes": { "type": "boolean", "default": true },
                        "limite": { "type": "integer", "default": 15 }
                    }
                }
            },
            {
                "name": "ml_items_pendientes_vinculo",
                "description": "Ítems de órdenes ML pendientes de vincular a modelos locales.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 30 } }
                }
            },
            {
                "name": "ventas_evolucion_temporal",
                "description": "Serie temporal mensual de pedidos, facturación y ticket promedio.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "meses": { "type": "integer", "default": 6 } }
                }
            },
            {
                "name": "fiscal_retenciones_resumen",
                "description": "Resumen de retenciones y percepciones sufridas en YYYY-MM.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "ml_reclamos_y_preguntas",
                "description": "Listado de reclamos y preguntas de Mercado Libre (por defecto solo abiertos/sin responder).",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "limite": { "type": "integer", "default": 20 },
                        "solo_abiertos": { "type": "boolean", "default": true }
                    }
                }
            },
            {
                "name": "auditoria_historial_cambios_precios",
                "description": "Historial de cambios de precios en insumos y modelos.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 20 } }
                }
            },
            {
                "name": "prod_proveedores_cuenta_corriente",
                "description": "Cuenta corriente de proveedores de insumos: compras, pagos y saldo pendiente.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "proveedor_nombre": { "type": "string" } }
                }
            },
            {
                "name": "fiscal_estado_conciliacion_retenciones",
                "description": "Estado de conciliación de retenciones sufridas y aplicación en DDJJ.",
                "inputSchema": { "type": "object", "properties": {} }
            },
            {
                "name": "ml_publicaciones_y_precios",
                "description": "Publicaciones ML vinculadas, precio calculado, comisión, margen y stock.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "limite": { "type": "integer", "default": 30 } }
                }
            },
            {
                "name": "competencia_cambios_precios_historial",
                "description": "Cambios de precios recientes en competencia y últimos lotes importados.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "competidor": { "type": "string" },
                        "limite": { "type": "integer", "default": 20 }
                    }
                }
            },
            {
                "name": "costos_analisis_modelo",
                "description": "Desglose unitario de fabricación de un modelo (insumos, corte, confección y margen).",
                "inputSchema": {
                    "type": "object",
                    "properties": { "modelo_nombre_o_codigo": { "type": "string" } },
                    "required": ["modelo_nombre_o_codigo"]
                }
            },
            {
                "name": "ventas_comparar_periodos",
                "description": "Compara dos rangos de fechas (YYYY-MM-DD) en pedidos, unidades, facturación y ticket.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "fecha_desde_a": { "type": "string" },
                        "fecha_hasta_a": { "type": "string" },
                        "fecha_desde_b": { "type": "string" },
                        "fecha_hasta_b": { "type": "string" },
                        "canal": { "type": "string" }
                    },
                    "required": ["fecha_desde_a", "fecha_hasta_a", "fecha_desde_b", "fecha_hasta_b"]
                }
            },
            {
                "name": "costos_margen_por_canal",
                "description": "Rentabilidad real unitaria de un modelo por canal y método de pago (incluye ML).",
                "inputSchema": {
                    "type": "object",
                    "properties": { "modelo_nombre_o_id": { "type": "string" } },
                    "required": ["modelo_nombre_o_id"]
                }
            },
            {
                "name": "mkt_calculadora_precio_objetivo",
                "description": "Calcula PVP sugerido y comercial dado costo base, margen deseado y comisión.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "costo_total_unitario": { "type": "number" },
                        "margen_deseado_pct": { "type": "number", "default": 45.0 },
                        "comision_canal_pct": { "type": "number", "default": 0.0 }
                    },
                    "required": ["costo_total_unitario"]
                }
            },
            {
                "name": "copilot_ads_calcular_be_roas",
                "description": "Calcula Break-Even ROAS, Max CPA y Target ROAS para pauta en Meta Ads.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "modelo_id_o_nombre": { "type": "string" },
                        "pvp_ars": { "type": "number" },
                        "cuotas_absorbidas": { "type": "integer", "default": 3 },
                        "costo_envio_absorbido_ars": { "type": "number", "default": 5500.0 }
                    },
                    "required": ["modelo_id_o_nombre"]
                }
            },
            {
                "name": "competencia_simular_posicionamiento_precio",
                "description": "Simula posicionamiento de un precio propuesto frente a competencia (segmento, percentil, mediana).",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "precio_propuesto": { "type": "number" },
                        "precio_actual": { "type": "number" },
                        "segmento": { "type": "string" }
                    },
                    "required": ["precio_propuesto"]
                }
            },
            {
                "name": "mkt_simulador_descuentos",
                "description": "Simula impacto de descuento promocional sobre precio, ganancia y margen neto.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "modelo_nombre_o_codigo": { "type": "string" },
                        "porcentaje_descuento": { "type": "number" },
                        "comision_canal_pct": { "type": "number", "default": 0.0 }
                    },
                    "required": ["modelo_nombre_o_codigo", "porcentaje_descuento"]
                }
            },
            {
                "name": "chat_leer_conversacion",
                "description": "Lee detalle de una conversación del Chat Center junto a sus mensajes recientes.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "conversacion_id": { "type": "integer" },
                        "limite_mensajes": { "type": "integer", "default": 30 }
                    },
                    "required": ["conversacion_id"]
                }
            },
            {
                "name": "chat_sugerir_respuesta",
                "description": "Evalúa reglas de auto-respuesta y contexto ML/stock para sugerir una respuesta en una conversación del Chat Center.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "conversacion_id": { "type": "integer" }
                    },
                    "required": ["conversacion_id"]
                }
            },
            {
                "name": "chat_listar_reglas_autoreply",
                "description": "Lista las reglas configuradas de auto-respuesta y sugerencias del Chat Center.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "chat_sync_ml_unificado",
                "description": "Sincroniza preguntas, mensajes postventa y reclamos locales de Mercado Libre hacia la bandeja unificada de Chat Center.",
                "inputSchema": { "type": "object", "properties": {}, "additionalProperties": false }
            },
            {
                "name": "ml_simular_push_precios",
                "description": "Simulación dry-run local de actualización masiva de precios ML con detección de conflictos.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "modelo_filtro": { "type": "string" },
                        "categoria_precio": { "type": "string" }
                    }
                }
            },
            {
                "name": "mkt_redactar_mensaje_reactivacion",
                "description": "Redacta mensaje personalizado de WhatsApp/Email con cupón y enlace Click-to-Chat.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "cliente_id_o_nombre": { "type": "string" },
                        "porcentaje_descuento": { "type": "number", "default": 15.0 },
                        "cupon_codigo": { "type": "string", "default": "VOLVE15" },
                        "link_tienda": { "type": "string", "default": "https://koux.com.ar" }
                    },
                    "required": ["cliente_id_o_nombre"]
                }
            },
            {
                "name": "mkt_campana_reactivacion_masiva",
                "description": "Genera lote de mensajes WhatsApp personalizados para clientes inactivos.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "dias_sin_comprar": { "type": "integer", "default": 90 },
                        "limite": { "type": "integer", "default": 5 },
                        "porcentaje_descuento": { "type": "number", "default": 15.0 },
                        "cupon_codigo": { "type": "string", "default": "VOLVE15" }
                    }
                }
            },
            {
                "name": "creative_redactar_copys_instagram",
                "description": "Redacta 3 variantes de copy publicitario para Instagram Feed, Stories y Reels.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "producto_id_o_nombre": { "type": "string" },
                        "incluir_precio_y_cuotas": { "type": "boolean", "default": true }
                    },
                    "required": ["producto_id_o_nombre"]
                }
            },
            {
                "name": "creative_generar_brief_campana",
                "description": "Genera brief creativo 9:16 (Reels/Stories) para Meta Ads según ángulo.",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "producto_id_o_nombre": { "type": "string" },
                        "angulo": { "type": "string", "default": "craftsmanship" }
                    },
                    "required": ["producto_id_o_nombre"]
                }
            },
            {
                "name": "fiscal_descargar_libro_iva_txt",
                "description": "Genera los 4 archivos TXT oficiales de Libro IVA Digital RG 4597 para un período.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "fiscal_descargar_sifere_txt",
                "description": "Genera el TXT oficial de retenciones SIFERE Web (CM03) para un período.",
                "inputSchema": {
                    "type": "object",
                    "properties": { "periodo": { "type": "string" } },
                    "required": ["periodo"]
                }
            },
            {
                "name": "fiscal_emitir_factura_asistida",
                "description": "Emisión asistida en ARCA (modo SIMULACION/PREVIEW por defecto; bloquea emisión real sin homologación).",
                "inputSchema": {
                    "type": "object",
                    "properties": {
                        "pedido_id": { "type": "integer" },
                        "confirmar_emision_real": { "type": "boolean", "default": false },
                        "condicion_iva_receptor": { "type": "string" },
                        "nro_doc_receptor": { "type": "string" },
                        "razon_social_receptor": { "type": "string" }
                    },
                    "required": ["pedido_id"]
                }
            },
            { "name": "prontera_obtener_ajustes", "description": "Consulta ajustes visuales de Prontera SPA en WordPress.", "inputSchema": { "type": "object", "properties": { "seccion": { "type": "string" } } } },
            { "name": "prontera_modificar_ajuste", "description": "Modifica un ajuste de Prontera SPA con auto-backup preventivo.", "inputSchema": { "type": "object", "properties": { "clave": { "type": "string" }, "valor": {} }, "required": ["clave", "valor"] } },
            { "name": "prontera_aplicar_preset_estilo", "description": "Aplica un preset visual en bloque a Prontera SPA.", "inputSchema": { "type": "object", "properties": { "preset": { "type": "string" } }, "required": ["preset"] } },
            { "name": "prontera_listar_backups", "description": "Lista snapshots de configuración guardados en WordPress.", "inputSchema": { "type": "object", "properties": {} } },
            { "name": "prontera_crear_backup", "description": "Crea un snapshot manual de Prontera SPA.", "inputSchema": { "type": "object", "properties": { "nota": { "type": "string" } } } },
            { "name": "prontera_restaurar_backup", "description": "Restaura un snapshot anterior de Prontera SPA.", "inputSchema": { "type": "object", "properties": { "snapshot_id": { "type": "string" } }, "required": ["snapshot_id"] } },
            { "name": "prontera_health_check", "description": "Diagnóstico de WordPress/WooCommerce/PHP para Prontera SPA.", "inputSchema": { "type": "object", "properties": {} } },
            { "name": "prontera_leer_logs", "description": "Lee últimas líneas del debug.log de WordPress.", "inputSchema": { "type": "object", "properties": { "lineas": { "type": "integer", "default": 50 } } } },
            { "name": "prontera_purgar_cache", "description": "Purga cachés de fragmentos y transitorios en WordPress.", "inputSchema": { "type": "object", "properties": {} } },
            { "name": "analytics_resumen_trafico", "description": "Resumen de tráfico, sesiones y conversión de Prontera SPA.", "inputSchema": { "type": "object", "properties": { "dias": { "type": "integer", "default": 30 } } } },
            { "name": "analytics_productos_top_interes", "description": "Productos con más vistas y adds-to-cart en Prontera SPA.", "inputSchema": { "type": "object", "properties": { "dias": { "type": "integer", "default": 30 }, "limite": { "type": "integer", "default": 10 } } } },
            { "name": "analytics_carritos_abandonados", "description": "Carritos abandonados en Prontera SPA.", "inputSchema": { "type": "object", "properties": { "dias": { "type": "integer", "default": 14 }, "limite": { "type": "integer", "default": 10 } } } },
            { "name": "analytics_rendimiento_utms", "description": "Rendimiento de orígenes y campañas UTM en Prontera SPA.", "inputSchema": { "type": "object", "properties": { "dias": { "type": "integer", "default": 30 } } } },
            { "name": "analytics_embudo_conversion_calzado", "description": "Embudo de conversión web en Prontera SPA.", "inputSchema": { "type": "object", "properties": { "dias": { "type": "integer", "default": 30 } } } },
            { "name": "meta_ads_resumen_cuenta", "description": "Estado de la cuenta publicitaria en Meta Ads (Instagram/Facebook).", "inputSchema": { "type": "object", "properties": {} } },
            { "name": "meta_ads_listar_campanas", "description": "Lista campañas en Meta Ads Manager con estado, presupuesto y métricas.", "inputSchema": { "type": "object", "properties": { "limite": { "type": "integer", "default": 10 }, "solo_activas": { "type": "boolean", "default": false } } } },
            { "name": "meta_ads_crear_campana_asistida", "description": "Crea campaña en Meta Ads en borrador PAUSED (por defecto simulación/preview).", "inputSchema": { "type": "object", "properties": { "nombre_campana": { "type": "string" }, "objetivo": { "type": "string", "default": "OUTCOME_SALES" }, "presupuesto_diario_ars": { "type": "number", "default": 5000.0 }, "confirmar_creacion": { "type": "boolean", "default": false } }, "required": ["nombre_campana"] } },
            { "name": "meta_ads_crear_conjunto_anuncios", "description": "Configura AdSet para Instagram (Feed/Reels/Stories) en estado PAUSED.", "inputSchema": { "type": "object", "properties": { "campaign_id": { "type": "string" }, "nombre_adset": { "type": "string" }, "confirmar_creacion": { "type": "boolean", "default": false } }, "required": ["campaign_id", "nombre_adset"] } },
            { "name": "ml_obtener_detalle_publicacion", "description": "Inspección en vivo de una publicación existente de Mercado Libre.", "inputSchema": { "type": "object", "properties": { "ml_item_id": { "type": "string" } }, "required": ["ml_item_id"] } },
            { "name": "ml_crear_publicacion_asistida", "description": "Creación asistida de publicación ML (por defecto SIMULACION/PREVIEW; requiere confirmar_creacion=true).", "inputSchema": { "type": "object", "properties": { "modelo_nombre_o_id": { "type": "string" }, "listing_type_id": { "type": "string", "default": "gold_special" }, "confirmar_creacion": { "type": "boolean", "default": false } }, "required": ["modelo_nombre_o_id"] } }
        ]
    })
}

async fn call_tool(pool: &MySqlPool, name: &str, args: &Value) -> Result<Value> {
    let val = match name {
        "stock_resumen_inventario" => serde_json::to_value(koux_db::stock_resumen(pool).await?)?,
        "stock_valorizado" => serde_json::to_value(koux_db::stock_valorizado(pool).await?)?,
        "stock_audit" => {
            let limit = args.get("limit").and_then(|v| v.as_i64()).unwrap_or(25);
            serde_json::to_value(koux_db::stock_audit(pool, limit).await?)?
        }
        "ventas_desglose_por_canal" => serde_json::to_value(koux_db::ventas_por_canal(pool).await?)?,
        "competencia_resumen_mercado" => {
            serde_json::to_value(koux_db::competencia_resumen(pool).await?)?
        }
        "fiscal_resumen_sifere" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::get_prorrateo_iibb(pool, p).await?)?
        }
        "fiscal_calendario_vencimientos" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::get_vencimientos(pool, p).await?)?
        }
        "fiscal_libro_iva_preview" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::get_libro_iva_preview(pool, p).await?)?
        }
        "costos_precios_desactualizados" => {
            let umbral = args
                .get("umbral_aumento_pct")
                .and_then(|v| v.as_f64())
                .and_then(|f| rust_decimal::Decimal::try_from(f).ok())
                .unwrap_or_else(|| rust_decimal::Decimal::from(5));
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(25) as usize;
            serde_json::to_value(
                koux_db::costos_precios_desactualizados(pool, umbral, limite).await?,
            )?
        }
        "fiscal_posicion_iva" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::get_posicion_iva(pool, p).await?)?
        }
        "ventas_metricas_periodo" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::ventas_metricas_periodo(pool, p).await?)?
        }
        "ventas_top_productos" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(10) as usize;
            serde_json::to_value(koux_db::ventas_top_productos(pool, p, limite).await?)?
        }
        "prod_estado_talleres" => {
            serde_json::to_value(koux_db::prod_estado_talleres(pool).await?)?
        }
        "prod_insumos_criticos" => {
            serde_json::to_value(koux_db::prod_insumos_criticos(pool).await?)?
        }
        "stock_alertas_quiebre" => {
            let umbral = args.get("umbral_minimo").and_then(|v| v.as_i64()).unwrap_or(2);
            serde_json::to_value(koux_db::stock_alertas_quiebre(pool, umbral).await?)?
        }
        "ml_resumen_operacion" => {
            serde_json::to_value(koux_db::ml_resumen_operacion(pool).await?)?
        }
        "prod_pipeline_resumen" => {
            serde_json::to_value(koux_db::prod_pipeline_resumen(pool).await?)?
        }
        "mkt_analisis_clientes" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(15) as usize;
            serde_json::to_value(koux_db::mkt_analisis_clientes(pool, limite).await?)?
        }
        "auditoria_ultimos_cambios" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(15) as usize;
            serde_json::to_value(koux_db::auditoria_ultimos_cambios(pool, limite).await?)?
        }
        "notificaciones_listar_alertas" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(15) as usize;
            serde_json::to_value(koux_db::notificaciones_listar_alertas(pool, limite).await?)?
        }
        "costos_punto_equilibrio" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::costos_punto_equilibrio(pool, p).await?)?
        }
        "costos_estado_resultados" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::costos_estado_resultados(pool, p).await?)?
        }
        "costos_impacto_devaluacion" => {
            let f = args["nuevo_dolar_ars"].as_f64().context("Falta nuevo_dolar_ars")?;
            let dec = rust_decimal::Decimal::try_from(f)?;
            serde_json::to_value(koux_db::costos_impacto_devaluacion(pool, dec).await?)?
        }
        "copilot_resumen_general" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::copilot_resumen_general(pool, p).await?)?
        }
        "logistica_panel_envios" => {
            serde_json::to_value(koux_db::logistica_panel_envios(pool).await?)?
        }
        "chat_resumen_bandeja" => {
            serde_json::to_value(koux_db::chat_resumen_bandeja(pool).await?)?
        }
        "mkt_clientes_inactivos" => {
            let dias = args.get("dias_sin_comprar").and_then(|v| v.as_i64()).unwrap_or(90);
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(20) as usize;
            serde_json::to_value(koux_db::mkt_clientes_inactivos(pool, dias, limite).await?)?
        }
        "ventas_devoluciones_cambios" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::ventas_devoluciones_cambios(pool, p).await?)?
        }
        "competencia_top_competidores" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(15) as usize;
            serde_json::to_value(koux_db::competencia_top_competidores(pool, limite).await?)?
        }
        "competencia_explorar_publicaciones" => {
            let seg = args.get("segmento").and_then(|v| v.as_str());
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(20) as usize;
            serde_json::to_value(
                koux_db::competencia_explorar_publicaciones(pool, seg, limite).await?,
            )?
        }
        "fiscal_auditar_comprobantes" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::fiscal_auditar_comprobantes(pool, p).await?)?
        }
        "fiscal_estado_monotributo" => {
            serde_json::to_value(koux_db::fiscal_estado_monotributo(pool).await?)?
        }
        "ventas_remitos_mayoristas" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(20) as usize;
            serde_json::to_value(koux_db::ventas_remitos_mayoristas(pool, limite).await?)?
        }
        "ventas_seguimiento_pedidos" => {
            let solo = args.get("solo_pendientes").and_then(|v| v.as_bool()).unwrap_or(true);
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(15) as usize;
            serde_json::to_value(koux_db::ventas_seguimiento_pedidos(pool, solo, limite).await?)?
        }
        "ml_items_pendientes_vinculo" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(30) as usize;
            serde_json::to_value(koux_db::ml_items_pendientes_vinculo(pool, limite).await?)?
        }
        "ventas_evolucion_temporal" => {
            let meses = args.get("meses").and_then(|v| v.as_i64()).unwrap_or(6);
            serde_json::to_value(koux_db::ventas_evolucion_temporal(pool, meses).await?)?
        }
        "fiscal_retenciones_resumen" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            serde_json::to_value(koux_db::fiscal_retenciones_resumen(pool, p).await?)?
        }
        "ml_reclamos_y_preguntas" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(20) as usize;
            let solo_abiertos = args.get("solo_abiertos").and_then(|v| v.as_bool()).unwrap_or(true);
            serde_json::to_value(koux_db::ml_reclamos_y_preguntas(pool, limite, solo_abiertos).await?)?
        }
        "auditoria_historial_cambios_precios" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(20) as usize;
            serde_json::to_value(koux_db::auditoria_historial_cambios_precios(pool, limite).await?)?
        }
        "prod_proveedores_cuenta_corriente" => {
            let nombre = args.get("proveedor_nombre").and_then(|v| v.as_str());
            serde_json::to_value(koux_db::prod_proveedores_cuenta_corriente(pool, nombre).await?)?
        }
        "fiscal_estado_conciliacion_retenciones" => serde_json::to_value(
            koux_db::fiscal_estado_conciliacion_retenciones(pool).await?,
        )?,
        "ml_publicaciones_y_precios" => {
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(30) as usize;
            serde_json::to_value(koux_db::ml_publicaciones_y_precios(pool, limite).await?)?
        }
        "competencia_cambios_precios_historial" => {
            let comp = args.get("competidor").and_then(|v| v.as_str());
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(20) as usize;
            serde_json::to_value(
                koux_db::competencia_cambios_precios_historial(pool, comp, limite).await?,
            )?
        }
        "costos_analisis_modelo" => {
            let m = args["modelo_nombre_o_codigo"]
                .as_str()
                .context("Falta modelo_nombre_o_codigo")?;
            serde_json::to_value(koux_db::costos_analisis_modelo(pool, m).await?)?
        }
        "ventas_comparar_periodos" => {
            let da = args["fecha_desde_a"].as_str().context("Falta fecha_desde_a")?;
            let ha = args["fecha_hasta_a"].as_str().context("Falta fecha_hasta_a")?;
            let db = args["fecha_desde_b"].as_str().context("Falta fecha_desde_b")?;
            let hb = args["fecha_hasta_b"].as_str().context("Falta fecha_hasta_b")?;
            let canal = args.get("canal").and_then(|v| v.as_str());
            serde_json::to_value(
                koux_db::ventas_comparar_periodos(pool, da, ha, db, hb, canal).await?,
            )?
        }
        "costos_margen_por_canal" => {
            let m = args["modelo_nombre_o_id"]
                .as_str()
                .context("Falta modelo_nombre_o_id")?;
            serde_json::to_value(koux_db::costos_margen_por_canal(pool, m).await?)?
        }
        "mkt_calculadora_precio_objetivo" => {
            let costo: rust_decimal::Decimal =
                serde_json::from_value(args["costo_total_unitario"].clone())
                    .context("Falta costo_total_unitario")?;
            let margen: rust_decimal::Decimal = args
                .get("margen_deseado_pct")
                .map(|v| serde_json::from_value(v.clone()))
                .transpose()?
                .unwrap_or(rust_decimal::Decimal::from(45));
            let comision: rust_decimal::Decimal = args
                .get("comision_canal_pct")
                .map(|v| serde_json::from_value(v.clone()))
                .transpose()?
                .unwrap_or(rust_decimal::Decimal::ZERO);
            serde_json::to_value(
                koux_core::pricing::mkt_calculadora_precio_objetivo(costo, margen, comision)
                    .map_err(anyhow::Error::msg)?,
            )?
        }
        "copilot_ads_calcular_be_roas" => {
            let modelo = args["modelo_id_o_nombre"]
                .as_str()
                .context("Falta modelo_id_o_nombre")?;
            let pvp: Option<rust_decimal::Decimal> = args
                .get("pvp_ars")
                .filter(|v| !v.is_null())
                .map(|v| serde_json::from_value(v.clone()))
                .transpose()?;
            let cuotas = args
                .get("cuotas_absorbidas")
                .and_then(|v| v.as_i64())
                .unwrap_or(3) as i32;
            let envio: rust_decimal::Decimal = args
                .get("costo_envio_absorbido_ars")
                .map(|v| serde_json::from_value(v.clone()))
                .transpose()?
                .unwrap_or(rust_decimal::Decimal::from(5500));
            serde_json::to_value(
                koux_db::copilot_ads_calcular_be_roas(pool, modelo, pvp, cuotas, envio).await?,
            )?
        }
        "competencia_simular_posicionamiento_precio" => {
            let precio: rust_decimal::Decimal =
                serde_json::from_value(args["precio_propuesto"].clone())
                    .context("Falta precio_propuesto")?;
            let actual: Option<rust_decimal::Decimal> = args
                .get("precio_actual")
                .filter(|v| !v.is_null())
                .map(|v| serde_json::from_value(v.clone()))
                .transpose()?;
            let seg = args.get("segmento").and_then(|v| v.as_str());
            serde_json::to_value(
                koux_db::competencia_simular_posicionamiento_precio(pool, precio, actual, seg)
                    .await?,
            )?
        }
        "mkt_simulador_descuentos" => {
            let modelo = args["modelo_nombre_o_codigo"]
                .as_str()
                .context("Falta modelo_nombre_o_codigo")?;
            let desc: rust_decimal::Decimal =
                serde_json::from_value(args["porcentaje_descuento"].clone())
                    .context("Falta porcentaje_descuento")?;
            let com: rust_decimal::Decimal = args
                .get("comision_canal_pct")
                .map(|v| serde_json::from_value(v.clone()))
                .transpose()?
                .unwrap_or(rust_decimal::Decimal::ZERO);
            serde_json::to_value(
                koux_db::mkt_simulador_descuentos(pool, modelo, desc, com).await?,
            )?
        }
        "chat_leer_conversacion" => {
            let cid = args["conversacion_id"]
                .as_i64()
                .context("Falta conversacion_id")?;
            let lim = args
                .get("limite_mensajes")
                .and_then(|v| v.as_u64())
                .unwrap_or(30) as usize;
            serde_json::to_value(koux_db::chat_leer_conversacion(pool, cid, lim).await?)?
        }
        "chat_sugerir_respuesta" => {
            let cid = args["conversacion_id"]
                .as_i64()
                .context("Falta conversacion_id")?;
            serde_json::to_value(koux_db::chat_sugerir_respuesta(pool, cid).await?)?
        }
        "chat_listar_reglas_autoreply" => {
            serde_json::to_value(koux_db::chat_list_autoreply_rules(pool).await?)?
        }
        "chat_sync_ml_unificado" => {
            serde_json::to_value(koux_db::chat_sync_ml_local(pool).await?)?
        }
        "ml_simular_push_precios" => {
            let mf = args.get("modelo_filtro").and_then(|v| v.as_str());
            let cat = args.get("categoria_precio").and_then(|v| v.as_str());
            serde_json::to_value(koux_db::ml_simular_push_precios(pool, mf, cat).await?)?
        }
        "mkt_redactar_mensaje_reactivacion" => {
            let cli = args["cliente_id_o_nombre"]
                .as_str()
                .context("Falta cliente_id_o_nombre")?;
            let desc = args
                .get("porcentaje_descuento")
                .and_then(|v| v.as_f64())
                .unwrap_or(15.0) as i64;
            let cupon = args
                .get("cupon_codigo")
                .and_then(|v| v.as_str())
                .unwrap_or("VOLVE15");
            let link = args
                .get("link_tienda")
                .and_then(|v| v.as_str())
                .unwrap_or("https://koux.com.ar");
            serde_json::to_value(
                koux_db::mkt_redactar_mensaje_reactivacion(pool, cli, desc, cupon, link).await?,
            )?
        }
        "mkt_campana_reactivacion_masiva" => {
            let dias = args
                .get("dias_sin_comprar")
                .and_then(|v| v.as_i64())
                .unwrap_or(90);
            let limite = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(5) as usize;
            let desc = args
                .get("porcentaje_descuento")
                .and_then(|v| v.as_f64())
                .unwrap_or(15.0) as i64;
            let cupon = args
                .get("cupon_codigo")
                .and_then(|v| v.as_str())
                .unwrap_or("VOLVE15");
            serde_json::to_value(
                koux_db::mkt_campana_reactivacion_masiva(pool, dias, limite, desc, cupon).await?,
            )?
        }
        "creative_redactar_copys_instagram" => {
            let prod = args["producto_id_o_nombre"]
                .as_str()
                .context("Falta producto_id_o_nombre")?;
            let cuotas = args
                .get("incluir_precio_y_cuotas")
                .and_then(|v| v.as_bool())
                .unwrap_or(true);
            serde_json::to_value(
                koux_db::creative_redactar_copys_instagram(pool, prod, cuotas).await?,
            )?
        }
        "creative_generar_brief_campana" => {
            let prod = args["producto_id_o_nombre"]
                .as_str()
                .context("Falta producto_id_o_nombre")?;
            let ang = args
                .get("angulo")
                .and_then(|v| v.as_str())
                .unwrap_or("craftsmanship");
            serde_json::to_value(koux_db::creative_generar_brief_campana(pool, prod, ang).await?)?
        }
        "fiscal_descargar_libro_iva_txt" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            let ventas = koux_db::get_libro_iva_ventas(pool, p).await?;
            let compras = koux_db::get_libro_iva_compras(pool, p).await?;
            json!({ "periodo": p, "ventas": ventas, "compras": compras })
        }
        "fiscal_descargar_sifere_txt" => {
            let p = args["periodo"].as_str().context("Falta periodo")?;
            let txt = koux_db::get_sifere_export(pool, p).await?;
            json!({ "periodo": p, "bytes": txt.len(), "contenido": txt })
        }
        "fiscal_emitir_factura_asistida" => {
            let confirmar = args
                .get("confirmar_emision_real")
                .and_then(|v| v.as_bool())
                .unwrap_or(false);
            if confirmar {
                anyhow::bail!("Guardrail ARCA: emisión real bloqueada en Rust hasta completar homologación Fase 6.");
            }
            let pid = args["pedido_id"].as_i64().context("Falta pedido_id")?;
            let cond = args.get("condicion_iva_receptor").and_then(|v| v.as_str());
            let doc = args.get("nro_doc_receptor").and_then(|v| v.as_str());
            let rs = args.get("razon_social_receptor").and_then(|v| v.as_str());
            serde_json::to_value(
                koux_db::fiscal_emitir_factura_asistida_preview(pool, pid, cond, doc, rs).await?,
            )?
        }
        "prontera_obtener_ajustes"
        | "prontera_modificar_ajuste"
        | "prontera_aplicar_preset_estilo"
        | "prontera_listar_backups"
        | "prontera_crear_backup"
        | "prontera_restaurar_backup"
        | "prontera_health_check"
        | "prontera_leer_logs"
        | "prontera_purgar_cache"
        | "analytics_resumen_trafico"
        | "analytics_productos_top_interes"
        | "analytics_carritos_abandonados"
        | "analytics_rendimiento_utms"
        | "analytics_embudo_conversion_calzado" => {
            let (host, key, secret) = koux_db::get_prontera_credentials(pool).await?;
            let client = koux_integrations::PronteraClient::new(host, key, secret)?;
            match name {
                "prontera_obtener_ajustes" => {
                    let mut params = Vec::new();
                    if let Some(sec) = args.get("seccion").and_then(|v| v.as_str()) {
                        params.push(("seccion", sec.to_string()));
                    }
                    client.signed_request("GET", "settings", None, &params).await?
                }
                "prontera_modificar_ajuste" => {
                    let body = json!({
                        "clave": args["clave"],
                        "valor": args["valor"],
                    });
                    client.signed_request("POST", "settings", Some(&body), &[]).await?
                }
                "prontera_aplicar_preset_estilo" => {
                    let body = json!({ "preset": args["preset"] });
                    client.signed_request("POST", "preset", Some(&body), &[]).await?
                }
                "prontera_listar_backups" => {
                    client.signed_request("GET", "backups", None, &[]).await?
                }
                "prontera_crear_backup" => {
                    let nota = args
                        .get("nota")
                        .and_then(|v| v.as_str())
                        .unwrap_or("Backup manual vía koux-mcp Rust");
                    let body = json!({ "nota": nota });
                    client.signed_request("POST", "backups", Some(&body), &[]).await?
                }
                "prontera_restaurar_backup" => {
                    let body = json!({ "snapshot_id": args["snapshot_id"] });
                    client.signed_request("POST", "backups/restore", Some(&body), &[]).await?
                }
                "prontera_health_check" => {
                    client.signed_request("GET", "debug/health", None, &[]).await?
                }
                "prontera_leer_logs" => {
                    let lineas = args.get("lineas").and_then(|v| v.as_u64()).unwrap_or(50);
                    client
                        .signed_request("GET", "debug/logs", None, &[("lines", lineas.to_string())])
                        .await?
                }
                "prontera_purgar_cache" => {
                    client.signed_request("POST", "cache/purge", None, &[]).await?
                }
                "analytics_productos_top_interes" | "analytics_carritos_abandonados" => {
                    let dias = args.get("dias").and_then(|v| v.as_u64()).unwrap_or(30);
                    let lim = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(10);
                    client
                        .signed_request(
                            "GET",
                            "analytics/summary",
                            None,
                            &[("days", dias.to_string()), ("limit", lim.to_string())],
                        )
                        .await?
                }
                _ => {
                    let dias = args.get("dias").and_then(|v| v.as_u64()).unwrap_or(30);
                    client
                        .signed_request("GET", "analytics/summary", None, &[("days", dias.to_string())])
                        .await?
                }
            }
        }
        "meta_ads_resumen_cuenta" => {
            let meta = koux_integrations::MetaAdsClient::from_env()?;
            let acc = meta.ad_account_id.clone();
            meta.request(
                "GET",
                &acc,
                &[("fields", "id,name,account_status,currency,amount_spent,balance,spend_cap".to_string())],
                &[],
            )
            .await?
        }
        "meta_ads_listar_campanas" => {
            let meta = koux_integrations::MetaAdsClient::from_env()?;
            let lim = args.get("limite").and_then(|v| v.as_u64()).unwrap_or(10).clamp(1, 25);
            let ep = format!("{}/campaigns", meta.ad_account_id);
            meta.request(
                "GET",
                &ep,
                &[
                    ("fields", "id,name,status,objective,daily_budget".to_string()),
                    ("limit", lim.to_string()),
                ],
                &[],
            )
            .await?
        }
        "meta_ads_crear_campana_asistida" => {
            let confirmar = args.get("confirmar_creacion").and_then(|v| v.as_bool()).unwrap_or(false);
            let nombre = args["nombre_campana"].as_str().context("Falta nombre_campana")?;
            let objetivo = args.get("objetivo").and_then(|v| v.as_str()).unwrap_or("OUTCOME_SALES");
            let pres = args.get("presupuesto_diario_ars").and_then(|v| v.as_f64()).unwrap_or(5000.0);
            if !confirmar {
                json!({
                    "modo": "SIMULACION / PREVIEW (confirmar_creacion=false)",
                    "campana_preview": { "name": nombre, "objective": objetivo, "daily_budget_ars": pres, "status": "PAUSED" }
                })
            } else {
                let meta = koux_integrations::MetaAdsClient::from_env()?;
                let ep = format!("{}/campaigns", meta.ad_account_id);
                meta.request(
                    "POST",
                    &ep,
                    &[],
                    &[
                        ("name", nombre.to_string()),
                        ("objective", objetivo.to_string()),
                        ("status", "PAUSED".to_string()),
                        ("special_ad_categories", "[]".to_string()),
                    ],
                )
                .await?
            }
        }
        "meta_ads_crear_conjunto_anuncios" => {
            let confirmar = args.get("confirmar_creacion").and_then(|v| v.as_bool()).unwrap_or(false);
            let cid = args["campaign_id"].as_str().context("Falta campaign_id")?;
            let nombre = args["nombre_adset"].as_str().context("Falta nombre_adset")?;
            if !confirmar {
                json!({
                    "modo": "SIMULACION / PREVIEW (confirmar_creacion=false)",
                    "adset_preview": { "campaign_id": cid, "name": nombre, "status": "PAUSED" }
                })
            } else {
                let meta = koux_integrations::MetaAdsClient::from_env()?;
                let ep = format!("{}/adsets", meta.ad_account_id);
                meta.request(
                    "POST",
                    &ep,
                    &[],
                    &[
                        ("campaign_id", cid.to_string()),
                        ("name", nombre.to_string()),
                        ("status", "PAUSED".to_string()),
                    ],
                )
                .await?
            }
        }
        "ml_obtener_detalle_publicacion" => {
            let item_id = args["ml_item_id"].as_str().context("Falta ml_item_id")?;
            let (url, key, sec) = koux_db::get_ml_pull_credentials(pool).await?;
            let client = koux_integrations::MlProxyClient::new(url, key, sec)?;
            client.get_item_detail(item_id).await?
        }
        "ml_crear_publicacion_asistida" => {
            let confirmar = args.get("confirmar_creacion").and_then(|v| v.as_bool()).unwrap_or(false);
            if confirmar {
                anyhow::bail!("Guardrail ML: creación live requiere confirmación explícita sobre payload completo.");
            }
            let modelo = args["modelo_nombre_o_id"].as_str().context("Falta modelo_nombre_o_id")?;
            let lt = args.get("listing_type_id").and_then(|v| v.as_str()).unwrap_or("gold_special");
            let analisis = koux_db::costos_analisis_modelo(pool, modelo).await?;
            json!({
                "modo": "SIMULACION / PREVIEW (SIN PUBLICACION)",
                "listing_type_id": lt,
                "modelo": analisis
            })
        }
        _ => anyhow::bail!("Herramienta desconocida: {name}"),
    };
    Ok(val)
}

#[tokio::main]
async fn main() -> Result<()> {
    let db_url = std::env::var("DATABASE_URL").context("Falta DATABASE_URL")?;
    let pool = koux_db::connect(&db_url).await?;

    let stdin = BufReader::new(tokio::io::stdin());
    let mut lines = stdin.lines();
    let mut stdout = tokio::io::stdout();

    while let Some(line) = lines.next_line().await? {
        let trimmed = line.trim();
        if trimmed.is_empty() {
            continue;
        }
        let req: JsonRpcRequest = match serde_json::from_str(trimmed) {
            Ok(r) => r,
            Err(e) => {
                let err = JsonRpcResponse {
                    jsonrpc: "2.0",
                    id: Value::Null,
                    result: None,
                    error: Some(json!({ "code": -32700, "message": e.to_string() })),
                };
                let mut s = serde_json::to_string(&err)?;
                s.push('\n');
                stdout.write_all(s.as_bytes()).await?;
                stdout.flush().await?;
                continue;
            }
        };

        // Notifications (no id) do not get a response
        let Some(id) = req.id else {
            continue;
        };

        let resp = match req.method.as_str() {
            "initialize" => JsonRpcResponse {
                jsonrpc: "2.0",
                id,
                result: Some(json!({
                    "protocolVersion": "2024-11-05",
                    "capabilities": { "tools": {} },
                    "serverInfo": { "name": "koux-mcp", "version": "0.1.0" }
                })),
                error: None,
            },
            "tools/list" => JsonRpcResponse {
                jsonrpc: "2.0",
                id,
                result: Some(tools_list()),
                error: None,
            },
            "tools/call" => {
                let name = req.params.get("name").and_then(|v| v.as_str()).unwrap_or("");
                let args = req.params.get("arguments").cloned().unwrap_or_else(|| json!({}));
                match call_tool(&pool, name, &args).await {
                    Ok(val) => JsonRpcResponse {
                        jsonrpc: "2.0",
                        id,
                        result: Some(json!({
                            "content": [{ "type": "text", "text": serde_json::to_string(&val)? }],
                            "isError": false
                        })),
                        error: None,
                    },
                    Err(e) => JsonRpcResponse {
                        jsonrpc: "2.0",
                        id,
                        result: Some(json!({
                            "content": [{ "type": "text", "text": e.to_string() }],
                            "isError": true
                        })),
                        error: None,
                    },
                }
            }
            other => JsonRpcResponse {
                jsonrpc: "2.0",
                id,
                result: None,
                error: Some(json!({ "code": -32601, "message": format!("Method not found: {other}") })),
            },
        };

        let mut s = serde_json::to_string(&resp)?;
        s.push('\n');
        stdout.write_all(s.as_bytes()).await?;
        stdout.flush().await?;
    }

    Ok(())
}
