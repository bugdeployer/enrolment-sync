# Requirements

## Overview

We need to build a tool that synchronizes enrolment records from an external Student Information System (SIS) into our database using CSV exports.

There should be three ways to interact with the system: a web interface, a CLI and an HTTP API. Since all three perform the same operations, they should share the same import logic rather than having separate implementations.

The general flow is:

Upload -> Parse -> Validate -> Preview -> Apply

## Reading the CSV

Each row represents an enrolment and contains the following fields:

- email
- first_name
- last_name
- course_code
- role
- starts_at
- ends_at
- status
- source_updated_at

While inspecting the sample CSV, I noticed that it contains an additional notes column that is not mentioned in the requirements.

Since the files can come from different exporting systems, we should read columns by their headers rather than relying on their positions. Additional columns that are not relevant to the import can be ignored.

We should also account for common CSV formatting differences such as quoted values, commas within fields, different line endings and UTF-8 BOM.

Keep track of the original data row number throughout the import so users can identify problematic records. Row numbering starts at 1, excluding the header.

A structurally invalid file should not be treated as a valid enrolment snapshot.

## Normalising the data

### Email

The sample contains both user15@example.com and USER15@EXAMPLE.COM.

Since email addresses identify people in the system, these should be treated as the same person. We should trim surrounding whitespace and convert email addresses to lowercase before validation, comparison and persistence.

However, normalisation should not be used to guess or repair invalid data.

For example, the sample also contains john@example.com@example.com. We cannot determine what the intended email address was, so this record should be rejected.

### Names

Names should be cleaned before saving them to the database.

At a minimum, we should remove unnecessary surrounding whitespace and account for inconsistent spacing.

We should avoid aggressively modifying names since legitimate names may contain apostrophes, hyphens, accents and different capitalisation conventions. The sample contains the surname O'Brien, which should remain intact.

The exact name normalisation policy needs to be documented.

### Dates

All incoming timestamps represent local time in Pacific/Auckland and do not contain timezone offsets.

They need to be interpreted using the institution's timezone and converted to UTC for storage and comparison.

We should validate dates rather than allowing the date parser to silently correct invalid values.

Daylight saving time also needs to be considered since some local timestamps may be ambiguous or may not exist.

## Validating records

Before a record can participate in the import, verify that:

- All required fields are present and contain valid values.
- The email address is valid.
- The role is student, teacher or assistant.
- The status is active or suspended.
- All timestamps are valid.
- The enrolment does not end before it starts.

An enrolment with a suspended status is still a valid enrolment and should not be rejected for being suspended.

Invalid records should be skipped and reported with their row numbers and reasons.

Validation must happen before duplicate detection and role conflict detection. A record that fails validation should not influence the classification of other valid records.

Where a record has multiple validation problems, we need a consistent way of choosing the primary reason for the CLI while retaining enough information for the user to correct the record.

## Handling duplicates

A duplicate is a record with the same normalised email, course code and role as an earlier valid record in the same file.

The first valid occurrence wins.

Subsequent occurrences should be skipped with the duplicate_in_file reason.

If a subsequent occurrence has an older source_updated_at value than the first occurrence, it should instead be skipped with the stale_source reason.

A later record containing newer information does not automatically replace the first occurrence. This is different from the stale data protection rule used when comparing incoming records against existing database records.

## Handling role conflicts

The sample contains two records with the same email after normalisation. Both belong to ENG120, but one has the assistant role and the other has the teacher role.

These are not ordinary duplicates since their roles differ.

All valid records sharing the same email and course but containing different roles should be classified as conflicts with the role_conflict_in_file reason.

Neither conflicting record should be applied or allowed to modify the associated person's information.

One implication of this rule is that we cannot assume an earlier record is safe to import until we have considered the rest of the file. A conflicting record could appear near the end of a large CSV.

The complete set of relevant records needs to be considered before applying changes.

## Synchronizing with the database

The CSV represents the intended state of enrolments in the source system.

