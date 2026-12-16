<?php
/**
 * Koux IMAP Email Client — Multi-account IMAP handler.
 *
 * Supports multiple IMAP accounts stored in wp_koux_imap_accounts table.
 * Each account can have its own host, port, credentials, and folder.
 *
 * @package KouxFlexible_WC_Integration
 */

if (!defined('ABSPATH')) {
    exit;
}

class Koux_IMAP_Email {

    const IMAP_TIMEOUT = 30;

    /** @var resource|null */
    private $conn = null;

    /** @var string */
    private $last_error = '';

    /**
     * Decrypt a value encrypted with AUTH_KEY/AUTH_SALT.
     */
    private function decrypt($encrypted) {
        if (empty($encrypted)) {
            return '';
        }
        $key = defined('AUTH_KEY') ? AUTH_KEY : 'koux-fallback-key';
        $salt = defined('AUTH_SALT') ? AUTH_SALT : 'koux-fallback-salt';
        $decoded = base64_decode($encrypted);
        if ($decoded === false) {
            return $encrypted; // not encrypted, return as-is
        }
        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv = substr($decoded, 0, $iv_length);
        $data = substr($decoded, $iv_length);
        $decrypted = @openssl_decrypt($data, 'aes-256-cbc', $key . $salt, 0, $iv);
        return $decrypted !== false ? $decrypted : $encrypted;
    }

    /**
     * Encrypt a value using AUTH_KEY/AUTH_SALT.
     */
    public static function encrypt($plaintext) {
        if (empty($plaintext)) {
            return '';
        }
        $key = defined('AUTH_KEY') ? AUTH_KEY : 'koux-fallback-key';
        $salt = defined('AUTH_SALT') ? AUTH_SALT : 'koux-fallback-salt';
        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv = openssl_random_pseudo_bytes($iv_length);
        $encrypted = openssl_encrypt($plaintext, 'aes-256-cbc', $key . $salt, 0, $iv);
        return base64_encode($iv . $encrypted);
    }

    /**
     * Get all active IMAP accounts from the database.
     *
     * @return array
     */
    public function get_all_accounts() {
        global $wpdb;
        $table = $wpdb->prefix . 'koux_imap_accounts';
        return $wpdb->get_results(
            "SELECT * FROM {$table} WHERE is_active = 1 ORDER BY name ASC"
        );
    }

    /**
     * Update last_connected_at for an account.
     */
    public function update_account_connected($account_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'koux_imap_accounts';
        $wpdb->update(
            $table,
            ['last_connected_at' => current_time('mysql'), 'last_error' => ''],
            ['id' => $account_id]
        );
    }

    /**
     * Update last_error for an account.
     */
    public function update_account_error($account_id, $error) {
        global $wpdb;
        $table = $wpdb->prefix . 'koux_imap_accounts';
        $wpdb->update(
            $table,
            ['last_error' => mb_substr($error, 0, 500)],
            ['id' => $account_id]
        );
    }

    /**
     * Connect to an IMAP account.
     *
     * @param object $account  Row from wp_koux_imap_accounts
     * @return bool
     */
    public function connect($account) {
        $mailbox = '{' . $account->host . ':' . $account->port . $account->flags . '}' . $account->folder;
        $password = $this->decrypt($account->password_encrypted);

        // Set IMAP timeouts
        imap_timeout(IMAP_OPENTIMEOUT, self::IMAP_TIMEOUT);
        imap_timeout(IMAP_READTIMEOUT, self::IMAP_TIMEOUT);
        imap_timeout(IMAP_CLOSETIMEOUT, self::IMAP_TIMEOUT);

        $this->conn = @imap_open($mailbox, $account->username, $password, 0, 3);

        if ($this->conn === false) {
            $this->last_error = imap_last_error();
            return false;
        }

        $this->update_account_connected($account->id);
        return true;
    }

    /**
     * Search for unseen messages.
     *
     * @param string $since_date  Optional: only search messages after this date
     * @return array  Array of message numbers, or empty array
     */
    public function search_unseen($since_date = null) {
        if (!$this->conn) {
            return [];
        }

        $criteria = 'UNSEEN';
        if ($since_date) {
            $criteria .= ' SINCE ' . date('d-M-Y', strtotime($since_date));
        }

        $result = @imap_search($this->conn, $criteria, SE_UID);
        return is_array($result) ? $result : [];
    }

    /**
     * Fetch attachments from a message.
     *
     * @param int $uid  Message UID
     * @return array  Array of [filename, tmp_path, mime_type, size]
     */
    public function fetch_attachments($uid) {
        if (!$this->conn) {
            return [];
        }

        $structure = @imap_fetchstructure($this->conn, $uid, FT_UID);
        if (!$structure) {
            return [];
        }

        $attachments = [];

        if (!empty($structure->parts)) {
            foreach ($structure->parts as $part_num => $part) {
                $attachment = $this->process_part($part, $uid, $part_num + 1);
                if ($attachment) {
                    $attachments[] = $attachment;
                }
            }
        } else {
            // Single-part message (the body itself could be the attachment)
            $attachment = $this->process_part($structure, $uid, 1);
            if ($attachment) {
                $attachments[] = $attachment;
            }
        }

        return $attachments;
    }

