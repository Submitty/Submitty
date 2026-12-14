<?php

namespace tests\app\controllers\forum;

use app\controllers\forum\ForumController;
use app\entities\forum\Category;
use app\entities\forum\Post;
use app\entities\forum\PostAttachment;
use app\entities\forum\Thread;
use app\entities\UserEntity;
use app\libraries\Core;
use app\libraries\NotificationFactory;
use app\libraries\Output;
use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\models\Config;
use app\models\DateTimeFormat;
use app\models\User;
use app\repositories\forum\CategoryRepository;
use app\repositories\forum\PostRepository;
use app\repositories\forum\ThreadRepository;
use Doctrine\Common\Collections\ArrayCollection;
use phpmock\phpunit\PHPMock;
use tests\BaseUnitTest;

class ForumControllerTester extends BaseUnitTest {
    use PHPMock;
    public function tearDown(): void {
        $_POST = [];
        parent::tearDown();
    }

    private function createControllerWithCapturedStats(array $deleted_post_counts, ?User $submitty_user): array {
        $core = new Core();

        $config = $this->createMockModel(Config::class);
        $config->method('getTimezone')->willReturn(new \DateTimeZone("America/New_York"));
        $core->setConfig($config);

        $queries = $this->createMock(DatabaseQueries::class);
        $queries->method('getPosts')->willReturn([]);
        $queries->method('getUpDucks')->willReturn([]);
        $queries->method('getSubmittyUser')->willReturn($submitty_user);
        $core->setQueries($queries);

        $course_db = new class ($deleted_post_counts) extends AbstractDatabase {
            private array $deleted_post_counts;
            public string $last_query = '';

            public function __construct(array $deleted_post_counts) {
                parent::__construct([]);
                $this->deleted_post_counts = $deleted_post_counts;
            }

            public function getConnectionDetails(): array {
                return [];
            }

            public function fromDatabaseToPHPArray($text, $parse_bools = false, $start = 0, &$end = null): array {
                return [];
            }

            public function fromPHPToDatabaseArray($array): string {
                return '{}';
            }

            public function query($query, $parameters = []): void {
                $this->last_query = $query;
            }

            public function rows(): array {
                return $this->deleted_post_counts;
            }
        };
        $core->setCourseDatabase($course_db);

        $output = new class ($core) extends Output {
            public ?array $rendered_output = null;

            public function renderOutput($view, string $function, ...$args) {
                $this->rendered_output = [
                    'view' => $view,
                    'function' => $function,
                    'args' => $args,
                ];
                return null;
            }
        };
        $core->setOutput($output);

        return [new ForumController($core), $output, $course_db];
    }

    public function testShowStatsIncludesUserWithOnlyDeletedPosts(): void {
        $user = $this->createMockModel(User::class);
        $user->method('getDisplayedGivenName')->willReturn('Deleted');
        $user->method('getDisplayedFamilyName')->willReturn('User');

        [$controller, $output, $course_db] = $this->createControllerWithCapturedStats(
            [
                ['author_user_id' => 'deleted_only', 'num_deleted_posts' => '2'],
            ],
            $user
        );

        $controller->showStats();

        $this->assertNotNull($output->rendered_output);
        $this->assertSame('forum\\ForumThread', $output->rendered_output['view']);
        $this->assertSame('statPage', $output->rendered_output['function']);
        $this->assertStringContainsString('GROUP BY author_user_id', $course_db->last_query);

        $users = $output->rendered_output['args'][0];
        $this->assertCount(1, $users);
        $this->assertArrayHasKey('deleted_only', $users);
        $this->assertSame('Deleted', $users['deleted_only']['given_name']);
        $this->assertSame('User', $users['deleted_only']['family_name']);
        $this->assertSame(2, $users['deleted_only']['num_deleted_posts']);
        $this->assertSame(0, $users['deleted_only']['total_threads']);
        $this->assertSame(0, $users['deleted_only']['total_upducks']);
        $this->assertSame([], $users['deleted_only']['posts']);
        $this->assertSame([], $users['deleted_only']['id']);
        $this->assertSame([], $users['deleted_only']['timestamps']);
        $this->assertSame([], $users['deleted_only']['thread_id']);
        $this->assertSame([], $users['deleted_only']['thread_title']);
    }

