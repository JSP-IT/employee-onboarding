Employee Onboarding 0.2.1 makes single sign-on smoother in [JSP Business Suite](https://github.com/JSP-IT/jsp-business-suite): a person already signed in to the suite opens Employee Onboarding without a click.

## Highlights

- **Straight to single sign-on**: with single sign-on on and password sign-in off (`AUTH_LOCAL_LOGIN=false`), the sign-in page goes straight to the provider and returns to the page the person wanted, for example from a bookmark.
- **The sign-in page stays when it has something to say**: it is shown with its button when it has a message, after signing out (with a "You have been signed out." notice, now also when signing out ended the session at the provider) and if it sent the browser to single sign-on less than a minute ago, so it cannot loop.
- **Container images** for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.2.1`.

## Upgrading

Replace the application or image; there are no database changes and no new settings. With password sign-in on, or without single sign-on, nothing changes.

## Downloads

`employee-onboarding-v0.2.1.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`.

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
