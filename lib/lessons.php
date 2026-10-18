<?php
/**
 * Online lessons: who may write them, who may watch them, and what a student
 * has finished.
 *
 * Same shape as lib/quiz.php and for the same reason: the office screen
 * (admin/lessons.php) and the three student screens (learn.php, course.php,
 * lesson.php) render, and every decision is made here.
 *
 * THE RULE THAT MATTERS MOST
 * A lesson's video id and its notes reach a browser only when the gate said
 * yes. mpc_lesson_for_student() removes both from the row BEFORE returning it
 * when access is refused — not hidden by the template, not left for the page
 * to remember — so a page can render whatever it is handed and a student who
 * has not paid still cannot read the id out of the source.
 *
 * What that does and does not buy is written on `lessons.youtube_id` in
 * ledger.sql: the PAGE is gated, an unlisted YouTube video is not. A link only
 * escapes through somebody who was allowed to watch.
 *
 * THE GATE is mpc_student_course_gate() in lib/quiz.php — an active enrolment
 * on the course, and fees paid to the current month — shared with quizzes on
 * purpose. A lesson marked as a free preview skips it.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/quiz.php';   // the shared gate, and authoring scope
require_once __DIR__ . '/page.php';   // e()


// ===========================================================================
// IS THIS FEATURE INSTALLED AT ALL
// ===========================================================================

/**
 * Are the lesson tables on this server, in the shape this code expects?
 *
 * Checks the youtube_id COLUMN, not just the table, because the table can be
 * there in the wrong shape: future.sql, run once, leaves a `lessons` with no
 * youtube_id, and the first save then dies with "Unknown column". See section 0
 * of migrations/006. Same reasoning as mpc_quiz_tables_present().
 */
function mpc_lessons_tables_present(): bool
{
    static $present = null;

    if ($present !== null) {
        return $present;
    }

    try {
        $stmt = mpc_db()->query("SHOW COLUMNS FROM lessons LIKE 'youtube_id'");

        return $present = ($stmt !== false && $stmt->fetchColumn() !== false);
    } catch (Throwable $e) {
        return $present = false;
    }
}

/** The office-side sentence for a missing migration. */
function mpc_lessons_missing_tables_message(): string
{
    return 'The lesson tables are not installed on this server, or are in an old shape. '
         . 'The code has deployed but its database migration has not been run: run '
         . 'database/migrations/006-online-courses.sql against this site\'s database '
         . '(read its section 0 first, and include its GRANT section), then reload this page.';
}


// ===========================================================================
// YOUTUBE
// ===========================================================================

/**
 * The eleven-character video id from whatever YouTube link was pasted, or null.
 *
 * Accepts the shapes people actually copy: the address bar
 * (youtube.com/watch?v=…), the Share button (youtu.be/…), Studio's embed code
 * address (/embed/…), Shorts and live links, and a bare id. Anything else is
 * refused rather than guessed at — see `lessons.youtube_id` in ledger.sql for
 * why only an id is ever stored.
 */
function mpc_youtube_id(string $input): ?string
{
    $input = trim($input);
    $isId  = static fn(string $s): bool => (bool) preg_match('/^[A-Za-z0-9_-]{11}$/', $s);

    if ($isId($input)) {
        return $input;
    }

    // Someone pasting from a phone often loses the scheme.
    if (! preg_match('~^https?://~i', $input)) {
        $input = 'https://' . $input;
    }

    $parts = parse_url($input);
    if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
        return null;
    }

    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';

    if ($host === 'youtu.be') {
        $id = explode('/', ltrim($path, '/'))[0] ?? '';
        return $isId($id) ? $id : null;
    }

    $youtube = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'music.youtube.com',
                'youtube-nocookie.com', 'www.youtube-nocookie.com'];
    if (! in_array($host, $youtube, true)) {
        return null;
    }

    if ($path === '/watch') {
        parse_str($parts['query'] ?? '', $q);
        $id = is_string($q['v'] ?? null) ? $q['v'] : '';
        return $isId($id) ? $id : null;
    }

    if (preg_match('~^/(embed|shorts|live|v)/([A-Za-z0-9_-]{11})(/|$)~', $path, $m)) {
        return $m[2];
    }

    return null;
}

