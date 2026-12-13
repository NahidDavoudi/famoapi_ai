<?php

declare(strict_types=1);

namespace App\Modules\InternalManagers;

use App\Core\ApiException;
use App\Core\Database;
use App\Core\JwtRevocation;
use App\Core\PasswordGenerator;
use App\Core\PhoneNumber;
use App\Modules\Auth\User;
use PDO;

class InternalManagerService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $stmt = Database::getConnection()->query(
            "SELECT id, full_name, username, phone, role, is_active, created_at, last_login
               FROM users
              WHERE role = 'internal_manager'
              ORDER BY id DESC"
        );

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = $this->shape($row);
        }

        return $items;
    }

    /**
     * Create an internal_manager account with a random 8-char initial password.
     * Password is returned ONCE and never logged.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $fullName = trim((string) ($data['full_name'] ?? $data['name'] ?? ''));
        if ($fullName === '' || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150) {
            throw new ApiException('نام و نام خانوادگی معتبر نیست', 422, 'VALIDATION_ERROR');
        }

        $rawPhone = isset($data['phone']) && is_scalar($data['phone']) ? trim((string) $data['phone']) : '';
        if ($rawPhone === '') {
            throw new ApiException('شماره تلفن الزامی است', 422, 'VALIDATION_ERROR');
        }
        $phone = PhoneNumber::normalizeOrFail($rawPhone, 'شماره تلفن معتبر نیست');

        $this->assertPhoneAvailable($phone, null);

        $initialPassword = PasswordGenerator::generate(8);

        $userId = User::create([
            'full_name' => $fullName,
            'username'  => $phone,
            'phone'     => $phone,
            'password'  => $initialPassword,
            'role'      => 'internal_manager',
            'is_active' => 1,
        ]);

        $created = User::findById($userId);
        $shaped = $this->shape($created ?? [
            'id'         => $userId,
            'full_name'  => $fullName,
            'username'   => $phone,
            'phone'      => $phone,
            'role'       => 'internal_manager',
            'is_active'  => 1,
            'created_at' => null,
            'last_login' => null,
        ]);
        $shaped['password'] = $initialPassword;

        return $shaped;
    }

    /**
     * Update full_name, phone, or is_active of an internal_manager account.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function update(int $userId, array $data): array
    {
        $user = $this->requireInternalManager($userId);

        $updates = [];
        if (array_key_exists('full_name', $data) || array_key_exists('name', $data)) {
            $fullName = trim((string) ($data['full_name'] ?? $data['name'] ?? ''));
            if ($fullName === '' || mb_strlen($fullName) < 2 || mb_strlen($fullName) > 150) {
                throw new ApiException('نام و نام خانوادگی معتبر نیست', 422, 'VALIDATION_ERROR');
            }
            $updates['full_name'] = $fullName;
        }

        if (array_key_exists('phone', $data)) {
            $phone = PhoneNumber::normalizeOrFail(
                is_scalar($data['phone']) ? (string) $data['phone'] : null,
                'شماره تلفن معتبر نیست'
            );
            $this->assertPhoneAvailable($phone, $userId);
            $updates['phone'] = $phone;
            $updates['username'] = $phone;
        }

        $deactivated = false;
        if (array_key_exists('is_active', $data)) {
            $raw = $data['is_active'];
            $activeInt = ($raw === true || $raw === 1 || $raw === '1') ? 1 : 0;
            $updates['is_active'] = $activeInt;
            $deactivated = ($activeInt === 0);
        }

        if ($updates === []) {
            throw new ApiException('حداقل یک فیلد معتبر برای ویرایش الزامی است', 422, 'VALIDATION_ERROR');
        }

        User::update($userId, $updates);

        if ($deactivated) {
            JwtRevocation::revokeAllForUser($userId);
        }

        return $this->shape(User::findById($userId) ?? $user);
    }

    /**
     * Reset an internal_manager password (random 8-char or admin-supplied).
     * Password is returned ONCE and never logged.
     *
     * @return array<string, mixed>
     */
    public function resetPassword(int $userId, ?string $customPassword = null): array
    {
        $user = $this->requireInternalManager($userId);

        if ($customPassword !== null && $customPassword !== '') {
            if (mb_strlen($customPassword) < 6 || mb_strlen($customPassword) > 100) {
                throw new ApiException('رمز عبور باید بین ۶ تا ۱۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
            $newPassword = $customPassword;
        } else {
            $newPassword = PasswordGenerator::generate(8);
        }

        User::update($userId, ['password' => $newPassword]);
        JwtRevocation::revokeAllForUser($userId);

        return [
            'user_id'  => $userId,
            'username' => (string) $user['username'],
            'phone'    => $user['phone'] !== null ? (string) $user['phone'] : null,
            'password' => $newPassword,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requireInternalManager(int $userId): array
    {
        $user = User::findById($userId);
        if ($user === null || ($user['role'] ?? '') !== 'internal_manager') {
            throw new ApiException('حساب مدیر داخلی یافت نشد', 404, 'NOT_FOUND');
        }

        return $user;
    }

    private function assertPhoneAvailable(string $phone, ?int $excludeUserId): void
    {
        $db = Database::getConnection();
        if ($excludeUserId !== null) {
            $stmt = $db->prepare(
                'SELECT id FROM users WHERE (phone = :phone OR username = :username) AND id != :id LIMIT 1'
            );
            $stmt->execute([
                'phone'    => $phone,
                'username' => $phone,
                'id'       => $excludeUserId,
            ]);
        } else {
            $stmt = $db->prepare(
                'SELECT id FROM users WHERE phone = :phone OR username = :username LIMIT 1'
            );
            $stmt->execute([
                'phone'    => $phone,
                'username' => $phone,
            ]);
        }

        if ($stmt->fetch() !== false) {
            throw new ApiException('این شماره تلفن قبلاً برای کاربر دیگری ثبت شده است', 409, 'DUPLICATE_PHONE');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function shape(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'user_id'    => (int) $row['id'],
            'full_name'  => $row['full_name'] !== null ? (string) $row['full_name'] : null,
            'username'   => (string) $row['username'],
            'phone'      => $row['phone'] !== null ? (string) $row['phone'] : null,
            'role'       => (string) $row['role'],
            'is_active'  => (bool) ($row['is_active'] ?? 1),
            'created_at' => $row['created_at'] ?? null,
            'last_login' => $row['last_login'] ?? null,
        ];
    }
}
