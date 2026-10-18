<?php
/**
 * Students' own accounts: register, confirm the email, sign in, reset.
 *
 * Every rule lives here and the five pages (register, verify-email, signin,
 * forgot-password, reset-password) only render — the argument lib/quiz.php
 * makes, for the same reason: a rule written in a page holds only on the pages
 * someone remembered to write it on, and there are five of these.
 *
 * THREE RULES ARE LOAD-BEARING, and each has a test that fails without it.
 *
 *   1. REGISTERING NEVER TOUCHES AN EXISTING ACCOUNT. Not its password, not its
 *      name, not its phone. The register form is public and unauthenticated; if
 *      it could set the password on an account whose address it was given, it
 *      would be a form for taking over any student the office ever typed an
 *      email for. The person who owns an existing account gets an email saying
 *      so, and the way in from there is "forgot password", which proves they
 *      hold the inbox before it lets them choose anything.
 *
 *   2. OFFICE ACCOUNTS GET NO STUDENT EMAILS. No reset link, no verification
 *      link, and the student sign-in refuses them. MPC_OFFICE_ROLES keeps
 *      Google away from those accounts because an office login reaches the
 *      money ledger; an emailed link that can set a password is the same door
 *      with a different key, so it is shut for the same reason.
 *
 *   3. A STUDENT SIGNS IN ONLY AFTER CONFIRMING THE EMAIL. Otherwise anyone can
 *      register somebody else's address, and "the person behind this account
 *      can read that inbox" — which is what makes a reset link safe to send —
 *      stops being true.
 *
 * WHAT IT DELIBERATELY DOES NOT DO
 *   It does not end a student's other sessions when they reset their password.
 *   PHP's file sessions cannot be listed per user, and doing it properly needs
 *   a column on `users` stamped at every password change and compared on every
 *   request. Worth doing the day students hold something worth stealing beyond
 *   access to lessons; recorded here so it is a decision and not an oversight.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';   // pulls in db.php

/**
 * The shortest password accepted. Ten, with no "must contain a symbol" rule.
 *
 * Length is what makes a password hard to guess; composition rules mostly make
 * it hard to remember, and the predictable result is `Password1!` on a sticky
 * note. Current guidance (NIST SP 800-63B) says exactly this: a minimum length,
 * a check against known-breached passwords, and nothing else forced. Both of
 * those are below.
 */
const MPC_PASSWORD_MIN = 10;

/**
 * The longest, in BYTES. bcrypt — what PASSWORD_DEFAULT is — silently ignores
 * everything after the 72nd byte, so a 100-character passphrase would be
 * checked on its first 72 and the student would never know. Refusing it out
 * loud is better than accepting a password that is not the one they typed.
 */
const MPC_PASSWORD_MAX_BYTES = 72;

const MPC_VERIFY_TTL_SECONDS = 24 * 3600;
const MPC_RESET_TTL_SECONDS  = 3600;

/**
 * Links of one kind one person may be sent per hour. The register, resend and
 * forgot forms are public: without this, they are a way to send an unlimited
 * number of MPC emails to anybody's inbox, which ends with mpc.so on a spam
 * list and every real student's link in a junk folder.
 */
const MPC_LINKS_PER_HOUR = 3;

/** Where student emails come from. MUST stay on mpc.so — that domain's SPF
 *  authorises this host, and a From on any other domain is rejected outright
 *  by Gmail. Same constraint as MPC_LOGIN_NOTIFY_FROM, same reason. info@ and
 *  not noreply@, so a student who replies reaches a person. */
const MPC_STUDENT_MAIL_FROM = 'info@mpc.so';

const MPC_OFFICE_PHONE = '+252 770 51 90 98';


// ===========================================================================
// PASSWORDS
// ===========================================================================

/**
 * What is wrong with this password, or null if nothing is.
 *
 * The checks that need no network. mpc_password_rejection() adds the breach
 * check on top; this one is separate so it can be tested without the internet.
 */
