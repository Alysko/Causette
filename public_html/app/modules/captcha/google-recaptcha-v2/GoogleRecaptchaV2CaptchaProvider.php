<?php
use Causette\Localization\Locale;
use Causette\Captcha\CaptchaSiteVerify;

require_once __DIR__ . '/../CaptchaSiteVerify.php';

class GoogleRecaptchaV2CaptchaProvider implements CaptchaProviderInterface {
    public function getName(): string {
        return 'google-recaptcha-v2';
    }

    public function getLabel(): string {
        return 'Google reCAPTCHA v2';
    }

    public function getScriptUrl(Locale $locale): string {
        return 'https://www.google.com/recaptcha/api.js?hl=' . rawurlencode($locale->language());
    }

    public function getWidgetHtml(string $siteKey, Locale $locale): string {
        $escaped = htmlspecialchars($siteKey, ENT_QUOTES, 'UTF-8');
        return '<div class="g-recaptcha" data-sitekey="' . $escaped . '" data-theme="dark"></div>';
    }

    public function getTokenFieldName(): string {
        return 'g-recaptcha-response';
    }

    public function verify(string $token, string $ip, string $secretKey): ?bool {
        return CaptchaSiteVerify::check('https://www.google.com/recaptcha/api/siteverify', $secretKey, $token, $ip);
    }
}