    /**
     * Process a single MIME part, looking for PDF/image attachments.
     */
    private function process_part($part, $uid, $part_num) {
        $allowed_mimes = [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/webp',
        ];

        // Check if this part has a filename (is an attachment)
        $filename = '';
        if (!empty($part->dparameters)) {
            foreach ($part->dparameters as $dp) {
                if (strtolower($dp->attribute) === 'filename') {
                    $filename = $dp->value;
                    break;
                }
            }
        }
        if (empty($filename) && !empty($part->parameters)) {
            foreach ($part->parameters as $p) {
                if (strtolower($p->attribute) === 'name') {
                    $filename = $p->value;
                    break;
                }
            }
        }

        if (empty($filename)) {
            return null;
        }

        $mime_type = $this->get_part_mime_type($part);

        // Only process PDFs and images
        $allowed = false;
        foreach ($allowed_mimes as $mime) {
            if (stripos($mime_type, $mime) !== false) {
                $allowed = true;
                break;
            }
        }
        // Also check file extension as fallback
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'])) {
            $allowed = true;
        }

        if (!$allowed) {
            return null;
        }

        // Download to temp
        $tmp_path = wp_tempnam($filename);
        $body = @imap_fetchbody($this->conn, $uid, $part_num, FT_UID);

        if ($body === false) {
            return null;
        }

        // Decode if necessary
        $encoding = intval($part->encoding ?? 0);
        $decoded = $this->decode_content($body, $encoding);

        file_put_contents($tmp_path, $decoded);

