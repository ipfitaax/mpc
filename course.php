<?php
/**
 * One course's outline: modules, lessons, and which ones are finished.
 *
 * The outline is shown to a student who cannot open the lessons yet, too —
 * the titles are what they are paying for, and seeing them is the best answer
 * to "is this course for me". What they cannot see is any lesson's video or
 * notes; mpc_course_outline() does not even fetch those.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/lessons.php';
require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

$user   = mpc_require_student();
$userId = (int) $user['id'];

$course = mpc_lessons_tables_present() ? mpc_course_for_student((int) ($_GET['id'] ?? 0)) : null;
$outline = $course ? mpc_course_outline((int) $course['id'], true) : [];

// No such course, or nothing published on it: the same page. A course with no
// published lessons does not exist to a student, as a draft quiz does not.
if (! $course || ! $outline) {
    http_response_code(404);
    mpc_student_page_head('Course not found', $user);
    echo '<div class="card"><p style="margin:0">There are no online lessons for that course. '
       . '<a href="./learn.php">Back to my courses</a>.</p></div>';
    mpc_student_page_foot();
    exit;
}

$gate = mpc_student_course_gate($userId, (int) $course['id'], (string) $course['title'], 'lesson');
$done = array_flip(mpc_completed_lessons($userId, (int) $course['id']));

mpc_student_page_head($course['title'], $user);
?>

<p style="margin-top:-8px"><a href="./learn.php">&larr; My courses</a></p>

<?php if (! $gate['ok']): ?>
  <div class="card" style="border-color:<?= MPC_RED ?>">
    <p class="bad" style="margin:0 0 6px">These lessons are closed to you at the moment.</p>
    <p style="margin:0"><?= e($gate['reason']) ?></p>
    <p class="muted" style="margin:8px 0 0">Lessons marked <em>Free</em> below are open to everyone.</p>
  </div>
<?php endif; ?>

<?php foreach ($outline as $m): ?>
  <div class="card">
    <h2 style="margin-bottom:<?= $m['summary'] ? '4px' : '12px' ?>"><?= e($m['title']) ?></h2>
    <?php if ($m['summary']): ?><p class="muted" style="margin:0 0 12px"><?= e($m['summary']) ?></p><?php endif; ?>

    <table>
      <tbody>
        <?php foreach ($m['lessons'] as $l):
            $open     = $gate['ok'] || (int) $l['is_free_preview'] === 1;
            $finished = isset($done[(int) $l['id']]);
        ?>
          <tr>
            <td style="width:28px;color:<?= $finished ? MPC_GREEN : MPC_BORDER ?>;font-weight:800"
                title="<?= $finished ? 'Finished' : 'Not finished yet' ?>">
              <?= $finished ? '&#10003;' : '&#9675;' ?>
            </td>
            <td>
              <?php if ($open): ?>
                <a href="./lesson.php?id=<?= (int) $l['id'] ?>" style="font-weight:600;text-decoration:none"><?= e($l['title']) ?></a>
              <?php else: ?>
                <span><?= e($l['title']) ?></span>
              <?php endif; ?>
              <?php if ((int) $l['is_free_preview'] === 1): ?>
                <span style="font-size:.75rem;font-weight:700;color:<?= MPC_GREEN ?>;border:1px solid <?= MPC_GREEN ?>;
                             border-radius:4px;padding:1px 6px;margin-left:6px">Free</span>
              <?php endif; ?>
            </td>
            <td class="num muted" style="white-space:nowrap">
              <?= (int) $l['has_video'] === 1 ? 'Video' : 'Reading' ?>
              <?= $l['duration_minutes'] !== null ? ' &middot; ' . (int) $l['duration_minutes'] . ' min' : '' ?>
              <?= $l['quiz_id'] !== null ? ' &middot; Exercise' : '' ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endforeach; ?>

<?php
mpc_student_page_foot();
