<?php
/**
 * The link in the "choose a new password" email lands here.
 *
 * GET shows the form and does NOT spend the link — mail scanners open links to
 * check them, and a link that died on being looked at would never reach the
 * student. The POST spends it, inside mpc_complete_password_reset(), and only
 * once the new password has passed the checks.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

mpc_session_start();

// The token is in the address; never send it anywhere in a Referer.
header('Referrer-Policy: no-referrer');

$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    mpc_csrf_check();

    $error = mpc_complete_password_reset(
        $token,
        (string) ($_POST['password'] ?? ''),
        (string) ($_POST['password_confirm'] ?? '')
    );

    if ($error === null) {
        header('Location: ./signin.php?reset=1', true, 303);
        exit;
    }
}

$user = mpc_reset_link_user($token);

mpc_student_page_head('Choose a new password', null);
?>

<div class="narrow">
  <?php if (! $user): ?>
    <div class="card">
      <p style="margin:0"><?= e(mpc_reset_link_dead_message()) ?></p>
    </div>
    <p style="text-align:center"><a href="./forgot-password.php" style="font-weight:700">Send me a new link</a></p>
  <?php else: ?>
    <?php mpc_student_message($error, false); ?>
    <div class="card">
      <p style="margin-top:0">For <strong><?= e($user['email']) ?></strong></p>
      <form method="post" action="./reset-password.php">
        <input type="hidden" name="csrf" value="<?= e(mpc_csrf_token()) ?>">
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <!-- Lets a password manager file the new password under the right account. -->
        <input type="hidden" name="username" value="<?= e($user['email']) ?>" autocomplete="username">
        <div class="field">
          <label for="password">New password</label>
          <input type="password" id="password" name="password" required autofocus
                 minlength="<?= MPC_PASSWORD_MIN ?>" autocomplete="new-password">
          <p class="hint">
            At least <?= MPC_PASSWORD_MIN ?> characters. A short sentence of three or four
            words is easy to remember and hard to guess.
          </p>
        </div>
        <div class="field">
          <label for="password_confirm">Type it again</label>
          <input type="password" id="password_confirm" name="password_confirm" required
                 minlength="<?= MPC_PASSWORD_MIN ?>" autocomplete="new-password">
        </div>
        <button type="submit" style="width:100%">Save my new password</button>
      </form>
    </div>
  <?php endif; ?>
</div>

<?php
mpc_student_page_foot();
