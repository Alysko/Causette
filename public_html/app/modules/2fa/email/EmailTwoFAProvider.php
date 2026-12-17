<?php
require_once __DIR__ . '/../../../core/AccountMail.php';
require_once __DIR__ . '/../../../core/AuthChallenge.php';
require_once __DIR__ . '/../../../core/DisplayPreferences.php';
require_once __DIR__ . '/../../../core/MailDelivery.php';

use Causette\Localization\DisplayPreferences;
use Causette\Mail\MailDelivery;
use Causette\Mail\AccountMail;
use Causette\Security\AuthChallenge;

class EmailTwoFAProvider implements TwoFAProviderInterface {
    public function getName(): string {
        return 'email';
    }

    public function getLabel(): string {
        return 'Email';
    }

    public function isAvailable(int $userId): bool {
        $settings = Setting::getMany(['mail_transport', 'mail_host', 'mail_user', 'mail_from', 'mail_pass']);
        if (array_key_exists('mail_transport', $settings)) {
            return true;
        }

        // Older installations can have saved SMTP settings without an explicit transport.
        foreach ($settings as $value) {
            if (trim((string)$value) !== '') {
                return true;
            }
        }
        return false;
    }

    public function sendChallenge(int $userId, ?string $deliveryCode): bool {
        $user = User::find($userId);
        if (!$user || $deliveryCode === null) {
            return false;
        }

        $locale = DisplayPreferences::localeForRecipient($userId);
        return $this->sendEmail(
            $user->email,
            $locale->text('mail.login_code_subject'),
            AccountMail::verificationCode($locale, 'mail.login_code_body', $deliveryCode),
        );
    }

    public function verifyCode(int $userId, string $code, array $challenge): bool {
        return AuthChallenge::matchesCode($challenge, $code);
    }

    protected function sendEmail(string $to, string $subject, string $body): bool {
        return MailDelivery::send($to, $subject, $body);
    }
}
