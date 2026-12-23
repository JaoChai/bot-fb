<?php

namespace Tests\Support;

use Error;

/**
 * Thrown by SafeTestConnectionFactory when a test attempts to open a real PDO
 * connection to a non-SQLite database outside 127.0.0.1 / localhost / ::1.
 *
 * Extends Error (not Exception) intentionally so Laravel's Connection::runQueryCallback()
 * catch (Exception $e) does not wrap it in a QueryException that appends the
 * connection's host, port, and database name to the final error message.
 */
final class UnsafeTestDatabaseError extends Error {}
