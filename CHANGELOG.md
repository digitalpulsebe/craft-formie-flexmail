# Release Notes for Flexmail for Formie

## 3.0.0 - 2026-12-09

### Changed
- Formie 4 support. Requires Formie 4.0 or later; Formie 3 users should stay on 2.x.
- The integration now uses Formie 4's integration API (`fetchConfig()`, `executePayload()`, `defineClient()`), and its form settings use Formie's built-in list and field mapping UI. Check the Flexmail integration settings of your existing forms after upgrading.
- API credentials are marked as sensitive settings.

## 2.2.0 - 2026-02-05

### Fixed
- fix: case sensitive email comparison (thanks @robbeman)

## 2.1.1 - 2024-12-4

### Fixed
- fixed error on empty custom_fields array when sending opt-in submissions

## 2.1.0 - 2024-12-03

### Added
- opt-in forms as destination

## 2.0.0 - 2024-03-06

### Added
- Craft 5 support

## 1.1.1 - 2024-12-4

### Fixed
- fixed error on empty custom_fields array when sending opt-in submissions

## 1.1.0 - 2024-12-03

### Added
- opt-in forms as destination

## 1.0.3 - 2024-02-06

### Added
- opt-in field in form settings

## 1.0.2 - 2023-12-14

### Fixed
- avoid send custom_fields when there are no mapped

## 1.0.1 - 2023-09-14

### Added
- screenshot

## 1.0.0 - 2023-09-14
- Initial release
