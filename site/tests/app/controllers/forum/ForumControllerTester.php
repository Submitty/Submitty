<?php

namespace tests\app\controllers\forum;

use app\controllers\forum\ForumController;
use app\entities\forum\Post;
use app\libraries\Core;
use app\libraries\Output;
use app\libraries\database\AbstractDatabase;
use app\libraries\database\DatabaseQueries;
use app\models\Config;
use app\models\User;
use app\repositories\forum\PostRepository;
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

    public function testGetHistoryFailsForMissingPost(): void {
        $_POST = ['post_id' => '999'];
        $core = $this->createMockCore([], ['access_grading' => true]);
        $repo = $this->createMock(PostRepository::class);
        $repo->method('getPostWithHistory')->willReturn(null);
        $core->getCourseEntityManager()->method('getRepository')->willReturn($repo);

        (new ForumController($core))->getHistory();

        $response = json_decode($core->getOutput()->getOutput(), true);
        $this->assertSame('fail', $response['status']);
        $this->assertSame('Invalid post id : 999', $response['message']);
    }

    private function limitHistoryAuthorDetails(bool $access_full_grading, array $entry): array {
        $core = $this->createMockCore([], ['access_grading' => true, 'access_full_grading' => $access_full_grading]);
        $method = new \ReflectionMethod(ForumController::class, 'limitHistoryAuthorDetails');
        return $method->invoke(new ForumController($core), $entry);
    }

    private function historyEntry(): array {
        return [
            'user' => 'jdoe',
            'user_info' => [
                'given_name' => 'Jane',
                'family_name' => 'Doe',
                'user_email' => 'jdoe@example.com',
                'pronouns' => '',
                'display_pronouns' => false,
            ],
        ];
    }

    public function testHistoryAuthorDetailsAreKeptForFullAccessGraders(): void {
        $this->assertSame($this->historyEntry(), $this->limitHistoryAuthorDetails(true, $this->historyEntry()));
    }

    public function testHistoryAuthorDetailsAreHiddenFromLimitedAccessGraders(): void {
        $entry = $this->limitHistoryAuthorDetails(false, $this->historyEntry());
        $this->assertSame('', $entry['user']);
        $this->assertSame('Jane', $entry['user_info']['given_name']);
        $this->assertSame('D', $entry['user_info']['family_name']);
        $this->assertArrayNotHasKey('user_email', $entry['user_info']);
    }

    public function testHistoryAnonymousPlaceholderStaysAnonymousForLimitedAccessGraders(): void {
        $entry = [
            'user' => '',
            'user_info' => ['given_name' => 'Anonymous', 'family_name' => '', 'email' => '', 'pronouns' => '', 'display_pronouns' => false],
        ];
        $result = $this->limitHistoryAuthorDetails(false, $entry);
        $this->assertSame('', $result['user']);
        $this->assertSame('Anonymous', $result['user_info']['given_name']);
        $this->assertSame('', $result['user_info']['family_name']);
        $this->assertArrayNotHasKey('email', $result['user_info']);
    }
}
