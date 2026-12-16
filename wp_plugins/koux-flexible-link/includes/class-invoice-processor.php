<?php
/**
 * Koux Invoice Processor — Business rules engine.
 *
 * Takes DeepSeek JSON output and applies business logic:
 * - Service bills → write to fiscal_comprobantecompra, create payment order
 * - Supplier invoices → match items with existing Insumos, update costs + history
 * - Electricity bills → extract kWh and store in koux_kwh_records
 *
 * All writes go DIRECTLY to Django MySQL via the main plugin's db_connect().
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_Invoice_Processor {

    /**
     * ComprobanteCompra type mappings (códigos ARCA).
     */
    const TIPO_FACTURA_A = 1;
    const TIPO_FACTURA_B = 6;
    const TIPO_FACTURA_C = 11;
    const TIPO_NOTA_DEBITO_A = 2;
    const TIPO_NOTA_CREDITO_A = 3;

    /**
     * Moneda por defecto.
     */
    const MONEDA_ARS = 'ARS';

    /**
     * Process a DeepSeek result: classify and apply business rules.
     *
     * @param array  $data    DeepSeek JSON result
     * @param object|null $rule  Matched automation rule (optional)
     * @return array  ['type', 'comprobante_id', 'insumo_ids', 'kwh_id', 'payment_amount']
     * @throws \Exception
     */
    public function process($data, $rule = null) {
        $result = [
            'type'             => $data['tipo_documento'] ?? 'unknown',
            'comprobante_id'   => null,
            'insumo_ids'       => [],
            'kwh_id'           => null,
            'payment_amount'   => floatval($data['total'] ?? 0),
        ];

        if ($result['type'] === 'service_bill') {
            $result['comprobante_id'] = $this->process_service_bill($data);
            if (!empty($data['es_factura_luz']) && !empty($data['consumo_kwh'])) {
                $result['kwh_id'] = $this->process_kwh_record($data);
            }
        } elseif ($result['type'] === 'supplier_invoice') {
            $result['insumo_ids'] = $this->process_supplier_invoice($data);
            $result['comprobante_id'] = $this->write_comprobante_compra($data);
        } else {
            // unknown — write basic record but flag for review
            $result['comprobante_id'] = $this->write_comprobante_compra($data, true);
        }

        return $result;
    }

    /**
     * Process a service bill (luz, internet, gas, etc.).
     *
     * @param array $data
     * @return int|null  ID of the inserted comprobante_compra
     */
    private function process_service_bill($data) {
        $comprobante_id = $this->write_comprobante_compra($data);
        return $comprobante_id;
    }

    /**
     * Process a supplier invoice: match items with existing Insumos.
     *
     * @param array $data
     * @return array  Array of [insumo_id, updated] for matched items
     */
    private function process_supplier_invoice($data) {
        $results = [];

        if (empty($data['items']) || !is_array($data['items'])) {
            return $results;
        }

        foreach ($data['items'] as $item) {
            $descripcion = trim($item['descripcion'] ?? '');
            $precio = floatval($item['precio_unitario'] ?? 0);

            if (empty($descripcion) || $precio <= 0) {
                continue;
            }

            $matched = $this->match_insumo($descripcion);
            if ($matched) {
                $this->update_insumo_cost($matched['id'], $precio, $descripcion);
                $results[] = [
                    'insumo_id' => $matched['id'],
                    'nombre'    => $matched['nombre'],
                    'costo_anterior' => $matched['costo_actual'],
                    'costo_nuevo'    => $precio,
                    'updated'   => true,
                ];
            } else {
                // No match found — log for review
                $this->log_unmatched_item($descripcion, $precio);
                $results[] = [
                    'insumo_id' => null,
                    'nombre'    => $descripcion,
                    'costo_anterior' => null,
                    'costo_nuevo'    => $precio,
                    'updated'   => false,
                ];
            }
        }

        return $results;
    }

    /**
     * Match an item description to an existing Insumo in Django.
     *
     * @param string $descripcion
     * @return array|null  ['id', 'nombre', 'costo_actual'] or null
     */
    private function match_insumo($descripcion) {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return null;
        }

        // Build search terms from description
        $keywords = $this->extract_keywords($descripcion);

        foreach ($keywords as $keyword) {
            $like = '%' . $mysqli->real_escape_string($keyword) . '%';
            $stmt = $mysqli->prepare(
                "SELECT id, nombre, costo_unitario
                 FROM produccion_insumo
                 WHERE is_deleted = 0 AND nombre LIKE ?
                 LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param('s', $like);
                $stmt->execute();
                $result = $stmt->get_result();
                if ($result && $row = $result->fetch_assoc()) {
                    $stmt->close();
                    return [
                        'id'           => (int) $row['id'],
                        'nombre'       => $row['nombre'],
                        'costo_actual' => floatval($row['costo_unitario']),
                    ];
                }
                $stmt->close();
            }
        }

        return null;
    }

    /**
     * Extract meaningful keywords from an item description.
     *
     * @param string $descripcion
     * @return array
     */
    private function extract_keywords($descripcion) {
        // Remove common words and numbers
        $text = mb_strtolower($descripcion);
        $text = preg_replace('/[^\p{L}\s]/u', ' ', $text);

        // Split into words and filter meaningful ones
        $words = preg_split('/\s+/', $text);
        $words = array_filter($words, function($w) {
            $w = trim($w);
            // Skip very short words and common words
            if (mb_strlen($w) < 3) return false;
            $skip = ['del', 'de', 'la', 'el', 'los', 'las', 'con', 'sin', 'por', 'para', 'una', 'un'];
            return !in_array($w, $skip);
        });

        // Return unique words, prioritized by length (longer = more specific)
        $words = array_unique($words);
        usort($words, function($a, $b) {
            return mb_strlen($b) - mb_strlen($a);
        });

        return array_values($words);
    }

    /**
     * Update an Insumo's cost and create a price history record.
     *
     * @param int    $insumo_id
     * @param float  $new_cost
     * @param string $notas
     */
    private function update_insumo_cost($insumo_id, $new_cost, $notas = '') {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return;
        }

        $moneda = self::MONEDA_ARS;
        $now = current_time('mysql');

        // Get current cost first
        $stmt = $mysqli->prepare(
            "SELECT costo_unitario, moneda FROM produccion_insumo WHERE id = ?"
        );
        if ($stmt) {
            $stmt->bind_param('i', $insumo_id);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result && $row = $result->fetch_assoc()) {
                $old_cost = floatval($row['costo_unitario']);
                $moneda = $row['moneda'] ?? self::MONEDA_ARS;
            }
            $stmt->close();
        }

        // Calculate costo_ars
        $costo_ars = $new_cost;
        if ($moneda === 'USD') {
            $costo_ars = $this->convert_usd_to_ars($new_cost);
        }

        // 1. INSERT into historialprecioinsumo
        $hist_sql = "INSERT INTO produccion_historialprecioinsumo
            (insumo_id, costo_unitario, moneda, costo_ars, notas, fecha)
            VALUES (?, ?, ?, ?, ?, ?)";
        $stmt = $mysqli->prepare($hist_sql);
        if ($stmt) {
            $full_notas = 'Actualizado automático desde factura. ' . $notas;
            $stmt->bind_param('idsdss', $insumo_id, $new_cost, $moneda, $costo_ars, $full_notas, $now);
            $stmt->execute();
            $stmt->close();
        }

        // 2. UPDATE costo_unitario on the insumo
        $update_sql = "UPDATE produccion_insumo SET costo_unitario = ? WHERE id = ?";
        $stmt = $mysqli->prepare($update_sql);
        if ($stmt) {
            $stmt->bind_param('di', $new_cost, $insumo_id);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * Write a kwh record for electricity bills.
     *
     * @param array $data
     * @return int|null
     */
    private function process_kwh_record($data) {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return null;
        }

        $periodo = date('Y-m', strtotime($data['fecha_emision'] ?? 'now'));
        $proveedor = $mysqli->real_escape_string($data['proveedor'] ?? 'Desconocido');
        $consumo = floatval($data['consumo_kwh'] ?? 0);
        $costo = floatval($data['total'] ?? 0);
        $fecha = $data['fecha_emision'] ?? current_time('Y-m-d');

        // UPSERT
        $sql = "INSERT INTO koux_kwh_records (periodo, proveedor, consumo_kwh, costo_total, fecha_emision, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE consumo_kwh = VALUES(consumo_kwh), costo_total = VALUES(costo_total)";

        $stmt = $mysqli->prepare($sql);
        if ($stmt) {
            $stmt->bind_param('ssdds', $periodo, $proveedor, $consumo, $costo, $fecha);
            $stmt->execute();
            $insert_id = $stmt->insert_id;
            $stmt->close();
            return $insert_id ? (int) $insert_id : null;
        }

        return null;
    }

    /**
     * Write a ComprobanteCompra record in Django MySQL.
     *
     * @param array $data
     * @param bool  $flag_for_review  If true, adds a note
     * @return int|null
     */
    private function write_comprobante_compra($data, $flag_for_review = false) {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return null;
        }

        $tipo = $this->map_tipo_comprobante($data['tipo_comprobante'] ?? '');
        $punto_venta = intval($data['punto_venta'] ?? 0);
        $numero = intval($data['numero_comprobante'] ?? 0);
        $fecha_emision = $data['fecha_emision'] ?? current_time('Y-m-d');
        $cuit = preg_replace('/[^0-9]/', '', $data['cuit_proveedor'] ?? '');
        $razon_social = $data['proveedor'] ?? 'Proveedor desconocido';
        $total = floatval($data['total'] ?? 0);
        $neto = floatval($data['neto_gravado'] ?? 0);
        $iva = floatval($data['iva_21'] ?? 0);
        $percepciones = floatval($data['percepciones_iibb'] ?? 0);

        $notas = 'Importado automáticamente por KouX Invoice Automation';
        if ($flag_for_review) {
            $notas .= ' [REVISAR: tipo no identificado]';
        }

        $sql = "INSERT INTO fiscal_comprobantecompra (
            tipo, punto_venta, numero, fecha_emision, fecha_contable,
            cuit_emisor, razon_social_emisor, condicion_iva_emisor,
            neto_gravado, neto_no_gravado, exento, iva_21, iva_27, iva_105,
            percepciones_iibb, total, credito_fiscal_computable, notas,
            created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, 0, 0, ?, ?, 1, ?, NOW())";

        $stmt = $mysqli->prepare($sql);
        if ($stmt) {
            $cond_iva = 'RI';
            $stmt->bind_param(
                'iiissssdddds',
                $tipo,
                $punto_venta,
                $numero,
                $fecha_emision,
                $fecha_emision, // fecha_contable = fecha_emision
                $cuit,
                $razon_social,
                $cond_iva,
                $neto,
                $iva,
                $percepciones,
                $total,
                $notas
            );
            $stmt->execute();
            $insert_id = $stmt->insert_id;
            $stmt->close();
            return $insert_id ? (int) $insert_id : null;
        }

        return null;
    }

    /**
     * Map comprobante type string to ARCA code.
     */
    private function map_tipo_comprobante($tipo_str) {
        $tipo_str = mb_strtolower(trim($tipo_str));
        $map = [
            'factura a'  => self::TIPO_FACTURA_A,
            'factura b'  => self::TIPO_FACTURA_B,
            'factura c'  => self::TIPO_FACTURA_C,
            'a'          => self::TIPO_FACTURA_A,
            'b'          => self::TIPO_FACTURA_B,
            'c'          => self::TIPO_FACTURA_C,
        ];

        // Also try to extract from longer text
        foreach ($map as $key => $code) {
            if (strpos($tipo_str, $key) !== false) {
                return $code;
            }
        }

        // Default to Factura B for suppliers, A for services
        return self::TIPO_FACTURA_B;
    }

    /**
     * Log an unmatched item for manual review.
     */
    private function log_unmatched_item($descripcion, $precio) {
        error_log(sprintf(
            'KouX Invoice: Item sin match en inventario — "%s" ($%.2f)',
            $descripcion,
            $precio
        ));
    }

    /**
     * Convert USD to ARS using the latest exchange rate from Django.
     */
    private function convert_usd_to_ars($amount_usd) {
        $mysqli = $this->get_db();
        if (!$mysqli) {
            return $amount_usd;
        }

        $result = $mysqli->query(
            "SELECT ventas_dolar FROM produccion_tipocambio
             ORDER BY created_at DESC LIMIT 1"
        );
        if ($result && $row = $result->fetch_assoc()) {
            $tipo_cambio = floatval($row['ventas_dolar']);
            return $amount_usd * $tipo_cambio;
        }

        // Fallback: return as-is
        return $amount_usd;
    }

    /**
     * Get the existing MySQL connection from the main plugin.
     *
     * @return mysqli|null
     */
    private function get_db() {
        if (!method_exists('KouxFlexible_WC_Integration', 'get_db_connection')) {
            return null;
        }
        return KouxFlexible_WC_Integration::get_db_connection();
    }
}
