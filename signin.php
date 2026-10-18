<?php
/**
 * The student sign-in: email and password, or Google.
 *
 * WHY THIS IS PHP WHEN mpc-login.html ALREADY EXISTS
 * The static page is still the one the site's "Log In" links point at, and its
 * password form now posts here. But a page rendered in the browser from unpkg
 * cannot show a server's answer — "wrong password", "confirm your email first"
 * — without JavaScript the rest of the site deliberately keeps out of its
 * login path. So the answer is rendered here, next to a form that can be tried
 * again, and this page is also where a student lands when a signed-in page
 * sends them to sign in.
 *
 * All the rules — who may sign in at this door, the identical answer for a
 * wrong password and an unknown address, the confirmed-email requirement — are
 * in lib/student-auth.php and lib/auth.php. This page renders.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

mpc_session_start();

$next = mpc_safe_next((string) ($_GET['next'] ?? $_POST['next'] ?? '')) ?? 'learn.php';

// Already signed in as a student: nothing to do here.
$current = mpc_current_user();
if ($current && $current['role'] === 'student') {
    header('Location: ./' . $next, true, 302);
    exit;
}

$error      = null;
$notice     = null;
$unverified = false;
$email      = '';

if (isset($_GET['verified'])) {
    $notice = 'Your email address is confirmed. Sign in below.';
} elseif (isset($_GET['reset'])) {
    $notice = 'Your new password is saved. Sign in with it below.';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    mpc_public_form_check();

    $email = trim((string) ($_POST['email'] ?? ''));

    if (isset($_POST['resend'])) {
        mpc_resend_verification($email);

        // The same words whether or not the address is waiting on anything.
        $notice = 'If that account is waiting for confirmation, a new link is on its way. '
                . 'It can take a few minutes — check your spam folder too.';
    } else {
        $result = mpc_attempt_student_login($email, (string) ($_POST['password'] ?? ''));

        if ($result['ok']) {
            header('Location: ./' . $next, true, 303);
            exit;
        }

        $error      = $result['error'];
        $unverified = $result['unverified'];
    }
}

mpc_student_page_head('Sign in', null, 'signin.php');
?>

<div class="narrow">
  <?php mpc_student_message($notice, true); ?>
  <?php mpc_student_message($error, false); ?>

  <?php if ($unverified): ?>
    <div class="card">
      <h2>Didn't get the email?</h2>
      <form method="post" action="./signin.php" style="margin:0">
        <input type="hidden" name="csrf" value="<?= e(mpc_csrf_token()) ?>">
        <input type="hidden" name="email" value="<?= e($email) ?>">
        <button type="submit" name="resend" value="1">Send the confirmation link again</button>
      </form>
    </div>
  <?php endif; ?>

  <div class="card">
    <form method="post" action="./signin.php">
      <input type="hidden" name="csrf" value="<?= e(mpc_csrf_token()) ?>">
      <input type="hidden" name="next" value="<?= e($next) ?>">

      <div class="field">
        <label for="email">Email address</label>
        <input type="email" id="email" name="email" required autocomplete="username"
               value="<?= e($email) ?>" <?= $email === '' ? 'autofocus' : '' ?>>
      </div>
      <div class="field">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" required autocomplete="current-password"
               <?= $email !== '' ? 'autofocus' : '' ?>>
        <p class="hint" style="text-align:right"><a href="./forgot-password.php">Forgot your password?</a></p>
      </div>
      <button type="submit" style="width:100%">Sign in</button>
    </form>

    <p class="muted" style="text-align:center;margin:20px 0 14px">or</p>

    <!-- A plain link, as on mpc-login.html: the Google flow has no JavaScript in
         it at all. -->
    <a href="./api/auth/google/start.php"
       style="display:block;text-align:center;padding:12px;border:1px solid <?= MPC_BORDER ?>;
              border-radius:6px;font-weight:600;color:<?= MPC_HEADING ?>;text-decoration:none">
      Continue with Google
    </a>
  </div>

  <p style="text-align:center">
    New here? <a href="./register.php" style="font-weight:700">Create a student account</a>
  </p>
  <p class="muted" style="text-align:center">
    Registered at the office and never chose a password?
    <a href="./forgot-password.php">Choose one here</a>.<br>
    MPC staff sign in at the <a href="./office/admin/login.php">office system</a>.
  </p>
</div>

<?php
mpc_student_page_foot();
