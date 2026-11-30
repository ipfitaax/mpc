# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

The public website for Mogadishu Professional Certificate (MPC), an IT training
institute in Mogadishu. Static HTML plus two small PHP endpoints — no framework,
no build step, no package manager, no tests. Read `README.md` first; it records
the deployment target (Namecheap/cPanel, PHP 8.4, `mpc.so`) and why the stack is
deliberately this small.

## Running it

Served by the local XAMPP Apache at `http://localhost/mpc/`. There is nothing to
build — edit a file and reload.

Do **not** use `php -S` to check anything involving `.htaccess`: the built-in
server ignores it entirely and will happily serve `storage/enquiries.jsonl`,
making the storage directory look wide open when Apache would return 403.

`mail()` always fails locally (XAMPP has no mail server). That is expected —
the enquiry is still written to `storage/enquiries.jsonl`, which is the whole
point of the save-then-notify order.

## The pages are client-rendered "dc" templates, not plain HTML

Every `.html` file here is an omelette/design-canvas document, not something a
browser renders directly. The structure is:

```
<script src="./support.js">   generated runtime; loads React 18 + Babel from unpkg
<x-dc> … </x-dc>              the template
<script type="text/x-dc" data-dc-script>  class Component extends DCLogic { … }
```

Inside `<x-dc>` the markup uses template syntax that support.js compiles at page
load: `{{ expr }}` bindings, `<sc-if value="{{ … }}">`, `<sc-for list="{{ … }}"
as="item">`, and `style-hover="…"` for hover styles. All page content lives as
plain JS arrays on the `Component` class at the bottom of the file (`courses`,
`faqs`, `instructors`, `curriculumOne`, …) — **edit copy there, not in the
markup**, which only iterates over those arrays.

Consequences worth knowing:

- Styling is inline `style="…"` attributes throughout. There is no stylesheet
  beyond the small `<style>` block in `<helmet>`. Match that convention; the
  brand green is `#24A68A` (hover `#1C8570`), text `#646965`, headings `#1d1f20`.
- The page needs network access to unpkg to render at all.
- `support.js` and `image-slot.js` are **generated/vendored** — do not hand-edit
  them. `image-slot.js` provides `<image-slot>`, a drop-target image placeholder
  that renders into shadow DOM (so styling its `<img>` from the page requires
  `::part(image)` with `!important` — see the comment at the top of `index.html`).

`index.html` is the whole marketing site (16 sections, one file, ~900 lines).
`course-*.html`, `mpc-login.html`, `mpc-register.html` and
`mpc-forgot-password.html` are standalone sub-pages using the same runtime.

## The PHP endpoints, and the rule they exist to enforce

`api/enquiry.php` and `api/newsletter.php` **save to disk first, then notify**,
and never report success for something that did not happen. The endpoint only
returns `ok` after the write succeeds; a failed `mail()` is logged, not
surfaced as failure, because the lead is already safe on disk.

`api/shared.php` holds the storage path and input cleaning. Storage prefers
`../../mpc-storage` (above the web root) and falls back to `./storage`, which
ships with an `.htaccess` deny rule. These files hold students' names and phone
numbers; `.gitignore` keeps the `.jsonl` files out of the repo.

Keep `NOTIFY_FROM` on an `mpc.so` address — that domain's SPF authorises the
host, and moving the From to another domain reintroduces outright rejection by
Gmail.

## Forms

`api-form.js` holds the client half of the endpoints' rule: **never show a
success message the server did not confirm.** `window.mpcPostForm(form, url)`
posts the form, resolves `{ok, error}`, and turns every other outcome — a
validation 400, a 500, a non-JSON response, a dead network — into an error
message carrying MPC's phone number. It never rejects. Both submitting pages
use it; do not inline a second copy of that logic.

Wired: the enquiry form and newsletter signup in `index.html`, and the enquiry
form in `mpc-register.html`. Each has `name` attributes matching the PHP field
names, the hidden `website` honeypot, a disabled/relabelled button while
sending, and a message rendered green on confirmed success or red on failure.

The **password** form on `mpc-login.html` and the form on
`mpc-forgot-password.html` are the exception to `api-form.js`: they are plain
`method="post"` forms to `signin.php` and `forgot-password.php`, with no handler
bound, and the answer is rendered by the PHP page. A static page cannot show a
server's "confirm your email first" without JavaScript in the login path. Those
two endpoints accept a post without a session token only when the browser says
it came from this site (`mpc_public_form_check()`). `mpc-register.html` is still
the enrolment **enquiry**; a login is `register.php`, and each links to the other.