function mpc_password_problem(string $password, string $email = '', string $name = ''): ?string
{
    if (mb_strlen($password) < MPC_PASSWORD_MIN) {
        return 'Your password must be at least ' . MPC_PASSWORD_MIN . ' characters long. '
             . 'A short sentence you will remember works well.';
    }

    if (strlen($password) > MPC_PASSWORD_MAX_BYTES) {
        return 'Your password is too long — please keep it under '
             . MPC_PASSWORD_MAX_BYTES . ' characters.';
    }

    $lower = mb_strtolower($password);

    // Ten copies of one key, or "ababababab". Long enough to pass the length
    // rule and guessed on the first try by anything that guesses at all.
    if (count(array_unique(mb_str_split($lower))) < 4) {
        return 'That password repeats the same few characters. Please choose something less predictable.';
    }

    if (in_array($lower, mpc_common_passwords(), true)) {
        return 'That is one of the most common passwords in the world, so it is the first one '
             . 'anybody guesses. Please choose something else.';
    }

    // The account's own address or name is the second guess after the common
    // list. Only the part before the @, and only when it is long enough that a
    // match means something — "ali" appearing inside a password is chance.
    $local = mb_strtolower((string) strstr($email, '@', true));
    if (mb_strlen($local) >= 4 && str_contains($lower, $local)) {
        return 'Your password should not contain your email address.';
    }

    foreach (preg_split('/\s+/u', mb_strtolower(trim($name))) ?: [] as $part) {
        if (mb_strlen($part) >= 4 && str_contains($lower, $part)) {
            return 'Your password should not contain your name.';
        }
    }

    return null;
}

/**
 * The full check: mpc_password_problem(), then "has this exact password
 * appeared in a known data breach?".
 *
 * The breach check is the stronger of the two and the one that can fail, so it
 * FAILS OPEN — a student is never refused because a third-party service is
 * slow. The local checks above still run either way.
 */
function mpc_password_rejection(string $password, string $email = '', string $name = ''): ?string
{
    $problem = mpc_password_problem($password, $email, $name);

    if ($problem !== null) {
        return $problem;
    }

    if (mpc_password_is_breached($password) === true) {
        return 'That password has appeared in a data breach somewhere on the internet, so '
             . 'attackers already have it on their lists. It may not have been your account — '
             . 'but please choose a different one.';
    }

    return null;
}

/**
 * Has this password appeared in a public breach? true, false, or null for
 * "could not find out".
 *
 * Uses Have I Been Pwned's range API, which is built so that the password does
 * not leave this server: only the first five characters of its SHA-1 are sent,
 * and the comparison against the hundreds of matching suffixes that come back
 * is done here. `Add-Padding` makes every response the same size, so even the
 * length of the reply says nothing about which prefix was asked for.
 *
 * cURL, not file_get_contents, for the reason lib/oauth.php gives: shared hosts
 * often disable allow_url_fopen, and the failure then looks like an answer.
 */
function mpc_password_is_breached(string $password): ?bool
{
    if (mpc_testing() || ! function_exists('curl_init')) {
        return null;
    }

    $sha1   = strtoupper(sha1($password));
    $prefix = substr($sha1, 0, 5);
    $suffix = substr($sha1, 5);

    $ch = curl_init('https://api.pwnedpasswords.com/range/' . $prefix);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => 4,
        CURLOPT_HTTPHEADER     => ['Add-Padding: true', 'User-Agent: mpc.so-registration'],
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (! is_string($body) || $status !== 200) {
        error_log('[mpc][breach-check] unavailable, status ' . $status);
        return null;
    }

    foreach (explode("\n", $body) as $line) {
        [$hashSuffix, $count] = array_pad(explode(':', trim($line)), 2, '0');
        // Padding rows carry a count of 0 and are not real passwords.
        if ($hashSuffix === $suffix && (int) $count > 0) {
            return true;
        }
    }

    return false;
}

/**
 * The passwords anybody tries first, at or above the minimum length (shorter
 * ones are already refused). The breach check above catches far more; this
 * list is what still works when that service cannot be reached, and it carries
 * the local guesses no global list would — the city, the country, the school.
 */
