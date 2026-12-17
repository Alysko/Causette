<?php
declare(strict_types=1);

use Causette\Security\SecretSettings;

require_once __DIR__ . '/CaptchaProviderInterface.php';
require_once __DIR__ . '/../../core/SecretSettings.php';
require_once __DIR__ . '/cloudflare-turnstile/CloudflareTurnstileCaptchaProvider.php';
require_once __DIR__ . '/google-recaptcha-v2/GoogleRecaptchaV2CaptchaProvider.php';

final class CaptchaManager {
    public static function getActiveProvider(): ?CaptchaProviderInterface {
        return self::viewData()['captchaProvider'] ?? null;
    }

    public static function viewData(): array {
        $configuration = self::configuration();
        if ($configuration['provider'] === null) {
            return [];
        }
        return ['captchaProvider' => $configuration['provider'], 'captchaSiteKey' => $configuration['site']];
    }

    public static function verify(array $submission, string $ip): ?string {
        $configuration = self::configuration();
        if (!$configuration['required']) {
            return null;
        }
        $provider = $configuration['provider'];
        if ($provider === null) {
            return 'captcha_unavailable';
        }
        $token = $submission[$provider->getTokenFieldName()] ?? null;
        if (!is_string($token) || $token === '' || strlen($token) > 4096) {
            return 'captcha_failed';
        }
        return match ($provider->verify($token, $ip, $configuration['secret'])) {
            true => null,
            false => 'captcha_failed',
            null => 'captcha_unavailable',
        };
    }

    public static function saveSettings(array $submission): void {
        $provider = $submission['captcha_provider'] ?? null;
        $site = $submission['captcha_site_key'] ?? '';
        $secret = $submission[SecretSettings::CAPTCHA] ?? '';
        if (!is_string($provider) || !is_string($site) || !is_string($secret)) {
            throw new InvalidArgumentException('Invalid CAPTCHA settings.');
        }
        $site = trim($site, " \t\r\n");
        $secret = trim($secret, " \t\r\n");
        if ($provider !== '' && (self::getProviderByName($provider) === null || !self::validKey($site)
            || ($secret !== '' && !self::validKey($secret)))) {
            throw new InvalidArgumentException('Invalid CAPTCHA settings.');
        }

        SecretSettings::underStorageLock(static function () use ($provider, $site, $secret): void {
            if ($provider === '') {
                Setting::setMany(['captcha_provider' => '', 'captcha_site_key' => '', SecretSettings::CAPTCHA => '']);
                return;
            }
            if ($secret === '') {
                $current = self::configuration();
                if ($current['provider']?->getName() !== $provider || $current['site'] !== $site) {
                    throw new InvalidArgumentException('A matching CAPTCHA secret is required.');
                }
                return;
            }
            Setting::setMany([
                'captcha_provider' => $provider,
                'captcha_site_key' => $site,
                SecretSettings::CAPTCHA => SecretSettings::seal(SecretSettings::CAPTCHA, $secret),
            ]);
        });
    }

    /** @return array{required: bool, provider: ?CaptchaProviderInterface, site: string, secret: string} */
    private static function configuration(): array {
        $name = Setting::get('captcha_provider') ?? '';
        $unset = ['required' => $name !== '', 'provider' => null, 'site' => '', 'secret' => ''];
        if ($name === '') {
            return $unset;
        }

        $settings = Setting::getMany(['captcha_provider', 'captcha_site_key', SecretSettings::CAPTCHA]);
        $name = $settings['captcha_provider'] ?? '';
        $unset['required'] = $name !== '';
        $provider = self::getProviderByName($name);
        $site = $settings['captcha_site_key'] ?? '';
        if ($provider === null || !self::validKey($site)) {
            return $unset;
        }
        try {
            $secret = SecretSettings::open(SecretSettings::CAPTCHA, $settings[SecretSettings::CAPTCHA] ?? null);
        } catch (RuntimeException | JsonException) {
            return $unset;
        }
        if ($secret === null || !self::validKey($secret)) {
            return $unset;
        }
        return ['required' => true, 'provider' => $provider, 'site' => $site, 'secret' => $secret];
    }

    private static function validKey(string $key): bool {
        return preg_match('/\A[A-Za-z0-9_-]{1,512}\z/', $key) === 1;
    }

    public static function getProviderByName(string $name): ?CaptchaProviderInterface {
        return match ($name) {
            'cloudflare-turnstile' => new CloudflareTurnstileCaptchaProvider(),
            'google-recaptcha-v2' => new GoogleRecaptchaV2CaptchaProvider(),
            default => null,
        };
    }
}