/**
 * Where the player loads from. youtube-nocookie.com is YouTube's own
 * privacy-enhanced embed — no tracking cookies until the student presses play —
 * and rel=0 keeps the end-of-video suggestions to the same channel rather than
 * to whatever YouTube would like them to watch next.
 */
function mpc_youtube_embed_url(string $id): string
{
    return 'https://www.youtube-nocookie.com/embed/' . rawurlencode($id) . '?rel=0&modestbranding=1';
}


// ===========================================================================
// THE COURSE OUTLINE
// ===========================================================================

/**
 * A course's modules, each with its lessons, in order.
 *
 * NEVER SELECTS youtube_id OR body. The outline is what a student who has not
 * paid sees too — the titles are the advert — so it is built from columns that
 * are safe to show anybody signed in. The same discipline as mpc_quiz_paper()
 * and is_correct: what is not fetched cannot leak.
 *
 * $publishedOnly is true on the student side. The office sees drafts, because a
 * draft that is invisible to its author gets written twice.
 */
function mpc_course_outline(int $courseId, bool $publishedOnly): array
{
    $db = mpc_db();

    $stmt = $db->prepare(
        'SELECT id, title, summary, position FROM modules WHERE course_id = ? ORDER BY position, id'
    );
    $stmt->execute([$courseId]);
    $modules = $stmt->fetchAll();

    $sql = 'SELECT l.id, l.module_id, l.title, l.duration_minutes, l.position,
                   l.is_free_preview, l.is_published, l.quiz_id,
                   (l.youtube_id IS NOT NULL) AS has_video
              FROM lessons l
              JOIN modules m ON m.id = l.module_id
             WHERE m.course_id = ?'
         . ($publishedOnly ? ' AND l.is_published = 1' : '')
         . ' ORDER BY l.position, l.id';

    $stmt = $db->prepare($sql);
    $stmt->execute([$courseId]);

    $byModule = [];
    foreach ($stmt->fetchAll() as $lesson) {
        $byModule[(int) $lesson['module_id']][] = $lesson;
    }

    foreach ($modules as &$m) {
        $m['lessons'] = $byModule[(int) $m['id']] ?? [];
    }
    unset($m);

    // A module with nothing published in it is an empty heading to a student.
    if ($publishedOnly) {
        $modules = array_values(array_filter($modules, static fn($m) => $m['lessons'] !== []));
    }

    return $modules;
}

/** The lesson ids of a course in the order a student meets them, published only. */
function mpc_course_lesson_order(int $courseId): array
{
    $ids = [];
    foreach (mpc_course_outline($courseId, true) as $m) {
        foreach ($m['lessons'] as $l) {
            $ids[] = (int) $l['id'];
        }
    }

    return $ids;
}


// ===========================================================================
// AUTHORING
// ===========================================================================

/**
 * May this user write lessons on this course?
 *
 * Exactly the quiz rule, by calling it: staff and admin everywhere, an
 * instructor on the courses they teach an intake of. The scoping argument on
 * `quizzes.course_id` in ledger.sql applies word for word, and a second copy of
 * it here would be the copy that drifts.
 */
function mpc_lessons_may_author(array $user, int $courseId): bool
{
    return mpc_quiz_may_author($user, $courseId);
}

/** One lesson with its course, for the office screen — every column. */
function mpc_lesson_row(int $lessonId): ?array
{
    $stmt = mpc_db()->prepare(
        'SELECT l.*, m.course_id, m.title AS module_title, c.title AS course_title
           FROM lessons l
           JOIN modules m ON m.id = l.module_id
           JOIN courses c ON c.id = m.course_id
          WHERE l.id = ?'
    );
    $stmt->execute([$lessonId]);

    return $stmt->fetch() ?: null;
}

/** One module, or null. */
function mpc_module_row(int $moduleId): ?array
{
    $stmt = mpc_db()->prepare('SELECT * FROM modules WHERE id = ?');
    $stmt->execute([$moduleId]);

    return $stmt->fetch() ?: null;
}

/**
 * Adds a module (moduleId 0) or renames/reorders one. Returns an error or null.
 */