function mpc_common_passwords(): array
{
    return [
        '1234567890', '0123456789', '0987654321', '1111111111', '0000000000',
        '1234512345', '1122334455', '1q2w3e4r5t', 'q1w2e3r4t5', 'qwertyuiop',
        'qwerty1234', 'qwerty12345', 'asdfghjkl1', 'asdfghjkl;', 'zxcvbnm123',
        'password12', 'password123', 'password1234', 'passw0rd12', 'passw0rd123',
        'p@ssword123', 'p@ssw0rd123', 'iloveyou12', 'iloveyou123', 'welcome123',
        'welcome1234', 'letmein123', 'football123', 'princess123', 'sunshine123',
        'computer123', 'abc1234567', 'abcdefghij', 'a123456789', '123456789a',
        'admin12345', 'administrator', 'superman123', 'starwars123', 'monkey12345',
        'somalia123', 'somalia1234', 'somaliland', 'mogadishu', 'mogadishu1',
        'mogadishu123', 'muqdisho123', 'xamar12345', 'mpc1234567', 'mpcstudent',
        'mpcstudent1', 'student123', 'student1234', 'bismillah1', 'bismillah123',
        'alhamdulillah', 'mashallah123', 'allahuakbar',
    ];
}


// ===========================================================================
// EMAIL ADDRESSES AND LINKS
// ===========================================================================

/** A cleaned, lower-cased address, or null if it is not one. */
function mpc_clean_email(string $email): ?string
{
    $email = mb_strtolower(trim($email));

    if ($email === '' || mb_strlen($email) > 190
        || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }

    return $email;
}

/**
 * The address links in emails point at, e.g. "https://mpc.so".
 *
 * NEVER BUILT FROM THE Host HEADER ALONE, and this is the one thing in this
 * file an attacker would go for first. The Host header is whatever the visitor
 * sent. If the reset email were built from it, anyone could ask for a reset of
 * a student's account with `Host: evil.example`, and the student would receive
 * a genuine MPC email whose genuine-looking link hands the token to the
 * attacker. So: the configured `site_url` if there is one, otherwise the host
 * only if it is on a short list of addresses this site actually answers on,
 * otherwise https://mpc.so.
 */
function mpc_site_url(): string
{
    $cfg = require mpc_config_path();
    $configured = rtrim(trim((string) ($cfg['site_url'] ?? '')), '/');

    if (preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[a-z0-9._/-]*)?$~i', $configured)) {
        return $configured;
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $bare = preg_replace('/:\d+$/', '', $host);

    if (in_array($bare, ['mpc.so', 'www.mpc.so'], true)) {
        return 'https://' . $bare;
    }

    if (in_array($bare, ['localhost', '127.0.0.1'], true)) {
        // Local XAMPP serves the site from a subdirectory (/mpc). Every page
        // that sends mail sits at the site root, so its directory IS the root.
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        $https = ! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        return ($https ? 'https://' : 'http://') . $host . $dir;
    }

    return 'https://mpc.so';
}

/**
 * Sends one plain-text email to a student. true if the mail system accepted it.
 *
 * "Accepted" is all mail() can ever say — not "delivered" — and every page that
 * shows a result words it that way.
 *
 * On local XAMPP there is no mail server and this always fails. So that the
 * flow can still be clicked through on a developer's machine, the message is
 * written to the PHP error log THERE AND ONLY THERE. On the real site that
 * would be a log file full of working password-reset links.
 */
function mpc_send_student_mail(string $to, string $subject, string $body): bool
{
    // The address was validated by mpc_clean_email() before it got here, but a
    // line break in it is header injection, so it is checked again at the
    // place where it would do the damage.
    if (preg_match('/[\r\n]/', $to . $subject)) {
        return false;
    }

    if (mpc_testing()) {
        $GLOBALS['mpc_test_outbox'][] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        return true;
    }

    $headers = [
        'From: Mogadishu Professional Certificate <' . MPC_STUDENT_MAIL_FROM . '>',
        'Content-Type: text/plain; charset=utf-8',
    ];

    $sent = @mail($to, $subject, $body, implode("\r\n", $headers));

    if (! $sent) {
        error_log('[mpc][student-mail] mail to ' . $to . ' failed');

        $host = preg_replace('/:\d+$/', '', strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')));
        if (in_array($host, ['localhost', '127.0.0.1'], true)) {
            error_log("[mpc][student-mail][local only] $subject\n$body");
        }
    }

    return $sent;
}

/**
 * True only inside the test suite (tests/bootstrap.php defines MPC_TESTING).
 *
 * The one seam in this file, and it does exactly two things: email goes to an
 * array the tests can read instead of to mail(), and the breach check does not
 * call the internet. Nothing in production defines the constant.
 */
function mpc_testing(): bool
{
    return defined('MPC_TESTING') && MPC_TESTING === true;
}

/**
 * Makes a one-time link token for a user, stores its hash, returns the token.
 *
 * Returns NULL when this user has already been sent MPC_LINKS_PER_HOUR links
 * of this kind in the last hour. Callers treat that the same as having sent
 * one: the person asking already has a link in their inbox, and saying "too
 * many" on a public form would tell a stranger that the address is registered.
 */
function mpc_issue_token(string $table, int $userId, int $ttlSeconds): ?string
{
    $table = mpc_token_table($table);
    $db    = mpc_db();

    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM $table WHERE user_id = ? AND created_at > (NOW() - INTERVAL 1 HOUR)"
    );
    $stmt->execute([$userId]);
    if ((int) $stmt->fetchColumn() >= MPC_LINKS_PER_HOUR) {
        return null;
    }

    $token = bin2hex(random_bytes(32));

    $db->prepare(
        "INSERT INTO $table (user_id, token_hash, expires_at)
         VALUES (?, ?, NOW() + INTERVAL ? SECOND)"
    )->execute([$userId, hash('sha256', $token), $ttlSeconds]);

    return $token;
}

