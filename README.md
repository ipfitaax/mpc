# Mogadishu Professional Certificate (MPC)

The website and office system for MPC, an IT training institute in Mogadishu:
a public marketing site with an enquiry form that reaches a human, student
accounts with video lessons and quizzes, and an office tool that keeps an
append-only payment ledger.

Live at **https://mpc.so**. The office tool is at **https://office.mpc.so**.

Content follows the plan in *Mogadishu Professional Certificate (MPC) — Complete
Website Renewal and New Page Content Document*.

> **Read `CLAUDE.md` next.** This file says what the project is and how to run
> and ship it. `CLAUDE.md` holds the rules each feature is built around and why
> — the answer-key rule for quizzes, the Google sign-in refusals, the
> append-only ledger — and which test fails if you break each one.

---

## What this is, and deliberately is not

**No framework and no build step.** The repo IS the deployment: every file you
see is a file that ships, and there is nothing to compile, bundle or install
on the host.

That was a choice, not a shortcut. It started as one page and one form, and a
Laravel install would have added a deployment pipeline, a migration story and a
dependency tree to a site whose hardest requirement was "email the enrollment
team when a student asks about a course".

The database came later, when MPC needed what that original note predicted —
student records, payment tracking, then assessment and online lessons. It
arrived as a schema and plain PDO rather than as a framework, which is the same
trade made again: the site is still a directory of files you can read.

## What is where

```
PUBLIC SITE (client-rendered templates — see "The .html pages" below)
index.html               the whole marketing site: 16 sections, one file
course-*.html            one page per course
mpc-register.html        the enrolment ENQUIRY form (not an account)
mpc-login.html           sign-in page; posts to signin.php
mpc-forgot-password.html posts to forgot-password.php
support.js, image-slot.js  generated runtime — do not hand-edit
api-form.js              the client half of "never show unconfirmed success"
assets/, uploads/        logo and images

PUBLIC ENDPOINTS
api/enquiry.php          saves a student enquiry, then emails MPC
api/newsletter.php       saves a newsletter signup
api/shared.php           storage location + input cleaning, in one place
api/auth/google/         sign in with Google — sign-in and nothing more
verify.php               receipt check; the URL printed on paper receipts
storage/                 enquiries.jsonl, subscribers.jsonl (never web-readable)

STUDENT ACCOUNTS
register.php, verify-email.php      create an account, confirm the email
signin.php                          password sign-in
forgot-password.php, reset-password.php
account.php                         where a signed-in student lands
learn.php → course.php → lesson.php the student's courses and video lessons
quizzes.php, quiz.php               list quizzes; sit one and see the result

OFFICE (served as office.mpc.so)
admin/                   payments, receipts, reversals, students, intakes,
                         quizzes, lessons; courses and instructors (admin only)

SHARED
lib/                     every rule lives here; pages render and never decide
                         (db, auth, student-auth, oauth, ledger, quiz, lessons,
                          catalogue, instructors, page chrome)
lib/config.example.php   copy this to make a config — see below

NEVER DEPLOYED INTO THE WEB ROOT
database/ledger.sql      the database as it is: run this on a fresh one
database/future.sql      tables that are designed but not built
database/migrations/     001–006, to bring an existing database forward
bin/                     adduser, backup, selftest — shell only, never the web
tests/                   PHPUnit, against a scratch database it builds itself
docs/designs/            design notes for features before they were built
TODOS.md                 deferred work, with the reasoning attached
.cpanel.yml              the authoritative list of what ships, and where
```

### The .html pages are not plain HTML

Every `.html` file is a template rendered in the browser by `support.js`,
which loads React and Babel from unpkg. Page copy lives in plain JS arrays on
the `Component` class at the bottom of each file (`courses`, `faqs`,
`instructors`, …) — **edit copy there, not in the markup.** Styling is inline.
The page needs network access to unpkg to render at all. `CLAUDE.md` has the
details and the one trap worth knowing before adding a form (a string
`onsubmit` silently does nothing).