## Google sign-in

The one route a student *can* actually get in by. It is sign-in and nothing
else, and the code says so out loud rather than implying more.

- `api/auth/google/start.php` → Google → `api/auth/google/callback.php` →
  `account.php`. The button is a plain `<a>`, so the flow has no JavaScript in
  it at all and survives `support.js` failing to load from unpkg.
- `lib/oauth.php` holds the provider half; `lib/auth.php` gained
  `mpc_establish_session()`, which **both** login routes go through so the
  session-fixation defence cannot be the thing the newer route forgets.
- Credentials live in `mpc-config.php` above the web root, under a `google`
  key. **Leaving it out is a supported state**: the endpoint answers "not
  switched on yet" with the office phone number. Never put the client secret in
  the repo — the repo IS the deployment.
- The redirect URI must match Google Cloud Console character for character. A
  mismatch fails *at Google* and never reaches this server, so nothing appears
  in the MPC log to explain it.

Three rules in there are load-bearing, each with a test that fails when removed:

1. **Staff and admin accounts are unreachable by Google.** `admin/` writes an
   append-only money ledger; letting Google in would make that ledger's
   security the security of someone's Gmail, including its recovery flow and
   Google's own takeover surface — none of which this project can audit.
2. **Identity is the Google `sub`, never the email.** People change addresses;
   matching by email either locks them out or hands their account to whoever
   inherits it. An existing account is linked by email only when *both* sides
   say that address is verified.
3. **The ID token's `aud` is checked.** Without it, anyone who registers their
   own OAuth client can present a genuine, correctly signed Google token for
   any user and be signed in as them.

The token's signature is deliberately *not* verified, and `lib/oauth.php`
explains the bound on that: it is fetched by this server from Google's token
endpoint over TLS, which is why the shortcut holds. If an ID token ever arrives
from anywhere else — a JS sign-in button posting one — full JWKS verification
becomes mandatory. `mpc_google_claims_from_code()` takes a code and never a
token so the shape of the API keeps that honest.

`account.php` names the student, their enrolments, and what is actually behind
the login — lessons, quizzes — and says plainly what is not built (recordings,
fee statements). Do not dress it up with empty dashboard cards — that is "a
message is not a login" pointing the other way.

Note for any form added later: a string `onsubmit="…"` does not work here. The
runtime maps `onsubmit` to React's `onSubmit`, and React ignores a string
listener, so the form falls through to a native GET submit that reloads the
page. Bind a real handler with `onsubmit="{{ methodName }}"` instead.

## Quizzes

The first thing behind the student login that is not just a login. Papers are
written in `admin/`, sat at `quiz.php`, and marked by the server.

`lib/quiz.php` holds every rule; the pages render and never decide. Four routes
touch this feature (author, publish, sit, review) and a rule written in a page
is a rule that holds only on the pages someone remembered to write it on.

Two rules are load-bearing and each has a test that fails when removed:

1. **The answer key never reaches a browser sitting a paper.**
   `mpc_quiz_paper()` does not select `is_correct` — not filtered afterwards,
   never fetched — so a page can hand its whole return value to a template and
   the answers are still not in it. `mpc_quiz_mark_attempt()` is the only
   function that reads the key, and `mpc_quiz_review()` the only one that
   shows it, for submitted attempts only.
2. **Nothing the browser posts becomes a score.** The submission carries option
   ids and nothing else; points, percentage and pass flag are computed on the
   server. Option ids belonging to another question are dropped rather than
   matched, so a hand-edited form cannot borrow a correct option from elsewhere.

Marking is **all-or-nothing on multi-select** — two of three correct options
scores zero, not two thirds. Partial credit is four different schemes that give
four different grades for one paper, so it is a decision to make out loud rather
than drift into. A question with **no correct option is excluded from the
total** rather than scoring everyone zero, so one broken question cannot drag a
class below the pass mark; the publish guard in `admin/quiz-edit.php` is what
stops such a question reaching students in the first place, and it names the
question that fails.

**An attempt is spent when the paper is OPENED, not when it is submitted.**
Counting submissions lets a student read every question, close the tab, and come
back with an attempt still in hand. That is why `quiz.php` has a briefing screen
that says so before the student presses Start, and why reopening an unsubmitted
attempt returns the same row rather than burning another.

