Employee Onboarding 0.9.1 updates libraries that have known vulnerabilities. There are no visible changes. **Update soon**, above all if the application can be reached from the internet.

## Security

- **Symfony 7.4.27** fixes several vulnerabilities in handling requests, sessions, routes and email, some of them rated high, among them CVE-2026-149603, CVE-2026-149604, CVE-2026-149605, CVE-2026-149606, CVE-2026-149617, CVE-2026-149628 and CVE-2026-151726.
- **Guzzle 8.8.1** fixes a vulnerability rated high (a request header used as the HTTP proxy on some application servers) and **league/commonmark 2.11.4** one rated medium (GHSA-3jp3-hwvj-8g).
- **Laravel 13.48.0.**

It has not been assessed which of these can be exploited in this application; many concern features that it may not use.

## Upgrading

Replace the application or image. There is no database migration and no new setting. The JSP-IT Business Suite uses the image tag `:0.9`, so `docker compose pull` there brings this version.

## Downloads

`employee-onboarding-v0.9.1.tar.gz` and `.zip` contain the application with its PHP dependencies and built assets (PHP 8.4 or 8.5 required). Check them against `SHA256SUMS`. Container images for `linux/amd64` and `linux/arm64`: `ghcr.io/jsp-it/employee-onboarding:0.9.1` (or `:0.9`).

See the [changelog](https://github.com/JSP-IT/employee-onboarding/blob/main/CHANGELOG.md) for details.