## The rule this site is built around

**Save first, notify second, and never claim success for something that did not
happen.**

The page this was built from did the opposite. Its form was:

```html
<form onsubmit="event.preventDefault(); showThanks();">
```

A student typed in their name, phone and chosen program, pressed *Submit My
Inquiry*, read "Thank you for contacting MPC" — and nobody was told. Every
prospective student was lost while the page reported success.

So now the enquiry is written to disk **before** any email is attempted, and the
student only sees the thank-you if that write succeeded. If the mail fails, the
lead is still on disk and can be followed up tomorrow. If the write fails, the
student is told plainly and given the phone number, because a student who thinks
they have applied and has not is worse off than one who knows to call.

The same rule runs through everything added since: a quiz score is computed by
the server and never posted by the browser, a payment is never edited, only
reversed by a new row, and `account.php` says plainly what is not built rather
than showing empty dashboard cards.

## Running it locally

Requirements: **XAMPP** (Apache, PHP 8, MariaDB 10.11 on the current machine)
and, for tests, **Composer**. The host runs MariaDB 11.4 — `CLAUDE.md` says why
the flavour matters for `CHECK` constraints.

### 1. The public site

The repo lives in `C:\xampp\htdocs\mpc`, so XAMPP serves it directly:

```
http://localhost/mpc/
```

Edit a file and reload; there is nothing to build. The marketing pages and the
enquiry form work with no database at all.

**Email will not work locally.** XAMPP has no mail server, so `mail()` fails and
the endpoint logs it. The enquiry is still saved — check
`storage/enquiries.jsonl`. That is the intended behaviour, not a bug: the lead
survives the mail failure.

**Do not test anything that depends on `.htaccess` with `php -S`.** PHP's
built-in server ignores it entirely, so it will happily serve
`storage/enquiries.jsonl` and make the directory look wide open. Under Apache
the same request returns 403. Verified both ways: `php -S` → 200, XAMPP Apache
→ 403.

### 2. The database (accounts, lessons, quizzes, office)

1. In phpMyAdmin or the `mysql` client, create a database `mpc_db` and load
   `database/ledger.sql` into it. That file is the whole current schema; do not
   also run the migrations.
2. Create a **restricted application user** with `SELECT` and `INSERT`, plus
   the narrow per-table `UPDATE`/`DELETE` grants — the full list is at the top
   of `lib/config.example.php`. Do not let the app connect as root: the payment
   ledger's triggers do not stop `TRUNCATE`, and only a missing `DROP`
   privilege does.
3. Copy `lib/config.example.php` to `lib/config.local.php` (gitignored) and fill
   in the app user. Add `owner_user` / `owner_pass` — an account with full
   rights, used only by the test suite and `bin/selftest.php`.
4. Make yourself an office account:

   ```
   php bin/adduser.php --email=you@example.com --name="Your Name" --role=admin
   ```

   Then sign in at `http://localhost/mpc/admin/`.

Config lookup order, from `lib/db.php`: the `MPC_CONFIG` environment variable,
then `mpc-config.php` one level above the web root (production), then
`lib/config.local.php` (local).

### 3. Tests

```
composer install          # once; PHPUnit is a dev-only dependency
composer test             # or: vendor/bin/phpunit
php bin/selftest.php      # the things only the server can answer
```

The suite builds its own scratch database, `mpc_db_test`, from
`database/ledger.sql` on every run and refuses to touch anything else, so it
cannot damage `mpc_db`. It runs as two connections — the restricted app user
for the code under test, the owner for fixtures — so a test that passes as owner
and fails as the app means the grants are wrong.

The suite has been mutation-checked: each load-bearing rule has a test that
fails when the rule is removed. `CLAUDE.md` lists them. Run both commands before
every deploy; neither runs on the host.

