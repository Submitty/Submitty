<?php

namespace tests\app\controllers;

use app\controllers\HomePageController;
use app\libraries\Core;
use app\libraries\response\MultiResponse;
use app\models\Course;
use app\models\User;
use app\entities\Term;
use Doctrine\ORM\EntityRepository;
use tests\BaseUnitTest;
use DateTime;

class HomePageControllerTester extends BaseUnitTest {
    public function createCore(array $config_values, string $user_id): Core {
        $core = $this->createMockCore($config_values, ['no_user' => true]);
        $user = $this->createMockModel(User::class);
        $user->method('getId')->willReturn($user_id);
        $core->method('getUser')->willReturn($user);
        return $core;
    }

    private function createCourse(Core $core, string $name, int $user_group = 3): Course {
        return new Course($core, [
            'term' => 'f24',
            'term_name' => 'Fall 24',
            'course' => $name,
            'user_group' => $user_group
        ]);
    }

    public function testGetCourses() {
        $core = $this->createCore(['course' => 'course_dropped', 'semester' => 'f24'], 'student');
        $em = $core->getSubmittyEntityManager();
        $term = new Term(
            'f24',
            'Fall 2024',
            DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d H:i:s')),
            DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d H:i:s'))
        );
        $em->persist($term);
        $em->flush();
        // Set start day to today for dropped
        $em->method('find')
            ->with(Term::Class, 'f24')
            ->willReturn($term);
        $course_1 = $this->createCourse($core, 'course1');
        $course_dropped = $this->createCourse($core, 'course_dropped');
        $course_2 = $this->createCourse($core, 'course2');
        $course_instructor = $this->createCourse($core, 'course_instructor', 1);
        $val_map = [
            ['student', false, false, [$course_1]],
            ['student', true, false, []],
            ['student', false, true, [$course_dropped]],
            ['other_student', false, false, [$course_2]],
            ['other_student', true, false, []],
            ['other_student', false, true, []],
            ['instructor', false, false, [$course_instructor]],
            ['instructor', true, false, []],
            ['instructor', false, true, []]
        ];
        $core->getQueries()->method('getCourseForUserId')->will($this->returnValueMap($val_map));
        $core->getQueries()->method('wasStudentEverInCourse')->willReturn(true);
        $controller = new HomePageController($core);
        $response = $controller->getCourses()->json_response->json['data'];
        $this->assertEqualsCanonicalizing(
            [
                'unarchived_courses' => [$course_1->getCourseInfo()],
                'archived_courses' => [],
                'dropped_courses' => [$course_dropped->getCourseInfo()],
                'self_registration_courses' => []
            ],
            $response
        );
        $response = $controller->getCourses(['other_student'])->json_response->json['data'];
        // should not be able to access other student course info
        $this->assertNotContains($course_2->getCourseInfo(), $response['unarchived_courses']);

        $core = $this->createCore(['course' => 'course_dropped', 'semester' => 'f24'], 'other_student');
        $core->getQueries()->method('getCourseForUserId')->will($this->returnValueMap($val_map));
        $core->getQueries()->method('wasStudentEverInCourse')->willReturn(true);
        $controller = new HomePageController($core);
        $response = $controller->getCourses()->json_response->json['data'];
        $this->assertEqualsCanonicalizing(
            [
                'unarchived_courses' => [$course_2->getCourseInfo()],
                'archived_courses' => [],
                'dropped_courses' => [],
                'self_registration_courses' => []
            ],
            $response
        );

        $instruc_map = [
            ['other_student', 'course_dropped', 'f24', false]
        ];
        $core->getQueries()->method('checkIsInstructorInCourse')->will($this->returnValueMap($instruc_map));
        $response = $controller->getCourses(null, true)->json_response->json['data'];
        $this->assertEqualsCanonicalizing(
            [
                'unarchived_courses' => [],
                'archived_courses' => [],
                'dropped_courses' => [],
                'self_registration_courses' => []
            ],
            $response
        );

        $core = $this->createCore(['course' => 'course_dropped', 'semester' => 'f24'], 'instructor');
        $core->getQueries()->method('getCourseForUserId')->will($this->returnValueMap($val_map));
        $core->getQueries()->method('wasStudentEverInCourse')->willReturn(true);
        $instruc_map = [
            ['instructor', 'course_instructor', 'f24', true]
        ];
        $core->getQueries()->method('checkIsInstructorInCourse')->will($this->returnValueMap($instruc_map));
        $controller = new HomePageController($core);
        $response = $controller->getCourses(null, true)->json_response->json['data'];
        $this->assertEqualsCanonicalizing(
            [
                'unarchived_courses' => [$course_instructor->getCourseInfo()],
                'archived_courses' => [],
                'dropped_courses' => [],
                'self_registration_courses' => []
            ],
            $response
        );
        $response = $controller->getCourses(null, 'true')->json_response->json['data'];
        $this->assertEqualsCanonicalizing(
            [
                'unarchived_courses' => [$course_instructor->getCourseInfo()],
                'archived_courses' => [],
                'dropped_courses' => [],
                'self_registration_courses' => []
            ],
            $response
        );
    }