Three things gate a student, in this order: the paper is published, they hold an
**active** enrolment on an intake of that course, and their **fees are paid to
the current month**. Fees are monthly, so "paid up" is `months_paid >=
months_due`, never a zero balance — comparing against the course total would
lock out everyone not paying six months in advance. The gate **fails open on
missing data**: an enrolment with no start date or no agreed fee is incomplete
paperwork, not evidence of non-payment.

That third gate is MPC's decision and it has a cost worth keeping visible: a
payment taken at the desk and not yet keyed in closes an exam the student has
already paid for, and it looks to them like a broken website. That is why the
refusal names the figures and the office number instead of saying no — the
person answering the phone needs the student to be able to read out what the
screen said.

**Instructors** can now sign in. `MPC_OFFICE_ROLES` in `lib/auth.php` is one
list read by four files that must never disagree: it is who signs in at the
office door, who `lib/oauth.php` refuses a Google identity, who reaches the quiz
and lesson screens, and who `lib/student-auth.php` refuses a reset link. Adding
a role to it has two consequences and the second is easy to miss — it can sign
in, *and* it stops being reachable by Google or by any student email.

Instructors are scoped to their own classes through `intake_instructors`,
assigned on the Intakes screen. An instructor assigned to nothing may author
nothing, which is the safe direction, but it fails silently — so the quiz screen
explains it rather than rendering empty. Scoping is on the intake while quizzes
hang off the course, so an instructor teaching any intake of a course can edit
every paper on it; that is fine at MPC's size and wrong at four times it, and
the fix when it hurts is a `quiz_intakes` table.

`admin/quizzes.php` and its two screens call `mpc_require_teaching_staff()`,
**not** `mpc_require_login()`, which still admits staff and admin only. Two
gates on purpose: instructors teach, they do not work the payment desk. `MPC_NAV`
in `lib/page.php` carries the roles for each screen so the nav does not offer a
link the gate will refuse — a link that bounces you to a login page you are
already past reads as a broken system, not a closed door.

Grades are **not editable**. There is no box to type a mark into, and the
application holds no `DELETE` on `quiz_attempts` and neither `UPDATE` nor
`DELETE` on `quiz_answers` — the `payments` argument, one size down. A student
who deserves another chance is given another attempt, which leaves both sittings
on the record.

## Online courses: student accounts and lessons

Students register with an email and a password of their own (`register.php`),
confirm the address from an emailed link (`verify-email.php`), sign in
(`signin.php`), and watch lessons (`learn.php` → `course.php` → `lesson.php`).
`forgot-password.php` / `reset-password.php` is also how a student recorded at
the desk, or a Google-only one, chooses a first password — finishing it confirms
the email. Instructors and staff write the material on `admin/lessons.php`.
`lib/student-auth.php` and `lib/lessons.php` hold every rule; the pages render.

**Creating an account is not enrolling.** Lessons open through the same gate as
quizzes — `mpc_student_course_gate()` in `lib/quiz.php`, one function for both,
so the two can never disagree about "paid up". An online student is enrolled on
an intake the office names "Online", and paid at the desk or by mobile money as
any other student; the Payments and Students screens search by email so the
money lands on the account the student registered, not a second record.

Rules that are load-bearing, each with a test that fails when removed:

1. **Registering never touches an existing account** — not its password, name
   or phone. The owner is emailed and pointed at forgot-password, which proves
   the inbox before anything is set. It deliberately does *not* re-send a
   confirmation link to an unconfirmed account: someone else may have
   registered it with their own password and be waiting for that click.
2. **Office accounts get no student emails and no student door.** No reset or
   confirmation link, and `mpc_attempt_student_login()` passes `['student']`
   to the shared `mpc_password_check()`, never `MPC_OFFICE_ROLES`. An email
   that can set an office password is a way into the money ledger.
3. **No sign-in before the email is confirmed.** Opening the link confirms it
   but does not sign anyone in — mail scanners open links.
4. **A lesson's video id and notes never reach a browser that may not watch.**
   `mpc_lesson_for_student()` strips them from the row before returning it;
   `mpc_course_outline()` never selects them at all.
5. **Email links are never built from the Host header alone** —
   `mpc_site_url()`. A forged Host would mail a genuine reset token inside a
   link to someone else's site. `site_url` in the config overrides it.

