<?php

declare(strict_types=1);

namespace Causette\Captcha;

final class CaptchaSiteVerify
{
    public static function check(string $endpoint, string $secret, string $token, string $ip): ?bool
    {
        if (!extension_loaded('curl')) {
            return null;
        }
        $request = curl_init($endpoint);
        if ($request === false) {
            return null;
        }

        $fields = ['secret' => $secret, 'response' => $token];
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $fields['remoteip'] = $ip;
        }
        $body = '';
        $configured = curl_setopt_array($request, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 16384) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured || curl_exec($request) === false || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200) {
            return null;
        }

        $result = json_decode($body, true, 16);
        if (!is_bool($result['success'] ?? null)) {
            return null;
        }
        $errors = $result['error-codes'] ?? [];
        if (!is_array($errors)) {
            return null;
        }
        if ($result['success']) {
            return $errors === [] ? true : null;
        }
        foreach (['missing-input-secret', 'invalid-input-secret', 'internal-error'] as $unavailable) {
            if (in_array($unavailable, $errors, true)) {
                return null;
            }
        }
        return false;
    }
}
