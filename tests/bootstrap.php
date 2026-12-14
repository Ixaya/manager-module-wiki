<?php

// The module's suite runs inside a consumer project: it needs that project's
// booted framework and its test database.
$project_root = getenv('MGR_PROJECT_ROOT');
if (!is_string($project_root) || $project_root === '') {
	fwrite(STDERR, "MGR_PROJECT_ROOT must point at the Manager project that has this module installed.\n");
	exit(1);
}

require_once rtrim($project_root, '/') . '/tests/Bootstrap.php';
require_once __DIR__ . '/support/WikiTestCase.php';