/**
 * The user a still-valid token belongs to, WITHOUT spending it. For showing the
 * "choose a new password" form; the POST that follows is what spends it.
 */
function mpc_peek_token(string $table, string $token): ?int
{
    $table = mpc_token_table($table);

    if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
        return null;
    }

    $stmt = mpc_db()->prepare(
        "SELECT user_id FROM $table
          WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()"
    );
    $stmt->execute([hash('sha256', $token)]);
    $id = $stmt->fetchColumn();

    return $id === false ? null : (int) $id;
}

/**
 * Spends a token and returns its user, or null if it was not valid.
 *
 * ONE UPDATE THAT CHECKS AND SPENDS TOGETHER, and the row count decides. A
 * SELECT-then-UPDATE pair lets two requests with the same link both read "not
 * used yet" before either writes, and both succeed. With the condition inside
 * the UPDATE, the database lets exactly one of them change the row.
 */
function mpc_spend_token(string $table, string $token): ?int
{
    $table = mpc_token_table($table);

    if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
        return null;
    }

    $hash = hash('sha256', $token);
    $db   = mpc_db();

    $upd = $db->prepare(
        "UPDATE $table SET used_at = NOW()
          WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()"
    );
    $upd->execute([$hash]);

    if ($upd->rowCount() !== 1) {
        return null;
    }

    $stmt = $db->prepare("SELECT user_id FROM $table WHERE token_hash = ?");
    $stmt->execute([$hash]);

    return (int) $stmt->fetchColumn();
}

/** The two token tables, and only those — the name goes into SQL unbound. */
function mpc_token_table(string $table): string
{
    if (! in_array($table, ['email_verifications', 'password_resets'], true)) {
        throw new InvalidArgumentException("Not a token table: $table");
    }

    return $table;
}

/** A student account by email, or null. Office accounts come back as null too
 *  — to every function in this file, they do not exist. */
function mpc_student_by_email(string $email): ?array
{
    $stmt = mpc_db()->prepare(
        "SELECT id, full_name, email, role, status, email_verified_at, password_hash
           FROM users WHERE email = ?"
    );
    $stmt->execute([$email]);
    $row = $stmt->fetch();

    if (! $row || $row['role'] !== 'student') {
        return null;
    }

    return $row;
}


/**
 * The CSRF check for the sign-in and forgot-password forms, which are posted
 * from TWO places: their own PHP page (which carries the session's token, as
 * every form in this codebase does) and the static mpc-login.html and
 * mpc-forgot-password.html, which cannot. Those are dc templates rendered in
 * the browser; they never see a PHP session, so they have no token to send.
 *
 * So a post WITH a token must carry the right one, and a post WITHOUT one is
 * accepted only if the browser says it came from this site — Sec-Fetch-Site
 * where the browser sends it, else the Origin header against our own host.
 * Every browser in use sends at least one of them on a cross-site POST, which
 * is the case that matters; a request carrying neither is refused.
 *
 * What it protects is smaller than the office forms: the worst a forged sign-in
 * can do is sign a student into an account the attacker controls. Worth
 * stopping, but it is the reason a header check is enough here and would not
 * be on the payment form.
 */