    public function testGetGroups() {
        // attempt with no user
        $core = $this->createMockCore([], ['no_user' => true]);
        $controller = new HomePageController($core);
        $response = $controller->getGroups();
        $this->assertEquals('fail', $response->json_response->json['status']);
        $this->assertEquals('Error', $response->web_response->view_class);

        // attempt with non-faculty
        $core = $this->createMockCore();
        $controller = new HomePageController($core);
        $response = $controller->getGroups();
        $this->assertEquals('fail', $response->json_response->json['status']);
        $this->assertEquals('Error', $response->web_response->view_class);

        $core = $this->createMockCore([], ['access_faculty' => true]);
        $val_map = [
            ['testUser', ['a', 'c']],
            ['otherUser', ['b']]
        ];
        $core->getQueries()->method('getUserGroups')->will($this->returnValueMap($val_map));
        $controller = new HomePageController($core);
        $response = $controller->getGroups();
        $this->assertEquals($val_map[0][1], $response->json_response->json['data']);
        // verify non superusers cannot access other users
        $response = $controller->getGroups('otherUser');
        $this->assertEquals($val_map[0][1], $response->json_response->json['data']);
        // verify superuser can access other users
        $core->getUser()->method('getAccessLevel')->willReturn(User::LEVEL_SUPERUSER);
        $response = $controller->getGroups('otherUser');
        $this->assertEquals($val_map[1][1], $response->json_response->json['data']);
    }

    public function testShowHomepage() {
        $core = $this->createMockCore();
        $controller = new HomePageController($core);
        $response = $controller->showHomepage();
        $this->assertEquals('showHomePage', $response->web_response->view_function);
        $this->assertEqualsCanonicalizing([$core->getUser(), [], [], [], [], [], 0], $response->web_response->parameters);
    }

    public function testCreateCoursePage() {
        // student level
        $core = $this->createMockCore([], []);
        $controller = new HomePageController($core);
        $response = $controller->createCoursePage();
        $this->assertInstanceOf(MultiResponse::class, $response);
        $this->assertEquals('fail', $response->json_response->json['status']);
        $this->assertEquals('Error', $response->web_response->view_class);
        $this->assertEquals('errorPage', $response->web_response->view_function);

        // instructor level
        $core = $this->createMockCore([], ['access_admin' => true]);
        $controller = new HomePageController($core);
        $response = $controller->createCoursePage();
        $this->assertInstanceOf(MultiResponse::class, $response);
        $this->assertEquals('fail', $response->json_response->json['status']);
        $this->assertEquals('Error', $response->web_response->view_class);
        $this->assertEquals('errorPage', $response->web_response->view_function);

        // faculty level
        $core = $this->createMockCore([], ['access_faculty' => true]);

        // mock terms
        $terms = [
            new Term('s26', 'Spring 2026', new DateTime(), new DateTime()),
            new Term('f25', 'Fall 2025', new DateTime(), new DateTime())
        ];
        $termRepo = $this->createMock(EntityRepository::class);
        $termRepo->method('findBy')->willReturn($terms);

        $core->getSubmittyEntityManager()->method('getRepository')
            ->willReturn($termRepo);

        $controller = new HomePageController($core);
        $response = $controller->createCoursePage();
        $this->assertInstanceOf(MultiResponse::class, $response);
        $this->assertEquals(null, $response->json_response);
        $this->assertEquals(['HomePage'], $response->web_response->view_class);
        $this->assertEquals('showCourseCreationPage', $response->web_response->view_function);
        $args = $response->web_response->parameters;
        $this->assertNull($args[0]);
        $this->assertEquals('testUser', $args[1]);
        $this->assertEquals($terms, $args[2]);
        $this->assertFalse($args[3]);
    }

