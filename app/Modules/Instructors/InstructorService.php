<?php

namespace App\Modules\Instructors;

use App\Core\ApiException;
use App\Core\AssetUrl;
use App\Core\Cache;
use App\Core\Database;
use App\Core\JwtRevocation;
use App\Core\Pagination;
use App\Core\PasswordGenerator;
use App\Core\PhoneNumber;
use App\Core\Storage;
use App\Modules\Auth\User;

class InstructorService
{
    private function normalizePhoneOrNull(?string $phone): ?string
    {
        if ($phone === null || trim($phone) === '') {
            return null;
        }

        return PhoneNumber::normalizeOrFail($phone, 'شماره تلفن مدرس معتبر نیست');
    }

    public function list(int $page, int $perPage): array
    {
        $total = Instructor::countAll();
        $pagination = Pagination::build($page, $perPage, $total);

        $items = Instructor::findAll($pagination['page'], $pagination['per_page']);
        $items = array_map([$this, 'hydrate'], $items);

        return [
            'items'      => $items,
            'pagination' => $pagination,
        ];
    }

    public function create(array $data): array
    {
        $data['initial_letter'] = mb_substr($data['name'], 0, 1);
        if (array_key_exists('phone', $data)) {
            $data['phone'] = $this->normalizePhoneOrNull(is_scalar($data['phone']) ? (string) $data['phone'] : null);
        }

        $path = null;
        if (!empty($data['image'])) {
            $path = Storage::upload($data['image'], 'instructors');
            $data['image_url'] = $path;
            unset($data['image']);
        }

        try {
            $instructorId = Instructor::create($data);
        } catch (\Throwable $e) {
            if ($path !== null) {
                Storage::delete($path);
            }
            throw $e;
        }

        Cache::flushGroup('public');

        return $this->get($instructorId);
    }

    public function get(int $id): array
    {
        $instructor = Instructor::findById($id);
        if (!$instructor) {
            throw new ApiException('استاد یافت نشد', 404, 'NOT_FOUND');
        }
        return $this->hydrate($instructor);
    }