function mpc_public_form_check(): void
{
    mpc_session_start();

    if (isset($_POST['csrf'])) {
        mpc_csrf_check();
        return;
    }

    $site   = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host   = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));

    $sameSite = $site === 'same-origin'
        || ($site === '' && $origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)
               . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '')) === $host);

    if (! $sameSite) {
        http_response_code(400);
        exit('This form has expired. Go back, reload the page, and try again.');
    }
}


// ===========================================================================
// REGISTER
// ===========================================================================

/**
 * Creates a student account from the public form, and emails the link.
 *
 * Returns ['error' => ?string, 'mail_sent' => bool]. An `error` is a problem
 * with what was typed and the form is shown again. Otherwise the page says
 * "check your email" — or, if mail_sent is false, says plainly that the email
 * did not go.
 *
 * THE RESULT IS THE SAME WHETHER OR NOT THE ADDRESS ALREADY HAD AN ACCOUNT.
 * See rule 1 at the top. A new address gets a confirmation link; an existing
 * student's address gets an email telling its owner they already have an
 * account and how to get in; an office address gets nothing at all. The person
 * at the form sees "check your email" in all three cases, which is true for
 * the first two and is the price of not turning this form into a way to look
 * up who is registered — the only people who see it in the third case are
 * staff, who know why.
 */
function mpc_student_register(array $in): array
{
    $name     = trim(preg_replace('/\s+/u', ' ', (string) ($in['full_name'] ?? '')) ?? '');
    $email    = mpc_clean_email((string) ($in['email'] ?? ''));
    $phone    = trim((string) ($in['phone'] ?? ''));
    $password = (string) ($in['password'] ?? '');
    $confirm  = (string) ($in['password_confirm'] ?? '');

    $fail = static fn(string $why): array => ['error' => $why, 'mail_sent' => false];

    if ($name === '' || mb_strlen($name) > 160) {
        return $fail('Please enter your full name.');
    }
    if ($email === null) {
        return $fail('Please enter a valid email address. You will need to open a link we send to it.');
    }
    if (mb_strlen($phone) > 32 || ($phone !== '' && ! preg_match('/^[0-9 +()-]{6,32}$/', $phone))) {
        return $fail('That phone number does not look right. Use digits, spaces and + only, or leave it empty.');
    }
    if ($password !== $confirm) {
        return $fail('The two passwords do not match. Please type the same password twice.');
    }
    if (($why = mpc_password_rejection($password, $email, $name)) !== null) {
        return $fail($why);
    }

    $existing = mpc_users_row_by_email($email);

    if ($existing === null) {
        try {
            // Role and status written explicitly, as lib/oauth.php does: a
            // public endpoint must not inherit whatever the column default is
            // changed to next year.
            mpc_db()->prepare(
                "INSERT INTO users (full_name, email, phone, password_hash, role, status)
                 VALUES (?, ?, ?, ?, 'student', 'active')"
            )->execute([
                $name, $email, $phone !== '' ? $phone : null,
                password_hash($password, PASSWORD_DEFAULT),
            ]);

            $userId = (int) mpc_db()->lastInsertId();

            return ['error' => null, 'mail_sent' => mpc_send_verification($userId) !== false];
        } catch (PDOException $e) {
            // The unique key on email, hit by two submissions racing each
            // other. The other one won; treat this as the existing-account case.
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            $existing = mpc_users_row_by_email($email);
        }
    }

    // The new-account branch spent a bcrypt hash and this one has not. Without
    // this line the difference in response time says which branch ran, which
    // is the same disclosure the identical message exists to prevent.
    password_hash($password, PASSWORD_DEFAULT);

    // Rule 1. Nothing is written to $existing. Not one column.
    if ($existing === null || $existing['role'] !== 'student' || $existing['status'] !== 'active') {
        return ['error' => null, 'mail_sent' => true];
    }

    // NOT a fresh confirmation link, even for an account that was never
    // confirmed, and this was nearly written the other way. An unconfirmed
    // account with a password may have been registered by SOMEONE ELSE, with
    // their password, using this person's address — and waiting for the owner
    // to click "confirm" is exactly what that someone needs. The already-
    // registered email points at "forgot password" instead, which makes the
    // inbox owner choose the password and throws the stranger's away.
    return ['error' => null, 'mail_sent' => mpc_send_already_registered($existing)];
}