    /**
     * @param array<string, int> $loadable_counts Map of "term/course" => unread count; omitted courses fail to load config.
     */
    private function createHomeNotificationCore(array $course_names, array $loadable_counts): Core {
        $core = $this->createCore([], 'student');
        $courses = array_map(fn(string $name) => $this->createCourse($core, $name), $course_names);

        $loaded_term = '';
        $loaded_course = '';
        $config = $core->getConfig();
        $config->method('getTerm')->willReturnCallback(function () use (&$loaded_term) {
            return $loaded_term;
        });
        $config->method('getCourse')->willReturnCallback(function () use (&$loaded_course) {
            return $loaded_course;
        });

        $core->method('loadCourseConfig')->willReturnCallback(
            function (string $term, string $course) use ($loadable_counts, &$loaded_term, &$loaded_course) {
                // Simulate Core::loadCourseConfig() leaving prior config active when config.json cannot be read
                if (array_key_exists("{$term}/{$course}", $loadable_counts)) {
                    $loaded_term = $term;
                    $loaded_course = $course;
                }
            }
        );

        $queries = $core->getQueries();
        $queries->method('getCourseForUserId')->willReturn($courses);
        $queries->method('getUnreadNotificationsCount')->willReturnCallback(
            function () use ($loadable_counts, &$loaded_term, &$loaded_course) {
                return $loadable_counts["{$loaded_term}/{$loaded_course}"] ?? 0;
            }
        );

        return $core;
    }

    public function testNotificationEndpointsFailWhenCourseConfigFailsToLoad(): void {
        $original_post = $_POST;
        try {
            // Course c1 succeeds, c2 fails config load leaving c1 active in config
            $core = $this->createHomeNotificationCore(['c1', 'c2'], ['f24/c1' => 0]);
            $core->getQueries()->expects($this->exactly(3))->method('getUnreadNotificationsCount');
            $controller = new HomePageController($core);

            $counts_response = $controller->getUnseenNotificationCounts();
            $this->assertSame('fail', $counts_response->json['status']);

            $_POST = ['course' => 'c1', 'term' => 'f24', 'notification_id' => 1];
            $individual_response = $controller->markNotificationAsSeen();
            $this->assertSame('fail', $individual_response->json['status']);

            $_POST = ['courses' => [['term' => 'f24', 'course' => 'c1']]];
            $bulk_response = $controller->markSeen();
            $this->assertSame('fail', $bulk_response->json['status']);

            // Target course itself failing to load must fail before writing markNotificationAsSeen
            $target_fail_core = $this->createHomeNotificationCore(['c1', 'c2'], ['f24/c1' => 0]);
            $target_fail_core->getQueries()->expects($this->never())->method('markNotificationAsSeen');
            $target_fail_controller = new HomePageController($target_fail_core);

            $_POST = ['course' => 'c2', 'term' => 'f24', 'notification_id' => 1];
            $this->assertSame('fail', $target_fail_controller->markNotificationAsSeen()->json['status']);

            $_POST = ['courses' => [['term' => 'f24', 'course' => 'c2']]];
            $this->assertSame('fail', $target_fail_controller->markSeen()->json['status']);
        }
        finally {
            $_POST = $original_post;
        }
    }

    public function testNotificationEndpointsSumAcrossLoadedCourses(): void {
        $original_post = $_POST;
        try {
            $core = $this->createHomeNotificationCore(['c1', 'c2'], ['f24/c1' => 0, 'f24/c2' => 3]);
            $controller = new HomePageController($core);

            $_POST = ['course' => 'c1', 'term' => 'f24', 'notification_id' => 1];
            $individual_response = $controller->markNotificationAsSeen();
            $this->assertSame('success', $individual_response->json['status']);
            $this->assertSame(3, $individual_response->json['data']['unseen_count']);

            $_POST = ['courses' => [['term' => 'f24', 'course' => 'c1']]];
            $bulk_response = $controller->markSeen();
            $this->assertSame('success', $bulk_response->json['status']);
            $this->assertSame(3, $bulk_response->json['data']['unseen_count']);
        }
        finally {
            $_POST = $original_post;
        }
    }
}