Passwords: at least 10 characters, at most 72 bytes (bcrypt ignores the rest),
not on the local common list, not containing the address or name, and checked
against Have I Been Pwned's k-anonymity range API — which **fails open** so a
slow third party never blocks a registration. No composition rules, on purpose
(NIST 800-63B). Tokens are 32 random bytes stored as sha256, single-use, spent
by one conditional `UPDATE` so two clicks cannot both win; verification lasts
24 hours, reset one hour, three links per person per hour.

**Videos are unlisted YouTube, decided 2026-10-18.** Stored as the 11-character
id only — never the pasted URL — and embedded from youtube-nocookie.com. Be
honest about the limit, as `ledger.sql` is: the *page* is gated, the video is
not, and a paying student can pass the link on. The move when that matters is
a host with signed, expiring URLs (Bunny Stream, Vimeo).

Not done, and recorded as a decision: a password reset does not end the
student's other sessions (PHP file sessions cannot be listed per user). And
every student sign-in now also sends the office a `mpc_notify_login()` email —
turn that off with `MPC_LOGIN_NOTIFY_TO` if the inbox fills.

`MPC_TESTING` (defined only by `tests/bootstrap.php`) is the one test seam: it
sends student mail to `$GLOBALS['mpc_test_outbox']` and skips the breach check.

## Courses and instructors

Two **administrator-only** screens, `admin/courses.php` and
`admin/instructors.php`, behind `mpc_require_admin()` in `lib/auth.php`. Staff
are not offered the links, and a typed URL gets a plain "administrator only"
page rather than a bounce to a login screen they are already past. The rules
are in `lib/catalogue.php` and `lib/instructors.php`; the pages only render.

- **A fee change reaches new enrolments only.** `mpc_record_payment()` copies
  `fee_amount` and `duration_months` onto the enrolment when it is made, and
  every balance reads those copies. Replace that copy with a join back to
  `courses` and this screen puts a whole class into arrears with one click.
- **The short name (`slug`) is frozen once created** — it matches the page
  address — and the screen does not touch the public website at all. The
  `course-*.html` pages are edited separately, and the screen says so.
- **No course is ever deleted.** The application holds UPDATE on `courses` and
  not DELETE (`migrations/005-office-management.sql`). A course with no
  payments yet would cascade away its intakes, enrolments and quiz papers.
- **The Instructors screen cannot touch staff or admin.** Every statement
  carries `AND role = 'instructor'`, so a posted admin id matches no row.
  Staff and admin accounts stay on `bin/adduser.php` over SSH: a stolen web
  session should not be able to mint a quieter second administrator. A
  student's address is refused, not promoted.
- **Passwords are generated and shown once**, on the POST response with
  `no-store` — never through a redirect, which would put them in the URL.

## The database

`database/` is split so that one file describes what exists and another holds
what is only designed. **No table is defined in both.** When a table graduates,
move its `CREATE TABLE` and its comments across; do not copy them.

- **`ledger.sql`** — the nineteen tables that are real: `users`,
  `social_accounts`, `email_verifications`, `password_resets`, `courses`,
  `intakes`, `enrollments`, `payments`, `intake_instructors`, `quizzes`,
  `quiz_questions`, `quiz_options`, `quiz_attempts`, `quiz_answers`, `modules`,
  `lessons`, `lesson_progress`, `login_attempts`, `verify_attempts`. Run this
  on a fresh database and you are done; it is the current state, hardening
  included.
- **`future.sql`** — the other six (instructor profiles, recordings,
  attendance, certificates, enquiries, newsletter subscribers). **Nothing
  creates these** and no PHP touches them. Kept because the reasoning in them
  was paid for.
  `social_accounts` is the worked example of graduation: it moved to
  `ledger.sql` the day `api/auth/google` started writing it, and `future.sql`
  keeps only a one-line note saying where it went. The six assessment tables
  followed the same route the day students could sit a paper — two of them
  changed on the way across (`quizzes` lost `lesson_id`, `quiz_questions` lost
  `short_text`), and both changes are argued in `ledger.sql` rather than in the
  note left behind. Five more graduated with online courses; `lessons` gained
  `youtube_id`, `is_published` and `quiz_id` (the lesson→exercise link lives on
  the lesson, not as `quizzes.lesson_id`).
- **`migrations/001-ledger-hardening.sql`** — carries a database built from the
  old `schema.sql` up to `ledger.sql`. Do not run it *and* `ledger.sql`.
- **`migrations/004-assessment.sql`** — adds the six assessment tables to an
  existing database. **Its GRANT section is part of the migration, not an
  optional extra.** The application connects as a restricted user whose
  privileges were granted on the tables that existed at the time, and a `GRANT`
  does not reach forward to tables created later. Skip it and the quiz screens
  load, list papers correctly, and refuse every edit — which reads as a code bug
  for as long as it takes someone to think of it.
