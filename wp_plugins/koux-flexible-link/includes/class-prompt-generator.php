<?php
/**
 * Koux Prompt Generator — Batch prompt builder + Manual JSON processor.
 *
 * Two modes:
 *   1. GENERATE: Takes pending invoice texts + user selection → builds a single
 *      prompt asking the AI for structured JSON. User copies, runs on their AI,
 *      pastes the JSON back.
 *   2. PROCESS: Takes the AI's JSON response → validates → writes to Django MySQL
 *      via the existing Invoice Processor and Payment Manager.
 *
 * This allows processing MANY invoices in ONE AI call (saving tokens), and
 * also works WITHOUT the DeepSeek API (user can use any AI).
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_Prompt_Generator {

    /**
     * Build a combined prompt from selected queue items.
     *
     * @param array $queue_items  Array of rows from wp_koux_invoice_queue
     * @return array  ['prompt' => string, 'count' => int, 'templates' => array]
     */
    public function build_prompt($queue_items) {
        $sections = [];
        $templates = [];
        $idx = 0;

        foreach ($queue_items as $item) {
            $idx++;
            $rule = $this->get_rule_for_item($item);
            $invoice_type = $rule ? $rule->invoice_type : 'auto';
            $service_type = $rule ? $rule->service_type : '';

            // Determine expected fields based on rule
            $expected_fields = $this->get_expected_fields($invoice_type, $service_type);
            $template_key = $invoice_type === 'supplier' ? 'supplier' : ($service_type ?: 'service');

            $sections[] = $this->build_item_section($idx, $item, $expected_fields, $template_key);
            $templates[$template_key] = $expected_fields;
        }

        $combined_text = implode("\n\n", $sections);
        $prompt = $this->build_master_prompt($combined_text, $templates, count($queue_items));

        return [
            'prompt'    => $prompt,
            'count'     => count($queue_items),
            'templates' => $templates,
        ];
    }

    /**
     * Build a single item section for the prompt.
     */
    private function build_item_section($idx, $item, $fields, $template_key) {
        $text = !empty($item->raw_text)
            ? $item->raw_text
            : '(sin texto extraído del PDF)';

        $rule_info = '';
        if ($this->get_rule_for_item($item)) {
            $rule = $this->get_rule_for_item($item);
            $rule_info = " [Regla aplicable: {$rule->rule_name}]";
        }

        $section = "--- FACTURA {$idx} ---\n";
        $section .= "Remitente: {$item->email_from}\n";
        $section .= "Asunto: {$item->email_subject}\n";
        $section .= "Fecha: {$item->email_date}{$rule_info}\n\n";
        $section .= "TEXTO EXTRAÍDO:\n{$text}\n\n";
        $section .= "CAMPOS REQUERIDOS para FACTURA {$idx}:\n";
        $section .= json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $section .= "\n\n(ID_REF: {$item->id})";

        return $section;
    }

    /**
     * Build the master prompt with all sections + expected output format.
     */
    private function build_master_prompt($sections_text, $templates, $total_count) {
        $template_examples = [];
        foreach ($templates as $key => $fields) {
            $template_examples[] = "  \"{$key}\": " . json_encode($fields, JSON_UNESCAPED_UNICODE);
        }
        $template_json = implode(",\n", $template_examples);

        $prompt = <<<PROMPT
=== INSTRUCCIÓN PARA IA ===

Analiza TODAS las facturas a continuación y devuelve un ARRAY JSON.
Cada elemento del array corresponde a UNA factura.
No agregues texto adicional fuera del JSON.

CONTEXTO: Estas son facturas de una PyME argentina de indumentaria de cuero.
CLASIFICACIÓN:
- "service_bill": servicios (luz, internet, gas, agua, alquiler, etc.)
- "supplier_invoice": compra de insumos (cuero, espuma, cierres, forros, telas, etc.)

Los campos esperados para cada tipo son:
{$template_json}

=== FACTURAS A PROCESAR ({$total_count} total) ===

{$sections_text}

=== FORMATO DE SALIDA ===
Devuelve SOLO un JSON array:
[
  {
    "id_ref": 1,
    "tipo_documento": "service_bill|supplier_invoice|unknown",
    ...campos específicos según tipo...
  },
  {
    "id_ref": 2,
    ...
  }
]

Usa "id_ref" para identificar cada factura. Los valores deben coincidir con (ID_REF: n) en cada sección.
PROMPT;

        return $prompt;
    }

    /**
     * Get expected fields for an invoice type.
     */
    public function get_expected_fields($invoice_type, $service_type = '') {
        if ($invoice_type === 'supplier') {
            return [
                'id_ref'              => '(número de referencia)',
                'tipo_documento'      => 'supplier_invoice',
                'proveedor'           => 'Nombre del proveedor',
                'cuit_proveedor'      => 'XX-XXXXXXXX-X',
                'tipo_comprobante'    => 'Factura A|B|C',
                'punto_venta'         => 0,
                'numero_comprobante'  => 0,
                'fecha_emision'       => 'YYYY-MM-DD',
                'fecha_vencimiento'   => 'YYYY-MM-DD',
                'total'               => 0.00,
                'items' => [
                    [
                        'descripcion'     => 'Nombre del insumo',
                        'cantidad'        => 1,
                        'unidad'          => 'UNIDAD|METRO|KG|ROLLO|LITRO',
                        'precio_unitario' => 0.00,
                        'subtotal'        => 0.00,
                    ],
                ],
            ];
        }

        // Service bill
        $fields = [
            'id_ref'             => '(número de referencia)',
            'tipo_documento'     => 'service_bill',
            'proveedor'          => 'Nombre del proveedor',
            'cuit_proveedor'     => 'XX-XXXXXXXX-X',
            'tipo_comprobante'   => 'Factura A|B|C',
            'punto_venta'        => 0,
            'numero_comprobante' => 0,
            'fecha_emision'      => 'YYYY-MM-DD',
            'fecha_vencimiento'  => 'YYYY-MM-DD',
            'total'              => 0.00,
            'neto_gravado'       => 0.00,
            'iva_21'             => 0.00,
            'servicio'           => $service_type ?: 'luz|internet|gas|agua|alquiler|telefono|otro',
        ];

        // If electricity, add kWh fields
        if ($service_type === 'luz' || empty($service_type)) {
            $fields['es_factura_luz'] = false;
            $fields['consumo_kwh']    = null;
            $fields['periodo_facturado'] = '';
        }

        return $fields;
    }

    /**
     * Get expected fields for payment reconciliation.
     */
    public function get_payment_reconciliation_fields() {
        return [
            'tipo'          => 'conciliacion',
            'banco'         => 'Nombre del banco',
            'fecha_extracto' => 'YYYY-MM-DD',
            'movimientos' => [
                [
                    'fecha'           => 'YYYY-MM-DD',
                    'descripcion'     => 'Descripción del movimiento',
                    'monto'           => 0.00,
                    'tipo'            => 'DEBITO|CREDITO',
                    'proveedor'       => '(inferir proveedor si es posible)',
                    'comprobante_nro' => '(si aplica)',
                ],
            ],
        ];
    }

    /**
     * Process a batch JSON response from the AI.
     *
     * @param string $json_input  Raw JSON from user
     * @return array  Processing results
     */
    public function process_batch_json($json_input) {
        $data = json_decode($json_input, true);
        if (!$data) {
            // Try to extract JSON from markdown code blocks
            preg_match('/```(?:json)?\s*(\[.*?\])\s*```/s', $json_input, $matches);
            if (!empty($matches[1])) {
                $data = json_decode($matches[1], true);
            }
        }

        if (!$data || !is_array($data)) {
            return [
                'ok'      => false,
                'error'   => 'JSON inválido. Debe ser un array de objetos.',
                'parsed'  => 0,
                'results' => [],
            ];
        }

        $processor = new Koux_Invoice_Processor();
        $payment_manager = new Koux_Payment_Manager();
        $results = [];
        $errors = [];

        global $wpdb;
        $queue_table = $wpdb->prefix . 'koux_invoice_queue';

        foreach ($data as $idx => $entry) {
            $id_ref = $entry['id_ref'] ?? ($idx + 1);
            $tipo = $entry['tipo_documento'] ?? 'unknown';

            try {
                // Validate required fields
                $this->validate_entry($entry);

                // Process through business rules (same as automated pipeline)
                $process_result = $processor->process($entry);

                // Create payment order
                $payment_id = $payment_manager->create_from_invoice($entry, $process_result);

                // Update queue item if we can find it by id_ref
                $queue_id = $this->find_queue_by_ref($id_ref);
                if ($queue_id) {
                    $wpdb->update(
                        $queue_table,
                        [
                            'status'                => 'done',
                            'invoice_type'          => $tipo,
                            'deepseek_response'     => json_encode($entry, JSON_UNESCAPED_UNICODE),
                            'django_comprobante_id' => $process_result['comprobante_id'] ?? null,
                            'payment_order_id'      => $payment_id,
                            'processed_at'          => current_time('mysql'),
                        ],
                        ['id' => $queue_id]
                    );
                }

                $results[] = [
                    'id_ref'          => $id_ref,
                    'tipo'            => $tipo,
                    'ok'              => true,
                    'comprobante_id'  => $process_result['comprobante_id'],
                    'payment_id'      => $payment_id,
                    'insumos'         => $process_result['insumo_ids'],
                ];
            } catch (\Exception $e) {
                $errors[] = [
                    'id_ref' => $id_ref,
                    'error'  => $e->getMessage(),
                ];

                // Update queue as error
                $queue_id = $this->find_queue_by_ref($id_ref);
                if ($queue_id) {
                    $wpdb->update(
                        $queue_table,
                        [
                            'status'         => 'error',
                            'error_message'  => $e->getMessage(),
                        ],
                        ['id' => $queue_id]
                    );
                }
            }
        }

        return [
            'ok'      => empty($errors),
            'parsed'  => count($results),
            'errors'  => count($errors),
            'results' => $results,
            'error_details' => $errors,
        ];
    }

    /**
     * Validate an entry has required fields.
     */
    private function validate_entry($entry) {
        $tipo = $entry['tipo_documento'] ?? '';

        if (empty($tipo)) {
            throw new \Exception('Campo "tipo_documento" requerido.');
        }

        if (empty($entry['proveedor'])) {
            throw new \Exception('Campo "proveedor" requerido.');
        }

        if (!isset($entry['total']) || floatval($entry['total']) <= 0) {
            throw new \Exception('Campo "total" debe ser mayor a 0.');
        }

        if ($tipo === 'supplier_invoice') {
            if (empty($entry['items']) || !is_array($entry['items'])) {
                throw new \Exception('Factura de proveedor requiere campo "items" (array).');
            }
        }

        return true;
    }

    /**
     * Find a queue item by its ID reference.
     */
    private function find_queue_by_ref($id_ref) {
        global $wpdb;
        $table = $wpdb->prefix . 'koux_invoice_queue';

        // id_ref could be the queue DB id
        if (is_numeric($id_ref)) {
            $item = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE id = %d AND status IN ('pending', 'processing')",
                intval($id_ref)
            ));
            if ($item) {
                return (int) $item;
            }
        }

        return null;
    }

    /**
     * Get the automation rule matched to a queue item.
     */
    private function get_rule_for_item($item) {
        if (!empty($item->matched_rule_id)) {
            global $wpdb;
            $table = $wpdb->prefix . 'koux_email_rules';
            return $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table} WHERE id = %d",
                $item->matched_rule_id
            ));
        }
        return null;
    }
}
