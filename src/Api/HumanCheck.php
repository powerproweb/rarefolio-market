<?php
declare(strict_types=1);

namespace RareFolio\Api;

use RareFolio\Config;

/**
 * Bot checks for public forms: honeypot, slider-to-100, hCaptcha.
 *
 * Honeypot and slider fail closed. hCaptcha fails closed on a definite
 * "invalid" answer, but an UNREACHABLE hCaptcha does not block a buyer (the
 * other two checks have already passed by then). With no keys configured in
 * .env (HCAPTCHA_SITE_KEY / HCAPTCHA_SECRET) hCaptcha renders and checks nothing.
 *
 * Mirrors the reference pair in 14_QuantumArcPress.io (api/contact-support.php)
 * and 09_powerproweb.com (_functions.php ppw_hcaptcha_ok).
 */
final class HumanCheck
{
    /**
     * Honeypot + slider + elapsed-time checks. Returns an error message, or null when passed.
     *
     * @param array<string,mixed> $body
     */
    public static function failure(array $body): ?string
    {
        if (trim((string) ($body['qap_check'] ?? '')) !== '') {
            return 'Submission could not be accepted.';
        }
        $target  = (int) ($body['human_target_value'] ?? 0);
        $slider  = (int) ($body['human_slider_value'] ?? 0);
        $elapsed = (int) ($body['human_elapsed_ms'] ?? 0);
        if ($target < 60 || $target > 92) {
            return 'Submission could not be accepted.';
        }
        if ($slider < $target) {
            return 'Slide the human check to 100% before submitting.';
        }
        if ($elapsed < 1200) {
            return 'Please wait a second and submit again.';
        }
        return null;
    }

    public static function hcaptchaEnabled(): bool
    {
        return self::siteKey() !== '' && trim((string) Config::get('HCAPTCHA_SECRET', '')) !== '';
    }

    public static function siteKey(): string
    {
        return trim((string) Config::get('HCAPTCHA_SITE_KEY', ''));
    }

    public static function hcaptchaOk(string $token, string $ip = ''): bool
    {
        if (!self::hcaptchaEnabled()) return true;
        if ($token === '') return false;   // widget never solved

        $post = http_build_query(array_filter([
            'secret'   => trim((string) Config::get('HCAPTCHA_SECRET', '')),
            'response' => $token,
            'remoteip' => $ip,
        ]));

        $body = false;
        if (function_exists('curl_init')) {
            $ch = curl_init('https://api.hcaptcha.com/siteverify');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $post,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
            ]);
            $body = curl_exec($ch);
            curl_close($ch);
        }
        if ($body === false) {
            $ctx = stream_context_create(['http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $post,
                'timeout' => 8,
            ]]);
            $body = @file_get_contents('https://api.hcaptcha.com/siteverify', false, $ctx);
        }

        if ($body === false) return true;   // hCaptcha unreachable: do not block real buyers

        $result = json_decode((string) $body, true);
        return is_array($result) && !empty($result['success']);
    }
}
