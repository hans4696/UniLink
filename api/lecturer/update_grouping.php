<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/lecturer_helpers.php';

$user    = require_lecturer_api();
$tutorId = (string) $user['Tutor_ID'];
$body    = get_json_input();
require_post_and_csrf($body);

$groupingId = trim((string) ($body['grouping_id'] ?? ''));
if ($groupingId === '') {
    json_response(['success' => false, 'message' => 'Grouping ID is required.'], 422);
}

$conn     = get_db();
$existing = get_grouping_with_ownership($conn, $groupingId, $tutorId);
if (!$existing) {
    json_response(['success' => false, 'message' => 'Grouping not found or access denied.'], 404);
}

$validation = validate_grouping_conditions($body);
$errors     = $validation['errors'];
$norm       = $validation['normalized'];

$occRule = (string) $existing['OccRule'];
if (($existing['GroupingType'] ?? '') === 'COURSE' && isset($body['occ_rule'])) {
    $reqOccRule = strtoupper(trim((string) $body['occ_rule']));
    if (!in_array($reqOccRule, ['SAME_OCC', 'ANY_OCC'], true)) {
        $errors[] = 'Invalid OCC rule.';
    } else {
        $occRule = $reqOccRule;
    }
}

$audienceType       = $existing['TargetAudienceType'];
$resolvedStudyLevel = $existing['TargetStudyLevel'];
$resolvedMajors     = null;

if (($existing['GroupingType'] ?? '') === 'EVENT' && isset($body['target_audience_type'])) {
    $audienceType = strtoupper(trim((string) $body['target_audience_type']));
    $studyLevel   = trim((string) ($body['target_study_level'] ?? ''));
    $majorIds     = is_array($body['target_major_ids'] ?? null)
        ? array_values(array_unique(array_filter(array_map('strval', $body['target_major_ids']))))
        : [];

    if (!in_array($audienceType, ['ALL', 'STUDY_LEVEL', 'MAJOR', 'COMBINED'], true)) {
        $errors[] = 'Invalid target audience type.';
    }
    if (in_array($audienceType, ['STUDY_LEVEL', 'COMBINED'], true) && !in_array($studyLevel, ['Undergraduate', 'Postgraduate'], true)) {
        $errors[] = 'Please select a valid study level.';
    }
    if (in_array($audienceType, ['MAJOR', 'COMBINED'], true) && count($majorIds) === 0) {
        $errors[] = 'Please select at least one target major.';
    }
    $resolvedStudyLevel = in_array($audienceType, ['STUDY_LEVEL', 'COMBINED'], true) ? $studyLevel : null;
    $resolvedMajors     = in_array($audienceType, ['MAJOR', 'COMBINED'], true) ? $majorIds : [];
}

if (count($errors) > 0) {
    json_response(['success' => false, 'message' => $errors[0], 'errors' => $errors], 422);
}

// Reset DeadlineProcessed if deadline was cleared or moved into the future
$deadlineProcessed = (int) $existing['DeadlineProcessed'];
if ($norm['Deadline'] === null || strtotime($norm['Deadline']) > time()) {
    $deadlineProcessed = 0;
}

try {
    $conn->begin_transaction();

    $upd = $conn->prepare("
        UPDATE GROUPING_PROJECT
        SET Title = ?,
            Description = ?,
            MinGroupSize = ?,
            MaxGroupSize = ?,
            OccRule = ?,
            GenderRule = ?,
            MinMale = ?,
            MaxMale = ?,
            MinFemale = ?,
            MaxFemale = ?,
            NationalityRule = ?,
            MaxLocal = ?,
            MaxForeign = ?,
            TargetAudienceType = ?,
            TargetStudyLevel = ?,
            Deadline = ?,
            DeadlineProcessed = ?
        WHERE Grouping_ID = ? AND Tutor_ID = ?
    ");
    $upd->bind_param(
        'ssiissiiiisiisssiss',
        $norm['Title'],
        $norm['Description'],
        $norm['MinGroupSize'],
        $norm['MaxGroupSize'],
        $occRule,
        $norm['GenderRule'],
        $norm['MinMale'],
        $norm['MaxMale'],
        $norm['MinFemale'],
        $norm['MaxFemale'],
        $norm['NationalityRule'],
        $norm['MaxLocal'],
        $norm['MaxForeign'],
        $audienceType,
        $resolvedStudyLevel,
        $norm['Deadline'],
        $deadlineProcessed,
        $groupingId,
        $tutorId
    );
    $upd->execute();
    $upd->close();

    if ($resolvedMajors !== null) {
        $delMaj = $conn->prepare("DELETE FROM GROUPING_TARGET_MAJOR WHERE Grouping_ID = ?");
        $delMaj->bind_param('s', $groupingId);
        $delMaj->execute();
        $delMaj->close();

        if (count($resolvedMajors) > 0) {
            $insMaj = $conn->prepare("INSERT INTO GROUPING_TARGET_MAJOR (TargetMajor_ID, Grouping_ID, Major_ID) VALUES (?, ?, ?)");
            foreach ($resolvedMajors as $mid) {
                $tmId = generate_uuid();
                $insMaj->bind_param('sss', $tmId, $groupingId, $mid);
                $insMaj->execute();
            }
            $insMaj->close();
        }
    }

    // Re-load updated grouping & evaluate all existing teams
    $updatedGrouping = get_grouping_with_ownership($conn, $groupingId, $tutorId);
    if ($updatedGrouping) {
        // 1. Notify all eligible students of rule change
        $students   = get_eligible_students_for_grouping($conn, $updatedGrouping);
        $accountIds = array_column($students, 'Account_ID');
        $prefix     = !empty($updatedGrouping['CourseCode']) ? "{$updatedGrouping['CourseCode']} · " : '';
        notify_accounts(
            $conn,
            $accountIds,
            'RULE_CHANGED',
            'Grouping Rules Updated',
            "Your lecturer updated the rules for {$prefix}\"{$updatedGrouping['Title']}\". Please review the new group requirements.",
            $groupingId,
            null,
            'student_dashboard.php'
        );

        // 2. Re-evaluate every team and send explicit warning to ALL members of teams that now violate/fail rules
        $teams = get_grouping_teams_with_members($conn, $updatedGrouping);
        foreach ($teams as $team) {
            $eval = $team['Evaluation'];
            if (count($eval['warnings']) > 0 && count($team['Members']) > 0) {
                $warningSummary = implode('; ', $eval['warnings']);
                $memberAccountIds = array_column($team['Members'], 'Account_ID');
                notify_accounts(
                    $conn,
                    $memberAccountIds,
                    'RULE_CHANGED',
                    "Action Needed: Team \"{$team['TeamName']}\" Violates Updated Rules",
                    "Following the rule update on \"{$updatedGrouping['Title']}\", your team has condition alerts: {$warningSummary}. Please adjust your team.",
                    $groupingId,
                    $team['Team_ID'],
                    'student_teams.php'
                );
            }
        }
    }

    $conn->commit();

    json_response([
        'success' => true,
        'message' => 'Grouping updated and students notified.',
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    json_response(['success' => false, 'message' => 'Failed to update grouping rules.'], 500);
}
