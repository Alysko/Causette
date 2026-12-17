<?php
interface TwoFAProviderInterface {
    public function getName(): string;
    public function getLabel(): string;

    /** Whether policy selects this factor for the account, independent of delivery readiness. */
    public function isAvailable(int $userId): bool;
    public function sendChallenge(int $userId, ?string $deliveryCode): bool;
    public function verifyCode(int $userId, string $code, array $challenge): bool;
}
