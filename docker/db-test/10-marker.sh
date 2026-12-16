#!/bin/bash
# Runs once when the disposable test database server initialises (its storage is tmpfs).
# Stores the persisted, database-level marker that the test guard verifies before any
# destructive operation. The application database never receives this marker.
set -e
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
  -c "ALTER DATABASE \"$POSTGRES_DB\" SET app.test_database_marker = 'enrolment-sync-disposable-test-database'"
