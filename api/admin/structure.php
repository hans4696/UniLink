<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../includes/session.php';

require_admin_api();
$body = get_json_input();
require_post_and_csrf($body);

$action = strtolower(trim((string) ($body['action'] ?? '')));
$conn   = get_db();

try {
    // FACULTIES
    if ($action === 'create_faculty') {
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 150) {
            json_response(['success' => false, 'message' => 'Faculty name is required (max 150 chars).'], 422);
        }
        $id = generate_uuid();
        $st = $conn->prepare("INSERT INTO FACULTY (Faculty_ID, FacultyName) VALUES (?, ?)");
        $st->bind_param('ss', $id, $name);
        $st->execute();
        $st->close();
        json_response(['success' => true, 'message' => 'Faculty created.']);
    }

    if ($action === 'update_faculty') {
        $id   = trim((string) ($body['id'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));
        if ($id === '' || $name === '') {
            json_response(['success' => false, 'message' => 'Faculty ID and name are required.'], 422);
        }
        $st = $conn->prepare("UPDATE FACULTY SET FacultyName = ? WHERE Faculty_ID = ?");
        $st->bind_param('ss', $name, $id);
        $st->execute();
        $st->close();
        json_response(['success' => true, 'message' => 'Faculty updated.']);
    }

    if ($action === 'delete_faculty') {
        $id = trim((string) ($body['id'] ?? ''));
        $c1 = $conn->prepare("SELECT COUNT(*) AS c FROM DEGREE WHERE Faculty_ID = ?");
        $c1->bind_param('s', $id);
        $c1->execute();
        $dCnt = (int) $c1->get_result()->fetch_assoc()['c'];
        $c1->close();

        $c2 = $conn->prepare("SELECT COUNT(*) AS c FROM COURSE WHERE Faculty_ID = ?");
        $c2->bind_param('s', $id);
        $c2->execute();
        $crsCnt = (int) $c2->get_result()->fetch_assoc()['c'];
        $c2->close();

        $c3 = $conn->prepare("SELECT COUNT(*) AS c FROM TUTOR WHERE Faculty_ID = ?");
        $c3->bind_param('s', $id);
        $c3->execute();
        $tCnt = (int) $c3->get_result()->fetch_assoc()['c'];
        $c3->close();

        if ($dCnt > 0 || $crsCnt > 0 || $tCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot delete faculty because it is linked to Degrees, Courses, or Lecturers.'], 409);
        }
        $del = $conn->prepare("DELETE FROM FACULTY WHERE Faculty_ID = ?");
        $del->bind_param('s', $id);
        $del->execute();
        $del->close();
        json_response(['success' => true, 'message' => 'Faculty deleted.']);
    }

    // DEGREES
    if ($action === 'create_degree' || $action === 'update_degree') {
        $facultyId  = trim((string) ($body['faculty_id'] ?? ''));
        $name       = trim((string) ($body['name'] ?? ''));
        $studyLevel = trim((string) ($body['study_level'] ?? ''));

        if ($facultyId === '' || $name === '' || !in_array($studyLevel, ['Undergraduate', 'Postgraduate'], true)) {
            json_response(['success' => false, 'message' => 'Faculty, Degree name, and Study Level are required.'], 422);
        }

        if ($action === 'create_degree') {
            $id = generate_uuid();
            $st = $conn->prepare("INSERT INTO DEGREE (Degree_ID, Faculty_ID, DegreeName, StudyLevel) VALUES (?, ?, ?, ?)");
            $st->bind_param('ssss', $id, $facultyId, $name, $studyLevel);
            $st->execute();
            $st->close();
            json_response(['success' => true, 'message' => 'Degree created.']);
        }

        $id = trim((string) ($body['id'] ?? ''));
        $st = $conn->prepare("UPDATE DEGREE SET Faculty_ID = ?, DegreeName = ?, StudyLevel = ? WHERE Degree_ID = ?");
        $st->bind_param('ssss', $facultyId, $name, $studyLevel, $id);
        $st->execute();
        $st->close();
        json_response(['success' => true, 'message' => 'Degree updated.']);
    }

    if ($action === 'delete_degree') {
        $id = trim((string) ($body['id'] ?? ''));
        $c  = $conn->prepare("SELECT COUNT(*) AS c FROM MAJOR WHERE Degree_ID = ?");
        $c->bind_param('s', $id);
        $c->execute();
        $mCnt = (int) $c->get_result()->fetch_assoc()['c'];
        $c->close();
        if ($mCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot delete degree while Majors are linked to it.'], 409);
        }
        $del = $conn->prepare("DELETE FROM DEGREE WHERE Degree_ID = ?");
        $del->bind_param('s', $id);
        $del->execute();
        $del->close();
        json_response(['success' => true, 'message' => 'Degree deleted.']);
    }

    // MAJORS
    if ($action === 'create_major' || $action === 'update_major') {
        $degreeId = trim((string) ($body['degree_id'] ?? ''));
        $name     = trim((string) ($body['name'] ?? ''));
        if ($degreeId === '' || $name === '') {
            json_response(['success' => false, 'message' => 'Parent Degree and Major name are required.'], 422);
        }
        if ($action === 'create_major') {
            $id = generate_uuid();
            $st = $conn->prepare("INSERT INTO MAJOR (Major_ID, Degree_ID, MajorName) VALUES (?, ?, ?)");
            $st->bind_param('sss', $id, $degreeId, $name);
            $st->execute();
            $st->close();
            json_response(['success' => true, 'message' => 'Major created.']);
        }
        $id = trim((string) ($body['id'] ?? ''));
        $st = $conn->prepare("UPDATE MAJOR SET Degree_ID = ?, MajorName = ? WHERE Major_ID = ?");
        $st->bind_param('sss', $degreeId, $name, $id);
        $st->execute();
        $st->close();
        json_response(['success' => true, 'message' => 'Major updated.']);
    }

    if ($action === 'delete_major') {
        $id = trim((string) ($body['id'] ?? ''));
        $c  = $conn->prepare("SELECT COUNT(*) AS c FROM STUDENT WHERE Major_ID = ?");
        $c->bind_param('s', $id);
        $c->execute();
        $sCnt = (int) $c->get_result()->fetch_assoc()['c'];
        $c->close();
        if ($sCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot delete major because students are enrolled under it.'], 409);
        }
        $del = $conn->prepare("DELETE FROM MAJOR WHERE Major_ID = ?");
        $del->bind_param('s', $id);
        $del->execute();
        $del->close();
        json_response(['success' => true, 'message' => 'Major deleted.']);
    }

    // SKILLS
    if ($action === 'create_skill' || $action === 'update_skill') {
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            json_response(['success' => false, 'message' => 'Skill name is required (max 100 chars).'], 422);
        }

        if ($action === 'create_skill') {
            $dup = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE LOWER(SkillName) = LOWER(?) LIMIT 1");
            $dup->bind_param('s', $name);
            $dup->execute();
            if ($dup->get_result()->fetch_assoc()) {
                $dup->close();
                json_response(['success' => false, 'message' => "Skill \"{$name}\" already exists."], 409);
            }
            $dup->close();

            $id = generate_uuid();
            $st = $conn->prepare("INSERT INTO SKILL (Skill_ID, SkillName, IsPrebuilt) VALUES (?, ?, 1)");
            $st->bind_param('ss', $id, $name);
            $st->execute();
            $st->close();
            json_response(['success' => true, 'message' => 'Preset skill added.']);
        }

        $id  = trim((string) ($body['id'] ?? ''));
        $dup = $conn->prepare("SELECT Skill_ID FROM SKILL WHERE LOWER(SkillName) = LOWER(?) AND Skill_ID <> ? LIMIT 1");
        $dup->bind_param('ss', $name, $id);
        $dup->execute();
        if ($dup->get_result()->fetch_assoc()) {
            $dup->close();
            json_response(['success' => false, 'message' => "Skill \"{$name}\" already exists."], 409);
        }
        $dup->close();

        $st = $conn->prepare("UPDATE SKILL SET SkillName = ? WHERE Skill_ID = ?");
        $st->bind_param('ss', $name, $id);
        $st->execute();
        $st->close();
        json_response(['success' => true, 'message' => 'Skill renamed.']);
    }

    if ($action === 'promote_skill') {
        $id = trim((string) ($body['id'] ?? ''));
        $st = $conn->prepare("UPDATE SKILL SET IsPrebuilt = 1 WHERE Skill_ID = ?");
        $st->bind_param('s', $id);
        $st->execute();
        $st->close();
        json_response(['success' => true, 'message' => 'Custom skill promoted to System Preset.']);
    }

    if ($action === 'delete_skill') {
        $id = trim((string) ($body['id'] ?? ''));
        $c1 = $conn->prepare("SELECT COUNT(*) AS c FROM STUDENT_SKILL WHERE Skill_ID = ?");
        $c1->bind_param('s', $id);
        $c1->execute();
        $ssCnt = (int) $c1->get_result()->fetch_assoc()['c'];
        $c1->close();

        $c2 = $conn->prepare("SELECT COUNT(*) AS c FROM RECRUITMENT_POST_SKILL WHERE Skill_ID = ?");
        $c2->bind_param('s', $id);
        $c2->execute();
        $rpCnt = (int) $c2->get_result()->fetch_assoc()['c'];
        $c2->close();

        if ($ssCnt > 0 || $rpCnt > 0) {
            json_response(['success' => false, 'message' => 'Cannot delete skill while students or recruitment posts use it.'], 409);
        }
        $del = $conn->prepare("DELETE FROM SKILL WHERE Skill_ID = ?");
        $del->bind_param('s', $id);
        $del->execute();
        $del->close();
        json_response(['success' => true, 'message' => 'Skill deleted.']);
    }

    json_response(['success' => false, 'message' => 'Unknown structure action.'], 400);
} catch (Throwable $e) {
    json_response(['success' => false, 'message' => 'Database error while updating academic structure.'], 500);
}
