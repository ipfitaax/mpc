<?php
/**
 * Lessons — the online material for each course: modules, videos, notes.
 *
 * Gated like Quizzes, by mpc_require_teaching_staff(): instructors write
 * lessons for the courses they teach an intake of, staff and admin for any.
 * The scoping rule is lib/quiz.php's, reached through mpc_lessons_may_author(),
 * and this page never tests a role itself.
 *
 * Every rule — that the video is stored as a YouTube id and nothing else, that
 * the exercise must be on the same course, that a module with lessons cannot be
 * deleted, that an empty lesson cannot be published — is in lib/lessons.php.
 * This page renders and never decides.
 *
 * ONE PAGE, FOUR VIEWS, by query string:
 *   (none)                    the courses you may write for
 *   ?course=N                 that course's outline, drafts included
 *   ?course=N&lesson=new      a new lesson (optionally &module=M)
 *   ?course=N&lesson=L        edit lesson L
 *   ?course=N&module=M        rename / reorder module M
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/page.php';
require_once dirname(__DIR__) . '/lib/quiz.php';
require_once dirname(__DIR__) . '/lib/lessons.php';

$user = mpc_require_teaching_staff();
$db   = mpc_db();

if (! mpc_lessons_tables_present()) {
    mpc_page_head('Lessons', $user);
    echo '<div class="card"><h2 style="font-size:1.05rem">Not installed yet</h2><p style="margin-bottom:0">'
       . e(mpc_lessons_missing_tables_message()) . '</p></div>';
    mpc_page_foot();
    exit;
}

$courseId = (int) ($_GET['course'] ?? $_POST['course_id'] ?? 0);
$error    = null;
$notice   = isset($_GET['done']) ? (string) $_GET['done'] : null;

// The permission check is on the COURSE and comes before anything is read or
// written for it. A course id arrives in the URL and the form, and neither is a
// permission.
if ($courseId !== 0 && ! mpc_lessons_may_author($user, $courseId)) {
    http_response_code(403);
    mpc_page_head('Lessons', $user);
    echo '<div class="card"><p style="margin:0">You can only write lessons for programs you teach. '
       . '<a href="./lessons.php">Back to your programs</a>.</p></div>';
    mpc_page_foot();
    exit;
}

// Post-Redirect-Get after every successful write, so a refresh re-renders.
$back = static function (int $courseId, string $done): void {
    header('Location: ./lessons.php?course=' . $courseId . '&done=' . urlencode($done), true, 303);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $courseId !== 0) {
    mpc_csrf_check();

    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_module') {
            $error = mpc_module_save($courseId, (int) ($_POST['module_id'] ?? 0), $_POST);
            if ($error === null) {
                $back($courseId, 'Saved "' . trim((string) $_POST['title']) . '".');
            }
        } elseif ($action === 'delete_module') {
            $error = mpc_module_delete($courseId, (int) ($_POST['module_id'] ?? 0));
            if ($error === null) {
                $back($courseId, 'Deleted the empty module.');
            }
        } elseif ($action === 'save_lesson') {
            $lessonId = (int) ($_POST['lesson_id'] ?? 0);

            // An existing lesson must already be on THIS course. Without the
            // check, a posted lesson id from a course this instructor does not
            // teach would be moved into one they do.
            $existing = $lessonId ? mpc_lesson_row($lessonId) : null;
            if ($lessonId && (! $existing || (int) $existing['course_id'] !== $courseId)) {
                $error = 'That lesson is not on this program.';
            } else {
                [$clean, $error] = mpc_lesson_clean($_POST, $courseId);
                if ($error === null) {
                    $lessonId ? mpc_lesson_update($lessonId, $clean) : mpc_lesson_create($clean);
                    $back($courseId, 'Saved "' . $clean['title'] . '".');
                }
            }
        } elseif ($action === 'delete_lesson') {
            $existing = mpc_lesson_row((int) ($_POST['lesson_id'] ?? 0));
            if ($existing && (int) $existing['course_id'] === $courseId) {
                mpc_lesson_delete((int) $existing['id']);
                $back($courseId, 'Deleted "' . $existing['title'] . '".');
            }
            $error = 'That lesson is not on this program.';
        }
    } catch (PDOException $e) {
        // Shown in full, for the reason admin/courses.php gives: the likeliest
        // cause on a fresh deploy is the GRANT section of 006 not having been
        // run, and "could not save" alone sends someone hunting for a code bug.
        $error = 'Could not save: ' . $e->getMessage()
               . ' (If this is a privileges error, run the GRANT section of database/migrations/006-online-courses.sql.)';
    }
}

// ---------------------------------------------------------------------------
// View 1: no course chosen — the programs this person may write for.
// ---------------------------------------------------------------------------
if ($courseId === 0) {
    $allowed = mpc_quiz_author_courses($user);

    $courses = [];
    if ($allowed !== []) {
        $sql = 'SELECT c.id, c.title,
                       (SELECT COUNT(*) FROM modules m WHERE m.course_id = c.id) AS modules,
                       (SELECT COUNT(*) FROM lessons l JOIN modules m2 ON m2.id = l.module_id
                         WHERE m2.course_id = c.id) AS lessons,
                       (SELECT COUNT(*) FROM lessons l JOIN modules m3 ON m3.id = l.module_id
                         WHERE m3.course_id = c.id AND l.is_published = 1) AS published
                  FROM courses c';
        $params = [];
        if ($allowed !== null) {
            $sql .= ' WHERE c.id IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
            $params = $allowed;
        }
        $stmt = $db->prepare($sql . ' ORDER BY c.display_order, c.title');
        $stmt->execute($params);
        $courses = $stmt->fetchAll();
    }

    mpc_page_head('Lessons', $user);
    mpc_message($notice, true);

    if ($user['role'] === 'instructor' && ! $courses) {
        echo '<div class="card"><h2 style="font-size:1.05rem">You are not assigned to any class yet</h2>'
           . '<p style="margin-bottom:0">Lessons belong to a program, and you can only write them for '
           . 'programs you teach. An administrator assigns you to an intake on the <strong>Intakes</strong> '
           . 'screen; once they have, the programs you teach appear here.</p></div>';
        mpc_page_foot();
        exit;
    }
    ?>
    <div class="card">
      <p class="muted" style="margin-top:0">
        Online material for each program. Students see a program's published lessons once they
        are enrolled on any intake of it and their fees are paid to this month. To enrol an
        online student, create an intake called &ldquo;Online&rdquo; for the program on the
        Intakes screen and record their payment against it as usual.
      </p>
      <table>
        <thead><tr><th>Program</th><th class="num">Modules</th><th class="num">Lessons</th><th class="num">Published</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($courses as $c): ?>
            <tr>
              <td><strong><?= e($c['title']) ?></strong></td>
              <td class="num"><?= (int) $c['modules'] ?></td>
              <td class="num"><?= (int) $c['lessons'] ?></td>
              <td class="num"><?= (int) $c['published'] ?></td>
              <td><a href="./lessons.php?course=<?= (int) $c['id'] ?>" style="font-weight:600">Open</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    mpc_page_foot();
    exit;
}

// ---------------------------------------------------------------------------
// A course is chosen.
// ---------------------------------------------------------------------------
$stmt = $db->prepare('SELECT id, title FROM courses WHERE id = ?');
$stmt->execute([$courseId]);
$course = $stmt->fetch();

if (! $course) {
    header('Location: ./lessons.php', true, 302);
    exit;
}

$outline = mpc_course_outline($courseId, false);

$stmt = $db->prepare('SELECT id, title, is_published FROM quizzes WHERE course_id = ? ORDER BY title');
$stmt->execute([$courseId]);
$quizzes = $stmt->fetchAll();

$lessonParam = (string) ($_GET['lesson'] ?? (($_POST['action'] ?? '') === 'save_lesson' ? ((int) $_POST['lesson_id'] ?: 'new') : ''));
$moduleParam = (int) ($_GET['module'] ?? (($_POST['action'] ?? '') === 'save_module' ? $_POST['module_id'] : 0));

mpc_page_head('Lessons: ' . $course['title'], $user);
mpc_message($notice, true);
echo '<p style="margin-top:-10px"><a href="./lessons.php">&larr; All programs</a></p>';

// ---------------------------------------------------------------------------
// The lesson form, new or existing.
// ---------------------------------------------------------------------------
if ($lessonParam !== '') {
    $editing = $lessonParam !== 'new' ? mpc_lesson_row((int) $lessonParam) : null;

    if ($lessonParam !== 'new' && (! $editing || (int) $editing['course_id'] !== $courseId)) {
        echo '<div class="card"><p class="msg-bad" style="margin:0">That lesson is not on this program.</p></div>';
        mpc_page_foot();
        exit;
    }

    if (! $outline) {
        echo '<div class="card"><p style="margin:0">Add a module first &mdash; every lesson belongs to one. '
           . '<a href="./lessons.php?course=' . $courseId . '">Back</a>.</p></div>';
        mpc_page_foot();
        exit;
    }

    // What the form shows: what was just posted (so a refused save keeps the
    // typing), else the lesson being edited, else an empty lesson.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $f = $_POST;
    } elseif ($editing) {
        $f = $editing + ['video' => $editing['youtube_id'] ? 'https://youtu.be/' . $editing['youtube_id'] : ''];
    } else {
        $f = ['module_id' => (int) ($_GET['module'] ?? 0), 'position' => 0];
    }
    $v = static fn(string $k): string => e((string) ($f[$k] ?? ''));
    ?>
    <div class="card">
      <h2 style="font-size:1.05rem"><?= $editing ? 'Change &ldquo;' . e($editing['title']) . '&rdquo;' : 'New lesson' ?></h2>
      <?php mpc_message($error, false); ?>

      <form method="post" action="./lessons.php?course=<?= $courseId ?>">
        <?php mpc_csrf_field(); ?>
        <input type="hidden" name="action" value="save_lesson">
        <input type="hidden" name="course_id" value="<?= $courseId ?>">
        <input type="hidden" name="lesson_id" value="<?= $editing ? (int) $editing['id'] : 0 ?>">

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px;margin-bottom:16px">
          <div>
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required maxlength="160" value="<?= $v('title') ?>">
          </div>
          <div>
            <label for="module_id">Module</label>
            <select id="module_id" name="module_id" required>
              <?php foreach ($outline as $m): ?>
                <option value="<?= (int) $m['id'] ?>" <?= (int) ($f['module_id'] ?? 0) === (int) $m['id'] ? 'selected' : '' ?>><?= e($m['title']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div style="margin-bottom:16px">
          <label for="video">YouTube link</label>
          <input type="text" id="video" name="video" placeholder="https://youtu.be/…" value="<?= $v('video') ?>">
          <p class="muted" style="margin:6px 0 0">
            Upload the video to YouTube as <strong>Unlisted</strong> &mdash; not Private, which
            students cannot play &mdash; and leave &ldquo;Allow embedding&rdquo; on. Paste the link
            from the Share button. Leave empty for a reading-only lesson.<br>
            Unlisted means anyone who has the link can watch it, so a student could pass it on.
            This page keeps the link away from anyone who has not paid; it cannot stop someone
            who has from sharing it.
          </p>
        </div>

        <?php if ($editing && $editing['youtube_id']): ?>
          <div style="max-width:420px;margin-bottom:16px">
            <div style="position:relative;padding-top:56.25%;background:#000;border-radius:6px;overflow:hidden">
              <iframe src="<?= e(mpc_youtube_embed_url($editing['youtube_id'])) ?>" title="Current video"
                      style="position:absolute;inset:0;width:100%;height:100%;border:0"
                      referrerpolicy="strict-origin-when-cross-origin" allowfullscreen loading="lazy"></iframe>
            </div>
            <p class="muted" style="margin:6px 0 0">The video saved now. If it says &ldquo;unavailable&rdquo;, check it is Unlisted and embeddable.</p>
          </div>
        <?php endif; ?>

        <div style="margin-bottom:16px">
          <label for="body">Notes</label>
          <textarea id="body" name="body" rows="10" style="font-family:inherit"><?= $v('body') ?></textarea>
          <p class="muted" style="margin:6px 0 0">Plain text. Line breaks are kept and web addresses become links.</p>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px;margin-bottom:16px">
          <div>
            <label for="duration_minutes">Length (minutes)</label>
            <input type="number" id="duration_minutes" name="duration_minutes" min="0" max="1000" value="<?= $v('duration_minutes') ?>">
          </div>
          <div>
            <label for="position">Order in module</label>
            <input type="number" id="position" name="position" step="1" value="<?= $v('position') ?>">
          </div>
          <div>
            <label for="quiz_id">Exercise</label>
            <select id="quiz_id" name="quiz_id">
              <option value="0">None</option>
              <?php foreach ($quizzes as $q): ?>
                <option value="<?= (int) $q['id'] ?>" <?= (int) ($f['quiz_id'] ?? 0) === (int) $q['id'] ? 'selected' : '' ?>>
                  <?= e($q['title']) ?><?= (int) $q['is_published'] ? '' : ' (draft — students will not see it yet)' ?>
                </option>
              <?php endforeach; ?>
            </select>
            <p class="muted" style="margin:6px 0 0">Write exercises on the <a href="./quizzes.php">Quizzes</a> screen.</p>
          </div>
        </div>

        <label style="display:flex;gap:10px;align-items:center;font-weight:400;margin-bottom:10px">
          <input type="checkbox" name="is_free_preview" value="1" style="width:auto" <?= ! empty($f['is_free_preview']) ? 'checked' : '' ?>>
          <span><strong>Free lesson</strong> &mdash; anyone with an account can watch it, before paying</span>
        </label>
        <label style="display:flex;gap:10px;align-items:center;font-weight:400;margin-bottom:20px">
          <input type="checkbox" name="is_published" value="1" style="width:auto" <?= ! empty($f['is_published']) ? 'checked' : '' ?>>
          <span><strong>Published</strong> &mdash; students can see it. Leave unticked while you are still writing it.</span>
        </label>

        <button type="submit"><?= $editing ? 'Save changes' : 'Add lesson' ?></button>
        <a href="./lessons.php?course=<?= $courseId ?>" style="margin-left:14px;font-weight:600">Cancel</a>
      </form>
    </div>

    <?php if ($editing): ?>
      <div class="card">
        <form method="post" action="./lessons.php?course=<?= $courseId ?>"
              onsubmit="return confirm('Delete this lesson? Students lose their tick on it. This cannot be undone.')">
          <?php mpc_csrf_field(); ?>
          <input type="hidden" name="action" value="delete_lesson">
          <input type="hidden" name="course_id" value="<?= $courseId ?>">
          <input type="hidden" name="lesson_id" value="<?= (int) $editing['id'] ?>">
          <button type="submit" style="background:#fff;color:<?= MPC_RED ?>;border-color:<?= MPC_RED ?>">Delete this lesson</button>
          <span class="muted" style="margin-left:10px">To hide it for now, untick Published instead.</span>
        </form>
      </div>
    <?php endif; ?>
    <?php
    mpc_page_foot();
    exit;
}

// ---------------------------------------------------------------------------
// The outline, with the module form.
// ---------------------------------------------------------------------------
$editingModule = $moduleParam ? mpc_module_row($moduleParam) : null;
if ($editingModule && (int) $editingModule['course_id'] !== $courseId) {
    $editingModule = null;
}
$mf = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_module'
    ? $_POST : ($editingModule ?? ['position' => count($outline)]);
?>

<?php if ($error !== null && $lessonParam === ''): mpc_message($error, false); endif; ?>

<?php if (! $outline): ?>
  <div class="card">
    <p style="margin:0">
      No lessons yet. Start with a module &mdash; a week, or a topic &mdash; then add lessons to it.
    </p>
  </div>
<?php endif; ?>

<?php foreach ($outline as $m): ?>
  <div class="card">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:baseline">
      <h2 style="font-size:1.05rem;margin:0"><?= e($m['title']) ?> <span class="muted">(order <?= (int) $m['position'] ?>)</span></h2>
      <span>
        <a href="./lessons.php?course=<?= $courseId ?>&amp;lesson=new&amp;module=<?= (int) $m['id'] ?>" style="font-weight:600">Add a lesson</a>
        &middot; <a href="./lessons.php?course=<?= $courseId ?>&amp;module=<?= (int) $m['id'] ?>#module-form">Rename</a>
      </span>
    </div>
    <?php if ($m['summary']): ?><p class="muted" style="margin:6px 0 0"><?= e($m['summary']) ?></p><?php endif; ?>

    <?php if ($m['lessons']): ?>
      <table style="margin-top:12px">
        <thead><tr><th>Lesson</th><th>Video</th><th>Exercise</th><th>Status</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($m['lessons'] as $l): ?>
            <tr>
              <td><?= e($l['title']) ?><?= $l['duration_minutes'] !== null ? ' <span class="muted">' . (int) $l['duration_minutes'] . ' min</span>' : '' ?></td>
              <td><?= (int) $l['has_video'] ? 'Yes' : '<span class="muted">Notes only</span>' ?></td>
              <td><?= $l['quiz_id'] !== null ? 'Yes' : '<span class="muted">&mdash;</span>' ?></td>
              <td>
                <?= (int) $l['is_published'] ? '<span class="msg-ok">Published</span>' : '<span class="muted">Draft</span>' ?>
                <?= (int) $l['is_free_preview'] ? ' &middot; Free' : '' ?>
              </td>
              <td><a href="./lessons.php?course=<?= $courseId ?>&amp;lesson=<?= (int) $l['id'] ?>" style="font-weight:600">Change</a></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <form method="post" action="./lessons.php?course=<?= $courseId ?>" style="margin-top:10px">
        <?php mpc_csrf_field(); ?>
        <input type="hidden" name="action" value="delete_module">
        <input type="hidden" name="course_id" value="<?= $courseId ?>">
        <input type="hidden" name="module_id" value="<?= (int) $m['id'] ?>">
        <span class="muted">Empty.</span>
        <button type="submit" style="background:none;border:none;padding:0 0 0 6px;color:<?= MPC_RED ?>;font-weight:600;font-size:.85rem">Delete this module</button>
      </form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<div class="card" id="module-form">
  <h2 style="font-size:1.05rem"><?= $editingModule ? 'Rename &ldquo;' . e($editingModule['title']) . '&rdquo;' : 'New module' ?></h2>
  <form method="post" action="./lessons.php?course=<?= $courseId ?>">
    <?php mpc_csrf_field(); ?>
    <input type="hidden" name="action" value="save_module">
    <input type="hidden" name="course_id" value="<?= $courseId ?>">
    <input type="hidden" name="module_id" value="<?= $editingModule ? (int) $editingModule['id'] : 0 ?>">
    <div style="display:grid;grid-template-columns:2fr 3fr 1fr;gap:16px;margin-bottom:16px">
      <div>
        <label for="m_title">Title</label>
        <input type="text" id="m_title" name="title" required maxlength="160" placeholder="Week 1: Getting started"
               value="<?= e((string) ($mf['title'] ?? '')) ?>">
      </div>
      <div>
        <label for="m_summary">Summary <span class="muted">(optional)</span></label>
        <input type="text" id="m_summary" name="summary" maxlength="400" value="<?= e((string) ($mf['summary'] ?? '')) ?>">
      </div>
      <div>
        <label for="m_position">Order</label>
        <input type="number" id="m_position" name="position" step="1" value="<?= e((string) ($mf['position'] ?? 0)) ?>">
      </div>
    </div>
    <button type="submit"><?= $editingModule ? 'Save' : 'Add module' ?></button>
    <?php if ($editingModule): ?><a href="./lessons.php?course=<?= $courseId ?>" style="margin-left:14px;font-weight:600">Cancel</a><?php endif; ?>
  </form>
</div>

<?php
mpc_page_foot();
