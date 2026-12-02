<?php
declare(strict_types=1);

require_once __DIR__ . '/student_helpers.php';

/**
 * Fetches OPEN recruitment posts in the active term, enriched with live condition evaluation,
 * looking-for-skills tags, badges, and viewer eligibility via canStudentApply().
 */
function fetch_open_posts_enriched(
    mysqli $conn,
    array $viewer,
    array $viewerOccIds,
    string $termId,
    array $filters = []
): array {
    $viewerId = (string) $viewer['Student_ID'];

    $where  = ["rp.PostStatus = 'OPEN'", "gp.Term_ID = ?"];
    $types  = 's';
    $params = [$termId];

    if (!empty($filters['grouping_id'])) {
        $where[]  = "rp.Grouping_ID = ?";
        $types   .= 's';
        $params[] = (string) $filters['grouping_id'];
    }
    if (!empty($filters['publisher_student_id'])) {
        $where[]  = "rp.Student_ID = ?";
        $types   .= 's';
        $params[] = (string) $filters['publisher_student_id'];
    }
    if (!empty($filters['skill_id'])) {
        $where[]  = "EXISTS (SELECT 1 FROM RECRUITMENT_POST_SKILL rps WHERE rps.Post_ID = rp.Post_ID AND rps.Skill_ID = ?)";
        $types   .= 's';
        $params[] = (string) $filters['skill_id'];
    }
    if (!empty($filters['q'])) {
        $like     = '%' . trim((string) $filters['q']) . '%';
        $where[]  = "(rp.Title LIKE ? OR rp.Description LIKE ? OR gp.Title LIKE ? OR c.CourseCode LIKE ? OR pub.StudentName LIKE ?)";
        $types   .= 'sssss';
        array_push($params, $like, $like, $like, $like, $like);
    }

    $sql = "
        SELECT
            rp.*,
            t.TeamName,
            t.LeaderStudent_ID,
            t.TeamStatus,
            pub.StudentName AS PublisherName,
            pub.MatricNumber AS PublisherMatric,
            pubAcc.ProfilePicture AS PublisherAvatar,
            gp.GroupingType,
            gp.Course_ID,
            gp.Title AS GroupingTitle,
            c.CourseCode,
            c.CourseName
        FROM RECRUITMENT_POST rp
        INNER JOIN TEAM t ON t.Team_ID = rp.Team_ID
        INNER JOIN STUDENT pub ON pub.Student_ID = rp.Student_ID
        INNER JOIN ACCOUNT pubAcc ON pubAcc.Account_ID = pub.Account_ID
        INNER JOIN GROUPING_PROJECT gp ON gp.Grouping_ID = rp.Grouping_ID
        LEFT JOIN COURSE c ON c.Course_ID = gp.Course_ID
        WHERE " . implode(' AND ', $where) . "
        ORDER BY rp.IsReposted DESC, rp.CreatedAt DESC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Preload viewer's pending application post IDs
    $appStmt = $conn->prepare("SELECT Post_ID FROM APPLICATION WHERE Student_ID = ? AND ApplicationStatus = 'PENDING'");
    $appStmt->bind_param('s', $viewerId);
    $appStmt->execute();
    $pendingPostMap = [];
    foreach ($appStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $ar) {
        $pendingPostMap[$ar['Post_ID']] = true;
    }
    $appStmt->close();

    $groupingCache = [];
    $viewerTeamSizeCache = [];

    $skillStmt = $conn->prepare("
        SELECT sk.Skill_ID, sk.SkillName
        FROM RECRUITMENT_POST_SKILL rps
        INNER JOIN SKILL sk ON sk.Skill_ID = rps.Skill_ID
        WHERE rps.Post_ID = ?
        ORDER BY sk.SkillName ASC
    ");

    foreach ($rows as &$row) {
        $gid = (string) $row['Grouping_ID'];
        if (!isset($groupingCache[$gid])) {
            $groupingCache[$gid] = get_grouping_by_id($conn, $gid);
        }
        $gp = $groupingCache[$gid];
        if (!$gp) {
            continue;
        }

        if (!isset($viewerTeamSizeCache[$gid])) {
            $vt = get_student_team_in_grouping($conn, $gid, $viewerId);
            $viewerTeamSizeCache[$gid] = $vt ? (int) $vt['MemberCount'] : 0;
        }

        $members = get_team_members_enriched($conn, (string) $row['Team_ID'], $gp);
        $eval    = evaluate_team_conditions($gp, $members);
        $elig    = canStudentApply(
            $gp,
            $members,
            $viewer,
            $viewerOccIds,
            $gp['GroupingOccIds'] ?? [],
            $viewerTeamSizeCache[$gid]
        );

        $skillStmt->bind_param('s', $row['Post_ID']);
        $skillStmt->execute();
        $desiredSkills = $skillStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        // Live condition fulfillment pills
        $livePills = [];
        $livePills[] = [
            'label' => "Size: {$eval['currentCount']}/{$eval['maxSize']}",
            'tone'  => $eval['currentCount'] >= $eval['minSize'] ? 'ok' : 'pending',
        ];

        if ($gp['GroupingType'] === 'COURSE') {
            if ($gp['OccRule'] === 'SAME_OCC' && count($members) > 0) {
                $teamOcc = $members[0]['OccName'] ?? ($gp['OccNames'] ?? 'Same OCC');
                $livePills[] = ['label' => "Same OCC: {$teamOcc}", 'tone' => 'ok'];
            } else {
                $livePills[] = ['label' => $gp['OccRule'] === 'SAME_OCC' ? 'Same OCC' : 'Any OCC (' . ($gp['OccNames'] ?? '') . ')', 'tone' => 'neutral'];
            }
        }

        if ($gp['GenderRule'] === 'MIXED') {
            $met = ($eval['maleCount'] >= 1 && $eval['femaleCount'] >= 1);
            $livePills[] = [
                'label' => "Mixed Gender ({$eval['maleCount']}M/{$eval['femaleCount']}F)" . ($met ? ' ✓' : ''),
                'tone'  => $met ? 'ok' : 'pending',
            ];
        } elseif ($gp['GenderRule'] === 'SPECIFIC') {
            $mLabel = "Male: {$eval['maleCount']}" . ($gp['MaxMale'] !== null ? "/{$gp['MaxMale']}" : ($gp['MinMale'] !== null ? " (min {$gp['MinMale']})" : ''));
            $fLabel = "Female: {$eval['femaleCount']}" . ($gp['MaxFemale'] !== null ? "/{$gp['MaxFemale']}" : ($gp['MinFemale'] !== null ? " (min {$gp['MinFemale']})" : ''));
            $livePills[] = ['label' => $mLabel, 'tone' => 'neutral'];
            $livePills[] = ['label' => $fLabel, 'tone' => 'neutral'];
        }

        if ($gp['NationalityRule'] === 'MULTI_NATIONAL') {
            $nats = [];
            foreach ($members as $m) {
                $nats[strtolower(trim((string) $m['Nationality']))] = true;
            }
            $met = count($nats) >= 2;
            $livePills[] = [
                'label' => $met ? 'Multi-National ✓' : 'Multi-National: Needed ⚠',
                'tone'  => $met ? 'ok' : 'pending',
            ];
        } elseif ($gp['NationalityRule'] === 'LIMITS') {
            if ($gp['MaxLocal'] !== null) {
                $livePills[] = ['label' => "Local: {$eval['localCount']}/{$gp['MaxLocal']}", 'tone' => 'neutral'];
            }
            if ($gp['MaxForeign'] !== null) {
                $livePills[] = ['label' => "Foreign: {$eval['foreignCount']}/{$gp['MaxForeign']}", 'tone' => 'neutral'];
            }
        }

        // State badges: New (<24h), Reposted, 1 Slot Left, Closing Soon (<24h)
        $createdTs  = strtotime((string) $row['CreatedAt']);
        $isNew      = ($createdTs !== false && (time() - $createdTs) < 86400);
        $slotsLeft  = max(0, (int) $gp['MaxGroupSize'] - $eval['currentCount']);
        $dlCountdown = format_deadline_countdown($gp['Deadline'] ?? null);
        $closingSoon = (!empty($gp['Deadline']) && !$dlCountdown['isPast'] && (strtotime((string) $gp['Deadline']) - time()) < 86400);

        $row['Grouping']      = $gp;
        $row['Members']       = $members;
        $row['Evaluation']    = $eval;
        $row['Eligibility']   = $elig;
        $row['DesiredSkills'] = $desiredSkills;
        $row['LivePills']     = $livePills;
        $row['AlreadyApplied'] = isset($pendingPostMap[$row['Post_ID']]);
        $row['IsOwnPost']      = ($row['Student_ID'] === $viewerId || $row['LeaderStudent_ID'] === $viewerId);
        $row['StateBadges']    = [
            'isNew'       => $isNew,
            'isReposted'  => ((int) $row['IsReposted'] === 1),
            'oneSlotLeft' => ($slotsLeft === 1),
            'closingSoon' => $closingSoon,
        ];
    }
    unset($row);
    $skillStmt->close();

    return $rows;
}

/**
 * Renders a recruitment post card consistently across Explore and Student Profile pages.
 */
function render_student_post_card(array $post): void
{
    $gp     = $post['Grouping'];
    $eval   = $post['Evaluation'];
    $elig   = $post['Eligibility'];
    $sb     = $post['StateBadges'];
    $isEligible = $elig['eligible'];

    $barClass = $eval['status'] === 'valid'
        ? 'progress-fill--green'
        : ($eval['status'] === 'warning' ? 'progress-fill--red' : '');

    $courseBadge = $gp['GroupingType'] === 'COURSE'
        ? trim(($gp['CourseCode'] ?? '') . ' · ' . ($gp['OccNames'] ?? ''))
        : ('Event · ' . format_event_audience_label($gp));
    ?>
    <article class="post-card <?= $isEligible ? '' : 'post-card--muted' ?>">
      <div class="post-card-head">
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
          <span class="badge badge--blue"><?= e($courseBadge) ?></span>
          <?php if ($sb['isNew']): ?><span class="badge badge--green">New</span><?php endif; ?>
          <?php if ($sb['isReposted']): ?><span class="badge badge--indigo">Reposted</span><?php endif; ?>
          <?php if ($sb['oneSlotLeft']): ?><span class="badge badge--amber">1 Slot Left</span><?php endif; ?>
          <?php if ($sb['closingSoon']): ?><span class="badge badge--red">Closing Soon</span><?php endif; ?>
        </div>
      </div>

      <div>
        <h3 class="post-title"><?= e($post['Title']) ?></h3>
        <div class="post-publisher" style="margin-top:3px;">
          <?= e($gp['Title']) ?> · Team <strong><?= e($post['TeamName']) ?></strong> · By
          <a href="student_view_profile.php?student_id=<?= e($post['Student_ID']) ?>">
            <?= e($post['PublisherName']) ?>
          </a>
        </div>
      </div>

      <?php if (!empty($post['Description'])): ?>
        <p class="post-desc"><?= nl2br(e($post['Description'])) ?></p>
      <?php endif; ?>

      <?php if (count($post['DesiredSkills']) > 0): ?>
        <div>
          <div style="font-size:11.5px;color:var(--text-muted);margin-bottom:5px;">Looking for skills (reference only):</div>
          <div class="skill-chips">
            <?php foreach ($post['DesiredSkills'] as $sk): ?>
              <span class="skill-chip"><?= e($sk['SkillName']) ?></span>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>

      <div>
        <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--text-secondary);margin-bottom:5px;">
          <span>Team Progress</span>
          <strong><?= $eval['currentCount'] ?> / <?= $eval['maxSize'] ?> members</strong>
        </div>
        <div class="progress-track">
          <div class="progress-fill <?= $barClass ?>" style="width:<?= $eval['progressPercent'] ?>%;"></div>
        </div>
      </div>

      <div class="check-pills">
        <?php foreach ($post['LivePills'] as $pill): ?>
          <?php
            $cls = $pill['tone'] === 'ok'
                ? 'check-pill--ok'
                : ($pill['tone'] === 'pending' ? 'check-pill--pending' : 'badge--slate');
          ?>
          <span class="check-pill <?= $cls ?>"><?= e($pill['label']) ?></span>
        <?php endforeach; ?>
      </div>

      <?php if (!$isEligible && count($elig['reasons']) > 0): ?>
        <div style="display:flex;flex-wrap:wrap;gap:6px;">
          <?php foreach ($elig['reasons'] as $reason): ?>
            <span class="badge badge--amber"><?= e($reason) ?></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:auto;padding-top:6px;border-top:1px solid var(--border);">
        <span style="font-size:12px;color:var(--text-muted);">
          <?= !empty($gp['Deadline']) ? 'Due ' . e(date('d M, h:i A', strtotime((string) $gp['Deadline']))) : 'No deadline' ?>
        </span>

        <?php if ($post['IsOwnPost']): ?>
          <a href="student_applications.php" class="btn btn--secondary btn--sm">Manage Post</a>
        <?php elseif ($post['AlreadyApplied']): ?>
          <button type="button" class="btn btn--secondary btn--sm" disabled>Applied (Pending)</button>
        <?php elseif ($isEligible): ?>
          <button
            type="button"
            class="btn btn--primary btn--sm"
            onclick='openApplyModal(<?= json_encode([
                "post_id" => $post["Post_ID"],
                "title" => $post["Title"],
                "team_name" => $post["TeamName"],
            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'
          >
            Apply to Join
          </button>
        <?php else: ?>
          <button type="button" class="btn btn--secondary btn--sm" disabled>Not Eligible</button>
        <?php endif; ?>
      </div>
    </article>
    <?php
}
