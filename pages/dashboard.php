<?php
require_once '../auth/session_check.php';
require_once '../path.php';
require_once '../includes/functions.php';

// Get all engagements data
$allEngagements = getAllEngagements($conn);

// Get all timelines
$allTimelineData = getAllTimelineData($conn);
$timelineLookup = [];
foreach ($allTimelineData as $row) {
    $timelineLookup[$row['engagement_idno']] = $row;
}

// Get all team rows, grouped by engagement — used to flag engagements that
// still need a team and/or DOL assigned (see getSetupInfo() below), same
// "fetch everything once, look it up per engagement" pattern as the
// timeline lookup above.
$checklistLookup = getAllChecklistData($conn); // PCI checklist progress: eng_idno => [step => completed_at]
$allTeamData = getAllTeamData($conn);
$teamLookup = [];
foreach ($allTeamData as $row) {
    $teamLookup[$row['engagement_idno']][] = $row;
}

// There is no Archived view any more: "Archive" exports a PDF synopsis folder and
// then removes the engagement (api/export-engagement.php + delete-engagement.php).
// Any row still marked 'archived' from before that is kept out of every list
// until it's removed (includes/export_archived_engagements.php --remove).
$engagements = array_filter($allEngagements, fn($e) => $e['eng_status'] !== 'archived');
$activeCount = count($engagements);

// Existing client names (engagements.eng_client), for the autocomplete on the Client fields.
$clientNames = [];
foreach ($allEngagements as $e) {
    $c = trim((string) ($e['eng_client'] ?? ''));
    if ($c !== '') $clientNames[strtolower($c)] = $c;
}
$clientNames = array_values($clientNames);
sort($clientNames, SORT_NATURAL | SORT_FLAG_CASE);

$statusMeta = [
    'in-review'   => ['label' => 'In Review',   'var' => '--ink-soft'],
    'in-progress' => ['label' => 'In Progress', 'var' => '--ink'],
    'planning'    => ['label' => 'Planning',    'var' => '--caution'],
    'complete'    => ['label' => 'Complete',    'var' => '--good'],
];
// Per Garrett: In Review surfaces first since it's the most time-sensitive
// (client's waiting on us to finish reviewing, not the other way around),
// then In Progress, then Planning, then Complete — same order drives the
// distribution card above (also keyed off $sectionOrder) and the drawer's
// status-change popover (keyed off $statusMeta, which now matches).
$sectionOrder = ['in-review', 'in-progress', 'planning', 'complete'];

// Status mix for the active-portfolio distribution card — only statuses that
// actually have an active engagement show up, in $sectionOrder's order, so a
// new status (or the first "Complete" engagement) appears on its own with no
// code change needed.
$statusCounts = [];
foreach ($sectionOrder as $status) {
    $count = count(array_filter($engagements, fn($e) => $e['eng_status'] === $status));
    if ($count > 0) {
        $statusCounts[$status] = $count;
    }
}

// Due date state for an engagement: [dateObj|null, 'overdue'|'soon'|'ok'|'archive_ready'|'none']
function getDueInfo($engIdno, $timelineLookup, $eng = null, $checklistLookup = []) {
    // PCI-only engagements are tracked on the checklist, not the timeline: no
    // dates to be late against, but once the final ROC is delivered there's
    // nothing left but to archive it.
    // The ROC delivery date stands in for the final-report date, and the final
    // ROC being delivered stands in for "final report done".
    if ($eng !== null && pciChecklistMode($eng) === 'only') {
        if (isset(($checklistLookup[$engIdno] ?? [])[PCI_CHECKLIST_FINAL_STEP])) {
            return [null, 'archive_ready'];
        }
        if (empty($eng['eng_roc_delivery_date'])) {
            return [null, 'none'];
        }
        $due = new DateTime($eng['eng_roc_delivery_date']);
        $diffDays = (int) (new DateTime('today'))->diff($due)->format('%r%a');
        if ($diffDays < 0) return [$due, 'overdue'];
        if ($diffDays <= 5) return [$due, 'soon'];
        return [$due, 'ok'];
    }
    if (!isset($timelineLookup[$engIdno])) {
        return [null, 'none'];
    }
    $tl = $timelineLookup[$engIdno];

    // Final report is done and the engagement hasn't been archived yet —
    // there's nothing left to be "late" on, the old final-report due date
    // is no longer meaningful. Surface it as ready-to-archive instead of
    // red/overdue against a date that's already been hit.
    if (!empty($tl['final_report_completed_at']) && empty($tl['archive_completed_at'])) {
        return [null, 'archive_ready'];
    }

    if (empty($tl['final_report_date'])) {
        return [null, 'none'];
    }
    $due = new DateTime($tl['final_report_date']);
    $today = new DateTime('today');
    $diffDays = (int) $today->diff($due)->format('%r%a');
    if ($diffDays < 0) return [$due, 'overdue'];
    if ($diffDays <= 5) return [$due, 'soon'];
    return [$due, 'ok'];
}

// Audit types that actually have a DOL column on engagement_team — mirrors
// DOL_AUDIT_TYPES in this page's JS. PCI and ISO have no DOL column at all,
// so an engagement whose only audit type is one of those can never be
// flagged for "missing DOL" — there's nothing to assign.
const DOL_AUDIT_TYPE_COLUMNS = [
    'SOC 1' => 'emp_soc1_dol',
    'SOC 2' => 'emp_soc2_dol',
    'HIPAA' => 'emp_hipaa_dol',
    'HITRUST' => 'emp_hitrust_dol',
    'FISMA' => 'emp_fisma_dol',
];

// engagement_timeline columns that hold an actual date (not a completion
// timestamp) — presence of any one of these means the timeline has been
// filled out at all, mirrors TIMELINE_STEPS in this page's JS.
const TIMELINE_DATE_COLUMNS = [
    'internal_planning_call_date', 'planning_memo_date', 'irl_due_date', 'client_planning_call_date',
    'fieldwork_client_calls_start_date', 'fieldwork_client_calls_end_date',
    'fieldwork_documentation_start_date', 'fieldwork_documentation_end_date',
    'leadsheet_date', 'conclusion_memo_date', 'draft_report_due_date', 'final_report_date', 'archive_date',
];

// DOL gets assigned in the internal planning call, so "DOL incomplete" isn't raised until this many
// days after that call happened (ticked complete, else its scheduled date). Mirrored in the JS below.
const DOL_GRACE_DAYS = 2;

// Onboarding completeness for one engagement: team assigned, DOL assigned
// for whatever audit types actually need it (see DOL_AUDIT_TYPE_COLUMNS —
// PCI/ISO have no DOL column at all, so those are never flagged for
// missing DOL), a timeline that's actually been filled out (no row at all,
// or a row with every date still blank, both count as not filled out —
// create-engagement.php doesn't create one automatically), and a planning
// doc uploaded (eng_planning_doc). Returns every missing piece, in the
// rough order they'd naturally get done, so callers can show either the
// first one (a compact row flag) or the full list (the drawer banner).
//
// PCI-only engagements (audit type is PCI and nothing else) are tracked
// less formally in practice — per Garrett, some are tracked with a filled
// timeline, others with just a planning doc — so neither is independently
// required for them; only having NEITHER counts as missing. This mirrors
// how DOL is already never required for PCI. Scoped to PCI specifically
// (not extended to ISO, even though ISO shares PCI's no-DOL-column
// treatment above) since that's what was actually asked for.
function getSetupInfo($eng, $teamLookup, $timelineLookup, $checklistLookup = []) {
    $engIdno = $eng['eng_idno'];
    $members = $teamLookup[$engIdno] ?? [];
    $hasTeam = count($members) > 0;

    $auditTypes = array_values(array_filter(array_map('trim', explode(',', (string) ($eng['eng_audit_type'] ?? '')))));
    $isPciOnly = pciChecklistMode($eng) === 'only';
    $applicableTypes = array_intersect($auditTypes, array_keys(DOL_AUDIT_TYPE_COLUMNS));

    $dolComplete = true;
    foreach ($applicableTypes as $type) {
        $col = DOL_AUDIT_TYPE_COLUMNS[$type];
        $covered = false;
        foreach ($members as $member) {
            if (!empty($member[$col])) { $covered = true; break; }
        }
        if (!$covered) { $dolComplete = false; break; }
    }
    // Nothing to assign DOL against yet without a team, but that's already
    // covered by $hasTeam — don't double-flag by also failing DOL.
    if (!$hasTeam) $dolComplete = true;

    $timeline = $timelineLookup[$engIdno] ?? null;
    // Too soon after the internal planning call (or no call on the timeline to count from)? Don't flag DOL yet.
    $callDay = null;
    if ($timeline) {
        $raw = !empty($timeline['internal_planning_call_completed_at'])
            ? $timeline['internal_planning_call_completed_at']
            : ($timeline['internal_planning_call_date'] ?? '');
        $callDay = $raw ? substr((string) $raw, 0, 10) : null;
    }
    $dolDue = $callDay && strtotime($callDay . ' +' . DOL_GRACE_DAYS . ' days') <= strtotime('today');
    if (!$dolDue) $dolComplete = true;
    $hasTimeline = false;
    if ($timeline) {
        foreach (TIMELINE_DATE_COLUMNS as $col) {
            if (!empty($timeline[$col])) { $hasTimeline = true; break; }
        }
    }

    $hasPlanningDoc = !empty($eng['eng_planning_doc']);
    // A PCI-only engagement has no timeline: any ticked checklist step is its "filled out".
    $hasChecklistProgress = $isPciOnly && !empty($checklistLookup[$engIdno]);

    $missing = [];
    if (!$hasTeam) $missing[] = 'No team';
    if ($isPciOnly) {
        if (!$hasChecklistProgress && !$hasPlanningDoc) $missing[] = 'No checklist progress or planning doc';
    } else {
        if (!$hasTimeline) $missing[] = 'No timeline';
        if (!$hasPlanningDoc) $missing[] = 'No planning doc';
    }
    if ($hasTeam && !$dolComplete) $missing[] = 'DOL incomplete';

    return [
        'has_team' => $hasTeam,
        'dol_complete' => $dolComplete,
        'has_timeline' => $hasTimeline || $hasChecklistProgress,
        'has_planning_doc' => $hasPlanningDoc,
        'missing' => $missing,
        'needs_setup' => !empty($missing),
    ];
}

// Renders the comma-separated eng_audit_type string as compact badges
// instead of a raw string that truncates mid-word in a fixed-width column.
function renderTypeBadges($rawTypes) {
    $types = array_filter(array_map('trim', explode(',', (string) $rawTypes)));
    if (empty($types)) {
        return '<span class="type-none">No audit type</span>';
    }
    $shown = array_slice($types, 0, 2);
    $remaining = count($types) - count($shown);
    $html = '<span class="type-badge" title="' . htmlspecialchars(implode(', ', $types)) . '">' . htmlspecialchars($shown[0]) . '</span>';
    if (isset($shown[1])) {
        $html .= '<span class="type-badge" title="' . htmlspecialchars(implode(', ', $types)) . '">' . htmlspecialchars($shown[1]) . '</span>';
    }
    if ($remaining > 0) {
        $html .= '<span class="type-more" title="' . htmlspecialchars(implode(', ', $types)) . '">+' . $remaining . '</span>';
    }
    return $html;
}

// "Due Soon" — date-driven (overdue / due within 5 days / ready to
// archive). This used to be called "Needs Attention"; that label now means
// setup completeness instead (below), so this is split out on its own.
$dueSoonCount = 0;
foreach ($engagements as $e) {
    [, $state] = getDueInfo($e['eng_idno'], $timelineLookup, $e, $checklistLookup);
    if (in_array($state, ['overdue', 'soon', 'archive_ready'], true)) $dueSoonCount++;
}

// "Needs Attention" — onboarding completeness: team, DOL, timeline, and
// planning doc. See getSetupInfo() above for exactly what each means.
$attentionCount = 0;
foreach ($engagements as $e) {
    $setup = getSetupInfo($e, $teamLookup, $timelineLookup, $checklistLookup);
    if ($setup['needs_setup']) $attentionCount++;
}

// One-shot: true only on the page load immediately after a successful
// login (set by auth/login.php), so the "what's due" popup fires exactly
// once per login instead of on every reload/navigation back to this page.
$showDuePopupOnLoad = !empty($_SESSION['show_due_popup']);
unset($_SESSION['show_due_popup']);

// Header "What's due" badge: the same items the popup lists (overdue + upcoming within
// the popup's days-ahead window), so the number matches what opens.
$dueItemsOverdue = 0;
$dueItemsTotal = 0;
try {
    $daysAheadSetting = getAppSetting($conn, 'due_popup_days_ahead');
    $headerDaysAhead = ($daysAheadSetting !== null && ctype_digit($daysAheadSetting)) ? (int) $daysAheadSetting : 7;
    $headerDue = getDueItemsSummary($conn, $headerDaysAhead);
    $dueItemsOverdue = count($headerDue['overdue']);
    $dueItemsTotal = $dueItemsOverdue + count($headerDue['upcoming']);
} catch (Throwable $e) {
    // the badge is a convenience; the popup itself still works
}

// Header "Notes" badge: notes sent in by the other app that haven't been read yet.
$inboxUnread = getInboxUnreadCount($conn);

$roleLabels = ['super_admin' => 'Super admin', 'admin' => 'Admin'];
$roleLabel = $roleLabels[$_SESSION['role'] ?? ''] ?? ucfirst(str_replace('_', ' ', $_SESSION['role'] ?? 'user'));