    private function createSinglePostController(bool $access_grading, Post $post): array {
        $_POST = ['post_id' => '5', 'reply_level' => '1', 'post_box_id' => '1'];
        $core = $this->createMockCore([], ['access_grading' => $access_grading]);
        $repo = $this->createMock(PostRepository::class);
        $repo->method('getPostDetail')->willReturn($post);
        $core->getCourseEntityManager()->method('getRepository')->willReturn($repo);
        return [new ForumController($core), $core];
    }

    public function testGetSinglePostHidesDeletedPostFromStudents(): void {
        $post = $this->createMock(Post::class);
        $post->method('isDeleted')->willReturn(true);
        $post->expects($this->never())->method('setReplyLevel');
        [$controller, $core] = $this->createSinglePostController(false, $post);

        $controller->getSinglePost();

        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Invalid post id : 5', $response['message']);
    }

    public function testGetSinglePostShowsDeletedPostToGraders(): void {
        // Stop at the first step after the access check, so the test doesn't need to render the post
        $post = $this->createMock(Post::class);
        $post->method('isDeleted')->willReturn(true);
        $post->expects($this->once())->method('setReplyLevel')->willThrowException(new \RuntimeException('post loaded'));
        [$controller] = $this->createSinglePostController(true, $post);

        $this->expectExceptionMessage('post loaded');
        $controller->getSinglePost();
    }

    public function testGetSinglePostShowsLivePostToStudents(): void {
        $post = $this->createMock(Post::class);
        $post->method('isDeleted')->willReturn(false);
        $post->expects($this->once())->method('setReplyLevel')->willThrowException(new \RuntimeException('post loaded'));
        [$controller] = $this->createSinglePostController(false, $post);

        $this->expectExceptionMessage('post loaded');
        $controller->getSinglePost();
    }

