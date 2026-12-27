# Changelog

## 0.1.1 — 4 August 2026

- Fixed a webtrees 2.2.6 compatibility error caused by calling `subDays()` on the webtrees `Timestamp` class.
- Changed the recent-date calculation to use PHP's UTC `DateTimeImmutable` and `DateInterval`.

## 0.1.0 — 4 August 2026

- Initial test release.
- Added manager-only recent changes block.
- Added readable change summaries.
- Added record, user, timestamp and status display.
- Added client-side search and status filters.
- Added links to the full Changes log and Pending changes.
- Added configurable date range, row limit, statuses and own-change visibility.
