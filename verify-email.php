<?php
/**
 * The link in the "confirm your email" message lands here.
 *
 * It confirms the address and then sends the student to sign in. It does NOT
 * sign them in — see mpc_verify_email() for why a link that something other
 * than the student may open must never create a session.
 */

declare(strict_types=1);

require_once __DIR__ . '/lib/student-auth.php';
require_once __DIR__ . '/lib/student-page.php';

mpc_session_start();

// The token is in this page's address. Nothing on it loads from elsewhere, but
// the header costs nothing and stops the address leaving in a Referer if that
// ever changes.
header('Referrer-Policy: no-referrer');

if (mpc_verify_email((string) ($_GET['token'] ?? ''))) {
    header('Location: ./signin.php?verified=1', true, 303);
    exit;
}

mpc_student_page_head('That link did not work', null);
?>

<div class="narrow">
  <div class="card">
    <p style="margin-top:0">
      This confirmation link has already been used, or it is more than 24 hours old.
    </p>
    <p>
      <strong>If you opened it before</strong>, your email is already confirmed &mdash;
      just <a href="./signin.php">sign in</a>.
    </p>
    <p style="margin-bottom:0">
      <strong>If not</strong>, sign in with your email and password and the page will
      offer to send you a new link.
    </p>
  </div>
</div>

<?php
mpc_student_page_foot();
