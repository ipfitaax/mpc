<?php
/**
 * Create a student account: name, email, phone, a password of their own.
 *
 * Creating an account is NOT enrolling. It gives a student a login; the office
 * enrols them on a course when they pay, and only then do lessons open. The
 * page says so before they type anything, because a student who registers
 * expecting a course to appear, and finds an empty page, concludes the website
 * is broken.
 *
 * Every rule is in lib/student-auth.php — most importantly that this form can
 * never change an existing account. This page renders.
 *
 * mpc-register.html is a different thing and stays: it is the enquiry form that
 * tells the office someone wants to enrol. This page is for a login.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

mpc_session_start();

$current = mpc_current_user();
if ($current && $current['role'] === 'student') {
    header('Location: ./learn.php', true, 302);
    exit;
}

$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    mpc_csrf_check();

    // The honeypot, as on the enquiry form: a field people never see and
    // scripts fill in. Treated as success — telling a bot it was caught
    // teaches it which field to leave empty — and nothing is created.
    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        $_SESSION['register_sent'] = ['email' => '', 'mail_sent' => true];
        header('Location: ./register.php?sent=1', true, 303);
        exit;
    }

    $result = mpc_student_register($_POST);

    if ($result['error'] === null) {
        // Post-Redirect-Get, so a refresh shows this again rather than
        // registering again. The address goes through the session, not the
        // URL, where it would land in history and server logs.
        $_SESSION['register_sent'] = [
            'email'     => (string) mpc_clean_email((string) $_POST['email']),
            'mail_sent' => $result['mail_sent'],
        ];
        header('Location: ./register.php?sent=1', true, 303);
        exit;
    }

    $error = $result['error'];
}

if (isset($_GET['sent']) && isset($_SESSION['register_sent'])) {
    $sent = $_SESSION['register_sent'];

    mpc_student_page_head('Check your email', null);
    echo '<div class="narrow"><div class="card">';

    if ($sent['mail_sent']) {
        echo '<p style="margin-top:0">We have sent an email to <strong>' . e($sent['email'] ?: 'your address')
           . '</strong>. Open the link in it to confirm your address, then sign in.</p>'
           . '<p class="muted">It can take a few minutes. Look in your spam or junk folder too. '
           . 'The link lasts 24 hours.</p>'
           . '<p class="muted" style="margin-bottom:0">If this address already had an MPC account, '
           . 'the email says so instead and tells you how to get in.</p>';
    } else {
        // mail() said no. Saying "sent" here would be a success message the
        // server never confirmed — the one thing this codebase does not do.
        echo '<p class="bad" style="margin-top:0">We could not send the email just now.</p>'
           . '<p style="margin-bottom:0">Nothing is lost. Try again in a few minutes from the '
           . '<a href="./signin.php">sign-in page</a> &mdash; sign in, and it will offer to send '
           . 'the link again &mdash; or call the office on <strong>' . e(MPC_OFFICE_PHONE) . '</strong>.</p>';
    }

    echo '</div></div>';
    mpc_student_page_foot();
    exit;
}

$v = static fn(string $k): string => e((string) ($_POST[$k] ?? ''));

mpc_student_page_head('Create a student account', null, 'register.php');
?>

<div class="narrow">
  <p>
    An account lets you sign in, watch your course lessons and do the exercises.
    <strong>It does not enrol you on a course.</strong> To enrol, pay at the office
    or by mobile money &mdash; call <strong><?= e(MPC_OFFICE_PHONE) ?></strong> &mdash;
    and tell us the email address you register with here. Your lessons open once
    the office has recorded your payment.
  </p>

  <?php mpc_student_message($error, false); ?>

  <div class="card">
    <form method="post" action="./register.php">
      <input type="hidden" name="csrf" value="<?= e(mpc_csrf_token()) ?>">

      <!-- Honeypot. Hidden from people, irresistible to scripts. -->
      <div style="position:absolute;left:-10000px" aria-hidden="true">
        <label for="website">Leave this empty</label>
        <input type="text" id="website" name="website" tabindex="-1" autocomplete="off">
      </div>

      <div class="field">
        <label for="full_name">Full name</label>
        <input type="text" id="full_name" name="full_name" required maxlength="160"
               autocomplete="name" value="<?= $v('full_name') ?>">
      </div>
      <div class="field">
        <label for="email">Email address</label>
        <input type="email" id="email" name="email" required maxlength="190"
               autocomplete="email" value="<?= $v('email') ?>">
        <p class="hint">We send a link here that you must open before you can sign in.</p>
      </div>
      <div class="field">
        <label for="phone">Phone number <span class="muted">(optional)</span></label>
        <input type="tel" id="phone" name="phone" maxlength="32"
               autocomplete="tel" placeholder="+252 …" value="<?= $v('phone') ?>">
        <p class="hint">So the office can reach you about your enrolment.</p>
      </div>
      <div class="field">
        <label for="password">Choose a password</label>
        <input type="password" id="password" name="password" required
               minlength="<?= MPC_PASSWORD_MIN ?>" autocomplete="new-password">
        <p class="hint">
          At least <?= MPC_PASSWORD_MIN ?> characters. A short sentence is easy to remember
          and hard to guess &mdash; for example three or four words with spaces. Do not reuse a
          password from another website.
        </p>
      </div>
      <div class="field">
        <label for="password_confirm">Type the password again</label>
        <input type="password" id="password_confirm" name="password_confirm" required
               minlength="<?= MPC_PASSWORD_MIN ?>" autocomplete="new-password">
      </div>
      <button type="submit" style="width:100%">Create account</button>
    </form>
  </div>

  <p style="text-align:center">
    Already have an account? <a href="./signin.php" style="font-weight:700">Sign in</a>
  </p>
</div>

<?php
mpc_student_page_foot();
