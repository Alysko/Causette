<?php

declare(strict_types=1);

namespace Causette\Installation {
    function fileperms(string $path): int|false
    {
        // Windows does not expose Unix mode bits on the fixture file.
        if (PHP_OS_FAMILY === 'Windows' && defined('CAUSETTE_INTEGRATION_KEY_FILE')
            && $path === CAUSETTE_INTEGRATION_KEY_FILE && is_file($path)
        ) {
            return 0600;
        }
        return \fileperms($path);
    }
}

namespace Causette\Captcha {
    final class SiteVerifyFixture
    {
        public static string $response = '{"success":true}';
        public static int $status = 200;
        public static array $requests = [];
    }

    function curl_init(string $endpoint): object { return (object) ['endpoint' => $endpoint]; }
    function curl_setopt_array(object $request, array $options): bool
    {
        $request->options = $options;
        return true;
    }
    function curl_exec(object $request): bool
    {
        parse_str($request->options[CURLOPT_POSTFIELDS], $fields);
        SiteVerifyFixture::$requests[] = [$request->endpoint, $fields];
        $body = SiteVerifyFixture::$response;
        return $request->options[CURLOPT_WRITEFUNCTION]($request, $body) === strlen($body);
    }
    function curl_getinfo(object $request, int $option): int { return SiteVerifyFixture::$status; }
}

namespace {
    use Causette\Captcha\SiteVerifyFixture;
    use Causette\Security\IntegrationKeyring;

    require_once __DIR__ . '/../public_html/app/core/Controller.php';
    require_once __DIR__ . '/../public_html/app/controllers/AdminController.php';

    final class Auth
    {
        public static function requireAuth(): void {}
        public static function csrfValidate(): void {}
        public static function user(): object { return (object) ['id' => 3, 'role' => 'admin']; }
    }

    final class Setting
    {
        public static array $values = [];
        public static function get(string $key): ?string { return self::$values[$key] ?? null; }
        public static function getMany(array $keys): array { return array_intersect_key(self::$values, array_flip($keys)); }
        public static function set(string $key, string $value): void { self::$values[$key] = $value; }
        public static function setMany(array $values): void { self::$values = $values + self::$values; }
    }

    final class Database
    {
        public static function query(string $sql, array $parameters = []): object
        {
            $result = match ($sql) {
                'SELECT DATABASE()' => 'captcha_fixture',
                'SELECT GET_LOCK(?, 0)', 'SELECT RELEASE_LOCK(?)' => '1',
                default => throw new LogicException('Unexpected fixture query'),
            };
            return new class ($result) {
                public function __construct(private string $result) {}
                public function fetchColumn(): string { return $this->result; }
            };
        }
    }

    final class TestCaptchaAdmin extends AdminController
    {
        protected function redirect($url): void
        {
            if ($url !== '/settings') {
                throw new LogicException('Expected to return to Settings');
            }
        }
    }

    function expectCaptcha(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    $keyFile = tempnam(sys_get_temp_dir(), 'causette-captcha-');
    define('CAUSETTE_INTEGRATION_KEY_FILE', $keyFile);
    try {
        chmod($keyFile, 0600);
        file_put_contents($keyFile, json_encode(['active' => 'k1', 'keys' => ['k1' => bin2hex(random_bytes(32))]], JSON_THROW_ON_ERROR));

        $controller = new TestCaptchaAdmin();
        $credential = 'fixture-captcha-private-key';
        $form = [
            'captcha_provider' => 'cloudflare-turnstile',
            'captcha_site_key' => 'fixture-captcha-public-key',
            'captcha_secret_key' => $credential,
        ];
        $_SESSION = [];
        $_POST = $form;
        $controller->saveCaptchaSettings();
        $stored = Setting::get('captcha_secret_key');
        expectCaptcha(is_string($stored) && str_starts_with($stored, 'g1.'),
            'An authorized CAPTCHA credential save must use encrypted storage');
        expectCaptcha(IntegrationKeyring::read($keyFile)->open('captcha_secret_key', $stored) === $credential,
            'The configured key must be recoverable by the verifier');
        expectCaptcha(($_SESSION['_flash']['success'] ?? null) === 'captcha_saved', 'Valid settings must be accepted');

        $enabled = Setting::$values;
        foreach ([['captcha_provider' => 'unknown-provider'], ['captcha_site_key' => ''],
            ['captcha_provider' => 'google-recaptcha-v2', 'captcha_secret_key' => ''],
            ['captcha_site_key' => 'new-site-key', 'captcha_secret_key' => '']] as $change) {
            $_SESSION = [];
            $_POST = $change + $form;
            $controller->saveCaptchaSettings();
            expectCaptcha(($_SESSION['_flash']['error'] ?? null) === 'captcha_settings_invalid' && Setting::$values === $enabled,
                'Invalid settings must leave the complete configuration intact');
        }

        $_SESSION = [];
        $_POST = ['captcha_secret_key' => ''] + $form;
        $controller->saveCaptchaSettings();
        expectCaptcha(($_SESSION['_flash']['success'] ?? null) === 'captcha_saved' && Setting::$values === $enabled,
            'A blank secret field must preserve the existing pair');

        foreach (['cloudflare-turnstile' => ['cf-turnstile-response', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'],
            'google-recaptcha-v2' => ['g-recaptcha-response', 'https://www.google.com/recaptcha/api/siteverify']]
            as $provider => [$tokenField, $endpoint]) {
            $_POST = ['captcha_provider' => $provider] + $form;
            $controller->saveCaptchaSettings();
            $public = CaptchaManager::viewData();
            expectCaptcha(array_keys($public) === ['captchaProvider', 'captchaSiteKey']
                && $public['captchaProvider']->getName() === $provider && $public['captchaSiteKey'] === $form['captcha_site_key'],
                'The authentication form must receive the provider and public key');
            $submission = [$tokenField => 'fixture-captcha-response'];
            SiteVerifyFixture::$response = '{"success":true}';
            SiteVerifyFixture::$status = 200;
            expectCaptcha(CaptchaManager::verify($submission, '192.0.2.3') === null, 'A verified challenge must proceed');
            expectCaptcha(SiteVerifyFixture::$requests[array_key_last(SiteVerifyFixture::$requests)] === [$endpoint, [
                'secret' => $credential, 'response' => 'fixture-captcha-response', 'remoteip' => '192.0.2.3',
            ]], 'The configured provider must receive the decrypted key and response');

            SiteVerifyFixture::$response = '{"success":false,"error-codes":["timeout-or-duplicate"]}';
            expectCaptcha(CaptchaManager::verify($submission, '192.0.2.3') === 'captcha_failed',
                'An expired challenge must prompt a retry');
            SiteVerifyFixture::$status = 503;
            expectCaptcha(CaptchaManager::verify($submission, '192.0.2.3') === 'captcha_unavailable',
                'A service outage must keep verification required');
        }

        $_POST = ['captcha_provider' => ''];
        $controller->saveCaptchaSettings();
        expectCaptcha(CaptchaManager::verify([], '') === null && CaptchaManager::viewData() === []
            && Setting::get('captcha_secret_key') === '', 'Explicitly disabling CAPTCHA must clear the credential');
    } finally {
        unlink($keyFile);
    }
    echo "CAPTCHA configuration, encrypted storage, and fake provider verification passed.\n";
}
