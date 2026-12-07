<?php

/**
 * One-time password reset tokens. Only a SHA-256 hash of the token is stored,
 * so a leaked database row cannot be used to reset a password.
 */
class PasswordReset
{
    private $pdo;
    public const TTL_MINUTES = 60;
    public const MAX_REQUESTS_PER_HOUR = 3;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
        $this->ensureTable();
    }

    private function ensureTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS `password_resets` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `token_hash` CHAR(64) NOT NULL,
            `expires_at` DATETIME NOT NULL,
            `used_at` DATETIME NULL,
            `request_ip` VARCHAR(64) NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_token_hash` (`token_hash`),
            INDEX `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function recentRequestCount(int $userId): int
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*) FROM password_resets
            WHERE user_id = ? AND created_at > (NOW() - INTERVAL 1 HOUR)
        ");
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Create a new token for the user (older unused tokens are invalidated). Returns the raw token.
     */
    public function createToken(int $userId, ?string $ip = null): string
    {
        $this->pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
            ->execute([$userId]);

        $token = bin2hex(random_bytes(32));
        $stmt = $this->pdo->prepare("
            INSERT INTO password_resets (user_id, token_hash, expires_at, request_ip)
            VALUES (?, ?, NOW() + INTERVAL " . self::TTL_MINUTES . " MINUTE, ?)
        ");
        $stmt->execute([$userId, hash('sha256', $token), $ip]);
        return $token;
    }

    /**
     * Returns the reset row if the token is valid, unused and not expired.
     */
    public function findValid(string $token)
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return false;
        }
        $stmt = $this->pdo->prepare("
            SELECT * FROM password_resets
            WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
            LIMIT 1
        ");
        $stmt->execute([hash('sha256', $token)]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function markAllUsed(int $userId): void
    {
        $this->pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
            ->execute([$userId]);
    }
}