- **`migrations/005-office-management.sql`** — one GRANT, `UPDATE` on
  `courses`, no table changes. Same caveat as 004: edit the user name, then run it.
- **`migrations/006-online-courses.sql`** — the five online-course tables, and
  GRANTs that are part of it (skip them and the confirmation link fails with a
  privileges error, so nobody can ever sign in). **Read its section 0 first:**
  a database that once ran `future.sql` has these tables in the old shape, and
  they must be checked empty and dropped before the CREATEs.

Local dev database is **`mpc_db`** on XAMPP, which is **MariaDB 10.11** on the
current machine (an earlier one ran 10.4), not MySQL. The host runs **MariaDB
11.4** — read off the header of a phpMyAdmin export on 2026-11-23. That
distinction matters: `CHECK` constraints are enforced on MariaDB 10.2+ and
silently ignored on MySQL 5.7, so a constraint holds on both today only because
both are MariaDB. If the host ever moves to MySQL, a constraint that works here
can vanish there; re-check the export header before relying on one.

A local `mpc_db` is loaded from such an export of production, which carries
real students' names and phone numbers — never commit one. The dump has no
`CREATE DATABASE`/`USE`, so it imports into whatever database you name; the
restricted `mpc_app` user is not in it and must be created with the grants
listed in `tests/bootstrap.php`, pointed at `mpc_db`.

`payments` is **append-only** and three things enforce it, none sufficient
alone:

1. `BEFORE UPDATE` / `BEFORE DELETE` triggers raising `SIGNAL SQLSTATE '45000'`.
2. `ON DELETE RESTRICT` on the enrolment foreign key — because **triggers do not
   fire for deletes caused by a foreign key CASCADE**, so CASCADE would let one
   enrolment delete silently erase a student's whole payment history.
3. A **second database user** the app connects as, with `INSERT` and `SELECT`
   only. `TRUNCATE` fires no trigger at all — tested, and it emptied the table
   and reset `AUTO_INCREMENT`, after which a reversal pointed at the wrong
   payment. Only the missing `DROP` privilege stops that.

Corrections are new rows with a negative `amount` and a `reverses_payment_id`,
so every balance is a plain `SUM(amount)` with no `CASE` anywhere. Payment ids
are **not gapless** — a rejected insert still consumes one — so receipt
numbering must carry its own sequence.

## Tests

```
composer install          # once; PHPUnit is a dev-only dependency
composer test             # or: vendor/bin/phpunit
php bin/selftest.php      # the things only the server can answer
```

The suite **builds its own scratch database** (`mpc_db_test`) from
`database/ledger.sql` on every run and refuses to touch anything else, so a
test run cannot damage `mpc_db` or production. That also means every run
re-verifies that `ledger.sql` still loads and still produces the triggers and
delete rules the tests assert on.

It runs as **two connections on purpose**: the restricted application user for
everything under test, and the owner for fixtures and for asserting on things
the application deliberately cannot see. A test that passes as owner but fails
as the app means the grants are wrong, and that is a finding.

`vendor/` is gitignored and must never be uploaded — the repo IS the
deployment, so anything committed there would ship. Nothing in `lib/` or
`admin/` uses composer's autoloader; every file requires what it needs
directly.

The suite has been mutation-checked. Reverting the payments foreign key to
`ON DELETE CASCADE` fails 3 tests, removing the negative-amount guard fails 1,
and making `months_paid` round up fails 1. On the quiz side: adding `is_correct`
to the paper query fails 1, counting only submitted attempts fails 2, giving
partial credit on multi-select fails 2, removing the payment gate fails 1, and
granting the application `DELETE` on `quiz_attempts` fails 1. On online
courses: leaving the video id on a refused lesson fails 2, issuing reset links
to office roles fails 1, signing in before confirming fails 1, building links
from the Host header fails 1, and re-sending a confirmation link to an existing
unconfirmed account fails 1. A suite that passes proves nothing until it has
been shown to fail.

That last exercise earned its keep immediately: the abandoned-attempt test
passed against a deliberately broken implementation, because it set
`submitted_at` to *simulate* abandoning — which is the opposite of abandoning.
A test that cannot fail is worse than a missing one, because it is counted.

## Conventions

- Comments in this codebase explain *why*, often at length, and record decisions
  that were paid for with a bug. Preserve them; write new ones in the same voice.