function mpc_module_save(int $courseId, int $moduleId, array $in): ?string
{
    $title    = trim((string) ($in['title'] ?? ''));
    $summary  = trim((string) ($in['summary'] ?? ''));
    $position = (int) ($in['position'] ?? 0);

    if ($title === '' || mb_strlen($title) > 160) {
        return 'A module needs a title, up to 160 characters.';
    }
    if (mb_strlen($summary) > 400) {
        return 'Keep the module summary under 400 characters.';
    }

    $db = mpc_db();

    if ($moduleId === 0) {
        $db->prepare('INSERT INTO modules (course_id, title, summary, position) VALUES (?, ?, ?, ?)')
           ->execute([$courseId, $title, $summary !== '' ? $summary : null, $position]);
        return null;
    }

    // course_id in the WHERE, so a posted module id from another course — one
    // this instructor does not teach — matches nothing.
    $db->prepare('UPDATE modules SET title = ?, summary = ?, position = ? WHERE id = ? AND course_id = ?')
       ->execute([$title, $summary !== '' ? $summary : null, $position, $moduleId, $courseId]);

    return null;
}

/**
 * Deletes a module, ONLY if it has no lessons left in it.
 *
 * The foreign key would cascade and take every lesson in the module with it —
 * and with the lessons, every student's record of having finished them. One
 * click on the wrong "Delete" should not be able to do that. Move or delete
 * the lessons first; then the empty module can go.
 */
function mpc_module_delete(int $courseId, int $moduleId): ?string
{
    $stmt = mpc_db()->prepare('SELECT COUNT(*) FROM lessons WHERE module_id = ?');
    $stmt->execute([$moduleId]);

    if ((int) $stmt->fetchColumn() > 0) {
        return 'That module still has lessons in it. Delete or move them first, then delete the empty module.';
    }

    mpc_db()->prepare('DELETE FROM modules WHERE id = ? AND course_id = ?')->execute([$moduleId, $courseId]);

    return null;
}

/**
 * Validates a lesson form against its course. Returns [clean row, error].
 *
 * Everything that points somewhere is checked to point inside THIS course: the
 * module (or a lesson could be filed under a course the instructor does not
 * teach) and the exercise (or a lesson could hand its students another
 * course's paper — which the quiz gate would then refuse, as a dead link).
 */
function mpc_lesson_clean(array $in, int $courseId): array
{
    $title    = trim((string) ($in['title'] ?? ''));
    $body     = str_replace("\r\n", "\n", (string) ($in['body'] ?? ''));
    $video    = trim((string) ($in['video'] ?? ''));
    $duration = trim((string) ($in['duration_minutes'] ?? ''));
    $moduleId = (int) ($in['module_id'] ?? 0);
    $quizId   = (int) ($in['quiz_id'] ?? 0);

    if ($title === '' || mb_strlen($title) > 160) {
        return [[], 'A lesson needs a title, up to 160 characters.'];
    }

    $module = mpc_module_row($moduleId);
    if (! $module || (int) $module['course_id'] !== $courseId) {
        return [[], 'Choose which module this lesson belongs to.'];
    }

    $youtubeId = null;
    if ($video !== '') {
        $youtubeId = mpc_youtube_id($video);
        if ($youtubeId === null) {
            return [[], 'That does not look like a YouTube link. Paste the address of the video '
                      . '(from the Share button or the address bar), or leave it empty for a '
                      . 'lesson with notes only.'];
        }
    }

    if (strlen($body) > 200000) {
        return [[], 'The notes are too long for one lesson. Split them across two lessons.'];
    }

    if ($duration !== '' && (! ctype_digit($duration) || (int) $duration > 1000)) {
        return [[], 'Length should be a number of minutes, or left empty.'];
    }

    if ($quizId !== 0) {
        $quiz = mpc_quiz($quizId);
        if (! $quiz || (int) $quiz['course_id'] !== $courseId) {
            return [[], 'That exercise is not on this course.'];
        }
    }

    $published = ! empty($in['is_published']);

    // The publish guard, in the spirit of the quiz one: a published lesson with
    // no video and no notes is a blank page in front of a class.
    if ($published && $youtubeId === null && trim($body) === '') {
        return [[], 'A published lesson needs a video or some notes. Add one, or leave it unpublished.'];
    }

    return [[
        'module_id'        => $moduleId,
        'title'            => $title,
        'body'             => trim($body) !== '' ? $body : null,
        'youtube_id'       => $youtubeId,
        'duration_minutes' => $duration !== '' ? (int) $duration : null,
        'position'         => (int) ($in['position'] ?? 0),
        'is_free_preview'  => ! empty($in['is_free_preview']) ? 1 : 0,
        'is_published'     => $published ? 1 : 0,
        'quiz_id'          => $quizId !== 0 ? $quizId : null,
    ], null];
}

