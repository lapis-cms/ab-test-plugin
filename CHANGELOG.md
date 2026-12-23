# Changelog

## 1.1.1 – 2026-12-23

- Remove the Composer advisory exception and test with the patched Tempest 3.x branch.
- Audit dependencies weekly, pin GitHub Actions and verify Packagist updates after each release.

## 1.1.0 – 2026-12-22

- Added MCP tools (`ab_tests_list`, `ab_test_results`, `ab_test_create`, `ab_test_status`) via `Lapis\Events\McpRegistering` with read-only filtering, admin `settings` ability checks, and audit logging. Requires `lapis/cms ^1.3`.

## 1.0.0 – 2026-12-22

Initial release: Cookie-based A/B experiments (`<x-ab>`) with cache bypass while running, `POST /lapis-ab/convert` and `FormSubmitted` conversion tracking, two-proportion z-test significance calculation, and More → A/B Testing editor panel. English and Hungarian texts.
