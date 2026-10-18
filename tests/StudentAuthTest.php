<?php
/**
 * Students' own accounts: register, confirm, sign in, reset.
 *
 * The three rules at the top of lib/student-auth.php each have a test here that
 * fails without them, and every one of them is a rule a browser would never
 * show breaking. A register form that quietly overwrites an existing password
 * renders the same green "check your email" as one that does not; a reset link
 * sent to an office account looks like a perfectly good email.
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class StudentAuthTest extends TestCase
{
    private const GOOD = 'river camel sunrise';

    protected function setUp(): void
    {
        test_reset();
    }

    private function register(string $email, string $password = self::GOOD, string $name = 'Hodan Warsame'): array
    {
        return mpc_student_register([
            'full_name' => $name, 'email' => $email, 'phone' => '+252 61 000 0000',
            'password' => $password, 'password_confirm' => $password,
        ]);
    }

    private function userByEmail(string $email): ?array
    {
        $stmt = test_owner()->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);

        return $stmt->fetch() ?: null;
    }

    private function makeUser(string $email, string $role, ?string $password, bool $verified): int
    {
        test_owner()->prepare(
            'INSERT INTO users (full_name, email, password_hash, role, status, email_verified_at)
             VALUES (?, ?, ?, ?, \'active\', ?)'
        )->execute([
            'Existing Person', $email,
            $password !== null ? password_hash($password, PASSWORD_DEFAULT) : null,
            $role, $verified ? date('Y-m-d H:i:s') : null,
        ]);

        return (int) test_owner()->lastInsertId();
    }

    // -----------------------------------------------------------------------
    // The password rule
    // -----------------------------------------------------------------------

    public function testShortPasswordsAreRefused(): void
    {
        $this->assertNotNull(mpc_password_problem('short1!'));
        $this->assertNotNull(mpc_password_problem('nine char'));
    }

    public function testALongOrdinaryPhraseIsAccepted(): void
    {
        $this->assertNull(mpc_password_problem(self::GOOD, 'hodan@example.com', 'Hodan Warsame'));
    }

    public function testCommonAndRepetitivePasswordsAreRefused(): void
    {
        $this->assertNotNull(mpc_password_problem('Password123'), 'case must not get it past the list');
        $this->assertNotNull(mpc_password_problem('mogadishu123'));
        $this->assertNotNull(mpc_password_problem('aaaaaaaaaaaa'));
        $this->assertNotNull(mpc_password_problem('abababababab'));
    }

    public function testThePasswordMayNotContainTheAddressOrName(): void
    {
        $this->assertNotNull(mpc_password_problem('hodanwarsame2026', 'hodanwarsame@example.com'));
        $this->assertNotNull(mpc_password_problem('my name is warsame', '', 'Hodan Warsame'));
    }

    /** bcrypt ignores everything past byte 72; accepting more would mean the
     *  password that works is not the one the student typed. */
    public function testPasswordsLongerThanBcryptCanCheckAreRefused(): void
    {
        $this->assertNotNull(mpc_password_problem(str_repeat('river camel ', 7)));
    }

    // -----------------------------------------------------------------------
    // Register, confirm, sign in
    // -----------------------------------------------------------------------

    public function testRegisteringCreatesAnUnconfirmedStudentAndEmailsALink(): void
    {
        $result = $this->register('hodan@example.com');

        $this->assertNull($result['error']);
        $this->assertTrue($result['mail_sent']);

        $user = $this->userByEmail('hodan@example.com');
        $this->assertSame('student', $user['role']);
        $this->assertNull($user['email_verified_at']);
        $this->assertTrue(password_verify(self::GOOD, $user['password_hash']));

        $token = test_last_token('hodan@example.com');
        $this->assertNotNull($token, 'the email must carry a confirmation link');

        // Only the hash is stored. A token readable from the database is a
        // link anybody with a backup can open.
        $stored = test_owner()->query('SELECT token_hash FROM email_verifications')->fetchColumn();
        $this->assertSame(hash('sha256', $token), $stored);
        $this->assertStringNotContainsString($token, (string) $stored);
    }

    public function testAMismatchedConfirmationIsRefusedAndNothingIsCreated(): void
    {
        $result = mpc_student_register([
            'full_name' => 'Hodan', 'email' => 'hodan@example.com',
            'password' => self::GOOD, 'password_confirm' => self::GOOD . 'x',
        ]);

        $this->assertNotNull($result['error']);
        $this->assertNull($this->userByEmail('hodan@example.com'));
    }

    /** Rule 3. */
    public function testAStudentCannotSignInBeforeConfirmingTheEmail(): void
    {
        $this->register('hodan@example.com');

        $login = mpc_attempt_student_login('hodan@example.com', self::GOOD);

        $this->assertFalse($login['ok']);
        $this->assertTrue($login['unverified']);
        $this->assertNull(mpc_current_user(), 'no session may exist before the email is confirmed');
    }

    public function testConfirmingTheEmailThenSigningInWorks(): void
    {
        $this->register('hodan@example.com');

        $this->assertTrue(mpc_verify_email(test_last_token('hodan@example.com')));
        $this->assertNull(mpc_current_user(), 'opening the link must not sign anybody in');

        $login = mpc_attempt_student_login('hodan@example.com', self::GOOD);

        $this->assertTrue($login['ok']);
        $this->assertSame('hodan@example.com', mpc_current_user()['email']);
    }

    public function testAConfirmationLinkWorksOnce(): void
    {
        $this->register('hodan@example.com');
        $token = test_last_token('hodan@example.com');

        $this->assertTrue(mpc_verify_email($token));
        $this->assertFalse(mpc_verify_email($token));
    }

    public function testAnExpiredConfirmationLinkIsRefused(): void
    {
        $this->register('hodan@example.com');
        test_owner()->exec('UPDATE email_verifications SET expires_at = NOW() - INTERVAL 1 MINUTE');

        $this->assertFalse(mpc_verify_email(test_last_token('hodan@example.com')));
        $this->assertNull($this->userByEmail('hodan@example.com')['email_verified_at']);
    }

    public function testAWrongPasswordIsTheSameAnswerAsAnUnknownAddress(): void
    {
        $this->register('hodan@example.com');
        mpc_verify_email(test_last_token('hodan@example.com'));

        $wrong   = mpc_attempt_student_login('hodan@example.com', 'not the password at all');
        $unknown = mpc_attempt_student_login('nobody@example.com', 'not the password at all');

        $this->assertSame($wrong['error'], $unknown['error']);
        $this->assertFalse($wrong['unverified'], 'a wrong password must not reveal the account is unconfirmed');
    }

    // -----------------------------------------------------------------------
    // Rule 1: registering never touches an existing account
    // -----------------------------------------------------------------------

    /**
     * The takeover this rule exists for: the office typed a student's email at
     * the desk, the student has no password yet, and a stranger types that
     * email into the public form with a password of their own.
     */
    public function testRegisteringAnExistingAddressDoesNotSetItsPassword(): void
    {
        $id = $this->makeUser('desk-student@example.com', 'student', null, false);

        $result = $this->register('desk-student@example.com', 'stranger chosen phrase');

        $this->assertNull($result['error'], 'the form must look the same as for a new address');
        $row = $this->userByEmail('desk-student@example.com');
        $this->assertSame($id, (int) $row['id']);
        $this->assertNull($row['password_hash']);
        $this->assertSame('Existing Person', $row['full_name']);
        $this->assertNull($row['email_verified_at']);

        $this->assertFalse(mpc_attempt_student_login('desk-student@example.com', 'stranger chosen phrase')['ok']);
    }

    public function testRegisteringAnExistingAddressDoesNotReplaceAPassword(): void
    {
        $this->makeUser('hodan@example.com', 'student', 'the real owner phrase', true);

        $this->register('hodan@example.com', 'stranger chosen phrase');

        $this->assertTrue(mpc_attempt_student_login('hodan@example.com', 'the real owner phrase')['ok']);
    }

    /** The owner hears about it, and is pointed at "forgot password" — not
     *  sent a confirmation link that would vouch for someone else's password. */
    public function testTheOwnerOfAnExistingAddressIsToldRatherThanSentALink(): void
    {
        $this->makeUser('hodan@example.com', 'student', null, false);

        $this->register('hodan@example.com', 'stranger chosen phrase');

        $this->assertNull(test_last_token('hodan@example.com'));
        $last = end($GLOBALS['mpc_test_outbox']);
        $this->assertStringContainsString('forgot-password.php', $last['body']);
    }

    // -----------------------------------------------------------------------
    // Rule 2: office accounts get no student emails and no student door
    // -----------------------------------------------------------------------

    public function testAnOfficeAccountCannotSignInAtTheStudentDoor(): void
    {
        $this->makeUser('admin@mpc.so', 'admin', 'office password here', true);

        $this->assertFalse(mpc_attempt_student_login('admin@mpc.so', 'office password here')['ok']);
        $this->assertNull(mpc_current_user());
    }

    public function testAStudentCannotSignInAtTheOfficeDoor(): void
    {
        $this->makeUser('hodan@example.com', 'student', self::GOOD, true);

        $this->assertNotNull(mpc_attempt_login('hodan@example.com', self::GOOD));
        $this->assertNull(mpc_current_user());
    }

    /** An email that can set an office password is a way into the ledger. */
    public function testNoResetLinkIsEverIssuedToAnOfficeAccount(): void
    {
        foreach (['instructor', 'staff', 'admin'] as $role) {
            $this->makeUser("$role@mpc.so", $role, 'office password here', true);
            mpc_request_password_reset("$role@mpc.so");
        }

        $this->assertSame([], $GLOBALS['mpc_test_outbox']);
        $this->assertSame(0, (int) test_owner()->query('SELECT COUNT(*) FROM password_resets')->fetchColumn());
    }

    public function testRegisteringAnOfficeAddressSendsNothingAndChangesNothing(): void
    {
        $this->makeUser('admin@mpc.so', 'admin', 'office password here', true);

        $result = $this->register('admin@mpc.so', 'stranger chosen phrase');

        $this->assertNull($result['error']);
        $this->assertSame([], $GLOBALS['mpc_test_outbox']);
        $this->assertNull(mpc_attempt_login('admin@mpc.so', 'office password here'),
            'the office password must be untouched');
    }

    // -----------------------------------------------------------------------
    // Forgot password
    // -----------------------------------------------------------------------

    /** How a student recorded at the desk gets their first password — and
     *  finishing it proves they hold the inbox, so it confirms the email too. */
    public function testAResetSetsAFirstPasswordAndConfirmsTheEmail(): void
    {
        $this->makeUser('desk-student@example.com', 'student', null, false);

        mpc_request_password_reset('desk-student@example.com');
        $token = test_last_token('desk-student@example.com');

        $this->assertNull(mpc_complete_password_reset($token, self::GOOD, self::GOOD));
        $this->assertNotNull($this->userByEmail('desk-student@example.com')['email_verified_at']);
        $this->assertTrue(mpc_attempt_student_login('desk-student@example.com', self::GOOD)['ok']);
    }

    public function testAResetLinkWorksOnceAndSpendsTheOthers(): void
    {
        $this->makeUser('hodan@example.com', 'student', 'old phrase for hodan', true);

        mpc_request_password_reset('hodan@example.com');
        $older = test_last_token('hodan@example.com');
        mpc_request_password_reset('hodan@example.com');
        $newer = test_last_token('hodan@example.com');

        $this->assertNull(mpc_complete_password_reset($newer, self::GOOD, self::GOOD));
        $this->assertNotNull(mpc_complete_password_reset($newer, 'another phrase here', 'another phrase here'));
        $this->assertNotNull(mpc_complete_password_reset($older, 'another phrase here', 'another phrase here'),
            'an older link still in the inbox must not undo the reset');
        $this->assertTrue(mpc_attempt_student_login('hodan@example.com', self::GOOD)['ok']);
    }

    /** A weak password is refused WITHOUT spending the link, so the student
     *  can try again from the same email. */
    public function testARefusedPasswordLeavesTheLinkUsable(): void
    {
        $this->makeUser('hodan@example.com', 'student', null, true);
        mpc_request_password_reset('hodan@example.com');
        $token = test_last_token('hodan@example.com');

        $this->assertNotNull(mpc_complete_password_reset($token, 'short', 'short'));
        $this->assertNull(mpc_complete_password_reset($token, self::GOOD, self::GOOD));
    }

    public function testAnExpiredResetLinkIsRefused(): void
    {
        $this->makeUser('hodan@example.com', 'student', null, true);
        mpc_request_password_reset('hodan@example.com');
        test_owner()->exec('UPDATE password_resets SET expires_at = NOW() - INTERVAL 1 MINUTE');

        $this->assertNotNull(mpc_complete_password_reset(test_last_token('hodan@example.com'), self::GOOD, self::GOOD));
    }

    /** The public forms cannot be used to flood an inbox. */
    public function testLinksAreLimitedPerHour(): void
    {
        $this->makeUser('hodan@example.com', 'student', null, true);

        for ($i = 0; $i < MPC_LINKS_PER_HOUR + 3; $i++) {
            mpc_request_password_reset('hodan@example.com');
        }

        $this->assertCount(MPC_LINKS_PER_HOUR, $GLOBALS['mpc_test_outbox']);
    }

    // -----------------------------------------------------------------------
    // Links and grants
    // -----------------------------------------------------------------------

    /** Host-header poisoning: a reset email built from the Host header hands
     *  the token to whoever sent the request. */
    public function testEmailLinksIgnoreAForeignHostHeader(): void
    {
        $_SERVER['HTTP_HOST'] = 'evil.example';
        try {
            $this->assertSame('https://mpc.so', mpc_site_url());
        } finally {
            unset($_SERVER['HTTP_HOST']);
        }
    }

    /** A spent link is the record that someone proved they held an inbox. */
    public function testTheApplicationCannotDeleteTokens(): void
    {
        $this->expectException(PDOException::class);
        mpc_db()->exec('DELETE FROM password_resets');
    }
}