/** Inserts a cleaned lesson; returns its id. */
function mpc_lesson_create(array $c): int
{
    mpc_db()->prepare(
        'INSERT INTO lessons (module_id, title, body, youtube_id, duration_minutes, position,
                              is_free_preview, is_published, quiz_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $c['module_id'], $c['title'], $c['body'], $c['youtube_id'], $c['duration_minutes'],
        $c['position'], $c['is_free_preview'], $c['is_published'], $c['quiz_id'],
    ]);

    return (int) mpc_db()->lastInsertId();
}

/** Updates a cleaned lesson. The caller has already checked it is on a course
 *  this user may author, and mpc_lesson_clean() that the module is too. */
function mpc_lesson_update(int $lessonId, array $c): void
{
    mpc_db()->prepare(
        'UPDATE lessons SET module_id = ?, title = ?, body = ?, youtube_id = ?, duration_minutes = ?,
                            position = ?, is_free_preview = ?, is_published = ?, quiz_id = ?
          WHERE id = ?'
    )->execute([
        $c['module_id'], $c['title'], $c['body'], $c['youtube_id'], $c['duration_minutes'],
        $c['position'], $c['is_free_preview'], $c['is_published'], $c['quiz_id'], $lessonId,
    ]);
}

/** Deletes a lesson. Students' ticks on it go with it (ON DELETE CASCADE),
 *  which is right: there is nothing left to have finished. */
function mpc_lesson_delete(int $lessonId): void
{
    mpc_db()->prepare('DELETE FROM lessons WHERE id = ?')->execute([$lessonId]);
}


// ===========================================================================
// THE STUDENT SIDE
// ===========================================================================

/**
 * May this student open this lesson? ['ok' => bool, 'reason' => string,
 * 'preview' => bool].
 *
 * $lesson needs is_published, is_free_preview, course_id and course_title —
 * mpc_lesson_row() provides them.
 */
function mpc_student_lesson_access(int $userId, array $lesson): array
{
    if ((int) $lesson['is_published'] !== 1) {
        return ['ok' => false, 'preview' => false,
                'reason' => 'This lesson is not available yet.'];
    }

    if ((int) $lesson['is_free_preview'] === 1) {
        return ['ok' => true, 'preview' => true, 'reason' => ''];
    }

    $gate = mpc_student_course_gate(
        $userId, (int) $lesson['course_id'], (string) $lesson['course_title'], 'lesson'
    );

    return ['ok' => $gate['ok'], 'preview' => false, 'reason' => $gate['reason']];
}

/**
 * The lesson as a student may see it, with its access decision attached, or
 * null if there is no such published lesson.
 *
 * THE ONE FUNCTION THE LESSON PAGE READS, and the rule at the top of this file
 * is enforced here: when access is refused, youtube_id and body are removed
 * from the row before it is returned. An unpublished lesson returns null — a
 * draft does not exist to a student, the same as a draft quiz.
 */
function mpc_lesson_for_student(int $userId, int $lessonId): ?array
{
    $lesson = mpc_lesson_row($lessonId);

    if (! $lesson || (int) $lesson['is_published'] !== 1) {
        return null;
    }

    $access = mpc_student_lesson_access($userId, $lesson);

    if (! $access['ok']) {
        unset($lesson['youtube_id'], $lesson['body']);
        $lesson['quiz_id'] = null;
    }

    $lesson['access'] = $access;

    return $lesson;
}

