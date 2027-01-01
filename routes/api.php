<?php

use App\Core\Authorization;
use App\Core\Database;
use App\Core\RedisClient;
use App\Modules\Auth\AuthController;
use App\Modules\Auth\AuthMiddleware;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\TelegramAuthController;
use App\Modules\Auth\TelegramAuthService;
use App\Modules\Blog\BlogController;
use App\Modules\Dashboard\DashboardController;
use App\Modules\Courses\CourseController;
use App\Modules\Courses\CourseService;
use App\Modules\Instructors\InstructorController;
use App\Modules\Instructors\InstructorService;
use App\Modules\Public\PublicController;
use App\Modules\Students\StudentController;
use App\Modules\Students\StudentService;
use App\Modules\Subscription\SubscriptionController;
use App\Modules\Subscription\SubscriptionService;
use App\Modules\Supporters\SupporterController;
use App\Modules\Supporters\SupporterService;
use App\Modules\Exams\ExamController;
use App\Modules\Exams\ExamService;
use App\Modules\Exams\ExamEventController;
use App\Modules\Exams\ExamBinController;
use App\Modules\WeeklyPlans\PlanController;
use App\Modules\WeeklyPlans\PlanService;
use App\Modules\Reports\ReportController;
use App\Modules\Reports\ReportService;
use App\Modules\Files\FileController;
use App\Modules\Files\FileService;
use App\Modules\Topics\TopicController;
use App\Modules\Topics\TopicService;
use App\Modules\Appointments\AppointmentController;
use App\Modules\Appointments\AppointmentService;
use App\Modules\Attendance\AttendanceController;
use App\Modules\Attendance\AttendanceService;
use App\Modules\Tutoring\TutoringController;
use App\Modules\Tutoring\TutoringService;
use App\Modules\ParentContacts\ParentContactController;
use App\Modules\ParentContacts\ParentContactService;
use App\Modules\Assignments\AssignmentController;
use App\Modules\Assignments\AssignmentService;
use App\Modules\Bot\BotAuth;
use App\Modules\Bot\BotController;
use App\Modules\Bot\BotServiceMiddleware;
use App\Modules\Linking\LinkController;
use App\Modules\Linking\LinkService;
use App\Modules\Broadcasts\BroadcastController;
use App\Modules\Broadcasts\BroadcastService;
use App\Modules\Outbox\OutboxController;
use App\Modules\Outbox\OutboxService;
use App\Modules\Stats\ContentAccessMiddleware;
use App\Modules\Stats\StatsController;
use App\Modules\Stats\StatsService;
use App\Modules\ActivityLogs\ActivityLogController;
use App\Modules\Settings\SmsSettingsController;
use App\Modules\Threads\SupporterThreadController;
use App\Modules\Threads\ThreadController;
use App\Modules\Threads\ThreadService;
use App\Modules\Admissions\AdmissionController;
use App\Modules\Admissions\AdmissionService;
use App\Modules\Testimonials\TestimonialController;
use App\Modules\Testimonials\TestimonialService;
use App\Modules\Curriculum\CurriculumController;
use App\Modules\Exams\ExamSessionController;
use App\Modules\Exams\AnswerSheetController;
use App\Modules\Exams\StudentAnswerSheetController;
use App\Modules\Lernito\LernitoController;
use App\Modules\Lernito\LernitoShelfArtifactController;
use App\Modules\Lernito\LernitoShelfPrintController;
use App\Modules\Tuition\TuitionController;
use App\Modules\InternalManagers\InternalManagerController;
use App\Modules\InternalManagers\InternalManagerService;
use App\Modules\DailySessions\SessionTemplateController;
use App\Modules\DailySessions\SessionTemplateService;
use App\Modules\DailySessions\DailySessionController;
use App\Modules\DailySessions\DailySessionService;
use App\Modules\Notifications\NotificationController;
use App\Modules\Notifications\NotificationService;
use App\Modules\DailySessions\ReferralController;
use App\Modules\DailySessions\ReferralService;
use App\Modules\DailySessions\CheckinController;
use App\Modules\DailySessions\CheckinService;
use App\Modules\TeacherQuestions\TeacherQuestionController;
use App\Modules\TeacherQuestions\TeacherQuestionService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Exception\HttpNotFoundException;

