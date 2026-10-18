<?php
/**
 * Lessons: who may watch, what reaches the browser, and the YouTube link.
 *
 * The gate failing open would look exactly like the gate working — a video
 * plays either way — so it is asserted here rather than clicked through.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class LessonTest extends TestCase
{
    private const VIDEO = 'dQw4w9WgXcQ';

    private int $courseId;
    private int $otherCourseId;
    private int $intakeId;
    private int $studentId;
    private int $enrollmentId;
    private int $moduleId;
    private int $lessonId;

    protected function setUp(): void
    {
        test_reset();
        $db = test_owner();

        $this->courseId = (int) $db->query("SELECT id FROM courses WHERE slug = 'six-month-intensive'")->fetchColumn();
        $this->otherCourseId = (int) $db->query("SELECT id FROM courses WHERE slug = 'one-year-professional'")->fetchColumn();

        // Starts today: one month due, and payMonths(1) makes them paid up.
        $db->prepare("INSERT INTO intakes (course_id, name, starts_on, status) VALUES (?, 'Online', ?, 'running')")
           ->execute([$this->courseId, date('Y-m-d')]);
        $this->intakeId = (int) $db->lastInsertId();

        $db->exec("INSERT INTO users (full_name, email, role, email_verified_at)
                   VALUES ('Hodan Warsame', 'hodan@example.com', 'student', NOW())");
        $this->studentId = (int) $db->lastInsertId();

        $db->prepare("INSERT INTO enrollments (user_id, intake_id, status, fee_agreed, fee_months)
                      VALUES (?, ?, 'active', 100.00, 6)")->execute([$this->studentId, $this->intakeId]);
        $this->enrollmentId = (int) $db->lastInsertId();

        $db->prepare("INSERT INTO modules (course_id, title, position) VALUES (?, 'Week 1', 0)")
           ->execute([$this->courseId]);
        $this->moduleId = (int) $db->lastInsertId();

        $this->lessonId = $this->makeLesson();
    }

    private function makeLesson(bool $published = true, bool $preview = false): int
    {
        test_owner()->prepare(
            'INSERT INTO lessons (module_id, title, body, youtube_id, is_published, is_free_preview)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$this->moduleId, 'What is a network?', 'Paid notes', self::VIDEO,
                    $published ? 1 : 0, $preview ? 1 : 0]);

        return (int) test_owner()->lastInsertId();
    }

    private function payMonths(int $months): void
    {
        test_owner()->prepare(
            "INSERT INTO payments (enrollment_id, amount, currency, method, paid_on, verify_code)
             VALUES (?, ?, 'USD', 'cash', CURDATE(), ?)"
        )->execute([$this->enrollmentId, number_format($months * 100, 2, '.', ''), mpc_verify_code()]);
    }

    private function startedMonthsAgo(int $months): void
    {
        test_owner()->prepare('UPDATE intakes SET starts_on = ? WHERE id = ?')
                    ->execute([date('Y-m-d', strtotime("-{$months} months")), $this->intakeId]);
    }

    // -----------------------------------------------------------------------
    // The gate
    // -----------------------------------------------------------------------

    public function testAPaidUpStudentGetsTheVideo(): void
    {
        $this->payMonths(1);

        $lesson = mpc_lesson_for_student($this->studentId, $this->lessonId);

        $this->assertTrue($lesson['access']['ok']);
        $this->assertSame(self::VIDEO, $lesson['youtube_id']);
        $this->assertSame('Paid notes', $lesson['body']);
    }

    /**
     * THE rule of lib/lessons.php. Removing the unset() there must fail this:
     * a refused student would otherwise have the video id in the page source.
     */
    public function testAStudentBehindOnFeesDoesNotReceiveTheVideoIdOrNotes(): void
    {
        $this->payMonths(1);
        $this->startedMonthsAgo(3);

        $lesson = mpc_lesson_for_student($this->studentId, $this->lessonId);

        $this->assertFalse($lesson['access']['ok']);
        $this->assertArrayNotHasKey('youtube_id', $lesson);
        $this->assertArrayNotHasKey('body', $lesson);
        $this->assertStringNotContainsString(self::VIDEO, json_encode($lesson));
        $this->assertStringContainsString('month', $lesson['access']['reason']);
        $this->assertStringContainsString('770 51 90 98', $lesson['access']['reason']);
        $this->assertStringContainsString('lesson', $lesson['access']['reason'],
            'a student locked out of a video should not be told about a quiz');
    }

    public function testAStudentNotEnrolledIsRefused(): void
    {
        test_owner()->exec("INSERT INTO users (full_name, email, role) VALUES ('Other', 'o@example.com', 'student')");
        $other = (int) test_owner()->lastInsertId();

        $lesson = mpc_lesson_for_student($other, $this->lessonId);

        $this->assertFalse($lesson['access']['ok']);
        $this->assertArrayNotHasKey('youtube_id', $lesson);
    }

    public function testAWithdrawnStudentIsRefusedEvenIfPaid(): void
    {
        $this->payMonths(1);
        test_owner()->exec("UPDATE enrollments SET status = 'withdrawn'");

        $this->assertFalse(mpc_lesson_for_student($this->studentId, $this->lessonId)['access']['ok']);
    }

    public function testAFreePreviewIsOpenToAnySignedInStudent(): void
    {
        test_owner()->exec("INSERT INTO users (full_name, email, role) VALUES ('Visitor', 'v@example.com', 'student')");
        $visitor = (int) test_owner()->lastInsertId();
        $preview = $this->makeLesson(true, true);

        $lesson = mpc_lesson_for_student($visitor, $preview);

        $this->assertTrue($lesson['access']['ok']);
        $this->assertSame(self::VIDEO, $lesson['youtube_id']);
    }

    /** A draft does not exist to a student — paid up or not. */
    public function testAnUnpublishedLessonDoesNotExistToStudents(): void
    {
        $this->payMonths(1);
        $draft = $this->makeLesson(false);

        $this->assertNull(mpc_lesson_for_student($this->studentId, $draft));
        $this->assertSame([$this->lessonId], mpc_course_lesson_order($this->courseId));
    }

    /** The outline is shown to students who have not paid; it must carry no
     *  video ids at all, published or not. */
    public function testTheOutlineNeverCarriesVideoIdsOrNotes(): void
    {
        $outline = json_encode(mpc_course_outline($this->courseId, false));

        $this->assertStringNotContainsString(self::VIDEO, $outline);
        $this->assertStringNotContainsString('Paid notes', $outline);
    }

    public function testATickNeedsAccess(): void
    {
        $this->startedMonthsAgo(2);   // nothing paid; months due is 3 (two elapsed + this one)

        $this->assertFalse(mpc_lesson_set_done($this->studentId, $this->lessonId, true));
        $this->assertSame([], mpc_completed_lessons($this->studentId, $this->courseId));

        $this->payMonths(3);
        $this->assertTrue(mpc_lesson_set_done($this->studentId, $this->lessonId, true));
        $this->assertTrue(mpc_lesson_set_done($this->studentId, $this->lessonId, true), 'ticking twice is harmless');
        $this->assertSame([$this->lessonId], mpc_completed_lessons($this->studentId, $this->courseId));

        $this->assertTrue(mpc_lesson_set_done($this->studentId, $this->lessonId, false));
        $this->assertSame([], mpc_completed_lessons($this->studentId, $this->courseId));
    }

    public function testMyCoursesListsEnrolledAndPreviewCoursesWithTheirGate(): void
    {
        test_owner()->prepare("INSERT INTO modules (course_id, title) VALUES (?, 'Intro')")
                    ->execute([$this->otherCourseId]);
        test_owner()->prepare(
            'INSERT INTO lessons (module_id, title, youtube_id, is_published, is_free_preview) VALUES (?, ?, ?, 1, 1)'
        )->execute([(int) test_owner()->lastInsertId(), 'Taster', self::VIDEO]);

        $courses = mpc_student_courses($this->studentId);

        $this->assertCount(1, $courses['enrolled']);
        $this->assertSame($this->courseId, (int) $courses['enrolled'][0]['id']);
        $this->assertFalse($courses['enrolled'][0]['gate']['ok'], 'nothing paid yet');
        $this->assertCount(1, $courses['preview']);
        $this->assertSame($this->otherCourseId, (int) $courses['preview'][0]['id']);
    }

    // -----------------------------------------------------------------------
    // Authoring
    // -----------------------------------------------------------------------

    public function testAnExerciseFromAnotherCourseIsRefused(): void
    {
        test_owner()->prepare("INSERT INTO quizzes (course_id, title) VALUES (?, 'Other paper')")
                    ->execute([$this->otherCourseId]);
        $foreign = (int) test_owner()->lastInsertId();

        [, $error] = mpc_lesson_clean(
            ['title' => 'L', 'module_id' => $this->moduleId, 'quiz_id' => $foreign, 'video' => self::VIDEO],
            $this->courseId
        );

        $this->assertNotNull($error);
    }

    public function testAModuleFromAnotherCourseIsRefused(): void
    {
        [, $error] = mpc_lesson_clean(['title' => 'L', 'module_id' => $this->moduleId], $this->otherCourseId);

        $this->assertNotNull($error);
    }

    public function testAnEmptyLessonCannotBePublished(): void
    {
        [, $error] = mpc_lesson_clean(
            ['title' => 'L', 'module_id' => $this->moduleId, 'is_published' => '1'], $this->courseId
        );

        $this->assertNotNull($error);
    }

    public function testAModuleWithLessonsCannotBeDeleted(): void
    {
        $this->assertNotNull(mpc_module_delete($this->courseId, $this->moduleId));
        $this->assertNotNull(mpc_module_row($this->moduleId));

        mpc_lesson_delete($this->lessonId);
        $this->assertNull(mpc_module_delete($this->courseId, $this->moduleId));
        $this->assertNull(mpc_module_row($this->moduleId));
    }

    public function testAnInstructorAuthorsOnlyTheCoursesTheyTeach(): void
    {
        test_owner()->exec("INSERT INTO users (full_name, email, role) VALUES ('Teacher', 't@mpc.so', 'instructor')");
        $teacher = ['id' => (int) test_owner()->lastInsertId(), 'role' => 'instructor'];
        test_owner()->prepare('INSERT INTO intake_instructors (intake_id, user_id) VALUES (?, ?)')
                    ->execute([$this->intakeId, $teacher['id']]);

        $this->assertTrue(mpc_lessons_may_author($teacher, $this->courseId));
        $this->assertFalse(mpc_lessons_may_author($teacher, $this->otherCourseId));
    }

    // -----------------------------------------------------------------------
    // The YouTube link
    // -----------------------------------------------------------------------

    /** @dataProvider youtubeLinks */
    public function testEveryShapeOfYoutubeLinkPeopleCopyIsUnderstood(string $input): void
    {
        $this->assertSame(self::VIDEO, mpc_youtube_id($input));
    }

    public static function youtubeLinks(): array
    {
        return [
            'bare id'      => ['dQw4w9WgXcQ'],
            'address bar'  => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'with extras'  => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s&list=PL1'],
            'share button' => ['https://youtu.be/dQw4w9WgXcQ?si=abcdef'],
            'no scheme'    => ['youtu.be/dQw4w9WgXcQ'],
            'mobile'       => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ'],
            'embed'        => ['https://www.youtube.com/embed/dQw4w9WgXcQ'],
            'nocookie'     => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'shorts'       => ['https://youtube.com/shorts/dQw4w9WgXcQ'],
            'live'         => ['https://www.youtube.com/live/dQw4w9WgXcQ'],
        ];
    }

    /** @dataProvider notYoutube */
    public function testAnythingElseIsRefused(string $input): void
    {
        $this->assertNull(mpc_youtube_id($input));
    }

    public static function notYoutube(): array
    {
        return [
            'script'        => ['javascript:alert(1)//dQw4w9WgXcQ'],
            'other site'    => ['https://evil.example/watch?v=dQw4w9WgXcQ'],
            'lookalike'     => ['https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ'],
            'too short'     => ['https://youtu.be/abc'],
            'quote in id'   => ['https://youtu.be/dQw4w9"XcQ'],
            'channel page'  => ['https://www.youtube.com/@mpc'],
            'empty'         => [''],
        ];
    }

    public function testNotesAreEscapedAndOnlyAddressesBecomeLinks(): void
    {
        $html = mpc_lesson_body_html("<script>x</script>\nSee https://mpc.so/notes.pdf.");

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('<a href="https://mpc.so/notes.pdf"', $html);
        $this->assertStringContainsString('<br>', $html);
    }
}
