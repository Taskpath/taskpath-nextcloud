# Changelog

## 0.12.0

### Added
- Rows in a spreadsheet: a Taskpath job can add a row to a spreadsheet in a folder here (.xlsx, .ods or .csv). Pick the file on the Taskpath page. Each row is added as the person who approved it, placed by the names in the first row and written as text, and never while the file is open for editing. Undo clears the row again while nobody has changed it. A workbook with macros, pivot tables or links to other data is refused, when picked and when written to, because it couldn't be saved as it was.

## 0.11.4

### Fixed
- Undo removes the empty folders its filing made.
- A small archive shows the rules Taskpath starts with, not an empty list.
