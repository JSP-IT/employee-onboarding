Employee Onboarding 0.9.0 keeps a newcomer's expiring documents valid with the help of [JSP-IT Business Suite](https://github.com/JSP-IT/jsp-business-suite)'s Document Expiry Tracker: a hygiene passport, an occupational safety card, a work permit or a driving licence is added there from the plan's page, and its status shows on the plan.

## Highlights

- **Documents to keep valid**: with single sign-on and `SUITE_DOCUMENTS_URL`, the supervisor of an onboarding (or an administrator) adds a document of the newcomer to Document Expiry Tracker, in one of its categories, with the newcomer as the holder. When the newcomer has an account, they are the responsible person who gets the reminders. The document links back to the plan.
- **Status on the plan**: the plan's page lists the documents with their expiry date and status (valid, expiring soon, expired, does not expire, archived, renewed), asked at most once a minute for each document. A passed expiry date shows as expired at once. **Remove** takes a document off the plan and leaves it in Document Expiry Tracker.
- **Your own rights, nothing lost**: the calls use the person's own single sign-on token, wait at most 5 seconds and never add a document twice. When Document Expiry Tracker is down or refuses the document, the form keeps what was typed and tells why. Its answers are checked and shown as plain text.
- **Export and import**: the documents are in the plan's personal data, its JSON export and the suite export and import, with their links rewritten when moving to another installation. The example data has an occupational safety card.
- Finnish and English, light and dark theme, screen reader friendly.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.9.0`.

## Upgrading

Replace the application or image; the database migration that adds the documents table runs at start (or with `php artisan migrate`). To turn on the documents, set `SUITE_DOCUMENTS_URL` to the internal address of the suite's Document Expiry Tracker (the suite's `compose.yaml` does this) and use Document Expiry Tracker 0.8.0 or later. Without the setting, or without single sign-on, nothing changes. People signed in with a password are asked to sign in again with single sign-on before adding a document.

## Downloads

`employee-onboarding-v0.9.0.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