return function (App $app) {
    $authMiddleware = new AuthMiddleware();
    $authRateLimit = \App\Core\RateLimitMiddleware::forAuthenticatedUser();
    $publicIpLimit = \App\Core\RateLimitMiddleware::forPublicIp();
    $publicExamLimit = \App\Core\RateLimitMiddleware::forPublicExam();
    $publicTestimonialSubmitLimit = \App\Core\RateLimitMiddleware::forPublicTestimonialSubmit();
    $authAttemptLimit = \App\Core\RateLimitMiddleware::forAuthAttempt();
    $smsIpLimit = \App\Core\RateLimitMiddleware::forSmsEndpoint();
    $smsShareIpLimit = \App\Core\RateLimitMiddleware::forSmsEndpoint('send_sms');
    $requireAdmin = new Authorization('admin');
    $requireSupporter = new Authorization('supporter');
    $requireInternal = new Authorization('internal');
    $requireTeacher = new Authorization('teacher');
    $requireStaff = new Authorization('staff');
    $requireStudent = new Authorization('student');
    $requireStudentOnly = new Authorization('student_only');
    $requireOps = new Authorization('ops');
    $requireStaffOps = new Authorization('staff_ops');
    $requireExamEditor = new Authorization('exam_editor');
    $requireExamRead = new Authorization('exam_read');
    $requireExamOps = new Authorization('exam_ops');
    $requireExamDelete = new Authorization('exam_delete');
    $requireExamResultDelete = new Authorization('exam_result_delete');
    $requireExamBinRestore = new Authorization('exam_bin_restore');
    $requireExamBinPurge = new Authorization('exam_bin_purge');
    $requireFileDelete = new Authorization('file_delete');
    $requireAttendance = new Authorization('attendance');
    $requireSupporter = new Authorization('supporter');

    $authController = new AuthController(new AuthService());
    $telegramAuthController = new TelegramAuthController(new TelegramAuthService());
    $dashboardController = new DashboardController();
    $publicController = new PublicController();
    $blogController = new BlogController();
    $studentController = new StudentController(new StudentService());
    $courseController = new CourseController(new CourseService());
    $subscriptionController = new SubscriptionController(new SubscriptionService());
    $instructorController = new InstructorController(new InstructorService());
    $supporterController = new SupporterController(new SupporterService());
    $examController = new ExamController(new ExamService());
    $examEventController = new ExamEventController();
    $examBinController = new ExamBinController();
    $planController = new PlanController(new PlanService());
    $reportController = new ReportController(new ReportService());
    $fileController = new FileController(new FileService());
    $topicController = new TopicController(new TopicService());
    $appointmentController = new AppointmentController(new AppointmentService());
    $attendanceController = new AttendanceController(new AttendanceService());
    $tutoringController = new TutoringController(new TutoringService());
    $parentContactController = new ParentContactController(new ParentContactService());
    $assignmentController = new AssignmentController(new AssignmentService());
    $botController = new BotController();
    $linkController = new LinkController(new LinkService());
    $threadController = new ThreadController(new ThreadService());
    $supporterThreadController = new SupporterThreadController(new ThreadService());
    $outboxController = new OutboxController(new OutboxService());
    $broadcastController = new BroadcastController(new BroadcastService());
    $statsController = new StatsController(new StatsService());
    $activityLogController = new ActivityLogController();
    $smsSettingsController = new SmsSettingsController();
    $admissionController = new AdmissionController(new AdmissionService());
    $testimonialController = new TestimonialController(new TestimonialService());
    $lernitoController = new LernitoController();
    $curriculumController = new CurriculumController();
    $examSessionController = new ExamSessionController();
    $tuitionController = new TuitionController();
    $internalManagerController = new InternalManagerController(new InternalManagerService());
    $sessionTemplateController = new SessionTemplateController(new SessionTemplateService());
    $dailySessionController = new DailySessionController(new DailySessionService());
    $referralController = new ReferralController(new ReferralService());
    $checkinController = new CheckinController(new CheckinService());
    $teacherQuestionController = new TeacherQuestionController(new TeacherQuestionService());
    $notificationController = new NotificationController(new NotificationService());
    $requireContentAccess = new ContentAccessMiddleware();

    // Health
    $healthHandler = function (Request $request, Response $response): Response {
        $dbHealth = Database::checkHealth();
        $redisHealth = RedisClient::checkHealth();

        $overallStatus = !$dbHealth['connected']
            ? 'unhealthy'
            : ($redisHealth['status'] === 'disconnected' ? 'degraded' : 'healthy');

        $statusCode = $dbHealth['connected'] ? 200 : 503;

        $response->getBody()->write(json_encode([
            'success' => $dbHealth['connected'],
            'data' => [
                'status'   => $overallStatus,
                'database' => $dbHealth,
                'redis'    => $redisHealth,
                'version'  => '1.0.0',
                'time'     => date('Y-m-d H:i:s'),
            ],
            'pagination' => null,
            'error'      => null,
        ], JSON_UNESCAPED_UNICODE));

        return $response
            ->withStatus($statusCode)
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
    };

    $app->get('/health', $healthHandler);
    $app->get('/api/v1/health', $healthHandler);

    // Auth
    $app->post('/api/v1/auth/login', [$authController, 'login'])->add($authAttemptLimit);
    $app->post('/api/v1/auth/register', [$authController, 'register'])->add($publicIpLimit);
    $app->post('/api/v1/auth/verify-2fa', [$authController, 'verify2fa'])->add($authAttemptLimit);
    $app->post('/api/v1/auth/2fa/resend', [$authController, 'resend2fa'])->add($authAttemptLimit);
    $app->post('/api/v1/auth/2fa/switch-channel', [$authController, 'switch2faChannel'])->add($authAttemptLimit);
    $app->post('/api/v1/auth/password/forgot', [$authController, 'forgotPassword'])
        ->add($smsIpLimit)
        ->add($authAttemptLimit);
    $app->post('/api/v1/auth/password/verify', [$authController, 'verifyPasswordReset'])
        ->add($authAttemptLimit);
    $app->post('/api/v1/auth/password/reset', [$authController, 'resetPassword'])
        ->add($authAttemptLimit);
    $app->get('/api/v1/auth/me', [$authController, 'me'])->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/auth/change-password', [$authController, 'changePassword'])->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/auth/profile', [$authController, 'updateProfile'])->add($authRateLimit)->add($authMiddleware);
    // Logout clears the shared auth cookie and blacklists the active JWT (must work for expired cookies too).
    $app->post('/api/v1/auth/logout', [$authController, 'logout'])->add($publicIpLimit);

    // Impersonation (admin only, 2FA verified)
    $app->post('/api/v1/auth/impersonation/start', [$authController, 'impersonationStart'])
        ->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/auth/impersonation/exchange', [$authController, 'impersonationExchange'])
        ->add($publicIpLimit); // No auth middleware - uses one-time code
    $app->post('/api/v1/auth/impersonation/exit', [$authController, 'impersonationExit'])
        ->add($authRateLimit)->add($authMiddleware); // Requires impersonation token

    // Telegram Login Widget handoff (public; no JWT, no bot service key).
    $app->post('/api/v1/auth/telegram/verify', [$telegramAuthController, 'verify'])->add($publicIpLimit);
    $app->post('/api/v1/auth/telegram/register', [$telegramAuthController, 'register'])->add($publicIpLimit);
    $app->post('/api/v1/auth/telegram/link', [$telegramAuthController, 'link'])->add($authAttemptLimit);
    $app->post('/api/v1/auth/telegram/verify-2fa', [$telegramAuthController, 'verify2fa'])->add($authAttemptLimit);

    // Public
    $app->group('/api/v1/public', function ($group) use ($publicController, $blogController, $admissionController, $testimonialController) {
        $group->get('/courses', [$publicController, 'getCourses']);
        $group->get('/instructors', [$publicController, 'getInstructors']);
        $group->get('/supporters', [$publicController, 'getSupporters']);
        $group->get('/blog/posts', [$blogController, 'getPosts']);
        $group->get('/blog/posts/{slug}', [$blogController, 'getPost']);
        $group->get('/blog/categories', [$blogController, 'getCategories']);
        $group->get('/blog/categories/{category}/posts', [$blogController, 'getPostsByCategory']);
        $group->get('/admissions', [$admissionController, 'listPublic']);
        $group->get('/testimonials', [$testimonialController, 'listPublic']);
    })
        ->add(new \App\Core\PublicCacheMiddleware(300))
        ->add($publicIpLimit);

    // Public testimonial submission (exempt from PublicCacheMiddleware; strict per-IP rate limit)
    $app->post('/api/v1/public/testimonials', [$testimonialController, 'submitPublic'])
        ->add($publicTestimonialSubmitLimit);

    // Public shared exam result link (exempt from PublicCacheMiddleware; stricter 20/min rate limit)
    $app->get('/api/v1/public/exam-results/{token}', [$examController, 'getPublicSharedResult'])
        ->add($publicExamLimit);

    // Public shared practice-quiz summary link (exempt from PublicCacheMiddleware; stricter 20/min rate limit)
    $studentNotebookController = new \App\Modules\Notebook\StudentNotebookController();
    $app->get('/api/v1/public/practice-quizzes/{token}', [$studentNotebookController, 'getPublicSharedQuiz'])
        ->add($publicExamLimit);

    // Dashboard (protected)
    $app->get('/api/v1/dashboard/stats', [$dashboardController, 'stats'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Blog (protected)
    $app->get('/api/v1/blog/categories', [$blogController, 'getCategories'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/blog/images', [$blogController, 'uploadImage'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/blog/posts', [$blogController, 'getAllPosts'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/blog/posts/{id:[0-9]+}', [$blogController, 'getPostById'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/blog/posts', [$blogController, 'createPost'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/blog/posts/{id:[0-9]+}', [$blogController, 'updatePost'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/blog/posts/{id:[0-9]+}', [$blogController, 'deletePost'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Students (protected)
    $app->get('/api/v1/students/list', [$studentController, 'getList'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/overview', [$studentController, 'overview'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students', [$studentController, 'list'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/students', [$studentController, 'create'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}', [$studentController, 'get'])->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/students/{id:[0-9]+}', [$studentController, 'update'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/students/{id:[0-9]+}', [$studentController, 'delete'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/students/{id:[0-9]+}/create-account', [$studentController, 'createAccount'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/students/{id:[0-9]+}/reset-password', [$studentController, 'resetPassword'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/students/{id:[0-9]+}/toggle-status', [$studentController, 'toggleStatus'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/analytics/summary', [$studentController, 'analyticsSummary'])->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/analytics/week-detail', [$studentController, 'analyticsWeekDetail'])->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/analytics/subject-stats', [$studentController, 'analyticsSubjectStats'])->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/analytics/exam-trend', [$studentController, 'analyticsExamTrend'])->add($authRateLimit)->add($authMiddleware);

    // Lernito-enriched question-level analytics (staff only: admin, supporter, teacher)
    $questionAnalyticsController = new \App\Modules\Exams\QuestionAnalyticsController();
    $app->get('/api/v1/exams/analytics/difficulty', [$questionAnalyticsController, 'difficulty'])->add($requireStaff)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams/analytics/references', [$questionAnalyticsController, 'references'])->add($requireStaff)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams/analytics/shelf-profile', [$questionAnalyticsController, 'shelfProfile'])->add($requireStaff)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/analytics/difficulty', [$questionAnalyticsController, 'studentDifficulty'])->add($requireStaff)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exam-sessions/{id:[0-9]+}/analytics', [$questionAnalyticsController, 'sessionAnalytics'])->add($requireStaff)->add($authRateLimit)->add($authMiddleware);

    // Exam Builder Engine (admin + internal_manager only)
    $examBuilderController = new \App\Modules\ExamBuilder\ExamBuilderController();
    $app->group('/api/v1/exam-builder', function ($group) use ($examBuilderController) {
        $group->get('/facets', [$examBuilderController, 'facets']);
        $group->post('/preview', [$examBuilderController, 'preview']);
        $group->get('/exams', [$examBuilderController, 'listExams']);
        $group->post('/exams', [$examBuilderController, 'createExam']);
        $group->get('/exams/{id:[0-9]+}', [$examBuilderController, 'getExam']);
        $group->post('/exams/{id:[0-9]+}/replace-question', [$examBuilderController, 'replaceQuestion']);
        $group->post('/exams/{id:[0-9]+}/finalize', [$examBuilderController, 'finalize']);
        $group->post('/exams/{id:[0-9]+}/sync-answers', [$examBuilderController, 'syncAnswers']);
        $group->post('/exams/{id:[0-9]+}/pdf', [$examBuilderController, 'renderPdf']);
        $group->delete('/exams/{id:[0-9]+}', [$examBuilderController, 'archiveExam']);
    })->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{studentId:[0-9]+}/parent-contacts', [$parentContactController, 'list'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/students/{studentId:[0-9]+}/parent-contacts', [$parentContactController, 'create'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/students/{studentId:[0-9]+}/parent-contacts/{id:[0-9]+}', [$parentContactController, 'update'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/students/{studentId:[0-9]+}/parent-contacts/{id:[0-9]+}', [$parentContactController, 'delete'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/shelves', [$examSessionController, 'listStudentShelves'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/students/{id:[0-9]+}/shelves', [$examSessionController, 'assignStudentShelf'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/students/{id:[0-9]+}/shelves/{shelfId:[0-9]+}', [$examSessionController, 'unassignStudentShelf'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);

    // Student-facing shelves (student role only, ownership enforced via StudentScope)
    $studentShelfController = new \App\Modules\Students\StudentShelfController();
    $app->get('/api/v1/student/shelves', [$studentShelfController, 'listShelves'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/shelves/{id:[0-9]+}/content', [$studentShelfController, 'getShelfContent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/shelves/{id:[0-9]+}/download', [$studentShelfController, 'downloadQuestionPdf'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Student answer reports (read-only; owner is derived from JWT in the controller).
    $studentAnswerSheetController = new StudentAnswerSheetController();
    $app->get('/api/v1/student/answer-sheets', [$studentAnswerSheetController, 'list'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/answer-sheets/{id:[0-9]+}', [$studentAnswerSheetController, 'get'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Descriptive exam scores (simple manual paper-exam scores: subject, term, score/max_score)
    $descriptiveExamController = new \App\Modules\DescriptiveExams\DescriptiveExamController();
    $app->get('/api/v1/descriptive-exams', [$descriptiveExamController, 'list'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/descriptive-exams/subjects', [$descriptiveExamController, 'listSubjects'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/descriptive-exams', [$descriptiveExamController, 'create'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/descriptive-exams/bulk', [$descriptiveExamController, 'createBulk'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/descriptive-exams/{id:[0-9]+}', [$descriptiveExamController, 'update'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/descriptive-exams/{id:[0-9]+}', [$descriptiveExamController, 'delete'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/descriptive-exams', [$descriptiveExamController, 'listStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Student mistake notebook, PDF download, self-quiz, and share links
    $app->get('/api/v1/student/notebook/summary', [$studentNotebookController, 'summary'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/notebook', [$studentNotebookController, 'listItems'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/student/notebook/progress', [$studentNotebookController, 'setProgress'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/notebook/pdf', [$studentNotebookController, 'generatePdf'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/notebook/quizzes', [$studentNotebookController, 'listQuizzes'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/notebook/quizzes', [$studentNotebookController, 'createQuiz'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/notebook/quizzes/{id:[0-9]+}', [$studentNotebookController, 'getQuiz'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/notebook/quizzes/{id:[0-9]+}/submit', [$studentNotebookController, 'submitQuiz'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/notebook/quizzes/{id:[0-9]+}/mark-mastered', [$studentNotebookController, 'markQuizMastered'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/notebook/quizzes/{id:[0-9]+}/share-link', [$studentNotebookController, 'createShareLink'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/student/notebook/quizzes/{id:[0-9]+}/share-link', [$studentNotebookController, 'revokeShareLink'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Online exams (Lernito interactive/answer-sheet + uploaded PDF with manual answer release)
    $onlineExamController = new \App\Modules\OnlineExams\OnlineExamController();
    $app->get('/api/v1/online-exams', [$onlineExamController, 'listAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/online-exams', [$onlineExamController, 'createAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/online-exams/{id:[0-9]+}', [$onlineExamController, 'getAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/online-exams/{id:[0-9]+}', [$onlineExamController, 'updateAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/online-exams/{id:[0-9]+}', [$onlineExamController, 'updateAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/online-exams/{id:[0-9]+}/release', [$onlineExamController, 'toggleRelease'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/online-exams/{id:[0-9]+}/students', [$onlineExamController, 'assignStudents'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/online-exams/{id:[0-9]+}/students/{studentId:[0-9]+}', [$onlineExamController, 'removeStudent'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/online-exams/{id:[0-9]+}', [$onlineExamController, 'deleteAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/online-exams/{id:[0-9]+}/pdf/{kind:question|answer}', [$onlineExamController, 'downloadPdfAdmin'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);

    $app->get('/api/v1/student/online-exams', [$onlineExamController, 'listStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/online-exams/{id:[0-9]+}', [$onlineExamController, 'getStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/online-exams/{id:[0-9]+}/start', [$onlineExamController, 'startStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/online-exams/{id:[0-9]+}/questions', [$onlineExamController, 'questionsStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/student/online-exams/{id:[0-9]+}/answers', [$onlineExamController, 'saveDraftStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/online-exams/{id:[0-9]+}/submit', [$onlineExamController, 'submitStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/online-exams/{id:[0-9]+}/pdf/{kind:question|answer}', [$onlineExamController, 'downloadPdfStudent'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Courses (protected)
    $app->get('/api/v1/courses', [$courseController, 'list'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/courses', [$courseController, 'create'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/courses/{id:[0-9]+}', [$courseController, 'get'])->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/courses/{id:[0-9]+}', [$courseController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/courses/{id:[0-9]+}', [$courseController, 'delete'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Course Subscriptions (protected)
    $app->get('/api/v1/subscriptions', [$subscriptionController, 'list'])->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/subscriptions/me', [$subscriptionController, 'mySubscriptions'])->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/subscriptions', [$subscriptionController, 'create'])->add($requireStudent)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/courses/{id:[0-9]+}/enroll', [$subscriptionController, 'enrollCourse'])->add($requireStudent)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/subscriptions/{id:[0-9]+}', [$subscriptionController, 'get'])->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/subscriptions/{id:[0-9]+}', [$subscriptionController, 'update'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/subscriptions/{id:[0-9]+}/status', [$subscriptionController, 'updateStatus'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/subscriptions/{id:[0-9]+}/status', [$subscriptionController, 'updateStatus'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/subscriptions/{id:[0-9]+}/tuition', [$subscriptionController, 'updateTuition'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/subscriptions/{id:[0-9]+}', [$subscriptionController, 'delete'])->add($requireStudent)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/students/{id:[0-9]+}/subscriptions', [$subscriptionController, 'studentSubscriptions'])->add($authRateLimit)->add($authMiddleware);

    // Tuition Management v1 (ops read/payments/export/receipt; supporter+ suggestions; admin-only term creation/edit/reverse/audit)
    $app->get('/api/v1/tuition/term-suggestions', [$tuitionController, 'termSuggestions'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tuition/terms/bulk', [$tuitionController, 'createTermsBulk'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/terms', [$tuitionController, 'listTerms'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/summary', [$tuitionController, 'summary'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/terms/{id:[0-9]+}', [$tuitionController, 'getTerm'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/tuition/terms/{id:[0-9]+}', [$tuitionController, 'updateTerm'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tuition/terms/{id:[0-9]+}/payments', [$tuitionController, 'recordPayment'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tuition/payments/{id:[0-9]+}/reverse', [$tuitionController, 'reversePayment'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/students/{student_id:[0-9]+}/statement', [$tuitionController, 'studentStatement'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/audit-log', [$tuitionController, 'auditLog'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/export', [$tuitionController, 'export'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/payments/{id:[0-9]+}/receipt', [$tuitionController, 'paymentReceipt'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/receipts', [$tuitionController, 'listReceipts'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tuition/receipts/{id:[0-9]+}/file', [$tuitionController, 'downloadReceiptFile'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tuition/receipts/{id:[0-9]+}/approve', [$tuitionController, 'approveReceipt'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tuition/receipts/{id:[0-9]+}/reject', [$tuitionController, 'rejectReceipt'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Student-facing Tuition (statement + card-to-card receipt upload)
    $studentTuitionController = new \App\Modules\Tuition\StudentTuitionController();
    $app->get('/api/v1/student/tuition/statement', [$studentTuitionController, 'statement'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/tuition/terms/{id:[0-9]+}/receipts', [$studentTuitionController, 'submitReceipt'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/tuition/receipts/{id:[0-9]+}/file', [$studentTuitionController, 'downloadReceiptFile'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Student-facing Attendance & Remedial History (read-only)
    $studentAttendanceController = new \App\Modules\Attendance\StudentAttendanceController();
    $app->get('/api/v1/student/attendance', [$studentAttendanceController, 'list'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Student-facing Weekly Plan (read-only)
    $studentWeeklyPlanController = new \App\Modules\WeeklyPlans\StudentWeeklyPlanController();
    $app->get('/api/v1/student/weekly-plan', [$studentWeeklyPlanController, 'show'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Student-facing Telegram Link Status & Self-Unlink
    $studentTelegramController = new \App\Modules\Linking\StudentTelegramController();
    $app->get('/api/v1/student/telegram', [$studentTelegramController, 'status'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/student/telegram/unlink', [$studentTelegramController, 'unlink'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Smart Alerts & Early-Warning Insights (admin/ops + student self-insights)
    $smartAlertsController = new \App\Modules\Dashboard\SmartAlertsController();
    $app->get('/api/v1/dashboard/smart-alerts', [$smartAlertsController, 'adminAlerts'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/student/smart-insights', [$smartAlertsController, 'studentInsights'])->add($requireStudentOnly)->add($authRateLimit)->add($authMiddleware);

    // Instructors (protected)
    $app->get('/api/v1/instructors', [$instructorController, 'list'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/instructors', [$instructorController, 'create'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/instructors/{id:[0-9]+}', [$instructorController, 'get'])->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/instructors/{id:[0-9]+}', [$instructorController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/instructors/{id:[0-9]+}', [$instructorController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/instructors/{id:[0-9]+}', [$instructorController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/instructors/{id:[0-9]+}', [$instructorController, 'delete'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/instructors/{id:[0-9]+}/account', [$instructorController, 'createAccount'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/instructors/{id:[0-9]+}/account/reset-password', [$instructorController, 'resetAccountPassword'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Supporters (protected)
    $app->get('/api/v1/supporters', [$supporterController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/supporters/missing-phone', [$supporterController, 'missingPhone'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/supporters', [$supporterController, 'create'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/supporters/{id:[0-9]+}', [$supporterController, 'get'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/supporters/{id:[0-9]+}', [$supporterController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/supporters/{id:[0-9]+}', [$supporterController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/supporters/{id:[0-9]+}', [$supporterController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/supporters/{id:[0-9]+}/avatar', [$supporterController, 'uploadAvatar'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/supporters/{id:[0-9]+}/avatar', [$supporterController, 'deleteAvatar'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/supporters/{id:[0-9]+}', [$supporterController, 'delete'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Admissions / Achievers (admin only)
    $app->get('/api/v1/admissions', [$admissionController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admissions', [$admissionController, 'create'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admissions/{id:[0-9]+}', [$admissionController, 'get'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/admissions/{id:[0-9]+}', [$admissionController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/admissions/{id:[0-9]+}', [$admissionController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admissions/{id:[0-9]+}', [$admissionController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/admissions/{id:[0-9]+}/status', [$admissionController, 'updateStatus'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/admissions/{id:[0-9]+}/status', [$admissionController, 'updateStatus'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/admissions/{id:[0-9]+}', [$admissionController, 'delete'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Testimonials (admin moderation + direct creation)
    $app->get('/api/v1/testimonials', [$testimonialController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/testimonials', [$testimonialController, 'create'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/testimonials/bulk-reject', [$testimonialController, 'bulkReject'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/testimonials/{id:[0-9]+}', [$testimonialController, 'get'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/testimonials/{id:[0-9]+}', [$testimonialController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/testimonials/{id:[0-9]+}', [$testimonialController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/testimonials/{id:[0-9]+}/moderate', [$testimonialController, 'moderate'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/testimonials/{id:[0-9]+}/moderate', [$testimonialController, 'moderate'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/testimonials/{id:[0-9]+}', [$testimonialController, 'delete'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Student → supporter assignments (canonical). Admin only.
    $app->get('/api/v1/assignments/students', [$assignmentController, 'listStudents'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/assignments', [$assignmentController, 'assign'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/assignments/{studentId:[0-9]+}', [$assignmentController, 'unassign'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/assignments/supporters/{supporterId:[0-9]+}/students', [$assignmentController, 'supporterStudents'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/assignments/history/{studentId:[0-9]+}', [$assignmentController, 'history'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/assignments/initial-fill', [$assignmentController, 'initialFill'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // ─────────────────────────────────────────────────────────────
    // Bot gateway. Service-key protected, never JWT.
    // Exempt from all per-IP rate limits (server-to-server single IP).
    // ─────────────────────────────────────────────────────────────

    // Group 1: service-key only (no actor). Used for ping, resolve, link,
    // register, identity management, and the outbox pull protocol.
    $app->group('/api/v1/bot', function ($group) use (
        $botController,
        $linkController,
        $outboxController,
    ) {
        $group->get('/ping', [$botController, 'ping']);

        // ورود/ثبت‌نام از طریق ربات
        $group->post('/resolve', [$botController, 'resolve']);
        $group->post('/link-phone', [$botController, 'linkPhone']);
        $group->post('/register', [$botController, 'register']);

        // مدیریت هویت
        $group->post('/identity/lookup', [$linkController, 'lookup']);
        $group->post('/identity/link', [$linkController, 'link']);
        $group->get('/identity/resolve', [$linkController, 'resolve']);
        $group->post('/identity/unlink', [$linkController, 'unlink']);
        $group->post('/identity/block', [$linkController, 'block']);
        $group->post('/identity/unblock', [$linkController, 'unblock']);

        // Outbox pull/report protocol (bot worker; service key only)
        $group->post('/outbox/claim', [$outboxController, 'claim']);
        $group->post('/outbox/report', [$outboxController, 'report']);
    })->add(new BotServiceMiddleware());

    // Group 2: service-key + actor. Threads, supporter tools, broadcasts.
    // NOTE on `.add()` ordering in Slim: the LAST added middleware runs FIRST,
    // so BotServiceMiddleware (service-key check) runs before BotAuth (actor).
    $app->group('/api/v1/bot', function ($group) use (
        $botController,
        $threadController,
        $supporterThreadController,
        $broadcastController,
    ) {
        $group->get('/me', [$botController, 'me']);

        // Threads & messages (acting on behalf of a linked account)
        $group->post('/threads/messages', [$threadController, 'sendMessage']);
        $group->get('/threads/day', [$threadController, 'getDay']);
        $group->get('/threads/weekly', [$threadController, 'weekly']);
        $group->post('/threads/read', [$threadController, 'markRead']);

        $group->get('/supporter/inbox', [$supporterThreadController, 'inbox']);
        $group->get('/supporter/students', [$supporterThreadController, 'students']);
        $group->get('/supporter/students/{studentId:[0-9]+}/unread', [$supporterThreadController, 'unread']);
        $group->post('/supporter/reply', [$supporterThreadController, 'reply']);

        // Broadcasts (supporter → own students)
        $group->post('/broadcasts/preview', [$broadcastController, 'preview']);
        $group->post('/broadcasts/confirm', [$broadcastController, 'confirm']);
        $group->get('/broadcasts', [$broadcastController, 'list']);
        $group->get('/broadcasts/{id:[0-9]+}', [$broadcastController, 'get']);
    })
        ->add(new BotAuth())
        ->add(new BotServiceMiddleware());

    // Exams (protected)
    $app->get('/api/v1/exam-bin', [$examBinController, 'list'])->add($requireExamBinRestore)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-bin/{id:[0-9]+}/restore', [$examBinController, 'restore'])->add($requireExamBinRestore)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/exam-bin/{id:[0-9]+}', [$examBinController, 'purge'])->add($requireExamBinPurge)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/exam-results/{id:[0-9]+}', [$examBinController, 'deleteResult'])->add($requireExamResultDelete)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exam-events', [$examEventController, 'list'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-events', [$examEventController, 'create'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-events/{eventId:[0-9]+}/students/{studentId:[0-9]+}/start', [$examEventController, 'start'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-events/{eventId:[0-9]+}/students/{studentId:[0-9]+}/finish', [$examEventController, 'finish'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams', [$examController, 'getAll'])->add($requireExamRead)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams/dates', [$examController, 'getDates'])->add($requireExamRead)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams/students', [$examController, 'getStudents'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams/details', [$examController, 'getDetails'])->add($requireExamRead)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/exams/comments', [$examController, 'upsertComment'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exams/share-links', [$examController, 'listShareLinks'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exams/share-links', [$examController, 'createShareLink'])->add($smsShareIpLimit)->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exams/share-links/send-sms', [$examController, 'sendShareLinkSms'])->add($smsIpLimit)->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/exams/share-links/{id:[0-9]+}', [$examController, 'revokeShareLink'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exams/share-links/{id:[0-9]+}/revoke', [$examController, 'revokeShareLink'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exams', [$examController, 'save'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/exams', [$examController, 'delete'])->add($requireExamDelete)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/exams/{id:[0-9]+}', [$examController, 'update'])->add($requireExamEditor)->add($authRateLimit)->add($authMiddleware);

    // Exam Sessions (Phase 2: Lernito shelf -> smart pre-filled exam entry form)
    $app->get('/api/v1/exam-sessions', [$examSessionController, 'listSessions'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-sessions', [$examSessionController, 'createSession'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/exam-sessions/{id:[0-9]+}', [$examSessionController, 'getSession'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/exam-sessions/{id:[0-9]+}/topics', [$examSessionController, 'updateTopics'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-sessions/{id:[0-9]+}/recalculate', [$examSessionController, 'recalculateTopics'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);

    // Electronic Answer Sheet — raw answers -> key-based grading -> results
    $answerSheetController = new AnswerSheetController();
    $app->get('/api/v1/exam-sessions/{id:[0-9]+}/answer-sheet', [$answerSheetController, 'getKeyPreview'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/exam-sessions/{id:[0-9]+}/answer-sheet', [$answerSheetController, 'saveSheet'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/exam-sessions/{id:[0-9]+}/answer-sheet/apply', [$answerSheetController, 'applySheet'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);

    // Curriculum Tree & Smart Autocomplete (backed by canonical `curriculum_nodes`)
    $app->get('/api/v1/curriculum/autocomplete', [$curriculumController, 'autocomplete'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/curriculum/nodes', [$curriculumController, 'listNodes'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/curriculum/nodes/{id:[0-9]+}/path', [$curriculumController, 'getNodePath'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);

    // Weekly Plans (temporary: admin-only while the planner is being migrated)
    $app->get('/api/v1/plans', [$planController, 'get'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/plans', [$planController, 'save'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/plans', [$planController, 'clear'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/plans/{id:[0-9]+}', [$planController, 'getOne'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/plans/{id:[0-9]+}', [$planController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/plans/{id:[0-9]+}', [$planController, 'deleteOne'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/plans/templates', [$planController, 'getTemplates'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/plans/templates/{id:[0-9]+}', [$planController, 'getTemplate'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/plans/templates', [$planController, 'saveTemplate'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/plans/templates/{id:[0-9]+}', [$planController, 'deleteTemplate'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/plans/templates/{id:[0-9]+}/apply', [$planController, 'applyTemplate'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/color-rules', [$planController, 'getColorRules'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/color-rules', [$planController, 'saveColorRules'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/color-rules', [$planController, 'resetColorRules'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Reports (protected)
    $app->get('/api/v1/reports', [$reportController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/reports/stats', [$reportController, 'stats'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Files (protected)
    $app->get('/api/v1/files', [$fileController, 'list'])->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/files/upload', [$fileController, 'upload'])->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/files/{id:[0-9]+}/download', [$fileController, 'download'])->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/files/{id:[0-9]+}', [$fileController, 'delete'])->add($requireFileDelete)->add($authRateLimit)->add($authMiddleware);

    // Topics (protected)
    $app->get('/api/v1/topics', [$topicController, 'getChildren'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/topics/{parent_id:[0-9]+}', [$topicController, 'getChildren'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/topics/search', [$topicController, 'search'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/topics/{id:[0-9]+}/path', [$topicController, 'getPath'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/subjects/{grade:[0-9]+}', [$topicController, 'getSubjectsForGrade'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);

    // Appointments (protected)
    $app->get('/api/v1/appointments', [$appointmentController, 'list'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/appointments', [$appointmentController, 'create'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/appointments/{id:[0-9]+}', [$appointmentController, 'update'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/appointments/{id:[0-9]+}/status', [$appointmentController, 'updateStatus'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/appointments/{id:[0-9]+}', [$appointmentController, 'delete'])->add($requireOps)->add($authRateLimit)->add($authMiddleware);

    // Appointment Weekly SMS Reminders (admin & internal_manager)
    $app->get('/api/v1/appointments/sms/preview', [$appointmentController, 'previewSms'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/appointments/sms/send', [$appointmentController, 'sendSms'])->add($smsIpLimit)->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/appointments/sms/log', [$appointmentController, 'smsLog'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);

    // Attendance (protected)
    $app->get('/api/v1/attendance', [$attendanceController, 'list'])->add($requireAttendance)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/attendance/print', [$attendanceController, 'printList'])->add($requireAttendance)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/attendance/entries', [$attendanceController, 'upsertEntry'])->add($requireAttendance)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/attendance/{id:[0-9]+}/times', [$attendanceController, 'setTime'])->add($requireAttendance)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/attendance/guests', [$attendanceController, 'addGuest'])->add($requireAttendance)->add($authRateLimit)->add($authMiddleware);

    // Tutoring (teacher panel + live board)
    $app->get('/api/v1/tutoring/me', [$tutoringController, 'me'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/tutoring/status', [$tutoringController, 'setStatus'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tutoring/students', [$tutoringController, 'students'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tutoring/sessions', [$tutoringController, 'startSession'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tutoring/sessions/{id:[0-9]+}/end', [$tutoringController, 'endSession'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tutoring/board', [$tutoringController, 'board'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tutoring/classrooms', [$tutoringController, 'listClassrooms'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tutoring/standard-lessons', [$tutoringController, 'standardLessons'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/tutoring/classrooms', [$tutoringController, 'createClassroom'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tutoring/classrooms/audit-logs', [$tutoringController, 'listClassroomAuditLogs'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/tutoring/classrooms/{id:[0-9]+}/audit-logs', [$tutoringController, 'listClassroomAuditLogs'])->add($requireStaffOps)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/tutoring/classrooms/{id:[0-9]+}', [$tutoringController, 'updateClassroom'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/tutoring/classrooms/{id:[0-9]+}', [$tutoringController, 'deleteClassroom'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);

    // Session Templates (weekday templates for daily remedial sessions; admin & internal_manager)
    $app->get('/api/v1/session-templates', [$sessionTemplateController, 'list'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/session-templates', [$sessionTemplateController, 'create'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/session-templates/{id:[0-9]+}', [$sessionTemplateController, 'get'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/session-templates/{id:[0-9]+}', [$sessionTemplateController, 'update'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/session-templates/{id:[0-9]+}', [$sessionTemplateController, 'delete'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);

    // Daily Remedial Sessions, Referrals & Check-ins (internal_manager + admin)
    $app->get('/api/v1/daily-sessions', [$dailySessionController, 'list'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/daily-sessions/current', [$dailySessionController, 'current'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions', [$dailySessionController, 'openOrGet'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/daily-sessions/{id:[0-9]+}/board', [$dailySessionController, 'board'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/students', [$dailySessionController, 'addStudent'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/daily-sessions/{id:[0-9]+}/students/{student_id:[0-9]+}', [$dailySessionController, 'removeStudent'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/students/{student_id:[0-9]+}/absent', [$dailySessionController, 'markStudentAbsent'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/students/{student_id:[0-9]+}/present', [$dailySessionController, 'markStudentPresent'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/students/{student_id:[0-9]+}/exam/start', [$dailySessionController, 'startStudentExam'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/students/{student_id:[0-9]+}/exam/finish', [$dailySessionController, 'finishStudentExam'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/students/{student_id:[0-9]+}/exam/reset', [$dailySessionController, 'resetStudentExam'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/classrooms', [$dailySessionController, 'addClassroom'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/daily-sessions/{id:[0-9]+}/classrooms/{classroom_id:[0-9]+}', [$dailySessionController, 'removeClassroom'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/referrals', [$referralController, 'create'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/referrals/{id:[0-9]+}/cancel', [$referralController, 'cancel'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/close', [$dailySessionController, 'close'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/daily-sessions/{id:[0-9]+}/checkin-qr', [$checkinController, 'getQr'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/daily-sessions/{id:[0-9]+}/checkins/manual', [$checkinController, 'manualCheckin'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);

    // Teacher Panel: QR Check-in & Own Referrals (teacher + admin)
    $app->post('/api/v1/checkin', [$checkinController, 'checkinQr'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/teacher/referrals', [$referralController, 'teacherReferrals'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/referrals/{id:[0-9]+}/start', [$referralController, 'start'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/referrals/{id:[0-9]+}/end', [$referralController, 'end'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/referrals/{id:[0-9]+}/comment', [$referralController, 'saveComment'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);

    // In-app Notifications (user-scoped; teacher referral alerts, etc.)
    $app->get('/api/v1/notifications', [$notificationController, 'list'])->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/notifications/{id:[0-9]+}/read', [$notificationController, 'markRead'])->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/notifications/read-all', [$notificationController, 'markAllRead'])->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/teacher/question-mark-tags', [$teacherQuestionController, 'listTags'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/teacher/students/{student_id:[0-9]+}/exams', [$teacherQuestionController, 'listStudentExams'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/teacher/exam-sessions/{exam_session_id:[0-9]+}/questions', [$teacherQuestionController, 'getExamQuestions'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->put('/api/v1/teacher/exam-sessions/{exam_session_id:[0-9]+}/question-marks', [$teacherQuestionController, 'upsertMark'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/teacher/exam-sessions/{exam_session_id:[0-9]+}/question-marks', [$teacherQuestionController, 'deleteMark'])->add($requireTeacher)->add($authRateLimit)->add($authMiddleware);

    // Admin Teacher Check-ins Report & Internal Manager Accounts (admin only)
    $app->get('/api/v1/checkins', [$checkinController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/internal-managers', [$internalManagerController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/internal-managers', [$internalManagerController, 'create'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/admin/internal-managers/{id:[0-9]+}', [$internalManagerController, 'update'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/internal-managers/{id:[0-9]+}/reset-password', [$internalManagerController, 'resetPassword'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Admin activity logs (monitor actions of admins, supporters, and teachers)
    $app->get('/api/v1/admin/activity-logs', [$activityLogController, 'list'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/activity-logs/stats', [$activityLogController, 'stats'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Admin SMS pattern settings (separate Melipayamak bodyId per purpose: auth_2fa, appointment_reminder, exam_result)
    $app->get('/api/v1/admin/sms/patterns', [$smsSettingsController, 'getPatterns'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);
    $app->map(['PUT', 'PATCH'], '/api/v1/admin/sms/patterns', [$smsSettingsController, 'updatePatterns'])->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // Lernito Question Bank Sync, Shelf Search & Print (internal_manager + admin; read/lazy content also exam_ops)
    $shelfPrintController = new LernitoShelfPrintController();
    $app->get('/api/v1/admin/lernito/accounts', [$shelfPrintController, 'accounts'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/shelves', [$examSessionController, 'listShelves'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->patch('/api/v1/admin/lernito/shelves/{id:[0-9]+}/display-name', [$shelfPrintController, 'updateDisplayName'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/shelves/{id:[0-9]+}/assign-students', [$shelfPrintController, 'assignStudents'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/shelves/{id:[0-9]+}/content', [$lernitoController, 'shelfContent'])->add($requireExamOps)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/shelves/{id:[0-9]+}/content/refresh', [$lernitoController, 'refreshShelfContent'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/shelves/pdf', [$shelfPrintController, 'generatePdfs'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/shelves/links', [$shelfPrintController, 'generateLinks'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/pdfs', [$shelfPrintController, 'listPdfs'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/pdfs/{artifactId:[a-fA-F0-9-]+}/download', [$shelfPrintController, 'downloadPdf'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/logo', [$shelfPrintController, 'getLogo'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/logo', [$shelfPrintController, 'saveLogo'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->delete('/api/v1/admin/lernito/logo', [$shelfPrintController, 'deleteLogo'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/artifacts/unlinked', [$shelfPrintController, 'listUnlinkedArtifacts'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/artifacts/attach', [$shelfPrintController, 'attachLegacyArtifact'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $shelfArtifactController = new LernitoShelfArtifactController();
    $app->post('/api/v1/admin/lernito/shelf-artifacts', [$shelfArtifactController, 'register'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/sync', [$lernitoController, 'triggerSync'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->get('/api/v1/admin/lernito/sync/status', [$lernitoController, 'syncStatus'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);
    $app->post('/api/v1/admin/lernito/missing/retry', [$lernitoController, 'retryMissing'])->add($requireInternal)->add($authRateLimit)->add($authMiddleware);

    // Node shelf service → PHP: effective question count (service-key auth, no JWT)
    $app->post('/api/v1/admin/lernito/shelves/effective-count', [$lernitoController, 'storeEffectiveCount'])->add($authRateLimit);

    // Admin statistics (admin JWT). Content reading has a separate permission.
    $app->group('/api/v1/admin/stats', function ($group) use ($statsController, $activityLogController, $requireContentAccess) {
        $group->get('/reports/overview', [$statsController, 'overview']);
        $group->get('/reports/by-major', [$statsController, 'byMajor']);
        $group->get('/reports/by-supporter', [$statsController, 'bySupporter']);
        $group->get('/students/no-report', [$statsController, 'noReport']);
        $group->get('/supporters/performance', [$statsController, 'performance']);
        $group->get('/students/{id:[0-9]+}/history', [$statsController, 'history']);
        $group->get('/students/{id:[0-9]+}/thread', [$statsController, 'thread'])->add($requireContentAccess);
        $group->get('/activity-logs', [$activityLogController, 'list']);
        $group->get('/activity-logs/stats', [$activityLogController, 'stats']);
    })->add($requireAdmin)->add($authRateLimit)->add($authMiddleware);

    // ─────────────────────────────────────────────────────────────
    // Read-only MCP analytics gateway. Dedicated X-Mcp-Key + GET/HEAD only.
    // ─────────────────────────────────────────────────────────────
    $mcpController = new \App\Modules\Mcp\McpController();
    $app->group('/api/v1/mcp', function ($group) use ($mcpController, $smartAlertsController) {
        $group->get('/health', [$mcpController, 'health']);
        $group->get('/admins/{id:[0-9]+}/status', [$mcpController, 'adminStatus']);
        $group->get('/me', [$mcpController, 'me']);
        $group->get('/overview', [$mcpController, 'overview']);
        $group->get('/students', [$mcpController, 'listStudents']);
        $group->get('/students/{id:[0-9]+}/profile', [$mcpController, 'studentProfile']);
        $group->get('/exams/results', [$mcpController, 'examResults']);
        $group->get('/exams/analytics/subjects', [$mcpController, 'examSubjectAnalytics']);
        $group->get('/exams/analytics/cohorts', [$mcpController, 'examCohortAnalytics']);
        $group->get('/exams/analytics/difficulty', [$mcpController, 'examDifficultyAnalytics']);
        $group->get('/exams/analytics/references', [$mcpController, 'examReferenceAnalytics']);
        $group->get('/exams/analytics/shelf-profile', [$mcpController, 'examShelfDifficultyProfile']);
        $group->get('/exam-builder/facets', [$mcpController, 'examBuilderFacets']);
        $group->get('/exam-sessions', [$mcpController, 'examSessions']);
        $group->get('/notebook/analytics', [$mcpController, 'notebookAnalytics']);
        $group->get('/online-exams', [$mcpController, 'onlineExams']);
        $group->get('/online-exams/{id:[0-9]+}', [$mcpController, 'onlineExamDetail']);
        $group->get('/teacher-marks/analytics', [$mcpController, 'teacherMarksAnalytics']);
        $group->get('/daily-sessions', [$mcpController, 'dailySessions']);
        $group->get('/referrals', [$mcpController, 'referrals']);
        $group->get('/referrals/effectiveness', [$mcpController, 'referralEffectiveness']);
        $group->get('/attendance/students', [$mcpController, 'studentAttendance']);
        $group->get('/attendance/teachers', [$mcpController, 'teacherAttendance']);
        $group->get('/tuition/summary', [$mcpController, 'tuitionSummary']);
        $group->get('/tuition/terms', [$mcpController, 'tuitionTerms']);
        $group->get('/appointments', [$mcpController, 'appointments']);
        $group->get('/activity-logs', [$mcpController, 'activityLogs']);
        $group->get('/sms/stats', [$mcpController, 'smsStats']);
        $group->get('/smart-alerts', [$smartAlertsController, 'mcpAlerts']);
    })
        ->add(\App\Core\RateLimitMiddleware::forMcpService())
        ->add(new \App\Modules\Mcp\McpServiceMiddleware());

    // Narrow write-scoped MCP gateway for Exam Builder only (separate X-Mcp-Write-Key, POST only)
    $app->group('/api/v1/mcp-write/exam-builder', function ($group) use ($mcpController) {
        $group->post('/preview', [$mcpController, 'examBuilderPreview']);
        $group->post('/exams', [$mcpController, 'examBuilderCreate']);
    })
        ->add(\App\Core\RateLimitMiddleware::forMcpService())
        ->add(new \App\Modules\Mcp\McpWriteMiddleware());

    // Preflight OPTIONS catch-all
    $app->options('/{routes:.+}', function (Request $request, Response $response) {
        return \App\Core\CorsMiddleware::applyHeaders(
            $request,
            $response->withStatus(204)->withHeader('Access-Control-Max-Age', '86400')
        );
    });

    // Catch-all 404
    $app->map(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '/api/v1/{routes:.+}', function (Request $request, Response $response) {
        throw new HttpNotFoundException($request);
    });
};