**`vendor/` must never be uploaded.** Nothing outside `tests/` uses Composer's
autoloader.

## Deploying to mpc.so

The host is a Namecheap/cPanel shared account running **PHP 8.4** with a working
mail server. `.cpanel.yml` is the authoritative list of which files go where:
the site into `public_html`, and `admin/` + `lib/` into `~/office.mpc.so/`,
outside `public_html`, as the office subdomain's root.

**How deploys actually happen.** `.cpanel.yml` was written for cPanel's *Git
Version Control* (Update from Remote, then Deploy HEAD Commit). As of
2026-10-13 that route had never successfully landed on this account, so deploys
go by **upload**: build a folder from `git archive HEAD` laid out the way
`.cpanel.yml` would lay it out, and upload it with File Manager or FTP. If the
Git route is ever made to work, it needs no code change — the file list is
already in `.cpanel.yml`.

Either way, a `git push` alone changes nothing on mpc.so.

### Checking what is live

The deploy writes the commit into `public_html/build.txt` (the last task in
`.cpanel.yml`; an upload must include it by hand):

```
curl -sf https://mpc.so/build.txt
git rev-parse HEAD
```

If the two differ, the site is up but not current — every status code in the
health check returns 200 on the previous commit just as happily. The full
post-deploy health check, and what each status code means, is in `CLAUDE.md`
under "Post-deploy health check".

**All three `.js` files are required, and a missing one fails quietly.** No
`support.js` is a blank page. No `api-form.js` leaves the enquiry button stuck
on "Sending…" while the page looks alive.

### The database does not deploy

Files deploy; tables do not. After any deploy that adds a migration, run it by
hand against the production database — **including its GRANT section**, which
is part of the migration, not an optional extra:

| Migration | What happens if you forget |
|---|---|
| `004-assessment.sql` | Quiz screens load, list papers, and refuse every edit |
| `005-office-management.sql` | Adding a course works; changing one fails with a privileges error |
| `006-online-courses.sql` | Without tables: "not switched on yet". With tables but **no grants**: students register and every confirmation link fails, so nobody can ever sign in. Read its section 0 first. |

Each of those reads like a code bug and is not one. After 006, register a test
account with a real inbox and click the link — it is the only check that proves
both the grants and outgoing mail.

### First-time setup on a new host

1. Put the site files in `public_html` and `admin/` + `lib/` in
   `~/office.mpc.so/`, as `.cpanel.yml` lists them. Never clone the repo into
   `public_html` — that publishes `.git/`, the entire history.
2. **Create `mpc-storage/` beside `public_html`, not inside it**, and make it
   writable. `api/shared.php` prefers that path; a directory outside the
   document root cannot be requested over HTTP at all. `storage/` with its deny
   rule is only the fallback.
3. Send a test enquiry and confirm it arrives at `info@mpc.so`.
4. Copy `lib/config.example.php` to `~/mpc-config.php` (beside `public_html`)
   and fill it in, with the restricted database user — read the note in it.
   Set `site_url` so emailed links are never built from the Host header.
5. Create the database from `database/ledger.sql`, then run
   `php bin/selftest.php --owner-user=... --owner-pass=...` (from the `bin/`
   described in step 6 — upload `selftest.php` there first) and read every
   line. It checks what is true locally and may not be true on the host:
   whether `TRIGGER` is granted, whether `shell_exec` is disabled, whether
   `mysqldump` exists and keeps the triggers.
6. Create the first office account. Run `bin/` from **outside** the web root,
   in `~/office.mpc.so/bin/`, which has `lib/` beside it and finds
   `~/mpc-config.php` on its own.

   **`.cpanel.yml` does not put `bin/` there** — it copies only `admin/` and
   `lib/` to `~/office.mpc.so/`. The FTP upload adds `bin/adduser.php` by hand,
   and today that is the only script on the host. Any other `bin/` script —
   `selftest.php`, `backup.php` — has to be uploaded into the same folder before
   it can run. The `~/repositories/mpc` clone is not a substitute: it has never
   been updated, so its `bin/` and `lib/` are old code.

   ```
   cd ~/office.mpc.so
   php bin/adduser.php --email=you@mpc.so --name="Your Name" --role=admin
   ```

   Staff and admin accounts are created here and only here; the web Instructors
   screen cannot make one, on purpose.
