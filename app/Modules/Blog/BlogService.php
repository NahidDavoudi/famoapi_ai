<?php

namespace App\Modules\Blog;

use App\Core\ApiException;
use App\Core\AssetUrl;
use App\Core\Cache;
use App\Core\Pagination;
use App\Core\Sorting;
use App\Core\Storage;
use Psr\Http\Message\UploadedFileInterface;

class BlogService
{
    private const GROUP = 'public';
    private const TTL = 600;
    private const MAX_CACHED_PAGE = 10;
    private const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'jfif', 'png', 'webp'];

    // ── خواندن ──

    public function getPublishedPosts(int $page, int $perPage): array
    {
        $page = max($page, 1);
        $perPage = min(max($perPage, 1), 50);
        $ttl = $this->getPublicCacheTtl(self::TTL);

        $load = function () use ($page, $perPage) {
            $total = BlogPost::countPublished();
            $pagination = Pagination::build($page, $perPage, $total);
            $posts = BlogPost::findAllPublished($pagination['page'], $pagination['per_page']);
            return [
                'posts' => $posts,
                'pagination' => $pagination,
            ];
        };

        $result = $page > self::MAX_CACHED_PAGE
            ? $load()
            : Cache::remember(self::GROUP, "blog_posts:0:{$page}:{$perPage}", $ttl, $load);

        $result['posts'] = array_map([$this, 'hydratePost'], $result['posts']);
        return $result;
    }

    public function getPostsByCategory(string $category, int $page, int $perPage): array
    {
        $page = max($page, 1);
        $perPage = min(max($perPage, 1), 50);
        $categoryKey = $category === '' ? 'all' : $category;
        $ttl = $this->getPublicCacheTtl(self::TTL);

        $load = function () use ($category, $page, $perPage) {
            $total = BlogPost::countByCategory($category);
            $pagination = Pagination::build($page, $perPage, $total);
            $posts = BlogPost::findByCategory($category, $pagination['page'], $pagination['per_page']);
            return [
                'posts' => $posts,
                'pagination' => $pagination,
            ];
        };

        $result = $page > self::MAX_CACHED_PAGE
            ? $load()
            : Cache::remember(self::GROUP, "blog_posts:{$categoryKey}:{$page}:{$perPage}", $ttl, $load);

        $result['posts'] = array_map([$this, 'hydratePost'], $result['posts']);
        return $result;
    }

    public function getPost(string $slug): ?array
    {
        $post = Cache::remember(self::GROUP, "blog_post:{$slug}", self::TTL, function () use ($slug) {
            return BlogPost::findBySlug($slug);
        });

        if ($post) {
            $postId = (int) $post['id'];
            BlogPost::incrementViews($postId);
            $addedViews = 1;
            if (\App\Core\RedisClient::isAvailable()) {
                $redisViews = \App\Core\RedisClient::incr("blog_post_views:{$postId}");
                if ($redisViews !== null && $redisViews > 0) {
                    \App\Core\RedisClient::expire("blog_post_views:{$postId}", self::TTL);
                    $addedViews = $redisViews;
                }
            }
            $post['views'] = (int) ($post['views'] ?? 0) + $addedViews;
            return $this->hydratePost($post);
        }
        return null;
    }

    public function getCategories(): array
    {
        $ttl = $this->getPublicCacheTtl(self::TTL);
        return Cache::remember(self::GROUP, 'blog_category', $ttl, function () {
            return ['categories' => BlogPost::getCategories()];
        });
    }

    /**
     * Returns a cache TTL capped to the next scheduled blog post's publish time
     * so scheduled articles appear right on time without waiting for stale cache expiry.
     */
    public function getPublicCacheTtl(int $maxTtl = self::TTL): int
    {
        $maxTtl = max(1, $maxTtl);
        try {
            $next = BlogPost::nextScheduledPublishAt();
            if ($next === null) {
                return $maxTtl;
            }
            $nextDt = new \DateTimeImmutable($next, new \DateTimeZone('UTC'));
            $diff = $nextDt->getTimestamp() - time();
            if ($diff > 0 && $diff < $maxTtl) {
                return max(1, $diff + 1);
            }
        } catch (\Throwable) {
            // Fall back to default TTL if scheduling lookup fails.
        }
        return $maxTtl;
    }

    public function getAllPosts(int $page, int $perPage, array $sortParams = []): array
    {
        $total = BlogPost::countAll();
        $pagination = Pagination::build($page, $perPage, $total);
        $sort = BlogPost::resolveAdminSort($sortParams);
        $posts = BlogPost::findAll($pagination['page'], $pagination['per_page'], $sort['order_by']);
        $posts = array_map([$this, 'hydratePost'], $posts);
        return [
            'posts' => $posts,
            'pagination' => Sorting::attachToPagination($pagination, $sort),
        ];
    }

    public function getPostById(int $id): ?array
    {
        $post = BlogPost::findById($id);
        return $post ? $this->hydratePost($post) : null;
    }

    // ── نوشتن ──

    /**
     * آپلود تصویر برای بدنه یا کاور مقاله (فقط تصاویر JPG/PNG/WebP).
     *
     * @return array{path:string,url:string|null}
     */
    public function uploadImage(UploadedFileInterface $file): array
    {
        $this->assertImageFile($file);
        $path = Storage::upload($file, 'blog');
        return [
            'path' => $path,
            'url'  => AssetUrl::fromStorage($path),
        ];
    }

    public function createPost(array $data): array
    {
        if (empty($data['title'])) {
            throw new ApiException('عنوان پست الزامی است', 422, 'VALIDATION_ERROR');
        }

        $newPath = null;
        if (!empty($data['cover_image_file'])) {
            if ($data['cover_image_file'] instanceof UploadedFileInterface) {
                $this->assertImageFile($data['cover_image_file']);
            }
            $newPath = Storage::upload($data['cover_image_file'], 'blog');
            $data['cover_image'] = $newPath;
            unset($data['cover_image_file']);
        } elseif (array_key_exists('cover_image', $data)) {
            $data['cover_image'] = $this->normalizeStoredCoverPath($data['cover_image']);
        }

        try {
            $id = BlogPost::create($data);
        } catch (\Throwable $e) {
            if ($newPath !== null) {
                Storage::delete($newPath);
            }
            throw $e;
        }

        Cache::flushGroup(self::GROUP);

        return ['post' => $this->getPostById($id)];
    }

    public function updatePost(int $id, array $data): array
    {
        $post = BlogPost::findById($id);
        if (!$post) {
            throw new ApiException('پست مورد نظر یافت نشد', 404, 'NOT_FOUND');
        }

        $oldCover = $post['cover_image'] ?? null;
        $newPath  = null;
        $clearCover = false;

        if (!empty($data['cover_image_file'])) {
            if ($data['cover_image_file'] instanceof UploadedFileInterface) {
                $this->assertImageFile($data['cover_image_file']);
            }
            $newPath = Storage::upload($data['cover_image_file'], 'blog', $id);
            $data['cover_image'] = $newPath;
            unset($data['cover_image_file']);
        } elseif (array_key_exists('cover_image', $data)) {
            $normalized = $this->normalizeStoredCoverPath($data['cover_image']);
            $data['cover_image'] = $normalized;
            if ($normalized === null && !empty($oldCover)) {
                $clearCover = true;
            }
        }

        try {
            BlogPost::update($id, $data);
        } catch (\Throwable $e) {
            if ($newPath !== null) {
                Storage::delete($newPath);
            }
            throw $e;
        }

        // پاک‌سازی کاور قبلی اگر فایل محلی بود (نه URL خارجی)
        if (($newPath !== null || $clearCover) && $oldCover && $this->isLocalRelativePath($oldCover)) {
            Storage::delete($oldCover);
        }

        Cache::flushGroup(self::GROUP);

        return ['post' => $this->getPostById($id)];
    }

    public function deletePost(int $id): void
    {
        $post = BlogPost::findById($id);
        if (!$post) {
            throw new ApiException('پست مورد نظر یافت نشد', 404, 'NOT_FOUND');
        }

        $cover = $post['cover_image'] ?? null;

        if (!BlogPost::delete($id)) {
            throw new ApiException('خطا در حذف پست', 500, 'INTERNAL_ERROR');
        }

        if ($cover && $this->isLocalRelativePath($cover)) {
            Storage::delete($cover);
        }

        Cache::flushGroup(self::GROUP);
    }

    // ── Helpers ──

    private function assertImageFile(UploadedFileInterface $file): void
    {
        $name = $file->getClientFilename() ?? '';
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_IMAGE_EXTENSIONS, true)) {
            throw new ApiException('فقط تصاویر با فرمت JPG، PNG یا WebP مجاز هستند', 422, 'VALIDATION_ERROR');
        }
    }

    private function isLocalRelativePath(string $path): bool
    {
        return !preg_match('#^(https?:)?//#i', $path);
    }

    private function normalizeStoredCoverPath(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }
        $assetBase = rtrim((string) ($_ENV['ASSET_URL'] ?? ''), '/');
        if ($assetBase !== '' && str_starts_with($trimmed, $assetBase . '/uploads/')) {
            return ltrim(substr($trimmed, strlen($assetBase . '/uploads/')), '/');
        }
        return $trimmed;
    }

    /**
     * مسیر نسبی ذخیره‌شده در DB را به URL کامل تبدیل می‌کند
     * و فیلد category را برای سازگاری با فرانت‌اند پر می‌کند.
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    private function hydratePost(array $post): array
    {
        if (!empty($post['cover_image'])) {
            $post['cover_image'] = AssetUrl::fromStorage($post['cover_image']);
        }
        if (empty($post['category']) && !empty($post['category_name'])) {
            $post['category'] = $post['category_name'];
        }
        if (array_key_exists('category_id', $post) && $post['category_id'] !== null) {
            $post['category_id'] = (int) $post['category_id'];
        }
        if (array_key_exists('views', $post)) {
            $post['views'] = (int) $post['views'];
        }
        $post['publish_status'] = $this->resolvePublishStatus($post);
        return $post;
    }

    /**
     * @param array<string,mixed> $post
     */
    private function resolvePublishStatus(array $post): string
    {
        $isPublished = (bool) ($post['is_published'] ?? $post['published'] ?? false);
        if (!$isPublished) {
            return 'draft';
        }
        $rawPublishedAt = $post['published_at'] ?? null;
        if (is_string($rawPublishedAt) && trim($rawPublishedAt) !== '') {
            try {
                $utc = new \DateTimeZone('UTC');
                $publishedDt = new \DateTimeImmutable($rawPublishedAt, $utc);
                if ($publishedDt->getTimestamp() > time()) {
                    return 'scheduled';
                }
            } catch (\Throwable) {
                // Keep default published status if stored date is unparseable.
            }
        }
        return 'published';
    }
}