After a successful import, the database should reflect that state while respecting validation, conflict detection and stale data protection.

For each eligible incoming record, determine whether the corresponding enrolment needs to be created, updated or left unchanged.

If the incoming source_updated_at is older than the stored value, preserve the existing record.

Importing the same file twice should not create duplicates or perform unnecessary updates. The second import should leave the persisted enrolment state unchanged.

The instructions do not fully explain how to handle existing enrolments that are missing from the file or whose corresponding incoming records are invalid or conflicting.

We need to resolve this before implementing reconciliation, since treating an incomplete or outdated file as the source of truth could cause unintended data loss.

## Previewing an import

Before applying an import, the user should be able to see what will happen to each record.

Every input row should be classified as one of the following:

- create
- update
- unchanged
- skip
- conflict

Each classification should have a reason.

The preview should make it clear which records will be affected and why. If reconciliation involves removing or otherwise modifying existing enrolments that are not represented by an incoming row, those changes should also be visible.

No enrolment changes should be applied during preview.

A CLI dry run must not modify the database.

We also need to consider what happens if the database or uploaded file changes between preview and apply. The application should not silently apply changes that are materially different from what the user reviewed.

## Applying an import

Applying an import should use the same business rules used to produce the preview.

The operation should maintain database integrity even if something goes wrong during persistence.

If a database error occurs midway through applying an import, the application should not leave partially applied enrolment changes.

Invalid and conflicting input records should be reported and excluded from application.

Multiple imports may run at the same time. We need to ensure they do not overwrite newer information, introduce duplicates or leave the database in an inconsistent state.

Concurrency protection should cover the complete reconciliation operation, not just individual database writes.

## Web interface

The interface does not need to be visually complicated. Its purpose is to allow users to:

- Upload a CSV file.
- Preview the proposed changes.
- Filter records by their classification.
- Understand why records were skipped or marked as conflicts.
- Apply the import.
- Review the import outcome.
- Download rejects.csv containing records that need correction.

The interface should remain usable when handling large files. We should not assume that displaying or transferring hundreds of thousands of records at once is practical.

The rejected records should contain enough information for users to identify and correct the original data.

Downloaded CSV files should also be safe to open in common spreadsheet applications.

## CLI

The following commands must be supported:

    php bin/sync create-schema

    php bin/sync import --file <csv> [--dry-run] [--format=json|text]

The CLI should handle invalid arguments, missing files and other execution errors gracefully.

When JSON output is requested, the response must follow the exact format specified in the challenge:

    {"rows":[{"line":1,"action":"create","reason":"ok"}]}

The supported reason codes are:

- ok
- invalid_email
- missing_field
- bad_date
- ends_before_start
- role_conflict_in_file
- stale_source
- duplicate_in_file

The JSON output should contain one classification per input row in the original row order.

Diagnostic messages and progress information must not interfere with the JSON output.

The challenge does not provide reason codes for every possible validation failure, particularly invalid roles and statuses. This needs to be resolved without breaking the required output contract.

## HTTP API

The HTTP API should expose the operations needed by the web interface.

It should provide access to the same import logic used by the CLI, including preview, application, import results and rejected records.

Business rules should not be duplicated inside HTTP handlers or frontend components.

Large preview results should be accessible in a way that does not require loading the entire result set into application or browser memory.

## Performance

The application must be able to process a CSV containing 200,000 records with PHP memory_limit set to 128M.

Reading the CSV incrementally is only part of the problem.

We also need to consider memory consumption during:

- Validation and normalisation.
- Duplicate detection.
- Role conflict detection.
- Database comparisons.
- Preview generation.
- Applying changes.
- JSON serialization.
- Rejected record exports.

Avoid keeping unnecessary copies of the complete dataset in memory.

We should also avoid making unnecessary database queries for every individual record.

Performance should be verified using a generated dataset containing at least 200,000 records under the actual PHP memory restriction.

## Development environment

Use the provided Docker Compose configuration as the starting point.