/** Any users row by email, every role — mpc_student_register() needs to know
 *  an office account is there in order to leave it alone. */
function mpc_users_row_by_email(string $email): ?array
{
    $stmt = mpc_db()->prepare(
        "SELECT id, full_name, email, role, status, email_verified_at, password_hash
           FROM users WHERE email = ?"
    );
    $stmt->execute([$email]);

    return $stmt->fetch() ?: null;
}

/**
 * Emails a confirmation link. true sent, false failed, null "already sent
 * enough this hour" — see mpc_issue_token().
 */
function mpc_send_verification(int $userId): ?bool
{
    $stmt = mpc_db()->prepare(
        "SELECT full_name, email, role FROM users WHERE id = ? AND email_verified_at IS NULL"
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (! $user || $user['role'] !== 'student' || ! $user['email']) {
        return null;
    }

    $token = mpc_issue_token('email_verifications', $userId, MPC_VERIFY_TTL_SECONDS);
    if ($token === null) {
        return null;
    }

    $link = mpc_site_url() . '/verify-email.php?token=' . $token;

    return mpc_send_student_mail(
        $user['email'],
        'Confirm your email for MPC online courses',
        "Hello {$user['full_name']},\n\n"
        . "Thank you for creating an account with Mogadishu Professional Certificate.\n"
        . "To confirm this is your email address, open this link within 24 hours:\n\n"
        . "$link\n\n"
        . "You cannot sign in until you have opened it.\n\n"
        . "If you did not create an account, ignore this email. Nobody can use the\n"
        . "account without this link.\n\n"
        . "Mogadishu Professional Certificate\n" . MPC_OFFICE_PHONE . "\n"
    );
}

/** Tells the owner of an existing account that someone tried to register it,
 *  and how to get in. Contains no link that does anything by itself. */
function mpc_send_already_registered(array $user): bool
{
    $site = mpc_site_url();

    return mpc_send_student_mail(
        $user['email'],
        'You already have an MPC account',
        "Hello {$user['full_name']},\n\n"
        . "Someone — probably you — just tried to create a new MPC account with this\n"
        . "email address. You already have one, so nothing was changed.\n\n"
        . "To sign in:              $site/signin.php\n"
        . "If you have no password yet, or have forgotten it, choose one here:\n"
        . "                         $site/forgot-password.php\n\n"
        . "If this was not you, you can ignore this email. Your account is unchanged.\n\n"
        . "Mogadishu Professional Certificate\n" . MPC_OFFICE_PHONE . "\n"
    );
}

/**
 * "Send the confirmation email again", from the sign-in page. Says nothing
 * about whether the address exists; returns only whether mail was accepted, for
 * the log — the page shows the same words either way.
 */
function mpc_resend_verification(string $email): void
{
    $email = mpc_clean_email($email);
    $user  = $email !== null ? mpc_student_by_email($email) : null;

    if ($user && $user['status'] === 'active' && $user['email_verified_at'] === null) {
        mpc_send_verification((int) $user['id']);
    }
}

/**
 * Spends a confirmation link and marks the email confirmed. true on success.
 *
 * Opening the link does NOT sign the student in. A link in an email can be
 * opened by whatever previews that email — some corporate mail scanners open
 * every link to check it — and a sign-in that happens wherever the link was
 * opened would hand a session to that scanner. Confirming an address is
 * harmless whoever does it; a session is not.
 */
function mpc_verify_email(string $token): bool
{
    $userId = mpc_spend_token('email_verifications', $token);

    if ($userId === null) {
        return false;
    }

    mpc_db()->prepare(
        "UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW())
          WHERE id = ? AND role = 'student'"
    )->execute([$userId]);

    return true;
}


// ===========================================================================
// SIGN IN
// ===========================================================================

/**
 * The student door. Returns ['ok' => bool, 'error' => ?string, 'unverified' => bool].
 *
 * The office door is mpc_attempt_login(); both go through mpc_password_check(),
 * this one with ['student'] and nothing else — rule 2.
 *
 * `unverified` is only ever true when the password was RIGHT. Telling someone
 * who has proved they know the password that the account is waiting on an email
 * gives away nothing they did not already have, and it is the difference
 * between a student who clicks "send it again" and one who rings the office.
 */
function mpc_attempt_student_login(string $email, string $password): array
{
    [$user, $error] = mpc_password_check($email, $password, ['student']);

    if ($error !== null) {
        return ['ok' => false, 'error' => $error, 'unverified' => false];
    }

    if ($user['email_verified_at'] === null) {
        return [
            'ok' => false,
            'unverified' => true,
            'error' => 'Please confirm your email address first. We sent you a link when you '
                     . 'registered — open it, then sign in here.',
        ];
    }

    mpc_establish_session((int) $user['id']);
    mpc_log_login_attempt(trim($email), (int) $user['id'], true);

    return ['ok' => true, 'error' => null, 'unverified' => false];
}


// ===========================================================================
// FORGOT PASSWORD
// ===========================================================================

/**
 * Emails a reset link if the address is an active STUDENT account. Does nothing
 * otherwise, and the page cannot tell the difference — it always says "if an
 * account uses that address, a link is on its way".
 *
 * This is also how a student recorded at the desk, or one who only ever used
 * Google, gets a password for the first time. They have no password to forget;
 * "choose one" and "reset it" are the same act.
 */
function mpc_request_password_reset(string $email): void
{
    $email = mpc_clean_email($email);
    $user  = $email !== null ? mpc_student_by_email($email) : null;

    if (! $user || $user['status'] !== 'active') {
        return;
    }

    $token = mpc_issue_token('password_resets', (int) $user['id'], MPC_RESET_TTL_SECONDS);
    if ($token === null) {
        return;
    }

    $link = mpc_site_url() . '/reset-password.php?token=' . $token;

    mpc_send_student_mail(
        $user['email'],
        'Choose a new password for your MPC account',
        "Hello {$user['full_name']},\n\n"
        . "To choose a new password for your MPC account, open this link within one hour:\n\n"
        . "$link\n\n"
        . "If you did not ask for this, ignore this email. Your password has not changed,\n"
        . "and it will not change unless someone opens that link.\n\n"
        . "Mogadishu Professional Certificate\n" . MPC_OFFICE_PHONE . "\n"
    );
}

/** The student a reset link belongs to, for greeting them on the form. Does
 *  not spend the link. */
function mpc_reset_link_user(string $token): ?array
{
    $userId = mpc_peek_token('password_resets', $token);

    if ($userId === null) {
        return null;
    }

    $stmt = mpc_db()->prepare(
        "SELECT id, full_name, email FROM users
          WHERE id = ? AND role = 'student' AND status = 'active'"
    );
    $stmt->execute([$userId]);

    return $stmt->fetch() ?: null;
}

/**
 * Sets the new password. Returns null on success or a message for the form.
 *
 * The password is checked BEFORE the link is spent, so a student who picks a
 * password that is too short gets to try again with the same link rather than
 * having to ask for another.
 *
 * Finishing a reset also confirms the email: they opened a link that was sent
 * only to that inbox, which is the same proof the confirmation link asks for.
 * Every other outstanding reset link for the account is spent at the same
 * time, so an older one sitting in the inbox cannot be used to undo this.
 */
function mpc_complete_password_reset(string $token, string $password, string $confirm): ?string
{
    $user = mpc_reset_link_user($token);

    if ($user === null) {
        return mpc_reset_link_dead_message();
    }
    if ($password !== $confirm) {
        return 'The two passwords do not match. Please type the same password twice.';
    }
    if (($why = mpc_password_rejection($password, (string) $user['email'], (string) $user['full_name'])) !== null) {
        return $why;
    }

    $db = mpc_db();
    $db->beginTransaction();

    try {
        if (mpc_spend_token('password_resets', $token) !== (int) $user['id']) {
            $db->rollBack();
            return mpc_reset_link_dead_message();
        }

        $db->prepare(
            "UPDATE users
                SET password_hash = ?, email_verified_at = COALESCE(email_verified_at, NOW())
              WHERE id = ? AND role = 'student'"
        )->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);

        $db->prepare(
            "UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL"
        )->execute([$user['id']]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return null;
}

/** One sentence for a reset link that has been used or has run out. */
function mpc_reset_link_dead_message(): string
{
    return 'This link has already been used or has expired. Links last one hour and work '
         . 'once. Ask for a new one below.';
}
