<?php
/**
 * "My courses" — where a student lands after signing in.
 *
 * It shows every course they are enrolled on that has online lessons, OPEN OR
 * NOT. A course closed for unpaid fees is listed with the reason, never hidden,
 * for the reason quizzes.php gives: a missing course is a phone call asking
 * where it went, and a course that says "month 3 is due" is not.
 *
 * And it says plainly what to do when there is nothing here, because the most
 * common visitor to this page in its first months will be a student who has
 * registered and not yet paid.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/lessons.php';
require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

$user = mpc_require_student();

if (! mpc_lessons_tables_present()) {
    mpc_student_page_head('My courses', $user, 'learn.php');
    echo '<div class="card"><h2>Online lessons are not switched on yet</h2>'
       . '<p style="margin-bottom:0">This part of the site is not running on this server yet. '
       . 'Nothing is wrong with your account, and there is nothing you need to do.</p></div>';
    mpc_student_page_foot();
    exit;
}

$courses = mpc_student_courses((int) $user['id']);

mpc_student_page_head('My courses', $user, 'learn.php');
?>

<?php if (! $courses['enrolled']): ?>
  <div class="card">
    <h2>You are not enrolled on an online course yet</h2>
    <p>Your account is ready. To open a course's lessons:</p>
    <ol style="margin:0 0 14px;padding-left:20px">
      <li>Call the office on <strong><?= e(MPC_OFFICE_PHONE) ?></strong> to choose a course
          and pay the first month &mdash; at the office or by mobile money.</li>
      <li>Give them the email address you signed in with:
          <strong><?= e((string) $user['email']) ?></strong>.</li>
      <li>Once your payment is recorded, the course appears here.</li>
    </ol>
    <p class="muted" style="margin:0">
      Already paid? The office may not have recorded it yet &mdash; call and it will be
      opened the same day.
    </p>
  </div>
<?php endif; ?>

<?php foreach ($courses['enrolled'] as $c):
    $total = (int) $c['lesson_count'];
    $done  = min((int) $c['done_count'], $total);
    $pct   = $total > 0 ? (int) round($done * 100 / $total) : 0;
?>
  <div class="card">
    <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:flex-start">
      <div>
        <h2 style="margin-bottom:4px"><?= e($c['title']) ?></h2>
        <p class="muted" style="margin:0"><?= $done ?> of <?= $total ?> lesson<?= $total === 1 ? '' : 's' ?> finished</p>
      </div>
      <a href="./course.php?id=<?= (int) $c['id'] ?>" style="font-weight:700">
        <?= $c['gate']['ok'] ? ($done > 0 ? 'Continue' : 'Start') : 'See the lessons' ?>
      </a>
    </div>

    <div style="height:8px;background:<?= MPC_BORDER ?>;border-radius:4px;margin-top:14px;overflow:hidden"
         role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
      <div style="height:8px;width:<?= $pct ?>%;background:<?= MPC_GREEN ?>"></div>
    </div>

    <?php if (! $c['gate']['ok']): ?>
      <p class="bad" style="margin:14px 0 0;font-weight:600"><?= e($c['gate']['reason']) ?></p>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<?php if ($courses['preview']): ?>
  <h2 style="margin-top:30px">Try a free lesson</h2>
  <p class="muted" style="margin-top:0">
    These courses have a lesson anyone with an account can watch, before paying.
  </p>
  <?php foreach ($courses['preview'] as $c): ?>
    <div class="card" style="padding:20px 28px">
      <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:center">
        <div>
          <strong style="color:<?= MPC_HEADING ?>"><?= e($c['title']) ?></strong>
          <?php if ($c['summary']): ?><div class="muted"><?= e($c['summary']) ?></div><?php endif; ?>
        </div>
        <a href="./course.php?id=<?= (int) $c['id'] ?>" style="font-weight:700">Look inside</a>
      </div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<?php
mpc_student_page_foot();
