# Changelog

## 1.5.0 (2026-12-29)

### Changed

- Requires `perfbase/php-sdk` `^1.11`. Its default flags no longer record the list of running programs (`TrackProcessList`); the description of the server is now a flag of its own, `TrackHost`, which is on by default.

### Added

- Buffered sending. Set `sendingMode` (or `perfbase.sendingMode`) to `database` or `file`, and run `php spark perfbase:sync` from cron to send traces in bulk. `sync`, the default, works as before.
- `php spark perfbase:sync [--dry-run]` and `php spark perfbase:clear [--force]`.
- `php spark perfbase:show [--run "..."]` prints what a trace holds without sending it.
- A migration for the `perfbase_traces` table (`database` mode).
