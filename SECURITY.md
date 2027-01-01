# Security policy

## Reporting a vulnerability

Please **do not open a public issue** for security problems. Report them privately through GitHub's
[private vulnerability reporting](https://github.com/JSP-IT/employee-onboarding/security/advisories/new) for this
repository. Include the affected version, a description and, if possible, steps to reproduce. Do not include real
employee information.

We aim to acknowledge reports within 5 business days and will agree on a fix and disclosure timeline with you.

## Supported versions

| Version | Supported |
| --- | --- |
| 0.9.x | Yes |
| < 0.9 | No |

## Scope

Of particular interest: authentication or authorization bypass (including role escalation, an employee reading
another employee's plan, a supervisor reading or changing plans they do not supervise, or completing and
confirming tasks on someone else's behalf), session fixation or theft, cross-site request forgery, cross-site
scripting (including through plan, template, task or note text), SQL injection, personal data that remains after
a user or plan is deleted, information disclosure (for example in exports, reports, error messages or logs), and
denial of service through a single request.

## How the application protects employee data

- **Authentication:** every page except sign-in, first-run setup, the health check and static assets requires a
  signed-in user. Passwords are hashed with bcrypt and must be at least 10 characters. After five failed sign-ins
  the account is locked for 15 minutes; sign-in is limited to 5 attempts per minute per account and IP address and
  20 per IP address, and first-run setup to 5 per minute. Single sign-on is limited to 300 requests per minute per IP
  address, two for each sign-in. The response does not reveal whether an account exists.
  First-run setup is available only while there are no users.
- **Single sign-on (optional):** the authorization code flow with PKCE (`S256`), `state` and `nonce`, with the
  pending sign-in in a short-lived, encrypted, `HttpOnly`, `SameSite=Lax` cookie; each state works once. ID tokens
  are checked for their signature (keys from the provider's `jwks_uri`), issuer, audience, expiry and nonce. People
  are linked to users by the provider's subject, or by an email address only when the provider has verified it.
  Users created by single sign-on have no password. `GET /api/suite/summary`, `GET /api/suite/feed`,
  `GET /api/suite/agenda`, `GET /api/suite/notifications`, `/api/suite/demo`, `GET /api/suite/tasks/targets`,
  `POST /api/suite/tasks`, `GET /api/suite/tasks`, `GET /api/suite/export` and `/api/suite/import` accept only
  signed access tokens of the provider whose audience includes the application's client, and count or list only
  what the person may see; the notifications are only the person's own tasks, confirmations and onboardings. Only administrators can add or remove the example data; its people have no
  password, no single sign-on subject and an `.invalid` address, and are never linked to a person who signs in.
  Tasks sent by another app are added only to plans that the person may change on the plan's page, with the
  person's own permissions. Their fields are checked for type and length; the link to the source must be an
  absolute `http` or `https` address and opens in a new tab without a referrer, and every text is shown escaped.
- **Booking from Office Booking (optional, `SUITE_BOOKING_URL`):** the person's access and refresh tokens from
  single sign-on are kept only in the server-side session, which is stored encrypted, never in the browser, a cookie
  or the logs, and are discarded at sign-out. An access token that expires within 30 seconds is refreshed with the
  client's credentials, one refresh at a time per session. The calls go from the server with the person's own token
  (so Office Booking applies their own rights), wait at most 5 seconds and do not follow redirects. Office Booking's
  answers are not trusted: their contract, app, types and lengths are checked, every text is shown escaped, and only
  `http` and `https` links are kept, which open in a new tab without a referrer. Only the plan's supervisor and
  administrators can book or cancel, and only for an onboarding in progress.
- **Documents in Document Expiry Tracker (optional, `SUITE_DOCUMENTS_URL`):** the calls go from the server with the
  person's own token (kept as above), wait at most 5 seconds and do not follow redirects. The answers are checked in
  the same way, and only `http` and `https` links are kept. Only the plan's supervisor and administrators can add or
  remove documents, and only while the plan is not archived; the status is asked only for them, at most once a
  minute for each document. The form's random key makes adding idempotent.
- **New employees from Staff Manager (optional, `SUITE_NEWCOMERS_URL`):** the call goes from the server with the
  person's own token (kept as above), waits at most 5 seconds and does not follow redirects, and the answer is checked in
  the same way. Only supervisors and administrators can ask. The form for a plan carries the reference to the person
  encrypted and bound to the user, so nobody can take a person whom Staff Manager did not show to them. The database
  allows one plan for each person.
- **Suite bar (optional, `SUITE_URL` with single sign-on):** the server asks the suite dashboard for the bell and
  the administrators' messages with the person's own access token (kept as above), waits at most 3 seconds and does
  not follow redirects. The dashboard's answer is checked (types, lengths, `http` and `https` links only, the
  panel's address under `SUITE_URL`), and the page's script shows its texts as plain text. A dismissal is a `POST`
  with the CSRF token.
- **Moving to another suite installation:** only administrators can export all data or import it. The export
  contains no passwords, sessions, single sign-on subjects or example data. The import works only while the
  application has no templates or plans of its own, checks the whole document before writing anything, writes
  everything in one transaction, and creates the people who are not there yet without a password and with the
  `employee` role: they get their role from their first single sign-on.
- **Sessions:** stored in the database, encrypted, `HttpOnly`, `SameSite=Strict` cookies (`Secure` with
  `SESSION_SECURE_COOKIE=true`), expiring after `SESSION_LIFETIME` minutes of inactivity. The session is
  regenerated at sign-in. Deactivating or deleting a user ends their sessions; changing a password signs the user
  out on their other devices.
- **Sign-out at the provider:** `POST /auth/oidc/backchannel-logout` ends sessions that came from single sign-on. Only
  the provider's signed logout token for the application's client is accepted, never an ID token or an access token. It
  can end sessions but not read or start any, and password sessions are never touched.
- **Authorization:** roles (employee, supervisor, administrator) are checked on the server with policies and gates
  for every page and action. Employees see only their own plan and the tasks assigned to them; supervisors see
  only the plans they supervise. Only the employee confirms their own tasks. Archived plans are read-only. There is
  always at least one active administrator.
- **Personal data:** the data model contains only what onboarding needs; administrators can export and delete a
  person's data, users can export their own, and archived plans are deleted after the retention period. See
  "Privacy considerations" in the [README](README.md#privacy-considerations).
- **CSRF:** every form carries a CSRF token, and cookies are `SameSite=Strict`.
- **Input validation:** every field is validated on the server (dates, numbers, lengths, enums, foreign keys).
  Links to material must be `http` or `https` addresses and open with `rel="noopener noreferrer"`.
- **Output:** pages escape all user text. The PDF report escapes text for the PDF format and uses only the
  standard fonts.
- **Headers:** a strict Content Security Policy (`default-src 'self'`, no inline scripts or styles, no third-party
  sources, `frame-ancestors 'none'`), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`,
  `Referrer-Policy: same-origin`, a restrictive `Permissions-Policy`, `Strict-Transport-Security` over HTTPS, and
  `Cache-Control: no-store` for signed-in pages, reports and exports.
- **Secrets:** the application key is an environment variable (in Docker, the generated key is kept in
  `/data/app_key` with mode 600).
- **Logs:** production runs with `APP_DEBUG=false`, so errors show a generic page; plan contents are not logged.
- **Container:** the image runs as the unprivileged `www-data` user, the application code is read-only for it, and
  only `/data`, `storage` and `bootstrap/cache` are writable.
- **No external services:** no email, CDNs, web fonts, analytics or telemetry; the only outgoing connections go
  to the single sign-on provider and the suite apps you configure.

## Running it safely

- Serve the application over HTTPS (for example behind a reverse proxy), set `SESSION_SECURE_COOKIE=true` and
  `TRUSTED_PROXIES` to the proxy's address, and keep `APP_DEBUG=false`.
- Keep the application key and the database backups private; backups contain personal data.
- Keep the scheduler running so that archived plans are deleted after the retention period.
- Update to new releases; Dependabot keeps the dependencies current.
