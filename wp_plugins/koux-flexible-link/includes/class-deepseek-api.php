<?php
/**
 * Koux DeepSeek API Client — Text-only invoice analysis.
 *
 * Sends extracted PDF text to DeepSeek API for structured JSON extraction.
 * Only text is sent (no images), minimizing token usage.
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_DeepSeek_API {

    const API_URL = 'https://api.deepseek.com/v1/chat/completions';
    const MODEL = 'deepseek-chat';
    const TIMEOUT = 30;
    const MAX_RETRIES = 2;

    /**
     * Analyze extracted invoice text via DeepSeek API.
     *
     * @param string   $invoice_text     Plain text extracted from PDF
     * @param object|null $preassigned_rule  Optional automation rule
     * @return array  Structured JSON from DeepSeek
     * @throws \Exception
     */
    public function analyze_text($invoice_text, $preassigned_rule = null) {
        $api_key = $this->get_api_key();
        if (empty($api_key)) {
            throw new \Exception('DeepSeek API Key no configurada. Configúrala en WooCommerce → Koux Flexible Sync → Facturas.');
        }

        $clean_text = $this->prepare_text($invoice_text);
        $system_prompt = $this->build_system_prompt($preassigned_rule);

        $messages = [
            ['role' => 'system', 'content' => $system_prompt],
            ['role' => 'user', 'content' => "Texto de la factura:\n\n" . $clean_text],
        ];

        $body = json_encode([
            'model'       => self::MODEL,
            'messages'    => $messages,
            'temperature' => 0.1,
            'max_tokens'  => 2000,
            'response_format' => ['type' => 'json_object'],
        ], JSON_UNESCAPED_UNICODE);

        $last_error = null;
        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            if ($attempt > 0) {
                // Exponential backoff
                sleep(pow(2, $attempt));
            }

            $response = wp_remote_post(self::API_URL, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $api_key,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => $body,
                'timeout' => self::TIMEOUT,
            ]);

            if (is_wp_error($response)) {
                $last_error = 'Error de conexión: ' . $response->get_error_message();
                continue;
            }

            $status = wp_remote_retrieve_response_code($response);
            $resp_body = wp_remote_retrieve_body($response);

            if ($status === 429) {
                $last_error = 'Rate limit excedido. Reintentando...';
                continue;
            }

            if ($status !== 200) {
                $last_error = "DeepSeek API HTTP {$status}: " . mb_substr($resp_body, 0, 300);
                continue;
            }

            // Parse DeepSeek response
            $result = json_decode($resp_body, true);
            if (!$result || empty($result['choices'][0]['message']['content'])) {
                $last_error = 'Respuesta vacía o inválida de DeepSeek';
                continue;
            }

            $content = $result['choices'][0]['message']['content'];
            $data = json_decode($content, true);

            if (!$data) {
                $last_error = 'DeepSeek devolvió JSON inválido: ' . mb_substr($content, 0, 200);
                continue;
            }

            // Apply pre-assigned rule overrides
            if ($preassigned_rule && $preassigned_rule->invoice_type !== 'auto') {
                $data['tipo_documento'] = $preassigned_rule->invoice_type;
                if (!empty($preassigned_rule->service_type)) {
                    $data['service_type'] = $preassigned_rule->service_type;
                }
            }

            // Validate required fields
            $data = $this->validate_result($data);

            return $data;
        }

        throw new \Exception('DeepSeek API: ' . ($last_error ?? 'Error desconocido'));
    }

    /**
     * Prepare text for DeepSeek: truncate to avoid token limits.
     *
     * @param string $text
     * @return string
     */
    private function prepare_text($text) {
        // Remove excessive whitespace
        $text = preg_replace('/\s+/', ' ', $text);
        $text = trim($text);

        // Truncate to approximately 8000 chars (safe for ~2000 tokens)
        if (mb_strlen($text) > 8000) {
            $text = mb_substr($text, 0, 8000) . "\n[... texto truncado por longitud ...]";
        }

        return $text;
    }

    /**
     * Build the system prompt for DeepSeek.
     *
     * @param object|null $rule  Optional pre-assigned rule
     * @return string
     */
    private function build_system_prompt($rule = null) {
        $rule_context = '';
        if ($rule && $rule->invoice_type !== 'auto') {
            $rule_context = "NOTA: Basado en el remitente, esta factura es del tipo \"{$rule->invoice_type}\"";
            if (!empty($rule->service_type)) {
                $rule_context .= " (servicio: {$rule->service_type}).";
            }
            $rule_context .= "\n\n";
        }

        return $rule_context . <<<'PROMPT'
Eres un extractor de datos de facturas argentinas en formato JSON.
Recibirás el TEXTO EXTRAÍDO de un PDF de factura.
Devuelve SOLO un JSON válido, sin texto adicional.

CLASIFICACIÓN:
- "service_bill": factura de servicios (luz, agua, internet, gas, teléfono, expensas, alquiler)
- "supplier_invoice": factura de compra de insumos/productos/materiales
- "unknown": no se puede determinar

REGLAS CRÍTICAS:
1. Si el texto contiene "EDESUR", "EDENOR", "EPEC", "kWh", "consumo", "medidor" → service_bill + extraer kWh
2. Si el texto contiene "rollo", "cuero", "insumo", "espuma", "cierre", "tela" → supplier_invoice con items

Para service_bill:
{"tipo_documento":"service_bill","proveedor":"","cuit_proveedor":"","tipo_comprobante":"","punto_venta":0,"numero_comprobante":0,"fecha_emision":"YYYY-MM-DD","fecha_vencimiento":"YYYY-MM-DD","total":0,"neto_gravado":0,"iva_21":0,"percepciones_iibb":0,"es_factura_luz":false,"consumo_kwh":null,"periodo_facturado":""}

Para supplier_invoice:
{"tipo_documento":"supplier_invoice","proveedor":"","cuit_proveedor":"","tipo_comprobante":"","punto_venta":0,"numero_comprobante":0,"fecha_emision":"YYYY-MM-DD","fecha_vencimiento":"YYYY-MM-DD","total":0,"items":[{"descripcion":"","cantidad":1,"unidad":"UNIDAD","precio_unitario":0,"subtotal":0}],"es_insumo_produccion":true}

Para unknown:
{"tipo_documento":"unknown","error":""}
PROMPT;
    }

    /**
     * Get the DeepSeek API key from plugin options.
     *
     * @return string
     */
    private function get_api_key() {
        // Try from the main plugin options first
        if (class_exists('KouxFlexible_WC_Integration')) {
            $opts = get_option('koux_wc_sync_options', []);
            if (!empty($opts['deepseek_api_key'])) {
                return $opts['deepseek_api_key'];
            }
        }

        // Fallback to constant
        if (defined('KOUX_DEEPSEEK_API_KEY')) {
            return KOUX_DEEPSEEK_API_KEY;
        }

        return '';
    }

    /**
     * Validate and normalize the DeepSeek result.
     *
     * @param array $data
     * @return array
     */
    private function validate_result($data) {
        // Ensure required fields exist
        $defaults = [
            'tipo_documento'   => 'unknown',
            'proveedor'        => '',
            'cuit_proveedor'   => '',
            'tipo_comprobante' => '',
            'punto_venta'      => 0,
            'numero_comprobante' => 0,
            'fecha_emision'    => '',
            'fecha_vencimiento' => '',
            'total'            => 0,
            'neto_gravado'     => 0,
            'iva_21'           => 0,
            'percepciones_iibb' => 0,
        ];

        $data = array_merge($defaults, $data);

        // Numeric fields
        $data['total'] = floatval($data['total']);
        $data['neto_gravado'] = floatval($data['neto_gravado']);
        $data['punto_venta'] = intval($data['punto_venta']);
        $data['numero_comprobante'] = intval($data['numero_comprobante']);

        return $data;
    }
}