    private function setPrivateProperty(object $obj, string $name, mixed $value): void {
        $ref = new \ReflectionClass($obj);
        while (!$ref->hasProperty($name)) {
            $ref = $ref->getParentClass();
            if ($ref === false) {
                throw new \RuntimeException("Property {$name} not found");
            }
        }
        $prop = $ref->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function makeCategory(int $id, string $desc): Category {
        $cat = (new \ReflectionClass(Category::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($cat, 'category_id', $id);
        $this->setPrivateProperty($cat, 'category_desc', $desc);
        return $cat;
    }

    /**
     * @param array<int, Category> $initial_categories
     * @param array<int, Category> $all_categories
     * @return array{0: ForumController, 1: Core, 2: Thread, 3: Post, 4: NotificationFactory&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function createAlterPostFixture(
        array $initial_categories,
        array $all_categories,
        bool $edit_first_post = true,
        bool $with_attachment = false
    ): array {
        $tz = new \DateTimeZone('America/New_York');
        $author = (new \ReflectionClass(UserEntity::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($author, 'user_id', 'instructor');

        $thread = (new \ReflectionClass(Thread::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($thread, 'id', 1);
        $this->setPrivateProperty($thread, 'title', 'Original Title');
        $this->setPrivateProperty($thread, 'author', $author);
        $this->setPrivateProperty($thread, 'status', 0);
        $this->setPrivateProperty($thread, 'deleted', false);
        // Include non-zero seconds to verify comparison uses the forum form's precision
        $this->setPrivateProperty($thread, 'lock_thread_date', new \DateTime('2026-12-20 10:30:45', $tz));
        $this->setPrivateProperty($thread, 'pinned_expiration', new \DateTime('2026-12-25 14:15:30', $tz));
        $this->setPrivateProperty($thread, 'categories', new ArrayCollection($initial_categories));

        $sentinel_parent = (new \ReflectionClass(Post::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($sentinel_parent, 'id', -1);

        $first_post = (new \ReflectionClass(Post::class))->newInstanceWithoutConstructor();
        $this->setPrivateProperty($first_post, 'id', 10);
        $this->setPrivateProperty($first_post, 'thread', $thread);
        $this->setPrivateProperty($first_post, 'parent', $sentinel_parent);
        $this->setPrivateProperty($first_post, 'author', $author);
        $this->setPrivateProperty($first_post, 'content', 'Original content');
        $this->setPrivateProperty($first_post, 'anonymous', false);
        $this->setPrivateProperty($first_post, 'deleted', false);
        $this->setPrivateProperty($first_post, 'render_markdown', false);
        $this->setPrivateProperty($first_post, 'history', new ArrayCollection());
        $this->setPrivateProperty($first_post, 'attachments', new ArrayCollection());
        $this->setPrivateProperty($first_post, 'children', new ArrayCollection());
        if ($with_attachment) {
            $first_post->addAttachment('screenshot.png', 1);
        }

        $posts = [$first_post];
        $target_post = $first_post;
        if (!$edit_first_post) {
            $reply_post = (new \ReflectionClass(Post::class))->newInstanceWithoutConstructor();
            $this->setPrivateProperty($reply_post, 'id', 11);
            $this->setPrivateProperty($reply_post, 'thread', $thread);
            $this->setPrivateProperty($reply_post, 'parent', $first_post);
            $this->setPrivateProperty($reply_post, 'author', $author);
            $this->setPrivateProperty($reply_post, 'content', 'Reply content');
            $this->setPrivateProperty($reply_post, 'anonymous', false);
            $this->setPrivateProperty($reply_post, 'deleted', false);
            $this->setPrivateProperty($reply_post, 'render_markdown', false);
            $this->setPrivateProperty($reply_post, 'history', new ArrayCollection());
            $this->setPrivateProperty($reply_post, 'attachments', new ArrayCollection());
            $this->setPrivateProperty($reply_post, 'children', new ArrayCollection());
            $this->setPrivateProperty($first_post, 'children', new ArrayCollection([$reply_post]));
            $posts[] = $reply_post;
            $target_post = $reply_post;
        }
        $this->setPrivateProperty($thread, 'posts', new ArrayCollection($posts));

        $core = $this->createMockCore(
            ['semester' => 'f26', 'course' => 'csci1100', 'base_url' => 'http://localhost'],
            ['access_admin' => true, 'user_id' => 'instructor'],
            [],
            ['forum.modify_post']
        );
        $date_time_format = $this->createMock(DateTimeFormat::class);
        $date_time_format->method('getFormat')->with('forum')->willReturn('n/j/Y g:i A');
        $core->getConfig()->method('getDateTimeFormat')->willReturn($date_time_format);
        $core->getConfig()->method('getWebsocketPort')->willReturn(65535);
        $core->getConfig()->method('getSecretSession')->willReturn('secret');
        $core->method('getFullCourseName')->willReturn('CSCI 1100');
        $core->method('buildCourseUrl')->willReturn('http://localhost/courses/f26/csci1100/forum/threads/1');
        $core->getUser()->method('getUsableTimeZone')->willReturn($tz);

        $notification_factory = $this->createMock(NotificationFactory::class);
        $core->method('getNotificationFactory')->willReturn($notification_factory);

        $thread_repo = $this->createMock(ThreadRepository::class);
        $thread_repo->method('getThreadDetail')->willReturn($thread);

        $cat_repo = $this->createMock(CategoryRepository::class);
        $cat_repo->method('getCategories')->willReturn($all_categories);
        $cat_repo->method('findBy')->willReturnCallback(
            function (array $criteria) use ($all_categories): array {
                $ids = $criteria['category_id'] ?? [];
                return array_values(array_filter(
                    $all_categories,
                    fn(Category $cat): bool => in_array($cat->getId(), $ids, true)
                ));
            }
        );

        $em = $core->getCourseEntityManager();
        $em->method('getRepository')->willReturnMap([
            [Thread::class, $thread_repo],
            [Category::class, $cat_repo],
        ]);
        $em->method('find')->willReturn($author);

        return [new ForumController($core), $core, $thread, $target_post, $notification_factory];
    }

    private function mockAlterPostFilterInput(array $post_values): void {
        $filter_input = $this->getFunctionMock('app\\controllers\\forum', 'filter_input');
        $filter_input->expects($this->any())->willReturnCallback(
            function (int $type, string $var_name, int $filter = FILTER_DEFAULT) use ($post_values): mixed {
                if ($type !== INPUT_POST || !array_key_exists($var_name, $post_values)) {
                    return null;
                }
                return filter_var($post_values[$var_name], $filter);
            }
        );
    }

    public function testAlterPostSkipsNotificationOnCategoryOnlyEdit(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, $thread, , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2]);
        $notification_factory->expects($this->never())->method('onPostModified');
        $core->getCourseEntityManager()->expects($this->once())->method('flush');

        $_POST = [
            'cat' => ['2'],
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Original Title',
            'thread_status' => '0',
            'lock_thread_date' => '12/20/2026 10:30 AM',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => 'Original content',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
        $this->assertSame('edit_thread', $response['data']['type']);
        $this->assertCount(1, $thread->getCategories());
        $this->assertSame(2, $thread->getCategories()->first()->getId());
    }

    public function testAlterPostSendsNotificationWhenTitleAlsoChanges(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, , , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2]);
        $notification_factory->expects($this->once())->method('onPostModified');

        $_POST = [
            'cat' => ['2'],
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Updated Title',
            'thread_status' => '0',
            'lock_thread_date' => '12/20/2026 10:30 AM',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => 'Original content',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
    }

    public function testAlterPostSendsNotificationWhenContentAlsoChanges(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, , , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2]);
        $notification_factory->expects($this->once())->method('onPostModified');

        $_POST = [
            'cat' => ['2'],
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Original Title',
            'thread_status' => '0',
            'lock_thread_date' => '12/20/2026 10:30 AM',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => 'Updated content',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
    }

    public function testAlterPostSendsNotificationWhenAttachmentDeleted(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, , , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2], true, true);
        $notification_factory->expects($this->once())->method('onPostModified');

        $_POST = [
            'cat' => ['2'],
            'deleted_attachments' => '["screenshot.png"]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Original Title',
            'thread_status' => '0',
            'lock_thread_date' => '12/20/2026 10:30 AM',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => 'Original content',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
    }

    public function testAlterPostSendsNotificationWhenCategoriesUnchanged(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, , , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2]);
        $notification_factory->expects($this->once())->method('onPostModified');

        $_POST = [
            'cat' => ['1'],
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Original Title',
            'thread_status' => '0',
            'lock_thread_date' => '12/20/2026 10:30 AM',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => 'Original content',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
    }

    public function testAlterPostSendsNotificationWhenEditingReplyPost(): void {
        $cat1 = $this->makeCategory(1, 'General');
        [$controller, $core, , , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1], false);
        $notification_factory->expects($this->once())->method('onPostModified');

        $_POST = [
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '11',
            'edit_thread_id' => '1',
            'thread_post_content' => 'Updated reply',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
        $this->assertSame('edit_post', $response['data']['type']);
    }

    public function testAlterPostSendsNotificationWhenLockDateSecondsChange(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, $thread, , $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2]);
        $this->setPrivateProperty($thread, 'lock_thread_date', new \DateTime('2026-12-20 10:30:00', new \DateTimeZone('America/New_York')));
        $notification_factory->expects($this->once())->method('onPostModified');

        $_POST = [
            'cat' => ['2'],
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Original Title',
            'thread_status' => '0',
            'lock_thread_date' => '2026-12-20 10:30:45',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => 'Original content',
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
    }

    public function testAlterPostSkipsNotificationOnCategoryOnlyEditWithCrLfContent(): void {
        $cat1 = $this->makeCategory(1, 'General');
        $cat2 = $this->makeCategory(2, 'Homework');
        [$controller, $core, , $post, $notification_factory] = $this->createAlterPostFixture([$cat1], [$cat1, $cat2]);
        $post->setContent("Line 1\nLine 2");
        $notification_factory->expects($this->never())->method('onPostModified');

        $_POST = [
            'cat' => ['2'],
            'deleted_attachments' => '[]',
        ];
        $this->mockAlterPostFilterInput([
            'edit_post_id' => '10',
            'edit_thread_id' => '1',
            'title' => 'Original Title',
            'thread_status' => '0',
            'lock_thread_date' => '12/20/2026 10:30 AM',
            'expirationDate' => '12/25/2026 2:15 PM',
            'thread_post_content' => "Line 1\r\nLine 2",
            'markdown_status' => '0',
        ]);

        $controller->alterPost();
        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('success', $response['status']);
    }
}
