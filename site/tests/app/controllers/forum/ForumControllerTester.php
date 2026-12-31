<?php

namespace tests\app\controllers\forum;

use app\controllers\forum\ForumController;
use app\entities\forum\Category;
use app\entities\forum\Post;
use app\entities\forum\Thread;
use app\libraries\Core;
use app\libraries\Output;
use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\models\Config;
use app\models\User;
use app\repositories\forum\PostRepository;
use Doctrine\Common\Collections\ArrayCollection;
use tests\BaseUnitTest;

class ForumControllerTester extends BaseUnitTest {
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

    public static function categoryDateProvider(): array {
        return [
            'future date on a used category' => ['+30 days', true, false],
            'future date on an unused category' => ['+30 days', false, true],
            'past date on a used category' => ['-30 days', true, true],
        ];
    }

    /**
     * @dataProvider categoryDateProvider
     */
    public function testEditCategoryVisibleDate(string $offset, bool $has_threads, bool $saved): void {
        $_POST = ['category_id' => '8', 'visibleDate' => (new \DateTime($offset))->format('Y-m-d')];
        $core = $this->createMockCore([], ['access_admin' => true]);
        $core->getUser()->method('getUsableTimeZone')->willReturn(new \DateTimeZone('America/New_York'));
        $category = $this->createMock(Category::class);
        $category->method('getThreads')->willReturn(new ArrayCollection($has_threads ? [$this->createMock(Thread::class)] : []));
        $core->getCourseEntityManager()->method('find')->with(Category::class, 8)->willReturn($category);
        $core->getQueries()->expects($saved ? $this->once() : $this->never())->method('editCategory');

        $response = (new ForumController($core))->editCategory();

        $this->assertSame($saved ? 'success' : 'fail', $response['status']);
    }
}