- `.gitattributes` forces LF on `.php`, `.html`, `.md` and `.htaccess` because
  the repo is authored on Windows and deployed to Linux/Apache.
- Content claims are constrained: do not promise job placement, and do not
  describe MPC as an authorised provider of CCNA/CompTIA certification. See the
  end of `README.md`.

## Deploy Configuration (configured by /setup-deploy)

- Platform: Namecheap/cPanel shared hosting (account `mpcsispq`), PHP 8.4,
  MariaDB 11.4. Files go up by **upload**, following `.cpanel.yml`.
- Production URL: https://mpc.so (https://www.mpc.so serves the same site)
- Deploy workflow: `.cpanel.yml` is the authoritative list of which file goes
  where. It was written for cPanel to clone this repo to `~/repositories/mpc`
  and copy from there, but **that route never landed**: the clone was made once
  and has never pulled. Since 2026-10-13 deploys go by **upload** — a folder
  built from `git archive HEAD`, laid out the way `.cpanel.yml` would lay it
  out, sent by FTP or File Manager. Nothing is built; the repo is the
  deployment.
- Merge method: commits land directly on `main` (no PR flow in this repo)
- Project type: static site plus small PHP endpoints, no build step

### The office's own address — office.mpc.so

The office tool is moving off `mpc.so/office/admin/` to its own host. The code
is in place; the switch is three manual steps, **in this order**, because the
last one sends every office page to the new host and a host that does not
answer yet locks the office out of the payment desk:

1. Deploy as usual. `.cpanel.yml` now also copies `admin/` and `lib/` to
   `~/office.mpc.so/`, **outside `public_html`**, so the office is reachable
   through the subdomain and nothing else.
2. cPanel → **Domains → Create A New Domain**: `office.mpc.so`, untick "Share
   document root", document root **`office.mpc.so/admin`**. Wait for AutoSSL,
   then open `https://office.mpc.so/` and sign in there.
3. Only then add `'office_url' => 'https://office.mpc.so',` to
   `~/mpc-config.php`. From that moment `mpc.so/admin/…` and
   `mpc.so/office/admin/…` page loads redirect to it (`mpc_page_head()` →
   `mpc_office_redirect_target()` in `lib/page.php`).

**If the office cannot get in after step 3, delete that line** — it is the only
off switch, and it needs a cPanel login and nothing else.

Only GET/HEAD move; a POST finishes where it started, so a payment form open in
a tab during the switch still saves. Only the host is compared, never the
scheme, so a proxy misreporting HTTPS cannot become a redirect loop. The old
`public_html/admin/` and `public_html/office/` trees were placed by hand (live
`build.txt` was a 404 on 2026-10-12: no cPanel deploy had landed yet). Leave
them until the new address has been in daily use, then remove them in File
Manager.

### Custom deploy hooks

- Pre-merge: `composer test` and `php bin/selftest.php` — neither runs on the
  host, so a broken ledger only surfaces here
- Deploy trigger: **manual upload** (see Deploy workflow above). The Git route
  would be two clicks — cPanel → Git Version Control → Manage → *Update from
  Remote*, then *Deploy HEAD Commit* — and needs no code change if it is ever
  made to work. Either way a `git push` alone changes nothing on mpc.so; that
  is a property of this host, not a misconfiguration. An upload must include
  the `build.txt` stamp by hand, or the stamp keeps naming the last commit that
  carried one.
- Deploy status: no CLI, but `.cpanel.yml` stamps the deployed SHA into
  `public_html/build.txt` as its last task, so
  `curl -s https://mpc.so/build.txt` answers "what is live?" without a cPanel
  login. Compare it against `git rev-parse HEAD`. cPanel's Manage screen shows
  the same SHA and is the fallback when the stamp reads `unknown` or is absent
  (both mean the stamp task itself did not run — see the note in `.cpanel.yml`).
- Health check: `curl -sf https://mpc.so/` plus the checks below.

### Post-deploy health check

