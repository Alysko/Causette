<?php
use Causette\Localization\Locale;

interface CaptchaProviderInterface {
    public function getName(): string;
    public function getLabel(): string;
    public function getScriptUrl(Locale $locale): string;
    public function getWidgetHtml(string $siteKey, Locale $locale): string;
    public function getTokenFieldName(): string;
    /** Returns null when the provider cannot verify the challenge. */
    public function verify(string $token, string $ip, string $secretKey): ?bool;
}