$initials = '';
if (!empty($_SESSION['name'])) {
    foreach (explode(' ', trim($_SESSION['name'])) as $part) {
        if (!empty($part)) $initials .= strtoupper($part[0]);
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Engagements - Engagement Tracker</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="../assets/styles/main.css?v=<?php echo time(); ?>">
    <style>
        :root {
            --ink: #1B3A5C;
            --ink-soft: #4A6483;
            --paper: #F4F6F8;
            --card: #FFFFFF;
            --line: #DCE1E7;
            --line-strong: #C2CAD3;
            --text: #16202B;
            --text-muted: #5B6B7C;
            --critical: #B3261E;
            --critical-tint: rgba(179, 38, 30, 0.07);
            --critical-tint-strong: rgba(179, 38, 30, 0.13);
            --caution: #A66A00;
            --good: #1F7A54;

            /* Role colors + legacy-name aliases for the engagement drawer,
               ported from engagement-details.php's Team/DOL section. */
            --manager: var(--ink);
            --staff: var(--good);
            --intern: var(--caution);
            --senior: #7A4FB0;
            --text-primary: var(--text);
            --text-secondary: var(--text-muted);
            --primary-blue: var(--ink);
            --danger-red: var(--critical);
            --success-green: var(--good);
        }
        body.dark-mode {
            --ink: #6E9FCB;
            --ink-soft: #7C93AA;
            --paper: #10161D;
            --card: #171F28;
            --line: #2A343E;
            --line-strong: #3C4854;
            --text: #E7ECF1;
            --text-muted: #93A1AF;
            --critical: #E5766F;
            --critical-tint: rgba(229, 118, 111, 0.1);
            --critical-tint-strong: rgba(229, 118, 111, 0.18);
            --caution: #D3A44E;
            --good: #5FB98A;
            --senior: #B79AE0;
        }

        * { box-sizing: border-box; }

        body {
            background: var(--paper);
            color: var(--text);
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            font-variant-numeric: tabular-nums;
            transition: background-color 0.2s ease, color 0.2s ease;
        }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }

        /* ---------- header ---------- */
        /* The header is a 3-column grid (gutter | content | gutter) rather than a centered max-width box: the middle
           column is a definite width however the browser sizes things, so the bar always spans it. 1200px (wider
           than the 1024px page column) is what gives the logo, search and buttons room to breathe. */
        .top-header { background: var(--card); border-bottom: 1px solid var(--line); position: sticky; top: 0; z-index: 100; width: 100%; box-sizing: border-box; display: grid; grid-template-columns: minmax(1.75rem, 1fr) minmax(0, 1200px) minmax(1.75rem, 1fr); }
        /* assets/styles/main.css (loaded on this page) has a legacy .header-inner { padding: 0 200px; justify-content: space-between },
           which is what was squeezing the bar into the middle: cancel it explicitly. */
        .header-inner { grid-column: 2; min-width: 0; height: 68px; display: flex; align-items: center; justify-content: flex-start; gap: 2rem; padding: 0; }
        .brand { display: flex; align-items: center; gap: 0.6rem; flex-shrink: 0; text-decoration: none; }
        .brand-icon { width: 26px; height: 26px; border-radius: 7px; background: var(--ink); color: var(--card); font-size: 11px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .brand-mark { font-size: 15px; font-weight: 700; letter-spacing: -0.01em; color: var(--text); }

        .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
        .header-right { display: flex; align-items: center; gap: 0.9rem; flex-shrink: 0; }
        /* auto side margins centre the search in whatever space is left between the logo and the buttons */
        .hdr-search { display: flex; align-items: center; gap: 10px; flex: 1 1 260px; min-width: 0; max-width: 420px; margin: 0 auto; height: 40px; padding: 0 12px; border: 1px solid var(--line); border-radius: 10px; background: var(--paper); color: var(--text-muted); box-sizing: border-box; }
        .hdr-search:focus-within { border-color: var(--ink); background: var(--card); box-shadow: 0 0 0 3px color-mix(in srgb, var(--ink) 14%, transparent); }
        .hdr-search i { font-size: 14px; flex-shrink: 0; }
        .hdr-search input { flex: 1; min-width: 0; border: none; outline: none; background: transparent; font: inherit; font-size: 13px; color: var(--text); }
        .hdr-search input::placeholder { color: var(--text-muted); }
        .hdr-search kbd { font-family: inherit; font-size: 11px; font-weight: 600; color: var(--text-muted); border: 1px solid var(--line); border-radius: 5px; padding: 1px 6px; background: var(--card); }
        .hdr-search:focus-within kbd { display: none; }
        .hdr-due { display: flex; align-items: center; gap: 8px; height: 40px; padding: 0 14px; border-radius: 19px; border: 1px solid var(--line); background: var(--card); color: var(--text); font-size: 13px; font-weight: 600; cursor: pointer; font-family: inherit; }
        a.hdr-due { text-decoration: none; }
        .hdr-due:hover { border-color: var(--line-strong); background: var(--paper); }
        .hdr-due i { font-size: 15px; }
        .hdr-badge { min-width: 20px; height: 20px; border-radius: 10px; font-size: 11.5px; font-weight: 800; display: flex; align-items: center; justify-content: center; padding: 0 6px; box-sizing: border-box; margin-right: -4px; }
        .hdr-badge.overdue { background: var(--critical-tint-strong); color: var(--critical); }
        .hdr-badge.upcoming { background: color-mix(in srgb, var(--caution) 16%, transparent); color: var(--caution); }
        .hdr-sep { width: 1px; height: 26px; background: var(--line); margin: 0 0.25rem; }

        /* ---------- "what's due" popup (replaces the old notification bell) ---------- */
        .due-popup-scrim {
            position: fixed; inset: 0; background: rgba(10, 14, 20, 0.5); z-index: 300;
            display: flex; align-items: center; justify-content: center; padding: 1.5rem;
            opacity: 0; pointer-events: none; transition: opacity 0.15s ease;
        }
        .due-popup-scrim.open { opacity: 1; pointer-events: auto; }
        .due-popup {
            background: var(--card); border: 1px solid var(--line); border-radius: 14px;
            width: 100%; max-width: 560px; max-height: 82vh; display: flex; flex-direction: column;
            box-shadow: 0 24px 64px rgba(0,0,0,0.28); transform: translateY(8px); transition: transform 0.15s ease;
        }
        .due-popup-scrim.open .due-popup { transform: translateY(0); }
        .due-popup-header { display: flex; align-items: flex-start; justify-content: space-between; padding: 1.25rem 1.4rem 1rem; border-bottom: 1px solid var(--line); }
        .due-popup-header h3 { font-size: 16px; font-weight: 700; margin: 0; }
        .due-popup-sub { font-size: 12px; color: var(--text-muted); margin-top: 3px; }
        .due-popup-close { border: none; background: transparent; color: var(--text-muted); cursor: pointer; font-size: 18px; padding: 2px; line-height: 1; }
        .due-popup-close:hover { color: var(--text); }
        .due-popup-body { overflow-y: auto; padding: 0.5rem 0; }
        .due-popup-section-label { font-size: 10.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); padding: 0.85rem 1.4rem 0.4rem; }
        .due-popup-item { display: flex; align-items: center; gap: 10px; padding: 0.65rem 1.4rem; cursor: pointer; border-bottom: 1px solid var(--line); }
        .due-popup-item:hover { background: var(--paper); }
        .due-popup-item:last-child { border-bottom: none; }
        .due-popup-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; background: var(--caution); }
        .due-popup-dot.overdue { background: var(--critical); }
        .due-popup-info { min-width: 0; flex: 1; }
        .due-popup-name { font-size: 13px; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .due-popup-item-title { font-size: 11.5px; color: var(--text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .due-popup-when { font-size: 11.5px; font-weight: 700; text-align: right; flex-shrink: 0; white-space: nowrap; }
        .due-popup-when.overdue { color: var(--critical); }
        .due-popup-when.upcoming { color: var(--caution); }
        .due-popup-empty { padding: 2.5rem 1.4rem; text-align: center; color: var(--text-muted); font-size: 13px; }
        .due-popup-footer { padding: 0.9rem 1.4rem; border-top: 1px solid var(--line); text-align: right; }

        /* ---------- new-engagement wizard: same card/scrim conventions as
           the due-popup above, but a 3-step flow instead of one long
           scrolling SweetAlert2 form ---------- */
        .eng-wizard-scrim {
            position: fixed; inset: 0; background: rgba(10, 14, 20, 0.5); z-index: 400;
            display: flex; align-items: center; justify-content: center; padding: 1.5rem;
            opacity: 0; pointer-events: none; transition: opacity 0.15s ease;
        }
        .eng-wizard-scrim.open { opacity: 1; pointer-events: auto; }
        .eng-wizard {
            background: var(--card); border: 1px solid var(--line); border-radius: 14px;
            width: 100%; max-width: 640px; max-height: 88vh; display: flex; flex-direction: column;
            box-shadow: 0 24px 64px rgba(0,0,0,0.28); transform: translateY(8px); transition: transform 0.15s ease;
        }
        .eng-wizard-scrim.open .eng-wizard { transform: translateY(0); }
        .eng-wizard-header { padding: 1.25rem 1.4rem 1.1rem; border-bottom: 1px solid var(--line); flex-shrink: 0; }
        .eng-wizard-header-top { display: flex; align-items: flex-start; justify-content: space-between; }
        .eng-wizard-header h3 { font-size: 16px; font-weight: 700; margin: 0; }
        .eng-wizard-close { border: none; background: transparent; color: var(--text-muted); cursor: pointer; font-size: 18px; padding: 2px; line-height: 1; }
        .eng-wizard-close:hover { color: var(--text); }

        .eng-wizard-steps { display: flex; gap: 0.6rem; margin-top: 1.1rem; }
        .eng-wizard-step { flex: 1; display: flex; flex-direction: column; gap: 6px; background: none; border: none; padding: 0; cursor: default; text-align: left; }
        .eng-wizard-step.clickable { cursor: pointer; }
        .eng-wizard-step-bar { height: 3px; border-radius: 2px; background: var(--line); }
        .eng-wizard-step.active .eng-wizard-step-bar, .eng-wizard-step.done .eng-wizard-step-bar { background: var(--ink); }
        .eng-wizard-step-label { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-muted); }
        .eng-wizard-step.active .eng-wizard-step-label { color: var(--text); }

        .eng-wizard-body { overflow-y: auto; padding: 1.4rem; flex: 1; }
        .eng-wizard-panel { display: none; }
        /* "Onboard Client" result screen */
        .onboard-done-head { text-align: center; padding: 0.2rem 0 1.1rem; }
        .onboard-done-head i { font-size: 30px; color: var(--good); }
        .onboard-done-head h4 { margin: 0.5rem 0 0.15rem; font-size: 17px; font-weight: 700; }
        .onboard-done-head p { margin: 0; font-size: 12.5px; color: var(--text-muted); }
        .onboard-list { border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
        .onboard-item { display: flex; align-items: center; gap: 0.8rem; padding: 0.7rem 0.9rem; border-bottom: 1px solid var(--line); font-size: 12.5px; }
        .onboard-item:last-child { border-bottom: none; }
        .onboard-id { font-size: 11.5px; color: var(--text-muted); }
        .onboard-status { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; color: var(--text-muted); border: 1px solid var(--line); padding: 1px 6px; border-radius: 4px; }
        .onboard-open { margin-left: auto; background: none; border: none; padding: 0; font-size: 12px; font-weight: 700; color: var(--ink); cursor: pointer; font-family: inherit; display: inline-flex; align-items: center; gap: 4px; }
        .onboard-open:hover { text-decoration: underline; }
        .onboard-team { margin-top: 0.9rem; font-size: 12.5px; color: var(--text-muted); }
        .onboard-team b { color: var(--text); font-weight: 600; }
        .onboard-note { margin-top: 0.9rem; font-size: 12px; color: var(--text-muted); line-height: 1.5; }
        .onboard-warn { background: color-mix(in srgb, var(--caution) 12%, transparent); border: 1px solid color-mix(in srgb, var(--caution) 32%, transparent); border-radius: 8px; padding: 0.6rem 0.8rem; font-size: 12.5px; margin-top: 0.9rem; }
        .eng-wizard-panel.active { display: block; }

        .eng-field { margin-bottom: 1.15rem; }
        .eng-field label { display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.3px; }
        .eng-field label .req { color: var(--critical); }
        .eng-input, .eng-textarea, .eng-date {
            width: 100%; padding: 0.65rem 0.75rem; border: 1px solid var(--line); border-radius: 8px;
            background: var(--paper); color: var(--text); font-size: 13.5px; font-family: inherit;
        }
        .eng-input:focus, .eng-textarea:focus, .eng-date:focus { outline: none; border-color: var(--ink); box-shadow: 0 0 0 3px color-mix(in srgb, var(--ink) 14%, transparent); }
        .eng-textarea { resize: vertical; min-height: 80px; }
        .eng-field-hint { font-size: 11px; color: var(--text-muted); margin-top: 0.5rem; }

        .eng-team-row { display: flex; align-items: center; gap: 0.65rem; padding: 0.6rem 0.7rem; background: var(--paper); border: 1px solid var(--line); border-radius: 8px; margin-top: 0.6rem; }
        .eng-team-row .avatar { width: 28px; height: 28px; border-radius: 7px; color: var(--card); font-weight: 700; font-size: 10.5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .eng-team-row .info { flex: 1; min-width: 0; }
        .eng-team-row .name { font-size: 12.5px; font-weight: 700; color: var(--text); }
        .eng-team-row .role { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-muted); }
        .eng-team-row .hours-input { width: 60px; padding: 0.4rem 0.5rem; border: 1px solid var(--line); border-radius: 7px; background: var(--card); color: var(--text); font-size: 13px; text-align: center; flex-shrink: 0; }
        .eng-team-row .hours-input:focus { outline: none; border-color: var(--ink); }
        .eng-team-row .hours-suffix { font-size: 11px; color: var(--text-muted); font-weight: 600; flex-shrink: 0; }
        .eng-team-row .remove-btn { border: none; background: transparent; color: var(--text-muted); cursor: pointer; font-size: 16px; padding: 0 2px; line-height: 1; flex-shrink: 0; }
        .eng-team-row .remove-btn:hover { color: var(--critical); }
        /* A team member on a multi-engagement onboarding: which engagements they're on, hours for each */
        .onboard-item { flex-wrap: wrap; }
        .onboard-item-team { flex: 0 0 100%; font-size: 11.5px; color: var(--text-muted); }

        .eng-segmented { display: flex; background: var(--paper); border-radius: 8px; padding: 3px; gap: 2px; border: 1px solid var(--line); }
        .eng-segmented button { flex: 1; border: none; background: transparent; padding: 8px 6px; border-radius: 6px; font-size: 12px; font-weight: 600; color: var(--text-muted); cursor: pointer; }
        .eng-segmented button.active { background: var(--card); color: var(--text); box-shadow: 0 1px 2px rgba(0,0,0,0.08); }

        .eng-chip-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0.6rem; }
        .eng-chip { display: flex; align-items: center; gap: 0.6rem; padding: 0.65rem 0.8rem; border: 1px solid var(--line); border-radius: 8px; cursor: pointer; font-size: 13px; font-weight: 600; color: var(--text); background: var(--paper); }
        .eng-chip.checked { border-color: var(--ink); background: color-mix(in srgb, var(--ink) 8%, var(--paper)); color: var(--ink); }
        .eng-chip input { width: 15px; height: 15px; accent-color: var(--ink); flex-shrink: 0; }

        .eng-switch-row { display: flex; align-items: center; justify-content: space-between; padding: 0.9rem 1rem; border: 1px solid var(--line); border-radius: 8px; background: var(--paper); }
        .eng-switch-label { font-size: 13px; font-weight: 600; color: var(--text); }
        .eng-switch-hint { font-size: 11.5px; color: var(--text-muted); margin-top: 2px; }
        .eng-switch { position: relative; width: 38px; height: 22px; flex-shrink: 0; display: inline-block; cursor: pointer; }
        .eng-switch input { position: absolute; opacity: 0; width: 100%; height: 100%; margin: 0; cursor: pointer; }
        .eng-switch-track { position: absolute; inset: 0; background: var(--line-strong); border-radius: 20px; transition: background 0.15s; pointer-events: none; }
        .eng-switch input:checked + .eng-switch-track { background: var(--ink); }
        .eng-switch-thumb { position: absolute; top: 2px; left: 2px; width: 18px; height: 18px; border-radius: 50%; background: #fff; transition: transform 0.15s; pointer-events: none; }
        .eng-switch input:checked ~ .eng-switch-thumb { transform: translateX(16px); }

        .eng-soc-box { margin-top: 0.9rem; padding: 1rem 1.1rem; background: color-mix(in srgb, var(--ink) 8%, transparent); border-radius: 8px; border-left: 3px solid var(--ink); }

        .eng-manager-selected { display: flex; align-items: center; gap: 0.6rem; margin-top: 0.6rem; padding: 0.5rem 0.7rem; background: color-mix(in srgb, var(--manager) 8%, transparent); border: 1px solid color-mix(in srgb, var(--manager) 25%, var(--line)); border-radius: 8px; }
        .eng-manager-selected .avatar { width: 26px; height: 26px; border-radius: 7px; background: var(--manager); color: var(--card); font-size: 10.5px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .eng-manager-selected .name { font-size: 12.5px; font-weight: 700; color: var(--text); flex: 1; }
        .eng-manager-selected .clear-btn { border: none; background: transparent; color: var(--text-muted); cursor: pointer; font-size: 16px; padding: 0 2px; line-height: 1; }
        .eng-manager-selected .clear-btn:hover { color: var(--critical); }

        .eng-review-summary { background: var(--paper); border: 1px solid var(--line); border-radius: 8px; padding: 1rem 1.1rem; margin: 0 0 1.15rem; display: flex; flex-direction: column; gap: 0.6rem; }
        .eng-review-row { display: flex; justify-content: space-between; gap: 1rem; font-size: 12.5px; margin: 0; }
        .eng-review-row dt { color: var(--text-muted); font-weight: 600; }
        .eng-review-row dd { color: var(--text); font-weight: 600; text-align: right; margin: 0; max-width: 60%; }

        .eng-wizard-footer { display: flex; align-items: center; justify-content: space-between; padding: 1rem 1.4rem; border-top: 1px solid var(--line); gap: 0.75rem; flex-shrink: 0; }
        .eng-wizard-footer-right { display: flex; gap: 0.6rem; }
        .eng-btn { padding: 8px 16px; border-radius: 7px; font-size: 12.5px; font-weight: 600; cursor: pointer; border: 1px solid var(--line); background: var(--card); color: var(--text); }
        .eng-btn:hover { border-color: var(--line-strong); }
        .eng-btn-primary { background: var(--ink); border-color: var(--ink); color: var(--card); }
        .eng-btn-primary:hover { opacity: 0.92; }
        .eng-btn:disabled { opacity: 0.5; cursor: not-allowed; }

        @media (max-width: 640px) {
            .eng-wizard-steps { gap: 0.4rem; }
            .eng-wizard-step-label { font-size: 9.5px; }
            .eng-chip-grid { grid-template-columns: 1fr; }
        }

        .profile-section { position: relative; }
        .profile-wrapper { display: flex; align-items: center; gap: 8px; height: 40px; padding: 0 12px 0 5px; border-radius: 19px; border: 1px solid var(--line); background: var(--paper); color: var(--text-muted); cursor: pointer; font-family: inherit; }
        .profile-wrapper:hover { border-color: var(--line-strong); }
        .profile-wrapper i { font-size: 12px; }
        .profile-btn { width: 30px; height: 30px; border-radius: 50%; background: var(--ink); color: var(--card); border: none; font-weight: 700; font-size: 11.5px; display: flex; align-items: center; justify-content: center; cursor: pointer; }
        .profile-dropdown-toggle { border: none; background: transparent; color: var(--text-muted); cursor: pointer; padding: 2px; }
        .profile-dropdown {
            position: absolute; top: calc(100% + 8px); right: 0; width: 240px;
            background: var(--card); border: 1px solid var(--line); border-radius: 10px; box-shadow: 0 12px 32px rgba(0,0,0,0.14);
            display: none; z-index: 60;
        }
        .profile-dropdown.active { display: block; }
        .profile-dropdown-header { display: flex; gap: 10px; align-items: center; padding: 0.9rem 1rem; border-bottom: 1px solid var(--line); }
        .profile-dropdown-avatar { width: 34px; height: 34px; border-radius: 50%; background: var(--ink); color: var(--card); font-weight: 700; font-size: 12.5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .profile-dropdown-name { font-size: 13px; font-weight: 700; }
        .profile-dropdown-email { font-size: 11.5px; color: var(--text-muted); }
        .profile-dropdown-menu { padding: 0.4rem; }
        .profile-dropdown-item { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border-radius: 6px; font-size: 12.5px; color: var(--text); text-decoration: none; }
        .profile-dropdown-item:hover { background: var(--paper); }
        button.profile-dropdown-item { width: 100%; border: none; background: none; text-align: left; font-family: inherit; cursor: pointer; }
        button.profile-dropdown-item:hover { background: var(--paper); }
        .profile-dropdown-state { margin-left: auto; font-size: 11.5px; color: var(--text-muted); }
        .profile-dropdown-sep { height: 1px; background: var(--line); margin: 0.35rem 0.25rem; }
        .profile-dropdown-item.logout { color: var(--critical); }

        /* ---------- page body ---------- */
        .main-container { max-width: 1080px; margin: 0 auto; padding: 2.25rem 1.75rem 4rem; }

        .page-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 1.5rem; margin-bottom: 0.35rem; flex-wrap: wrap; }
        .page-head h1 { font-size: 24px; margin: 0; font-weight: 700; letter-spacing: -0.015em; }
        .page-sub { font-size: 13px; color: var(--text-muted); margin: 4px 0 0; }


        .btn-new-engagement { background: var(--ink); color: var(--card); border: none; height: 40px; padding: 0 18px; border-radius: 10px; font-size: 13px; font-weight: 600; font-family: inherit; display: flex; align-items: center; gap: 8px; flex-shrink: 0; cursor: pointer; }
        .btn-new-engagement:hover { opacity: 0.92; }

        hr.rule { border: none; border-top: 1px solid var(--line); margin: 1.1rem 0 1.5rem; }

        /* ---------- toolbar ---------- */
        .toolbar { display: flex; gap: 1.5rem; align-items: center; margin-bottom: 1.75rem; }

        .attention-link { background: none; border: none; padding: 0; font-size: 13px; font-weight: 600; color: var(--critical); cursor: pointer; display: flex; align-items: center; gap: 6px; }
        .attention-link .swatch { width: 8px; height: 8px; border-radius: 1px; background: var(--critical); }
        .attention-link.active { text-decoration: underline; text-underline-offset: 3px; }
        .attention-link--setup { color: var(--caution); }
        .attention-link--setup .swatch { background: var(--caution); }
        .toolbar-flags { display: flex; align-items: center; gap: 1.5rem; }

        .result-note { margin-left: auto; font-size: 12px; color: var(--text-muted); }

        /* ---------- register list ---------- */
        .section-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.09em; color: var(--text-muted); margin: 1.6rem 0 0.5rem; display: flex; align-items: center; gap: 8px; }
        .section-label:first-child { margin-top: 0; }
        .section-label .swatch { width: 7px; height: 7px; border-radius: 1px; flex-shrink: 0; }
        .section-label .n { color: var(--text-muted); font-weight: 400; }

        .register { border-top: 1px solid var(--line); }
        .reg-row { display: flex; align-items: center; gap: 1.25rem; padding: 13px 8px 13px 4px; border-bottom: 1px solid var(--line); cursor: pointer; position: relative; transition: background-color 0.1s ease; }
        .reg-row.is-critical { background: var(--critical-tint); }
        .reg-row.is-needs-setup:not(.is-critical) { background: color-mix(in srgb, var(--caution) 7%, transparent); }
        /* :hover rules gated to actual mouse/trackpad devices — on a touch
           screen, an element with :hover styling makes iOS/Android browsers
           spend the first tap entering the hover state (revealing
           row-actions here) instead of firing click, so opening a row took
           two taps. Touch devices never match this query, so :hover simply
           never engages and the very first tap opens the drawer. */
        @media (hover: hover) and (pointer: fine) {
            .reg-row:hover { background: color-mix(in srgb, var(--ink) 6%, var(--paper)); }
            .reg-row:hover .row-actions { opacity: 1; }
            .reg-row.is-critical:hover { background: var(--critical-tint-strong); }
            .reg-row.is-needs-setup:not(.is-critical):hover { background: color-mix(in srgb, var(--caution) 12%, transparent); }
        }

        .reg-tick { width: 3px; align-self: stretch; border-radius: 2px; flex-shrink: 0; }
        .reg-id { font-size: 11.5px; color: var(--text-muted); width: 90px; flex-shrink: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .reg-main { flex: 0 1 420px; min-width: 0; }
        .reg-name { font-weight: 600; font-size: 14px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .reg-sub-row { display: flex; align-items: center; gap: 6px; min-width: 0; margin-top: 1px; }
        .reg-sub { font-size: 12px; color: var(--text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .reg-setup-flag { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; color: var(--caution); background: color-mix(in srgb, var(--caution) 14%, transparent); padding: 1px 6px; border-radius: 4px; white-space: nowrap; flex-shrink: 0; display: inline-flex; align-items: center; gap: 3px; }
        .reg-setup-flag i { font-size: 9px; }
        .reg-type { display: flex; align-items: center; gap: 4px; width: 170px; flex-shrink: 0; overflow: hidden; }
        .type-badge { font-size: 10.5px; font-weight: 700; color: var(--ink); background: color-mix(in srgb, var(--ink) 12%, transparent); padding: 2px 7px; border-radius: 5px; white-space: nowrap; flex-shrink: 0; }
        .type-more { font-size: 11px; color: var(--text-muted); font-weight: 600; flex-shrink: 0; }
        .type-none { font-size: 12.5px; color: var(--text-muted); }

        .reg-due { font-size: 12.5px; font-weight: 600; width: 96px; flex-shrink: 0; text-align: right; }
        .reg-due .tag { display: block; font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; }
        .reg-due .steps { display: block; font-size: 10.5px; font-weight: 600; color: var(--text-muted); }
        .reg-due.overdue, .reg-due.overdue .tag { color: var(--critical); }
        .reg-due.soon .tag { color: var(--caution); }
        .reg-due.archive-ready { color: var(--good); font-size: 11.5px; }

        .row-actions { display: flex; gap: 2px; opacity: 0; transition: opacity 0.12s ease; width: 56px; justify-content: flex-end; flex-shrink: 0; }
        .row-actions button { width: 26px; height: 26px; border: none; background: transparent; color: var(--text-muted); border-radius: 4px; cursor: pointer; display: flex; align-items: center; justify-content: center; font-size: 13px; }
        .row-actions button:hover { background: var(--line); color: var(--text); }
        .row-actions button.danger:hover { background: var(--critical-tint-strong); color: var(--critical); }

        .list-head { display: flex; align-items: center; gap: 1.25rem; padding: 0 4px 6px; font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--text-muted); }
        .list-head .lh-tick { width: 3px; flex-shrink: 0; }
        .list-head .lh-id { width: 90px; flex-shrink: 0; }
        .list-head .lh-main { flex: 0 1 420px; }
        .list-head .lh-type { width: 170px; flex-shrink: 0; }
        .list-head .lh-due { width: 96px; flex-shrink: 0; text-align: right; }
        .list-head .lh-actions { width: 56px; flex-shrink: 0; }

        .empty-state { padding: 2.5rem 1rem; text-align: center; color: var(--text-muted); font-size: 13px; }

        /* ---------- stat row ---------- */
        .stat-row { display: flex; gap: 0.75rem; margin-bottom: 1.25rem; flex-wrap: wrap; }
        .stat-card { background: var(--card); border: 1px solid var(--line); border-radius: 11px; padding: 0.85rem 1.1rem; flex: 0 0 auto; display: flex; align-items: center; gap: 0.7rem; min-width: 160px; }
        .stat-card .value { font-size: 22px; font-weight: 800; letter-spacing: -0.02em; line-height: 1; }
        .stat-card .label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px; color: var(--text-muted); margin-top: 3px; }
        .stat-card--attention { background: var(--critical-tint); border-color: color-mix(in srgb, var(--critical) 30%, var(--line)); }
        .stat-card--attention .value, .stat-card--attention .label { color: var(--critical); }
        .stat-card--setup { background: color-mix(in srgb, var(--caution) 8%, transparent); border-color: color-mix(in srgb, var(--caution) 30%, var(--line)); }
        .stat-card--setup .value, .stat-card--setup .label { color: var(--caution); }

        .dist-card { background: var(--card); border: 1px solid var(--line); border-radius: 11px; padding: 0.85rem 1.1rem; flex: 1; min-width: 260px; display: flex; flex-direction: column; justify-content: center; gap: 0.5rem; }
        .dist-bar { display: flex; height: 9px; border-radius: 5px; overflow: hidden; background: var(--line); }
        .dist-seg { height: 100%; }
        .dist-legend { display: flex; gap: 1.1rem; flex-wrap: wrap; }
        .dist-legend-item { display: flex; align-items: center; gap: 0.4rem; font-size: 11.5px; color: var(--text-muted); }
        .dist-legend-item .dot { width: 7px; height: 7px; border-radius: 2px; flex-shrink: 0; }
        .dist-legend-item b { color: var(--text); font-weight: 700; }

        /* ---------- toast ---------- */
        .custom-toast {
            position: fixed; left: 50%; bottom: 28px; transform: translateX(-50%) translateY(16px);
            background: var(--text); color: var(--card); padding: 10px 16px; border-radius: 8px;
            font-size: 13px; display: flex; align-items: center; gap: 10px;
            box-shadow: 0 10px 28px rgba(0,0,0,0.2); z-index: 200;
            opacity: 0; transition: opacity 0.18s ease, transform 0.18s ease;
        }
        .custom-toast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
        .custom-toast.hide { opacity: 0; }

        /* ========== MANAGE TEAM MEMBERS MODAL (ported from engagement-details.php) ========== */
        .team2-manage-body { display: flex; gap: 1.5rem; height: 100%; min-height: 500px; }
        .team2-manage-left { flex: 1.3; display: flex; flex-direction: column; overflow: hidden; min-width: 300px; }
        .team2-manage-left h3 { font-size: 12px; font-weight: 700; color: var(--text-primary); margin-bottom: 1rem; text-transform: uppercase; letter-spacing: 0.05em; }
        .team2-manage-right { width: 280px; display: flex; flex-direction: column; gap: 1.25rem; padding-left: 1.5rem; border-left: 1px solid var(--line); flex-shrink: 0; }
        .team2-manage-right h4 { font-size: 11px; font-weight: 700; color: var(--text-secondary); margin-bottom: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em; }
        .team2-list-scroll { flex: 1; overflow-y: auto; display: flex; flex-direction: column; gap: 0.6rem; padding-right: 0.4rem; }
        .team2-card-row { padding: 0.8rem; background: var(--paper); border: 1px solid var(--line); border-radius: 10px; }
        .team2-card-row-top { display: flex; align-items: flex-start; gap: 0.7rem; }
        .team2-card-row .team2-icon-btns { margin-left: auto; display: flex; gap: 4px; flex-shrink: 0; }
        .team2-card-row .team2-icon-btns button { width: 28px; height: 28px; border: 1px solid var(--line); background: var(--card); color: var(--text-secondary); border-radius: 6px; cursor: pointer; }
        .team2-card-row .team2-icon-btns button:hover { border-color: var(--ink); color: var(--ink); }
        .team2-card-row .team2-icon-btns button.danger:hover { border-color: var(--critical); color: var(--critical); }
        .team2-avatar { width: 34px; height: 34px; border-radius: 8px; color: #fff; font-weight: 700; font-size: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .team2-name { font-weight: 600; font-size: 13.5px; color: var(--text-primary); }
        .team2-role-label { font-size: 11px; font-weight: 700; text-transform: capitalize; color: var(--text-secondary); }
        .team2-stat-mini { padding: 0.7rem 0.8rem; border-left: 3px solid var(--ink); border-radius: 6px; background: color-mix(in srgb, var(--ink) 7%, var(--card)); margin-bottom: 0.6rem; }
        .team2-stat-mini .n { font-size: 18px; font-weight: 800; color: var(--text-primary); }
        .team2-stat-mini .l { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-secondary); }
        .team2-dol-line { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        .team2-dol-type-tag { font-size: 9.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-secondary); width: 44px; flex-shrink: 0; }
        .team2-chip-row { display: flex; flex-wrap: wrap; gap: 4px; align-items: center; }
        .team2-chip { font-size: 10.5px; font-weight: 700; color: var(--ink); background: color-mix(in srgb, var(--ink) 12%, transparent); padding: 3px 8px 3px 6px; border-radius: 5px; border-left: 2px solid var(--ink); }
        .team2-chip.t-soc2 { color: var(--senior); background: color-mix(in srgb, var(--senior) 12%, transparent); border-left-color: var(--senior); }
        .team2-no-dol { font-size: 11px; color: var(--critical); font-weight: 600; }

        .team2-field { margin-bottom: 0.6rem; }
        .team2-field input[type="text"] { width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 7px; background: var(--card); color: var(--text-primary); font-size: 13px; }
        .team2-field input:focus { outline: none; border-color: var(--ink); }

        .team2-ac-wrap { position: relative; }
        .team2-ac-list {
            position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: var(--card); border: 1px solid var(--line);
            border-radius: 8px; box-shadow: 0 8px 22px rgba(0,0,0,0.16); max-height: 220px; overflow-y: auto; z-index: 10;
        }
        .team2-ac-item { display: flex; align-items: center; gap: 8px; padding: 8px 10px; cursor: pointer; font-size: 13px; color: var(--text-primary); }
        .team2-ac-item:hover { background: var(--paper); }
        .team2-ac-item .role { margin-left: auto; font-size: 10px; font-weight: 700; text-transform: uppercase; color: var(--text-secondary); }
        .team2-ac-empty { padding: 10px; font-size: 12.5px; color: var(--text-secondary); }
        .team2-ac-newbtn { display: flex; align-items: center; gap: 6px; padding: 9px 10px; font-size: 12.5px; font-weight: 600; color: var(--ink); cursor: pointer; border-top: 1px solid var(--line); }
        .team2-ac-newbtn:hover { background: var(--paper); }
        .team2-new-emp-picker { padding: 10px; }
        .team2-new-emp-actions { display: flex; gap: 8px; margin-top: 10px; }
        .team2-btn { padding: 9px; border-radius: 7px; font-size: 13px; font-weight: 600; cursor: pointer; text-align: center; border: none; }
        .team2-btn-primary { background: var(--ink); color: var(--card); }
        .team2-btn-primary:hover { background: color-mix(in srgb, var(--ink) 85%, black); }
        .team2-btn-secondary { background: var(--card); color: var(--text-secondary); border: 1px solid var(--line); }
        .team2-btn-secondary:hover { border-color: var(--line-strong); color: var(--text-primary); }
        .team2-new-emp-actions .team2-btn { flex: 1; width: auto; }
        .role-pick-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
        .role-pick-btn { padding: 8px 4px; border-radius: 7px; border: 1px solid var(--line); background: var(--paper); color: var(--text-secondary); font-size: 11.5px; font-weight: 700; cursor: pointer; text-align: center; }
        .role-pick-btn:hover { border-color: var(--line-strong); }
        .role-pick-btn.active { border-color: var(--ink); background: color-mix(in srgb, var(--ink) 12%, transparent); color: var(--ink); }

        /* ========== EDIT TEAM MEMBER MODAL (ported from engagement-details.php) ========== */
        .team2-edit-header { display: flex; align-items: center; gap: 0.9rem; padding: 0 0 1.1rem; margin-bottom: 1.1rem; border-bottom: 1px solid var(--line); }
        .team2-avatar-lg { width: 42px; height: 42px; border-radius: 10px; color: #fff; font-weight: 700; font-size: 14px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .team2-edit-name { font-weight: 700; font-size: 15px; color: var(--text-primary); }
        .team2-edit-role-badge { display: inline-block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-top: 3px; padding: 2px 7px; border-radius: 5px; }
        .team2-edit-role-badge.manager { color: var(--manager); background: color-mix(in srgb, var(--manager) 14%, transparent); }
        .team2-edit-role-badge.senior { color: var(--senior); background: color-mix(in srgb, var(--senior) 14%, transparent); }
        .team2-edit-role-badge.staff { color: var(--staff); background: color-mix(in srgb, var(--staff) 14%, transparent); }
        .team2-edit-role-badge.intern { color: var(--intern); background: color-mix(in srgb, var(--intern) 14%, transparent); }

        .team2-segmented { display: flex; background: var(--paper); border-radius: 8px; padding: 3px; gap: 2px; }
        .team2-segmented button { flex: 1; border: none; background: transparent; padding: 7px 4px; border-radius: 6px; font-size: 11.5px; font-weight: 600; color: var(--text-secondary); cursor: pointer; }
        .team2-segmented button.active { background: var(--card); color: var(--text-primary); box-shadow: 0 1px 2px rgba(0,0,0,0.08); }

        .team2-edit-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-secondary); margin-bottom: 6px; display: block; }
        .team2-dol-columns { display: flex; flex-direction: column; gap: 0.8rem; }
        .team2-dol-col-label { font-size: 10px; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 4px; }
        .team2-tag-input-box {
            display: flex; flex-wrap: wrap; gap: 5px; align-items: center; padding: 6px 8px;
            border: 1px solid var(--line); border-radius: 7px; background: var(--paper); min-height: 40px; cursor: text;
        }
        .team2-tag-input-box:focus-within { border-color: var(--ink); box-shadow: 0 0 0 3px color-mix(in srgb, var(--ink) 12%, transparent); }
        .team2-tag-input-box .tags { display: flex; flex-wrap: wrap; gap: 5px; }
        .team2-tag-chip { display: inline-flex; align-items: center; gap: 5px; background: color-mix(in srgb, var(--ink) 13%, transparent); color: var(--ink); font-size: 11.5px; font-weight: 700; padding: 3px 6px 3px 9px; border-radius: 5px; }
        .team2-tag-chip button { border: none; background: none; color: inherit; cursor: pointer; display: flex; padding: 0; opacity: 0.65; }
        .team2-tag-chip button:hover { opacity: 1; }
        .team2-tag-input-box input { border: none; background: none; outline: none; font-size: 13px; color: var(--text-primary); flex: 1; min-width: 90px; padding: 3px 2px; }
        .team2-tag-hint { font-size: 11px; color: var(--text-secondary); margin-top: 5px; }

        /* ========== MANAGE TEAM — SPLIT WORKSPACE (roster + detail panel) ========== */
        .team3-modal-popup {
            max-height: 640px !important;
            height: 640px !important;
            display: flex !important;
            flex-direction: column !important;
            width: 980px !important;
            max-width: 980px !important;
            padding: 0 !important;
        }
        .team3-modal-popup .swal2-title { padding: 1.1rem 1.3rem 0.9rem; margin: 0; border-bottom: 1px solid var(--line); font-size: 16px; }
        .team3-modal-popup .swal2-html-container {
            flex: 1 !important;
            display: flex !important;
            flex-direction: column !important;
            overflow: hidden !important;
            margin: 0 !important;
            padding: 0 !important;
            width: 100% !important;
        }
        .team3-body { display: flex; flex: 1; overflow: hidden; text-align: left; }
        .team3-left { width: 300px; flex-shrink: 0; display: flex; flex-direction: column; border-right: 1px solid var(--line); background: var(--paper); }
        .team3-left-head { padding: 0.9rem 0.9rem 0.7rem; display: flex; flex-direction: column; gap: 0.6rem; }
        .team3-left-head input[type="text"] { width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 7px; background: var(--card); color: var(--text-primary); font-size: 12.5px; }
        .team3-left-head input:focus { outline: none; border-color: var(--ink); }
        /* Plain text-link buttons (Add Team Member, Remove from engagement)
           instead of bordered/filled boxes — matches the drawer's own
           .drawer-link-btn treatment ("Manage Team", "Edit Timeline", etc.)
           rather than looking like a separate button language inside the
           panel it's opened from. */
        .team3-link-btn { font-size: 12px; font-weight: 700; color: var(--ink); background: none; border: none; cursor: pointer; padding: 4px; border-radius: 6px; }
        .team3-link-btn:hover { background: color-mix(in srgb, var(--ink) 8%, transparent); }
        .team3-link-btn-danger { color: var(--critical); }
        .team3-link-btn-danger:hover { background: color-mix(in srgb, var(--critical) 8%, transparent); }
        .team3-add-btn { display: flex; align-items: center; gap: 6px; width: 100%; padding: 6px 4px; justify-content: flex-start; }
        .team3-list { flex: 1; overflow-y: auto; padding: 0 0.9rem 0.9rem; }
        /* Roster list styled to match the drawer's read-only Team card
           (renderDrawerTeam()) as closely as an interactive/selectable list
           reasonably can: a manager gets its own tinted "lead row" instead
           of sitting in the flow, everyone else is grouped under a role
           label ("SENIOR (2)") and separated by hairline dividers rather
           than individual rounded cards, and DOL/hours read the same way.
           Selection/hover are the one addition the read-only card doesn't
           need — this list is actually clickable. */
        .team3-role-group-label { font-size: 10px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-secondary); margin: 0.7rem 0 0.3rem; }
        .team3-item { display: flex; align-items: flex-start; gap: 0.6rem; padding: 0.45rem 0.2rem; border-top: 1px solid var(--line); cursor: pointer; }
        .team3-item:hover { background: var(--card); }
        .team3-item.selected { background: color-mix(in srgb, var(--ink) 8%, var(--card)); }
        .team3-item.team3-lead-row {
            border-top: none; border-radius: 8px; margin-bottom: 0.4rem; padding: 0.5rem 0.6rem;
            background: color-mix(in srgb, var(--manager) 7%, transparent);
        }
        .team3-item.team3-lead-row:hover { background: color-mix(in srgb, var(--manager) 11%, transparent); }
        .team3-item.team3-lead-row.selected { background: color-mix(in srgb, var(--manager) 16%, transparent); }
        .team3-item-info { flex: 1; min-width: 0; }
        .team3-item-name { font-weight: 600; font-size: 13px; color: var(--text-primary); }
        .team3-lead-row .team3-item-name { font-weight: 700; font-size: 13.5px; }
        .team3-lead-role-text { font-size: 10px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; }
        .team3-hours-badge { font-size: 10px; font-weight: 700; color: var(--text-secondary); background: var(--card); border: 1px solid var(--line); padding: 2px 7px; border-radius: 20px; white-space: nowrap; margin-left: 3px; }
        .team3-item-dols { margin-top: 5px; }
        .team3-item-dols .drawer-dol-line { font-size: 10.5px; margin-bottom: 2px; }
        .team3-item-dols .drawer-dol-audit-label { width: 38px; font-size: 9.5px; }
        .team3-item-dols .drawer-dol-chip { font-size: 9.5px; padding: 0.05rem 0.35rem; }
        .team3-empty-list { padding: 2rem 1rem; text-align: center; color: var(--text-secondary); font-size: 12.5px; }

        .team3-right { flex: 1; overflow-y: auto; padding: 1.4rem 1.6rem; }
        .team3-right-empty { height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; color: var(--text-secondary); gap: 10px; }
        .team3-right-empty i { font-size: 34px; opacity: 0.35; }

        .team3-detail-head { display: flex; align-items: center; gap: 0.9rem; margin-bottom: 1.3rem; }
        /* Plain small-caps role text (colored by role) under the name,
           rather than a pill badge — matches how the read-only Team card
           shows a manager's/member's role. Color is set inline per-role. */
        .team3-detail-role-text { font-size: 10px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; margin-top: 3px; }
        .team3-field { margin-bottom: 1.1rem; }
        /* Role + hours sit side by side, each sized to its own content —
           stacked full-width fields (the old layout) left a giant stretched
           4-way toggle and a narrow orphaned number box that didn't relate
           to anything above or below it. */
        .team3-field-row { display: flex; align-items: flex-start; gap: 1.6rem; margin-bottom: 1.1rem; }
        .team3-field-row .team3-field { margin-bottom: 0; }
        /* Flatter role toggle: a hairline-bordered row instead of a filled
           bar with a raised white pill — the active option is marked by a
           tinted background + bold text, not a shadowed chip. Sized to its
           own labels now, not stretched to fill the field column. */
        .team3-role-toggle { display: inline-flex; border: 1px solid var(--line); border-radius: 7px; overflow: hidden; }
        .team3-role-toggle button { border: none; border-right: 1px solid var(--line); background: transparent; padding: 7px 13px; font-size: 11.5px; font-weight: 600; color: var(--text-secondary); cursor: pointer; white-space: nowrap; }
        .team3-role-toggle button:last-child { border-right: none; }
        .team3-role-toggle button.active { background: var(--paper); color: var(--text-primary); font-weight: 700; }
        /* Matches the filter input's styling instead of the generic
           swal2-input look (which also meant a raw browser number spinner
           sitting next to a hairline-flat toggle — visibly two different
           input languages side by side). */
        .team3-number-input {
            width: 110px; padding: 8px 10px; border: 1px solid var(--line); border-radius: 7px;
            background: var(--paper); color: var(--text-primary); font-size: 13px; font-family: inherit;
        }
        .team3-number-input:focus { outline: none; border-color: var(--ink); box-shadow: 0 0 0 3px color-mix(in srgb, var(--ink) 12%, transparent); }
        .team3-number-input::-webkit-outer-spin-button,
        .team3-number-input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .team3-number-input[type=number] { -moz-appearance: textfield; }
        .team3-dol-columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px,1fr)); gap: 0.9rem; max-width: 560px; }
        .team3-detail-actions { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 1.6rem; padding-top: 1.2rem; border-top: 1px solid var(--line); max-width: 560px; }
        .team3-remove-confirm { display: flex; align-items: center; gap: 10px; font-size: 12px; color: var(--text-primary); background: var(--critical-tint); border-radius: 7px; padding: 8px 10px; }
        .team3-remove-confirm b { color: var(--critical); }
        /* While confirming a removal the bar owns the whole row (the Save group steps aside), its text wraps on
           WORD boundaries (the popup library otherwise lets text break anywhere, which split "Remove"/"Cancel"
           mid-word), and the buttons never shrink or wrap. */
        .team3-detail-actions.is-confirming > span { display: none !important; }
        .team3-remove-confirm { flex: 1 1 auto; min-width: 0; flex-wrap: wrap; justify-content: space-between; row-gap: 8px; overflow-wrap: normal; word-break: normal; }
        .team3-remove-confirm .team3-remove-confirm-text { flex: 1 1 200px; min-width: 0; line-height: 1.4; }
        .team3-remove-confirm .team2-btn { flex-shrink: 0; white-space: nowrap; }
        /* Pill-shaped, not the app's default rectangular button, so Save/
           Cancel/Remove read as lighter-weight than a typical form submit. */
        .team3-detail-actions .team2-btn,
        .team3-remove-confirm .team2-btn { border-radius: 20px; padding: 7px 16px; font-size: 12px; }

        .team3-add-panel { max-width: 420px; }
        .team3-search-results { border: 1px solid var(--line); border-radius: 8px; overflow: hidden; }
        .team3-saved-flash { display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; font-weight: 700; color: var(--good); opacity: 0; transition: opacity 0.2s; white-space: nowrap; }
        .team3-saved-flash.show { opacity: 1; }

        .milestone-modal-popup {
            max-height: 600px !important;
            height: 600px !important;
            display: flex !important;
            flex-direction: column !important;
            width: 800px !important;
            max-width: 800px !important;
        }
        .milestone-modal-popup .swal2-html-container {
            flex: 1 !important;
            display: flex !important;
            flex-direction: column !important;
            overflow: hidden !important;
            padding: 0 !important;
            width: 100% !important;
        }

        @media (max-width: 900px) {
            .header-inner { gap: 1rem; }
            .hdr-label { display: none; }
            .hdr-due { padding: 0 10px; }
            .btn-new-engagement { padding: 0 12px; }
        }
        @media (max-width: 720px) {
            .toolbar { flex-wrap: wrap; }
            .reg-type, .list-head .lh-type { display: none; }
        }

        /* Phone-width header: the full wordmark plus the dark-mode/profile
           icons don't fit in a ~375-430px viewport at the desktop
           padding/gap, which was pushing header-right off the right edge
           entirely (invisible without scrolling). Drop to icon-only
           branding and tighten spacing so everything stays on screen. */
        @media (max-width: 480px) {
            .top-header { grid-template-columns: 1rem minmax(0, 1fr) 1rem; }
            .header-inner { gap: 0.6rem; height: 64px; }
            .brand-mark { display: none; }
            .header-right { gap: 0.35rem; }
            .hdr-sep { display: none; }
            .hdr-search kbd { display: none; }
            .hdr-search { padding: 0 10px; gap: 8px; }
            .profile-wrapper { padding: 0 8px 0 4px; gap: 5px; }

            /* Each row was cramming a fixed 90px ID column, a fixed 96px
               due-date column, and a 56px-wide (invisible but still
               occupying space) actions column onto one line — leaving the
               client name almost no room, so it collapsed to a single
               letter before the ellipsis kicked in. Reflow into a 2-line
               card instead: client name + manager get the full width on
               their own line, ID and due date wrap to a second line below. */
            .list-head { display: none; }
            .reg-row { flex-wrap: wrap; row-gap: 4px; column-gap: 0.6rem; padding: 12px 6px; }
            .reg-tick { order: 1; }
            .reg-main { order: 2; flex: 1 1 calc(100% - 14px); min-width: 0; }
            .reg-id { order: 3; width: auto; }
            .reg-due { order: 4; width: auto; margin-left: auto; }
            .row-actions { display: none; }
        }

        /* ========== SWEETALERT2 STYLING ==========
           Hardcoded per-mode (not var()-indirected) on purpose: SweetAlert2 renders
           its popup as a direct child of <body>, appended dynamically after load,
           and custom-property indirection through that context was not resolving
           reliably in practice — text stayed dark-on-dark even with !important.
           Matches the same light/dark hex pairs swalColors() already uses in JS. */
        .swal2-container { z-index: 2000; }
        .swal2-popup {
            background: #FFFFFF !important;
            border: 1px solid #DCE1E7;
            border-radius: 16px;
            padding: 1.5rem;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.15);
            max-width: 550px;
            width: calc(100vw - 2rem);
            overflow-x: hidden;
        }
        .swal2-title { color: #16202B !important; font-size: 22px; font-weight: 700; margin-bottom: 1.5rem; line-height: 1.3; padding: 0; }
        .swal2-html-container, .swal2-html-container * { color: #16202B !important; }
        .swal2-input, select.swal2-input, textarea.swal2-input {
            background: #F4F6F8 !important;
            border: 1px solid #DCE1E7 !important;
            color: #16202B !important;
            border-radius: 6px;
            padding: 0.5rem 0.6rem !important;
            font-size: 13px !important;
            transition: all 0.2s;
            width: 100% !important;
            box-sizing: border-box;
            margin: 0 !important;
        }
        .swal2-input:focus { border-color: #1B3A5C !important; box-shadow: 0 0 0 3px rgba(27, 58, 92, 0.1); outline: none; }
        .swal2-input::placeholder { color: #5B6B7C !important; opacity: 1; }
        .swal2-actions { gap: 0.75rem; margin-top: 1.5rem; display: flex; justify-content: center; padding: 0; margin-left: 0; margin-right: 0; margin-bottom: 0; }
        .swal2-confirm, .swal2-cancel {
            flex: 1; max-width: 200px; margin: 0 !important; padding: 0.7rem 1.5rem !important;
            border-radius: 8px; font-weight: 600; font-size: 13px; transition: all 0.2s; min-width: 0; height: auto;
        }
        .swal2-confirm { background: #1B3A5C !important; color: #fff !important; border: none; }
        .swal2-confirm:hover { background: #14283F !important; box-shadow: 0 4px 12px rgba(27, 58, 92, 0.3); }
        .swal2-confirm:focus { outline: none; box-shadow: 0 0 0 3px rgba(27, 58, 92, 0.2); }
        .swal2-cancel { background: #DCE1E7 !important; color: #16202B !important; border: 1px solid #DCE1E7; }
        .swal2-cancel:hover { background: rgba(27, 58, 92, 0.05) !important; border-color: #1B3A5C; color: #1B3A5C !important; }
        .swal2-cancel:focus { outline: none; box-shadow: 0 0 0 3px rgba(27, 58, 92, 0.1); }

        body.dark-mode .swal2-popup { background: #171F28 !important; border-color: #2A343E; box-shadow: 0 10px 40px rgba(0, 0, 0, 0.4); }
        body.dark-mode .swal2-title { color: #E7ECF1 !important; }
        body.dark-mode .swal2-html-container, body.dark-mode .swal2-html-container * { color: #E7ECF1 !important; }
        /* The two rules above force every swal2-html-container descendant to
           the theme's text color !important (kept modal copy legible against
           SweetAlert2's own default gray) — but that also flattens the white
           avatar-initials text to the same dark navy, making it unreadable
           against the initials' own colored circle (worst on the manager's
           navy background, since navy-on-navy is nearly invisible — see
           Manage Team Members). Both .team2-avatar/-lg already default to
           white for exactly this reason; just need higher specificity than
           the "*" rule above to actually win here. */
        .swal2-html-container .team2-avatar,
        .swal2-html-container .team2-avatar-lg { color: #fff !important; }
        /* Same problem, more places than just the avatars: the role text
           under a name, the DOL chips, "Remove from engagement", and Save
           Changes (var(--card) text meant to sit on a navy button — forced
           navy-on-navy is unreadable, not just off-color) were all quietly
           losing their intended color to the rule above too. Rather than
           write one more ".swal2-html-container .foo { color: ... !important }"
           per element (and inevitably miss the next one), anything in this
           panel that needs its own color sets it via --fg instead of color
           directly and picks this rule up once. */
        .swal2-html-container .team3-fg { color: var(--fg) !important; }
        body.dark-mode .swal2-input, body.dark-mode select.swal2-input, body.dark-mode textarea.swal2-input {
            background: #10161D !important; border-color: #2A343E !important; color: #E7ECF1 !important;
        }
        body.dark-mode .swal2-input:focus { border-color: #6E9FCB !important; box-shadow: 0 0 0 3px rgba(110, 159, 203, 0.15); }
        body.dark-mode .swal2-input::placeholder { color: #93A1AF !important; }
        body.dark-mode .swal2-confirm { background: #6E9FCB !important; color: #10161D !important; }
        body.dark-mode .swal2-confirm:hover { background: #8CB4D8 !important; box-shadow: 0 4px 12px rgba(110, 159, 203, 0.3); }
        body.dark-mode .swal2-confirm:focus { box-shadow: 0 0 0 3px rgba(110, 159, 203, 0.25); }
        body.dark-mode .swal2-cancel { background: #2A343E !important; color: #E7ECF1 !important; border-color: #2A343E; }
        body.dark-mode .swal2-cancel:hover { background: rgba(110, 159, 203, 0.12) !important; border-color: #6E9FCB; color: #6E9FCB !important; }

        /* ========== ENGAGEMENT DRAWER ========== */
        .drawer-scrim {
            position: fixed; inset: 0; background: rgba(15, 23, 34, 0.44);
            opacity: 1; transition: opacity 0.25s ease; z-index: 140;
        }
        body.dark-mode .drawer-scrim { background: rgba(4, 7, 11, 0.6); }
        .drawer-scrim.hidden { opacity: 0; pointer-events: none; }

        .drawer {
            position: fixed; top: 0; right: 0; bottom: 0; width: min(560px, 100vw);
            background: var(--paper); border-left: 1px solid var(--line);
            box-shadow: -12px 0 40px rgba(20, 30, 45, 0.18);
            z-index: 141; display: flex; flex-direction: column;
            transform: translateX(0); transition: transform 0.3s cubic-bezier(0.22, 1, 0.36, 1);
        }
        body.dark-mode .drawer { box-shadow: -12px 0 40px rgba(0, 0, 0, 0.5); }
        .drawer.closed { transform: translateX(100%); }

        .drawer-header { flex-shrink: 0; background: var(--card); border-bottom: 1px solid var(--line); padding: 1.25rem 1.5rem 1.1rem; }
        .drawer-header-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 0.75rem; }
        .drawer-badge.b-type { background: color-mix(in srgb, var(--ink) 12%, transparent); color: var(--ink); }
        .drawer-eng-id { font-size: 11.5px; font-weight: 700; letter-spacing: 0.05em; color: var(--text-muted); font-variant-numeric: tabular-nums; margin-bottom: 0.35rem; }
        .drawer-client-name { font-size: 20px; font-weight: 700; letter-spacing: -0.01em; line-height: 1.25; margin: 0; overflow-wrap: anywhere; }
        .drawer-close-btn { flex-shrink: 0; width: 34px; height: 34px; border-radius: 8px; border: 1px solid var(--line); background: var(--card); color: var(--text-muted); display: flex; align-items: center; justify-content: center; cursor: pointer; font-size: 16px; }
        .drawer-close-btn:hover { border-color: var(--line-strong); color: var(--text); background: var(--paper); }

        .drawer-badge-row { display: flex; flex-wrap: wrap; gap: 0.4rem; margin-top: 0.6rem; align-items: center; }
        .drawer-badge { font-size: 11px; font-weight: 700; padding: 0.3rem 0.6rem; border-radius: 6px; letter-spacing: 0.01em; }
        .drawer-badge.b-repeat { background: color-mix(in srgb, var(--ink) 12%, transparent); color: var(--ink); }

        .drawer-status-wrap { position: relative; display: inline-flex; }
        .drawer-status-badge { border: none; cursor: pointer; font-family: inherit; display: inline-flex; align-items: center; gap: 5px; }
        .drawer-status-badge:hover { filter: brightness(1.1); }
        .drawer-status-badge .bi-chevron-down { font-size: 9px; opacity: 0.75; }
        .drawer-status-popover {
            position: absolute; top: calc(100% + 6px); left: 0; background: var(--card); border: 1px solid var(--line);
            border-radius: 10px; box-shadow: 0 10px 28px rgba(0,0,0,0.18); padding: 0.35rem; width: 168px; z-index: 20;
            display: none;
        }
        .drawer-status-popover.open { display: block; }
        .drawer-status-popover-item { display: flex; align-items: center; gap: 0.55rem; padding: 0.5rem 0.6rem; border-radius: 7px; font-size: 12.5px; font-weight: 600; cursor: pointer; color: var(--text); }
        .drawer-status-popover-item:hover { background: var(--paper); }
        .drawer-status-popover-item.current { background: color-mix(in srgb, var(--ink) 8%, transparent); }
        .drawer-status-popover-item .dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
        .drawer-status-popover-item .check { margin-left: auto; font-size: 13px; color: var(--ink); opacity: 0; }
        .drawer-status-popover-item.current .check { opacity: 1; }

        .drawer-header-actions { display: flex; gap: 0.5rem; margin-top: 1rem; }
        .drawer-btn { font-size: 12.5px; font-weight: 600; padding: 0.5rem 0.85rem; border-radius: 7px; border: 1px solid var(--line); background: var(--card); color: var(--text-muted); cursor: pointer; display: inline-flex; align-items: center; gap: 0.4rem; }
        .drawer-btn:hover { border-color: var(--line-strong); color: var(--text); }
        .drawer-btn.drawer-btn-primary { background: var(--ink); border-color: var(--ink); color: #fff; }
        .drawer-btn.drawer-btn-primary:hover { background: color-mix(in srgb, var(--ink) 85%, black); }
        .drawer-btn.drawer-btn-danger:hover { border-color: var(--critical); color: var(--critical); }

        .drawer-body { flex: 1; overflow-y: auto; padding: 1.35rem 1.5rem 2.5rem; }

        .drawer-section { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 1.1rem 1.25rem; margin-bottom: 0.85rem; }
        .drawer-section-head { display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.85rem; }
        .drawer-section-title { font-size: 11.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); display: flex; align-items: center; gap: 0.45rem; }
        .drawer-section-title .dot { width: 6px; height: 6px; border-radius: 50%; }
        .drawer-setup-banner { display: flex; align-items: flex-start; gap: 0.6rem; padding: 0.75rem 0.9rem; margin-bottom: 1.1rem; background: color-mix(in srgb, var(--caution) 10%, transparent); border: 1px solid color-mix(in srgb, var(--caution) 30%, transparent); border-radius: 10px; font-size: 12.5px; color: var(--text); }
        .drawer-setup-banner i { color: var(--caution); font-size: 15px; margin-top: 1px; flex-shrink: 0; }
        .drawer-setup-banner b { font-weight: 700; }
        .drawer-link-btn { font-size: 12px; font-weight: 600; color: var(--ink); background: none; border: none; cursor: pointer; padding: 0; }
        .drawer-link-btn:hover { text-decoration: underline; }
        .drawer-link-btn-danger { color: var(--critical); }
        .drawer-planning-doc-row { display: flex; align-items: center; gap: 0.9rem; margin-bottom: 0.9rem; }
        /* Planning docs window: above the drawer (141), below the full-size viewer (300) so a thumbnail opens on top of it. */
        .mtg-modal-scrim.docs-modal-scrim { z-index: 250; }
        .docs-modal-box { max-width: 460px; }
        .docs-list { display: flex; flex-direction: column; gap: 0.55rem; }
        .docs-row { display: flex; align-items: center; gap: 0.8rem; padding: 0.55rem 0.65rem; border: 1px solid var(--line); border-radius: 9px; }
        .docs-row.confirming { background: color-mix(in srgb, var(--critical) 7%, transparent); border-color: color-mix(in srgb, var(--critical) 35%, transparent); }
        .docs-thumb { width: 54px; height: 40px; object-fit: cover; border-radius: 6px; border: 1px solid var(--line); background: var(--paper); cursor: zoom-in; flex-shrink: 0; }
        .docs-name { flex: 1; min-width: 0; font-size: 12.5px; font-weight: 700; }
        .docs-actions { display: flex; gap: 0.4rem; flex-shrink: 0; }
        .docs-confirm-text { flex: 1; min-width: 0; font-size: 12px; font-weight: 600; }
        .docs-empty { font-size: 12.5px; color: var(--text-muted); text-align: center; padding: 1.1rem 0; }
        .mtg-btn-sm { padding: 5px 11px; font-size: 11.5px; }
        .mtg-btn.mtg-btn-danger { color: var(--critical); }

        .doc-lightbox-scrim {
            position: fixed; inset: 0; background: rgba(10, 15, 22, 0.85); z-index: 300;
            display: none; align-items: center; justify-content: center; padding: 3rem 2rem;
        }
        .doc-lightbox-scrim.open { display: flex; }
        .doc-lightbox-img { max-width: 100%; max-height: 100%; border-radius: 8px; box-shadow: 0 20px 60px rgba(0,0,0,0.5); }
        .doc-lightbox-close {
            position: fixed; top: 1.5rem; right: 1.5rem; width: 40px; height: 40px; border-radius: 50%;
            border: none; background: var(--card); color: var(--text); font-size: 17px; cursor: pointer;
            display: flex; align-items: center; justify-content: center; box-shadow: 0 4px 16px rgba(0,0,0,0.3);
        }
        .doc-lightbox-close:hover { background: var(--line); }

        .drawer-info-grid, .drawer-details-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem 1.25rem; }
        .drawer-info-item { min-width: 0; }
        .drawer-info-label { font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--text-muted); margin-bottom: 0.2rem; }
        .drawer-info-value { font-size: 13.5px; font-weight: 600; color: var(--text); overflow-wrap: anywhere; }
        .drawer-info-sub { font-size: 11px; font-weight: 500; color: var(--text-muted); margin-top: 0.15rem; }
        .drawer-tz-now { display: flex; flex-wrap: wrap; align-items: center; gap: 0.3rem 0.5rem; margin-top: 0.3rem; }
        .drawer-tz-time { font-size: 12px; font-weight: 600; color: var(--text-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
        .drawer-tz-rel { font-size: 10.5px; font-weight: 600; padding: 1px 7px; border-radius: 999px; background: rgba(100,116,139,.14); color: var(--text-muted); white-space: nowrap; }
        .drawer-tz-rel.same { background: rgba(16,185,129,.14); color: #059669; }
        .drawer-info-value.muted { font-weight: 500; color: var(--text-muted); }
        .drawer-detail-scope { grid-column: 1 / -1; }
        .drawer-detail-scope .drawer-info-value { line-height: 1.5; font-weight: 500; font-size: 13px; color: var(--text-muted); white-space: pre-line; }

        /* ---------- Time: hours logged against the engagement (engagement_time_entries) ---------- */
        .time-summary { display: flex; align-items: baseline; gap: 0.4rem; flex-wrap: wrap; }
        .time-total { font-size: 1.7rem; font-weight: 800; letter-spacing: -0.02em; color: var(--ink); }
        .time-unit, .time-budget { font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
        .time-bar { height: 6px; background: var(--line); border-radius: 6px; margin: 0.5rem 0 0.9rem; overflow: hidden; }
        .time-bar i { display: block; height: 100%; background: var(--good); border-radius: 6px; }
        .time-bar i.over { background: var(--caution); }
        .time-empty { color: var(--text-muted); font-size: 13px; padding: 0.4rem 0; }
        .time-entry { display: flex; align-items: center; gap: 0.75rem; padding: 0.55rem 0; border-top: 1px solid var(--line); }
        .time-entry-date { flex: none; width: 5.2rem; font-size: 12.5px; font-weight: 600; color: var(--text-muted); }
        .time-entry-hrs { flex: none; width: 3.4rem; font-weight: 700; color: var(--ink); }
        .time-entry-main { flex: 1; min-width: 0; font-size: 13px; }
        .time-entry-note { color: var(--ink); overflow-wrap: anywhere; }
        .time-entry-by { color: var(--text-muted); font-size: 11.5px; }
        .time-tag { display: inline-block; font-size: 10.5px; font-weight: 700; padding: 1px 6px; border-radius: 6px; background: var(--line); color: var(--text-muted); margin-left: 4px; }
        .time-icon-btn { border: 0; background: transparent; color: var(--text-muted); cursor: pointer; padding: 4px 6px; border-radius: 6px; }
        .time-icon-btn:hover { background: var(--line); color: var(--ink); }
        /* Add / Edit time window. Spacing comes from grid gaps: the global .swal2-input rule sets
           margin: 0 !important, so inline margins on the inputs never applied (that is what made
           the old form look jammed together). */
        .time-modal-popup { max-width: 460px !important; }
        .time-form { display: grid; gap: 18px; text-align: left; }
        .time-form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        .time-field { display: grid; gap: 7px; min-width: 0; }
        .swal2-html-container .time-form .time-lbl { font-size: 11.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted) !important; }
        .swal2-html-container .time-form .time-lbl small { text-transform: none; letter-spacing: 0; font-weight: 500; }
        .time-form .swal2-input, .time-form select.swal2-input { height: 42px !important; font-size: 14px !important; }
        .time-form input[type=number]::-webkit-outer-spin-button,
        .time-form input[type=number]::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .time-form input[type=number] { -moz-appearance: textfield; }
        .time-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .swal2-html-container .time-form .time-chip { border: 1px solid var(--line); background: var(--paper); color: var(--text) !important; border-radius: 16px; padding: 4px 12px; font-size: 12.5px; font-weight: 600; font-family: inherit; cursor: pointer; }
        .swal2-html-container .time-form .time-chip:hover { border-color: var(--line-strong); background: var(--card); }
        .swal2-html-container .time-form .time-chip.on { background: var(--ink); border-color: var(--ink); color: var(--card) !important; }


        /* ---------- Notes & Meetings: a running log fed by 4 buttons,
           replacing the old single eng_notes textarea + the old per-person
           independence popup. Ported from the mockup Garrett approved. ---------- */
        .mtg-actions { display: flex; flex-wrap: nowrap; gap: 0.4rem; margin-bottom: 1rem; overflow-x: auto; padding-bottom: 2px; }
        .mtg-action-btn { display: flex; align-items: center; gap: 5px; padding: 6px 9px; border-radius: 20px; border: 1px solid var(--line); background: var(--paper); color: var(--text); font-size: 11px; font-weight: 600; cursor: pointer; font-family: inherit; white-space: nowrap; flex-shrink: 0; }
        .mtg-action-btn:hover { border-color: var(--line-strong); }
        .mtg-action-btn.t-planning { color: var(--manager); }
        .mtg-action-btn.t-client { color: var(--senior); }
        .mtg-action-btn.t-weekly { color: var(--staff); }
        .mtg-action-btn.t-general { color: var(--text-muted); }

        .note-log { display: flex; flex-direction: column; }
        .note-entry { display: flex; gap: 0.75rem; padding: 0.85rem 0; border-bottom: 1px solid var(--line); }
        .note-entry:last-child { border-bottom: none; padding-bottom: 0; }
        .note-entry:first-child { padding-top: 0; }
        .note-type-rail { width: 3px; align-self: stretch; border-radius: 2px; flex-shrink: 0; }
        .note-entry.t-planning .note-type-rail { background: var(--manager); }
        .note-entry.t-client .note-type-rail { background: var(--senior); }
        .note-entry.t-weekly .note-type-rail { background: var(--staff); }
        .note-entry.t-general .note-type-rail { background: var(--line-strong); }
        .note-entry.t-inbox .note-type-rail { background: var(--caution); }
        .note-entry-body { flex: 1; min-width: 0; }
        .note-entry-head { display: flex; align-items: baseline; gap: 0.5rem; margin-bottom: 0.3rem; flex-wrap: wrap; }
        .note-scope-tag { font-size: 10.5px; font-weight: 700; color: var(--text-muted); display: inline-flex; align-items: center; gap: 4px; background: var(--paper); border: 1px solid var(--line); border-radius: 10px; padding: 1px 8px; }
        .drawer-client-strip { margin: 0 0 1rem; padding: 0.75rem 0.9rem; border: 1px solid var(--line); border-radius: 10px; background: var(--paper); }
        .drawer-client-label { display: flex; align-items: center; gap: 0.45rem; margin-bottom: 0.55rem; font-size: 11px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); }
        .drawer-client-label .n { font-weight: 600; letter-spacing: 0; text-transform: none; }
        .drawer-client-chips { display: flex; flex-wrap: wrap; gap: 0.4rem; }
        .drawer-client-chip { font-family: inherit; font-size: 12px; font-weight: 600; padding: 5px 12px; border-radius: 16px; border: 1px solid var(--line); background: var(--card); color: var(--text); cursor: pointer; }
        .drawer-client-chip:hover { border-color: var(--line-strong); }
        .drawer-client-chip.current { background: var(--ink); color: var(--card); border-color: var(--ink); cursor: default; }
        .mtg-scope { margin-top: 1.1rem; }
        .mtg-scope-seg { display: inline-flex; flex-wrap: wrap; background: var(--paper); border-radius: 8px; padding: 2px; gap: 2px; border: 1px solid var(--line); }
        .mtg-scope-seg button { border: none; background: transparent; padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; color: var(--text-muted); cursor: pointer; font-family: inherit; }
        .mtg-scope-seg button.active { background: var(--card); color: var(--text); box-shadow: 0 1px 2px rgba(0,0,0,0.14); }
        .mtg-scope-hint { font-size: 11.5px; color: var(--text-muted); margin-top: 0.45rem; }
        .note-type-label { font-size: 11px; font-weight: 700; display: inline-flex; align-items: center; gap: 4px; }
        .note-entry.t-planning .note-type-label { color: var(--manager); }
        .note-entry.t-client .note-type-label { color: var(--senior); }
        .note-entry.t-weekly .note-type-label { color: var(--staff); }
        .note-entry.t-inbox .note-type-label { color: var(--caution); }
        .note-entry.t-general .note-type-label { color: var(--text-muted); }
        .note-meta { font-size: 11px; color: var(--text-muted); }
        .note-edited { font-style: italic; }
        .note-edit-btn { margin-left: auto; border: none; background: transparent; color: var(--text-muted); cursor: pointer; font-size: 13px; padding: 2px 6px; border-radius: 6px; line-height: 1; opacity: 0.55; }
        .note-entry:hover .note-edit-btn, .note-edit-btn:focus-visible { opacity: 1; }
        .note-edit-btn:hover { color: var(--text); background: var(--paper); }
        .note-text { font-size: 13px; line-height: 1.55; color: var(--text); white-space: pre-line; }
        .note-indep-summary { display: flex; flex-wrap: wrap; gap: 0.4rem; margin-top: 0.55rem; }
        .note-indep-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 20px; background: var(--paper); border: 1px solid var(--line); color: var(--text-muted); }
        .note-indep-chip.yes { color: var(--good); border-color: color-mix(in srgb, var(--good) 35%, var(--line)); }
        .note-indep-chip.no { color: var(--critical); border-color: color-mix(in srgb, var(--critical) 35%, var(--line)); }
        .note-empty { text-align: center; padding: 1.4rem 1rem; color: var(--text-muted); font-size: 12.5px; }

        /* ---------- meeting-note modals: same scrim/card conventions as
           the new-engagement wizard, namespaced separately since these
           live inside the drawer rather than on the page body ---------- */
        .mtg-modal-scrim { position: fixed; inset: 0; background: rgba(10,14,20,0.5); z-index: 500; display: flex; align-items: center; justify-content: center; padding: 1.5rem; opacity: 0; pointer-events: none; transition: opacity 0.15s ease; }
        .mtg-modal-scrim.open { opacity: 1; pointer-events: auto; }
        .mtg-modal-box { background: var(--card); border: 1px solid var(--line); border-radius: 14px; width: 100%; max-width: 520px; max-height: 86vh; display: flex; flex-direction: column; box-shadow: 0 24px 64px rgba(0,0,0,0.28); transform: translateY(8px); transition: transform 0.15s ease; }
        .mtg-modal-scrim.open .mtg-modal-box { transform: translateY(0); }
        .mtg-modal-header { display: flex; align-items: flex-start; gap: 0.75rem; padding: 1.2rem 1.4rem 1rem; border-bottom: 1px solid var(--line); }
        .mtg-modal-header-icon { width: 36px; height: 36px; border-radius: 9px; display: flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0; }
        .mtg-modal-header-text h3 { font-size: 15px; font-weight: 700; margin: 0; }
        .mtg-modal-header-text p { font-size: 11.5px; color: var(--text-muted); margin: 2px 0 0; }
        .mtg-modal-close { margin-left: auto; border: none; background: transparent; color: var(--text-muted); cursor: pointer; font-size: 18px; padding: 2px; line-height: 1; flex-shrink: 0; }
        .mtg-modal-close:hover { color: var(--text); }
        .mtg-modal-body { overflow-y: auto; padding: 1.2rem 1.4rem; }
        .mtg-modal-footer { display: flex; justify-content: flex-end; gap: 0.6rem; padding: 1rem 1.4rem; border-top: 1px solid var(--line); }
        .mtg-textarea { width: 100%; min-height: 110px; padding: 0.7rem 0.8rem; border: 1px solid var(--line); border-radius: 8px; background: var(--paper); color: var(--text); font-size: 13.5px; font-family: inherit; resize: vertical; }
        .mtg-textarea:focus { outline: none; border-color: var(--ink); box-shadow: 0 0 0 3px color-mix(in srgb, var(--ink) 14%, transparent); }
        .mtg-field-label { display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.3px; }
        .mtg-indep-section { margin-top: 1.3rem; }
        .mtg-indep-list { display: flex; flex-direction: column; gap: 0.5rem; }
        .mtg-indep-row { display: flex; align-items: center; gap: 0.7rem; padding: 0.55rem 0.6rem; border: 1px solid var(--line); border-radius: 9px; }
        .mtg-indep-avatar { width: 30px; height: 30px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700; color: var(--card); flex-shrink: 0; }
        .mtg-indep-name-wrap { flex: 1; min-width: 0; }
        .mtg-indep-name { font-size: 12.5px; font-weight: 700; }
        .mtg-indep-role { font-size: 10px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.03em; }
        .mtg-indep-segmented { display: flex; background: var(--paper); border-radius: 7px; padding: 2px; gap: 2px; border: 1px solid var(--line); flex-shrink: 0; }
        .mtg-indep-segmented button { border: none; background: transparent; padding: 5px 9px; border-radius: 5px; font-size: 10.5px; font-weight: 700; color: var(--text-muted); cursor: pointer; font-family: inherit; }
        .mtg-indep-segmented button.active.yes { background: color-mix(in srgb, var(--good) 16%, transparent); color: var(--good); }
        .mtg-indep-segmented button.active.no { background: color-mix(in srgb, var(--critical) 16%, transparent); color: var(--critical); }
        .mtg-indep-segmented button.active.unset { background: var(--card); color: var(--text); }
        .mtg-btn { padding: 8px 16px; border-radius: 7px; font-size: 12.5px; font-weight: 600; cursor: pointer; border: 1px solid var(--line); background: var(--card); color: var(--text); font-family: inherit; }
        .mtg-btn:hover { border-color: var(--line-strong); }
        .mtg-btn-primary { background: var(--ink); border-color: var(--ink); color: var(--card); }
        .mtg-btn-primary:hover { opacity: 0.92; }
        .mtg-btn-primary:disabled { opacity: 0.5; cursor: not-allowed; }

        .drawer-team-lead-row { display: flex; align-items: center; gap: 0.65rem; padding: 0.5rem 0.6rem; background: color-mix(in srgb, var(--manager) 7%, transparent); border-radius: 8px; margin-bottom: 0.6rem; }
        .drawer-avatar { width: 30px; height: 30px; border-radius: 8px; color: #fff; font-weight: 700; font-size: 11.5px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .drawer-lead-name { font-size: 13.5px; font-weight: 700; }
        .drawer-lead-role { font-size: 10px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--manager); }
        .drawer-hours-badge { font-size: 10px; font-weight: 700; color: var(--text-muted); background: var(--paper); border: 1px solid var(--line); padding: 2px 7px; border-radius: 20px; white-space: nowrap; }

        .drawer-role-group-label { font-size: 10px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--text-muted); margin: 0.5rem 0 0.35rem; }
        .drawer-member-row { display: flex; align-items: flex-start; gap: 0.6rem; padding: 0.4rem 0.2rem; border-top: 1px solid var(--line); }
        .drawer-role-group:first-child .drawer-member-row:first-child { border-top: none; }
        .drawer-member-row .drawer-avatar { width: 26px; height: 26px; font-size: 10.5px; }
        .drawer-member-info { flex: 1; min-width: 0; }
        .drawer-independence-badge { margin-left: auto; flex-shrink: 0; display: flex; font-size: 17px; line-height: 1; color: var(--line-strong); }
        .drawer-independence-badge.yes { color: var(--good); }
        .drawer-independence-badge.no { color: var(--critical); }
        .drawer-member-name { font-size: 13px; font-weight: 600; }
        .drawer-dol-lines { margin-top: 0.25rem; }
        .drawer-dol-line { display: flex; align-items: baseline; gap: 0.4rem; font-size: 11.5px; margin-bottom: 0.15rem; flex-wrap: wrap; }
        .drawer-dol-line .drawer-dol-audit-label { font-weight: 700; color: var(--text-muted); width: 46px; flex-shrink: 0; }
        .drawer-dol-chip { display: inline-flex; background: color-mix(in srgb, var(--ink) 10%, transparent); color: var(--ink); font-weight: 700; padding: 0.1rem 0.4rem; border-radius: 4px; font-size: 10.5px; }
        .drawer-dol-chip.t-soc2 { background: color-mix(in srgb, var(--senior) 12%, transparent); color: var(--senior); }
        .drawer-dol-chips-wrap { display: flex; flex-wrap: wrap; gap: 0.3rem; }
        .drawer-no-dol { font-size: 11.5px; color: var(--text-muted); font-style: italic; }
        .drawer-team-empty { padding: 1rem; text-align: center; color: var(--text-muted); font-size: 12.5px; font-style: italic; }

        .drawer-timeline-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem 1rem; }
        .drawer-tl-item { display: flex; align-items: center; gap: 0.55rem; padding: 0.4rem 0; cursor: pointer; border-radius: 6px; }
        .drawer-tl-item:hover { background: var(--paper); }
        .drawer-tl-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; background: var(--line-strong); }
        .drawer-tl-dot.done { background: var(--good); }
        .drawer-tl-dot.overdue { background: var(--critical); }
        .drawer-tl-info { min-width: 0; }
        .drawer-tl-label { font-size: 10.5px; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: var(--text-muted); }
        .drawer-tl-date { font-size: 12.5px; font-weight: 600; color: var(--text); font-variant-numeric: tabular-nums; }
        .drawer-tl-date.overdue { color: var(--critical); }
        .drawer-tl-date.empty { color: var(--text-muted); font-weight: 500; }
        .drawer-tl-done { margin-left: auto; flex-shrink: 0; padding-left: 0.75rem; font-size: 11.5px; color: var(--text-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
        .drawer-ck-roc { font-size: 11.5px; color: var(--text-muted); margin-bottom: 0.55rem; }
        .drawer-ck-roc b { color: var(--text); font-weight: 700; }
        .drawer-ck-roc .overdue { color: var(--critical); font-weight: 700; }
        .drawer-ck-roc .soon { color: var(--caution); font-weight: 700; }
        .drawer-ck-roc .done { color: var(--good); font-weight: 700; }
        .drawer-ck-summary { display: flex; align-items: center; gap: 0.7rem; margin-bottom: 0.4rem; font-size: 11.5px; font-weight: 600; color: var(--text-muted); font-variant-numeric: tabular-nums; }
        .drawer-ck-bar { flex: 1; height: 5px; border-radius: 3px; background: var(--line); overflow: hidden; }
        .drawer-ck-bar span { display: block; height: 100%; background: var(--good); border-radius: 3px; }
        .drawer-ck-phase { display: flex; justify-content: space-between; margin: 0.85rem 0 0.2rem; font-size: 10.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--text-muted); }
        .drawer-ck-phase .n { font-weight: 600; letter-spacing: 0; }
        .drawer-ck-item { display: flex; align-items: center; gap: 0.65rem; padding: 0.38rem 0.35rem; border-radius: 6px; cursor: pointer; }
        .drawer-ck-item:hover { background: var(--paper); }
        .drawer-ck-box { width: 16px; height: 16px; border-radius: 4px; border: 1.5px solid var(--line-strong); display: flex; align-items: center; justify-content: center; font-size: 11px; color: transparent; flex-shrink: 0; }
        .drawer-ck-item.done .drawer-ck-box { background: var(--good); border-color: var(--good); color: var(--card); }
        .drawer-ck-label { flex: 1; font-size: 12.5px; font-weight: 600; color: var(--text); }
        .drawer-ck-item.done .drawer-ck-label { color: var(--text-muted); }
        .drawer-ck-date { font-size: 11.5px; font-weight: 600; color: var(--text-muted); font-variant-numeric: tabular-nums; }
        .drawer-addck-row { margin-top: 0.85rem; padding-top: 0.85rem; border-top: 1px solid var(--line); }
        .drawer-tl-hint { font-size: 10.5px; color: var(--text-muted); margin-top: 0.75rem; }

        /* Moving between a client's engagements: the old one fades out, the new one's
           sections rise in one after another. Opening from the list uses the same entrance. */
        #drawerHeadText, .drawer-body { transition: opacity 0.14s ease, transform 0.14s ease; }
        #drawerHeadText.is-leaving, .drawer-body.is-leaving { opacity: 0; transform: translateY(-4px); }
        @keyframes drawerSectionIn { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: none; } }
        .drawer-body.is-entering > *, #drawerHeadText.is-entering { animation: drawerSectionIn 0.34s cubic-bezier(0.2, 0.7, 0.2, 1) both; animation-delay: calc(var(--i, 0) * 45ms); }
        @media (prefers-reduced-motion: reduce) {
            #drawerHeadText, .drawer-body { transition: none; }
            .drawer-body.is-entering > *, #drawerHeadText.is-entering { animation: none; }
        }

        .drawer-tl-item.is-saving { opacity: 0.6; transition: opacity 0.15s; }
        @keyframes tlFlash { 0% { background: color-mix(in srgb, var(--ink) 16%, transparent); } 100% { background: transparent; } }
        .drawer-tl-item.just-changed, .drawer-ck-item.just-changed { animation: tlFlash 1.4s ease-out; border-radius: 8px; }
        @media (prefers-reduced-motion: reduce) { .drawer-tl-item.just-changed, .drawer-ck-item.just-changed { animation: none; } }

        .drawer-loading { padding: 3rem 1rem; text-align: center; color: var(--text-muted); font-size: 13px; }

        @media (max-width: 640px) {
            .drawer { width: 100vw; }
            .drawer-info-grid, .drawer-details-grid, .drawer-timeline-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>

<!-- ========== HEADER ========== -->
<div class="top-header">
    <div class="header-inner">
        <a href="dashboard.php" class="brand" title="Engagement Tracker">
            <span class="brand-icon">ET</span>
            <span class="brand-mark">Engagement Tracker</span>
        </a>

        <label class="hdr-search">
            <i class="bi bi-search" aria-hidden="true"></i>
            <span class="sr-only">Search engagements</span>
            <input type="search" id="searchInput" placeholder="Search engagements (comma for more)" title="Type 3+ letters. Add a comma to search for another engagement too, e.g. pay, pcmi" autocomplete="off">
            <kbd title="Press / to search">/</kbd>
        </label>

        <div class="header-right">
            <button type="button" class="hdr-due" onclick="openDuePopup()" aria-label="What's due<?php echo $dueItemsTotal ? ': ' . $dueItemsTotal . ' item' . ($dueItemsTotal === 1 ? '' : 's') : ''; ?>">
                <i class="bi bi-list-check" aria-hidden="true"></i>
                <span class="hdr-label">What's due</span>
                <?php if ($dueItemsTotal > 0): ?>
                <span class="hdr-badge <?php echo $dueItemsOverdue > 0 ? 'overdue' : 'upcoming'; ?>"><?php echo $dueItemsTotal; ?></span>
                <?php endif; ?>
            </button>
            <a href="notes.php" class="hdr-due" aria-label="Notes<?php echo $inboxUnread ? ': ' . $inboxUnread . ' unread' : ''; ?>">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                <span class="hdr-label">Notes</span>
                <?php if ($inboxUnread > 0): ?>
                <span class="hdr-badge upcoming"><?php echo $inboxUnread; ?></span>
                <?php endif; ?>
            </a>
            <a href="time.php" class="hdr-due" aria-label="Time: hours by engagement and task, week by week">
                <i class="bi bi-clock" aria-hidden="true"></i>
                <span class="hdr-label">Time</span>
            </a>
            <button type="button" class="btn-new-engagement">
                <i class="bi bi-plus-lg" aria-hidden="true"></i><span class="hdr-label">Onboard Client</span>
            </button>
            <span class="hdr-sep" aria-hidden="true"></span>

            <div class="profile-section">
                <button type="button" class="profile-wrapper" id="profileToggle" aria-haspopup="true" aria-expanded="false" aria-label="Account menu, <?php echo htmlspecialchars($_SESSION['name'] ?? ''); ?>">
                    <span class="profile-btn"><?php echo $initials; ?></span>
                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="profile-dropdown" id="profileDropdown">
                    <div class="profile-dropdown-header">
                        <div class="profile-dropdown-avatar"><?php echo $initials; ?></div>
                        <div>
                            <div class="profile-dropdown-name"><?php echo htmlspecialchars($_SESSION['name'] ?? ''); ?></div>
                            <div class="profile-dropdown-email"><?php echo htmlspecialchars($roleLabel); ?></div>
                        </div>
                    </div>
                    <div class="profile-dropdown-menu">
                        <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'super_admin'], true)): ?>
                        <a href="settings.php" class="profile-dropdown-item">
                            <i class="bi bi-gear"></i> Settings
                        </a>
                        <?php endif; ?>
                        <button type="button" class="profile-dropdown-item" id="darkModeItem">
                            <i class="bi bi-moon"></i> Dark mode
                            <span class="profile-dropdown-state" id="darkModeState">Off</span>
                        </button>
                        <div class="profile-dropdown-sep" aria-hidden="true"></div>
                        <a href="<?php echo BASE_URL . '/auth/logout.php'; ?>" class="profile-dropdown-item logout">
                            <i class="bi bi-box-arrow-right"></i> Log Out
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<datalist id="clientNames">
<?php foreach ($clientNames as $c): ?>
    <option value="<?php echo htmlspecialchars($c); ?>">
<?php endforeach; ?>
</datalist>

<!-- ========== MAIN CONTENT ========== -->
<div class="main-container">

    <div class="page-head">
        <div>
            <h1>Engagements</h1>
            <p class="page-sub"><?php echo $activeCount; ?> active</p>
        </div>
    </div>

    <hr class="rule">

    <div class="stat-row">
            <div class="stat-card"><div><div class="value"><?php echo $activeCount; ?></div><div class="label">Total Active</div></div></div>
            <div class="stat-card <?php echo $attentionCount ? 'stat-card--setup' : ''; ?>"><div><div class="value"><?php echo $attentionCount; ?></div><div class="label">Needs Attention</div></div></div>
            <div class="stat-card <?php echo $dueSoonCount ? 'stat-card--attention' : ''; ?>"><div><div class="value"><?php echo $dueSoonCount; ?></div><div class="label">Due Soon</div></div></div>
            <?php if (!empty($statusCounts)): ?>
            <div class="dist-card">
                <div class="dist-bar">
                    <?php foreach ($statusCounts as $status => $count): ?>
                        <div class="dist-seg" style="width:<?php echo ($count / $activeCount) * 100; ?>%; background:var(<?php echo $statusMeta[$status]['var']; ?>);"></div>
                    <?php endforeach; ?>
                </div>
                <div class="dist-legend">
                    <?php foreach ($statusCounts as $status => $count): ?>
                        <div class="dist-legend-item">
                            <span class="dot" style="background:var(<?php echo $statusMeta[$status]['var']; ?>)"></span>
                            <b><?php echo $count; ?></b>&nbsp;<?php echo $statusMeta[$status]['label']; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
    </div>

    <div class="toolbar">
        <div class="toolbar-flags">
            <button class="attention-link attention-link--setup" id="attentionLink">
                <span class="swatch"></span>
                <span><?php echo $attentionCount; ?> need attention</span>
            </button>
            <button class="attention-link" id="dueSoonLink">
                <span class="swatch"></span>
                <span><?php echo $dueSoonCount; ?> due soon</span>
            </button>
        </div>
        <div class="result-note" id="resultNote"></div>
    </div>

    <?php if (empty($engagements)): ?>
        <div class="empty-state" id="emptyState">No engagements found. Onboard a client to get started.</div>
    <?php else: ?>
        <div class="list-head">
            <span class="lh-tick"></span>
            <span class="lh-id">ID</span>
            <span class="lh-main">Client</span>
            <span class="lh-type">Type</span>
            <span class="lh-due">Due</span>
            <span class="lh-actions"></span>
        </div>

        <?php
        $renderRow = function ($eng) use ($timelineLookup, $teamLookup, $statusMeta, $checklistLookup) {
            [$due, $dueState] = getDueInfo($eng['eng_idno'], $timelineLookup, $eng, $checklistLookup);
            $critical = $dueState === 'overdue';
            $tickVar = $statusMeta[$eng['eng_status']]['var'] ?? '--text-muted';
            $dueSoon = in_array($dueState, ['overdue', 'soon', 'archive_ready'], true) ? '1' : '0';
            $setup = getSetupInfo($eng, $teamLookup, $timelineLookup, $checklistLookup);
            $setupFlagHtml = '';
            if ($setup['needs_setup']) {
                // First/most-actionable gap only — the row is a scannable
                // list, not the place to enumerate everything missing (the
                // drawer banner does that once you open the engagement).
                $setupReason = $setup['missing'][0];
                $setupFlagHtml = '<span class="reg-setup-flag"><i class="bi bi-exclamation-triangle-fill"></i> ' . htmlspecialchars($setupReason) . '</span>';
            }
            $searchBlob = strtolower($eng['eng_name'] . ' ' . ($eng['eng_manager'] ?? '') . ' ' . $eng['eng_idno'] . ' ' . ($eng['eng_poc'] ?? '') . ' ' . ($eng['eng_audit_type'] ?? '') . ' ' . ($eng['eng_client'] ?? ''));

            $dueHtml = '<div class="reg-due">&mdash;</div>';
            if ($dueState === 'archive_ready') {
                $dueHtml = '<div class="reg-due archive-ready"><i class="bi bi-archive"></i> Archive Ready</div>';
            } elseif ($due) {
                $fmt = $due->format('M j, Y');
                if ($dueState === 'overdue') {
                    $daysLate = (new DateTime('today'))->diff($due)->days;
                    $dueHtml = '<div class="reg-due overdue">' . $fmt . '<span class="tag">' . $daysLate . 'd late</span></div>';
                } elseif ($dueState === 'soon') {
                    $dueHtml = '<div class="reg-due soon">' . $fmt . '<span class="tag">Due soon</span></div>';
                } else {
                    $dueHtml = '<div class="reg-due">' . $fmt . '</div>';
                }
            }

            // PCI-only: the ROC delivery date (formatted above like any due date), with
            // progress through the checklist under it.
            if (pciChecklistMode($eng) === 'only' && $dueState !== 'archive_ready') {
                $ckDone = count(array_intersect_key($checklistLookup[$eng['eng_idno']] ?? [], pciChecklistSteps()));
                $stepsHtml = '<span class="steps">' . $ckDone . ' of ' . count(pciChecklistSteps()) . ' steps</span>';
                $dueHtml = $due ? preg_replace('#</div>$#', $stepsHtml . '</div>', $dueHtml) : '<div class="reg-due">' . $stepsHtml . '</div>';
            }

            $actions = '<button data-action="archive" title="Archive &amp; Export"><i class="bi bi-archive"></i></button>
                   <button class="danger" data-action="delete" title="Delete"><i class="bi bi-trash"></i></button>';

            $detailPage = 'engagement-details.php';

            echo '<div class="reg-row ' . ($critical ? 'is-critical' : '') . ' ' . ($setup['needs_setup'] ? 'is-needs-setup' : '') . '"'
                . ' data-id="' . htmlspecialchars($eng['eng_idno']) . '"'
                . ' data-detail-href="' . $detailPage . '?id=' . urlencode($eng['eng_idno']) . '"'
                . ' data-search="' . htmlspecialchars($searchBlob) . '"'
                . ' data-due-soon="' . $dueSoon . '"'
                . ' data-needs-setup="' . ($setup['needs_setup'] ? '1' : '0') . '">'
                . '<div class="reg-tick" style="background:var(' . $tickVar . ')"></div>'
                . '<div class="reg-id mono">' . htmlspecialchars($eng['eng_idno']) . '</div>'
                . '<div class="reg-main">'
                . '<div class="reg-name">' . htmlspecialchars($eng['eng_name']) . '</div>'
                . '<div class="reg-sub-row"><div class="reg-sub">' . htmlspecialchars($eng['eng_manager'] ?? 'Unassigned') . '</div>' . $setupFlagHtml . '</div>'
                . '</div>'
                . '<div class="reg-type">' . renderTypeBadges($eng['eng_audit_type']) . '</div>'
                . $dueHtml
                . '<div class="row-actions">' . $actions . '</div>'
                . '</div>';
        };
        ?>

        <?php foreach ($sectionOrder as $status): ?>
                <?php
                    $items = array_filter($engagements, fn($e) => $e['eng_status'] === $status);
                    usort($items, function ($a, $b) use ($timelineLookup, $checklistLookup) {
                        [$dueA, $stateA] = getDueInfo($a['eng_idno'], $timelineLookup, $a, $checklistLookup);
                        [$dueB, $stateB] = getDueInfo($b['eng_idno'], $timelineLookup, $b, $checklistLookup);
                        // Ready-to-archive engagements float to the top of their
                        // section — there's nothing left to do but archive them,
                        // so they're the most actionable thing in the list.
                        $readyA = $stateA === 'archive_ready';
                        $readyB = $stateB === 'archive_ready';
                        if ($readyA !== $readyB) return $readyA ? -1 : 1;
                        if (!$dueA && !$dueB) return 0;
                        if (!$dueA) return 1;
                        if (!$dueB) return -1;
                        return $dueA <=> $dueB;
                    });
                    if (empty($items)) continue;
                ?>
                <div class="section-label">
                    <span class="swatch" style="background:var(<?php echo $statusMeta[$status]['var']; ?>)"></span>
                    <?php echo $statusMeta[$status]['label']; ?>
                    <span class="n">(<?php echo count($items); ?>)</span>
                </div>
                <div class="register">
                    <?php foreach ($items as $eng) $renderRow($eng); ?>
                </div>
            <?php endforeach; ?>
    <?php endif; ?>

</div>

<!-- ========== WHAT'S DUE POPUP ========== -->
<div class="due-popup-scrim" id="duePopupScrim">
    <div class="due-popup">
        <div class="due-popup-header">
            <div>
                <h3>What's Due</h3>
                <div class="due-popup-sub" id="duePopupSub"></div>
            </div>
            <button class="due-popup-close" onclick="closeDuePopup()">&times;</button>
        </div>
        <div class="due-popup-body" id="duePopupBody">
            <div class="due-popup-empty">Loading&hellip;</div>
        </div>
    </div>
</div>

<!-- ========== NEW ENGAGEMENT WIZARD ========== -->
<div class="eng-wizard-scrim" id="engWizardScrim">
    <div class="eng-wizard">
        <div class="eng-wizard-header">
            <div class="eng-wizard-header-top">
                <h3 id="engWizardTitle">Onboard Client</h3>
                <button class="eng-wizard-close" id="engWizardClose" aria-label="Close">&times;</button>
            </div>
            <div class="eng-wizard-steps">
                <button type="button" class="eng-wizard-step active" data-step="1">
                    <div class="eng-wizard-step-bar"></div>
                    <div class="eng-wizard-step-label">1. Basics</div>
                </button>
                <button type="button" class="eng-wizard-step" data-step="2">
                    <div class="eng-wizard-step-bar"></div>
                    <div class="eng-wizard-step-label">2. Audit Scope</div>
                </button>
                <button type="button" class="eng-wizard-step" data-step="3">
                    <div class="eng-wizard-step-bar"></div>
                    <div class="eng-wizard-step-label">3. Team</div>
                </button>
                <button type="button" class="eng-wizard-step" data-step="4">
                    <div class="eng-wizard-step-bar"></div>
                    <div class="eng-wizard-step-label">4. Review</div>
                </button>
            </div>
        </div>

        <div class="eng-wizard-body">
            <!-- Step 1: Basics -->
            <div class="eng-wizard-panel active" data-panel="1">
                <div class="eng-field">
                    <label>Engagement Name <span class="req">*</span></label>
                    <input type="text" id="new_eng_name" class="eng-input" placeholder="Enter engagement name">
                </div>
                <div class="eng-field">
                    <label>Location</label>
                    <input type="text" id="new_eng_location" class="eng-input" placeholder="Enter location">
                </div>
                <div class="eng-field">
                    <label>Client time zone <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--text-muted);">(optional, for setting call times)</span></label>
                    <select id="new_eng_timezone" class="eng-input"></select>
                </div>
                <div class="eng-field">
                    <label>Point of Contact</label>
                    <input type="text" id="new_eng_poc" class="eng-input" placeholder="Enter point of contact">
                </div>
                <div class="eng-field">
                    <label>Client <span style="font-weight:400;text-transform:none;letter-spacing:0;color:var(--text-muted);">(optional: pick an existing one if this is another entity of the same client)</span></label>
                    <input type="text" id="new_eng_client" class="eng-input" list="clientNames" autocomplete="off">
                </div>
                <div class="eng-field">
                    <label>Manager</label>
                    <div class="team2-ac-wrap">
                        <input type="text" id="new_eng_manager_search" class="eng-input" placeholder="Search employees&hellip;" autocomplete="off">
                        <div class="team2-ac-list" id="new_eng_manager_ac_list" style="display:none;"></div>
                    </div>
                    <div class="eng-manager-selected" id="new_eng_manager_selected" style="display:none;"></div>
                </div>
                <div class="eng-field" style="margin-bottom: 0;">
                    <label>Status</label>
                    <div class="eng-segmented" id="new_eng_status_segment">
                        <button type="button" class="active" data-value="planning">Planning</button>
                        <button type="button" data-value="in-progress">In Progress</button>
                        <button type="button" data-value="in-review">In Review</button>
                        <button type="button" data-value="complete">Complete</button>
                    </div>
                </div>
            </div>

            <!-- Step 2: Audit Scope -->
            <div class="eng-wizard-panel" data-panel="2">
                <div class="eng-field">
                    <label>Audit Types (tick every one that applies)</label>
                    <div class="eng-chip-grid">
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="SOC 1"> SOC 1</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="SOC 2"> SOC 2</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="PCI"> PCI</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="HITRUST"> HITRUST</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="FISMA"> FISMA</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="ISO"> ISO</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="HIPAA"> HIPAA</label>
                        <label class="eng-chip"><input type="checkbox" class="new-audit-type-checkbox" value="Pentest"> Pentest</label>
                    </div>
                </div>
                <div id="new_soc_type_section" class="eng-soc-box" style="display: none;">
                    <label style="display: block; margin-bottom: 0.6rem; font-weight: 600; font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.3px;">SOC Type</label>
                    <div class="eng-segmented" id="new_soc_type_segment" style="margin-bottom: 0.9rem;">
                        <button type="button" data-value="Type 1">Type 1</button>
                        <button type="button" data-value="Type 2">Type 2</button>
                        <button type="button" data-value="Readiness Assessment">Readiness Assessment</button>
                    </div>
                    <div id="new_soc_ra_note" style="display: none; font-size: 12px; color: var(--text-muted);">No as-of date or review period for a Readiness Assessment. Evidence is normally taken from the last 90 days.</div>
                    <div id="new_soc_type1_dates" style="display: none;">
                        <div class="eng-field" style="margin-bottom: 0;">
                            <label>As Of Date</label>
                            <input type="date" id="new_soc_as_of_date" class="eng-date">
                        </div>
                    </div>
                    <div id="new_soc_type2_dates" style="display: none; gap: 0.9rem;">
                        <div class="eng-field" style="flex: 1; margin-bottom: 0;">
                            <label>Start Period</label>
                            <input type="date" id="new_soc_start_period" class="eng-date">
                        </div>
                        <div class="eng-field" style="flex: 1; margin-bottom: 0;">
                            <label>End Period</label>
                            <input type="date" id="new_soc_end_period" class="eng-date">
                        </div>
                    </div>
                </div>
                <div id="new_roc_section" class="eng-soc-box" style="display: none;">
                    <div class="eng-field" style="margin-bottom: 0;">
                        <label>ROC Delivery Date</label>
                        <input type="date" id="new_roc_delivery_date" class="eng-date">
                    </div>
                </div>
                <div class="eng-field" style="margin-top: 1.15rem;">
                    <label>Trusted Service Criteria</label>
                    <input type="text" id="new_eng_tsc" class="eng-input" placeholder="Enter TSC">
                </div>
                <div class="eng-field" style="margin-bottom: 0;">
                    <label>Scope</label>
                    <textarea id="new_eng_scope" class="eng-textarea" placeholder="Enter scope"></textarea>
                </div>
            </div>

            <!-- Step 3: Team -->
            <div class="eng-wizard-panel" data-panel="3">
                <div class="eng-field">
                    <label>Add Team Members</label>
                    <div class="team2-ac-wrap">
                        <input type="text" id="new_eng_team_search" class="eng-input" placeholder="Search employees&hellip;" autocomplete="off">
                        <div class="team2-ac-list" id="new_eng_team_ac_list" style="display:none;"></div>
                    </div>
                    <div class="eng-field-hint">The Manager from Step 1 is on the engagement. Add Senior/Staff/Intern here with their budgeted hours (leave the hours blank if nothing's budgeted yet). Duties (DOL) for each audit type are set afterward on the Team card. Optional; you can always add people later.</div>
                </div>
                <div id="new_eng_team_list"></div>
            </div>

            <!-- Step 4: Review & Notes -->
            <div class="eng-wizard-panel" data-panel="4">
                <dl class="eng-review-summary" id="eng_review_summary"></dl>
                <div class="eng-field">
                    <div class="eng-switch-row">
                        <div>
                            <div class="eng-switch-label">Repeat Engagement</div>
                            <div class="eng-switch-hint">Recurs on a regular cadence</div>
                        </div>
                        <label class="eng-switch">
                            <input type="checkbox" id="new_eng_repeat">
                            <span class="eng-switch-track"></span>
                            <span class="eng-switch-thumb"></span>
                        </label>
                    </div>
                </div>
                <div class="eng-field" style="margin-bottom: 0;">
                    <label>Notes</label>
                    <textarea id="new_eng_notes" class="eng-textarea" placeholder="Enter notes" style="min-height: 100px;"></textarea>
                </div>
            </div>

            <!-- After submit: what was created -->
            <div class="eng-wizard-panel" data-panel="done">
                <div id="engOnboardSummary"></div>
            </div>
        </div>

        <div class="eng-wizard-footer">
            <button type="button" class="eng-btn" id="engWizardBack" style="visibility: hidden;">Back</button>
            <div class="eng-wizard-footer-right">
                <button type="button" class="eng-btn" id="engWizardCancel">Cancel</button>
                <button type="button" class="eng-btn eng-btn-primary" id="engWizardNext">Next</button>
            </div>
        </div>
    </div>
</div>

<!-- ========== ENGAGEMENT DRAWER ========== -->
<div class="drawer-scrim hidden" id="drawerScrim"></div>
<div class="drawer closed" id="drawer">
    <div class="drawer-header">
        <div class="drawer-header-top">
            <div style="min-width:0;" id="drawerHeadText">
                <div class="drawer-eng-id" id="drawerEngId"></div>
                <h2 class="drawer-client-name" id="drawerClientName"></h2>
                <div class="drawer-badge-row" id="drawerBadgeRow"></div>
            </div>
            <button class="drawer-close-btn" id="drawerCloseBtn" title="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="drawer-header-actions">
            <button class="drawer-btn drawer-btn-primary" id="drawerEditBtn"><i class="bi bi-pencil"></i> Edit</button>
            <button class="drawer-btn" id="drawerArchiveBtn"><i class="bi bi-archive"></i> Archive &amp; Export</button>
            <button class="drawer-btn drawer-btn-danger" id="drawerDeleteBtn"><i class="bi bi-trash"></i> Delete</button>
        </div>
    </div>
    <div class="drawer-body" id="drawerBody">
        <div class="drawer-loading">Loading&hellip;</div>
    </div>
    <input type="file" id="timelineImportFileInput" accept=".xlsx,.xls,.csv" style="display:none;">
    <input type="file" id="planningDocFileInput" accept="image/png,image/jpeg,image/gif,image/webp" style="display:none;">
</div>

<!-- ========== NOTES & MEETINGS MODALS ========== -->
<div class="mtg-modal-scrim" id="mtgModalPlanning">
    <div class="mtg-modal-box">
        <div class="mtg-modal-header">
            <div class="mtg-modal-header-icon" style="background:color-mix(in srgb, var(--manager) 14%, transparent); color:var(--manager);"><i class="bi bi-clipboard2-check"></i></div>
            <div class="mtg-modal-header-text">
                <h3>Planning Meeting</h3>
                <p>Notes, plus independence for the whole team in one pass. Marks Internal Planning Call complete on the timeline.</p>
            </div>
            <button class="mtg-modal-close" data-mtg-close type="button"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mtg-modal-body">
            <label class="mtg-field-label">What was discussed?</label>
            <textarea class="mtg-textarea" id="mtgPlanningText" placeholder="Scope, timing, open questions&hellip;"></textarea>
            <div class="mtg-indep-section">
                <label class="mtg-field-label" id="mtgIndepLabel">Independence</label>
                <div class="mtg-indep-list" id="mtgIndepList"></div>
            </div>
        </div>
        <div class="mtg-modal-footer">
            <button class="mtg-btn" data-mtg-close type="button">Cancel</button>
            <button class="mtg-btn mtg-btn-primary" id="mtgSavePlanning" type="button">Save Planning Meeting</button>
        </div>
    </div>
</div>

<div class="mtg-modal-scrim" id="mtgModalClient">
    <div class="mtg-modal-box">
        <div class="mtg-modal-header">
            <div class="mtg-modal-header-icon" style="background:color-mix(in srgb, var(--senior) 14%, transparent); color:var(--senior);"><i class="bi bi-camera-video"></i></div>
            <div class="mtg-modal-header-text">
                <h3>Client Planning Meeting</h3>
                <p>Notes from the call with the client. Marks Client Planning Call complete on the timeline.</p>
            </div>
            <button class="mtg-modal-close" data-mtg-close type="button"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mtg-modal-body">
            <label class="mtg-field-label">Notes</label>
            <textarea class="mtg-textarea" id="mtgClientText" placeholder="What the client said, decisions made&hellip;"></textarea>
        </div>
        <div class="mtg-modal-footer">
            <button class="mtg-btn" data-mtg-close type="button">Cancel</button>
            <button class="mtg-btn mtg-btn-primary" id="mtgSaveClient" type="button">Save Notes</button>
        </div>
    </div>
</div>

<div class="mtg-modal-scrim" id="mtgModalWeekly">
    <div class="mtg-modal-box">
        <div class="mtg-modal-header">
            <div class="mtg-modal-header-icon" style="background:color-mix(in srgb, var(--staff) 14%, transparent); color:var(--staff);"><i class="bi bi-arrow-repeat"></i></div>
            <div class="mtg-modal-header-text">
                <h3>Weekly Status Call</h3>
                <p>Notes from this week's check-in.</p>
            </div>
            <button class="mtg-modal-close" data-mtg-close type="button"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mtg-modal-body">
            <label class="mtg-field-label">Notes</label>
            <textarea class="mtg-textarea" id="mtgWeeklyText" placeholder="Progress, blockers, next steps&hellip;"></textarea>
        </div>
        <div class="mtg-modal-footer">
            <button class="mtg-btn" data-mtg-close type="button">Cancel</button>
            <button class="mtg-btn mtg-btn-primary" id="mtgSaveWeekly" type="button">Save Notes</button>
        </div>
    </div>
</div>

<div class="mtg-modal-scrim" id="mtgModalGeneral">
    <div class="mtg-modal-box">
        <div class="mtg-modal-header">
            <div class="mtg-modal-header-icon" style="background:color-mix(in srgb, var(--text-muted) 14%, transparent); color:var(--text-muted);"><i class="bi bi-pencil"></i></div>
            <div class="mtg-modal-header-text">
                <h3>Add a Note</h3>
                <p>Anything that doesn't fit the other three.</p>
            </div>
            <button class="mtg-modal-close" data-mtg-close type="button"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mtg-modal-body">
            <label class="mtg-field-label">Notes</label>
            <textarea class="mtg-textarea" id="mtgGeneralText" placeholder="Enter notes&hellip;"></textarea>
        </div>
        <div class="mtg-modal-footer">
            <button class="mtg-btn" data-mtg-close type="button">Cancel</button>
            <button class="mtg-btn mtg-btn-primary" id="mtgSaveGeneral" type="button">Save Note</button>
        </div>
    </div>
</div>

<div class="mtg-modal-scrim" id="mtgModalEdit">
    <div class="mtg-modal-box">
        <div class="mtg-modal-header">
            <div class="mtg-modal-header-icon" style="background:color-mix(in srgb, var(--ink) 10%, transparent); color:var(--ink);"><i class="bi bi-pencil-square"></i></div>
            <div class="mtg-modal-header-text">
                <h3>Edit note</h3>
                <p id="mtgEditSub"></p>
            </div>
            <button class="mtg-modal-close" data-mtg-close type="button"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mtg-modal-body">
            <textarea class="mtg-textarea" id="mtgEditText" style="min-height: 180px;"></textarea>
            <div id="mtgEditError" role="alert" style="display: none; margin-top: 0.6rem; font-size: 12.5px; font-weight: 600; color: var(--critical);"></div>
        </div>
        <div class="mtg-modal-footer">
            <button class="mtg-btn" data-mtg-close type="button">Cancel</button>
            <button class="mtg-btn mtg-btn-primary" id="mtgSaveEdit" type="button">Save changes</button>
        </div>
    </div>
</div>

<div class="mtg-modal-scrim docs-modal-scrim" id="docsModalScrim">
    <div class="mtg-modal-box docs-modal-box">
        <div class="mtg-modal-header">
            <div class="mtg-modal-header-icon" style="background:color-mix(in srgb, var(--ink) 10%, transparent); color:var(--ink);"><i class="bi bi-images"></i></div>
            <div class="mtg-modal-header-text">
                <h3>Planning docs</h3>
                <p id="docsModalSub"></p>
            </div>
            <button class="mtg-modal-close" id="docsModalClose" type="button" title="Close"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="mtg-modal-body"><div class="docs-list" id="docsList"></div></div>
        <div class="mtg-modal-footer">
            <button class="mtg-btn" id="docsAddBtn" type="button"><i class="bi bi-plus-lg"></i> Add another</button>
            <button class="mtg-btn mtg-btn-primary" id="docsDoneBtn" type="button">Done</button>
        </div>
    </div>
</div>

<div class="doc-lightbox-scrim" id="docLightboxScrim">
    <button class="doc-lightbox-close" id="docLightboxClose" title="Close"><i class="bi bi-x-lg"></i></button>
    <img class="doc-lightbox-img" id="docLightboxImg" src="" alt="Planning document">
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
<script>
    const BASE_URL = "<?= BASE_URL ?>";

    // Toast flags set before a reload
    if (sessionStorage.getItem('showEngagementCreatedToast')) {
        sessionStorage.removeItem('showEngagementCreatedToast');
        showToast('Engagement created successfully');
    }
    if (sessionStorage.getItem('showDeletedToast')) {
        sessionStorage.removeItem('showDeletedToast');
        showToast('Engagement deleted successfully');
    }
    if (sessionStorage.getItem('showArchivedToast')) {
        sessionStorage.removeItem('showArchivedToast');
        showToast('Exported and removed from the tracker');
    }
    if (sessionStorage.getItem('showTimelineToast')) {
        sessionStorage.removeItem('showTimelineToast');
        showToast('Timeline updated successfully');
    }
    if (sessionStorage.getItem('showEngagementUpdatedToast')) {
        sessionStorage.removeItem('showEngagementUpdatedToast');
        showToast('Engagement updated successfully');
    }

    function swalColors() {
        const isDarkMode = document.body.classList.contains('dark-mode');
        return {
            background: isDarkMode ? '#171F28' : '#FFFFFF',
            color: isDarkMode ? '#E7ECF1' : '#16202B'
        };
    }

    // Archive & export: downloads the engagement's history folder (PDF synopsis +
    // planning doc), and only once that download is in hand asks whether to
    // remove the engagement from the tracker, so a failed download or a closed
    // tab can never cost data.
    async function archiveEngagement(engagementId) {
        const colors = swalColors();
        const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const start = await Swal.fire({
            title: 'Archive & export?',
            html: 'This downloads a folder with a <b>PDF synopsis</b> (details, team, timeline and every note) plus the planning doc. Nothing is removed until you confirm the next step.',
            icon: 'question',
            confirmButtonText: 'Download export',
            cancelButtonText: 'Cancel',
            showCancelButton: true,
            confirmButtonColor: 'var(--ink)',
            background: colors.background,
            color: colors.color
        });
        if (!start.isConfirmed) return;

        Swal.fire({
            title: 'Building export...',
            text: 'This can take a few seconds.',
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            didOpen: () => Swal.showLoading(),
            background: colors.background,
            color: colors.color
        });

        let filename = engagementId + '.zip';
        try {
            const response = await fetch('../api/export-engagement.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ engagement_id: engagementId })
            });
            if (!response.ok) {
                let message = 'Failed to build the export.';
                try { message = (await response.json()).message || message; } catch (e) {}
                throw new Error(message);
            }
            const header = response.headers.get('X-Export-Filename');
            if (header) filename = decodeURIComponent(header);
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 10000);
        } catch (error) {
            console.error('Error:', error);
            Swal.fire({ title: 'Export failed', text: (error && error.message) || 'Could not build the export. The engagement was not changed.', icon: 'error', background: colors.background, color: colors.color });
            return;
        }

        const confirmRemove = await Swal.fire({
            title: 'Export downloaded',
            html: 'Saved as <b>' + esc(filename) + '</b> in your Downloads folder.<br><br>Open it and check the PDF looks right. Removing the engagement from the tracker <b>can\'t be undone</b>.',
            icon: 'success',
            confirmButtonText: 'Remove from tracker',
            cancelButtonText: 'Keep it for now',
            showCancelButton: true,
            confirmButtonColor: '#B42318',
            allowOutsideClick: false,
            background: colors.background,
            color: colors.color
        });
        if (!confirmRemove.isConfirmed) {
            showToast('Export downloaded. The engagement was kept.');
            return;
        }

        try {
            const response = await fetch('../api/delete-engagement.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ engagement_id: engagementId })
            });
            const data = await response.json();
            if (data.success) {
                sessionStorage.setItem('showArchivedToast', 'true');
                location.reload();
            } else {
                Swal.fire({ title: 'Error', text: data.message || 'Failed to remove the engagement. Your export was still downloaded.', icon: 'error', background: colors.background, color: colors.color });
            }
        } catch (error) {
            console.error('Error:', error);
            Swal.fire({ title: 'Error', text: 'Failed to remove the engagement. Your export was still downloaded.', icon: 'error', background: colors.background, color: colors.color });
        }
    }

    async function deleteEngagement(engagementId) {
        const colors = swalColors();
        const result = await Swal.fire({
            title: 'Delete Engagement?',
            text: 'This action cannot be undone. The engagement and all related data will be permanently deleted.',
            icon: 'warning',
            confirmButtonText: 'Delete',
            cancelButtonText: 'Cancel',
            showCancelButton: true,
            confirmButtonColor: 'var(--critical)',
            background: colors.background,
            color: colors.color
        });
        if (!result.isConfirmed) return;
        try {
            const response = await fetch('../api/delete-engagement.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ engagement_id: engagementId })
            });
            const data = await response.json();
            if (data.success) {
                sessionStorage.setItem('showDeletedToast', 'true');
                location.reload();
            } else {
                Swal.fire('Error', data.message || 'Failed to delete engagement', 'error');
            }
        } catch (error) {
            console.error('Error:', error);
            Swal.fire('Error', 'Failed to delete engagement', 'error');
        }
    }

    // ---------- "What's Due" popup ----------
    function duePopupWhenLabel(item) {
        if (item.days_until < 0) {
            const n = Math.abs(item.days_until);
            return { cls: 'overdue', text: n + ' day' + (n === 1 ? '' : 's') + ' overdue' };
        }
        if (item.days_until === 0) return { cls: 'upcoming', text: 'Due today' };
        return { cls: 'upcoming', text: 'Due in ' + item.days_until + ' day' + (item.days_until === 1 ? '' : 's') };
    }

    function duePopupItemRow(item) {
        const when = duePopupWhenLabel(item);
        let dateLabel = fmtDate(item.due_date) || '';
        if (item.start_date) {
            const startLabel = fmtDate(item.start_date);
            if (startLabel) dateLabel = `${startLabel} - ${dateLabel}`;
        }
        return `
            <div class="due-popup-item" onclick="closeDuePopup(); openDrawer('${escAttr(item.engagement_idno)}');">
                <span class="due-popup-dot ${when.cls === 'overdue' ? 'overdue' : ''}"></span>
                <div class="due-popup-info">
                    <div class="due-popup-name">${escapeHtml(item.eng_name)}</div>
                    <div class="due-popup-item-title">${escapeHtml(item.title)} &middot; ${escapeHtml(dateLabel)}</div>
                </div>
                <div class="due-popup-when ${when.cls}">${when.text}</div>
            </div>
        `;
    }

    async function renderDuePopup() {
        const bodyEl = document.getElementById('duePopupBody');
        const subEl = document.getElementById('duePopupSub');
        bodyEl.innerHTML = '<div class="due-popup-empty">Loading&hellip;</div>';
        try {
            const res = await fetch('../api/get-due-items.php');
            const data = await res.json();
            if (!data.success) {
                bodyEl.innerHTML = '<div class="due-popup-empty">Couldn\'t load due items.</div>';
                return;
            }
            const { overdue, upcoming, days_ahead } = data;
            subEl.textContent = `Overdue items, plus anything due in the next ${days_ahead} day${days_ahead === 1 ? '' : 's'}`;

            if (!overdue.length && !upcoming.length) {
                bodyEl.innerHTML = '<div class="due-popup-empty">Nothing overdue or coming up &mdash; you\'re all caught up.</div>';
                return;
            }

            let html = '';
            if (overdue.length) {
                html += `<div class="due-popup-section-label">Overdue (${overdue.length})</div>` + overdue.map(duePopupItemRow).join('');
            }
            if (upcoming.length) {
                html += `<div class="due-popup-section-label">Upcoming (${upcoming.length})</div>` + upcoming.map(duePopupItemRow).join('');
            }
            bodyEl.innerHTML = html;
        } catch (error) {
            console.error('Error:', error);
            bodyEl.innerHTML = '<div class="due-popup-empty">Couldn\'t load due items.</div>';
        }
    }

    function openDuePopup() {
        document.getElementById('duePopupScrim').classList.add('open');
        renderDuePopup();
    }
    function closeDuePopup() {
        document.getElementById('duePopupScrim').classList.remove('open');
    }
    document.getElementById('duePopupScrim').addEventListener('click', (ev) => {
        if (ev.target.id === 'duePopupScrim') closeDuePopup();
    });

    <?php if ($showDuePopupOnLoad): ?>
    openDuePopup();
    <?php endif; ?>

    // Row click -> quick-view drawer
    bindListRows();

    // Dark mode toggle
    const darkModeBtn = document.getElementById('darkModeItem');
    function updateDarkModeIcon(isDark) {
        const icon = darkModeBtn?.querySelector('i');
        if (icon) {
            icon.classList.toggle('bi-moon', !isDark);
            icon.classList.toggle('bi-sun', isDark);
        }
        const state = document.getElementById('darkModeState');
        if (state) state.textContent = isDark ? 'On' : 'Off';
    }
    const isDarkMode = localStorage.getItem('darkMode') === 'true';
    if (isDarkMode) document.body.classList.add('dark-mode');
    updateDarkModeIcon(isDarkMode);
    darkModeBtn?.addEventListener('click', () => {
        const isDark = document.body.classList.toggle('dark-mode');
        localStorage.setItem('darkMode', isDark);
        updateDarkModeIcon(isDark);
    });

    // Profile dropdown toggle
    const profileToggle = document.getElementById('profileToggle');
    const profileDropdown = document.getElementById('profileDropdown');
    profileToggle?.addEventListener('click', (e) => {
        e.stopPropagation();
        const open = profileDropdown?.classList.toggle('active');
        profileToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('click', (e) => {
        if (!profileToggle?.contains(e.target) && !profileDropdown?.contains(e.target)) {
            profileDropdown?.classList.remove('active');
            profileToggle?.setAttribute('aria-expanded', 'false');
        }
    });

    // "/" jumps to the header search, unless you're already typing somewhere or a window is open.
    document.addEventListener('keydown', (e) => {
        if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
        const t = e.target;
        if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
        if (document.querySelector('.swal2-container, .drawer:not(.closed), .eng-wizard-scrim.open, .mtg-modal-scrim.open, .docs-modal-scrim.open')) return;
        e.preventDefault();
        document.getElementById('searchInput')?.focus();
    });

    // Search + status filtering. "Needs attention" (setup: no team/DOL) and
    // "due soon" (dates) are independent toggles now, not one bucket - when
    // both are active a row shows if it matches EITHER, same as picking two
    // quick-filter chips normally means "show me anything flagged."
    let setupOnly = false;
    let dueSoonOnly = false;
    // Header search: comma-separated terms, a row shows if it matches ANY of them
    // ("pay, pcmi" finds both). A term only counts once it has 3+ letters, so the
    // list doesn't jump around while you're still mid-word.
    const MIN_SEARCH_LETTERS = 3;
    function parseSearch() {
        const raw = (document.getElementById('searchInput')?.value || '').toLowerCase()
            .split(',').map(t => t.trim()).filter(Boolean);
        return {
            terms: raw.filter(t => t.length >= MIN_SEARCH_LETTERS),
            hasShortTerm: raw.some(t => t.length < MIN_SEARCH_LETTERS)
        };
    }
    function applyFilters() {
        const { terms, hasShortTerm } = parseSearch();
        let visibleCount = 0;
        document.querySelectorAll('.reg-row').forEach(row => {
            const matchesSearch = !terms.length || terms.some(t => row.dataset.search.includes(t));
            const noStatusFilterActive = !setupOnly && !dueSoonOnly;
            const matchesStatus = noStatusFilterActive
                || (setupOnly && row.dataset.needsSetup === '1')
                || (dueSoonOnly && row.dataset.dueSoon === '1');
            const show = matchesSearch && matchesStatus;
            row.style.display = show ? '' : 'none';
            if (show) visibleCount++;
        });
        document.querySelectorAll('.register').forEach(group => {
            const anyVisible = Array.from(group.querySelectorAll('.reg-row')).some(r => r.style.display !== 'none');
            const label = group.previousElementSibling;
            if (label && label.classList.contains('section-label')) {
                label.style.display = anyVisible ? '' : 'none';
            }
            group.style.display = anyVisible ? '' : 'none';
        });
        const note = document.getElementById('resultNote');
        if (note) note.textContent = `${visibleCount} shown` + (hasShortTerm ? ` \u00b7 ${MIN_SEARCH_LETTERS}+ letters per search` : '');
    }
    document.getElementById('searchInput')?.addEventListener('input', applyFilters);
    document.getElementById('attentionLink')?.addEventListener('click', () => {
        setupOnly = !setupOnly;
        document.getElementById('attentionLink').classList.toggle('active', setupOnly);
        applyFilters();
    });
    document.getElementById('dueSoonLink')?.addEventListener('click', () => {
        dueSoonOnly = !dueSoonOnly;
        document.getElementById('dueSoonLink').classList.toggle('active', dueSoonOnly);
        applyFilters();
    });
    applyFilters();

    // Onboard Client wizard (one engagement per client, with every audit type ticked on it)
    (function() {
        const scrim = document.getElementById('engWizardScrim');
        const closeBtn = document.getElementById('engWizardClose');
        const cancelBtn = document.getElementById('engWizardCancel');
        const backBtn = document.getElementById('engWizardBack');
        const nextBtn = document.getElementById('engWizardNext');
        const stepButtons = Array.from(document.querySelectorAll('.eng-wizard-step'));
        const panels = Array.from(document.querySelectorAll('.eng-wizard-panel'));
        // Only the numbered steps — the post-submit "done" summary panel isn't one.
        const TOTAL_STEPS = panels.filter(p => p.dataset.panel !== 'done').length;
        const STATUS_LABELS = { planning: 'Planning', 'in-progress': 'In Progress', 'in-review': 'In Review', complete: 'Complete' };
        let currentStep = 1;
        let maxReached = 1;
        let selectedManager = null; // { emp_name, isNew } once picked from the roster (or entered as a new employee), null otherwise
        let clearManagerSelection = () => {}; // replaced once wireManagerSearch() runs
        let wizardTeamMembers = []; // [{ emp_name, role, isNew, hours }] — Senior/Staff/Intern only, Manager stays the Step 1 field above

        function setSegmented(id, value) {
            document.getElementById(id).querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.value === value));
        }
        function getSegmentedValue(id) {
            return document.getElementById(id).querySelector('button.active')?.dataset.value || null;
        }
        document.querySelectorAll('.eng-segmented').forEach(seg => {
            seg.querySelectorAll('button').forEach(btn => {
                btn.addEventListener('click', () => {
                    seg.querySelectorAll('button').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    if (seg.id === 'new_soc_type_segment') updateSocDateFields();
                });
            });
        });

        function updateAuditVisibility() {
            const selected = Array.from(document.querySelectorAll('.new-audit-type-checkbox:checked')).map(cb => cb.value);
            const hasSOC = selected.includes('SOC 1') || selected.includes('SOC 2');
            document.getElementById('new_soc_type_section').style.display = hasSOC ? 'block' : 'none';
            document.getElementById('new_roc_section').style.display = selected.includes('PCI') ? 'block' : 'none';
            document.querySelectorAll('.eng-chip').forEach(chip => {
                chip.classList.toggle('checked', chip.querySelector('input').checked);
            });
        }
        function updateSocDateFields() {
            const val = getSegmentedValue('new_soc_type_segment');
            document.getElementById('new_soc_type1_dates').style.display = val === 'Type 1' ? 'block' : 'none';
            document.getElementById('new_soc_type2_dates').style.display = val === 'Type 2' ? 'flex' : 'none';
            document.getElementById('new_soc_ra_note').style.display = val === 'Readiness Assessment' ? 'block' : 'none';
        }
        document.querySelectorAll('.new-audit-type-checkbox').forEach(cb => cb.addEventListener('change', updateAuditVisibility));

        // Manager picker — same roster autocomplete as the drawer's "Manage
        // Team" (search-employees.php, falling back to add-employee.php for
        // a brand-new name), just fixed to role "manager" and scoped to a
        // single pick instead of a whole team list.
        function wireManagerSearch() {
            const input = document.getElementById('new_eng_manager_search');
            const list = document.getElementById('new_eng_manager_ac_list');
            const selectedBox = document.getElementById('new_eng_manager_selected');
            if (!input || !list) return;

            let debounceTimer = null;
            input.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                const query = input.value.trim();
                if (!query) { list.style.display = 'none'; return; }
                debounceTimer = setTimeout(() => searchEmployees(query), 200);
            });
            document.addEventListener('click', (ev) => {
                if (!ev.target.closest('#new_eng_manager_search') && !ev.target.closest('#new_eng_manager_ac_list')) {
                    list.style.display = 'none';
                }
            });

            function searchEmployees(query) {
                fetch('../api/search-employees.php?q=' + encodeURIComponent(query))
                    .then(r => r.json())
                    .then(data => renderResults(query, data.employees || []))
                    .catch(() => renderResults(query, []));
            }

            function renderResults(query, matches) {
                let html = matches.map(e => `
                    <div class="team2-ac-item" data-emp-name="${escAttr(e.emp_name)}">
                        <div class="team2-avatar" style="width:22px;height:22px;font-size:9px;background:var(--manager)">${initials(e.emp_name)}</div>
                        ${escapeHtml(e.emp_name)}
                        <span class="role">${ROLE_LABELS[e.emp_role] || e.emp_role}</span>
                    </div>
                `).join('');
                if (!matches.length) {
                    html += `<div class="team2-ac-empty">No employee named "${escapeHtml(query)}" in the roster.</div>`;
                }
                html += `<div class="team2-ac-newbtn" id="mgr_ac_new_btn">+ Add "${escapeHtml(query)}" as a new employee&hellip;</div>`;

                list.innerHTML = html;
                list.style.display = 'block';

                list.querySelectorAll('.team2-ac-item').forEach(item => {
                    item.addEventListener('click', () => selectManager(item.dataset.empName, false));
                });
                document.getElementById('mgr_ac_new_btn')?.addEventListener('click', (ev) => {
                    ev.stopPropagation();
                    selectManager(query, true);
                });
            }

            function selectManager(name, isNew) {
                selectedManager = { emp_name: name, isNew };
                input.value = '';
                list.style.display = 'none';
                selectedBox.style.display = 'flex';
                selectedBox.innerHTML = `
                    <div class="avatar">${initials(name)}</div>
                    <div class="name">${escapeHtml(name)}${isNew ? ' <span style="font-weight:400;color:var(--text-muted);">(new)</span>' : ''}</div>
                    <button type="button" class="clear-btn" id="new_eng_manager_clear" title="Remove">&times;</button>
                `;
                document.getElementById('new_eng_manager_clear').addEventListener('click', clearManager);
            }

            function clearManager() {
                selectedManager = null;
                selectedBox.style.display = 'none';
                selectedBox.innerHTML = '';
            }

            clearManagerSelection = clearManager;
        }
        wireManagerSearch();

        // Team-members picker (Step 2) — same roster autocomplete as the
        // manager picker and the drawer's "Manage Team" modal, but supports
        // adding more than one person plus an hours-per-person input.
        // Manager is filtered out of both the search results and the
        // new-employee role choices — that role stays the dedicated Step 1
        // field, same reasoning as the DOL Generator excluding Manager from
        // its own hours step.
        function wireTeamSearch() {
            const input = document.getElementById('new_eng_team_search');
            const list = document.getElementById('new_eng_team_ac_list');
            if (!input || !list) return;

            let debounceTimer = null;
            input.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                const query = input.value.trim();
                if (!query) { list.style.display = 'none'; return; }
                debounceTimer = setTimeout(() => searchEmployees(query), 200);
            });
            document.addEventListener('click', (ev) => {
                if (!ev.target.closest('#new_eng_team_search') && !ev.target.closest('#new_eng_team_ac_list')) {
                    list.style.display = 'none';
                }
            });

            function searchEmployees(query) {
                fetch('../api/search-employees.php?q=' + encodeURIComponent(query))
                    .then(r => r.json())
                    .then(data => renderResults(query, data.employees || []))
                    .catch(() => renderResults(query, []));
            }

            function renderResults(query, allMatches) {
                const addedNames = wizardTeamMembers.map(m => m.emp_name.toLowerCase());
                const matches = allMatches.filter(e => e.emp_role !== 'manager' && !addedNames.includes(e.emp_name.toLowerCase()));

                let html = matches.map(e => `
                    <div class="team2-ac-item" data-emp-name="${escAttr(e.emp_name)}" data-emp-role="${escAttr(e.emp_role)}">
                        <div class="team2-avatar" style="width:22px;height:22px;font-size:9px;background:${ROLE_COLOR_VAR[e.emp_role] || 'var(--ink)'}">${initials(e.emp_name)}</div>
                        ${escapeHtml(e.emp_name)}
                        <span class="role">${ROLE_LABELS[e.emp_role] || e.emp_role}</span>
                    </div>
                `).join('');
                if (!matches.length) {
                    html += `<div class="team2-ac-empty">No matching employee in the roster.</div>`;
                }
                html += `<div class="team2-ac-newbtn" id="team_ac_new_btn">+ Add "${escapeHtml(query)}" as a new employee&hellip;</div>`;

                list.innerHTML = html;
                list.style.display = 'block';

                list.querySelectorAll('.team2-ac-item').forEach(item => {
                    item.addEventListener('click', () => {
                        addWizardTeamMember(item.dataset.empName, item.dataset.empRole, false);
                        input.value = '';
                        list.style.display = 'none';
                    });
                });
                document.getElementById('team_ac_new_btn')?.addEventListener('click', (ev) => {
                    ev.stopPropagation();
                    renderNewEmployeeRolePicker(query);
                });
            }

            function renderNewEmployeeRolePicker(name) {
                list.innerHTML = `
                    <div class="team2-ac-empty" style="padding-bottom:4px;">Role for "${escapeHtml(name)}"?</div>
                    ${['senior', 'staff', 'intern'].map(role => `<div class="team2-ac-item" data-role="${role}">${ROLE_LABELS[role]}</div>`).join('')}
                `;
                list.querySelectorAll('.team2-ac-item').forEach(item => {
                    item.addEventListener('click', () => {
                        addWizardTeamMember(name, item.dataset.role, true);
                        input.value = '';
                        list.style.display = 'none';
                    });
                });
            }
        }
        wireTeamSearch();

        // One engagement per client, however many audit types it covers, so a
        // team member is simply on it with a single budgeted-hours number.
        function teamPeople() {
            const people = [];
            if (selectedManager) people.push(`${selectedManager.emp_name} (Manager)`);
            wizardTeamMembers.forEach(m => {
                people.push(`${m.emp_name} (${ROLE_LABELS[m.role] || m.role}${m.hours ? ', ' + m.hours + ' hrs' : ''})`);
            });
            return people;
        }

        function addWizardTeamMember(empName, role, isNew) {
            wizardTeamMembers.push({ emp_name: empName, role, isNew, hours: '' });
            renderWizardTeamList();
        }

        function renderWizardTeamList() {
            const el = document.getElementById('new_eng_team_list');
            if (!el) return;
            if (!wizardTeamMembers.length) { el.innerHTML = ''; return; }
            el.innerHTML = wizardTeamMembers.map((m, i) => `
                <div class="eng-team-row">
                    <div class="avatar" style="background:${ROLE_COLOR_VAR[m.role] || 'var(--ink)'}">${initials(m.emp_name)}</div>
                    <div class="info">
                        <div class="name">${escapeHtml(m.emp_name)}${m.isNew ? ' <span style="font-weight:400;color:var(--text-muted);">(new)</span>' : ''}</div>
                        <div class="role">${ROLE_LABELS[m.role] || m.role}</div>
                    </div>
                    <input type="number" class="hours-input" min="0" step="0.5" value="${escAttr(m.hours)}" placeholder="&mdash;" data-index="${i}" title="Budgeted hours (leave blank if not budgeted yet)">
                    <span class="hours-suffix">hrs</span>
                    <button type="button" class="remove-btn" data-index="${i}" title="Remove">&times;</button>
                </div>
            `).join('');
            el.querySelectorAll('.hours-input').forEach(inp => {
                inp.addEventListener('input', () => {
                    wizardTeamMembers[Number(inp.dataset.index)].hours = inp.value;
                });
            });
            el.querySelectorAll('.remove-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    wizardTeamMembers.splice(Number(btn.dataset.index), 1);
                    renderWizardTeamList();
                });
            });
        }

        function resetWizard() {
            document.getElementById('new_eng_timezone').innerHTML = tzOptionsHtml('');
            ['new_eng_name', 'new_eng_location', 'new_eng_timezone', 'new_eng_poc', 'new_eng_client', 'new_eng_tsc', 'new_eng_scope', 'new_eng_notes',
             'new_soc_as_of_date', 'new_soc_start_period', 'new_soc_end_period', 'new_roc_delivery_date'].forEach(id => {
                document.getElementById(id).value = '';
            });
            document.getElementById('new_eng_repeat').checked = false;
            document.getElementById('new_eng_name').style.borderColor = '';
            document.querySelectorAll('.new-audit-type-checkbox').forEach(cb => cb.checked = false);
            document.querySelectorAll('.eng-chip').forEach(chip => chip.classList.remove('checked'));
            setSegmented('new_eng_status_segment', 'planning');
            setSegmented('new_soc_type_segment', null);
            document.getElementById('new_soc_type_section').style.display = 'none';
            document.getElementById('new_roc_section').style.display = 'none';
            document.getElementById('new_soc_type1_dates').style.display = 'none';
            document.getElementById('new_soc_type2_dates').style.display = 'none';
            document.getElementById('new_soc_ra_note').style.display = 'none';
            document.getElementById('new_eng_manager_search').value = '';
            document.getElementById('new_eng_manager_ac_list').style.display = 'none';
            clearManagerSelection();
            document.getElementById('new_eng_team_search').value = '';
            document.getElementById('new_eng_team_ac_list').style.display = 'none';
            wizardTeamMembers = [];
            renderWizardTeamList();
            nextBtn.disabled = false;
            // undo the post-submit summary screen
            wizardDone = false;
            document.getElementById('engWizardTitle').textContent = 'Onboard Client';
            document.querySelector('.eng-wizard-steps').style.display = '';
            document.getElementById('engOnboardSummary').innerHTML = '';
            cancelBtn.style.display = '';
            backBtn.disabled = false;
            goToStep(1);
            maxReached = 1;
            stepButtons.forEach(b => b.classList.remove('clickable'));
        }

        // After "Onboard Client" succeeds the wizard turns into a summary of
        // what was created; closing it from there reloads so the list shows it.
        let wizardDone = false;
        function openWizard() {
            resetWizard();
            scrim.classList.add('open');
            setTimeout(() => document.getElementById('new_eng_name').focus(), 0);
        }
        function closeWizard() {
            if (wizardDone) { location.reload(); return; }
            scrim.classList.remove('open');
        }

        function showOnboardSummary({ clientName, created, team }) {
            wizardDone = true;
            const statusLabel = STATUS_LABELS[getSegmentedValue('new_eng_status_segment') || 'planning'] || 'Planning';
            document.getElementById('engWizardTitle').textContent = 'Client onboarded';
            document.querySelector('.eng-wizard-steps').style.display = 'none';
            panels.forEach(p => p.classList.toggle('active', p.dataset.panel === 'done'));

            const types = created.type ? created.type.split(',').map(t => t.trim()).filter(Boolean) : [];
            const badges = (types.length ? types : ['No audit type']).map(t => `<span class="type-badge">${escapeHtml(t)}</span>`).join(' ');

            document.getElementById('engOnboardSummary').innerHTML = `
                <div class="onboard-done-head">
                    <i class="bi bi-check-circle-fill"></i>
                    <h4>${escapeHtml(clientName)}</h4>
                    <p>Engagement created</p>
                </div>
                <div class="onboard-list">
                    <div class="onboard-item">
                        ${badges}
                        <span class="onboard-id mono">${escapeHtml(created.id || 'ID pending')}</span>
                        <span class="onboard-status">${escapeHtml(statusLabel)}</span>
                        ${created.id ? `<button type="button" class="onboard-open" data-id="${escAttr(created.id)}">Open <i class="bi bi-arrow-right"></i></button>` : ''}
                        <div class="onboard-item-team">${escapeHtml(teamPeople().join(', ') || 'No team yet')}</div>
                    </div>
                </div>
                ${team.failed ? `<div class="onboard-warn">${team.failed} of ${team.total} team assignments didn't save. Add them from the engagement's Team card.</div>` : ''}
                <div class="onboard-note">Add the planning doc and timeline from the engagement's drawer.</div>
            `;
            document.querySelectorAll('#engOnboardSummary .onboard-open').forEach(btn => {
                btn.addEventListener('click', () => {
                    reopenDrawerAfterReload(btn.dataset.id);
                    location.reload();
                });
            });

            backBtn.style.visibility = 'hidden';
            cancelBtn.style.display = 'none';
            nextBtn.disabled = false;
            nextBtn.textContent = 'Done';
        }

        function goToStep(step) {
            currentStep = step;
            maxReached = Math.max(maxReached, step);
            panels.forEach(p => p.classList.toggle('active', Number(p.dataset.panel) === step));
            stepButtons.forEach(b => {
                const s = Number(b.dataset.step);
                b.classList.toggle('active', s === step);
                b.classList.toggle('done', s < step);
                b.classList.toggle('clickable', s <= maxReached);
            });
            backBtn.style.visibility = step === 1 ? 'hidden' : 'visible';
            nextBtn.textContent = step === TOTAL_STEPS ? 'Onboard Client' : 'Next';
            if (step === TOTAL_STEPS) renderReview();
        }

        function renderReview() {
            const name = document.getElementById('new_eng_name').value.trim() || '\u2014';
            const status = getSegmentedValue('new_eng_status_segment') || 'planning';
            const pickedTypes = Array.from(document.querySelectorAll('.new-audit-type-checkbox:checked')).map(cb => cb.value);
            const types = pickedTypes.length ? pickedTypes.join(', ') : 'None selected';
            const tsc = document.getElementById('new_eng_tsc').value.trim() || '\u2014';
            const managerLabel = selectedManager ? selectedManager.emp_name : 'Unassigned';
            const teamNames = wizardTeamMembers.map(m => `${m.emp_name} (${ROLE_LABELS[m.role] || m.role}${m.hours ? ', ' + m.hours + ' hrs' : ''})`);
            document.getElementById('eng_review_summary').innerHTML = `
                <div class="eng-review-row"><dt>Name</dt><dd>${escapeHtml(name)}</dd></div>
                <div class="eng-review-row"><dt>Manager</dt><dd>${escapeHtml(managerLabel)}</dd></div>
                <div class="eng-review-row"><dt>Team</dt><dd>${teamNames.length ? teamNames.map(escapeHtml).join(', ') : 'None added'}</dd></div>
                <div class="eng-review-row"><dt>Status</dt><dd>${escapeHtml(STATUS_LABELS[status] || status)}</dd></div>
                <div class="eng-review-row"><dt>Audit Types</dt><dd>${escapeHtml(types)}</dd></div>
                ${document.getElementById('new_eng_timezone').value ? `<div class="eng-review-row"><dt>Time zone</dt><dd>${escapeHtml(tzLabel(document.getElementById('new_eng_timezone').value))}</dd></div>` : ''}
                ${document.getElementById('new_eng_client').value.trim() ? `<div class="eng-review-row"><dt>Client</dt><dd>${escapeHtml(document.getElementById('new_eng_client').value.trim())}</dd></div>` : ''}
                <div class="eng-review-row"><dt>TSC</dt><dd>${escapeHtml(tsc)}</dd></div>
                ${pickedTypes.includes('PCI') ? `<div class="eng-review-row"><dt>ROC Delivery</dt><dd>${escapeHtml(fmtDate(document.getElementById('new_roc_delivery_date').value) || '\u2014')}</dd></div>` : ''}
            `;
        }

        stepButtons.forEach(btn => {
            btn.addEventListener('click', () => {
                const s = Number(btn.dataset.step);
                if (s <= maxReached) goToStep(s);
            });
        });
        backBtn.addEventListener('click', () => { if (currentStep > 1) goToStep(currentStep - 1); });
        closeBtn.addEventListener('click', closeWizard);
        cancelBtn.addEventListener('click', closeWizard);
        scrim.addEventListener('click', (ev) => { if (ev.target === scrim) closeWizard(); });
        window.addEventListener('keydown', (ev) => {
            if (ev.key === 'Escape' && scrim.classList.contains('open')) closeWizard();
        });

        nextBtn.addEventListener('click', () => {
            if (wizardDone) { location.reload(); return; }
            if (currentStep === 1) {
                const nameField = document.getElementById('new_eng_name');
                if (!nameField.value.trim()) {
                    nameField.focus();
                    nameField.style.borderColor = 'var(--critical)';
                    return;
                }
                nameField.style.borderColor = '';
            }
            if (currentStep < TOTAL_STEPS) {
                goToStep(currentStep + 1);
                return;
            }
            submitEngagement();
        });

        function submitEngagement() {
            const engName = document.getElementById('new_eng_name').value.trim();
            if (!engName) { goToStep(1); return; }
            nextBtn.disabled = true;
            backBtn.disabled = true;
            nextBtn.textContent = 'Onboarding\u2026';

            // One engagement per client: every audit type ticked goes on the
            // same line ("SOC 2, PCI"), sharing one timeline and due date,
            // with duties (DOL) kept separately per audit type on the team.
            const pickedTypes = Array.from(document.querySelectorAll('.new-audit-type-checkbox:checked')).map(cb => cb.value);
            const noType = pickedTypes.length === 0;
            // SOC type / period / as-of dates only mean something with a SOC
            // type ticked, and the TSC only with SOC 2.
            const hasSoc = noType || pickedTypes.includes('SOC 1') || pickedTypes.includes('SOC 2');
            const isRA = getSegmentedValue('new_soc_type_segment') === 'Readiness Assessment';
            const payload = {
                eng_name: engName,
                eng_location: document.getElementById('new_eng_location').value || null,
                eng_poc: document.getElementById('new_eng_poc').value || null,
                eng_timezone: document.getElementById('new_eng_timezone').value || null,
                eng_client: (document.getElementById('new_eng_client').value || '').trim() || null,
                eng_status: getSegmentedValue('new_eng_status_segment') || 'planning',
                eng_scope: document.getElementById('new_eng_scope').value || null,
                eng_repeat: document.getElementById('new_eng_repeat').checked ? 'Y' : 'N',
                eng_audit_type: noType ? null : pickedTypes.join(', '),
                eng_soc_type: hasSoc ? getSegmentedValue('new_soc_type_segment') : null,
                eng_as_of_date: (hasSoc && !isRA) ? (document.getElementById('new_soc_as_of_date').value || null) : null,
                eng_start_period: (hasSoc && !isRA) ? (document.getElementById('new_soc_start_period').value || null) : null,
                eng_end_period: (hasSoc && !isRA) ? (document.getElementById('new_soc_end_period').value || null) : null,
                eng_tsc: (noType || pickedTypes.includes('SOC 2')) ? (document.getElementById('new_eng_tsc').value || null) : null,
                eng_roc_delivery_date: pickedTypes.includes('PCI') ? (document.getElementById('new_roc_delivery_date').value || null) : null,
                eng_notes: document.getElementById('new_eng_notes').value || null
            };

            function resetSubmitButton() {
                nextBtn.disabled = false;
                backBtn.disabled = false;
                nextBtn.textContent = 'Onboard Client';
            }

            function createOne(body) {
                return fetch('../api/create-engagement.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(body)
                })
                .then(response => response.text())
                .then(text => {
                    let data;
                    try {
                        data = JSON.parse(text);
                    } catch (parseError) {
                        if (text.includes('"success":true')) {
                            data = { success: true };
                        } else {
                            throw new Error('Invalid response from server: ' + text.substring(0, 200));
                        }
                    }
                    if (!data.success) throw new Error(data.message || 'Failed to create engagement');
                    return data.engagement_id || null;
                });
            }

            // Manager + team assignment happen as a second batch of calls,
            // chained after the engagement actually exists — engagement_team
            // rows are keyed by engagement_idno, which only exists once
            // create-engagement.php returns it. If any of these secondary
            // calls fail, the engagement itself was still created, so the
            // summary just reports how many assignments didn't save rather
            // than failing the whole onboarding over what's ultimately a
            // convenience step (they can always add people from the Team
            // card afterward).
            function addMemberToEngagement(engagementIdno, empName, role, hours) {
                return fetch('../api/add-team-member.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ engagement_idno: engagementIdno, emp_name: empName, role, budgeted_hours: hours })
                });
            }

            // Resolves to { total, failed } assignment counts.
            function assignTeam(engagementIdno) {
                const everyone = [];
                if (selectedManager) everyone.push({ emp_name: selectedManager.emp_name, role: 'manager', isNew: selectedManager.isNew });
                wizardTeamMembers.forEach(m => everyone.push({ emp_name: m.emp_name, role: m.role, isNew: m.isNew }));
                // Brand-new names go on the roster first; add-employee.php is
                // idempotent, but parallel calls for the same new name could
                // still race past its existence check and double-insert.
                const seen = new Set();
                const rosterTasks = everyone
                    .filter(p => p.isNew && !seen.has(p.emp_name.toLowerCase()) && seen.add(p.emp_name.toLowerCase()))
                    .map(p => fetch('../api/add-employee.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ emp_name: p.emp_name, emp_role: p.role })
                    }));
                return Promise.allSettled(rosterTasks)
                    .then(() => {
                        const tasks = [];
                        if (selectedManager) {
                            tasks.push(addMemberToEngagement(engagementIdno, selectedManager.emp_name, 'manager', null).then(r => r.ok));
                        }
                        wizardTeamMembers.forEach(m => {
                            tasks.push(addMemberToEngagement(engagementIdno, m.emp_name, m.role, m.hours === '' ? null : m.hours).then(r => r.ok));
                        });
                        return Promise.allSettled(tasks);
                    })
                    .then(results => ({
                        total: results.length,
                        failed: results.filter(r => r.status !== 'fulfilled' || r.value === false).length
                    }));
            }

            createOne(payload).then(id => {
                const hasPeople = selectedManager || wizardTeamMembers.length;
                const teamStep = (hasPeople && id) ? assignTeam(id) : Promise.resolve({ total: 0, failed: 0 });
                return teamStep.then(team => showOnboardSummary({
                    clientName: engName, created: { id, type: payload.eng_audit_type }, team
                }));
            }).catch(error => {
                resetSubmitButton();
                Swal.fire('Error', 'Failed to onboard client: ' + (error.message || 'Unknown error'), 'error');
            });
        }

        document.querySelector('.btn-new-engagement')?.addEventListener('click', openWizard);
    })();

    // ===================================================================
    // ENGAGEMENT DRAWER
    // Quick-view slide-over replacing engagement-details.php as the way
    // an engagement opens from this list. Team/Timeline/Edit modals below
    // are ported near-verbatim from that page so their behavior matches.
    // ===================================================================
    const STATUS_META = <?php echo json_encode($statusMeta); ?>;
    // The PCI checklist (defined once in includes/functions.php) and the step whose completion means "ready to archive".
    const PCI_CHECKLIST = <?php echo json_encode(PCI_CHECKLIST); ?>;
    const PCI_FINAL_STEP = <?php echo json_encode(PCI_CHECKLIST_FINAL_STEP); ?>;
    // Mirrors pciChecklistMode() in includes/functions.php: 'only' (PCI is the only type: checklist replaces
    // the timeline), 'on'/'off' (PCI plus other types: extra section / "Add PCI checklist" button), 'none'.
    function pciChecklistMode(eng) {
        const types = (eng.eng_audit_type || '').split(',').map(t => t.trim()).filter(Boolean);
        if (!types.includes('PCI')) return 'none';
        if (types.length === 1) return 'only';
        return Number(eng.eng_pci_checklist) ? 'on' : 'off';
    }
    const DOL_AUDIT_TYPES = {
        'SOC 1':   'emp_soc1_dol',
        'SOC 2':   'emp_soc2_dol',
        'HIPAA':   'emp_hipaa_dol',
        'HITRUST': 'emp_hitrust_dol',
        'FISMA':   'emp_fisma_dol'
    };
    const DOL_TYPE_CLASS = { 'SOC 1': '', 'SOC 2': 't-soc2', 'HIPAA': '', 'HITRUST': 't-soc2', 'FISMA': '' };
    // SOC 2's fixed criteria order: the 9 Common Criteria numerically, then
    // the 4 additional Trust Services Categories. Anything not on this list
    // (shouldn't normally happen, but a stray freeform duty is still
    // possible) sorts after it, alphabetically, rather than disappearing.
    const SOC2_DOL_ORDER = ['CC1', 'CC2', 'CC3', 'CC4', 'CC5', 'CC6', 'CC7', 'CC8', 'CC9', 'Availability', 'Confidentiality', 'Processing Integrity', 'Privacy'];
    // Always shows duties in this canonical order rather than whatever
    // order they were typed in — SOC 2 uses the fixed list above; SOC 1
    // (CO1, CO2, ...) and anything else just sorts numerically by whatever
    // digits are in the tag, falling back to alphabetical for non-numeric
    // ones. Used both for the read-only Team card and the tag input in
    // "Edit Team Member" (which re-sorts on every render, not just once,
    // so removing a tag doesn't leave a stale order behind either).
    function sortDolTags(tags, auditType) {
        const sorted = [...tags];
        if (auditType === 'SOC 2') {
            sorted.sort((a, b) => {
                const ia = SOC2_DOL_ORDER.indexOf(a);
                const ib = SOC2_DOL_ORDER.indexOf(b);
                if (ia !== -1 && ib !== -1) return ia - ib;
                if (ia !== -1) return -1;
                if (ib !== -1) return 1;
                return a.localeCompare(b);
            });
        } else {
            sorted.sort((a, b) => {
                const na = parseInt(a.replace(/\D/g, ''), 10);
                const nb = parseInt(b.replace(/\D/g, ''), 10);
                if (!isNaN(na) && !isNaN(nb)) return na - nb;
                if (!isNaN(na)) return -1;
                if (!isNaN(nb)) return 1;
                return a.localeCompare(b);
            });
        }
        return sorted;
    }
    const ROLE_COLOR_VAR = { manager: 'var(--manager)', senior: 'var(--senior)', staff: 'var(--staff)', intern: 'var(--intern)' };
    const ROLE_LABELS = { manager: 'Manager', senior: 'Senior', staff: 'Staff', intern: 'Intern' };
    const TIMELINE_STEPS = [
        { label: 'Internal Planning Call', date: 'internal_planning_call_date', completed: 'internal_planning_call_completed_at' },
        { label: 'Planning Memo',          date: 'planning_memo_date',          completed: 'planning_memo_completed_at' },
        { label: 'IRL Due',                date: 'irl_due_date',                completed: 'irl_completed_at' },
        { label: 'Client Planning Call',   date: 'client_planning_call_date',   completed: 'client_planning_call_completed_at' },
        { label: 'Fieldwork - Client Calls',    date: 'fieldwork_client_calls_end_date',    startDate: 'fieldwork_client_calls_start_date',    completed: 'fieldwork_client_calls_completed_at' },
        { label: 'Fieldwork - Documentation',   date: 'fieldwork_documentation_end_date',   startDate: 'fieldwork_documentation_start_date',   completed: 'fieldwork_documentation_completed_at' },
        { label: 'Leadsheet Due',          date: 'leadsheet_date',              completed: 'leadsheet_completed_at' },
        { label: 'Conclusion Memo',        date: 'conclusion_memo_date',        completed: 'conclusion_memo_completed_at' },
        { label: 'Draft Report Due',       date: 'draft_report_due_date',       completed: 'draft_report_completed_at' },
        { label: 'Final Report',           date: 'final_report_date',           completed: 'final_report_completed_at' },
        { label: 'Archive',                date: 'archive_date',                completed: 'archive_completed_at' }
    ];

    let drawerData = null;
    const drawerEl = document.getElementById('drawer');
    const drawerScrimEl = document.getElementById('drawerScrim');

    function initials(name) {
        return (name || '').split(' ').filter(Boolean).map(p => p[0].toUpperCase()).join('');
    }
    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    function escAttr(str) {
        return String(str).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }
    // Trims a whole-number ".00" but keeps a half-hour like ".5" — mirrors
    // the same formatting on the read-only Team card (engagement-details.php).
    function fmtHours(hours) {
        if (hours === null || hours === undefined || hours === '') return null;
        const n = parseFloat(hours);
        if (isNaN(n)) return null;
        return n.toFixed(2).replace(/\.?0+$/, '');
    }
    // "YYYY-MM-DD HH:MM:SS" in the browser's own time zone. A timeline tick used to
    // send toISOString() (UTC), which would show tomorrow's date next to a step
    // ticked off in the evening now that the completed date is displayed.
    function localDateTimeStamp() {
        const d = new Date();
        const p = n => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
    }
    function fmtDate(raw) {
        if (!raw || raw === '0000-00-00') return null;
        const d = new Date(raw.length === 10 ? raw + 'T00:00:00' : raw);
        if (isNaN(d.getTime())) return null;
        return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    }
    // ---------- Client time zone (engagements.eng_timezone, an IANA name) ----------
    const CLIENT_TIMEZONES = [
        ['United States', [['America/New_York', 'Eastern (ET)'], ['America/Chicago', 'Central (CT)'], ['America/Denver', 'Mountain (MT)'], ['America/Phoenix', 'Arizona (MST, no daylight saving)'], ['America/Los_Angeles', 'Pacific (PT)'], ['America/Anchorage', 'Alaska (AKT)'], ['Pacific/Honolulu', 'Hawaii (HST)']]],
        ['Elsewhere', [['Europe/London', 'UK (London)'], ['Europe/Berlin', 'Central Europe (Berlin)'], ['Asia/Kolkata', 'India (IST)'], ['Asia/Singapore', 'Singapore'], ['Australia/Sydney', 'Sydney']]]
    ];
    function tzLabel(tz) {
        for (const [, zones] of CLIENT_TIMEZONES) {
            const hit = zones.find(z => z[0] === tz);
            if (hit) return hit[1];
        }
        return tz;
    }
    function tzOptionsHtml(selected) {
        let html = `<option value="">Not set</option>`;
        let known = false;
        CLIENT_TIMEZONES.forEach(([group, zones]) => {
            html += `<optgroup label="${escAttr(group)}">` + zones.map(([id, label]) => {
                if (id === selected) known = true;
                return `<option value="${escAttr(id)}"${id === selected ? ' selected' : ''}>${escapeHtml(label)}</option>`;
            }).join('') + '</optgroup>';
        });
        if (selected && !known) html += `<option value="${escAttr(selected)}" selected>${escapeHtml(selected)}</option>`;
        return html;
    }
    // Wall-clock time in a zone as a UTC-style millisecond count, so two zones can be subtracted.
    function tzWallMs(tz, now) {
        const p = {};
        new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
            .formatToParts(now).forEach(x => { p[x.type] = x.value; });
        return Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour % 24, +p.minute);
    }
    // The client's current time and how it relates to yours: { time: "3:42 PM CST", rel: "1 hr ahead", diff: 60 }, or null if the zone can't be read.
    function tzNowParts(tz) {
        try {
            const now = new Date();
            const time = new Intl.DateTimeFormat('en-US', { timeZone: tz, hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }).format(now);
            const mine = Intl.DateTimeFormat().resolvedOptions().timeZone;
            const diff = Math.round((tzWallMs(tz, now) - tzWallMs(mine, now)) / 60000);
            let rel = 'Same time as you';
            if (diff !== 0) {
                const h = Math.abs(diff) / 60;
                rel = `${+h.toFixed(2)} hr${h === 1 ? '' : 's'} ${diff > 0 ? 'ahead' : 'behind'}`;
            }
            return { time, rel, diff };
        } catch (e) {
            return null;
        }
    }
    function tzOverviewRow(tz) {
        if (!tz) return '';
        const n = tzNowParts(tz);
        const extra = n ? `<div class="drawer-tz-now"><span class="drawer-tz-time">${escapeHtml(n.time)}</span><span class="drawer-tz-rel${n.diff === 0 ? ' same' : ''}">${escapeHtml(n.rel)}</span></div>` : '';
        return `<div class="drawer-info-item"><div class="drawer-info-label">Time Zone</div><div class="drawer-info-value">${escapeHtml(tzLabel(tz))}</div>${extra}</div>`;
    }

    // First day of the 3-month window that ends on `raw` (YYYY-MM-DD, the as-of date), as YYYY-MM-DD.
    // A month-end as-of date starts on the 1st two months earlier (Nov 30 -> Sep 1, Mar 31 -> Jan 1);
    // any other date starts the day after it falls three months back (Nov 15 -> Aug 16).
    // null when `raw` isn't a usable date.
    function threeMonthWindowStart(raw) {
        const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(raw || '');
        if (!m || raw === '0000-00-00') return null;
        const y = +m[1], mo = +m[2] - 1, day = +m[3];
        const monthEnd = new Date(y, mo + 1, 0).getDate();
        let start;
        if (day === monthEnd) {
            start = new Date(y, mo - 2, 1);
        } else {
            const back = new Date(y, mo - 3, 1);
            const backEnd = new Date(back.getFullYear(), back.getMonth() + 1, 0).getDate();
            start = new Date(back.getFullYear(), back.getMonth(), Math.min(day, backEnd) + 1);
        }
        const pad = n => String(n).padStart(2, '0');
        return `${start.getFullYear()}-${pad(start.getMonth() + 1)}-${pad(start.getDate())}`;
    }
    // Date + time, for note/meeting timestamps (fmtDate above is date-only).
    // Built from two separate toLocaleString calls rather than one combined
    // string with a comma-replace — combining date and time options in one
    // call produces two commas ("Sep 11, 2026, 10:23 AM"), and replacing
    // "the first comma" silently grabs the wrong one.
    function fmtDateTime(raw) {
        if (!raw) return null;
        const d = new Date(raw.replace(' ', 'T'));
        if (isNaN(d.getTime())) return null;
        const datePart = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        const timePart = d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
        return datePart + ' · ' + timePart;
    }

    async function fetchEngagementData(id) {
        const res = await fetch('../api/get-engagement-details.php?id=' + encodeURIComponent(id));
        return res.json();
    }

    async function openDrawer(id) {
        drawerEl.classList.remove('closed');
        drawerScrimEl.classList.remove('hidden');
        document.getElementById('drawerBody').innerHTML = '<div class="drawer-loading">Loading&hellip;</div>';
        const data = await fetchEngagementData(id);
        if (!data.success) {
            closeDrawer();
            Swal.fire('Error', data.message || 'Failed to load engagement', 'error');
            return;
        }
        drawerData = data;
        renderDrawer(data);
        playDrawerEntrance();
    }

    // Staggered entrance for whatever renderDrawer just put in the body.
    function playDrawerEntrance() {
        const body = document.getElementById('drawerBody');
        const head = document.getElementById('drawerHeadText');
        body.scrollTop = 0;
        [...body.children].forEach((el, i) => el.style.setProperty('--i', Math.min(i + 1, 8)));
        head.style.setProperty('--i', 0);
        body.classList.remove('is-entering'); head.classList.remove('is-entering');
        void body.offsetWidth; // restart the animation if it was still running
        body.classList.add('is-entering'); head.classList.add('is-entering');
        setTimeout(() => { body.classList.remove('is-entering'); head.classList.remove('is-entering'); }, 900);
    }

    // Chip click inside the client strip: fade the current engagement out while the next one
    // loads, then bring it in, rather than blanking to "Loading..." and popping.
    let drawerSwitchToken = 0;
    async function switchDrawerTo(id) {
        const token = ++drawerSwitchToken;
        const body = document.getElementById('drawerBody');
        const head = document.getElementById('drawerHeadText');
        body.classList.remove('is-entering'); head.classList.remove('is-entering');
        body.classList.add('is-leaving'); head.classList.add('is-leaving');
        const [data] = await Promise.all([
            fetchEngagementData(id).catch(() => ({ success: false })),
            new Promise(r => setTimeout(r, 150))
        ]);
        if (token !== drawerSwitchToken) return; // a newer click took over
        if (!data.success) {
            body.classList.remove('is-leaving'); head.classList.remove('is-leaving');
            Swal.fire('Error', data.message || 'Failed to load engagement', 'error');
            return;
        }
        drawerData = data;
        renderDrawer(data);
        body.classList.remove('is-leaving'); head.classList.remove('is-leaving');
        playDrawerEntrance();
    }

    function closeDrawer() {
        drawerEl.classList.add('closed');
        drawerScrimEl.classList.add('hidden');
    }

    // Re-renders the open drawer from fresh data without losing your place in it, and
    // quietly refreshes the list behind it too (anything saved from the drawer can change
    // a row, a count or the due badge). The drawer doesn't wait for the list.
    async function refreshDrawer() {
        if (!drawerData) return;
        const listDone = refreshListBehind();
        const data = await fetchEngagementData(drawerData.engagement.eng_idno);
        if (data.success) {
            const body = document.getElementById('drawerBody');
            const top = body.scrollTop;
            drawerData = data;
            renderDrawer(data);
            body.scrollTop = top;
        }
        return listDone;
    }

    // The list behind the drawer (stat cards, flags, rows, the header's due badge) is
    // server-rendered, so after a save we re-fetch the page and swap those pieces in place.
    // That lets a change show up everywhere without a reload, which would close the
    // drawer's scroll position and flash the whole page.
    function bindListRows() {
        document.querySelectorAll('.reg-row').forEach(row => {
            row.addEventListener('click', () => openDrawer(row.dataset.id));
        });
        document.querySelectorAll('.row-actions button').forEach(btn => {
            btn.addEventListener('click', (ev) => {
                ev.stopPropagation();
                const id = btn.closest('.reg-row').dataset.id;
                if (btn.dataset.action === 'archive') archiveEngagement(id);
                else if (btn.dataset.action === 'delete') deleteEngagement(id);
            });
        });
    }
    // One list refresh at a time; a request made while one is running triggers a single re-run after it.
    let listRefreshing = null, listRefreshAgain = false;
    function refreshListBehind() {
        if (listRefreshing) { listRefreshAgain = true; return listRefreshing; }
        listRefreshing = doRefreshListBehind().finally(() => {
            listRefreshing = null;
            if (listRefreshAgain) { listRefreshAgain = false; refreshListBehind(); }
        });
        return listRefreshing;
    }
    async function doRefreshListBehind() {
        try {
            const res = await fetch(location.pathname + location.search, { credentials: 'same-origin', cache: 'no-store' });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
            const cur = document.querySelector('.main-container');
            const next = doc.querySelector('.main-container');
            const toolbar = cur && cur.querySelector('.toolbar');
            if (!cur || !next || !toolbar || !next.querySelector('.toolbar')) throw new Error('unexpected page');

            const nextDue = doc.querySelector('.hdr-due');
            const curDue = document.querySelector('.hdr-due');
            if (nextDue && curDue) curDue.replaceWith(document.importNode(nextDue, true));
            ['.page-sub', '.stat-row'].forEach(sel => {
                const a = cur.querySelector(sel), b = next.querySelector(sel);
                if (a && b) a.innerHTML = b.innerHTML;
            });
            ['#attentionLink', '#dueSoonLink'].forEach(sel => {
                const a = cur.querySelector(sel + ' span:last-child'), b = next.querySelector(sel + ' span:last-child');
                if (a && b) a.textContent = b.textContent;
            });
            while (toolbar.nextElementSibling) toolbar.nextElementSibling.remove();
            for (let n = next.querySelector('.toolbar').nextElementSibling; n; n = n.nextElementSibling) {
                cur.appendChild(document.importNode(n, true));
            }
            bindListRows();
            applyFilters();
        } catch (error) {
            console.error('List refresh failed:', error);
            location.reload(); // fall back to the old behaviour so the list is never left stale
        }
    }
    // After a save inside the drawer: refresh the drawer where you are, the list behind it, then confirm.
    async function applyDrawerUpdate(toastMessage) {
        await refreshDrawer();
        if (toastMessage) showToast(toastMessage);
    }

    function reopenDrawerAfterReload(id, extraFlag) {
        sessionStorage.setItem('reopenDrawerFor', id);
        if (extraFlag) sessionStorage.setItem(extraFlag, 'true');
    }

    // Quick status change from the drawer header popover. Reloads (rather than
    // refreshing the drawer in place) because a status change can move the
    // engagement into a different section on the list behind it.
    async function updateEngagementStatus(engagementId, newStatus) {
        try {
            const response = await fetch('../api/update-engagement.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ engagement_id: engagementId, eng_status: newStatus })
            });
            const data = await response.json();
            if (data.success) {
                await applyDrawerUpdate('Engagement updated successfully');
            } else {
                Swal.fire('Error', data.message || 'Failed to update status', 'error');
            }
        } catch (error) {
            console.error('Error:', error);
            Swal.fire('Error', 'Failed to update status', 'error');
        }
    }

    function renderDrawer(data) {
        const eng = data.engagement;
        const timeline = data.timeline || {};
        const team = data.team || [];

        document.getElementById('drawerEngId').textContent = eng.eng_idno;
        document.getElementById('drawerClientName').textContent = eng.eng_name;

        const statusInfo = STATUS_META[eng.eng_status] || { label: eng.eng_status, var: '--text-muted' };
        const statusOptionsHtml = Object.entries(STATUS_META).map(([key, meta]) => `
            <div class="drawer-status-popover-item ${key === eng.eng_status ? 'current' : ''}" data-status="${key}">
                <span class="dot" style="background:var(${meta.var})"></span>${escapeHtml(meta.label)}<span class="check"><i class="bi bi-check"></i></span>
            </div>
        `).join('');
        let badgeHtml = `
            <div class="drawer-status-wrap" id="drawerStatusWrap">
                <button class="drawer-badge drawer-status-badge" id="drawerStatusBadge" style="background:color-mix(in srgb, var(${statusInfo.var}) 12%, transparent); color:var(${statusInfo.var})">
                    ${escapeHtml(statusInfo.label)} <i class="bi bi-chevron-down"></i>
                </button>
                <div class="drawer-status-popover" id="drawerStatusPopover">${statusOptionsHtml}</div>
            </div>
        `;
        const auditTypes = (eng.eng_audit_type || '').split(',').map(t => t.trim()).filter(Boolean);
        // Each audit type is its own engagement, so say which one this drawer is: the
        // client name alone is identical across a client's SOC 2 and PCI lines.
        badgeHtml = auditTypes.map(t => `<span class="drawer-badge b-type">${escapeHtml(t)}</span>`).join('') + badgeHtml;
        if (eng.eng_repeat === 'Y') {
            badgeHtml += `<span class="drawer-badge b-repeat"><i class="bi bi-arrow-repeat"></i> Repeat</span>`;
        }
        document.getElementById('drawerBadgeRow').innerHTML = badgeHtml;

        document.getElementById('drawerStatusBadge').addEventListener('click', (ev) => {
            ev.stopPropagation();
            document.getElementById('drawerStatusPopover').classList.toggle('open');
        });
        document.querySelectorAll('#drawerStatusPopover .drawer-status-popover-item').forEach(item => {
            item.addEventListener('click', (ev) => {
                ev.stopPropagation();
                document.getElementById('drawerStatusPopover').classList.remove('open');
                if (item.dataset.status !== eng.eng_status) {
                    updateEngagementStatus(eng.eng_idno, item.dataset.status);
                }
            });
        });

        let period = 'N/A';
        let periodNote = '';
        if (eng.eng_start_period && eng.eng_end_period) {
            period = `${fmtDate(eng.eng_start_period) || 'N/A'} – ${fmtDate(eng.eng_end_period) || 'N/A'}`;
        } else if (eng.eng_as_of_date) {
            period = 'As of ' + (fmtDate(eng.eng_as_of_date) || 'N/A');
            // Small reference line: where the 3-month window ending on the as-of date begins.
            const winStart = fmtDate(threeMonthWindowStart(eng.eng_as_of_date));
            if (winStart) periodNote = `<div class="drawer-info-sub">3-month period starts ${escapeHtml(winStart)}</div>`;
        } else if (eng.eng_soc_type === 'Readiness Assessment') {
            period = 'No set period';
            periodNote = `<div class="drawer-info-sub">Evidence from the last 90 days</div>`;
        }
        const reportTypeRow = eng.eng_soc_type
            ? `<div class="drawer-info-item"><div class="drawer-info-label">Report Type</div><div class="drawer-info-value">${escapeHtml(eng.eng_soc_type === 'Type 1' ? 'Type I' : (eng.eng_soc_type === 'Type 2' ? 'Type II' : (eng.eng_soc_type === 'Readiness Assessment' ? 'Readiness Assessment (RA)' : eng.eng_soc_type)))}</div></div>`
            : '';

        const checklistMode = pciChecklistMode(eng);
        // Other engagements of the same client (eng_client): one click opens that entity's own drawer,
        // with its own timeline, dates, team and DOL. Only shown when there are siblings.
        const siblings = data.siblings || [];
        const clientStripHtml = (eng.eng_client && siblings.length) ? `
            <div class="drawer-client-strip">
                <div class="drawer-client-label"><i class="bi bi-diagram-3" aria-hidden="true"></i> ${escapeHtml(eng.eng_client)} <span class="n">&middot; ${siblings.length + 1} engagements</span></div>
                <div class="drawer-client-chips">
                    <span class="drawer-client-chip current" aria-current="true">${escapeHtml(eng.eng_name)}</span>
                    ${siblings.map(sib => `<button type="button" class="drawer-client-chip" data-open="${escAttr(sib.eng_idno)}" title="${escAttr(sib.eng_audit_type || '')}">${escapeHtml(sib.eng_name)}</button>`).join('')}
                </div>
            </div>` : '';
        document.getElementById('drawerBody').innerHTML = `
            <div id="drawerSetupBanner"></div>
            ${clientStripHtml}
            <div class="drawer-section">
                <div class="drawer-section-head"><div class="drawer-section-title"><span class="dot" style="background:var(--ink)"></span>Overview</div></div>
                <div class="drawer-info-grid">
                    <div class="drawer-info-item"><div class="drawer-info-label">Location</div><div class="drawer-info-value">${escapeHtml(eng.eng_location || 'N/A')}</div></div>
                    ${tzOverviewRow(eng.eng_timezone)}
                    <div class="drawer-info-item"><div class="drawer-info-label">Review Period</div><div class="drawer-info-value">${escapeHtml(period)}</div>${periodNote}</div>
                    <div class="drawer-info-item"><div class="drawer-info-label">Audit Type</div><div class="drawer-info-value">${escapeHtml(auditTypes.join(', ') || 'N/A')}</div></div>
                    ${reportTypeRow}
                    ${auditTypes.includes('PCI') ? `<div class="drawer-info-item"><div class="drawer-info-label">ROC Delivery</div><div class="drawer-info-value">${escapeHtml(fmtDate(eng.eng_roc_delivery_date) || 'Not set')}</div></div>` : ''}
                    <div class="drawer-info-item"><div class="drawer-info-label">Manager</div><div class="drawer-info-value">${escapeHtml(eng.eng_manager || 'Unassigned')}</div></div>
                    <div class="drawer-info-item"><div class="drawer-info-label">Point of Contact</div><div class="drawer-info-value">${escapeHtml(eng.eng_poc || 'N/A')}</div></div>
                </div>
            </div>

            <div class="drawer-section">
                <div class="drawer-section-head"><div class="drawer-section-title"><span class="dot" style="background:var(--caution)"></span>Details</div></div>
                <div class="drawer-details-grid">
                    <div class="drawer-info-item"><div class="drawer-info-label">Created</div><div class="drawer-info-value muted">${fmtDate(eng.eng_created) || 'N/A'}</div></div>
                    <div class="drawer-info-item"><div class="drawer-info-label">Last Updated</div><div class="drawer-info-value muted">${fmtDate(eng.eng_updated) || 'N/A'}</div></div>
                    <div class="drawer-info-item"><div class="drawer-info-label">Archive Date</div><div class="drawer-info-value muted">${fmtDate(eng.eng_archive) || 'Not archived'}</div></div>
                    <div class="drawer-info-item drawer-detail-scope"><div class="drawer-info-label">Scope</div><div class="drawer-info-value">${escapeHtml(eng.eng_scope || 'N/A')}</div></div>
                    ${(eng.eng_tsc || auditTypes.includes('SOC 2')) ? `<div class="drawer-info-item drawer-detail-scope"><div class="drawer-info-label">Trust Services Criteria</div><div class="drawer-info-value">${escapeHtml(eng.eng_tsc || 'N/A')}</div></div>` : ''}
                </div>
            </div>

            <div class="drawer-section">
                <div class="drawer-section-head">
                    <div class="drawer-section-title"><span class="dot" style="background:var(--senior)"></span>Notes &amp; Meetings</div>
                </div>
                <div class="mtg-actions">
                    <button class="mtg-action-btn t-planning" id="mtgOpenPlanning" type="button"><i class="bi bi-clipboard2-check"></i> Planning Meeting</button>
                    <button class="mtg-action-btn t-client" id="mtgOpenClient" type="button"><i class="bi bi-camera-video"></i> Client Planning</button>
                    <button class="mtg-action-btn t-weekly" id="mtgOpenWeekly" type="button"><i class="bi bi-arrow-repeat"></i> Weekly Status</button>
                    <button class="mtg-action-btn t-general" id="mtgOpenGeneral" type="button"><i class="bi bi-pencil"></i> Note</button>
                </div>
                <div class="note-log" id="drawerNoteLog"></div>
            </div>

            <div class="drawer-section">
                <div class="drawer-section-head">
                    <div class="drawer-section-title"><span class="dot" style="background:var(--good)"></span>Time</div>
                    <button class="drawer-link-btn" id="drawerAddTimeBtn" type="button">+ Add time</button>
                </div>
                <div id="drawerTimeContent"></div>
            </div>

            <div class="drawer-section">
                <div class="drawer-section-head">
                    <div class="drawer-section-title"><span class="dot" style="background:var(--manager)"></span>Team (DOL)</div>
                    <div style="display:flex; gap:0.9rem;">
                        <button class="drawer-link-btn" id="drawerCopyDolBtn" title="Copy each person's duties as a message you can paste into Teams"><i class="bi bi-clipboard" aria-hidden="true"></i> Copy DOL</button>
                        <button class="drawer-link-btn" id="drawerManageTeamBtn">Manage Team</button>
                    </div>
                </div>
                <div id="drawerTeamContent"></div>
            </div>

            <div class="drawer-section">
                <div class="drawer-section-head">
                    <div class="drawer-section-title"><span class="dot" style="background:var(--good)"></span>${checklistMode === 'only' ? 'PCI Checklist' : 'Timeline &amp; Key Dates'}</div>
                    ${checklistMode === 'only' ? '' : `<div style="display:flex; gap:0.9rem;">
                        <button class="drawer-link-btn" id="drawerImportTimelineBtn">Import Timeline</button>
                        <button class="drawer-link-btn" id="drawerEditTimelineBtn">Edit Timeline</button>
                    </div>`}
                </div>
                <div id="drawerPlanningDocRow" class="drawer-planning-doc-row"></div>
                ${checklistMode === 'only'
                    ? `<div id="drawerChecklistContent"></div>
                <div class="drawer-tl-hint">Click a step to mark it complete. The date it was completed is recorded.</div>`
                    : `<div id="drawerTimelineContent"></div>
                <div class="drawer-tl-hint">Click a date to mark it complete or incomplete.</div>`}
                ${checklistMode === 'off' ? `<div class="drawer-addck-row"><button class="drawer-link-btn" id="drawerAddChecklistBtn"><i class="bi bi-plus-lg"></i> Add PCI checklist</button></div>` : ''}
            </div>
            ${checklistMode === 'on' ? `
            <div class="drawer-section">
                <div class="drawer-section-head">
                    <div class="drawer-section-title"><span class="dot" style="background:var(--good)"></span>PCI Checklist</div>
                    <button class="drawer-link-btn" id="drawerRemoveChecklistBtn" title="Hide the checklist (ticked steps are kept)">Remove</button>
                </div>
                <div id="drawerChecklistContent"></div>
                <div class="drawer-tl-hint">Click a step to mark it complete. The date it was completed is recorded.</div>
            </div>` : ''}
        `;

        updateDrawerSetupBanner(eng, team, auditTypes, timeline, data.checklist || {});
        renderDrawerTeam(team, auditTypes);
        renderDrawerTime(data.time || [], team);
        renderNoteLog(data.notes || []);
        wireMeetingButtons();
        if (checklistMode !== 'only') renderDrawerTimeline(timeline, eng.eng_idno);
        if (checklistMode === 'only' || checklistMode === 'on') renderDrawerChecklist(data.checklist || {}, eng);
        renderPlanningDocRow(eng);
        document.querySelectorAll('.drawer-client-chip[data-open]').forEach(btn => {
            btn.addEventListener('click', () => switchDrawerTo(btn.dataset.open));
        });

        document.getElementById('drawerManageTeamBtn').addEventListener('click', openManageTeamModal);
        document.getElementById('drawerCopyDolBtn').addEventListener('click', copyDolMessage);
        document.getElementById('drawerAddTimeBtn')?.addEventListener('click', () => openTimeEntryModal());
        document.getElementById('drawerEditTimelineBtn')?.addEventListener('click', () => openEditTimelineModal());
        document.getElementById('drawerImportTimelineBtn')?.addEventListener('click', () => {
            document.getElementById('timelineImportFileInput').click();
        });
        document.getElementById('drawerAddChecklistBtn')?.addEventListener('click', () => setPciChecklist(eng.eng_idno, true));
        document.getElementById('drawerRemoveChecklistBtn')?.addEventListener('click', () => setPciChecklist(eng.eng_idno, false));
    }

    // ===================================================================
    // TIME (engagement_time_entries)
    // Hours logged against this engagement, compared with the hours budgeted
    // across its team (engagement_team.budgeted_hours). Entries come from this
    // section, or from the Desk Ctrl Panel's Log time button (source 'desk panel').
    // Saves go through applyDrawerUpdate(), so the drawer refreshes in place.
    // ===================================================================
    // Suggested tasks for the Task field (you can still type anything). Keep in step with LOG_TIME_TASKS in the Desk Ctrl Panel's config.js.
    const TIME_TASKS = ['Internal Planning Call', 'Planning Memo', 'IRL', 'Client Planning Call', 'FW Calls', 'FW Documentation', 'Admin', 'Meetings', 'Conclusion Memo', 'Draft Report', 'Other'];

    function fmtLoggedHours(minutes) {
        return String(+(Number(minutes || 0) / 60).toFixed(2));
    }

    function renderDrawerTime(entries, team) {
        const el = document.getElementById('drawerTimeContent');
        if (!el) return;
        const totalMin = entries.reduce((n, e) => n + Number(e.minutes || 0), 0);
        const hrs = +(totalMin / 60).toFixed(2);
        const budget = (team || []).reduce((n, m) => n + (parseFloat(m.budgeted_hours) || 0), 0);

        let summary = `<div class="time-summary"><span class="time-total">${hrs}</span><span class="time-unit">hrs logged</span>`;
        if (budget > 0) {
            const pct = Math.min(100, Math.round((hrs / budget) * 100));
            summary += `<span class="time-budget">of ${+budget.toFixed(2)} hrs budgeted</span></div>`;
            summary += `<div class="time-bar"><i class="${hrs > budget ? 'over' : ''}" style="width:${pct}%"></i></div>`;
        } else {
            summary += `<span class="time-budget">(no hours budgeted)</span></div><div class="time-bar"><i style="width:0"></i></div>`;
        }

        if (!entries.length) {
            el.innerHTML = summary + '<div class="time-empty">No time logged yet.</div>';
            return;
        }
        el.innerHTML = summary + entries.map(e => `
            <div class="time-entry">
                <div class="time-entry-date">${escapeHtml(fmtDate(e.entry_date) || e.entry_date)}</div>
                <div class="time-entry-hrs">${fmtLoggedHours(e.minutes)} h</div>
                <div class="time-entry-main">
                    <div class="time-entry-note">${e.task ? `<strong>${escapeHtml(e.task)}</strong>` : ''}${e.task && e.note ? ' &middot; ' : ''}${e.note ? escapeHtml(e.note) : (e.task ? '' : '<span style="color:var(--text-muted)">No task or note</span>')}</div>
                    <div class="time-entry-by">${escapeHtml(e.author_name || 'Unknown')}${e.source === 'desk panel' ? '<span class="time-tag">Desk panel</span>' : ''}</div>
                </div>
                <button class="time-icon-btn" type="button" data-time-edit="${escAttr(String(e.entry_id))}" aria-label="Edit"><i class="bi bi-pencil"></i></button>
                <button class="time-icon-btn" type="button" data-time-del="${escAttr(String(e.entry_id))}" aria-label="Delete"><i class="bi bi-trash"></i></button>
            </div>
        `).join('');
        el.querySelectorAll('[data-time-edit]').forEach(btn => btn.addEventListener('click', () => {
            openTimeEntryModal(entries.find(x => String(x.entry_id) === btn.dataset.timeEdit));
        }));
        el.querySelectorAll('[data-time-del]').forEach(btn => btn.addEventListener('click', () => deleteTimeEntry(btn.dataset.timeDel)));
    }

    function localYmd(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    async function openTimeEntryModal(entry) {
        const today = localYmd(new Date());
        const defaultDate = entry ? entry.entry_date : today;
        const result = await Swal.fire({
            title: entry ? 'Edit time' : 'Add time',
            customClass: { popup: 'time-modal-popup' },
            html: `
                <div class="time-form">
                    <div class="time-form-row">
                        <div class="time-field">
                            <label class="time-lbl" for="time_date">Date</label>
                            <input id="time_date" type="date" class="swal2-input" max="${today}" value="${escAttr(defaultDate)}">
                        </div>
                        <div class="time-field">
                            <label class="time-lbl" for="time_hours">Hours</label>
                            <input id="time_hours" type="number" class="swal2-input" min="0.5" max="24" step="0.5" inputmode="decimal" placeholder="e.g. 1.5" value="${entry ? fmtLoggedHours(entry.minutes) : ''}">
                        </div>
                    </div>
                    <div class="time-chips" aria-label="Quick hours">${[0.5, 1, 1.5, 2, 4, 8].map(h => `<button type="button" class="time-chip" data-h="${h}">${h} h</button>`).join('')}</div>
                    <div class="time-field">
                        <label class="time-lbl" for="time_task">Task</label>
                        <input id="time_task" list="time_task_list" class="swal2-input" maxlength="60" placeholder="Pick or type a task" value="${escAttr(entry ? (entry.task || '') : '')}">
                        <datalist id="time_task_list">${TIME_TASKS.map(t => `<option value="${escAttr(t)}"></option>`).join('')}</datalist>
                    </div>
                    <div class="time-field">
                        <label class="time-lbl" for="time_note">Note <small>(optional)</small></label>
                        <input id="time_note" type="text" class="swal2-input" maxlength="500" value="${escAttr(entry ? (entry.note || '') : '')}">
                    </div>
                </div>`,
            showCancelButton: true,
            confirmButtonText: entry ? 'Save' : 'Add time',
            focusConfirm: false,
            didOpen: () => {
                const hoursEl = document.getElementById('time_hours');
                const syncChips = () => document.querySelectorAll('.time-chip').forEach(c => c.classList.toggle('on', parseFloat(hoursEl.value) === parseFloat(c.dataset.h)));
                document.querySelectorAll('.time-chip').forEach(chip => chip.addEventListener('click', () => {
                    hoursEl.value = chip.dataset.h;
                    syncChips();
                }));
                hoursEl.addEventListener('input', syncChips);
                syncChips();
                hoursEl.focus();
            },
            preConfirm: () => {
                const hours = parseFloat(document.getElementById('time_hours').value);
                const date = document.getElementById('time_date').value;
                if (!date) { Swal.showValidationMessage('Pick a date'); return false; }
                if (!(hours >= 0.5 && hours <= 24)) { Swal.showValidationMessage('Enter hours between 0.5 and 24'); return false; }
                if (Math.round(hours * 2) !== hours * 2) { Swal.showValidationMessage('Use half hours: 0.5, 1, 1.5, 2 ...'); return false; }
                return { hours, entry_date: date, task: document.getElementById('time_task').value.trim(), note: document.getElementById('time_note').value.trim() };
            }
        });
        if (!result.isConfirmed) return;
        try {
            const payload = entry ? { entry_id: entry.entry_id, ...result.value } : { engagement_idno: drawerData.engagement.eng_idno, ...result.value };
            const res = await fetch(entry ? '../api/update-time-entry.php' : '../api/add-time-entry.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.message || 'Could not save the time entry');
            await applyDrawerUpdate(entry ? 'Time updated' : 'Time added');
        } catch (err) {
            Swal.fire('Error', (err && err.message) || 'Could not save the time entry', 'error');
        }
    }

    async function deleteTimeEntry(entryId) {
        const ok = await Swal.fire({ title: 'Delete this time entry?', icon: 'warning', showCancelButton: true, confirmButtonText: 'Delete' });
        if (!ok.isConfirmed) return;
        try {
            const res = await fetch('../api/delete-time-entry.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ entry_id: Number(entryId) })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.message || 'Could not delete the time entry');
            await applyDrawerUpdate('Time entry deleted');
        } catch (err) {
            Swal.fire('Error', (err && err.message) || 'Could not delete the time entry', 'error');
        }
    }

    // "Add PCI checklist" / "Remove" on an engagement that has PCI plus other types.
    async function setPciChecklist(engagementId, enabled) {
        try {
            const res = await fetch('../api/set-pci-checklist.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ engagement_id: engagementId, enabled })
            });
            const data = await res.json();
            if (!data.success) throw new Error(data.message || 'Failed to update the checklist');
            await refreshDrawer();
        } catch (err) {
            console.error('Error:', err);
            Swal.fire('Error', (err && err.message) || 'Failed to update the checklist', 'error');
        }
    }

    // The PCI checklist: phases of steps, each a checkbox that records the date it
    // was completed. Ticking saves immediately; the drawer and the list behind it
    // both refresh in place (see refreshDrawer / refreshListBehind), no page reload.
    function renderDrawerChecklist(checklist, eng) {
        const el = document.getElementById('drawerChecklistContent');
        if (!el) return;
        const allKeys = PCI_CHECKLIST.flatMap(p => Object.keys(p.steps));
        const doneCount = allKeys.filter(k => checklist[k]).length;
        const pct = Math.round((doneCount / allKeys.length) * 100);
        // ROC delivery date, with how late / close it is until the final ROC is delivered
        let rocLine = '';
        if (eng.eng_roc_delivery_date) {
            const delivered = !!checklist[PCI_FINAL_STEP];
            const today = new Date(); today.setHours(0, 0, 0, 0);
            const days = Math.round((new Date(eng.eng_roc_delivery_date + 'T00:00:00') - today) / 86400000);
            let note = '';
            if (delivered) note = '<span class="done">delivered</span>';
            else if (days < 0) note = `<span class="overdue">${Math.abs(days)} day${Math.abs(days) === 1 ? '' : 's'} late</span>`;
            else if (days === 0) note = '<span class="soon">due today</span>';
            else if (days <= 5) note = `<span class="soon">due in ${days} day${days === 1 ? '' : 's'}</span>`;
            rocLine = `<div class="drawer-ck-roc">ROC delivery <b>${escapeHtml(fmtDate(eng.eng_roc_delivery_date) || '')}</b> ${note}</div>`;
        }
        el.innerHTML = `
            ${rocLine}
            <div class="drawer-ck-summary"><span>${doneCount} of ${allKeys.length} steps</span><div class="drawer-ck-bar"><span style="width:${pct}%"></span></div><span>${pct}%</span></div>
            ${PCI_CHECKLIST.map(phase => {
                const keys = Object.keys(phase.steps);
                const phaseDone = keys.filter(k => checklist[k]).length;
                return `<div class="drawer-ck-phase"><span>${escapeHtml(phase.phase)}</span><span class="n">${phaseDone}/${keys.length}</span></div>` +
                    keys.map(k => {
                        const at = checklist[k];
                        return `<div class="drawer-ck-item ${at ? 'done' : ''}" data-step="${escAttr(k)}" data-done="${at ? '1' : '0'}" title="Click to mark ${at ? 'incomplete' : 'complete'}">
                            <span class="drawer-ck-box"><i class="bi bi-check-lg"></i></span>
                            <span class="drawer-ck-label">${escapeHtml(phase.steps[k])}</span>
                            <span class="drawer-ck-date">${at ? escapeHtml(fmtDate(String(at).slice(0, 10)) || '') : ''}</span>
                        </div>`;
                    }).join('');
            }).join('')}`;

        el.querySelectorAll('.drawer-ck-item').forEach(item => {
            item.addEventListener('click', async () => {
                const key = item.dataset.step;
                const wasDone = item.dataset.done === '1';
                item.classList.toggle('done', !wasDone); // show the tick right away; the refresh below confirms it
                try {
                    const res = await fetch('../api/update-checklist-step.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ engagement_id: eng.eng_idno, step_key: key, completed: !wasDone })
                    });
                    const data = await res.json();
                    if (!data.success) throw new Error(data.message || 'Failed to update the checklist');
                    // Re-render the drawer in place (scroll kept) and refresh the list behind it:
                    // "N of 12 steps", Archive Ready and Needs Attention all update without a reload.
                    await refreshDrawer();
                    const fresh = document.querySelector('#drawerChecklistContent .drawer-ck-item[data-step="' + CSS.escape(key) + '"]');
                    if (fresh) {
                        fresh.classList.add('just-changed');
                        setTimeout(() => fresh.classList.remove('just-changed'), 1400);
                    }
                } catch (err) {
                    refreshDrawer(); // put the checklist back to what the server has
                    console.error('Error:', err);
                    Swal.fire('Error', (err && err.message) || 'Failed to update the checklist', 'error');
                }
            });
        });
    }

    // ---------- Planning doc (uploaded screenshot of the client's key-dates table) ----------
    // eng_planning_doc holds one stored filename per line: an engagement can have several.
    function planningDocFiles(eng) {
        return (eng.eng_planning_doc || '').split(/\r?\n/).map(f => f.trim()).filter(Boolean);
    }

    // The drawer shows a single button: "Planning Docs (N)" opens the window below,
    // and with none yet it is a direct "Upload Planning Doc".
    function renderPlanningDocRow(eng) {
        const row = document.getElementById('drawerPlanningDocRow');
        const n = planningDocFiles(eng).length;
        row.innerHTML = n
            ? `<button class="drawer-link-btn" id="drawerDocsBtn"><i class="bi bi-images"></i> Planning Docs (${n})</button>`
            : `<button class="drawer-link-btn" id="drawerUploadDocBtn"><i class="bi bi-upload"></i> Upload Planning Doc</button>`;
        document.getElementById(n ? 'drawerDocsBtn' : 'drawerUploadDocBtn').addEventListener('click', () => {
            if (n) openDocsManager();
            else document.getElementById('planningDocFileInput').click();
        });
    }

    // ---------- Planning docs window ----------
    const docsScrim = document.getElementById('docsModalScrim');
    let docsConfirming = null; // the file waiting on an inline "remove it?" answer (no second popup: it would replace this one)

    function openDocsManager() {
        docsConfirming = null;
        renderDocsManager();
        docsScrim.classList.add('open');
    }
    function closeDocsManager() {
        docsScrim.classList.remove('open');
        docsConfirming = null;
    }
    function docUrl(idno, file) {
        return '../api/view-engagement-screenshot.php?id=' + encodeURIComponent(idno) + '&file=' + encodeURIComponent(file);
    }

    function renderDocsManager() {
        if (!drawerData) return;
        const eng = drawerData.engagement;
        const files = planningDocFiles(eng);
        document.getElementById('docsModalSub').textContent = files.length
            ? files.length + (files.length === 1 ? ' doc' : ' docs') + ' on ' + eng.eng_idno
            : 'Nothing uploaded for ' + eng.eng_idno + ' yet';
        const list = document.getElementById('docsList');
        if (!files.length) {
            list.innerHTML = '<div class="docs-empty">No planning docs yet. Add one below.</div>';
            return;
        }
        list.innerHTML = files.map((file, i) => {
            const name = files.length > 1 ? 'Planning doc ' + (i + 1) : 'Planning doc';
            const thumb = `<img class="docs-thumb" data-doc-open="${i}" src="${escAttr(docUrl(eng.eng_idno, file))}" alt="${escAttr(name)}" loading="lazy">`;
            if (docsConfirming === file) {
                return `<div class="docs-row confirming">${thumb}
                    <div class="docs-confirm-text">Remove ${escapeHtml(name)}? This can't be undone.</div>
                    <div class="docs-actions">
                        <button type="button" class="mtg-btn mtg-btn-sm" data-doc-cancel>Cancel</button>
                        <button type="button" class="mtg-btn mtg-btn-sm mtg-btn-danger" data-doc-confirm="${i}">Remove</button>
                    </div></div>`;
            }
            return `<div class="docs-row">${thumb}
                <div class="docs-name">${escapeHtml(name)}</div>
                <div class="docs-actions">
                    <button type="button" class="mtg-btn mtg-btn-sm" data-doc-open="${i}">View</button>
                    <button type="button" class="mtg-btn mtg-btn-sm mtg-btn-danger" data-doc-remove="${i}">Remove</button>
                </div></div>`;
        }).join('');

        list.querySelectorAll('[data-doc-open]').forEach(el => {
            el.addEventListener('click', () => openDocLightbox(docUrl(eng.eng_idno, files[Number(el.dataset.docOpen)])));
        });
        list.querySelectorAll('[data-doc-remove]').forEach(btn => {
            btn.addEventListener('click', () => { docsConfirming = files[Number(btn.dataset.docRemove)]; renderDocsManager(); });
        });
        list.querySelectorAll('[data-doc-cancel]').forEach(btn => {
            btn.addEventListener('click', () => { docsConfirming = null; renderDocsManager(); });
        });
        list.querySelectorAll('[data-doc-confirm]').forEach(btn => {
            btn.addEventListener('click', async () => {
                const file = files[Number(btn.dataset.docConfirm)];
                btn.disabled = true;
                try {
                    const res = await fetch('../api/delete-engagement-screenshot.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ engagement_id: eng.eng_idno, file: file })
                    });
                    const data = await res.json();
                    if (!data.success) throw new Error(data.message || 'Failed to remove planning doc');
                    docsConfirming = null;
                    await refreshDrawer();   // also refreshes the "Planning Docs (N)" button behind this window
                    renderDocsManager();
                } catch (err) {
                    console.error('Error:', err);
                    docsConfirming = null;
                    renderDocsManager();
                    Swal.fire('Error', (err && err.message) || 'Failed to remove planning doc', 'error');
                }
            });
        });
    }

    document.getElementById('docsAddBtn').addEventListener('click', () => document.getElementById('planningDocFileInput').click());
    document.getElementById('docsDoneBtn').addEventListener('click', closeDocsManager);
    document.getElementById('docsModalClose').addEventListener('click', closeDocsManager);
    docsScrim.addEventListener('click', (ev) => { if (ev.target === docsScrim) closeDocsManager(); });
    window.addEventListener('keydown', (ev) => {
        if (ev.key === 'Escape' && docsScrim.classList.contains('open') && !document.getElementById('docLightboxScrim').classList.contains('open')) {
            closeDocsManager();
        }
    });

    document.getElementById('planningDocFileInput').addEventListener('change', async (ev) => {
        const file = ev.target.files[0];
        ev.target.value = '';
        if (!file || !drawerData) return;

        const formData = new FormData();
        formData.append('engagement_id', drawerData.engagement.eng_idno);
        formData.append('screenshot', file);

        try {
            const res = await fetch('../api/upload-engagement-screenshot.php', { method: 'POST', body: formData });
            const data = await res.json();
            if (data.success) {
                await refreshDrawer();
                if (docsScrim.classList.contains('open')) renderDocsManager();
            } else {
                Swal.fire('Error', data.message || 'Failed to upload screenshot', 'error');
            }
        } catch (err) {
            console.error('Error:', err);
            Swal.fire('Error', 'Failed to upload screenshot', 'error');
        }
    });

    // Same completeness check as PHP's getSetupInfo() (dashboard.php) — team,
    // DOL for whatever audit types actually need it, a timeline that's
    // actually been filled out, and a planning doc. Kept here client-side
    // (rather than a round-trip) since the drawer already has the team,
    // timeline, and engagement data in hand the moment it opens.
    //
    // PCI-only engagements: see the matching comment on PHP's getSetupInfo()
    // — neither timeline nor planning doc is independently required, only
    // having neither counts as missing.
    const DOL_GRACE_DAYS = 2; // keep in step with PHP's DOL_GRACE_DAYS
    function drawerSetupStatus(team, auditTypes, timeline, hasPlanningDoc, checklist) {
        const hasTeam = team.length > 0;
        const isPciOnly = auditTypes.length === 1 && auditTypes[0] === 'PCI';
        const relevant = auditTypes.filter(t => DOL_AUDIT_TYPES.hasOwnProperty(t));
        // DOL isn't flagged until DOL_GRACE_DAYS after the internal planning call (ticked, else its date).
        const callRaw = timeline && (timeline.internal_planning_call_completed_at || timeline.internal_planning_call_date);
        let dolDue = false;
        if (callRaw) {
            const d = new Date(String(callRaw).slice(0, 10) + 'T00:00:00');
            d.setDate(d.getDate() + DOL_GRACE_DAYS);
            const today = new Date(); today.setHours(0, 0, 0, 0);
            dolDue = d <= today;
        }
        const dolComplete = !hasTeam || !dolDue || relevant.every(auditType => {
            const field = DOL_AUDIT_TYPES[auditType];
            return team.some(m => !!m[field]);
        });
        const hasTimeline = !!timeline && TIMELINE_STEPS.some(step =>
            !!timeline[step.date] || (step.startDate && !!timeline[step.startDate])
        );
        // A PCI-only engagement has no timeline: any ticked checklist step is its "filled out".
        const hasChecklistProgress = isPciOnly && Object.keys(checklist || {}).length > 0;

        const missing = [];
        if (!hasTeam) missing.push('No team');
        if (isPciOnly) {
            if (!hasChecklistProgress && !hasPlanningDoc) missing.push('No checklist progress or planning doc');
        } else {
            if (!hasTimeline) missing.push('No timeline');
            if (!hasPlanningDoc) missing.push('No planning doc');
        }
        if (hasTeam && !dolComplete) missing.push('DOL incomplete');

        return { hasTeam, dolComplete, hasTimeline: hasTimeline || hasChecklistProgress, hasPlanningDoc, missing, needsSetup: missing.length > 0 };
    }

    function updateDrawerSetupBanner(eng, team, auditTypes, timeline, checklist) {
        const banner = document.getElementById('drawerSetupBanner');
        if (!banner) return;
        const status = drawerSetupStatus(team, auditTypes, timeline, !!eng.eng_planning_doc, checklist);
        if (!status.needsSetup) { banner.innerHTML = ''; return; }
        banner.innerHTML = `
            <div class="drawer-setup-banner">
                <i class="bi bi-exclamation-triangle-fill"></i>
                <div><b>Onboarding incomplete:</b> ${status.missing.map(escapeHtml).join(' &middot; ')}</div>
            </div>
        `;
    }

    // One row per distinct person on the team, merging their (possibly
    // several — one per audit type they have DOL on) engagement_team rows
    // into a single record with an emp_ids array. Shared by the read-only
    // Team card below and the Planning Meeting note's independence list,
    // which both need "every unique person on this team," just laid out
    // differently.
    function groupTeamMembers(team, auditTypes) {
        const relevantAuditTypes = auditTypes.filter(t => DOL_AUDIT_TYPES.hasOwnProperty(t));
        const grouped = {};
        team.forEach(member => {
            const key = member.emp_name + '|' + member.role;
            if (!grouped[key]) {
                const dolMap = {};
                relevantAuditTypes.forEach(auditType => {
                    const field = DOL_AUDIT_TYPES[auditType];
                    if (member[field]) {
                        dolMap[auditType] = member[field].split(',').map(t => t.trim()).filter(Boolean);
                    }
                });
                grouped[key] = {
                    emp_name: member.emp_name, role: (member.role || '').toLowerCase(), audit_types: dolMap,
                    emp_ids: [], independent: member.emp_independent || null, budgeted_hours: member.budgeted_hours
                };
            }
            // Every engagement_team row for this person (one per audit type
            // they have DOL on) needs to be updated together when the
            // independence attestation is set — it's a fact about the
            // person on this engagement, not about one specific row.
            grouped[key].emp_ids.push(member.emp_id);
        });
        return Object.values(grouped);
    }

    // "Copy DOL": the team's duties as a message to paste into a Teams chat or channel. First names
    // only, everyone except the manager (seniors, then staff, then interns), names in bold:
    //   **Garrett**: CC1, CC6, CC8
    //   **Alex**: CC2, CC3, CC4, CC5, CC7, CC9
    // When duties exist for more than one audit type, one block per type, headed by the type:
    //   __**SOC 1**__ (bold and underlined)
    //   **Ameer**: CO1, CO7
    //
    //   SOC 2
    //   **Ameer**: CC2, CC5
    // A block lists the people who have duties of that type. Someone with no duties at all (any type)
    // is shown as "None" in every block unless left out, which copyDolMessage() asks about first.
    const dolFirstName = m => (m.emp_name || '').trim().split(/\s+/)[0] || m.emp_name;
    const dolHasAny = m => Object.values(m.audit_types).some(tags => tags.length);
    function dolRecipients(team, auditTypes) {
        const order = { senior: 0, staff: 1, intern: 2 };
        return groupTeamMembers(team, auditTypes)
            .filter(m => m.role !== 'manager')
            .sort((a, b) => (order[a.role] ?? 9) - (order[b.role] ?? 9));
    }
    // leaveOut: Set of emp_name for no-duties people the user chose not to include.
    function buildDolMessage(people, auditTypes, leaveOut) {
        leaveOut = leaveOut || new Set();
        const included = people.filter(m => dolHasAny(m) || !leaveOut.has(m.emp_name));
        const types = auditTypes.filter(t => DOL_AUDIT_TYPES.hasOwnProperty(t) && included.some(m => (m.audit_types[t] || []).length));
        const blocks = [];
        if (types.length > 1) {
            types.forEach(t => blocks.push({
                heading: t,
                lines: included
                    .filter(m => (m.audit_types[t] || []).length || !dolHasAny(m))
                    .map(m => ({ first: dolFirstName(m), dol: (m.audit_types[t] || []).length ? sortDolTags(m.audit_types[t], t).join(', ') : 'None' })),
            }));
        } else {
            blocks.push({
                heading: '',
                lines: included.map(m => {
                    const groups = Object.entries(m.audit_types).filter(([, tags]) => tags.length);
                    return { first: dolFirstName(m), dol: groups.length ? groups.map(([t, tags]) => sortDolTags(tags, t).join(', ')).join('; ') : 'None' };
                }),
            });
        }
        const lineHtml = l => '<b>' + escapeHtml(l.first) + '</b>: ' + escapeHtml(l.dol);
        return {
            count: included.length,
            html: '<div>' + blocks.map(bl => (bl.heading ? '<b><u>' + escapeHtml(bl.heading) + '</u></b><br>' : '') + bl.lines.map(lineHtml).join('<br>')).join('<br><br>') + '</div>',
            text: blocks.map(bl => (bl.heading ? bl.heading + '\n' : '') + bl.lines.map(l => l.first + ': ' + l.dol).join('\n')).join('\n\n'),
        };
    }

    // Puts rich text (bold survives pasting into Teams) and a plain-text version on the clipboard.
    async function copyRichText(html, text) {
        try {
            if (navigator.clipboard && window.ClipboardItem) {
                await navigator.clipboard.write([new ClipboardItem({
                    'text/html': new Blob([html], { type: 'text/html' }),
                    'text/plain': new Blob([text], { type: 'text/plain' }),
                })]);
                return true;
            }
        } catch (e) { /* fall through to the older way */ }
        const holder = document.createElement('div');
        holder.innerHTML = html;
        holder.style.cssText = 'position:fixed; left:-9999px; top:0; white-space:pre-wrap;';
        document.body.appendChild(holder);
        const range = document.createRange();
        range.selectNodeContents(holder);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        sel.removeAllRanges();
        holder.remove();
        return ok;
    }

    async function copyDolMessage() {
        const eng = drawerData?.engagement;
        if (!eng) return;
        const auditTypes = (eng.eng_audit_type || '').split(',').map(t => t.trim()).filter(Boolean);
        const people = dolRecipients(drawerData.team || [], auditTypes);
        if (!people.length) { showToast('No senior, staff or intern on this engagement to copy yet.'); return; }

        const finish = ok => showToast(ok ? 'DOL copied. Paste it into Teams.' : 'Could not copy. Your browser blocked the clipboard.');
        const noDol = people.filter(m => !dolHasAny(m));
        if (!noDol.length) {
            const msg = buildDolMessage(people, auditTypes);
            finish(await copyRichText(msg.html, msg.text));
            return;
        }

        // Some seniors/staff have no duties yet: ask whether each should appear as "None". The copy
        // happens inside preConfirm (the click on "Copy") so the browser still counts it as a user action.
        const roleLabel = m => ROLE_LABELS[m.role] || m.role;
        const result = await Swal.fire({
            title: noDol.length === 1 ? 'Include ' + dolFirstName(noDol[0]) + '?' : 'Include people with no DOL?',
            html: `<div style="text-align:left; font-size:13.5px;">
                    <p style="margin:0 0 0.8rem; overflow-wrap:normal; word-break:normal;">${noDol.length === 1 ? 'This person has' : 'These people have'} no DOL assigned. Ticked people are included in the message as "None".</p>
                    ${noDol.map((m, i) => `
                        <label style="display:flex; align-items:center; gap:0.6rem; padding:0.5rem 0.2rem; cursor:pointer;">
                            <input type="checkbox" class="dol-none-check" data-name="${escAttr(m.emp_name)}" checked style="width:16px; height:16px;">
                            <span style="font-weight:600;">${escapeHtml(m.emp_name)}</span>
                            <span style="font-size:11px; opacity:0.7; text-transform:uppercase; letter-spacing:0.04em;">${escapeHtml(roleLabel(m))}</span>
                        </label>`).join('')}
                </div>`,
            showCancelButton: true,
            confirmButtonText: 'Copy',
            cancelButtonText: 'Cancel',
            confirmButtonColor: 'var(--ink)',
            background: swalColors().background,
            color: swalColors().color,
            preConfirm: async () => {
                const leaveOut = new Set([...document.querySelectorAll('.dol-none-check')].filter(c => !c.checked).map(c => c.dataset.name));
                const msg = buildDolMessage(people, auditTypes, leaveOut);
                if (!msg.count) return 'empty';
                return (await copyRichText(msg.html, msg.text)) ? 'ok' : 'blocked';
            },
        });
        if (!result.isConfirmed) return;
        if (result.value === 'empty') showToast('Nothing to copy: everyone was left out.');
        else finish(result.value === 'ok');
    }

    function renderDrawerTeam(team, auditTypes) {
        const el = document.getElementById('drawerTeamContent');
        if (!team.length) {
            el.innerHTML = '<div class="drawer-team-empty">No team assigned yet.</div>';
            return;
        }

        let manager = null;
        const bucketed = { senior: [], staff: [], intern: [] };
        groupTeamMembers(team, auditTypes).forEach(m => {
            if (m.role === 'manager') { manager = manager || m; }
            else if (bucketed[m.role]) { bucketed[m.role].push(m); }
        });

        function dolLinesHtml(member) {
            const groups = Object.entries(member.audit_types).filter(([, tags]) => tags.length);
            if (!groups.length) return '<span class="drawer-no-dol">No DOL assigned</span>';
            return '<div class="drawer-dol-lines">' + groups.map(([auditType, tags]) => `
                <div class="drawer-dol-line">
                    <span class="drawer-dol-audit-label">${escapeHtml(auditType)}</span>
                    <span class="drawer-dol-chips-wrap">${sortDolTags(tags, auditType).map(t => `<span class="drawer-dol-chip ${DOL_TYPE_CLASS[auditType] || ''}">${escapeHtml(t)}</span>`).join('')}</span>
                </div>
            `).join('') + '</div>';
        }

        // Independence is an audit-conflict-of-interest attestation, per
        // person per engagement. Read-only here now — it's set for the
        // whole team in one pass from the Planning Meeting note instead of
        // a separate popup per person (see openMeetingModal('planning')
        // below). Unanswered shows a neutral outline, not a red X — an X
        // specifically means "confirmed NOT independent," not "hasn't said
        // yet."
        function independenceIconHtml(member) {
            const val = member.independent;
            const icon = val === 'Y' ? 'bi-check-circle-fill' : val === 'N' ? 'bi-x-circle-fill' : 'bi-question-circle';
            const cls = val === 'Y' ? 'yes' : val === 'N' ? 'no' : 'unset';
            const title = val === 'Y' ? 'Confirmed independent from client' : val === 'N' ? 'Confirmed NOT independent from client' : 'Independence not confirmed yet — set during a Planning Meeting note';
            return `<span class="drawer-independence-badge ${cls}" title="${title}"><i class="bi ${icon}"></i></span>`;
        }

        function hoursBadgeHtml(member) {
            const h = fmtHours(member.budgeted_hours);
            return h !== null ? `<span class="drawer-hours-badge">${h} hrs budgeted</span>` : '';
        }

        let html = '';
        if (manager) {
            html += `
                <div class="drawer-team-lead-row">
                    <div class="drawer-avatar" style="background:var(--manager)">${initials(manager.emp_name)}</div>
                    <div><div class="drawer-lead-name">${escapeHtml(manager.emp_name)}</div><div class="drawer-lead-role">Manager</div></div>
                    ${hoursBadgeHtml(manager)}
                    ${independenceIconHtml(manager)}
                </div>
            `;
        }
        [['senior', 'Senior'], ['staff', 'Staff'], ['intern', 'Intern']].forEach(([roleKey, roleLabel]) => {
            if (!bucketed[roleKey].length) return;
            html += `<div class="drawer-role-group"><div class="drawer-role-group-label">${roleLabel} (${bucketed[roleKey].length})</div>`;
            bucketed[roleKey].forEach(member => {
                html += `
                    <div class="drawer-member-row">
                        <div class="drawer-avatar" style="background:var(--${roleKey})">${initials(member.emp_name)}</div>
                        <div class="drawer-member-info">
                            <div class="drawer-member-name">${escapeHtml(member.emp_name)} ${hoursBadgeHtml(member)}</div>
                            ${dolLinesHtml(member)}
                        </div>
                        ${independenceIconHtml(member)}
                    </div>
                `;
            });
            html += '</div>';
        });

        if (!manager && !html) {
            html = '<div class="drawer-team-empty">No team assigned yet.</div>';
        }
        el.innerHTML = html;
    }

    const NOTE_TYPE_META = {
        planning: { label: 'Planning Meeting', icon: 'bi-clipboard2-check' },
        client:   { label: 'Client Planning',  icon: 'bi-camera-video' },
        weekly:   { label: 'Weekly Status',    icon: 'bi-arrow-repeat' },
        general:  { label: 'Note',             icon: 'bi-pencil' },
        inbox:    { label: 'From Inbox',       icon: 'bi-inbox' },
    };

    function renderNoteLog(notes) {
        const el = document.getElementById('drawerNoteLog');
        if (!el) return;
        if (!notes || !notes.length) {
            el.innerHTML = '<div class="note-empty">No notes logged yet.</div>';
            return;
        }
        el.innerHTML = notes.map(note => {
            const meta = NOTE_TYPE_META[note.note_type] || NOTE_TYPE_META.general;
            let indepHtml = '';
            if (note.independence_snapshot) {
                let snapshot = null;
                try { snapshot = JSON.parse(note.independence_snapshot); } catch (e) { snapshot = null; }
                if (snapshot) {
                    indepHtml = '<div class="note-indep-summary">' + Object.entries(snapshot).map(([name, val]) => {
                        const cls = val === 'Y' ? 'yes' : val === 'N' ? 'no' : '';
                        const icon = val === 'Y' ? 'bi-check-circle-fill' : val === 'N' ? 'bi-x-circle-fill' : 'bi-question-circle';
                        return `<span class="note-indep-chip ${cls}"><i class="bi ${icon}"></i> ${escapeHtml(name)}</span>`;
                    }).join('') + '</div>';
                }
            }
            // A client-wide note: say so, and which engagement it was logged on if that isn't this one.
            let scopeTag = '';
            if (note.note_scope === 'client' && drawerData?.engagement?.eng_client) {
                const from = (note.engagement_idno && note.engagement_idno !== drawerData.engagement.eng_idno)
                    ? ' &middot; from ' + escapeHtml(note.source_name || note.engagement_idno) : '';
                scopeTag = `<span class="note-scope-tag"><i class="bi bi-people" aria-hidden="true"></i> All ${escapeHtml(drawerData.engagement.eng_client)}${from}</span>`;
            }
            return `
                <div class="note-entry t-${escAttr(note.note_type)}">
                    <div class="note-type-rail"></div>
                    <div class="note-entry-body">
                        <div class="note-entry-head">
                            <span class="note-type-label"><i class="bi ${meta.icon}"></i> ${meta.label}</span>
                            ${scopeTag}
                            <span class="note-meta">${escapeHtml(note.author_name || 'Unknown')} &middot; ${fmtDateTime(note.created_at) || ''}${note.edited_at ? ` &middot; <span class="note-edited" title="Edited ${escAttr(fmtDateTime(note.edited_at) || '')}">edited</span>` : ''}</span>
                            ${(note.note_type !== 'inbox' && note.note_id) ? `<button type="button" class="note-edit-btn" data-note-id="${escAttr(note.note_id)}" title="Edit note" aria-label="Edit note"><i class="bi bi-pencil-square"></i></button>` : ''}
                        </div>
                        <div class="note-text">${escapeHtml(note.note_text)}</div>
                        ${indepHtml}
                    </div>
                </div>
            `;
        }).join('');
        el.querySelectorAll('.note-edit-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const note = notes.find(n => String(n.note_id) === btn.dataset.noteId && n.note_type !== 'inbox');
                if (note) openNoteEdit(note);
            });
        });
    }

    // Edit the words of one log entry (everything else about it stays as logged).
    let editingNoteId = null;
    function openNoteEdit(note) {
        editingNoteId = note.note_id;
        const meta = NOTE_TYPE_META[note.note_type] || NOTE_TYPE_META.general;
        document.getElementById('mtgEditSub').textContent = meta.label + ' \u00b7 logged ' + (fmtDateTime(note.created_at) || '');
        const textEl = document.getElementById('mtgEditText');
        textEl.value = note.note_text || '';
        textEl.style.borderColor = '';
        document.getElementById('mtgEditError').style.display = 'none';
        document.getElementById('mtgModalEdit').classList.add('open');
        textEl.focus();
        textEl.setSelectionRange(textEl.value.length, textEl.value.length);
    }
    function saveNoteEdit() {
        const textEl = document.getElementById('mtgEditText');
        const text = textEl.value.trim();
        if (!text) { textEl.style.borderColor = 'var(--critical)'; textEl.focus(); return; }
        const btn = document.getElementById('mtgSaveEdit');
        const errEl = document.getElementById('mtgEditError');
        errEl.style.display = 'none';
        const fail = (msg) => { errEl.textContent = msg; errEl.style.display = 'block'; };
        btn.disabled = true;
        btn.textContent = 'Saving\u2026';
        fetch('../api/update-engagement-note.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ note_id: editingNoteId, note_text: text })
        })
        .then(r => r.json())
        .then(data => {
            btn.disabled = false;
            btn.textContent = 'Save changes';
            if (!data.success) { fail(data.message || 'Could not save the note'); return; }
            document.getElementById('mtgModalEdit').classList.remove('open');
            refreshDrawer();
        })
        .catch(err => {
            btn.disabled = false;
            btn.textContent = 'Save changes';
            fail('Could not save: ' + err.message);
        });
    }
    document.getElementById('mtgSaveEdit')?.addEventListener('click', saveNoteEdit);
    document.getElementById('mtgEditText')?.addEventListener('keydown', (ev) => {
        if ((ev.metaKey || ev.ctrlKey) && ev.key === 'Enter') saveNoteEdit();
    });

    // ===================================================================
    // NOTES & MEETINGS MODALS
    // Four buttons feeding one log (engagement_notes via
    // api/add-engagement-note.php) instead of the old single eng_notes
    // field and the old per-person independence popup.
    //
    // The 4 *trigger* buttons (mtgOpenPlanning etc.) live inside
    // drawerBody's innerHTML template, same as everything else in the
    // drawer — rebuilt from scratch every renderDrawer() call, which means
    // any listener attached to them only lasts until the next render.
    // wireMeetingButtons() (bottom of this block) re-attaches them fresh
    // and is called from renderDrawer() itself, same as renderNoteLog()
    // and renderDrawerTeam() already are. The 4 *modals* they open are
    // different: static markup, siblings of .drawer, never rebuilt — so
    // their own close/save buttons only need wiring once, below.
    // ===================================================================
    const MTG_CONFIG = {
        planning: { scrim: 'mtgModalPlanning', text: 'mtgPlanningText', save: 'mtgSavePlanning', savingLabel: 'Saving…', savedLabel: 'Save Planning Meeting' },
        client:   { scrim: 'mtgModalClient',   text: 'mtgClientText',   save: 'mtgSaveClient',   savingLabel: 'Saving…', savedLabel: 'Save Notes' },
        weekly:   { scrim: 'mtgModalWeekly',    text: 'mtgWeeklyText',   save: 'mtgSaveWeekly',   savingLabel: 'Saving…', savedLabel: 'Save Notes' },
        general:  { scrim: 'mtgModalGeneral',   text: 'mtgGeneralText',  save: 'mtgSaveGeneral',  savingLabel: 'Saving…', savedLabel: 'Save Note' },
    };

    // { emp_name: 'Y'|'N'|null } — current picks in the open Planning
    // Meeting modal, seeded from each member's live emp_independent and
    // edited in place via the segmented control before saving.
    let planningIndepState = {};
    let planningIndepMembers = []; // grouped team members currently shown, incl. their emp_ids — set together with planningIndepState so save doesn't have to re-derive it

    function renderPlanningIndepList() {
            const team = drawerData?.team || [];
            const auditTypes = (drawerData?.engagement?.eng_audit_type || '').split(',').map(t => t.trim()).filter(Boolean);
            const members = groupTeamMembers(team, auditTypes);
            const clientName = drawerData?.engagement?.eng_name || 'this client';
            document.getElementById('mtgIndepLabel').textContent = `Independence — confirmed independent from ${clientName}?`;

            planningIndepMembers = members;
            const list = document.getElementById('mtgIndepList');
            if (!members.length) {
                list.innerHTML = '<div class="note-empty">No team assigned yet — add a team before logging independence.</div>';
                planningIndepState = {};
                return;
            }
            planningIndepState = {};
            members.forEach(m => { planningIndepState[m.emp_name] = m.independent || null; });

            function paint() {
                list.innerHTML = members.map(m => {
                    const val = planningIndepState[m.emp_name];
                    return `
                        <div class="mtg-indep-row" data-emp-name="${escAttr(m.emp_name)}">
                            <div class="mtg-indep-avatar" style="background:var(--${m.role === 'manager' ? 'manager' : m.role})">${initials(m.emp_name)}</div>
                            <div class="mtg-indep-name-wrap">
                                <div class="mtg-indep-name">${escapeHtml(m.emp_name)}</div>
                                <div class="mtg-indep-role">${ROLE_LABELS[m.role] || m.role}</div>
                            </div>
                            <div class="mtg-indep-segmented">
                                <button type="button" data-val="Y" class="${val === 'Y' ? 'active yes' : ''}">Yes</button>
                                <button type="button" data-val="N" class="${val === 'N' ? 'active no' : ''}">No</button>
                                <button type="button" data-val="" class="${!val ? 'active unset' : ''}">&mdash;</button>
                            </div>
                        </div>
                    `;
                }).join('');
                list.querySelectorAll('.mtg-indep-row').forEach(row => {
                    const empName = row.dataset.empName;
                    row.querySelectorAll('.mtg-indep-segmented button').forEach(btn => {
                        btn.addEventListener('click', () => {
                            planningIndepState[empName] = btn.dataset.val || null;
                            paint();
                        });
                    });
                });
            }
            paint();
        }

        // "Who should see this?" — only offered when this engagement belongs to a client with other
        // engagements. Weekly Status and general Notes default to the whole client; Planning and
        // Client Planning default to this engagement (they mark its own timeline).
        const mtgScope = {};
        function renderMeetingScope(type) {
            const body = document.querySelector('#' + MTG_CONFIG[type].scrim + ' .mtg-modal-body');
            body.querySelector('.mtg-scope')?.remove();
            const eng = drawerData?.engagement;
            const sibs = drawerData?.siblings || [];
            mtgScope[type] = 'engagement';
            if (!eng?.eng_client || !sibs.length) return;
            mtgScope[type] = (type === 'weekly' || type === 'general') ? 'client' : 'engagement';
            const box = document.createElement('div');
            box.className = 'mtg-scope';
            box.innerHTML = `
                <label class="mtg-field-label">Who should see this?</label>
                <div class="mtg-scope-seg" role="group" aria-label="Who should see this note">
                    <button type="button" data-scope="engagement">This engagement only</button>
                    <button type="button" data-scope="client">All ${escapeHtml(eng.eng_client)} engagements (${sibs.length + 1})</button>
                </div>
                <div class="mtg-scope-hint"></div>`;
            const paint = () => {
                box.querySelectorAll('button').forEach(b => b.classList.toggle('active', b.dataset.scope === mtgScope[type]));
                const names = [eng.eng_name, ...sibs.map(x => x.eng_name)].join(', ');
                box.querySelector('.mtg-scope-hint').textContent = mtgScope[type] === 'client'
                    ? 'Shown on ' + names + '.' + ((type === 'planning' || type === 'client') ? ' Only this engagement\'s timeline is marked complete.' : '')
                    : 'Only shown on ' + eng.eng_name + '.';
            };
            box.querySelectorAll('button').forEach(b => b.addEventListener('click', () => { mtgScope[type] = b.dataset.scope; paint(); }));
            paint();
            body.querySelector('.mtg-textarea').insertAdjacentElement('afterend', box);
        }

        function openMeetingModal(type) {
            renderMeetingScope(type);
            if (type === 'planning') renderPlanningIndepList();
            document.getElementById(MTG_CONFIG[type].scrim).classList.add('open');
        }
        function closeMeetingModal(scrimEl) {
            scrimEl.classList.remove('open');
        }

        // The 4 trigger buttons live inside drawerBody's innerHTML — fresh
        // elements every renderDrawer() call — so this has to run again
        // each time too, unlike the modal wiring below it (called once,
        // since the modals themselves are static markup that never gets
        // rebuilt).
        function wireMeetingButtons() {
            document.getElementById('mtgOpenPlanning')?.addEventListener('click', () => openMeetingModal('planning'));
            document.getElementById('mtgOpenClient')?.addEventListener('click', () => openMeetingModal('client'));
            document.getElementById('mtgOpenWeekly')?.addEventListener('click', () => openMeetingModal('weekly'));
            document.getElementById('mtgOpenGeneral')?.addEventListener('click', () => openMeetingModal('general'));
        }

        document.querySelectorAll('.mtg-modal-scrim').forEach(scrimEl => {
            scrimEl.addEventListener('click', (ev) => { if (ev.target === scrimEl) closeMeetingModal(scrimEl); });
            scrimEl.querySelectorAll('[data-mtg-close]').forEach(btn => btn.addEventListener('click', () => closeMeetingModal(scrimEl)));
        });
        window.addEventListener('keydown', (ev) => {
            if (ev.key !== 'Escape') return;
            document.querySelectorAll('.mtg-modal-scrim.open').forEach(closeMeetingModal);
        });

        function saveMeetingNote(type) {
            const cfg = MTG_CONFIG[type];
            const textEl = document.getElementById(cfg.text);
            const text = textEl.value.trim();
            if (!text) { textEl.style.borderColor = 'var(--critical)'; textEl.focus(); return; }
            textEl.style.borderColor = '';

            const saveBtn = document.getElementById(cfg.save);
            saveBtn.disabled = true;
            saveBtn.textContent = cfg.savingLabel;

            const payload = {
                engagement_idno: drawerData.engagement.eng_idno,
                note_type: type,
                note_text: text,
                note_scope: mtgScope[type] || 'engagement',
            };
            if (type === 'planning') {
                payload.independence = planningIndepMembers.map(m => ({
                    emp_ids: m.emp_ids,
                    emp_name: m.emp_name,
                    value: planningIndepState[m.emp_name] || null,
                }));
            }

            fetch('../api/add-engagement-note.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(r => r.json())
            .then(data => {
                saveBtn.disabled = false;
                saveBtn.textContent = cfg.savedLabel;
                if (!data.success) {
                    Swal.fire('Error', data.message || 'Failed to save', 'error');
                    return;
                }
                textEl.value = '';
                closeMeetingModal(document.getElementById(cfg.scrim));
                refreshDrawer();
            })
            .catch(error => {
                saveBtn.disabled = false;
                saveBtn.textContent = cfg.savedLabel;
                console.error('Error:', error);
                Swal.fire('Error', 'Failed to save: ' + error.message, 'error');
            });
        }

        document.getElementById('mtgSavePlanning')?.addEventListener('click', () => saveMeetingNote('planning'));
        document.getElementById('mtgSaveClient')?.addEventListener('click', () => saveMeetingNote('client'));
        document.getElementById('mtgSaveWeekly')?.addEventListener('click', () => saveMeetingNote('weekly'));
        document.getElementById('mtgSaveGeneral')?.addEventListener('click', () => saveMeetingNote('general'));

    function renderDrawerTimeline(timeline, engagementId) {
        const el = document.getElementById('drawerTimelineContent');
        const today = new Date();
        today.setHours(0, 0, 0, 0);

        el.innerHTML = TIMELINE_STEPS.map(step => {
            const rawDate = timeline[step.date];
            const completedAt = timeline[step.completed];
            let dotClass = '';
            let dateClass = '';
            let dateLabel = 'Not set';

            if (rawDate) {
                dateLabel = fmtDate(rawDate) || 'Not set';
                // Steps with a startDate (currently the two fieldwork phases)
                // show as a range once both ends are on file — the end date
                // still drives overdue/complete, the start is display-only.
                if (step.startDate) {
                    const startLabel = fmtDate(timeline[step.startDate]);
                    if (startLabel) dateLabel = `${startLabel} - ${dateLabel}`;
                }
                const due = new Date(rawDate + 'T00:00:00');
                if (completedAt) {
                    dotClass = 'done';
                } else if (due < today) {
                    dotClass = 'overdue';
                    dateClass = 'overdue';
                }
            } else {
                dateClass = 'empty';
            }

            return `
                <div class="drawer-tl-item" data-date-field="${step.date}" data-completed-field="${step.completed}" data-checked="${completedAt ? '1' : '0'}" title="Click to mark ${completedAt ? 'incomplete' : 'complete'}">
                    <span class="drawer-tl-dot ${dotClass}"></span>
                    <div class="drawer-tl-info">
                        <div class="drawer-tl-label">${escapeHtml(step.label)}</div>
                        <div class="drawer-tl-date ${dateClass}">${escapeHtml(dateLabel)}</div>
                    </div>
                    ${completedAt ? `<span class="drawer-tl-done" title="Date it was checked off">${escapeHtml(fmtDate(String(completedAt).slice(0, 10)) || '')}</span>` : ''}
                </div>
            `;
        }).join('');

        el.querySelectorAll('.drawer-tl-item').forEach(item => {
            item.addEventListener('click', async () => {
                const dateField = item.dataset.dateField;
                const completedField = item.dataset.completedField;
                const isChecked = item.dataset.checked === '1';
                const completedDateTime = !isChecked ? localDateTimeStamp() : null;
                try {
                    const response = await fetch('../api/update-timeline-checkbox.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            engagement_id: engagementId,
                            date_field: dateField,
                            completed_field: completedField,
                            completed_datetime: completedDateTime
                        })
                    });
                    const data = await response.json();
                    if (data.success) {
                        // Completing a date (especially the final report) can change the row's
                        // due state and sort position in the list behind the drawer, so refresh
                        // both in place; the changed step then flashes so the update is visible.
                        item.classList.add('is-saving');
                        await applyDrawerUpdate();
                        const fresh = [...document.querySelectorAll('#drawerTimelineContent .drawer-tl-item')]
                            .find(el => el.dataset.dateField === dateField);
                        if (fresh) {
                            fresh.classList.add('just-changed');
                            setTimeout(() => fresh.classList.remove('just-changed'), 1400);
                        }
                    } else {
                        Swal.fire('Error', data.message || 'Failed to update timeline', 'error');
                    }
                } catch (error) {
                    console.error('Error:', error);
                    Swal.fire('Error', 'Failed to update timeline', 'error');
                }
            });
        });
    }

    // ---------- Manage Team modal — split workspace (roster + detail panel) ----------
    // Redesigned from the old two-column-list-plus-Edit-modal flow (mocked up
    // as a Claude Artifact first, per Garrett — "B: Split Workspace" was the
    // direction picked). Master/detail like the dashboard list + drawer
    // itself: the roster stays visible on the left at all times, and
    // selecting someone (or hitting "Add Team Member") opens their full
    // editor on the right, in place — no nested Swal for Edit, no nested
    // Swal for the delete confirm (a second Swal.fire() while this one is
    // open replaces the shared popup instance and closes this one, same
    // issue the old new-employee role picker had to work around). Add/Edit/
    // Remove all patch currentTeam and re-render in place rather than
    // reloading — only closing the modal itself reloads, to refresh the
    // drawer behind it.
    function openManageTeamModal() {
        const engagementId = drawerData.engagement.eng_idno;
        let currentTeam = (drawerData.team || []).slice();
        const auditTypesArray = (drawerData.engagement.eng_audit_type || '').split(',').map(t => t.trim()).filter(Boolean);
        const relevantAuditTypes = auditTypesArray.filter(type => DOL_AUDIT_TYPES.hasOwnProperty(type));
        const roleOrder = ['manager', 'senior', 'staff', 'intern'];

        let selectedEmpId = null;
        let mode = 'detail'; // 'detail' (right pane bound to selectedEmpId) | 'add' (right pane is the search form)
        let confirmingRemoveId = null;
        let filterQuery = '';

        const bodyHTML = `
            <div class="team3-body">
                <div class="team3-left">
                    <div class="team3-left-head">
                        <input type="text" id="team3_filter" placeholder="Filter roster…" autocomplete="off">
                        <button type="button" class="team3-link-btn team3-add-btn" id="team3_add_btn"><i class="bi bi-plus"></i> Add Team Member</button>
                    </div>
                    <div class="team3-list" id="team3_list"></div>
                </div>
                <div class="team3-right" id="team3_right"></div>
            </div>
        `;

        Swal.fire({
            title: 'Manage Team Members',
            html: bodyHTML,
            showConfirmButton: false,
            width: '980px',
            heightAuto: false,
            customClass: { popup: 'team3-modal-popup' },
            didOpen: () => {
                renderList();
                renderRight();
                document.getElementById('team3_add_btn').addEventListener('click', () => {
                    mode = 'add';
                    selectedEmpId = null;
                    confirmingRemoveId = null;
                    renderList();
                    renderRight();
                });
                document.getElementById('team3_filter').addEventListener('input', (e) => {
                    filterQuery = e.target.value.trim().toLowerCase();
                    renderList();
                });
            },
            willClose: () => {
                // Only the team changed, but its badges and the Needs Attention counts show elsewhere too.
                applyDrawerUpdate();
            }
        });

        function renderList() {
            const listEl = document.getElementById('team3_list');
            if (!listEl) return;

            if (currentTeam.length === 0) {
                listEl.innerHTML = `<div class="team3-empty-list">No team members yet.<br>Add someone to get started.</div>`;
                return;
            }

            const visible = currentTeam.filter(m => !filterQuery || m.emp_name.toLowerCase().includes(filterQuery));
            if (visible.length === 0) {
                listEl.innerHTML = `<div class="team3-empty-list">No one matches "${escapeHtml(filterQuery)}".</div>`;
                return;
            }

            // Grouped the same way as the read-only Team card (renderDrawerTeam):
            // every manager gets its own lead row up top (plural, unlike that
            // function, which only ever shows the first one it finds — here
            // that'd silently make a second manager un-editable), everyone
            // else bucketed by role under a group label.
            const managers = [];
            const bucketed = { senior: [], staff: [], intern: [] };
            visible.forEach(m => {
                const roleKey = (m.role || '').toLowerCase();
                if (roleKey === 'manager') managers.push(m);
                else (bucketed[roleKey] || bucketed.staff).push(m);
            });

            let html = managers.map(m => renderListItem(m, true)).join('');
            [['senior', 'Senior'], ['staff', 'Staff'], ['intern', 'Intern']].forEach(([roleKey, roleLabel]) => {
                if (!bucketed[roleKey].length) return;
                html += `<div class="team3-role-group-label">${roleLabel} (${bucketed[roleKey].length})</div>`;
                html += bucketed[roleKey].map(m => renderListItem(m, false)).join('');
            });
            listEl.innerHTML = html;

            listEl.querySelectorAll('[data-select]').forEach(el => {
                el.addEventListener('click', () => {
                    selectedEmpId = el.dataset.select;
                    mode = 'detail';
                    confirmingRemoveId = null;
                    renderList();
                    renderRight();
                });
            });
        }

        function renderListItem(member, isLead) {
            const roleKey = (member.role || '').toLowerCase();
            const isSelected = mode === 'detail' && String(selectedEmpId) === String(member.emp_id);
            const roleColor = ROLE_COLOR_VAR[roleKey] || 'var(--ink)';
            const hoursBadge = fmtHours(member.budgeted_hours) !== null
                ? `<span class="team3-hours-badge">${fmtHours(member.budgeted_hours)} hrs budgeted</span>` : '';

            if (isLead) {
                return `
                    <div class="team3-item team3-lead-row ${isSelected ? 'selected' : ''}" data-select="${member.emp_id}">
                        <div class="team2-avatar" style="width:30px;height:30px;font-size:11.5px;background:${roleColor}">${escapeHtml(initials(member.emp_name))}</div>
                        <div class="team3-item-info">
                            <div class="team3-item-name">${escapeHtml(member.emp_name)}</div>
                            <div class="team3-lead-role-text team3-fg" style="--fg:${roleColor}">${ROLE_LABELS[roleKey] || member.role}</div>
                        </div>
                        ${hoursBadge}
                    </div>
                `;
            }

            // One line per audit type, each with its own label — matches the
            // read-only Team card's dolLinesHtml() rather than flowing every
            // type's chips into one row, which made it hard to tell a SOC 1
            // duty from a SOC 2 one at a glance (per Garrett). Role itself
            // isn't repeated per row here, same as the Team card — the group
            // label above already says it.
            const dolLines = relevantAuditTypes.map(auditType => {
                const fieldName = DOL_AUDIT_TYPES[auditType];
                const duties = (member[fieldName] || '').split(',').map(d => d.trim()).filter(Boolean);
                if (!duties.length) return '';
                const typeClass = DOL_TYPE_CLASS[auditType] || '';
                const chipsHtml = sortDolTags(duties, auditType).map(d => `<span class="drawer-dol-chip team3-fg ${typeClass}" style="--fg:${typeClass === 't-soc2' ? 'var(--senior)' : 'var(--ink)'}">${escapeHtml(d)}</span>`).join('');
                return `<div class="drawer-dol-line"><span class="drawer-dol-audit-label">${escapeHtml(auditType)}</span><span class="drawer-dol-chips-wrap">${chipsHtml}</span></div>`;
            }).join('');

            return `
                <div class="team3-item ${isSelected ? 'selected' : ''}" data-select="${member.emp_id}">
                    <div class="team2-avatar" style="width:26px;height:26px;font-size:10.5px;background:${roleColor}">${escapeHtml(initials(member.emp_name))}</div>
                    <div class="team3-item-info">
                        <div class="team3-item-name">${escapeHtml(member.emp_name)} ${hoursBadge}</div>
                        ${dolLines ? `<div class="team3-item-dols">${dolLines}</div>` : `<span class="drawer-no-dol">No DOL assigned</span>`}
                    </div>
                </div>
            `;
        }

        function renderRight() {
            const right = document.getElementById('team3_right');
            if (!right) return;

            if (mode === 'add') {
                right.innerHTML = `
                    <div class="team3-add-panel">
                        <h3 style="font-size:14px; font-weight:700; margin:0 0 1rem; color:var(--text-primary);">Add someone to this engagement</h3>
                        <div class="team2-field">
                            <input type="text" id="team3_add_search" class="swal2-input" placeholder="Search employees…" autocomplete="off" style="margin:0; width:100%; font-size:13px;">
                        </div>
                        <div id="team3_add_results"></div>
                    </div>
                `;
                wireAddPanel();
                return;
            }

            const member = currentTeam.find(m => String(m.emp_id) === String(selectedEmpId));
            if (!member) {
                right.innerHTML = `
                    <div class="team3-right-empty">
                        <i class="bi bi-people"></i>
                        <div>Select a team member on the left,<br>or add someone new to this engagement.</div>
                    </div>
                `;
                return;
            }
            right.innerHTML = renderDetailPanel(member);
            wireDetailPanel(member);
        }

        function renderDetailPanel(member) {
            const roleKey = (member.role || '').toLowerCase();
            const dolColumnsHtml = relevantAuditTypes.map(auditType => `
                <div>
                    <div class="team2-dol-col-label">${auditType}</div>
                    <div class="team2-tag-input-box" data-field="${DOL_AUDIT_TYPES[auditType]}" data-audit-type="${escAttr(auditType)}">
                        <div class="tags"></div>
                        <input type="text" placeholder="Add duty…">
                    </div>
                </div>
            `).join('');
            const isConfirmingRemove = confirmingRemoveId !== null && String(confirmingRemoveId) === String(member.emp_id);

            return `
                <div class="team3-detail-head">
                    <div class="team2-avatar-lg" id="team3_detail_avatar" style="background:${ROLE_COLOR_VAR[roleKey] || 'var(--ink)'}">${escapeHtml(initials(member.emp_name))}</div>
                    <div>
                        <div class="team2-edit-name">${escapeHtml(member.emp_name)}</div>
                        <div class="team3-detail-role-text team3-fg" id="team3_detail_role_badge" style="--fg:${ROLE_COLOR_VAR[roleKey] || 'var(--ink)'}">${ROLE_LABELS[roleKey] || member.role}</div>
                    </div>
                </div>
                <div class="team3-field-row">
                    <div class="team3-field">
                        <label class="team2-edit-label">Role on this engagement</label>
                        <div class="team3-role-toggle" id="team3_role_segment">
                            ${roleOrder.map(role =>
                                `<button type="button" data-role="${role}" class="${role === roleKey ? 'active' : ''}">${ROLE_LABELS[role]}</button>`
                            ).join('')}
                        </div>
                    </div>
                    <div class="team3-field">
                        <label class="team2-edit-label">Budgeted hours</label>
                        <input type="number" id="team3_hours_input" class="team3-number-input" min="0" step="0.5"
                               placeholder="Not set" value="${fmtHours(member.budgeted_hours) ?? ''}">
                    </div>
                </div>
                <div class="team3-field" id="team3_dol_section" style="display:${roleKey === 'manager' ? 'none' : 'block'};">
                    <label class="team2-edit-label">Duties &amp; Responsibilities</label>
                    <div class="team3-dol-columns">${dolColumnsHtml}</div>
                    <div class="team2-tag-hint">e.g. CC1, CC2 — press Enter or comma to add a duty</div>
                </div>
                <div class="team3-detail-actions ${isConfirmingRemove ? 'is-confirming' : ''}">
                    ${isConfirmingRemove ? `
                        <div class="team3-remove-confirm">
                            <span class="team3-remove-confirm-text">Remove <b>${escapeHtml(member.emp_name)}</b> from this engagement?</span>
                            <button type="button" class="team2-btn team2-btn-secondary" id="team3_cancel_remove" style="padding:5px 10px;">Cancel</button>
                            <button type="button" class="team2-btn team3-fg" id="team3_confirm_remove" style="padding:5px 10px; background:var(--critical); --fg:#fff;">Remove</button>
                        </div>
                    ` : `<button type="button" class="team3-link-btn team3-link-btn-danger team3-fg" style="--fg:var(--critical)" id="team3_remove_btn">Remove from engagement</button>`}
                    <span style="display:flex; align-items:center; gap:10px;">
                        <span class="team3-saved-flash" id="team3_saved_flash"><i class="bi bi-check-circle-fill"></i> Saved</span>
                        <button type="button" class="team2-btn team2-btn-primary team3-fg" style="--fg:var(--card)" id="team3_save_btn">Save Changes</button>
                    </span>
                </div>
            `;
        }

        function wireDetailPanel(member) {
            let selectedRole = (member.role || '').toLowerCase();
            const tagState = {};
            relevantAuditTypes.forEach(auditType => {
                const fieldName = DOL_AUDIT_TYPES[auditType];
                tagState[fieldName] = (member[fieldName] || '').split(',').map(t => t.trim()).filter(Boolean);
            });

            document.querySelectorAll('#team3_right .team2-tag-input-box').forEach(box => {
                const fieldName = box.dataset.field;
                const auditType = box.dataset.auditType;
                const tagsEl = box.querySelector('.tags');
                const input = box.querySelector('input');

                // Re-sorts into canonical order every render (not just on
                // add) so removing a tag can't leave a stale order behind
                // either — reassigns tagState itself, not just a display
                // copy, so the delete button's index-based splice below
                // stays correct.
                function render() {
                    tagState[fieldName] = sortDolTags(tagState[fieldName], auditType);
                    tagsEl.innerHTML = tagState[fieldName].map((t, i) =>
                        `<span class="team2-tag-chip">${escapeHtml(t)}<button type="button" data-i="${i}">&times;</button></span>`
                    ).join('');
                    tagsEl.querySelectorAll('button').forEach(btn => {
                        btn.addEventListener('click', (ev) => {
                            ev.stopPropagation();
                            tagState[fieldName].splice(Number(btn.dataset.i), 1);
                            render();
                        });
                    });
                }
                render();
                box.addEventListener('click', () => input.focus());
                input.addEventListener('keydown', (ev) => {
                    if (ev.key === 'Enter' || ev.key === ',') {
                        ev.preventDefault();
                        const val = input.value.trim().replace(/,$/, '');
                        if (val && !tagState[fieldName].includes(val)) {
                            tagState[fieldName].push(val);
                            render();
                        }
                        input.value = '';
                    } else if (ev.key === 'Backspace' && !input.value && tagState[fieldName].length) {
                        tagState[fieldName].pop();
                        render();
                    }
                });
            });

            document.querySelectorAll('#team3_role_segment button').forEach(btn => {
                btn.addEventListener('click', () => {
                    document.querySelectorAll('#team3_role_segment button').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    selectedRole = btn.dataset.role;
                    document.getElementById('team3_detail_avatar').style.background = ROLE_COLOR_VAR[selectedRole] || 'var(--ink)';
                    const badge = document.getElementById('team3_detail_role_badge');
                    badge.style.setProperty('--fg', ROLE_COLOR_VAR[selectedRole] || 'var(--ink)');
                    badge.textContent = ROLE_LABELS[selectedRole];
                    document.getElementById('team3_dol_section').style.display = selectedRole === 'manager' ? 'none' : 'block';
                });
            });

            document.getElementById('team3_remove_btn')?.addEventListener('click', () => {
                confirmingRemoveId = member.emp_id;
                renderRight();
            });
            document.getElementById('team3_cancel_remove')?.addEventListener('click', () => {
                confirmingRemoveId = null;
                renderRight();
            });
            document.getElementById('team3_confirm_remove')?.addEventListener('click', () => {
                fetch('../api/delete-team-member.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ engagement_idno: engagementId, emp_id: member.emp_id })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        currentTeam = currentTeam.filter(m => String(m.emp_id) !== String(member.emp_id));
                        confirmingRemoveId = null;
                        selectedEmpId = null;
                        renderList();
                        renderRight();
                    } else {
                        Swal.fire('Error', data.message || 'Failed to remove team member', 'error');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    Swal.fire('Error', 'Failed to remove team member: ' + error.message, 'error');
                });
            });

            document.getElementById('team3_save_btn').addEventListener('click', () => {
                const saveBtn = document.getElementById('team3_save_btn');
                const updateData = {
                    engagement_idno: engagementId,
                    emp_id: member.emp_id,
                    emp_name: member.emp_name,
                    role: selectedRole,
                    budgeted_hours: document.getElementById('team3_hours_input').value
                };
                relevantAuditTypes.forEach(auditType => {
                    const fieldName = DOL_AUDIT_TYPES[auditType];
                    updateData[fieldName] = selectedRole === 'manager' ? '' : tagState[fieldName].join(', ');
                });

                saveBtn.disabled = true;
                saveBtn.textContent = 'Saving…';
                fetch('../api/update-team-member.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(updateData)
                })
                .then(response => response.json())
                .then(data => {
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Save Changes';
                    if (data.success) {
                        const idx = currentTeam.findIndex(m => String(m.emp_id) === String(member.emp_id));
                        if (idx !== -1) currentTeam[idx] = Object.assign({}, currentTeam[idx], data.member);
                        renderList();
                        const flash = document.getElementById('team3_saved_flash');
                        if (flash) {
                            flash.classList.add('show');
                            setTimeout(() => flash.classList.remove('show'), 1800);
                        }
                    } else {
                        Swal.fire('Error', data.message || 'Failed to update team member', 'error');
                    }
                })
                .catch(error => {
                    saveBtn.disabled = false;
                    saveBtn.textContent = 'Save Changes';
                    console.error('Error:', error);
                    Swal.fire('Error', 'Failed to update team member: ' + error.message, 'error');
                });
            });
        }

        function wireAddPanel() {
            const input = document.getElementById('team3_add_search');
            const results = document.getElementById('team3_add_results');
            if (!input || !results) return;
            input.focus();

            let debounceTimer = null;
            input.addEventListener('input', () => {
                clearTimeout(debounceTimer);
                const query = input.value.trim();
                if (!query) { results.innerHTML = ''; return; }
                debounceTimer = setTimeout(() => searchEmployees(query), 200);
            });

            function searchEmployees(query) {
                fetch('../api/search-employees.php?q=' + encodeURIComponent(query))
                    .then(r => r.json())
                    .then(data => {
                        const existingNames = currentTeam.map(m => m.emp_name.toLowerCase());
                        const allMatches = data.employees || [];
                        const matches = allMatches.filter(e => !existingNames.includes(e.emp_name.toLowerCase()));
                        const onTeamAlready = allMatches.filter(e => existingNames.includes(e.emp_name.toLowerCase()));
                        renderResults(query, matches, onTeamAlready);
                    })
                    .catch(() => renderResults(query, [], []));
            }

            function renderResults(query, matches, onTeamAlready) {
                let html = '';
                if (matches.length) {
                    html += `<div class="team3-search-results">` + matches.map(e => `
                        <div class="team2-ac-item" data-emp-name="${escAttr(e.emp_name)}" data-emp-role="${escAttr(e.emp_role)}">
                            <div class="team2-avatar" style="width:22px;height:22px;font-size:9px;background:${ROLE_COLOR_VAR[e.emp_role] || 'var(--ink)'}">${escapeHtml(initials(e.emp_name))}</div>
                            ${escapeHtml(e.emp_name)}
                            <span class="role">${ROLE_LABELS[e.emp_role] || e.emp_role}</span>
                        </div>
                    `).join('') + `</div>`;
                } else if (onTeamAlready.length) {
                    html += `<div class="team2-ac-empty">${escapeHtml(onTeamAlready.map(e => e.emp_name).join(', '))} — already on this team.</div>`;
                } else {
                    html += `<div class="team2-ac-empty">No employee named "${escapeHtml(query)}" in the roster.</div>`;
                }
                if (!matches.length && !onTeamAlready.length) {
                    html += `<div class="team2-ac-newbtn" id="team3_ac_new_btn">+ Add "${escapeHtml(query)}" as a new employee…</div>`;
                }

                results.innerHTML = html;

                results.querySelectorAll('.team2-ac-item').forEach(item => {
                    item.addEventListener('click', () => {
                        addTeamMember(item.dataset.empName, item.dataset.empRole);
                    });
                });
                document.getElementById('team3_ac_new_btn')?.addEventListener('click', () => {
                    renderNewEmployeeRolePicker(query);
                });
            }

            // Renders in the same results area rather than a nested Swal —
            // a second Swal.fire() while "Manage Team Members" is open
            // replaces the shared popup instance, which would close this
            // whole modal and reload the page.
            function renderNewEmployeeRolePicker(name) {
                let selectedRole = 'staff';
                results.innerHTML = `
                    <div class="team2-new-emp-picker" style="padding:0;">
                        <div class="team2-ac-empty" style="padding:0 0 8px;">
                            Role for "<strong style="color:var(--text-primary);">${escapeHtml(name)}</strong>"?
                        </div>
                        <div class="role-pick-grid" id="team3_new_emp_role_segment">
                            ${roleOrder.map(role =>
                                `<button type="button" data-role="${role}" class="role-pick-btn ${role === selectedRole ? 'active' : ''}">${ROLE_LABELS[role]}</button>`
                            ).join('')}
                        </div>
                        <div class="team2-new-emp-actions">
                            <button type="button" class="team2-btn team2-btn-secondary" id="team3_new_emp_cancel">Cancel</button>
                            <button type="button" class="team2-btn team2-btn-primary team3-fg" style="--fg:var(--card)" id="team3_new_emp_confirm">Add Employee</button>
                        </div>
                    </div>
                `;

                document.querySelectorAll('#team3_new_emp_role_segment button').forEach(btn => {
                    btn.addEventListener('click', () => {
                        document.querySelectorAll('#team3_new_emp_role_segment button').forEach(b => b.classList.remove('active'));
                        btn.classList.add('active');
                        selectedRole = btn.dataset.role;
                    });
                });
                document.getElementById('team3_new_emp_cancel').addEventListener('click', () => {
                    input.value = '';
                    results.innerHTML = '';
                });
                document.getElementById('team3_new_emp_confirm').addEventListener('click', () => {
                    createEmployeeThenAdd(name, selectedRole);
                });
            }

            function createEmployeeThenAdd(name, role) {
                fetch('../api/add-employee.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ emp_name: name, emp_role: role })
                })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            addTeamMember(name, role);
                        } else {
                            Swal.fire('Error', data.message || 'Failed to add employee', 'error');
                        }
                    })
                    .catch(error => Swal.fire('Error', 'Failed to add employee: ' + error.message, 'error'));
            }
        }

        function addTeamMember(empName, empRole) {
            fetch('../api/add-team-member.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ engagement_idno: engagementId, emp_name: empName, role: empRole })
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    currentTeam.push(data.member);
                    selectedEmpId = data.member.emp_id;
                    mode = 'detail';
                    confirmingRemoveId = null;
                    renderList();
                    renderRight();
                } else {
                    Swal.fire('Error', data.message || 'Failed to add team member', 'error');
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire('Error', 'Failed to add team member: ' + error.message, 'error');
            });
        }
    }

    // ---------- Edit Timeline modal (ported from engagement-details.php) ----------
    function openEditTimelineModal(overrides, unmatched) {
        const engagementId = drawerData.engagement.eng_idno;
        const timeline = drawerData.timeline || {};
        const timelineData = {
            internal_planning_call_date:   (overrides && overrides.internal_planning_call_date) || timeline.internal_planning_call_date || '',
            planning_memo_date:            (overrides && overrides.planning_memo_date) || timeline.planning_memo_date || '',
            irl_due_date:                  (overrides && overrides.irl_due_date) || timeline.irl_due_date || '',
            client_planning_call_date:     (overrides && overrides.client_planning_call_date) || timeline.client_planning_call_date || '',
            fieldwork_client_calls_start_date:   (overrides && overrides.fieldwork_client_calls_start_date) || timeline.fieldwork_client_calls_start_date || '',
            fieldwork_client_calls_end_date:     (overrides && overrides.fieldwork_client_calls_end_date) || timeline.fieldwork_client_calls_end_date || '',
            fieldwork_documentation_start_date:  (overrides && overrides.fieldwork_documentation_start_date) || timeline.fieldwork_documentation_start_date || '',
            fieldwork_documentation_end_date:    (overrides && overrides.fieldwork_documentation_end_date) || timeline.fieldwork_documentation_end_date || '',
            leadsheet_date:                (overrides && overrides.leadsheet_date) || timeline.leadsheet_date || '',
            conclusion_memo_date:          (overrides && overrides.conclusion_memo_date) || timeline.conclusion_memo_date || '',
            draft_report_due_date:         (overrides && overrides.draft_report_due_date) || timeline.draft_report_due_date || '',
            final_report_date:             (overrides && overrides.final_report_date) || timeline.final_report_date || '',
            archive_date:                  (overrides && overrides.archive_date) || timeline.archive_date || ''
        };
        const importedCount = overrides ? Object.keys(overrides).length : 0;
        const importBanner = overrides
            ? `<div style="margin-bottom:1rem; padding:0.75rem 0.9rem; background:color-mix(in srgb, var(--primary-blue) 10%, transparent); border-left:3px solid var(--primary-blue); border-radius:6px; font-size:12.5px; color:var(--text-primary);">
                   ${importedCount ? `Filled ${importedCount} date${importedCount === 1 ? '' : 's'} from your spreadsheet` : 'Could not match any task names from your spreadsheet'}.
                   ${unmatched && unmatched.length ? `<br>Couldn't find a match for: ${unmatched.map(escapeHtml).join(', ')}.` : ''}
                   Review before saving.
               </div>`
            : '';

        Swal.fire({
            title: 'Edit Timeline & Key Dates',
            html: `
                <div style="text-align: left; margin: 1rem 0;">
                ${importBanner}
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; width: 100%; box-sizing: border-box;">
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Internal Planning Call</label>
                        <input type="date" id="internal_planning_call_date" class="swal2-input" value="${timelineData.internal_planning_call_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Planning Memo</label>
                        <input type="date" id="planning_memo_date" class="swal2-input" value="${timelineData.planning_memo_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">IRL Due</label>
                        <input type="date" id="irl_due_date" class="swal2-input" value="${timelineData.irl_due_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Client Planning Call</label>
                        <input type="date" id="client_planning_call_date" class="swal2-input" value="${timelineData.client_planning_call_date}">
                    </div>
                    <div style="grid-column: span 2; width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Fieldwork - Client Calls</label>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.6rem;">
                            <div>
                                <label style="display: block; margin-bottom: 0.25rem; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.4px;">Start</label>
                                <input type="date" id="fieldwork_client_calls_start_date" class="swal2-input" value="${timelineData.fieldwork_client_calls_start_date}">
                            </div>
                            <div>
                                <label style="display: block; margin-bottom: 0.25rem; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.4px;">End</label>
                                <input type="date" id="fieldwork_client_calls_end_date" class="swal2-input" value="${timelineData.fieldwork_client_calls_end_date}">
                            </div>
                        </div>
                    </div>
                    <div style="grid-column: span 2; width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Fieldwork - Documentation</label>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.6rem;">
                            <div>
                                <label style="display: block; margin-bottom: 0.25rem; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.4px;">Start</label>
                                <input type="date" id="fieldwork_documentation_start_date" class="swal2-input" value="${timelineData.fieldwork_documentation_start_date}">
                            </div>
                            <div>
                                <label style="display: block; margin-bottom: 0.25rem; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.4px;">End</label>
                                <input type="date" id="fieldwork_documentation_end_date" class="swal2-input" value="${timelineData.fieldwork_documentation_end_date}">
                            </div>
                        </div>
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Leadsheet Due</label>
                        <input type="date" id="leadsheet_date" class="swal2-input" value="${timelineData.leadsheet_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Conclusion Memo</label>
                        <input type="date" id="conclusion_memo_date" class="swal2-input" value="${timelineData.conclusion_memo_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Draft Report Due</label>
                        <input type="date" id="draft_report_due_date" class="swal2-input" value="${timelineData.draft_report_due_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Final Report Due</label>
                        <input type="date" id="final_report_date" class="swal2-input" value="${timelineData.final_report_date}">
                    </div>
                    <div style="width: 100%; box-sizing: border-box; min-width: 0;">
                        <label style="display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px;">Archive Date</label>
                        <input type="date" id="archive_date" class="swal2-input" value="${timelineData.archive_date}">
                    </div>
                </div>
                </div>
            `,
            confirmButtonText: 'Save Changes',
            cancelButtonText: 'Cancel',
            showCancelButton: true,
            didOpen: () => {
                document.getElementById('internal_planning_call_date').focus();
            }
        }).then((result) => {
            if (result.isConfirmed) {
                const updatedData = {
                    engagement_id:               engagementId,
                    internal_planning_call_date: document.getElementById('internal_planning_call_date').value,
                    planning_memo_date:          document.getElementById('planning_memo_date').value,
                    irl_due_date:                document.getElementById('irl_due_date').value,
                    client_planning_call_date:   document.getElementById('client_planning_call_date').value,
                    fieldwork_client_calls_start_date:   document.getElementById('fieldwork_client_calls_start_date').value,
                    fieldwork_client_calls_end_date:     document.getElementById('fieldwork_client_calls_end_date').value,
                    fieldwork_documentation_start_date:  document.getElementById('fieldwork_documentation_start_date').value,
                    fieldwork_documentation_end_date:    document.getElementById('fieldwork_documentation_end_date').value,
                    leadsheet_date:              document.getElementById('leadsheet_date').value,
                    conclusion_memo_date:        document.getElementById('conclusion_memo_date').value,
                    draft_report_due_date:       document.getElementById('draft_report_due_date').value,
                    final_report_date:           document.getElementById('final_report_date').value,
                    archive_date:                document.getElementById('archive_date').value
                };

                fetch('../api/update-timeline.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(updatedData)
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        applyDrawerUpdate('Timeline updated successfully');
                    } else {
                        Swal.fire('Error', data.message || 'Failed to update timeline', 'error');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    Swal.fire('Error', 'Failed to update timeline', 'error');
                });
            }
        });
    }

    // ---------- Edit Engagement modal (ported from engagement-details.php) ----------
    function openEditEngagementModal() {
        const eng = drawerData.engagement;
        const engagementId = eng.eng_idno;
        const engagementData = {
            eng_name:         eng.eng_name || '',
            eng_location:     eng.eng_location || '',
            eng_poc:          eng.eng_poc || '',
            eng_client:       eng.eng_client || '',
            eng_timezone:     eng.eng_timezone || '',
            eng_status:       eng.eng_status || '',
            eng_tsc:          eng.eng_tsc || '',
            eng_audit_type:   eng.eng_audit_type || '',
            eng_soc_type:     eng.eng_soc_type || '',
            eng_scope:        eng.eng_scope || '',
            eng_as_of_date:   eng.eng_as_of_date || '',
            eng_start_period: eng.eng_start_period || '',
            eng_end_period:   eng.eng_end_period || '',
            eng_repeat:       eng.eng_repeat || '',
            eng_roc_delivery_date: eng.eng_roc_delivery_date || '',
            eng_notes:        eng.eng_notes || ''
        };

        const htmlContent = `
            <div style="text-align: left; max-height: 600px; overflow-y: auto; padding: 1rem;">
                <div style="margin-bottom: 2rem;">
                    <h3 style="font-size: 14px; font-weight: 700; color: var(--text-primary); margin-bottom: 1rem; text-transform: uppercase; letter-spacing: 0.5px;">Basic Information</h3>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Engagement Name</label>
                        <input type="text" id="edit_eng_name" class="swal2-input" value="${escAttr(engagementData.eng_name)}" style="width: 100%;">
                    </div>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Location</label>
                        <input type="text" id="edit_eng_location" class="swal2-input" value="${escAttr(engagementData.eng_location)}" style="width: 100%;">
                    </div>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Client time zone (optional)</label>
                        <select id="edit_eng_timezone" class="swal2-input" style="width: 100%; padding: 0.6rem;">${tzOptionsHtml(engagementData.eng_timezone)}</select>
                        <div style="font-size: 11.5px; color: var(--text-secondary); margin-top: 0.35rem;">Shown in the drawer with the client's current time, for setting call times.</div>
                    </div>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Point of Contact</label>
                        <input type="text" id="edit_eng_poc" class="swal2-input" value="${escAttr(engagementData.eng_poc)}" style="width: 100%;">
                    </div>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Client (optional)</label>
                        <input type="text" id="edit_eng_client" class="swal2-input" list="clientNames" value="${escAttr(engagementData.eng_client)}" autocomplete="off" style="width: 100%;">
                        <div style="font-size: 11.5px; color: var(--text-secondary); margin-top: 0.35rem;">Engagements with the same client name show each other in the drawer and can share notes.</div>
                    </div>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Status</label>
                        <select id="edit_eng_status" class="swal2-input" style="width: 100%; padding: 0.6rem;">
                            <option value="planning"    ${engagementData.eng_status === 'planning'    ? 'selected' : ''}>Planning</option>
                            <option value="in-progress" ${engagementData.eng_status === 'in-progress' ? 'selected' : ''}>In Progress</option>
                            <option value="in-review"   ${engagementData.eng_status === 'in-review'   ? 'selected' : ''}>In Review</option>
                            <option value="complete"    ${engagementData.eng_status === 'complete'    ? 'selected' : ''}>Complete</option>
                        </select>
                    </div>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Trusted Service Criteria</label>
                        <input type="text" id="edit_eng_tsc" class="swal2-input" value="${escAttr(engagementData.eng_tsc)}" style="width: 100%;">
                    </div>
                </div>

                <div style="margin-bottom: 2rem;">
                    <h3 style="font-size: 14px; font-weight: 700; color: var(--text-primary); margin-bottom: 1rem; text-transform: uppercase; letter-spacing: 0.5px;">Audit Details</h3>
                    <div style="margin-bottom: 1.5rem;">
                        <label style="display: block; margin-bottom: 0.75rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Audit Types (Select all that apply)</label>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="SOC 1" ${engagementData.eng_audit_type.includes('SOC 1') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">SOC 1</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="SOC 2" ${engagementData.eng_audit_type.includes('SOC 2') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">SOC 2</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="PCI" ${engagementData.eng_audit_type.includes('PCI') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">PCI</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="HITRUST" ${engagementData.eng_audit_type.includes('HITRUST') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">HITRUST</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="FISMA" ${engagementData.eng_audit_type.includes('FISMA') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">FISMA</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="ISO" ${engagementData.eng_audit_type.includes('ISO') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">ISO</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="HIPAA" ${engagementData.eng_audit_type.includes('HIPAA') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">HIPAA</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="checkbox" class="audit-type-checkbox" value="Pentest" ${engagementData.eng_audit_type.includes('Pentest') ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">Pentest</span>
                            </label>
                        </div>
                    </div>

                    <div id="soc_type_section" style="margin-bottom: 1.5rem; display: none; padding: 1rem; background: color-mix(in srgb, var(--primary-blue) 10%, transparent); border-radius: 8px; border-left: 3px solid var(--primary-blue);">
                        <label style="display: block; margin-bottom: 0.75rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">SOC Audit Type</label>
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem; margin-bottom: 1rem;">
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="radio" name="soc_type" value="Type 1" ${engagementData.eng_soc_type === 'Type 1' ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">Type 1</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500;">
                                <input type="radio" name="soc_type" value="Type 2" ${engagementData.eng_soc_type === 'Type 2' ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">Type 2</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; font-weight: 500; grid-column: 1 / -1;">
                                <input type="radio" name="soc_type" value="Readiness Assessment" ${engagementData.eng_soc_type === 'Readiness Assessment' ? 'checked' : ''}>
                                <span style="font-size: 13px; color: var(--text-primary);">Readiness Assessment (RA)</span>
                            </label>
                        </div>
                        <div id="soc_ra_note" style="display: none; font-size: 12px; color: var(--text-muted);">No as-of date or review period for a Readiness Assessment. Evidence is normally taken from the last 90 days.</div>
                        <div id="soc_type1_dates" style="display: none;">
                            <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">As Of Date</label>
                            <input type="date" id="edit_soc_as_of_date" class="swal2-input" value="${engagementData.eng_as_of_date}" style="width: 100%;">
                        </div>
                        <div id="soc_type2_dates" style="display: none;">
                            <div style="margin-bottom: 0.75rem;">
                                <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Start Period</label>
                                <input type="date" id="edit_soc_start_period" class="swal2-input" value="${engagementData.eng_start_period}" style="width: 100%;">
                            </div>
                            <div>
                                <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">End Period</label>
                                <input type="date" id="edit_soc_end_period" class="swal2-input" value="${engagementData.eng_end_period}" style="width: 100%;">
                            </div>
                        </div>
                    </div>

                    <div id="pci_roc_section" style="margin-bottom: 1.5rem; display: none; padding: 1rem; background: color-mix(in srgb, var(--primary-blue) 10%, transparent); border-radius: 8px;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">ROC Delivery Date</label>
                        <input type="date" id="edit_roc_delivery_date" class="swal2-input" value="${escAttr(engagementData.eng_roc_delivery_date)}" style="width: 100%;">
                    </div>

                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Scope</label>
                        <textarea id="edit_eng_scope" class="swal2-input" style="width: 100%; min-height: 80px; resize: vertical; padding: 0.6rem;">${escapeHtml(engagementData.eng_scope)}</textarea>
                    </div>

                    <div style="margin-bottom: 1rem;">
                        <label style="display: flex; align-items: center; gap: 0.75rem; cursor: pointer; font-weight: 500;">
                            <input type="checkbox" id="edit_eng_repeat" ${engagementData.eng_repeat === 'Y' ? 'checked' : ''}>
                            <span style="font-size: 13px; color: var(--text-primary);">Repeat Engagement</span>
                        </label>
                    </div>
                </div>

                <div style="margin-bottom: 2rem;">
                    <h3 style="font-size: 14px; font-weight: 700; color: var(--text-primary); margin-bottom: 1rem; text-transform: uppercase; letter-spacing: 0.5px;">Hours &amp; Notes</h3>
                    <div style="margin-bottom: 1rem;">
                        <label style="display: block; margin-bottom: 0.5rem; font-weight: 600; font-size: 12px; color: var(--text-secondary); text-transform: uppercase;">Notes</label>
                        <textarea id="edit_eng_notes" class="swal2-input" style="width: 100%; min-height: 100px; resize: vertical; padding: 0.6rem;">${escapeHtml(engagementData.eng_notes)}</textarea>
                    </div>
                </div>
            </div>
        `;

        Swal.fire({
            title: 'Edit Engagement',
            html: htmlContent,
            confirmButtonText: 'Save Changes',
            cancelButtonText: 'Cancel',
            showCancelButton: true,
            width: '700px',
            confirmButtonColor: 'var(--ink)',
            background: swalColors().background,
            color: swalColors().color,
            didOpen: () => {
                const auditCheckboxes = document.querySelectorAll('.audit-type-checkbox');
                const socTypeSection  = document.getElementById('soc_type_section');
                const socTypeRadios   = document.querySelectorAll('input[name="soc_type"]');
                const socType1Dates   = document.getElementById('soc_type1_dates');
                const socType2Dates   = document.getElementById('soc_type2_dates');
                const pciRocSection   = document.getElementById('pci_roc_section');
                const socRaNote       = document.getElementById('soc_ra_note');

                function updateFormVisibility() {
                    const selectedTypes = Array.from(auditCheckboxes).filter(cb => cb.checked).map(cb => cb.value);
                    const hasSOC = selectedTypes.includes('SOC 1') || selectedTypes.includes('SOC 2');
                    socTypeSection.style.display = hasSOC ? 'block' : 'none';
                    pciRocSection.style.display = selectedTypes.includes('PCI') ? 'block' : 'none';
                    updateDateFields();
                }
                function updateDateFields() {
                    const selectedSocType = document.querySelector('input[name="soc_type"]:checked')?.value;
                    if (selectedSocType === 'Type 1') {
                        socType1Dates.style.display = 'block';
                        socType2Dates.style.display = 'none';
                    } else if (selectedSocType === 'Type 2') {
                        socType1Dates.style.display = 'none';
                        socType2Dates.style.display = 'block';
                    } else if (selectedSocType === 'Readiness Assessment') {
                        socType1Dates.style.display = 'none';
                        socType2Dates.style.display = 'none';
                    }
                    socRaNote.style.display = selectedSocType === 'Readiness Assessment' ? 'block' : 'none';
                }
                auditCheckboxes.forEach(checkbox => checkbox.addEventListener('change', updateFormVisibility));
                socTypeRadios.forEach(radio => radio.addEventListener('change', updateDateFields));
                updateFormVisibility();
            }
        }).then((result) => {
            if (result.isConfirmed) {
                const selectedAuditTypes = Array.from(document.querySelectorAll('.audit-type-checkbox'))
                    .filter(cb => cb.checked).map(cb => cb.value).join(',');
                const selectedSocType = document.querySelector('input[name="soc_type"]:checked')?.value || '';
                const isRA = selectedSocType === 'Readiness Assessment';

                const updatedData = {
                    engagement_id:    engagementId,
                    eng_name:         document.getElementById('edit_eng_name').value,
                    eng_location:     document.getElementById('edit_eng_location').value,
                    eng_poc:          document.getElementById('edit_eng_poc').value,
                    eng_client:       document.getElementById('edit_eng_client').value.trim(),
                    eng_timezone:     document.getElementById('edit_eng_timezone').value,
                    eng_status:       document.getElementById('edit_eng_status').value,
                    eng_tsc:          document.getElementById('edit_eng_tsc').value,
                    eng_audit_type:   selectedAuditTypes,
                    eng_soc_type:     selectedSocType,
                    eng_scope:        document.getElementById('edit_eng_scope').value,
                    eng_as_of_date:   isRA ? '' : (document.getElementById('edit_soc_as_of_date')?.value || ''),
                    eng_start_period: isRA ? '' : (document.getElementById('edit_soc_start_period')?.value || ''),
                    eng_end_period:   isRA ? '' : (document.getElementById('edit_soc_end_period')?.value || ''),
                    eng_repeat:       document.getElementById('edit_eng_repeat').checked ? 'Y' : 'N',
                    // only meaningful with PCI selected; unticking PCI clears it
                    eng_roc_delivery_date: selectedAuditTypes.split(',').includes('PCI') ? (document.getElementById('edit_roc_delivery_date').value || '') : '',
                    eng_notes:        document.getElementById('edit_eng_notes').value
                };

                fetch('../api/update-engagement.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(updatedData)
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        applyDrawerUpdate('Engagement updated successfully');
                    } else {
                        Swal.fire('Error', data.message || 'Failed to update engagement', 'error');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    Swal.fire('Error', 'Failed to update engagement', 'error');
                });
            }
        });
    }

    // ---------- Timeline import from spreadsheet (.xlsx/.xls/.csv) ----------
    // Each field tries an exact (case-insensitive, trimmed) match against the
    // task name your template actually uses first, falling back to a looser
    // keyword pattern for engagements whose sheet wording varies. Exact-first
    // matters: a loose "draft report" pattern alone would grab "Prepare Draft
    // Report" before "Draft Report Due" just because it appears earlier in
    // the sheet. Always routes into the Edit Timeline modal for review rather
    // than saving directly, and reports any of the 11 fields it couldn't find.
    // The two fieldwork phases match against the "finish/due" column exactly
    // like every other field (into their *_end_date), then RANGE_FIELD_PAIRS
    // below additionally pulls a start date for that same matched row from
    // whatever start-ish column the sheet has, if any — so both ends of the
    // range get filled from one import when the sheet has both columns, with
    // the end date always still reviewable/fillable by hand in the Edit
    // Timeline modal if the sheet doesn't have a start column.
    const TIMELINE_FIELD_LABELS = {
        internal_planning_call_date:  'Internal Planning Call',
        planning_memo_date:           'Planning Memo',
        irl_due_date:                 'IRL Due',
        client_planning_call_date:    'Client Planning Call',
        fieldwork_client_calls_end_date:    'Fieldwork - Client Calls',
        fieldwork_documentation_end_date:   'Fieldwork - Documentation',
        leadsheet_date:               'Leadsheet Due',
        conclusion_memo_date:         'Conclusion Memo',
        draft_report_due_date:        'Draft Report Due',
        final_report_date:            'Final Report Due',
        archive_date:                 'Archive Date'
    };
    const TIMELINE_IMPORT_PATTERNS = {
        internal_planning_call_date:  { exact: 'Internal Team Planning Call',            fallback: [/internal.*planning.*call/i] },
        planning_memo_date:           { exact: 'Compose Planning Memo',                  fallback: [/\bplanning memo\b/i] },
        irl_due_date:                 { exact: 'Send Information Request List (IRL)',    fallback: [/\birl\b/i, /information request list/i] },
        client_planning_call_date:    { exact: 'Client Planning Call',                   fallback: [/client.*planning.*call/i] },
        // Real templates seen so far label these as plain sub-task rows
        // under a parent "Fieldwork" line — "Client Calls" and
        // "Documentation Week 1" (which may repeat as Week 2, Week 3, etc.
        // on longer engagements) — not "Fieldwork - Client Calls" like the
        // fallback below assumes. \bclient\s*calls?\b matches "Client
        // Calls" without also grabbing "Client Planning Call" (a different,
        // separately-tracked field) since "Planning" breaks the \s*-only
        // gap between "client" and "call".
        fieldwork_client_calls_end_date:    { exact: 'Client Calls',          fallback: [/\bclient\s*calls?\b/i, /fieldwork.*client.*call/i] },
        fieldwork_documentation_end_date:   { exact: 'Documentation',         fallback: [/\bdocumentation\b/i] },
        leadsheet_date:                { exact: 'Lead Sheets Due',                        fallback: [/lead\s*sheet/i] },
        conclusion_memo_date:          { exact: 'Compose Conclusion Memo',                fallback: [/conclusion memo/i] },
        draft_report_due_date:         { exact: 'Draft Report Due',                       fallback: [/draft report.*due/i] },
        final_report_date:             { exact: 'Final Report Due',                       fallback: [/final report/i] },
        archive_date:                  { exact: 'Alek Archive',                           fallback: [/\barchive\b/i] }
    };
    // end-date field -> paired start-date field, both filled from the same
    // matched spreadsheet row when the sheet has a start-ish column.
    const RANGE_FIELD_PAIRS = {
        fieldwork_client_calls_end_date:  'fieldwork_client_calls_start_date',
        fieldwork_documentation_end_date: 'fieldwork_documentation_start_date',
    };

    function parseSpreadsheetRows(file) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = (e) => {
                try {
                    const data = new Uint8Array(e.target.result);
                    // cellDates:false — read raw values (Excel serials / plain text) so
                    // date conversion never passes through a JS Date/timezone at all.
                    const workbook = XLSX.read(data, { type: 'array', cellDates: false, raw: true });
                    const sheet = workbook.Sheets[workbook.SheetNames[0]];
                    resolve(XLSX.utils.sheet_to_json(sheet, { defval: '', raw: true }));
                } catch (err) {
                    reject(err);
                }
            };
            reader.onerror = () => reject(new Error('Could not read the file'));
            reader.readAsArrayBuffer(file);
        });
    }

    // No Date object anywhere in here on purpose — Date/.toISOString() shifts
    // date-only values by a day depending on local timezone, which is exactly
    // what was happening before (6/1 imported as 6/2, etc).
    function parseDateCell(value) {
        if (value === '' || value === null || value === undefined) return null;
        if (typeof value === 'number') {
            const d = XLSX.SSF.parse_date_code(value);
            if (!d) return null;
            return `${d.y}-${String(d.m).padStart(2, '0')}-${String(d.d).padStart(2, '0')}`;
        }
        const str = String(value).trim();
        const slash = str.match(/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/);
        if (slash) {
            let [, mo, da, yr] = slash;
            if (yr.length === 2) yr = (Number(yr) < 70 ? '20' : '19') + yr;
            return `${yr}-${mo.padStart(2, '0')}-${da.padStart(2, '0')}`;
        }
        const iso = str.match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (iso) return `${iso[1]}-${iso[2]}-${iso[3]}`;
        return null;
    }

    function matchTimelineFieldsFromRows(rows) {
        if (!rows.length) return { matched: {}, unmatched: Object.keys(TIMELINE_IMPORT_PATTERNS) };
        const keys = Object.keys(rows[0]);
        const taskKey = keys.find(k => /task/i.test(k) && /name/i.test(k)) || keys.find(k => /task/i.test(k)) || keys[0];
        const dateKey = keys.find(k => /planned/i.test(k) && /finish/i.test(k))
            || keys.find(k => /finish/i.test(k))
            || keys.find(k => /due/i.test(k));
        // Only used to additionally fill the start half of the two fieldwork
        // ranges (RANGE_FIELD_PAIRS) — every other field only ever reads
        // dateKey above, same as before.
        const startDateKey = keys.find(k => /planned/i.test(k) && /start/i.test(k))
            || keys.find(k => /^start/i.test(k.trim()))
            || keys.find(k => /start/i.test(k));

        const matched = {};
        const unmatched = [];
        Object.entries(TIMELINE_IMPORT_PATTERNS).forEach(([field, { exact, fallback }]) => {
            if (!dateKey) { unmatched.push(field); return; }

            const startField = RANGE_FIELD_PAIRS[field];
            if (startField) {
                // The two fieldwork ranges can span more than one row on
                // some templates — "Documentation Week 1"/"Week 2"/... —
                // so match every row whose name qualifies (exact label
                // first, falling back to the looser patterns) and span the
                // full range: earliest start across all of them to latest
                // finish, rather than just whichever row happens to be
                // first in the sheet.
                let matchedRows = rows.filter(r => String(r[taskKey] || '').trim().toLowerCase() === exact.toLowerCase());
                if (!matchedRows.length) {
                    for (const pattern of fallback) {
                        matchedRows = rows.filter(r => pattern.test(String(r[taskKey] || '').trim()));
                        if (matchedRows.length) break;
                    }
                }
                const endDates = matchedRows.map(r => parseDateCell(r[dateKey])).filter(Boolean).sort();
                if (!endDates.length) { unmatched.push(field); return; }
                matched[field] = endDates[endDates.length - 1];

                if (startDateKey) {
                    const startDates = matchedRows.map(r => parseDateCell(r[startDateKey])).filter(Boolean).sort();
                    if (startDates.length) matched[startField] = startDates[0];
                }
                return;
            }

            let row = rows.find(r => String(r[taskKey] || '').trim().toLowerCase() === exact.toLowerCase());
            if (!row) {
                for (const pattern of fallback) {
                    row = rows.find(r => pattern.test(String(r[taskKey] || '').trim()));
                    if (row) break;
                }
            }
            const parsedDate = row ? parseDateCell(row[dateKey]) : null;
            if (parsedDate) {
                matched[field] = parsedDate;
            } else {
                unmatched.push(field);
            }
        });
        return { matched, unmatched };
    }

    document.getElementById('timelineImportFileInput').addEventListener('change', async (ev) => {
        const file = ev.target.files[0];
        ev.target.value = '';
        if (!file || !drawerData) return;
        try {
            const rows = await parseSpreadsheetRows(file);
            const { matched, unmatched } = matchTimelineFieldsFromRows(rows);
            openEditTimelineModal(matched, unmatched.map(f => TIMELINE_FIELD_LABELS[f]));
        } catch (err) {
            console.error('Error:', err);
            Swal.fire('Error', 'Could not read that spreadsheet: ' + err.message, 'error');
        }
    });

    // Wire drawer chrome
    document.getElementById('drawerCloseBtn').addEventListener('click', closeDrawer);
    drawerScrimEl.addEventListener('click', closeDrawer);
    document.getElementById('drawerEditBtn').addEventListener('click', () => { if (drawerData) openEditEngagementModal(); });
    document.getElementById('drawerArchiveBtn').addEventListener('click', () => { if (drawerData) archiveEngagement(drawerData.engagement.eng_idno); });
    document.getElementById('drawerDeleteBtn').addEventListener('click', () => { if (drawerData) deleteEngagement(drawerData.engagement.eng_idno); });
    document.addEventListener('click', (ev) => {
        if (!ev.target.closest('.drawer-status-wrap')) {
            document.getElementById('drawerStatusPopover')?.classList.remove('open');
        }
    });

    // Planning doc lightbox
    function openDocLightbox(url) {
        document.getElementById('docLightboxImg').src = url;
        document.getElementById('docLightboxScrim').classList.add('open');
    }
    function closeDocLightbox() {
        document.getElementById('docLightboxScrim').classList.remove('open');
        document.getElementById('docLightboxImg').src = '';
    }
    document.getElementById('docLightboxClose').addEventListener('click', closeDocLightbox);
    document.getElementById('docLightboxScrim').addEventListener('click', (ev) => {
        if (ev.target.id === 'docLightboxScrim') closeDocLightbox();
    });
    document.addEventListener('keydown', (ev) => {
        if (ev.key === 'Escape') closeDocLightbox();
    });

    // Reopen the drawer (and, if flagged, the Manage Team modal) after a reload
    // triggered by a save inside it — mirrors the app's existing reload+reopen idiom.
    if (sessionStorage.getItem('reopenDrawerFor')) {
        const reopenId = sessionStorage.getItem('reopenDrawerFor');
        sessionStorage.removeItem('reopenDrawerFor');
        const reopenTeam = sessionStorage.getItem('reopenTeamModal');
        sessionStorage.removeItem('reopenTeamModal');
        openDrawer(reopenId).then(() => {
            if (reopenTeam) openManageTeamModal();
        });
    }

    // Deep link (used by the Desk Ctrl Panel iPad dashboard): dashboard.php?open=ENG-2026-001
    // opens that engagement's drawer. The id is checked before use, then dropped from the URL.
    // dashboard.php?due=1 / ?onboard=1 open the "What's due" popup / Onboard Client wizard (the Notes
    // page's header has the same buttons).
    (function () {
        const params = new URLSearchParams(location.search);
        const wanted = params.get('open');
        if (wanted && /^[A-Za-z0-9_-]{1,40}$/.test(wanted)) {
            history.replaceState(null, '', location.pathname);
            openDrawer(wanted);
        } else if (params.get('due') === '1') {
            history.replaceState(null, '', location.pathname);
            openDuePopup();
        } else if (params.get('onboard') === '1') {
            history.replaceState(null, '', location.pathname);
            document.querySelector('.btn-new-engagement')?.click();
        }
    })();

    function showToast(message) {
        const toast = document.createElement('div');
        toast.className = 'custom-toast';
        toast.innerHTML = `<i class="bi bi-check-circle-fill"></i><span>${message}</span>`;
        document.body.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('show'));
        setTimeout(() => {
            toast.classList.remove('show');
            toast.classList.add('hide');
            setTimeout(() => toast.remove(), 300);
        }, 4500);
    }
</script>
<script src="../assets/js/activity_counter.js?v=<?php echo time(); ?>"></script>
</body>
</html>
