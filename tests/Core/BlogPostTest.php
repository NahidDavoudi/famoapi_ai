<?php

namespace Tests\Core;

use App\Core\Database;
use App\Modules\Blog\BlogPost;
use PDO;
use PHPUnit\Framework\TestCase;

class BlogPostTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Database::setConnection($this->db);
        $this->db->exec('CREATE TABLE blog_category (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            slug TEXT NOT NULL,
            icon TEXT,
            color TEXT,
            description TEXT,
            sort_order INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1
        )');
        $this->db->exec('CREATE TABLE blog_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT,
            slug TEXT,
            excerpt TEXT,
            content TEXT,
            cover_image TEXT,
            category_id INTEGER,
            author_name TEXT,
            meta_description TEXT,
            is_published INTEGER,
            published_at TEXT,
            views INTEGER DEFAULT 0
        )');
        $this->db->exec("INSERT INTO blog_category (id, name, slug, sort_order, is_active) VALUES (1, 'ریاضی', 'math', 1, 1)");
        $this->db->exec("INSERT INTO blog_category (id, name, slug, sort_order, is_active) VALUES (2, 'روش مطالعه', 'study-methods', 2, 1)");
    }

    protected function tearDown(): void
    {
        Database::reset();
        parent::tearDown();
    }

    public function testCategoryLookupMatchesBothSlugAndName(): void
    {
        $this->db->exec("INSERT INTO blog_posts (title, slug, category_id, is_published, published_at) VALUES
            ('Math Post', 'math-post', 1, 1, '2026-01-01'),
            ('Draft Math', 'draft-math', 1, 0, NULL),
            ('Study Post', 'study-post', 2, 1, '2026-01-02')");

        self::assertSame(1, BlogPost::countByCategory('math'));
        self::assertSame(['math-post'], array_column(BlogPost::findByCategory('math', 1, 20), 'slug'));

        self::assertSame(1, BlogPost::countByCategory('روش مطالعه'));
        self::assertSame(['study-post'], array_column(BlogPost::findByCategory('روش مطالعه', 1, 20), 'slug'));
    }

    public function testCreateResolvesCategoryStringAndStoresAuthorName(): void
    {
        $id = BlogPost::create([
            'title' => 'مقاله نمونه ریاضی',
            'category' => 'study-methods',
            'author_name' => '  دکتر محمد موسوی  ',
            'is_published' => true,
        ]);

        $post = BlogPost::findById($id);
        self::assertSame(2, (int) $post['category_id']);
        self::assertSame('روش مطالعه', $post['category_name']);
        self::assertSame('دکتر محمد موسوی', $post['author_name']);
        self::assertSame('مقاله-نمونه-ریاضی', $post['slug']);
    }

    public function testCreateDraftHasNoPublicationTimestampAndNormalizesFalseToZero(): void
    {
        $id = BlogPost::create(['title' => 'Draft', 'is_published' => false]);
        $draft = BlogPost::findById($id);

        self::assertSame(0, (int) $draft['is_published']);
        self::assertNull($draft['published_at']);
    }

    public function testEditingPublishedPostUpdatesAuthorAndCategoryWithoutResettingTimestamp(): void
    {
        $this->db->exec("INSERT INTO blog_posts (id, title, slug, category_id, author_name, is_published, published_at) VALUES (1, 'Published', 'published', 1, 'نویسنده اول', 1, '2025-01-01 10:00:00')");

        BlogPost::update(1, [
            'title' => 'Corrected title',
            'category' => 'روش مطالعه',
            'author_name' => 'نویسنده دوم',
            'is_published' => true,
        ]);

        $updated = BlogPost::findById(1);
        self::assertSame('2025-01-01 10:00:00', $updated['published_at']);
        self::assertSame(2, (int) $updated['category_id']);
        self::assertSame('نویسنده دوم', $updated['author_name']);
    }

    public function testScheduledPostsAreHiddenFromPublicQueriesUntilDue(): void
    {
        $this->db->exec("INSERT INTO blog_posts (title, slug, category_id, is_published, published_at) VALUES
            ('Live Post', 'live-post', 1, 1, '2026-12-27 09:00:00'),
            ('Exact Due Post', 'due-now', 1, 1, '2026-12-27 10:00:00'),
            ('Future Post', 'future-post', 1, 1, '2026-12-28 06:30:00'),
            ('Later Future Post', 'later-future', 2, 1, '2026-12-29 06:30:00'),
            ('Draft Post', 'draft-post', 1, 0, NULL)");

        $now = '2026-12-27 10:00:00';
        self::assertSame(2, BlogPost::countPublished($now));
        self::assertSame(['due-now', 'live-post'], array_column(BlogPost::findAllPublished(1, 20, $now), 'slug'));
        self::assertNotNull(BlogPost::findBySlug('due-now', $now));
        self::assertNull(BlogPost::findBySlug('future-post', $now));
        self::assertSame(2, BlogPost::countByCategory('math', $now));
        self::assertSame(0, BlogPost::countByCategory('study-methods', $now));

        $categories = BlogPost::getCategories($now);
        self::assertSame(2, $categories[0]['post_count']);
        self::assertSame(0, $categories[1]['post_count']);
        self::assertSame('2026-12-28 06:30:00', BlogPost::nextScheduledPublishAt($now));

        // Once the scheduled time arrives, it becomes visible automatically.
        $after = '2026-12-28 06:30:00';
        self::assertSame(3, BlogPost::countPublished($after));
        self::assertNotNull(BlogPost::findBySlug('future-post', $after));
        self::assertSame('2026-12-29 06:30:00', BlogPost::nextScheduledPublishAt($after));
    }

    public function testNormalizePublishedAtConvertsOffsetToUtcAndRejectsInvalidValues(): void
    {
        self::assertSame('2026-12-28 06:30:00', BlogPost::normalizePublishedAt('2026-12-28T10:00:00+03:30'));
        self::assertSame('2026-12-28 06:30:00', BlogPost::normalizePublishedAt('2026-12-28T06:30:00Z'));
        self::assertSame('2026-12-28 06:30:00', BlogPost::normalizePublishedAt('2026-12-28 06:30:00'));
        self::assertNull(BlogPost::normalizePublishedAt(''));
        self::assertNull(BlogPost::normalizePublishedAt(null));

        $this->expectException(\InvalidArgumentException::class);
        BlogPost::normalizePublishedAt('2026-02-31T10:00:00+03:30');
    }

    public function testCreateAndUpdateScheduledPostStoresNormalizedUtcTimestamp(): void
    {
        $id = BlogPost::create([
            'title' => 'مقاله زمان‌بندی‌شده',
            'is_published' => true,
            'published_at' => '2026-12-28T10:00:00+03:30',
        ]);
        $post = BlogPost::findById($id);
        self::assertSame(1, (int) $post['is_published']);
        self::assertSame('2026-12-28 06:30:00', $post['published_at']);

        // Rescheduling to a later time updates published_at cleanly.
        BlogPost::update($id, [
            'published_at' => '2026-12-29T14:15:00+03:30',
        ]);
        self::assertSame('2026-12-29 10:45:00', BlogPost::findById($id)['published_at']);

        // Switching back to draft clears published_at.
        BlogPost::update($id, [
            'is_published' => false,
            'published_at' => null,
        ]);
        $draft = BlogPost::findById($id);
        self::assertSame(0, (int) $draft['is_published']);
        self::assertNull($draft['published_at']);
    }
}