/** The ids of the lessons on this course this student has ticked. */
function mpc_completed_lessons(int $userId, int $courseId): array
{
    $stmt = mpc_db()->prepare(
        'SELECT p.lesson_id
           FROM lesson_progress p
           JOIN lessons l ON l.id = p.lesson_id
           JOIN modules m ON m.id = l.module_id
          WHERE p.user_id = ? AND m.course_id = ?'
    );
    $stmt->execute([$userId, $courseId]);

    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Ticks or un-ticks a lesson. Returns false if the student may not open it —
 * a tick on a lesson you cannot watch is a record of nothing.
 */
function mpc_lesson_set_done(int $userId, int $lessonId, bool $done): bool
{
    $lesson = mpc_lesson_for_student($userId, $lessonId);

    if (! $lesson || ! $lesson['access']['ok']) {
        return false;
    }

    if ($done) {
        mpc_db()->prepare('INSERT IGNORE INTO lesson_progress (user_id, lesson_id) VALUES (?, ?)')
                ->execute([$userId, $lessonId]);
    } else {
        mpc_db()->prepare('DELETE FROM lesson_progress WHERE user_id = ? AND lesson_id = ?')
                ->execute([$userId, $lessonId]);
    }

    return true;
}

/**
 * The courses a student's "My courses" page lists, each with its gate.
 *
 * Two kinds, and the page shows both:
 *   enrolled  — every course they hold an enrolment on, open or not, because a
 *               course that has vanished from the list is a phone call; one
 *               that says "closed: month 3 is due" is not.
 *   preview   — courses they are NOT enrolled on that have at least one free
 *               preview lesson. A student who has registered and not paid yet
 *               should find something to watch, not an empty page.
 *
 * Only courses with at least one published lesson appear. A course with no
 * online material is a classroom course, and listing it here would promise
 * lessons that do not exist.
 */
function mpc_student_courses(int $userId): array
{
    $db = mpc_db();

    $stmt = $db->prepare(
        'SELECT c.id, c.title, c.summary,
                COUNT(l.id) AS lesson_count,
                SUM(l.is_free_preview) AS preview_count,
                (SELECT COUNT(*) FROM lesson_progress p
                   JOIN lessons l2 ON l2.id = p.lesson_id
                   JOIN modules m2 ON m2.id = l2.module_id
                  WHERE p.user_id = ? AND m2.course_id = c.id AND l2.is_published = 1) AS done_count,
                EXISTS (SELECT 1 FROM enrollments e JOIN intakes i ON i.id = e.intake_id
                         WHERE e.user_id = ? AND i.course_id = c.id) AS enrolled
           FROM courses c
           JOIN modules m ON m.course_id = c.id
           JOIN lessons l ON l.module_id = m.id AND l.is_published = 1
          GROUP BY c.id, c.title, c.summary
          ORDER BY c.display_order, c.title'
    );
    $stmt->execute([$userId, $userId]);

    $out = ['enrolled' => [], 'preview' => []];

    foreach ($stmt->fetchAll() as $c) {
        if ((int) $c['enrolled'] === 1) {
            $c['gate'] = mpc_student_course_gate($userId, (int) $c['id'], (string) $c['title'], 'lesson');
            $out['enrolled'][] = $c;
        } elseif ((int) $c['preview_count'] > 0) {
            $out['preview'][] = $c;
        }
    }

    return $out;
}

/** A course row for the student pages, or null. */
function mpc_course_for_student(int $courseId): ?array
{
    $stmt = mpc_db()->prepare('SELECT id, title, summary FROM courses WHERE id = ?');
    $stmt->execute([$courseId]);

    return $stmt->fetch() ?: null;
}

/**
 * Lesson notes as HTML: escaped, line breaks kept, web addresses made into
 * links. Plain text in, never HTML in — an instructor pasting from Word would
 * otherwise be one stray tag away from breaking the page, and an instructor
 * account is not one this codebase lets write HTML into a student's browser.
 */
function mpc_lesson_body_html(string $body): string
{
    $html = e($body);

    // Runs on the ESCAPED text, so whatever the address contains is already
    // inert: a quote is &quot; and cannot end the attribute.
    $html = preg_replace(
        '~\bhttps?://[^\s<]+[^\s<.,;:!?)\]]~i',
        '<a href="$0" target="_blank" rel="noopener noreferrer">$0</a>',
        $html
    ) ?? $html;

    return nl2br($html, false);
}
