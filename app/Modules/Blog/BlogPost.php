<?php

namespace App\Modules\Blog;

use App\Core\Database;
use App\Core\Pagination;
use App\Core\Sorting;

class BlogPost
{
    public const ADMIN_SORT_WHITELIST = [
        'published_at' => ['expr' => 'bp.published_at'],
        'title'        => ['expr' => 'bp.title', 'collate' => 'utf8mb4_persian_ci'],
        'views'        => ['expr' => 'bp.views'],
        'status'       => ['expr' => 'bp.is_published'],
    ];

    public static function resolveAdminSort(array $sortParams = []): array
    {
        return Sorting::resolve($sortParams, self::ADMIN_SORT_WHITELIST, 'published_at', 'DESC', 'bp.id');
    }

    private const SELECT_WITH_CATEGORY =
        'SELECT bp.*, bc.name AS category_name, bc.slug AS category_slug
         FROM blog_posts bp
         LEFT JOIN blog_category bc ON bc.id = bp.category_id';

    public static function findAllPublished(int $page, int $perPage): array
    {
        $db = Database::getConnection();
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = Pagination::offset($page, $perPage);
        $stmt = $db->prepare(
            self::SELECT_WITH_CATEGORY . '
             WHERE bp.is_published = 1
             ORDER BY bp.published_at DESC, bp.id DESC LIMIT ? OFFSET ?'
        );
        $stmt->execute([$perPage, $offset]);
        return $stmt->fetchAll();
    }

