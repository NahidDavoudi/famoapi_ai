<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

/**
 * Defense-in-depth PII sanitizer for all /api/v1/mcp/* JSON payloads.
 *
 * Policy (approved for v1):
 * - Student IDs and full names MAY be returned to help the admin analyze trends.
 * - Phone numbers, national IDs, parent contacts, chat IDs, emails, usernames,
 *   passwords/hashes, tokens, secrets, IP addresses, SMS receptors/texts, and
 *   message bodies MUST NEVER be exposed.
 * - Teacher comments are preserved for qualitative analysis, while embedded
 *   phone numbers, national IDs, emails, and IPv4 addresses are masked.
 */
final class McpPiiSanitizer
{
    /** @var array<string, true> Lowercased exact keys always dropped from MCP payloads */
    private const BLOCKED_KEYS = [
        'phone'                => true,
        'student_phone'        => true,
        'parent_phone'         => true,
        'primary_parent_phone' => true,
        'mobile'               => true,
        'receptor'             => true,
        'national_id'          => true,
        'nationalid'           => true,
        'chat_id'              => true,
        'telegram_id'          => true,
        'email'                => true,
        'username'             => true,
        'password'             => true,
        'password_hash'        => true,
        'current_password'     => true,
        'new_password'         => true,
        'initial_password'     => true,
        'generated_password'   => true,
        'temporary_password'   => true,
        'token'                => true,
        'token_hash'           => true,
        'qr_token'             => true,
        'challenge_token'      => true,
        'secret'               => true,
        'totp_secret'          => true,
        'recovery_code'        => true,
        'recovery_codes'       => true,
        'otp'                  => true,
        'ip_address'           => true,
        'client_ip'            => true,
        'provider_msg_id'      => true,
        'reference'            => true,
        'sms_text'             => true,
        'body'                 => true,
        'text'                 => true,
        'raw_answers_json'     => true,
        'answer_key_json'      => true,
        'answer_key_snapshot_json' => true,
    ];

    /** @var array<string, true> Free-text keys that are kept but regex-scrubbed */
    private const SCRUBBED_TEXT_KEYS = [
        'teacher_comment'   => true,
        'summary'           => true,
        'description'       => true,
        'reason'            => true,
        'note'              => true,
        'adjustment_reason' => true,
        'error'             => true,
    ];

    /** @var array<string, string> Persian/Arabic digit translation map */
    private const DIGIT_MAP = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    /**
     * Recursively drop blocked PII keys and scrub free-text values.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function sanitize(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $isList = array_is_list($data);
        if ($isList) {
            return array_map(static fn (mixed $item): mixed => self::sanitize($item), $data);
        }

        $clean = [];
        foreach ($data as $key => $value) {
            $keyStr = (string) $key;
            $lowerKey = strtolower($keyStr);

            if (isset(self::BLOCKED_KEYS[$lowerKey])) {
                continue;
            }

            if ($lowerKey === 'details' && is_array($value)) {
                $clean[$keyStr] = self::sanitizeActivityDetails($value);
                continue;
            }

            if (isset(self::SCRUBBED_TEXT_KEYS[$lowerKey]) && is_string($value)) {
                $clean[$keyStr] = self::scrubFreeText($value);
                continue;
            }

            $clean[$keyStr] = is_array($value) ? self::sanitize($value) : $value;
        }

        return $clean;
    }

    /**
     * Scrub phone numbers, national IDs, emails, and IPv4 addresses inside free text.
     */
    public static function scrubFreeText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $normalized = strtr($text, self::DIGIT_MAP);

        // Email addresses
        $normalized = (string) preg_replace(
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u',
            '[EMAIL]',
            $normalized
        );

        // Iranian mobile numbers (+989..., 00989..., 09..., 9xxxxxxxxx with optional spaces/dashes)
        $normalized = (string) preg_replace(
            '/(?<!\d)(?:\+98|0098|0)?[\s\-]?9\d{2}[\s\-]?\d{3}[\s\-]?\d{4}(?!\d)/u',
            '[PHONE]',
            $normalized
        );

        // Iranian landline numbers with area code (021-..., 031..., etc., 10-11 digits starting with 0)
        $normalized = (string) preg_replace(
            '/(?<!\d)0[1-8]\d[\s\-]?\d{7,8}(?!\d)/u',
            '[PHONE]',
            $normalized
        );

        // IPv4 addresses
        $normalized = (string) preg_replace(
            '/(?<!\d)(?:\d{1,3}\.){3}\d{1,3}(?!\d)/u',
            '[IP]',
            $normalized
        );

        // Standalone 10-digit numbers (likely Iranian national IDs inside free text)
        $normalized = (string) preg_replace(
            '/(?<!\d)\d{10}(?!\d)/u',
            '[ID]',
            $normalized
        );

        return $normalized;
    }

    /**
     * Redact sensitive keys inside staff_activity_logs.details JSON.
     * Note: ActivityLog::sanitizePayload() does not strip phone/national_id.
     *
     * @param array<string, mixed>|null $details
     * @return array<string, mixed>|null
     */
    public static function sanitizeActivityDetails(?array $details): ?array
    {
        if ($details === null) {
            return null;
        }

        $clean = [];
        foreach ($details as $key => $value) {
            $keyStr = (string) $key;
            $lowerKey = strtolower($keyStr);

            if (isset(self::BLOCKED_KEYS[$lowerKey])) {
                $clean[$keyStr] = '[REDACTED]';
                continue;
            }

            if (is_array($value)) {
                $clean[$keyStr] = self::sanitizeActivityDetails($value);
                continue;
            }

            if (is_string($value)) {
                $clean[$keyStr] = self::scrubFreeText($value);
                continue;
            }

            $clean[$keyStr] = $value;
        }

        return $clean;
    }
}
