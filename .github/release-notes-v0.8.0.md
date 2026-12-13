Employee Onboarding 0.8.0 tells people in the bell of [JSP-IT Business Suite](https://github.com/JSP-IT/jsp-business-suite) about the onboarding tasks that need them, and shows the suite's bell and the administrators' messages in its own header, so that nobody needs to switch to the dashboard to see what needs attention.

## Highlights

- **Onboarding notifications in the suite's bell** `GET /api/suite/notifications?since=`: a task given to the person by name by someone else (for example IT support's laptop task), an open task of theirs that is due within the "due soon" days or late, a task marked done by someone else that waits for their confirmation, and a new onboarding where they are the new employee or the supervisor. Only from what the plans already hold, only what the person may see, never from archived plans. Five kinds, each of which can be turned off in the dashboard; Finnish and English.
- **Suite bar**: with single sign-on and `SUITE_URL`, the header shows the suite's bell with the number of unread notifications from all the suite's apps next to the link back to the dashboard, and the suite administrators' messages as banners under the header, with **Read more** and **Dismiss**. It loads after the page has appeared, waits for the dashboard at most 3 seconds and refreshes the count every five minutes; when the dashboard is down or slow, the page is as before. Light and dark theme, screen reader friendly.
- **The person's own token**: the server asks the dashboard with the person's single sign-on token, kept in the encrypted server-side session and never sent to the browser. The dashboard's answer is checked and its texts are shown as plain text.
- **Errors of the suite endpoints** now carry a stable code as well: `{"error": "...", "message": "..."}` (JSP-IT interoperability standard).
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.8.0`.

## Upgrading

Replace the application or image; there is no database migration. The new setting `SUITE_INTERNAL_URL` is optional: it is the dashboard's address for calls from the server (the suite's Compose file sets it), and without it `SUITE_URL` is used. Without single sign-on or `SUITE_URL` there is no bell and nothing changes. People signed in with a password see no bell.

## Downloads

`employee-onboarding-v0.8.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