```bash
for p in "" support.js image-slot.js api-form.js verify assets/logo.png admin/login.php; do
  printf "%-18s %s\n" "/$p" "$(curl -s -o /dev/null -m 20 -w '%{http_code}' "https://mpc.so/$p")"
done
curl -s -o /dev/null -w 'storage deny: %{http_code}\n' https://mpc.so/storage/enquiries.jsonl
STAMP=$(curl -sf -m 20 https://mpc.so/build.txt) || STAMP='NO STAMP (build.txt did not fetch)'
printf 'deployed:   %s\nlocal HEAD: %s\n' "$(printf '%s\n' "$STAMP" | head -1)" "$(git rev-parse HEAD)"

# Signed-in pages. NOT ONE OF THESE IS A 200, and that is the pass condition —
# every one is requested signed out, so a 200 means it rendered a signed-in page
# to nobody, which is the single outcome that must never happen.
#   account.php                 302 to the login page.
#   quizzes.php, quiz.php       302 likewise. A 200 on quiz.php would mean an
#                                     exam paper served to an anonymous
#                                     visitor; a 500 means lib/quiz.php or
#                                     lib/student-page.php did not deploy.
#   api/auth/google/start.php   302 to accounts.google.com when configured,
#                                     503 when the config has no google block.
#                                     500 means lib/oauth.php did not deploy.
#   learn.php, course.php, lesson.php  302 to signin.php likewise. A 200 on
#                                     lesson.php would be a paid lesson served
#                                     to nobody; a 500 means lib/lessons.php
#                                     did not deploy.
for p in account.php quizzes.php "quiz.php?id=1" api/auth/google/start.php \
         learn.php "course.php?id=1" "lesson.php?id=1"; do
  printf "%-28s %s\n" "/$p" "$(curl -s -o /dev/null -m 20 -w '%{http_code}' "https://mpc.so/$p")"
done

# The public account pages: all 200. signin.php and forgot-password.php are
# where mpc-login.html and mpc-forgot-password.html POST, so a 404 on either
# is the site's Log In button failing after the student has typed a password.
for p in signin.php register.php forgot-password.php verify-email.php reset-password.php; do
  printf "%-28s %s\n" "/$p" "$(curl -s -o /dev/null -m 20 -w '%{http_code}' "https://mpc.so/$p")"
done

# The office's own host, once it exists. login.php 200; courses.php and
# instructors.php 302 to the login page signed out. A 500 on either means
# ~/office.mpc.so/lib is missing lib/catalogue.php or lib/instructors.php.
for p in "" login.php courses.php instructors.php; do
  printf "office/%-21s %s\n" "$p" "$(curl -s -o /dev/null -m 20 -w '%{http_code}' "https://office.mpc.so/$p")"
done
```

Both halves of that are load-bearing, and each replaced a version that failed
silently:

- **`curl -sf`.** Without `-f` a 404 is a *success* carrying the host's error
  page, so the comparison printed `deployed: <!DOCTYPE html>`.
- **The plain assignment, not `curl … | head -1 || echo`.** A pipeline's exit
  status is the *last* command's, so `head` returning 0 swallowed curl's
  failure and the fallback never fired — it printed an empty `deployed:` line,
  which reads like an empty stamp rather than a missing one.

The shape to keep: capture first, test the capture, then format. Anything that
tests a pipeline is testing the wrong command.

Everything in the first loop must be **200** and the storage line must be
**403**. The three `.js` files are checked individually because a missing one
fails *quietly*: no `support.js` is a blank page, no `api-form.js` leaves the
enquiry button stuck on "Sending…" while the page still looks alive. `/verify`
is checked because it is the URL printed on paper receipts and it requires
`lib/`, so a 500 there means `lib/` did not deploy.

The last two lines must match. They are the only part of this check that can
tell a current deploy from a stale one: every status code above returns 200 on
the previous commit just as happily as on this one, so without the stamp a
green health check says the site is *up*, not that it is *current*.

A 404 on any of `quizzes.php`, `quiz.php` or `admin/login.php` means
`.cpanel.yml` did not copy them. All three deploy now; `admin/` was added when
the quiz screens landed, because student pages without an office tool are a
portal where no paper can ever be written.

`admin/login.php` should answer **200** — it is the one directory here with no
deny rule, because staff have to reach it. A **500** there means
`mpc-config.php` is missing from beside `public_html`, and that is the failure
this directory was held back for; comment its two tasks out again until the
config is in place.

Do not expect a fresh `admin/` deploy to have working quiz screens. Tables do
not deploy with files — see the next section.

Do not use a 404-vs-403 difference to decide whether a directory reached the
host. On this host `/lib/`, `/bin/` and `/database/` all return 404 while
`/storage/` returns 403 from a byte-identical deny rule, so the status code does
not distinguish "denied" from "missing". Check over SSH or in File Manager.

### First-time setup on the host (once)

