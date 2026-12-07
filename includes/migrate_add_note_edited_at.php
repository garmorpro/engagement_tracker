<?php
/**
 * One-time migration: engagement_notes.edited_at (DATETIME, NULL) — when a note's text was
 * last edited (see api/update-engagement-note.php). The log shows "edited" next to those.
 * Editing works without it; this only adds the "edited" marker.
 *
 * Safe to run more than once. CLI only.
 *   php includes/migrate_add_note_edited_at.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

$basePath = dirname(__DIR__);
require_once $basePath . '/path.php';
require_once $basePath . '/includes/functions.php';

$col = $conn->query("SHOW COLUMNS FROM `engagement_notes` LIKE 'edited_at'");
if ($col && $col->num_rows > 0) {
    echo "engagement_notes.edited_at already exists, skipping.\n";
    exit(0);
}
if (!$conn->query("ALTER TABLE `engagement_notes` ADD COLUMN `edited_at` DATETIME NULL")) {
    fwrite(STDERR, "Failed to add engagement_notes.edited_at: " . $conn->error . PHP_EOL);
    exit(1);
}
echo "Added engagement_notes.edited_at.\n";
