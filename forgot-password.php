<?php
/**
 * "Forgot password" — and "I never had one".
 *
 * A student the office recorded at the desk, or one who only ever used Google,
 * has no password to forget. This is how they choose their first one, and the
 * page says so, because "forgot password" is not the button a person who never
 * had one thinks to press.
 *
 * The answer on screen is the same whether or not the address has an account —
 * see mpc_request_password_reset(). It is worded as "if", because that is the
 * truth: this page cannot say an email was sent without saying who is
 * registered.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

mpc_session_start();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Also posted from the static mpc-forgot-password.html, which has no
    // session token — see mpc_public_form_check().
    mpc_public_form_check();
    mpc_request_password_reset((string) ($_POST['email'] ?? ''));

    header('Location: ./forgot-password.php?sent=1', true, 303);
    exit;
}

mpc_student_page_head('Choose a new password', null);
?>

<div class="narrow">
  <?php if (isset($_GET['sent'])): ?>
    <div class="card">
      <p style="margin-top:0">
        If a student account uses that address, we have emailed it a link to choose a
        new password. The link lasts <strong>one hour</strong> and works once.
      </p>
      <p class="muted" style="margin-bottom:0">
        Nothing after ten minutes? Look in your spam folder, check you typed the address
        you registered with, or call the office on <strong><?= e(MPC_OFFICE_PHONE) ?></strong>.
      </p>
    </div>
  <?php else: ?>
    <p>
      Type the email address of your MPC account and we will send you a link to choose a
      password. This also works if you registered at the office and have never had one.
    </p>
    <div class="card">
      <form method="post" action="./forgot-password.php">
        <input type="hidden" name="csrf" value="<?= e(mpc_csrf_token()) ?>">
        <div class="field">
          <label for="email">Email address</label>
          <input type="email" id="email" name="email" required autofocus autocomplete="email">
        </div>
        <button type="submit" style="width:100%">Email me a link</button>
      </form>
    </div>
  <?php endif; ?>

  <p style="text-align:center"><a href="./signin.php">Back to sign in</a></p>
</div>

<?php
mpc_student_page_foot();
