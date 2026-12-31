<?php

namespace tests\app\controllers\admin;

use app\controllers\admin\ConfigurationController;
use app\entities\forum\Category;
use app\libraries\Core;
use app\libraries\database\DatabaseQueries;
use app\libraries\FileUtils;
use app\libraries\SessionManager;
use app\libraries\Utils;
use app\models\Config;
use app\models\User;
use app\repositories\forum\CategoryRepository;
use app\views\admin\ConfigurationView;
use Doctrine\ORM\EntityManager;
use tests\utils\NullOutput;

class ConfigurationControllerTester extends \PHPUnit\Framework\TestCase {
    private $test_dir;
    private $master_configs_dir;
    private $course_config;

    public function setUpConfig($seating_dirs = []): void {
        $this->test_dir = FileUtils::joinPaths(sys_get_temp_dir(), Utils::generateRandomString());
        FileUtils::createDir($this->test_dir);
        $this->master_configs_dir = FileUtils::joinpaths($this->test_dir, 'master');
        FileUtils::createDir($this->master_configs_dir);
        foreach (['autograding', 'access', 'site_errors', 'ta_grading'] as $path) {
            FileUtils::createDir(FileUtils::joinPaths($this->test_dir, $path));
        }
        $config_files = [
            'authentication' => '{"authentication_method": "PamAuthentication", "ldap_options": [], "saml_options": []}',
            'autograding_workers' => '{"primary":{"capabilities":["default"],"address":"localhost","username":"","num_autograding_workers":5,"enabled":true}}',
            'database' => '{"database_host":"\/var\/run\/postgresql","database_port":5432,"database_user":"submitty_dbuser","database_password":"submitty_dbuser","database_course_user":"submitty_course_dbuser","database_course_password": "submitty_course_dbuser","debugging_enabled":true}',
            'email' => '{"email_enabled":true,"email_user":"","email_password":"","email_sender":"submitty@vagrant","email_reply_to":"do-not-reply@vagrant","email_server_hostname":"localhost","email_server_port":25}',
            'secrets_submitty_php' => '{"session":"cGRZSDnVxdDjQwGyiq4ECnJyiZ8IQXEL1guSsJ1XlSKSEqisqvdCPhCRcYDEjpjm"}',
            'submitty_admin' => '{"submitty_admin_username":"submitty-admin","token":"token"}',
            'submitty' => '{"submitty_install_dir":' . json_encode($this->test_dir) . ',"submitty_repository":' . json_encode($this->test_dir) . ',"submitty_data_dir":' . json_encode($this->test_dir) . ',"autograding_log_path":' . json_encode($this->test_dir) . ',"site_log_path":' . json_encode($this->test_dir) . ',"submission_url":"http:\/\/localhost:1501","vcs_url":"","cgi_url":"http:\/\/localhost:1501\/cgi-bin","institution_name":"","username_change_text":"foo","institution_homepage":"" ,"sys_admin_email": "admin@example.com","sys_admin_url": "https:\/\/example.com\/admin","timezone":"America\/New_York","worker":false,"duck_special_effects":false,"user_create_account":false,"user_id_requirements":{"any_user_id":true,"require_name":false,"min_length":6,"max_length":25,"name_requirements":{"given_first":false,"given_name": 2,"family_name": 4},"require_email": false,"email_requirements": {"whole_email": false,"whole_prefix": false,"prefix_count": 6}, "accepted_emails":["gmail.com"]}}',
            'submitty_users' => '{"num_grading_scheduler_workers":5,"num_untrusted":60,"first_untrusted_uid":900,"first_untrusted_gid":900,"daemon_uid":1003,"daemon_gid":1006,"daemon_user":"submitty_daemon","course_builders_group":"submitty_course_builders","php_uid":1001,"php_gid":1004,"php_user":"submitty_php","cgi_user":"submitty_cgi","daemonphp_group":"submitty_daemonphp","daemoncgi_group":"submitty_daemoncgi","verified_submitty_admin_user":"submitty-admin"}',
            'version' => '{"installed_commit":"7da8417edd6ff46f1d56e1a938b37c054a7dd071","short_installed_commit":"7da8417ed","most_recent_git_tag":"v19.09.04"}'
        ];
        foreach ($config_files as $file => $value) {
            file_put_contents(FileUtils::joinPaths($this->master_configs_dir, $file . '.json'), $value);
        }
        $this->course_config = FileUtils::joinPaths($this->test_dir, 'course.json');
        file_put_contents(
            $this->course_config,
            '{"database_details":{"dbname":"submitty_f19_sample"},"course_details":{"course_name":"Submitty Sample","course_home_url":"","default_hw_late_days":0,"default_student_late_days":0,"zero_rubric_grades":false,"upload_message":"Hit Submit","display_rainbow_grades_summary":false,"display_custom_message":false,"course_email":"Please contact your TA or instructor to submit a grade inquiry.","vcs_base_url":"","vcs_type":"git","private_repository":"","course_repo_url":"","course_repo_branch":"main","course_repo_subdirectory":"","forum_enabled":true,"forum_create_thread_message":"","grade_inquiry_message":"Grade Inquiry Message","seating_only_for_instructor":false,"room_seating_gradeable_id":"","auto_rainbow_grades":false, "queue_enabled": false, "queue_message":"Welcome to the OH/Lab queue", "queue_announcement_message":"announcement message", "seek_message_enabled":false, "seek_message_instructions":"", "polls_enabled": false, "submission_clustering_enabled": false, "chat_enabled": false}}'
        );
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'courses', 'f19', 'sample', 'reports', 'seating'), true);
        foreach ($seating_dirs as $dir) {
            FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'courses', 'f19', 'sample', 'reports', 'seating', $dir));
        }
    }

    public function tearDown(): void {
        if (!empty($this->test_dir) && file_exists($this->test_dir)) {
            FileUtils::recursiveRmdir($this->test_dir);
        }
        $_POST = [];
    }

    public function testViewConfiguration(): void {
        $this->setUpConfig();
        $core = new Core();
        $core->setOutput(new NullOutput($core));
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $queries = $this->createMock(DatabaseQueries::class);
        $queries
            ->expects($this->once())
            ->method('getAllGradeablesIdsAndTitles')
            ->with()
            ->willReturn([
                ['g_id' => 'test1'],
                ['g_id' => 'test2']
            ]);
        $queries
            ->expects($this->once())
            ->method('checkIsInstructorInCourse')
            ->with($this->equalTo('submitty-admin'), $this->equalTo('sample'), $this->equalTo('f19'))
            ->willReturn(true);
        $core->setQueries($queries);
        $controller = new ConfigurationController($core);
        $core->setSessionManager(new SessionManager($core));
        $response = $controller->viewConfiguration();
        $this->assertNull($response->redirect_response);
        $expected = [
            'course_name'                    => 'Submitty Sample',
            'course_home_url'                => '',
            'default_hw_late_days'           => 0,
            'default_student_late_days'      => 0,
            'zero_rubric_grades'             => false,
            'upload_message'                 => 'Hit Submit',
            'display_rainbow_grades_summary' => false,
            'display_custom_message'         => false,
            'course_email'                   => 'Please contact your TA or instructor to submit a grade inquiry.',
            'vcs_base_url'                   => 'http://localhost:1501/{$vcs_type}/f19/sample/',
            'vcs_type'                       => 'git',
            'forum_enabled'                  => true,
            'forum_create_thread_message'    => '',
            'grade_inquiry_message'          => 'Grade Inquiry Message',
            'private_repository'             => '',
            'course_repo_url'                => '',
            'course_repo_branch'             => 'main',
            'course_repo_subdirectory'       => '',
            'room_seating_gradeable_id'      => '',
            'seating_only_for_instructor'    => false,
            'auto_rainbow_grades'            => false,
            'queue_enabled'                  => false,
            'queue_message'                  => 'Welcome to the OH/Lab queue',
            'queue_announcement_message'     => 'announcement message',
            'seek_message_enabled'           => false,
            'seek_message_instructions'      => '',
            'polls_enabled'                  => false,
            'submission_clustering_enabled'  => false,
            'self_registration_type'         => ConfigurationController::NO_SELF_REGISTER,
            'registration_sections'          => null,
            'default_section'                => null,
            'chat_enabled'                   => false,
            'course_status'                  => null,
            'unarchivable'                   => false
        ];

        $gradeable_seating_options = [
            [
                'g_id' => "",
                'g_title' => "--None--"
            ]
        ];
        $admin_user = [
            'user_id' => 'submitty-admin',
            'verified' => true,
            'in_course' => true
        ];

        $this->assertNotNull($response->json_response);
        $json_expected = [
            'status' => 'success',
            'data' => [
                'config' => $expected,
                'gradeable_seating_options' => $gradeable_seating_options,
                'email_enabled' => true,
                'submitty_admin_user' => $admin_user
            ]
        ];
        $this->assertEquals($json_expected, $response->json_response->json);
        $this->assertEquals(ConfigurationView::class, $response->web_response->view_class);
        $this->assertEquals('viewConfig', $response->web_response->view_function);
        $this->assertEquals([$expected, $gradeable_seating_options, true, $admin_user, false, false], $response->web_response->parameters);
    }

    public function testViewConfigurationWithSeatingChartsFirstItem(): void {
        $this->setUpConfig(['test1']);
        $core = new Core();
        $core->setOutput(new NullOutput($core));
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $queries = $this->createMock(DatabaseQueries::class);
        $queries
            ->expects($this->once())
            ->method('getAllGradeablesIdsAndTitles')
            ->with()
            ->willReturn([
                ['g_id' => 'test1', 'g_title' => 'Test 1'],
                ['g_id' => 'test2', 'g_title' => 'Test 2']
            ]);
        $queries
            ->expects($this->once())
            ->method('checkIsInstructorInCourse')
            ->with($this->equalTo('submitty-admin'), $this->equalTo('sample'), $this->equalTo('f19'))
            ->willReturn(true);
        $core->setQueries($queries);
        $controller = new ConfigurationController($core);
        $core->setSessionManager(new SessionManager($core));
        $response = $controller->viewConfiguration();
        $this->assertNull($response->redirect_response);
        $expected = [
            'course_name'                    => 'Submitty Sample',
            'course_home_url'                => '',
            'default_hw_late_days'           => 0,
            'default_student_late_days'      => 0,
            'zero_rubric_grades'             => false,
            'upload_message'                 => 'Hit Submit',
            'display_rainbow_grades_summary' => false,
            'display_custom_message'         => false,
            'course_email'                   => 'Please contact your TA or instructor to submit a grade inquiry.',
            'vcs_base_url'                   => 'http://localhost:1501/{$vcs_type}/f19/sample/',
            'vcs_type'                       => 'git',
            'forum_enabled'                  => true,
            'forum_create_thread_message'    => '',
            'grade_inquiry_message'          => 'Grade Inquiry Message',
            'private_repository'             => '',
            'course_repo_url'                => '',
            'course_repo_branch'             => 'main',
            'course_repo_subdirectory'       => '',
            'room_seating_gradeable_id'      => '',
            'seating_only_for_instructor'    => false,
            'auto_rainbow_grades'            => false,
            'queue_enabled'                  => false,
            'queue_message'                  => 'Welcome to the OH/Lab queue',
            'queue_announcement_message'     => 'announcement message',
            'seek_message_enabled'           => false,
            'seek_message_instructions'      => '',
            'polls_enabled'                  => false,
            'submission_clustering_enabled'  => false,
            'self_registration_type'         => ConfigurationController::NO_SELF_REGISTER,
            'registration_sections'          => null,
            'default_section'                => null,
            'chat_enabled'                   => false,
            'course_status'                  => null,
            'unarchivable'                   => false
        ];

        $gradeable_seating_options = [
            [
                'g_id' => "",
                'g_title' => "--None--"
            ],
            [
                'g_id' => 'test1',
                'g_title' => 'Test 1'
            ]
        ];
        $admin_user = [
            'user_id' => 'submitty-admin',
            'verified' => true,
            'in_course' => true
        ];

        $this->assertNotNull($response->json_response);
        $json_expected = [
            'status' => 'success',
            'data' => [
                'config' => $expected,
                'gradeable_seating_options' => $gradeable_seating_options,
                'email_enabled' => true,
                'submitty_admin_user' => $admin_user
            ]
        ];

        $this->assertNotNull($response->json_response);
        $this->assertEquals($json_expected, $response->json_response->json);
        $this->assertEquals(ConfigurationView::class, $response->web_response->view_class);
        $this->assertEquals('viewConfig', $response->web_response->view_function);
        $this->assertEquals([$expected, $gradeable_seating_options, true, $admin_user, false, false], $response->web_response->parameters);
    }

    public function testViewConfigurationWithSeatingChartsNonFirstItem(): void {
        $this->setUpConfig(['test2', 'test3']);
        $core = new Core();
        $core->setOutput(new NullOutput($core));
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $queries = $this->createMock(DatabaseQueries::class);
        $queries
            ->expects($this->once())
            ->method('getAllGradeablesIdsAndTitles')
            ->with()
            ->willReturn([
                ['g_id' => 'test1', 'g_title' => 'Test 1'],
                ['g_id' => 'test2', 'g_title' => 'Test 2'],
                ['g_id' => 'test3', 'g_title' => 'Test 3']
            ]);
        $queries
            ->expects($this->once())
            ->method('checkIsInstructorInCourse')
            ->with($this->equalTo('submitty-admin'), $this->equalTo('sample'), $this->equalTo('f19'))
            ->willReturn(true);
        $core->setQueries($queries);
        $controller = new ConfigurationController($core);
        $core->setSessionManager(new SessionManager($core));
        $response = $controller->viewConfiguration();
        $this->assertNull($response->redirect_response);
        $expected = [
            'course_name'                    => 'Submitty Sample',
            'course_home_url'                => '',
            'default_hw_late_days'           => 0,
            'default_student_late_days'      => 0,
            'zero_rubric_grades'             => false,
            'upload_message'                 => 'Hit Submit',
            'display_rainbow_grades_summary' => false,
            'display_custom_message'         => false,
            'course_email'                   => 'Please contact your TA or instructor to submit a grade inquiry.',
            'vcs_base_url'                   => 'http://localhost:1501/{$vcs_type}/f19/sample/',
            'vcs_type'                       => 'git',
            'forum_enabled'                  => true,
            'forum_create_thread_message'    => '',
            'grade_inquiry_message'          => 'Grade Inquiry Message',
            'private_repository'             => '',
            'course_repo_url'                => '',
            'course_repo_branch'             => 'main',
            'course_repo_subdirectory'       => '',
            'room_seating_gradeable_id'      => '',
            'seating_only_for_instructor'    => false,
            'auto_rainbow_grades'            => false,
            'queue_enabled'                  => false,
            'queue_message'                  => 'Welcome to the OH/Lab queue',
            'queue_announcement_message'     => 'announcement message',
            'seek_message_enabled'           => false,
            'seek_message_instructions'      => '',
            'polls_enabled'                  => false,
            'submission_clustering_enabled'  => false,
            'self_registration_type'         => ConfigurationController::NO_SELF_REGISTER,
            'registration_sections'          => null,
            'default_section'                => null,
            'chat_enabled'                   => false,
            'course_status'                  => null,
            'unarchivable'                   => false
        ];

        $gradeable_seating_options = [
            [
                'g_id' => "",
                'g_title' => "--None--"
            ],
            [
                'g_id' => 'test2',
                'g_title' => 'Test 2'
            ],
            [
                'g_id' => 'test3',
                'g_title' => 'Test 3'
            ]
        ];
        $admin_user = [
            'user_id' => 'submitty-admin',
            'verified' => true,
            'in_course' => true
        ];

        $this->assertNotNull($response->json_response);
        $json_expected = [
            'status' => 'success',
            'data' => [
                'config' => $expected,
                'gradeable_seating_options' => $gradeable_seating_options,
                'email_enabled' => true,
                'submitty_admin_user' => $admin_user
            ]
        ];

        $this->assertNotNull($response->json_response);
        $this->assertEquals($json_expected, $response->json_response->json);
        $this->assertEquals(ConfigurationView::class, $response->web_response->view_class);
        $this->assertEquals('viewConfig', $response->web_response->view_function);
        $this->assertEquals([$expected, $gradeable_seating_options, true, $admin_user, false, false], $response->web_response->parameters);
    }

    public function testUpdateConfigurationNoName() {
        $core = new Core();
        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $expected = [
            'status' => 'fail',
            'message' => 'Name of config value not provided'
        ];
        $this->assertEquals($expected, $response->json);
    }

    public function testUpdateConfigurationNoEntry() {
        $core = new Core();
        $_POST['name'] = 'foo';
        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $expected = [
            'status' => 'fail',
            'message' => 'Name of config entry not provided'
        ];
        $this->assertEquals($expected, $response->json);
    }

    public function testUpdateConfigFile() {
        $this->setUpConfig();
        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $_POST['name'] = 'default_hw_late_days';
        $_POST['entry'] = '2';
        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $expected = [
            'status' => 'success',
            'data' => null
        ];
        $this->assertEquals($expected, $response->json);
    }

    public function testUpdateConfigNonWriteable() {
        $this->setUpConfig();
        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        chmod($this->course_config, 0400);
        try {
            $core->setConfig($config);
            $_POST['name'] = 'default_hw_late_days';
            $_POST['entry'] = '2';
            $controller = new ConfigurationController($core);
            $response = $controller->updateConfiguration();
            $expected = [
                'status' => 'fail',
                'message' => 'Could not save config file'
            ];
            $this->assertEquals($expected, $response->json);
        }
        finally {
            chmod($this->course_config, 0600);
        }
    }

    public function testUpdateConfigurationEnableForum() {
        $this->setUpConfig();
        $core = new Core();
        $controller = new ConfigurationController($core);
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $_POST['name'] = 'forum_enabled';
        $_POST['entry'] = 'true';
        $queries = $this->createMock(DatabaseQueries::class);
        $queries
            ->expects($this->exactly(0))
            ->method('addNewCategory');
        $categoryRepository = $this->createMock(CategoryRepository::class);
        $categoryRepository
            ->expects($this->exactly(0))
            ->method('getCategories');
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRepository')
            ->with(Category::class)
            ->willReturn($categoryRepository);
        $core->setCourseEntityManager($entityManager);
        $core->setQueries($queries);
        $response = $controller->updateConfiguration();
        $expected = [
            'status' => 'success',
            'data' => null
        ];
        $this->assertEquals($expected, $response->json);
    }

    public function testUpdateConfigurationEnableForumWithCategories() {
        $this->setUpConfig();
        $core = new Core();
        $controller = new ConfigurationController($core);
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $_POST['name'] = 'forum_enabled';
        $_POST['entry'] = 'true';
        $queries = $this->createMock(DatabaseQueries::class);
        $queries
            ->expects($this->exactly(0))
            ->method('addNewCategory');
        $categoryRepository = $this->createMock(CategoryRepository::class);
        $categoryRepository
            ->expects($this->exactly(0))
            ->method('getCategories');
        $entityManager = $this->createMock(EntityManager::class);
        $entityManager
            ->method('getRepository')
            ->with(Category::class)
            ->willReturn($categoryRepository);
        $core->setCourseEntityManager($entityManager);
        $core->setQueries($queries);
        $response = $controller->updateConfiguration();
        $expected = [
            'status' => 'success',
            'data' => null
        ];
        $this->assertEquals($expected, $response->json);
    }

    public function testPullCourseRepositoryQueuesJob(): void {
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $_POST['name'] = 'course_repo_url';
        $_POST['entry'] = 'https://example.com/course.git';
        $controller = new ConfigurationController($core);
        $controller->updateConfiguration();
        $_POST = [];
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $controller = new ConfigurationController($core);

        $response = $controller->pullCourseRepository();
        $this->assertEquals('success', $response->json['status']);
        $this->assertEquals('queued', $response->json['data']['queue_status']);

        $job_file = FileUtils::joinPaths(
            $this->test_dir,
            'daemon_job_queue',
            'sync_course_repo__f19__sample.json'
        );
        $this->assertFileExists($job_file);
    }

    /**
     * @return array{Core, ConfigurationController}
     */
    private function setUpQueuedPull(): array {
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $_POST['name'] = 'course_repo_url';
        $_POST['entry'] = 'https://example.com/course.git';
        $controller = new ConfigurationController($core);
        $controller->updateConfiguration();
        $_POST = [];
        $config->loadCourseJson('f19', 'sample', $this->course_config);

        // A job is already waiting for the daemon.
        FileUtils::writeJsonFile(
            FileUtils::joinPaths($this->test_dir, 'daemon_job_queue', 'sync_course_repo__f19__sample.json'),
            ['job' => 'SyncCourseRepo', 'semester' => 'f19', 'course' => 'sample']
        );

        return [$core, new ConfigurationController($core)];
    }

    public function testPullCourseRepositoryWhileQueuedRejectsChangedSettings(): void {
        // The queued job reads config.json when the daemon runs it, so
        // answering "queued" here would report success for a pull that never
        // uses the posted URL.
        [, $controller] = $this->setUpQueuedPull();
        $_POST['course_repo_url'] = 'https://example.com/other.git';
        $response = $controller->pullCourseRepository();

        $this->assertEquals('fail', $response->json['status']);
        $this->assertStringContainsString('already queued', $response->json['message']);
        $this->assertStringContainsString('course_repo_url', $response->json['message']);
        // The refused request must not have written the posted URL either.
        $config = new Config(new Core());
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $this->assertEquals('https://example.com/course.git', $config->getCourseRepoUrl());
    }

    public function testPullCourseRepositoryWhileQueuedRejectsChangedBranch(): void {
        [, $controller] = $this->setUpQueuedPull();
        $_POST['course_repo_branch'] = 'other-branch';
        $response = $controller->pullCourseRepository();

        $this->assertEquals('fail', $response->json['status']);
        $this->assertStringContainsString('course_repo_branch', $response->json['message']);
    }

    public function testPullCourseRepositoryWhileQueuedAcceptsUnchangedSettings(): void {
        [, $controller] = $this->setUpQueuedPull();
        $_POST['course_repo_url'] = 'https://example.com/course.git';
        $response = $controller->pullCourseRepository();

        $this->assertEquals('success', $response->json['status']);
        $this->assertEquals('queued', $response->json['data']['queue_status']);
    }

    public function testPullCourseRepositoryWhileQueuedAcceptsNoPostedSettings(): void {
        [, $controller] = $this->setUpQueuedPull();
        $response = $controller->pullCourseRepository();

        $this->assertEquals('success', $response->json['status']);
        $this->assertEquals('queued', $response->json['data']['queue_status']);
    }

    public function testPullCourseRepositoryWhileQueuedRejectsNonStringSettings(): void {
        [, $controller] = $this->setUpQueuedPull();
        $_POST['course_repo_url'] = ['https://example.com/course.git'];
        $response = $controller->pullCourseRepository();

        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('course_repo_url must be a string', $response->json['message']);
    }

    public function testPullCourseRepositoryLeavesNoStagingFile(): void {
        // The job is published by renaming a ".tmp" file into place. A staging
        // file left behind would be treated as an interrupted publish.
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $_POST['name'] = 'course_repo_url';
        $_POST['entry'] = 'https://example.com/course.git';
        (new ConfigurationController($core))->updateConfiguration();
        $_POST = [];
        $config->loadCourseJson('f19', 'sample', $this->course_config);

        $response = (new ConfigurationController($core))->pullCourseRepository();
        $this->assertEquals('success', $response->json['status']);

        $queue_dir = FileUtils::joinPaths($this->test_dir, 'daemon_job_queue');
        $job_file = FileUtils::joinPaths($queue_dir, 'sync_course_repo__f19__sample.json');
        $this->assertFileExists($job_file);
        // The staging name is unique per publish, so look for any leftover.
        $this->assertEmpty(glob(FileUtils::joinPaths($queue_dir, '*.tmp')));
        // The published file is complete, not a partial write.
        $written = json_decode(file_get_contents($job_file), true);
        $this->assertEquals('SyncCourseRepo', $written['job']);
        $this->assertEquals('f19', $written['semester']);
        $this->assertEquals('sample', $written['course']);
        $this->assertEquals('instructor', $written['triggered_by']);
    }

    public function testPullCourseRepositoryRestoresSettingsWhenQueueingFails(): void {
        // The settings have to be saved before the job is queued, because the
        // daemon reads config.json when it runs it. If the queue write then
        // fails there is no job to read them, so a failed request must not
        // leave the course pointing at a repository it never pulled.
        $this->setUpConfig();
        $queue_dir = FileUtils::joinPaths($this->test_dir, 'daemon_job_queue');
        FileUtils::createDir($queue_dir);

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $_POST['name'] = 'course_repo_url';
        $_POST['entry'] = 'https://example.com/original.git';
        (new ConfigurationController($core))->updateConfiguration();
        $_POST = [];
        $config->loadCourseJson('f19', 'sample', $this->course_config);

        // Make the publish fail: a read-only queue directory cannot take the
        // staging file.
        chmod($queue_dir, 0o500);
        $_POST['course_repo_url'] = 'https://example.com/replacement.git';
        $_POST['course_repo_branch'] = 'replacement-branch';
        // file_put_contents() warns on the refused write. That warning is the
        // condition under test, not a defect, so keep it out of the run.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $response = (new ConfigurationController($core))->pullCourseRepository();
        }
        finally {
            restore_error_handler();
            chmod($queue_dir, 0o700);
        }

        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('Unable to queue course repository pull', $response->json['message']);

        // Both the posted settings are back as they were, and no job exists.
        $reloaded = new Config(new Core());
        $reloaded->loadMasterConfigs($this->master_configs_dir);
        $reloaded->loadCourseJson('f19', 'sample', $this->course_config);
        $this->assertEquals('https://example.com/original.git', $reloaded->getCourseRepoUrl());
        $this->assertEquals('main', $reloaded->getCourseRepoBranch());
        $this->assertFileDoesNotExist(FileUtils::joinPaths($queue_dir, 'sync_course_repo__f19__sample.json'));
        $this->assertEmpty(glob(FileUtils::joinPaths($queue_dir, '*.tmp')));
    }

    public function testPullCourseRepositoryRestoreLeavesUnsetFieldsUnset(): void {
        // A course created before this feature has no repository keys at all.
        // Restoring must drop them again rather than leave an empty string,
        // which is a value the course never had.
        $this->setUpConfig();
        $queue_dir = FileUtils::joinPaths($this->test_dir, 'daemon_job_queue');
        FileUtils::createDir($queue_dir);

        $stored = json_decode(file_get_contents($this->course_config), true);
        foreach (['course_repo_url', 'course_repo_branch', 'course_repo_subdirectory'] as $field) {
            unset($stored['course_details'][$field]);
        }
        file_put_contents($this->course_config, json_encode($stored));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        chmod($queue_dir, 0o500);
        $_POST['course_repo_url'] = 'https://example.com/course.git';
        $_POST['course_repo_branch'] = 'feature';
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $response = (new ConfigurationController($core))->pullCourseRepository();
        }
        finally {
            restore_error_handler();
            chmod($queue_dir, 0o700);
        }

        $this->assertEquals('fail', $response->json['status']);
        $written = json_decode(file_get_contents($this->course_config), true);
        foreach (['course_repo_url', 'course_repo_branch', 'course_repo_subdirectory'] as $field) {
            $this->assertArrayNotHasKey($field, $written['course_details'], $field);
        }
    }

    /**
     * A Core whose getUser() runs $hook once, which is the last thing
     * pullCourseRepository() does between saving the repository settings and
     * publishing the job. It stands in for another request saving the course
     * configuration in that window.
     */
    private function coreWithSaveDuringPublish(callable $hook): Core {
        $core = $this->getMockBuilder(Core::class)->onlyMethods(['getUser'])->getMock();
        $instructor = new User($core);
        $instructor->setId('instructor');
        $fired = false;
        $core->method('getUser')->willReturnCallback(
            function () use ($instructor, $hook, &$fired): User {
                if (!$fired) {
                    $fired = true;
                    $hook();
                }
                return $instructor;
            }
        );
        return $core;
    }

    public function testPullCourseRepositoryRestoreKeepsAConcurrentSave(): void {
        // The rollback must not carry this request's stale copy of
        // course_details back to disk: a setting another instructor saved
        // between the repository save and the failed publish has to survive.
        $this->setUpConfig();
        $queue_dir = FileUtils::joinPaths($this->test_dir, 'daemon_job_queue');
        FileUtils::createDir($queue_dir);
        $course_config = $this->course_config;

        $core = $this->coreWithSaveDuringPublish(function () use ($course_config): void {
            $stored = json_decode(file_get_contents($course_config), true);
            $stored['course_details']['course_name'] = 'Renamed by someone else';
            file_put_contents($course_config, json_encode($stored));
        });
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $course_config);
        $core->setConfig($config);

        chmod($queue_dir, 0o500);
        $_POST['course_repo_url'] = 'https://example.com/replacement.git';
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $response = (new ConfigurationController($core))->pullCourseRepository();
        }
        finally {
            restore_error_handler();
            chmod($queue_dir, 0o700);
        }

        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('Unable to queue course repository pull', $response->json['message']);

        $written = json_decode(file_get_contents($course_config), true);
        // The repository field is rolled back, the concurrent rename is not.
        $this->assertEquals('', $written['course_details']['course_repo_url']);
        $this->assertEquals('Renamed by someone else', $written['course_details']['course_name']);
    }

    public function testPullCourseRepositoryRestoreLeavesANewerRepositoryValueAlone(): void {
        // Another request saved a repository field after this one did. That
        // value is newer than the one being rolled back, so it stays.
        $this->setUpConfig();
        $queue_dir = FileUtils::joinPaths($this->test_dir, 'daemon_job_queue');
        FileUtils::createDir($queue_dir);
        $course_config = $this->course_config;

        $core = $this->coreWithSaveDuringPublish(function () use ($course_config): void {
            $stored = json_decode(file_get_contents($course_config), true);
            $stored['course_details']['course_repo_url'] = 'https://example.com/newer.git';
            file_put_contents($course_config, json_encode($stored));
        });
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $course_config);
        $core->setConfig($config);

        chmod($queue_dir, 0o500);
        $_POST['course_repo_url'] = 'https://example.com/replacement.git';
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $response = (new ConfigurationController($core))->pullCourseRepository();
        }
        finally {
            restore_error_handler();
            chmod($queue_dir, 0o700);
        }

        $this->assertEquals('fail', $response->json['status']);
        $written = json_decode(file_get_contents($course_config), true);
        $this->assertEquals(
            'https://example.com/newer.git',
            $written['course_details']['course_repo_url']
        );
    }

    public function testPullCourseRepositoryReportsWhenTheSettingsCannotBePutBack(): void {
        // Queueing fails and the rollback write fails too, so the posted
        // settings are left on disk. The caller must say so: "Unable to queue"
        // on its own would read as "nothing changed".
        $this->setUpConfig();
        $queue_dir = FileUtils::joinPaths($this->test_dir, 'daemon_job_queue');
        FileUtils::createDir($queue_dir);
        $course_config = $this->course_config;

        $core = new Core();
        $writer = new Config($core);
        $writer->loadMasterConfigs($this->master_configs_dir);
        $writer->loadCourseJson('f19', 'sample', $course_config);

        $config = $this->getMockBuilder(Config::class)
            ->setConstructorArgs([$core])
            ->onlyMethods(['saveCourseJson'])
            ->getMock();
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $course_config);
        // Save for real, then leave config.json read-only so the rollback,
        // which writes the file directly, cannot put the settings back.
        $config->method('saveCourseJson')->willReturnCallback(
            function ($save) use ($writer, $course_config): bool {
                $saved = $writer->saveCourseJson($save);
                chmod($course_config, 0o400);
                return $saved;
            }
        );
        $core->setConfig($config);
        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        chmod($queue_dir, 0o500);
        $_POST['course_repo_url'] = 'https://example.com/replacement.git';
        $_POST['course_repo_branch'] = 'replacement-branch';
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $response = (new ConfigurationController($core))->pullCourseRepository();
        }
        finally {
            restore_error_handler();
            chmod($queue_dir, 0o700);
            chmod($course_config, 0o600);
        }

        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals(
            'Unable to queue course repository pull, and the posted repository settings could not be put back',
            $response->json['message']
        );

        // The warning is accurate: the posted settings really are still stored.
        $reloaded = new Config(new Core());
        $reloaded->loadMasterConfigs($this->master_configs_dir);
        $reloaded->loadCourseJson('f19', 'sample', $course_config);
        $this->assertEquals('https://example.com/replacement.git', $reloaded->getCourseRepoUrl());
        $this->assertEquals('replacement-branch', $reloaded->getCourseRepoBranch());
    }

    public function testPullCourseRepositoryWithoutUrlFails(): void {
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);
        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $controller = new ConfigurationController($core);
        $response = $controller->pullCourseRepository();

        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals(
            'Set a Course Repository URL before pulling',
            $response->json['message']
        );
    }

    public function testPullCourseRepositorySavesPostedRepoSettings(): void {
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $_POST['course_repo_url'] = 'https://example.com/course.git';
        $_POST['course_repo_branch'] = '';
        $_POST['course_repo_subdirectory'] = '/course-config/';

        $controller = new ConfigurationController($core);
        $response = $controller->pullCourseRepository();

        $this->assertEquals('success', $response->json['status']);
        $this->assertEquals('queued', $response->json['data']['queue_status']);
        $this->assertEquals('https://example.com/course.git', $core->getConfig()->getCourseRepoUrl());
        $this->assertEquals('main', $core->getConfig()->getCourseRepoBranch());
        $this->assertEquals('course-config', $core->getConfig()->getCourseRepoSubdirectory());
        $this->assertFileExists(FileUtils::joinPaths(
            $this->test_dir,
            'daemon_job_queue',
            'sync_course_repo__f19__sample.json'
        ));
    }

    public function testCourseRepositoryStatusQueued(): void {
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'courses', 'f19', 'sample', 'config'), true);
        FileUtils::writeJsonFile(
            FileUtils::joinPaths($this->test_dir, 'daemon_job_queue', 'sync_course_repo__f19__sample.json'),
            ['job' => 'SyncCourseRepo', 'semester' => 'f19', 'course' => 'sample']
        );

        FileUtils::writeJsonFile(
            FileUtils::joinPaths($this->test_dir, 'courses', 'f19', 'sample', 'config', 'course_repo_sync_status.json'),
            ['status' => 'success', 'message' => 'ok']
        );

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $controller = new ConfigurationController($core);
        $response = $controller->courseRepositoryStatus();
        $this->assertEquals('success', $response->json['status']);
        $this->assertEquals('queued', $response->json['data']['queue_status']);
        $this->assertEquals('success', $response->json['data']['last_sync']['status']);
    }

    public function testUpdateConfigurationRejectsInvalidCourseRepoBranch(): void {
        $this->setUpConfig();
        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $_POST['name'] = 'course_repo_branch';
        $_POST['entry'] = '../main';

        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('Invalid repository branch name', $response->json['message']);
    }

    public function testUpdateConfigurationRejectsOptionStyleCourseRepoBranch(): void {
        $this->setUpConfig();
        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $_POST['name'] = 'course_repo_branch';
        $_POST['entry'] = '--upload-pack=/tmp/pwned';

        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('Invalid repository branch name', $response->json['message']);
    }

    public function testUpdateConfigurationRejectsOptionStyleCourseRepoUrl(): void {
        $this->setUpConfig();
        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $_POST['name'] = 'course_repo_url';
        $_POST['entry'] = '--upload-pack=/tmp/pwned';

        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('Repository URL cannot start with "-"', $response->json['message']);
    }

    public function testUpdateConfigurationRejectsInvalidCourseRepoSubdirectory(): void {
        $this->setUpConfig();
        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $_POST['name'] = 'course_repo_subdirectory';
        $_POST['entry'] = 'gradeables/../outside';

        $controller = new ConfigurationController($core);
        $response = $controller->updateConfiguration();
        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('Repository subdirectory cannot contain ".."', $response->json['message']);
    }

    public function testPullCourseRepositoryFailsWhenAlreadyProcessing(): void {
        $this->setUpConfig();
        FileUtils::createDir(FileUtils::joinPaths($this->test_dir, 'daemon_job_queue'));

        $core = new Core();
        $config = new Config($core);
        $config->loadMasterConfigs($this->master_configs_dir);
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $core->setConfig($config);

        $instructor = new User($core);
        $instructor->setId('instructor');
        $core->setUser($instructor);

        $_POST['name'] = 'course_repo_url';
        $_POST['entry'] = 'https://example.com/course.git';
        $controller = new ConfigurationController($core);
        $controller->updateConfiguration();
        $_POST = [];
        $config->loadCourseJson('f19', 'sample', $this->course_config);
        $controller = new ConfigurationController($core);

        $processing_file = FileUtils::joinPaths(
            $this->test_dir,
            'daemon_job_queue',
            'PROCESSING_sync_course_repo__f19__sample.json'
        );
        file_put_contents($processing_file, '{}');

        $response = $controller->pullCourseRepository();
        $this->assertEquals('fail', $response->json['status']);
        $this->assertEquals('A repository pull is already in progress', $response->json['message']);
    }
}
