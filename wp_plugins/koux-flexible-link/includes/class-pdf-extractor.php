<?php
/**
 * Koux PDF Text Extractor — Local PDF text extraction (no external API).
 *
 * Extracts text from PDFs using a bundled pure-PHP parser (Smalot PdfParser).
 * Falls back to raw PDF text extraction if the library is not available.
 * Does NOT use OCR — works only with text-based PDFs (AFIP/ARCA invoices).
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_PDF_Extractor {

    /**
     * Maximum file size to process (25MB).
     */
    const MAX_FILE_SIZE = 26214400;

    /**
     * Extract text from a PDF file.
     *
     * @param string $file_path  Absolute path to the PDF file
     * @return string  Extracted text, or empty string on failure
     * @throws \Exception
     */
    public function extract_text($file_path) {
        if (!file_exists($file_path)) {
            throw new \Exception('Archivo PDF no encontrado: ' . $file_path);
        }

        if (filesize($file_path) > self::MAX_FILE_SIZE) {
            throw new \Exception('PDF demasiado grande (>25MB): ' . $file_path);
        }

        // Strategy 1: Use bundled Smalot PdfParser
        if ($this->has_smalot_parser()) {
            try {
                return $this->extract_with_smalot($file_path);
            } catch (\Exception $e) {
                error_log('KouX PDF: Smalot parser falló, usando fallback raw: ' . $e->getMessage());
            }
        }

        // Strategy 2: Raw PDF text extraction (fallback)
        return $this->extract_raw_pdf_text($file_path);
    }

    /**
     * Check if the bundled Smalot PdfParser is available.
     *
     * @return bool
     */
    private function has_smalot_parser() {
        $paths = [
            __DIR__ . '/lib/pdfparser/autoload.php',
            __DIR__ . '/../lib/pdfparser/autoload.php',
            __DIR__ . '/../../lib/pdfparser/autoload.php',
        ];

        foreach ($paths as $path) {
            if (file_exists($path)) {
                require_once $path;
                return class_exists('\\Smalot\\PdfParser\\Parser');
            }
        }

        return false;
    }

    /**
     * Extract text using Smalot PdfParser.
     *
     * @param string $file_path
     * @return string
     */
    private function extract_with_smalot($file_path) {
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($file_path);
        $text = $pdf->getText();
        return $this->normalize_text($text);
    }

    /**
     * Raw PDF text extraction — works with text-based PDFs.
     *
     * Parses the raw PDF content looking for text operators (Tj, TJ, Td).
     * This works well with AFIP/ARCA generated invoices.
     *
     * @param string $file_path
     * @return string
     */
    private function extract_raw_pdf_text($file_path) {
        $content = file_get_contents($file_path);
        if ($content === false) {
            throw new \Exception('No se pudo leer el archivo PDF');
        }

        // Try to decompress FlateDecode streams
        $content = $this->inflate_flatestreams($content);

        // Extract text between parentheses followed by Tj operator
        $text_parts = [];
        preg_match_all('/\(([^)]*)\)\s*Tj/', $content, $tj_matches);
        if (!empty($tj_matches[1])) {
            $text_parts = array_merge($text_parts, $tj_matches[1]);
        }

        // Extract text from TJ arrays: [(text) num (text) num ...] TJ
        preg_match_all('/\[([^\]]*)\]\s*TJ/', $content, $tj_array_matches);
        if (!empty($tj_array_matches[1])) {
            foreach ($tj_array_matches[1] as $tj_entry) {
                preg_match_all('/\(([^)]*)\)/', $tj_entry, $parts);
                if (!empty($parts[1])) {
                    $text_parts = array_merge($text_parts, $parts[1]);
                }
            }
        }

        // Also try to extract any text between parentheses (broader match)
        if (empty($text_parts)) {
            preg_match_all('/\(([^)]{2,})\)/', $content, $paren_matches);
            if (!empty($paren_matches[1])) {
                $text_parts = array_merge($text_parts, $paren_matches[1]);
            }
        }

        $text = implode("\n", $text_parts);

        // Clean up PDF escape sequences
        $text = $this->clean_pdf_escapes($text);

        return $this->normalize_text($text);
    }

    /**
     * Decompress FlateDecode streams in raw PDF content.
     *
     * @param string $pdf_content
     * @return string
     */
    private function inflate_flatestreams($pdf_content) {
        // Try to find and decompress FlateDecode streams
        $result = $pdf_content;

        // Match stream...endstream blocks with FlateDecode filter
        preg_match_all(
            '/stream\s*([\x00-\xFF]+?)\s*endstream/',
            $pdf_content,
            $stream_matches
        );

        if (!empty($stream_matches[1])) {
            foreach ($stream_matches[1] as $stream_data) {
                $decompressed = @gzuncompress(trim($stream_data));
                if ($decompressed !== false) {
                    $result .= "\n" . $decompressed;
                }
            }
        }

        return $result;
    }

    /**
     * Clean PDF escape sequences from extracted text.
     *
     * @param string $text
     * @return string
     */
    private function clean_pdf_escapes($text) {
        // Replace PDF escape sequences
        $replacements = [
            '\\n'   => "\n",
            '\\r'   => "\r",
            '\\t'   => "\t",
            '\\('   => '(',
            '\\)'   => ')',
            '\\\\'  => '\\',
            '\\( '  => '(',
            ' \\)'  => ')',
        ];
        $text = str_replace(array_keys($replacements), array_values($replacements), $text);

        // Remove remaining backslash escapes that aren't standard
        $text = preg_replace('/\\([^nrt()\\\\])/', '$1', $text);

        return $text;
    }

    /**
     * Normalize extracted text: remove excessive whitespace, control chars.
     *
     * @param string $text
     * @return string
     */
    private function normalize_text($text) {
        // Remove null bytes and control characters (except newlines, tabs)
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        // Normalize line endings
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Collapse multiple spaces (but keep intentional indentation)
        $text = preg_replace('/[ \t]+/', ' ', $text);

        // Collapse multiple blank lines
        $text = preg_replace("/\n{3,}/", "\n\n", $text);

        // Remove leading/trailing whitespace per line
        $lines = explode("\n", $text);
        $lines = array_map('trim', $lines);
        $text = implode("\n", $lines);

        return trim($text);
    }

    /**
     * Check if a PDF is scanned (image-based, no extractable text).
     *
     * @param string $extracted_text  The text extracted so far
     * @param string $file_path       Original file path
     * @return bool
     */
    public function is_scanned_pdf($extracted_text, $file_path) {
        $file_size = filesize($file_path);
        $text_length = strlen(trim($extracted_text));

        // PDFs larger than 50KB with less than 100 chars of text are likely scanned
        if ($file_size > 50000 && $text_length < 100) {
            return true;
        }

        // PDFs larger than 200KB with less than 20 chars of text
        if ($file_size > 200000 && $text_length < 20) {
            return true;
        }

        return false;
    }
}