    public static function countPublished(): int
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT COUNT(*) FROM blog_posts WHERE is_published = 1');
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    public static function findBySlug(string $slug): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            self::SELECT_WITH_CATEGORY . ' WHERE bp.slug = ? AND bp.is_published = 1'
        );
        $stmt->execute([$slug]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    public static function findByCategory(string $category, int $page, int $perPage): array
    {
        $db = Database::getConnection();
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = Pagination::offset($page, $perPage);
        $stmt = $db->prepare(
            'SELECT bp.*, bc.name AS category_name, bc.slug AS category_slug
             FROM blog_posts bp
             INNER JOIN blog_category bc ON bc.id = bp.category_id
             WHERE (bc.slug = ? OR bc.name = ?) AND bp.is_published = 1
             ORDER BY bp.published_at DESC, bp.id DESC LIMIT ? OFFSET ?'
        );
        $stmt->execute([$category, $category, $perPage, $offset]);
        return $stmt->fetchAll();
    }

    public static function countByCategory(string $category): int
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT COUNT(*)
             FROM blog_posts bp
             INNER JOIN blog_category bc ON bc.id = bp.category_id
             WHERE (bc.slug = ? OR bc.name = ?) AND bp.is_published = 1'
        );
        $stmt->execute([$category, $category]);
        return (int) $stmt->fetchColumn();
    }

    public static function findAll(int $page, int $perPage, ?string $orderBy = null): array
    {
        $db = Database::getConnection();
        $perPage = max(1, min(100, $perPage));
        $page = max(1, $page);
        $offset = Pagination::offset($page, $perPage);
        $orderSql = ($orderBy !== null && $orderBy !== '') ? $orderBy : self::resolveAdminSort()['order_by'];
        $stmt = $db->prepare(
            self::SELECT_WITH_CATEGORY . "
             {$orderSql} LIMIT ? OFFSET ?"
        );
        $stmt->execute([$perPage, $offset]);
        return $stmt->fetchAll();
    }

    public static function countAll(): int
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT COUNT(*) FROM blog_posts');
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    public static function findById(int $id): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(self::SELECT_WITH_CATEGORY . ' WHERE bp.id = ?');
        $stmt->execute([$id]);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    public static function findCategoryIdBySlugOrName(string $category): ?int
    {
        $category = trim($category);
        if ($category === '') {
            return null;
        }
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT id FROM blog_category WHERE slug = ? OR name = ? LIMIT 1'
        );
        $stmt->execute([$category, $category]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int) $id : null;
    }

    public static function create(array $data): int
    {
        $db = Database::getConnection();
        $slug = self::makeUniqueSlug($data['slug'] ?? null, (string) ($data['title'] ?? ''));
        $stmt = $db->prepare(
            'INSERT INTO blog_posts (title, slug, excerpt, content, cover_image, category_id, author_name, meta_description, is_published, published_at, views)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
        );
        $isPublished = filter_var($data['is_published'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        $coverImage = isset($data['cover_image']) ? trim((string) $data['cover_image']) : '';
        $authorName = isset($data['author_name']) ? trim((string) $data['author_name']) : '';
        $stmt->execute([
            $data['title'],
            $slug,
            $data['excerpt'] ?? null,
            $data['content'] ?? null,
            $coverImage !== '' ? $coverImage : null,
            self::resolveCategoryId($data),
            $authorName !== '' ? $authorName : null,
            $data['meta_description'] ?? null,
            $isPublished,
            $isPublished ? ($data['published_at'] ?? date('Y-m-d H:i:s')) : null,
        ]);
        return (int) $db->lastInsertId();
    }

    public static function update(int $id, array $data): int
    {
        $db = Database::getConnection();
        $fields = [];
        $values = [];

        if (array_key_exists('is_published', $data)) {
            $data['is_published'] = filter_var($data['is_published'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        if (array_key_exists('category_id', $data) || array_key_exists('category', $data)) {
            $data['category_id'] = self::resolveCategoryId($data);
        }
        if (array_key_exists('cover_image', $data)) {
            $cover = $data['cover_image'] === null ? '' : trim((string) $data['cover_image']);
            $data['cover_image'] = $cover !== '' ? $cover : null;
        }
        if (array_key_exists('author_name', $data)) {
            $author = $data['author_name'] === null ? '' : trim((string) $data['author_name']);
            $data['author_name'] = $author !== '' ? $author : null;
        }
        if (!empty($data['is_published']) && empty($data['published_at'])) {
            $current = $db->prepare('SELECT is_published, published_at FROM blog_posts WHERE id = ?');
            $current->execute([$id]);
            $existing = $current->fetch();
            if ($existing && !(bool) $existing['is_published']) {
                $data['published_at'] = date('Y-m-d H:i:s');
            }
        }

        foreach (['title', 'slug', 'excerpt', 'content', 'cover_image', 'category_id', 'author_name', 'is_published', 'published_at', 'meta_description'] as $field) {
            if (array_key_exists($field, $data)) {
                $fields[] = "{$field} = ?";
                $values[] = $data[$field];
            }
        }

        if (empty($fields)) {
            return 0;
        }

        $values[] = $id;
        $stmt = $db->prepare(
            'UPDATE blog_posts SET ' . implode(', ', $fields) . ' WHERE id = ?'
        );
        $stmt->execute($values);
        return $stmt->rowCount();
    }

    public static function delete(int $id): bool
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('DELETE FROM blog_posts WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public static function getCategories(): array
    {
        $db = Database::getConnection();
        try {
            $stmt = $db->prepare(
                'SELECT bc.id, bc.name, bc.slug, bc.icon, bc.color, bc.description, bc.sort_order,
                        COALESCE(COUNT(bp.id), 0) AS post_count
                 FROM blog_category bc
                 LEFT JOIN blog_posts bp ON bp.category_id = bc.id AND bp.is_published = 1
                 WHERE bc.is_active = 1
                 GROUP BY bc.id, bc.name, bc.slug, bc.icon, bc.color, bc.description, bc.sort_order
                 ORDER BY bc.sort_order ASC, bc.name ASC'
            );
            $stmt->execute();
            $rows = $stmt->fetchAll();
            return array_map(static function (array $row): array {
                $row['id'] = (int) $row['id'];
                $row['sort_order'] = (int) ($row['sort_order'] ?? 0);
                $row['post_count'] = (int) ($row['post_count'] ?? 0);
                return $row;
            }, $rows);
        } catch (\Exception $e) {
            return [];
        }
    }

    public static function incrementViews(int $id): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('UPDATE blog_posts SET views = views + 1 WHERE id = ?');
        $stmt->execute([$id]);
    }

    private static function resolveCategoryId(array $data): ?int
    {
        if (array_key_exists('category_id', $data)) {
            $normalized = self::normalizeCategoryId($data['category_id']);
            if ($normalized !== null) {
                return $normalized;
            }
        }
        if (array_key_exists('category', $data) && $data['category'] !== null && $data['category'] !== '') {
            $raw = trim((string) $data['category']);
            if (ctype_digit($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
            return self::findCategoryIdBySlugOrName($raw);
        }
        return null;
    }

    private static function normalizeCategoryId($value): ?int
    {
        if ($value === null || $value === '' || (int) $value <= 0) {
            return null;
        }
        return (int) $value;
    }

    private static function makeUniqueSlug(?string $slug, string $title): string
    {
        $trimmed = $slug !== null ? trim($slug) : '';
        $slug = $trimmed !== '' ? $trimmed : self::slugify($title);
        if ($slug === '') {
            $slug = 'post-' . time();
        }
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT COUNT(*) FROM blog_posts WHERE slug = ?');
        $stmt->execute([$slug]);
        $count = (int) $stmt->fetchColumn();

        if ($count === 0) {
            return $slug;
        }

        $counter = 1;
        while (true) {
            $newSlug = $slug . '-' . $counter;
            $stmt = $db->prepare('SELECT COUNT(*) FROM blog_posts WHERE slug = ?');
            $stmt->execute([$newSlug]);
            if ((int) $stmt->fetchColumn() === 0) {
                return $newSlug;
            }
            $counter++;
        }
    }

    private static function slugify(string $text): string
    {
        $text = trim($text);
        $text = preg_replace('/[^\p{L}\p{N}\s\-]/u', '', $text) ?? '';
        $text = preg_replace('/\s+/', '-', $text) ?? '';
        $text = trim($text, '-');
        return mb_strtolower($text, 'UTF-8');
    }
}
