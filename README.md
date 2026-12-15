# Enrolment Sync

## Overview

Enrolment Sync is a tool for synchronizing student enrolment records exported from a Student Information System (SIS) into a PostgreSQL database.

The application provides a web interface, a command-line interface and an HTTP API, all consuming a shared import core to ensure consistent behavior across entry points.

The import process follows five stages:

**Upload → Parse → Validate → Diff Preview → Apply**

## Objectives

- Provide deterministic and consistent import behavior.
- Maintain data integrity when processing invalid, duplicate, conflicting or outdated records.
- Allow users to preview changes before applying them.
- Ensure imports are idempotent and safe under concurrent execution.
- Process large CSV files within the specified PHP memory constraints.
- Maintain a simple, testable and extensible codebase.

## Technology Stack

| Component | Technology |
|---|---|
| Backend | PHP 8.4 |
| Database | PostgreSQL 16 |
| Frontend | React, TypeScript, Vite |
| Runtime environment | Docker Compose |
| Frontend tooling | Node.js 22 |

## Development Approach

Development follows an incremental, test-driven approach, with an emphasis on explicit requirements, independently verifiable acceptance criteria and small, reviewable changes.

The implementation prioritizes correctness, data integrity and maintainability over unnecessary architectural complexity.

## Project Status

Currently in the requirements analysis and design phase.

Setup instructions, architecture documentation, usage examples and verification results will be updated as implementation progresses.
