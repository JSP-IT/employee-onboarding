Employee Onboarding 0.7.0 lets a supervisor book a desk or room for a newcomer's first days from the [JSP-IT Business Suite](https://github.com/JSP-IT/jsp-business-suite)'s Office Booking, right on the plan's page, and tells Meeting Minutes how the tasks it sent are doing.

## Highlights

- **Workspace for the first days**: on the page of an onboarding in progress, the plan's supervisor (or an administrator) chooses a desk or a room, the first day and 1 to 5 working days, sees what is free on every one of those days in Office Booking, and books it with one click: one booking per day, with a link back to the plan. The section lists the bookings with links to Office Booking and a Cancel button. Employees and other supervisors never see it.
- **Your own rights**: the bookings are made from the server with the signed-in person's own single sign-on access token, so Office Booking applies its own rules and that person's rights, and the bookings are theirs there. The tokens stay in the encrypted server-side session, are refreshed shortly before they expire and are discarded at sign-out; a person who signed in with a password is asked to sign in again with single sign-on.
- **Nothing is lost**: when some days fail, the booked days are kept and the page tells which days failed and why, in Finnish or English, with Try again. Every day's booking has its own idempotency key, so trying again never books twice.
- **Task status** `GET /api/suite/tasks?ids=…`: Meeting Minutes asks whether the tasks it sent into onboarding plans are open, done (finished, and confirmed when the task asks for it) or cancelled (the onboarding was archived first).
- **Moving installations**: the bookings move with the suite export and import, and their links follow the suite to its new addresses.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.7.0`.

## Upgrading

Replace the application or image; the database migration that adds the bookings table runs at start (or with `php artisan migrate`). To turn on the booking, set `SUITE_BOOKING_URL` to the internal address of the suite's Office Booking (the suite's `compose.yaml` does this) and use a version of Office Booking that offers the booking endpoints. Without the setting, or without single sign-on, nothing changes. People who are signed in when you upgrade sign in again once before their first booking.

## Downloads

`employee-onboarding-v0.7.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