This is the Git route. It was done once on this account and never landed a
deploy — the steps are kept for the day it is made to work, not as a
description of how mpc.so is updated today.

1. cPanel → **Git Version Control** → Create, clone URL
   `https://github.com/ipfitaax/mpc.git`, path `repositories/mpc`, branch `main`.
   Private repo: cPanel needs a deploy key or a token in the URL.
2. Leave the repository path **outside `public_html`**. Cloning into the web
   root publishes `.git/` — the entire source history — to anyone who guesses
   the URL.
3. Press *Update from Remote*, then *Deploy HEAD Commit*, then run the health
   check above.

### The database does not deploy, and nothing tells you so

`.cpanel.yml` copies files. It does not run migrations, and there is no step
anywhere that does. So the normal state of the first deploy of any schema change
is **code present, tables absent** — and it lasts until a person notices.

For the quiz module that means running `database/migrations/004-assessment.sql`
once against the production database — in phpMyAdmin's SQL tab, or with
`mysql -u USER -p DBNAME < 004-assessment.sql` on a copy uploaded **outside**
`public_html`. Not from `~/repositories/mpc`: that clone is stale, and its
`database/` is whatever existed the day it was made.

Run it including the GRANT section at its bottom, with the user and database
names edited. Skip the grants and the screens load, list papers, and refuse
every edit — which reads as a code bug rather than a missing privilege.

The GRANT sections need an account holding `GRANT OPTION`, and on this host
that is hard to find: phpMyAdmin's `cpses_` user has ALL PRIVILEGES but no
grant option, and cPanel's database screen only sets database-wide privileges.
On 2026-10-18 the per-table grants had to go to Namecheap support as a ticket,
and the first answer said done while `SHOW GRANTS` showed nothing had changed.
**Check `SHOW GRANTS FOR` the app user afterwards; do not take done on trust.**

`database/migrations/005-office-management.sql` is the same kind of chore, one
line long: `UPDATE` on `courses`, for the Courses screen. Skip it and adding a
course works while changing one fails with a privileges error. That reads as a
bug in the edit branch, and it is not one.

`database/migrations/006-online-courses.sql` is the online-courses chore, and
the worst of the three to forget: without the tables `learn.php` says "not
switched on yet", but **with the tables and without the GRANTs**, registration
succeeds and every confirmation link then fails — so students register and can
never sign in. Read its section 0 before running it. Once it is in, register a
test account with a real inbox and click the link: it is the only check that
proves mail leaves the host (`mail()` from `info@mpc.so`) as well as that the
grants are right.

The code survives the gap rather than crashing through it:
`mpc_quiz_tables_present()` in `lib/quiz.php` and `mpc_lessons_tables_present()`
in `lib/lessons.php` name the migration on the office screens and tell students
the feature is not switched on yet. That is a courtesy, not a substitute for
running it.

`bin/` and `database/` are still **never** deployed into `public_html`, and
should stay that way: that would put a database dumper and the whole schema
behind nothing but a deny rule, to gain nothing at all.

Scripts from `bin/` run on the host from **`~/office.mpc.so/bin/`**, which has
`lib/` beside it and finds `~/mpc-config.php` with no `MPC_CONFIG` needed
(`cd ~/office.mpc.so && php bin/adduser.php …`). `.cpanel.yml` does not put
them there; the upload adds them by hand, and as of 2026-11-29 **only
`adduser.php` is on the host.** `selftest.php` and `backup.php` must be
uploaded into the same folder before they can run, and a nightly cron pointed
at a `backup.php` that is not there fails every night where nobody looks.
`README.md` step 9 has the cron line.

Do not use the `~/repositories/mpc` clone for any of this. It has never pulled,
so its `bin/` would run old code against the live database.

## Skill routing

When the user's request matches an available skill, invoke it via the Skill tool. When in doubt, invoke the skill.

Key routing rules:
- Product ideas/brainstorming → invoke /office-hours
- Strategy/scope → invoke /plan-ceo-review
- Architecture → invoke /plan-eng-review
- Design system/plan review → invoke /design-consultation or /plan-design-review
- Full review pipeline → invoke /autoplan
- Bugs/errors → invoke /investigate
- QA/testing site behavior → invoke /qa or /qa-only
- Code review/diff check → invoke /review
- Visual polish → invoke /design-review
- Ship/deploy/PR → invoke /ship or /land-and-deploy
- Save progress → invoke /context-save
- Resume context → invoke /context-restore
- Author a backlog-ready spec/issue → invoke /spec
