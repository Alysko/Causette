<?php
use Causette\Localization\Locale;
use Causette\Captcha\CaptchaSiteVerify;

require_once __DIR__ . '/../CaptchaSiteVerify.php';

class CloudflareTurnstileCaptchaProvider implements CaptchaProviderInterface {
    public function getName(): string {
        return 'cloudflare-turnstile';
    }

    public function getLabel(): string {
        return 'Cloudflare Turnstile';
    }

    public function getScriptUrl(Locale $locale): string {
        return 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    }

    public function getWidgetHtml(string $siteKey, Locale $locale): string {
        $escaped = htmlspecialchars($siteKey, ENT_QUOTES, 'UTF-8');
        $language = htmlspecialchars($locale->language(), ENT_QUOTES, 'UTF-8');
        return '<div class="cf-turnstile" data-sitekey="' . $escaped . '" data-theme="dark" data-language="' . $language . '"></div>';
    }

    public function getTokenFieldName(): string {
        return 'cf-turnstile-response';
    }

    public function verify(string $token, string $ip, string $secretKey): ?bool {
        if (strlen($token) > 2048) {
            return false;
        }
        return CaptchaSiteVerify::check('https://challenges.cloudflare.com/turnstile/v0/siteverify', $secretKey, $token, $ip);
    }
}