    public function update(int $id, array $data): array
    {
        $instructor = Instructor::findById($id);
        if (!$instructor) {
            throw new ApiException('استاد یافت نشد', 404, 'NOT_FOUND');
        }

        if (isset($data['name'])) {
            $data['initial_letter'] = mb_substr($data['name'], 0, 1);
        }

        if (array_key_exists('phone', $data)) {
            $data['phone'] = $this->normalizePhoneOrNull(is_scalar($data['phone']) ? (string) $data['phone'] : null);
        }

        $syncedActive = null;
        if (array_key_exists('is_active', $data)) {
            $rawActive = $data['is_active'];
            $syncedActive = ($rawActive === true || $rawActive === 1 || $rawActive === '1') ? 1 : 0;
            $data['is_active'] = $syncedActive;
        }

        $linkedUser = User::findByLinkedId($id, 'teacher');

        if ($linkedUser !== null && array_key_exists('phone', $data) && $data['phone'] !== null) {
            $this->assertPhoneAvailableForUser($data['phone'], (int) $linkedUser['id']);
        }

        $oldPath = $instructor['image_url'] ?? null;
        $newPath = null;
        if (!empty($data['image'])) {
            $path = Storage::upload($data['image'], 'instructors');
            $data['image_url'] = $path;
            $newPath = $path;
            unset($data['image']);
        }

        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            Instructor::update($id, $data);

            if ($linkedUser !== null) {
                $userUpdates = [];
                if (array_key_exists('name', $data) && $data['name'] !== null && $data['name'] !== '') {
                    $userUpdates['full_name'] = $data['name'];
                }
                if (array_key_exists('phone', $data) && $data['phone'] !== null) {
                    $userUpdates['phone'] = $data['phone'];
                    $userUpdates['username'] = $data['phone'];
                }
                if ($syncedActive !== null) {
                    $userUpdates['is_active'] = $syncedActive;
                }

                if ($userUpdates !== []) {
                    User::update((int) $linkedUser['id'], $userUpdates);
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($newPath !== null) {
                Storage::delete($newPath);
            }
            throw $e;
        }

        if ($newPath !== null && $oldPath) {
            Storage::delete($oldPath);
        }

        if ($linkedUser !== null && $syncedActive === 0) {
            JwtRevocation::revokeAllForUser((int) $linkedUser['id']);
        }

        Cache::flushGroup('public');

        return $this->get($id);
    }

    public function delete(int $id): void
    {
        $instructor = Instructor::findById($id);
        if (!$instructor) {
            throw new ApiException('استاد یافت نشد', 404, 'NOT_FOUND');
        }

        $linkedUser = User::findByLinkedId($id, 'teacher');

        if (!empty($instructor['image_url'])) {
            Storage::delete($instructor['image_url']);
        }

        $db = Database::getConnection();
        $db->beginTransaction();
        try {
            // Deactivate linked teacher user account (never delete users row to preserve audit trail)
            if ($linkedUser !== null) {
                User::update((int) $linkedUser['id'], ['is_active' => 0]);
            }

            Instructor::delete($id);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        if ($linkedUser !== null) {
            JwtRevocation::revokeAllForUser((int) $linkedUser['id']);
        }

        Cache::flushGroup('public');
    }

    /**
     * Create a teacher user account linked to this instructor using instructors.phone.
     * Generates a random 8-char password returned ONCE in the response and never logged.
     *
     * @return array<string, mixed>
     */
    public function createAccount(int $instructorId): array
    {
        $instructor = Instructor::findById($instructorId);
        if (!$instructor) {
            throw new ApiException('استاد یافت نشد', 404, 'NOT_FOUND');
        }

        $rawPhone = isset($instructor['phone']) ? trim((string) $instructor['phone']) : '';
        if ($rawPhone === '') {
            throw new ApiException('شماره تلفن مدرس ثبت نشده است؛ ابتدا شماره تلفن را ذخیره کنید', 422, 'VALIDATION_ERROR');
        }
        $phone = PhoneNumber::normalizeOrFail($rawPhone, 'شماره تلفن مدرس معتبر نیست');

        $existing = User::findByLinkedId($instructorId, 'teacher');
        if ($existing !== null) {
            throw new ApiException('برای این مدرس قبلاً حساب کاربری ایجاد شده است', 409, 'CONFLICT');
        }

        $this->assertPhoneAvailableForUser($phone, null);

        $initialPassword = PasswordGenerator::generate(8);

        $userId = User::create([
            'full_name' => $instructor['name'],
            'username'  => $phone,
            'phone'     => $phone,
            'password'  => $initialPassword,
            'role'      => 'teacher',
            'linked_id' => $instructorId,
            'is_active' => (int) ($instructor['is_active'] ?? 1),
        ]);

        return [
            'user_id'       => $userId,
            'instructor_id' => $instructorId,
            'username'      => $phone,
            'phone'         => $phone,
            'full_name'     => (string) $instructor['name'],
            'role'          => 'teacher',
            'is_active'     => (bool) ($instructor['is_active'] ?? 1),
            'password'      => $initialPassword,
        ];
    }

    /**
     * Reset a teacher account password (random 8-char password or admin-supplied password).
     * Password is returned ONCE in the response and never logged.
     *
     * @return array<string, mixed>
     */
    public function resetAccountPassword(int $instructorId, ?string $customPassword = null): array
    {
        $instructor = Instructor::findById($instructorId);
        if (!$instructor) {
            throw new ApiException('استاد یافت نشد', 404, 'NOT_FOUND');
        }

        $linkedUser = User::findByLinkedId($instructorId, 'teacher');
        if ($linkedUser === null) {
            throw new ApiException('برای این مدرس حساب کاربری ایجاد نشده است', 404, 'NOT_FOUND');
        }

        if ($customPassword !== null && $customPassword !== '') {
            if (mb_strlen($customPassword) < 6 || mb_strlen($customPassword) > 100) {
                throw new ApiException('رمز عبور باید بین ۶ تا ۱۰۰ کاراکتر باشد', 422, 'VALIDATION_ERROR');
            }
            $newPassword = $customPassword;
        } else {
            $newPassword = PasswordGenerator::generate(8);
        }

        $userId = (int) $linkedUser['id'];
        User::update($userId, ['password' => $newPassword]);
        JwtRevocation::revokeAllForUser($userId);

        return [
            'user_id'       => $userId,
            'instructor_id' => $instructorId,
            'username'      => (string) $linkedUser['username'],
            'phone'         => $linkedUser['phone'] !== null ? (string) $linkedUser['phone'] : null,
            'password'      => $newPassword,
        ];
    }

    private function assertPhoneAvailableForUser(string $phone, ?int $excludeUserId): void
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
     * مسیر نسبی ذخیره‌شده در DB را به URL کامل تبدیل می‌کند
     * تا فرانت آن را نسبت به دامنه‌ی خودش resolve نکند.
     *
     * @param array<string,mixed> $instructor
     * @return array<string,mixed>
     */
    private function hydrate(array $instructor): array
    {
        if (array_key_exists('image_url', $instructor)) {
            $instructor['image_url'] = AssetUrl::fromStorage($instructor['image_url']);
        }
        return $instructor;
    }
}