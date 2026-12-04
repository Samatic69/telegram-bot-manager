<?php
// modules/Users/UserModule.php
declare(strict_types=1);

final class UserModule
{
    /** @var array<int, array<string,mixed>> */
    private array $users = [];

    public function __construct(
        private SettingsManager $settings,
        private Logger $logger
    ) {
        $path = __DIR__ . '/../../Settings/UserManager.php';

        if (!is_file($path)) {
            $this->logger->warning('UserManager.php missing', ['path' => $path]);
            $this->users = [];
            return;
        }

        // ✅ جلوگیری از کرش کل برنامه در صورت خطای سینتکس/کانستنت داخل UserManager.php
        try {
            /** @var mixed $data */
            $data = include $path;
        } catch (\Throwable $e) {
            $this->logger->error('UserManager.php include failed', [
                'path'  => $path,
                'error' => $e->getMessage(),
            ]);
            $this->users = [];
            return;
        }

        if (!is_array($data)) {
            $this->logger->error('UserManager.php returned non-array', [
                'path' => $path,
                'type' => gettype($data),
            ]);
            $this->users = [];
            return;
        }

        $users = $data['users'] ?? [];
        if (!is_array($users)) {
            $this->logger->error('UserManager.php invalid users format', [
                'path' => $path,
                'type' => gettype($users),
            ]);
            $this->users = [];
            return;
        }

        // ✅ نرمال‌سازی اطلاعات کاربران (role/status)
        $norm = [];
        foreach ($users as $u) {
            if (!is_array($u)) {
                continue;
            }

            $id = (int)($u['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $status = (string)($u['status'] ?? 'inactive');
            $status = strtolower(trim($status));

            // role ممکن است با حروف بزرگ/کوچک متفاوت باشد
            $role = (string)($u['role'] ?? '');
            $role = strtolower(trim($role));

            $u['id'] = $id;
            $u['status'] = $status;
            $u['role'] = $role;

            // کلیدهای متداول سیستم
            if (!isset($u['system_type']) && isset($u['system_typ'])) {
                // اگر قبلاً typo داشته
                $u['system_type'] = $u['system_typ'];
            }

            $norm[] = $u;
        }

        $this->users = $norm;

        $this->logger->info('UserManager.php loaded', [
            'path'  => $path,
            'count' => count($this->users),
        ]);
    }

    /**
     * آیا کاربر مجاز است؟
     * (در این نسخه فقط بر اساس id + status active تصمیم می‌گیرد)
     */
    public function isAllowed(int $id, ?string $username = null): bool
    {
        foreach ($this->users as $u) {
            if ((int)($u['id'] ?? 0) === $id && (($u['status'] ?? '') === 'active')) {
                return true;
            }
        }

        // ✅ fallback اختیاری: اگر در config owner_id تعریف شده بود
        // (نام کلیدها را حدسی گذاشتم تا با پروژه‌های مختلف بخورد)
        $owner = (int)($this->settings->get('telegram.owner_id', 0));
        if ($owner > 0 && $owner === $id) {
            return true;
        }

        return false;
    }

    /**
     * گرفتن کاربر سیستم (مثلاً receiver/relay/worker) بر اساس system_type
     * انتظار: role = 'system' و system_type = $type و status = active
     */
    public function getSystemUser(string $type): ?array
    {
        $type = strtolower(trim($type));

        foreach ($this->users as $u) {
            if (($u['status'] ?? '') !== 'active') {
                continue;
            }
            if (($u['role'] ?? '') !== 'system') {
                continue;
            }

            $sysType = $u['system_type'] ?? ($u['type'] ?? null);
            $sysType = is_string($sysType) ? strtolower(trim($sysType)) : null;

            if ($sysType !== null && $sysType === $type) {
                return $u;
            }
        }

        return null;
    }
}