7. **Office subdomain.** cPanel → Domains → create `office.mpc.so` with document
   root `office.mpc.so/admin` (untick "Share document root"), wait for AutoSSL,
   sign in there — and only then add `'office_url' => 'https://office.mpc.so'`
   to `~/mpc-config.php`. **If the office cannot get in afterwards, delete that
   line**; it is the only off switch.
8. **Optional — Google sign-in.** Skipping it is a supported state: the button
   says the feature is not switched on and gives the office phone number. To
   enable it, create a "Web application" OAuth client in Google Cloud Console,
   authorise `https://mpc.so/api/auth/google/callback.php` as a redirect URI,
   and put the id, secret and that same URI in the `google` block of the config.
   The URI must match **character for character** — a mismatch is rejected by
   Google before it reaches this server, so nothing in the MPC log explains it.
   Never commit the client secret: the repo is the deployment.
9. **Schedule the backup** in cPanel → Cron Jobs, once a night. Upload
   `bin/backup.php` into `~/office.mpc.so/bin/` first (step 6) — it is not
   there today, and a cron line pointing at a missing file fails every night in
   a way nobody sees:

   ```
   /usr/local/bin/php /home/USER/office.mpc.so/bin/backup.php --quiet
   ```

   Then **check it actually ran.** A failure writes to stderr and exits non-zero,
   which cPanel emails only if configured to. A backup that never runs looks
   exactly like one that does, until the day you need it. `--email=info@mpc.so`
   attaches a copy so success is visible too, at the cost of mailing student
   data on a schedule; decide that deliberately.
10. **Do a restore drill** before this holds a month of real payments. Restore
    the newest dump into a scratch database and confirm the append-only triggers
    came back — a `mysqldump` restore silently loses triggers if the dump
    omitted them, and an append-only guarantee that evaporates on first recovery
    is not a guarantee.

### Why the email will actually arrive

`mpc.so`'s SPF record authorises this host:

```
v=spf1 +a +mx +ip4:162.213.255.89 +ip4:162.213.255.90 include:spf.web-hosting.com ~all
```

So mail sent as `info@mpc.so` from that server passes authentication. This is
not a given — another domain on the same account authorises nothing, and Gmail
rejected its mail outright with `550-5.7.26 sender is unauthenticated`.

**Keep every From address on `mpc.so`.** Moving `NOTIFY_FROM` to another domain
reintroduces exactly that failure.

## Still needed from MPC

Section 24 of the plan lists what management must confirm. The site runs
without them, but these are the questions a student asks before enrolling:

- Exact program names, durations and start dates
- Entry requirements, minimum age, documents
- Class schedule and teaching language
- Whether students need their own computer, or MPC provides lab access
- Assessment rules and what the certificate requires. **Two of these are now
  decisions the code enforces rather than questions**, and they should be
  confirmed as written rather than discovered by a student: a quiz or lesson is
  closed to anyone whose monthly fees are not paid to the current month, and
  marking is all-or-nothing on multi-answer questions. Both are one line to
  change, in `lib/quiz.php`, with a test naming each.
- Instructor names, titles and credentials, with their consent
- Confirmed office hours and a map link

Fees are answered: monthly, recorded in `database/migrations/002-monthly-fees.sql`.

Two claims to keep honest, both flagged in the plan: **do not promise a job**
without a formal placement agreement, and **do not describe MPC as an official
provider of CCNA or CompTIA certification** unless that authorisation exists.
