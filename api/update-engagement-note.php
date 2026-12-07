<?php
// api/update-engagement-note.php
// Edits the text of one entry in an engagement's Notes & Meetings log.
// POST JSON: { note_id, note_text }
//
// Only the words change. The type, the author, the date it was logged, who can see it and a
// planning meeting's independence snapshot (what was confirmed at that meeting) all stay as
// they were. If the column exists (includes/migrate_add_note_edited_at.php) the entry also
// records when it was last edited, so the log can show "edited".
// Only the author (or an admin) may edit an entry; notes with no recorded author are open to all.
require_once '../path.php';
require_once '../includes/functions.php';
requireApiAuth();

header('Content-Type: application/json');

$data = json_decode(file_get_contents('php://input'), true);
$noteId = is_array($data) ? (int) ($data['note_id'] ?? 0) : 0;
$noteText = is_array($data) ? trim((string) ($data['note_text'] ?? '')) : '';
if ($noteId <= 0 || $noteText === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A note needs some text']);
    exit;
}
if (mb_strlen($noteText) > 20000) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'That note is too long (20,000 characters max)']);
    exit;
}

try {
    $stmt = $conn->prepare('SELECT engagement_idno, author_user_id FROM engagement_notes WHERE note_id = ?');
    $stmt->bind_param('i', $noteId);
    $stmt->execute();
    $note = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$note) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Note not found']);
        exit;
    }

    $isAdmin = in_array($_SESSION['role'] ?? '', ['admin', 'super_admin'], true);
    $author = $note['author_user_id'];
    if (!$isAdmin && $author !== null && (int) $author !== (int) ($_SESSION['user_id'] ?? 0)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You can only edit your own notes']);
        exit;
    }

    $hasEdited = $conn->query("SHOW COLUMNS FROM engagement_notes LIKE 'edited_at'")->num_rows > 0;
    if ($hasEdited) {
        $stmt = $conn->prepare('UPDATE engagement_notes SET note_text = ?, edited_at = NOW() WHERE note_id = ?');
    } else {
        $stmt = $conn->prepare('UPDATE engagement_notes SET note_text = ? WHERE note_id = ?');
    }
    $stmt->bind_param('si', $noteText, $noteId);
    $stmt->execute();
    $stmt->close();

    logActivity($conn, 'note_updated', 'engagement', $note['engagement_idno'], 'Edited a note on ' . $note['engagement_idno']);
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('update-engagement-note: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not save the note']);
}