        return [
            'filename'  => $filename,
            'tmp_path'  => $tmp_path,
            'mime_type' => $mime_type,
            'size'      => filesize($tmp_path),
        ];
    }

    /**
     * Get MIME type from a MIME part.
     */
    private function get_part_mime_type($part) {
        $primary = intval($part->type ?? 0);
        $subtype = strtolower($part->subtype ?? '');

        $types = [
            0 => 'text',
            1 => 'multipart',
            2 => 'message',
            3 => 'application',
            4 => 'image',
            5 => 'audio',
            6 => 'video',
            7 => 'other',
        ];

        $type_str = $types[$primary] ?? 'application';
        return $type_str . '/' . $subtype;
    }

    /**
     * Decode MIME content based on encoding type.
     */
    private function decode_content($content, $encoding) {
        switch ($encoding) {
            case 3: // BASE64
                return base64_decode($content);
            case 4: // QUOTED-PRINTABLE
                return quoted_printable_decode($content);
            default:
                return $content;
        }
    }

    /**
     * Get sender info from a message.
     *
     * @param int $uid  Message UID
     * @return array  [email, domain, name]
     */
    public function get_sender_info($uid) {
        if (!$this->conn) {
            return ['email' => '', 'domain' => '', 'name' => ''];
        }

        $header = @imap_headerinfo($this->conn, imap_msgno($this->conn, $uid));
        if (!$header || empty($header->from)) {
            return ['email' => '', 'domain' => '', 'name' => ''];
        }

        $from = $header->from[0];
        $email = strtolower(($from->mailbox ?? '') . '@' . ($from->host ?? ''));
        $domain = strtolower($from->host ?? '');

        return [
            'email'  => $email,
            'domain' => $domain,
            'name'   => $from->personal ?? '',
        ];
    }

    /**
     * Get subject from a message.
     */
    public function get_subject($uid) {
        if (!$this->conn) {
            return '';
        }
        $header = @imap_headerinfo($this->conn, imap_msgno($this->conn, $uid));
        $subject = '';
        if ($header && !empty($header->subject)) {
            $subject = @imap_utf8($header->subject);
        }
        return mb_substr($subject ?: '', 0, 500);
    }

    /**
     * Get date from a message.
     */
    public function get_date($uid) {
        if (!$this->conn) {
            return current_time('mysql');
        }
        $header = @imap_headerinfo($this->conn, imap_msgno($this->conn, $uid));
        if ($header && !empty($header->udate)) {
            return date('Y-m-d H:i:s', $header->udate);
        }
        return current_time('mysql');
    }

    /**
     * Find an automation rule matching the given domain.
     *
     * @param string $domain
     * @return object|null
     */
    public function find_matching_rule($domain) {
        global $wpdb;
        $table = $wpdb->prefix . 'koux_email_rules';

        // Try exact domain match first
        $rule = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE is_active = 1 AND email_domain = %s
             ORDER BY priority ASC
             LIMIT 1",
            $domain
        ));

        if ($rule) {
            return $rule;
        }

        // Try base domain (e.g., "edesur.com.ar" matches "edesur")
        $base = $this->extract_base_domain($domain);
        if ($base && $base !== $domain) {
            $rule = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE is_active = 1 AND email_domain = %s
                 ORDER BY priority ASC
                 LIMIT 1",
                $base
            ));
        }

        return $rule;
    }

    /**
     * Extract base domain from a full domain.
     * e.g., "facturas.edesur.com.ar" -> "edesur.com.ar"
     */
    private function extract_base_domain($domain) {
        $parts = explode('.', $domain);
        $count = count($parts);
        if ($count >= 3) {
            // Keep the last 2 parts for .com.ar etc, or last 3 if 3+ parts
            // e.g., "sub.edesur.com.ar" -> "edesur.com.ar"
            if ($count >= 4) {
                return implode('.', array_slice($parts, -3));
            }
            return implode('.', array_slice($parts, -2));
        }
        return $domain;
    }

    /**
     * Process an entire account: connect, fetch unseen, return structured data.
     *
     * @param object $account
     * @return array  Array of email data arrays
     */
    public function process_account($account) {
        if (!$this->connect($account)) {
            return [];
        }

        $uids = $this->search_unseen($account->process_from_date ?? null);
        if (empty($uids)) {
            $this->disconnect();
            return [];
        }

        $results = [];
        foreach ($uids as $uid) {
            $sender = $this->get_sender_info($uid);
            $domain = $sender['domain'];
            $rule = $this->find_matching_rule($domain);

            $attachments = $this->fetch_attachments($uid);

            $results[] = [
                'uid'         => $uid,
                'msg_num'     => imap_msgno($this->conn, $uid),
                'from'        => $sender,
                'subject'     => $this->get_subject($uid),
                'date'        => $this->get_date($uid),
                'attachments' => $attachments,
                'matched_rule' => $rule,
            ];
        }

        $this->disconnect();
        return $results;
    }

    /**
     * Mark a message as seen.
     */
    public function mark_seen($uid) {
        if (!$this->conn) {
            return;
        }
        @imap_setflag_full($this->conn, $uid, '\\Seen', ST_UID);
    }

    /**
     * Move a message to a different folder.
     */
    public function move_to_folder($uid, $folder) {
        if (!$this->conn || empty($folder)) {
            return;
        }
        @imap_mail_move($this->conn, $uid, $folder, CP_UID);
    }

    /**
     * Disconnect from IMAP.
     */
    public function disconnect() {
        if ($this->conn) {
            @imap_close($this->conn, CL_EXPUNGE);
            $this->conn = null;
        }
    }

    /**
     * Get the last error message.
     */
    public function get_last_error() {
        return $this->last_error;
    }

    /**
     * Browse recent emails from an IMAP account (for UI display).
     *
     * Unlike process_account(), this returns ALL recent messages (seen + unseen)
     * so the user can browse them and decide what to do.
     *
     * @param object $account  Row from wp_koux_imap_accounts
     * @param int    $limit    Max messages to fetch (default 30)
     * @return array  Array of email summary data
     */
    public function browse_recent($account, $limit = 30) {
        if (!$this->connect($account)) {
            return [];
        }

        $result = [];

        // Get total message count in the folder
        $check = @imap_check($this->conn);
        if (!$check || $check->Nmsgs < 1) {
            $this->disconnect();
            return [];
        }

        $total = $check->Nmsgs;
        $start = max(1, $total - $limit + 1);

        // Fetch overview of recent messages
        $overview = @imap_fetch_overview($this->conn, "{$start}:{$total}", 0);
        if (!$overview || !is_array($overview)) {
            $this->disconnect();
            return [];
        }

        // Process in reverse (newest first)
        $overview = array_reverse($overview);

        foreach ($overview as $msg) {
            $email = '';
            $domain = '';
            $from_name = '';

            // Parse from address
            if (!empty($msg->from)) {
                if (preg_match('/<([^>]+)>/', $msg->from, $m)) {
                    $email = strtolower(trim($m[1]));
                    $from_name = trim(str_replace('<' . $m[1] . '>', '', $msg->from));
                } else {
                    $email = strtolower(trim($msg->from));
                }
                $parts = explode('@', $email);
                if (count($parts) === 2) {
                    $domain = $parts[1];
                }
            }

            // Find matching automation rule
            $rule = null;
            if (!empty($domain)) {
                $rule = $this->find_matching_rule($domain);
            }

            $result[] = [
                'uid'         => $msg->uid ?? 0,
                'msg_num'     => $msg->msgno ?? 0,
                'from'        => [
                    'email'  => $email,
                    'domain' => $domain,
                    'name'   => $from_name,
                ],
                'subject'     => !empty($msg->subject) ? @imap_utf8($msg->subject) : '(sin asunto)',
                'date'        => !empty($msg->udate) ? date('Y-m-d H:i:s', $msg->udate) : '',
                'seen'        => !empty($msg->seen),
                'flagged'     => !empty($msg->flagged),
                'size'        => intval($msg->size ?? 0),
                'matched_rule' => $rule,
            ];
        }

        $this->disconnect();
        return $result;
    }
}
