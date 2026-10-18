<?php
/**
 * One lesson: the video, the notes, the exercise, and "mark as finished".
 *
 * The decision about what this page may show is made in
 * mpc_lesson_for_student(), which strips the video id and notes from the row
 * before this page ever sees it when the student may not watch. So this page
 * can render whatever it is handed; there is no `if` here that, forgotten,
 * would leak a paid lesson into the page source.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/lessons.php';
require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

$user     = mpc_require_student();
$userId   = (int) $user['id'];
$lessonId = (int) ($_GET['id'] ?? $_POST['lesson_id'] ?? 0);

$lesson = mpc_lessons_tables_present() ? mpc_lesson_for_student($userId, $lessonId) : null;

if (! $lesson) {
    http_response_code(404);
    mpc_student_page_head('Lesson not found', $user);
    echo '<div class="card"><p style="margin:0">That lesson does not exist, or is not available yet. '
       . '<a href="./learn.php">Back to my courses</a>.</p></div>';
    mpc_student_page_foot();
    exit;
}

// Tick / un-tick. POST with the session token, then back to this page, so a
// refresh does not re-post. Refused quietly if the student may not open the
// lesson — mpc_lesson_set_done() checks — and the page below says why.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    mpc_csrf_check();
    mpc_lesson_set_done($userId, $lessonId, ($_POST['done'] ?? '') === '1');

    header('Location: ./lesson.php?id=' . $lessonId, true, 303);
    exit;
}

$courseId = (int) $lesson['course_id'];
$access   = $lesson['access'];
$finished = in_array($lessonId, mpc_completed_lessons($userId, $courseId), true);

// Previous and next among the PUBLISHED lessons of this course, in order.
$order = mpc_course_lesson_order($courseId);
$pos   = array_search($lessonId, $order, true);
$prev  = $pos !== false && $pos > 0 ? $order[$pos - 1] : null;
$next  = $pos !== false && $pos < count($order) - 1 ? $order[$pos + 1] : null;

// The exercise, only if it is a paper the student could actually open: a link
// to an unpublished quiz is a link to "this quiz is not open yet".
$exercise = null;
if (! empty($lesson['quiz_id'])) {
    $quiz = mpc_quiz((int) $lesson['quiz_id']);
    if ($quiz && (int) $quiz['is_published'] === 1) {
        $exercise = $quiz;
    }
}

mpc_student_page_head($lesson['title'], $user);
?>

<p style="margin-top:-8px">
  <a href="./course.php?id=<?= $courseId ?>">&larr; <?= e($lesson['course_title']) ?></a>
  <span class="muted">&middot; <?= e($lesson['module_title']) ?></span>
</p>

<?php if (! $access['ok']): ?>
  <div class="card" style="border-color:<?= MPC_RED ?>">
    <p class="bad" style="margin:0 0 6px">This lesson is closed to you at the moment.</p>
    <p style="margin:0"><?= e($access['reason']) ?></p>
  </div>
<?php else: ?>

  <?php if (! empty($lesson['youtube_id'])): ?>
    <!-- 16:9 at any width. The player is YouTube's privacy-enhanced embed; see
         mpc_youtube_embed_url(). strict-origin-when-cross-origin rather than
         no-referrer because YouTube refuses to play embeds that send no
         referrer at all. -->
    <div style="position:relative;padding-top:56.25%;background:#000;border-radius:6px;overflow:hidden;margin-bottom:20px">
      <iframe src="<?= e(mpc_youtube_embed_url($lesson['youtube_id'])) ?>"
              title="<?= e($lesson['title']) ?>"
              style="position:absolute;inset:0;width:100%;height:100%;border:0"
              allow="accelerometer; encrypted-media; gyroscope; picture-in-picture; fullscreen"
              referrerpolicy="strict-origin-when-cross-origin"
              allowfullscreen loading="lazy"></iframe>
    </div>
  <?php endif; ?>

  <?php if ($access['preview']): ?>
    <p class="msg msg-ok">This is a free lesson. The rest of the course opens when you enrol &mdash;
      call <?= e(MPC_OFFICE_PHONE) ?>.</p>
  <?php endif; ?>

  <?php if (! empty($lesson['body'])): ?>
    <div class="card" style="overflow-wrap:anywhere"><?= mpc_lesson_body_html($lesson['body']) ?></div>
  <?php endif; ?>

  <?php if ($exercise): ?>
    <div class="card">
      <h2>Exercise: <?= e($exercise['title']) ?></h2>
      <p style="margin:0">
        Check what you learned in this lesson.
        <a href="./quiz.php?id=<?= (int) $exercise['id'] ?>" style="font-weight:700">Go to the exercise</a>
      </p>
    </div>
  <?php endif; ?>

  <form method="post" action="./lesson.php?id=<?= $lessonId ?>" style="margin:0 0 20px">
    <input type="hidden" name="csrf" value="<?= e(mpc_csrf_token()) ?>">
    <input type="hidden" name="lesson_id" value="<?= $lessonId ?>">
    <?php if ($finished): ?>
      <span class="ok">&#10003; You have finished this lesson.</span>
      <button type="submit" name="done" value="0" class="linkbtn" style="margin-left:10px;font-weight:400">
        Undo
      </button>
    <?php else: ?>
      <button type="submit" name="done" value="1">Mark as finished</button>
    <?php endif; ?>
  </form>
<?php endif; ?>

<div style="display:flex;justify-content:space-between;gap:16px;margin-top:10px">
  <span><?php if ($prev): ?><a href="./lesson.php?id=<?= $prev ?>">&larr; Previous lesson</a><?php endif; ?></span>
  <span><?php if ($next): ?><a href="./lesson.php?id=<?= $next ?>" style="font-weight:700">Next lesson &rarr;</a><?php endif; ?></span>
</div>

<?php
mpc_student_page_foot();
