<?php
// modules/Login/UserModule.php
declare(strict_types=1);

/*
 * UserModule مخصوص پنل تنظیمات (لاگین وب).
 * از فایل Settings/UserManager.php لیست کاربران را می‌خواند
 * و فقط متد canReceiveOtp را در اختیار login.php می‌گذارد.
 */

require_once __DIR__ . '/Logger.php';

final class UserModule
{
    private array $users = [];

    public function __construct(private Logger $logger, string $userDbPath)
    {
        if (is_file($userDbPath)) {
            $data = include $userDbPath;
            if (is_array($data) && isset($data['users']) && is_array($data['users'])) {
                $this->users = $data['users'];
            }
            $this->logger->info('UserManager loaded for login', [
                'path'  => $userDbPath,
                'count' => count($this->users),
            ]);
        } else {
            $this->logger->warning('UserManager.php not found for login', [
                'path' => $userDbPath,
            ]);
        }
    }

    /**
     * پیدا کردن کاربر مجاز برای دریافت OTP
     * - username باید match شود
     * - status = active
     * - role یکی از admin / owner باشد
     * اگر پیدا شد، آرایه‌ی کاربر برگردانده می‌شود، در غیر این صورت null.
     */
    public function canReceiveOtp(string $username): ?array
    {
        $u = mb_strtolower(trim($username));

        foreach ($this->users as $row) {
            $name   = mb_strtolower((string)($row['username'] ?? ''));
            $status = strtolower((string)($row['status'] ?? ''));
            $role   = strtolower((string)($row['role'] ?? ''));

            if (
                $name === $u &&
                $status === 'active' &&
                in_array($role, ['admin', 'owner'], true)
            ) {
                return $row;
            }
        }

        return null;
    }
}