The backend will use PHP 8.4 with PostgreSQL 16. The frontend will use React, TypeScript and Vite with Node.js 22.

Development, dependency installation and testing should be executable inside Docker without requiring the individual runtimes to be installed on the host machine.

Database connection settings should be configurable and should not be hard-coded into the application.

Automated database tests should use a separate test database to avoid modifying development data.

The application must start using:

    docker compose up

Follow the coding conventions and implementation requirements provided in the original brief and starter repository.

## Error handling

The application should handle the following situations gracefully:

- Missing or unreadable files.
- Missing required CSV headers.
- Malformed CSV contents.
- Invalid field values.
- Database connection or persistence failures.
- Concurrent imports.
- Invalid CLI arguments.
- Invalid or outdated preview requests.

Errors should provide useful information without exposing sensitive configuration or unnecessary internal details.

A failed or structurally invalid import should not cause unintended changes to existing enrolments.

## Testing

I want to establish the expected behaviour through acceptance tests before implementing the main import logic.

The provided sample CSV should produce the following results against an empty database:

- 36 total records.
- 32 creates.
- 2 skipped records.
- 2 conflicting records.

Specifically:

- Row 5: skip, invalid_email.
- Row 10: skip, missing_field.
- Row 15: conflict, role_conflict_in_file.
- Row 16: conflict, role_conflict_in_file.

Additional test fixtures are needed because the provided sample does not cover every business rule.

Important scenarios to verify include:

- Normalisation of email addresses.
- Preservation of legitimate names.
- Missing fields and invalid values.
- Invalid timestamps and date ranges.
- Duplicate records with older and newer timestamps.
- Role conflicts appearing at different positions in a file.
- Invalid records being excluded from duplicate and conflict detection.
- Protection of newer database records.
- Repeated imports producing no additional changes.
- Dry runs leaving the database unchanged.
- Transaction rollback when persistence fails.
- Concurrent imports.
- Changes to the database between preview and apply.
- The exact CLI JSON output.
- Processing 200,000 records within the PHP memory limit.

Tests should verify observable behaviour rather than internal implementation details.

Database-specific behaviour should be tested against PostgreSQL rather than relying entirely on mocks.

Every identified bug should have a regression test that reproduces the problem before the fix is applied.

## Open questions

The following need to be resolved and documented in DECISIONS.md before implementing the affected behaviour:

- Should existing enrolments missing from the source file be deleted, suspended or retained?
- How do we determine whether a file represents a complete snapshot?
- How do we prevent an older snapshot from removing newer enrolments?
- Should an empty file be allowed to remove existing enrolments?
- What happens to existing enrolments whose incoming records are invalid or conflicting?
- Is an enrolment uniquely identified by email and course, or email, course and role?
- How should a role change between separate imports be handled?
- What happens when the same email has different names across multiple courses?
- What level of name normalisation should be performed?
- What happens when incoming and stored timestamps are equal but their values differ?
- How should overlapping duplicate and role conflict rules be classified?
- Which validation reason takes precedence when a record has multiple problems?
- Which reason codes should be used for invalid roles and statuses?
- How should ambiguous or nonexistent local timestamps be handled?
- Are temporary database staging operations allowed during a dry run?
- How do we ensure the applied changes match the reviewed preview?

These should be deliberate decisions rather than assumptions made during implementation.

## Optional MCP server

Once the mandatory functionality is implemented and verified, consider exposing the shared import logic through an MCP server using stdio.

The server should expose preview_import and apply_import tools.

The apply operation must require a valid preview token issued for the same file. It should not allow an agent to bypass the preview requirement.

## Deliverables

- Working application using the provided technology stack.
- Git repository with meaningful development history.
- README.md with setup, configuration, UI, CLI and testing instructions.
- DECISIONS.md explaining ambiguities and how they were resolved.
- AI_USAGE.md describing actual AI assistance and corrections.
- Automated tests covering important business behaviour and data integrity requirements.