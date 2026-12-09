<?php

declare(strict_types=1);

namespace App\Domain\Student\Services;

use App\Domain\Student\Repositories\StudentDataRepository;
use App\Shared\BaseService;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Media\SignatureHelper;
use App\Shared\Pdf\SimplePdf;
use Psr\Log\LoggerInterface;
use PDO;

class StudentService extends BaseService
{
    private bool $announcementsSchemaEnsured = false;
    private bool $notificationIsolationSchemaEnsured = false;

    public function __construct(
        private StudentDataRepository $repo,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($logger);
    }

    // -------------------------------------------------------------------------
    // Student resolution
    // -------------------------------------------------------------------------

    /**
     * Resolve the student record for the authenticated user.
     *
     * - STUDENT role  → matched by email + school_id
     * - PARENT  role  → matched by parent_phone (taken from user.phone) + school_id
     *
     * @param array<string, mixed> $user  Decoded token payload / user row.
     * @throws NotFoundException when no matching student is found.
     * @return array<string, mixed>
     */
    private function extractRequestedStudentId(array $user, array $params = [], array $body = []): ?int
    {
        $candidates = [
            $params['student_id'] ?? null,
            $body['student_id'] ?? null,
            $user['_requested_student_id'] ?? null,
            $_SERVER['HTTP_X_STUDENT_ID'] ?? null,
            $_GET['student_id'] ?? null,
        ];
        foreach ($candidates as $raw) {
            if ($raw !== null && is_numeric($raw) && (int)$raw > 0) {
                return (int)$raw;
            }
        }
        return null;
    }

    private function normalizePhoneLast10(string $phone): string
    {
        $digits = preg_replace('/[^0-9]/', '', $phone);
        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }

    private function resolveUserContacts(PDO $pdo, array $user): array
    {
        $userPhone = trim((string)($user['phone'] ?? ''));
        if ($userPhone === '' && !empty($user['id'])) {
            $stmt = $pdo->prepare("SELECT phone FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$user['id']]);
            $userPhone = trim((string)($stmt->fetchColumn() ?: ''));
        }

        $userEmail = trim((string)($user['email'] ?? ''));
        if ($userEmail === '' && !empty($user['id'])) {
            $stmt = $pdo->prepare("SELECT email FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$user['id']]);
            $userEmail = trim((string)($stmt->fetchColumn() ?: ''));
        }

        return [
            'phone' => $userPhone,
            'phone10' => $userPhone !== '' ? $this->normalizePhoneLast10($userPhone) : '',
            'email' => $userEmail,
        ];
    }

    private function candidateMatchesUser(array $candidate, array $contacts): bool
    {
        $userPhone = $contacts['phone'];
        $userPhone10 = $contacts['phone10'];
        $userEmail = $contacts['email'];

        if ($userPhone !== '') {
            $candidatePhones = [
                (string)($candidate['student_mobile'] ?? ''),
                (string)($candidate['parent_phone'] ?? ''),
                (string)($candidate['father_phone'] ?? ''),
                (string)($candidate['mother_phone'] ?? ''),
                (string)($candidate['guardian_phone'] ?? ''),
            ];
            foreach ($candidatePhones as $cp) {
                $cpTrim = trim($cp);
                if ($cpTrim === '') {
                    continue;
                }
                if ($cpTrim === $userPhone) {
                    return true;
                }
                if (strlen($userPhone10) === 10 && $this->normalizePhoneLast10($cpTrim) === $userPhone10) {
                    return true;
                }
            }
        }

        if ($userEmail !== '') {
            if (
                strcasecmp((string)($candidate['email'] ?? ''), $userEmail) === 0 ||
                strcasecmp((string)($candidate['student_email'] ?? ''), $userEmail) === 0
            ) {
                return true;
            }
        }

        return false;
    }

    public function resolveStudent(array $user): array
    {
        $schoolId = (int) ($user['school_id'] ?? 0);
        $reqStudentId = $this->extractRequestedStudentId($user);

        $student = null;
        $pdo = $this->repo->getPdo();

        $contacts = $this->resolveUserContacts($pdo, $user);
        $userPhone = $contacts['phone'];
        $userPhone10 = $contacts['phone10'];
        $userEmail = $contacts['email'];

        // 1. If explicit student_id is requested (e.g. account switching in mobile app)
        if ($reqStudentId !== null) {
            $candidate = $this->repo->findById((int)$reqStudentId);
            if ($candidate && (int)$candidate['school_id'] === $schoolId && $this->candidateMatchesUser($candidate, $contacts)) {
                $candidateAyId = (int)($candidate['academic_year_id'] ?? 0);
                if ($candidateAyId <= 0) {
                    $isCurrentActive = 1;
                } else {
                    // Treat either status = 'ACTIVE' or is_current = 1 as an active academic year
                    $stmtAy = $pdo->prepare("
                        SELECT (CASE WHEN UPPER(COALESCE(status, '')) = 'ACTIVE' OR is_current = 1 THEN 1 ELSE 0 END) AS is_active_year
                        FROM academic_years
                        WHERE id = :ayid AND school_id = :sid
                        LIMIT 1
                    ");
                    $stmtAy->execute([':ayid' => $candidateAyId, ':sid' => $schoolId]);
                    $isCurrentActive = (int)($stmtAy->fetchColumn() ?: 0);
                }

                if ($isCurrentActive === 1) {
                    $student = $candidate;
                } else {
                    // Candidate is from an old/archived Academic Year (e.g. stale cached mobile ID).
                    // Check if a new active student record exists for this same student in an active Academic Year.
                    $adm = trim((string)($candidate['admission_no'] ?? ''));
                    $cName = trim((string)($candidate['name'] ?? ''));

                    $matchConds = [];
                    $paramsNewer = [':sid' => $schoolId];

                    if ($adm !== '') {
                        $matchConds[] = "s.admission_no = :adm";
                        $paramsNewer[':adm'] = $adm;
                    }
                    if ($cName !== '' && ($userPhone !== '' || strlen($userPhone10) === 10)) {
                        $phoneConds = [];
                        if ($userPhone !== '') {
                            $phoneConds[] = "s.student_mobile = :p1 OR s.parent_phone = :p2 OR s.father_phone = :p3 OR s.mother_phone = :p4 OR s.guardian_phone = :p5";
                            $paramsNewer[':p1'] = $userPhone;
                            $paramsNewer[':p2'] = $userPhone;
                            $paramsNewer[':p3'] = $userPhone;
                            $paramsNewer[':p4'] = $userPhone;
                            $paramsNewer[':p5'] = $userPhone;
                        }
                        if (strlen($userPhone10) === 10) {
                            $phoneConds[] = "RIGHT(TRIM(COALESCE(s.student_mobile, '')), 10) = :q1 OR RIGHT(TRIM(COALESCE(s.parent_phone, '')), 10) = :q2 OR RIGHT(TRIM(COALESCE(s.father_phone, '')), 10) = :q3 OR RIGHT(TRIM(COALESCE(s.mother_phone, '')), 10) = :q4 OR RIGHT(TRIM(COALESCE(s.guardian_phone, '')), 10) = :q5";
                            $paramsNewer[':q1'] = $userPhone10;
                            $paramsNewer[':q2'] = $userPhone10;
                            $paramsNewer[':q3'] = $userPhone10;
                            $paramsNewer[':q4'] = $userPhone10;
                            $paramsNewer[':q5'] = $userPhone10;
                        }
                        $matchConds[] = "(LOWER(TRIM(s.name)) = LOWER(:cname) AND (" . implode(' OR ', $phoneConds) . "))";
                        $paramsNewer[':cname'] = $cName;
                    }

                    if (!empty($matchConds)) {
                        $sqlNewer = "
                            SELECT s.*
                            FROM students s
                            JOIN academic_years ay ON s.academic_year_id = ay.id
                            WHERE s.school_id = :sid
                              AND (UPPER(COALESCE(ay.status, '')) = 'ACTIVE' OR ay.is_current = 1)
                              AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
                              AND s.exit_date IS NULL
                              AND (" . implode(' OR ', $matchConds) . ")
                            ORDER BY (CASE WHEN UPPER(COALESCE(ay.status, '')) = 'ACTIVE' THEN 2 WHEN ay.is_current = 1 THEN 1 ELSE 0 END) DESC, s.id DESC
                            LIMIT 1
                        ";
                        $stmtNewer = $pdo->prepare($sqlNewer);
                        $stmtNewer->execute($paramsNewer);
                        $newerStudent = $stmtNewer->fetch(PDO::FETCH_ASSOC);
                        $student = $newerStudent ?: $candidate;
                    } else {
                        $student = $candidate;
                    }
                }
            }
        }

        // 2. Default resolution by phone number (Prioritize current active Academic Year)
        if ($student === null && !empty($userPhone) && strlen($userPhone) >= 10) {
            $phoneSql = "
                (s.student_mobile = :p1 AND s.student_mobile IS NOT NULL AND s.student_mobile != '') OR 
                (s.parent_phone = :p2 AND s.parent_phone IS NOT NULL AND s.parent_phone != '') OR 
                (s.father_phone = :p3 AND s.father_phone IS NOT NULL AND s.father_phone != '') OR 
                (s.mother_phone = :p4 AND s.mother_phone IS NOT NULL AND s.mother_phone != '') OR 
                (s.guardian_phone = :p5 AND s.guardian_phone IS NOT NULL AND s.guardian_phone != '')
            ";
            $execParams = [
                ':p1' => $userPhone,
                ':p2' => $userPhone,
                ':p3' => $userPhone,
                ':p4' => $userPhone,
                ':p5' => $userPhone,
                ':school_id' => $schoolId
            ];
            if (strlen($userPhone10) === 10) {
                $phoneSql .= " OR (s.student_mobile IS NOT NULL AND s.student_mobile != '' AND RIGHT(TRIM(s.student_mobile), 10) = :q1)
                               OR (s.parent_phone IS NOT NULL AND s.parent_phone != '' AND RIGHT(TRIM(s.parent_phone), 10) = :q2)
                               OR (s.father_phone IS NOT NULL AND s.father_phone != '' AND RIGHT(TRIM(s.father_phone), 10) = :q3)
                               OR (s.mother_phone IS NOT NULL AND s.mother_phone != '' AND RIGHT(TRIM(s.mother_phone), 10) = :q4)
                               OR (s.guardian_phone IS NOT NULL AND s.guardian_phone != '' AND RIGHT(TRIM(s.guardian_phone), 10) = :q5)";
                $execParams[':q1'] = $userPhone10;
                $execParams[':q2'] = $userPhone10;
                $execParams[':q3'] = $userPhone10;
                $execParams[':q4'] = $userPhone10;
                $execParams[':q5'] = $userPhone10;
            }

            $stmt = $pdo->prepare("
                SELECT s.* 
                FROM students s
                LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                WHERE s.school_id = :school_id
                  AND ($phoneSql)
                  AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
                  AND s.exit_date IS NULL
                ORDER BY (CASE WHEN ay.status = 'ACTIVE' THEN 2 WHEN ay.is_current = 1 THEN 1 ELSE 0 END) DESC, s.id DESC
                LIMIT 1
            ");
            $stmt->execute($execParams);
            $student = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        // 3. Resolution by user email (if phone didn't match)
        if ($student === null && !empty($userEmail)) {
            $stmt = $pdo->prepare("
                SELECT s.* 
                FROM students s
                LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                WHERE s.school_id = :school_id
                  AND (LOWER(COALESCE(s.email, '')) = LOWER(:email1) OR LOWER(COALESCE(s.student_email, '')) = LOWER(:email2))
                  AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
                  AND s.exit_date IS NULL
                ORDER BY (CASE WHEN ay.status = 'ACTIVE' THEN 2 WHEN ay.is_current = 1 THEN 1 ELSE 0 END) DESC, s.id DESC
                LIMIT 1
            ");
            $stmt->execute([
                ':school_id' => $schoolId,
                ':email1' => $userEmail,
                ':email2' => $userEmail,
            ]);
            $student = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        if ($student === null) {
            throw new NotFoundException('No active student profile linked to this mobile number.');
        }

        return $student;
    }

    // -------------------------------------------------------------------------
    // Dashboard
    // -------------------------------------------------------------------------

    /**
     * Build the dashboard payload: student profile + aggregated stats.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public function getDashboard(array $user): array
    {
        $student   = $this->resolveStudent($user);
        $studentId = (int) $student['id'];

        $withClass = $this->repo->findWithClass($studentId) ?? $student;
        $stats     = $this->repo->getDashboardStats($studentId);

        $this->log('student.dashboard', ['student_id' => $studentId]);

        return [
            'student'        => $withClass,
            'attendance_pct' => $stats['attendance_pct'],
            'upcoming_exams' => $stats['upcoming_exams'],
            'pending_fees'   => $stats['pending_fees'],
        ];
    }

    // -------------------------------------------------------------------------
    // Timetable
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getTimetable(array $user, ?string $date = null): array
    {
        $student  = $this->resolveStudent($user);
        $classId  = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);

        return $this->repo->getTimetable($classId, $schoolId, $date);
    }

    // -------------------------------------------------------------------------
    // Attendance
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getAttendance(array $user): array
    {
        $student = $this->resolveStudent($user);

        return $this->repo->getAttendance((int) $student['id']);
    }

    // -------------------------------------------------------------------------
    // Exam results
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getExamResults(array $user): array
    {
        $student = $this->resolveStudent($user);

        return $this->repo->getResults((int) $student['id']);
    }

    // -------------------------------------------------------------------------
    // Assignments
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getAssignments(array $user): array
    {
        $student  = $this->resolveStudent($user);
        $classId  = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);

        return $this->repo->getAssignments($classId, $schoolId);
    }

    // -------------------------------------------------------------------------
    // Fees
    // -------------------------------------------------------------------------

    /**
     * Applicable fee structures for the student's class.
     *
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getFees(array $user): array
    {
        $student  = $this->resolveStudent($user);
        $classId  = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);

        return $this->repo->getFeeStructures($classId, $schoolId);
    }

    /**
     * Fee payment history for the student.
     *
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getFeePayments(array $user): array
    {
        $student = $this->resolveStudent($user);

        return $this->repo->getFeePayments((int) $student['id']);
    }

    // -------------------------------------------------------------------------
    // Learning materials
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $user
     * @return array<int, array<string, mixed>>
     */
    public function getMaterials(array $user): array
    {
        $student  = $this->resolveStudent($user);
        $classId  = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);

        return $this->repo->getMaterials($classId, $schoolId);
    }

    public function getPublishedReportCards(array $user): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int) $student['id'];
        $classId = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);
        $academicYearId = (int) ($student['academic_year_id'] ?? 0);
        $pdo = $this->repo->getPdo();

        // Fetch all exams the student has marks in and that are published for their class
        $stmt = $pdo->prepare("
            SELECT DISTINCT e.id, e.name AS exam_name, e.academic_year_id, c.id AS class_id, ay.name AS academic_year_name, c.name AS class_name, c.section AS class_section
            FROM examinations e
            JOIN examination_class_status ecs ON e.id = ecs.exam_id
            JOIN examination_marks em ON e.id = em.exam_id
            JOIN academic_years ay ON e.academic_year_id = ay.id
            JOIN classes c ON c.id = :cid_1
            WHERE em.student_id = :sid 
              AND ecs.class_id = :cid_2 
              AND ecs.status = 'Published' 
              AND e.school_id = :school_id
            ORDER BY e.start_date ASC, e.id ASC
        ");
        $stmt->execute([
            ':sid' => $studentId, 
            ':cid_1' => $classId, 
            ':cid_2' => $classId, 
            ':school_id' => $schoolId
        ]);
        $publishedExams = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $reportCards = [];
        
        // Fetch Grade configurations for the school
        $stmtGrades = $pdo->prepare("
            SELECT * FROM grade_configurations 
            WHERE school_id = :sid 
            ORDER BY min_percentage DESC
        ");
        $stmtGrades->execute([':sid' => $schoolId]);
        $gradeScales = $stmtGrades->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        // Helper to resolve grade
        $resolveGrade = function($pct) use ($gradeScales) {
            foreach ($gradeScales as $s) {
                $min = (float)($s['min_percentage'] ?? 0);
                $max = (float)($s['max_percentage'] ?? 100);
                $effectiveMax = $max < 100 ? $max + 0.999 : $max;
                if ($pct >= $min && $pct <= $effectiveMax) {
                    return $s['grade'];
                }
            }
            if ($pct >= 75) return 'A';
            if ($pct >= 60) return 'B';
            if ($pct >= 40) return 'C';
            return 'D';
        };

        // Fetch School Profile & Active Template Details
        $stmtSchool = $pdo->prepare("
            SELECT s.name, s.street_address, s.city, s.state, s.logo_path, s.report_card_remark, rct.code AS template_code 
            FROM schools s 
            LEFT JOIN report_card_templates rct ON s.report_card_template_id = rct.id 
            WHERE s.id = :sid 
            LIMIT 1
        ");
        $stmtSchool->execute([':sid' => $schoolId]);
        $school = $stmtSchool->fetch(\PDO::FETCH_ASSOC) ?: [];
        $school['report_card_remark'] = $school['report_card_remark'] ?? '';
        $schoolAddress = (string)($school['street_address'] ?? '');

        $logoPath = (string)($school['logo_path'] ?? '');
        $host = $_SERVER['HTTP_HOST'] ?? '10.55.253.71:8000';
        $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
        $baseUrl = "{$scheme}://{$host}";
        $schoolLogoUrl = !empty($logoPath) 
            ? (str_starts_with($logoPath, 'http') ? $logoPath : $baseUrl . '/' . ltrim($logoPath, '/')) 
            : null;
        $sigData = SignatureHelper::resolveReportCardSignatures($pdo, $schoolId, $classId, $baseUrl, $academicYearId);

        // Resolve academic year's assigned report card template code
        $tplCode = null;
        if ($academicYearId > 0) {
            $stmtAyTpl = $pdo->prepare("
                SELECT rct.code 
                FROM academic_years ay 
                JOIN report_card_templates rct ON ay.report_card_template_id = rct.id 
                WHERE ay.id = :ayid AND ay.school_id = :sid 
                LIMIT 1
            ");
            $stmtAyTpl->execute([':ayid' => $academicYearId, ':sid' => $schoolId]);
            $tplCode = $stmtAyTpl->fetchColumn();

            if (!$tplCode) {
                $stmtExTpl = $pdo->prepare("
                    SELECT template_code 
                    FROM examinations 
                    WHERE school_id = :sid AND academic_year_id = :ayid AND template_code IS NOT NULL AND template_code != '' 
                    LIMIT 1
                ");
                $stmtExTpl->execute([':sid' => $schoolId, ':ayid' => $academicYearId]);
                $tplCode = $stmtExTpl->fetchColumn();
            }
        }
        if (!$tplCode && isset($school['template_code'])) {
            $tplCode = $school['template_code'];
        }
        $tplCode = strtolower((string)($tplCode ?: 'cbse_classic'));
        $schoolRemarkSetting = trim((string)($school['report_card_remark'] ?? ''));

        $resolveTeacherRemark = function($pct) use ($gradeScales, $schoolRemarkSetting) {
            if ($schoolRemarkSetting === '') {
                return '';
            }
            $teacherRemark = '';
            if (!empty($gradeScales)) {
                foreach ($gradeScales as $gs) {
                    $min = (float)($gs['min_percentage'] ?? $gs['min_percent'] ?? 0);
                    $max = (float)($gs['max_percentage'] ?? $gs['max_percent'] ?? 100);
                    $effectiveMax = $max < 100 ? $max + 0.999 : $max;
                    if ($pct >= $min && $pct <= $effectiveMax) {
                        if (!empty($gs['remark']) && trim($gs['remark']) !== '') {
                            $teacherRemark = trim($gs['remark']);
                            break;
                        }
                    }
                }
            }
            if ($teacherRemark === '') {
                if (strtoupper($schoolRemarkSetting) !== 'DYNAMIC') {
                    $teacherRemark = $schoolRemarkSetting;
                } else {
                    if ($pct >= 75) $teacherRemark = 'It was excellent performance by you really appreciable work you have done.';
                    else if ($pct >= 60) $teacherRemark = 'Good performance in examinations, keep working hard to excel further.';
                    else if ($pct >= 40) $teacherRemark = 'Average performance, needs to pay more attention and practice in studies.';
                    else $teacherRemark = 'Poor performance, requires immediate attention and improvement.';
                }
            }
            return $teacherRemark;
        };

        foreach ($publishedExams as $ex) {
            $examId = (int)$ex['id'];

            // Fetch Exam Details for dates
            $stmtExDetails = $pdo->prepare("SELECT * FROM examinations WHERE id = :id LIMIT 1");
            $stmtExDetails->execute([':id' => $examId]);
            $examDetail = $stmtExDetails->fetch(\PDO::FETCH_ASSOC);

            // Fetch Academic Year details for attendance range
            $stmtAY = $pdo->prepare("SELECT * FROM academic_years WHERE id = :id LIMIT 1");
            $stmtAY->execute([':id' => $ex['academic_year_id']]);
            $ayDetail = $stmtAY->fetch(\PDO::FETCH_ASSOC);
            $startD = $ayDetail ? $ayDetail['start_date'] : '2020-01-01';
            $endD = $ayDetail ? $ayDetail['end_date'] : '2030-12-31';

            // Fetch Exam Timetable Papers
            $stmtPapers = $pdo->prepare("
                SELECT ep.*, s.name AS subject_name 
                FROM examination_papers ep
                JOIN subjects s ON ep.subject_id = s.id
                WHERE ep.exam_id = :exam_id AND ep.class_id = :class_id
            ");
            $stmtPapers->execute([':exam_id' => $examId, ':class_id' => $ex['class_id']]);
            $papers = $stmtPapers->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            // Fetch Student Marks for this exam
            $stmtMarks = $pdo->prepare("
                SELECT * FROM examination_marks WHERE exam_id = :exam_id AND student_id = :sid
            ");
            $stmtMarks->execute([':exam_id' => $examId, ':sid' => $studentId]);
            $marksList = $stmtMarks->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            $marksMap = [];
            foreach ($marksList as $m) {
                $marksMap[(int)$m['paper_id']] = $m;
            }

            // Fetch Cohort to calculate Ranks
            $stmtCohort = $pdo->prepare("
                SELECT s.id, s.class_id, c.name AS class_name 
                FROM students s 
                JOIN classes c ON s.class_id = c.id
                WHERE c.name = :class_name AND c.academic_year_id = :ayid AND s.school_id = :sid
            ");
            $stmtCohort->execute([
                ':class_name' => $ex['class_name'],
                ':ayid' => $ex['academic_year_id'],
                ':sid' => $schoolId
            ]);
            $allCohort = $stmtCohort->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            // Fetch All Cohort Marks for this exam
            $stmtAllCohortMarks = $pdo->prepare("
                SELECT * FROM examination_marks WHERE exam_id = :exam_id
            ");
            $stmtAllCohortMarks->execute([':exam_id' => $examId]);
            $allCohortMarks = $stmtAllCohortMarks->fetchAll(\PDO::FETCH_ASSOC) ?: [];

            $cohortMarksMap = [];
            foreach ($allCohortMarks as $cm) {
                $cohortMarksMap[(int)$cm['student_id']][(int)$cm['paper_id']] = $cm;
            }

            $cohortScores = [];
            $sectionScores = [];
            foreach ($allCohort as $cStud) {
                $cStudId = (int)$cStud['id'];
                $cClassId = (int)$cStud['class_id'];
                
                $studTotalObtained = 0.0;
                foreach ($papers as $p) {
                    $pid = (int)$p['id'];
                    $cm = $cohortMarksMap[$cStudId][$pid] ?? null;
                    if ($cm && (int)$cm['is_absent'] !== 1) {
                        $studTotalObtained += (float)$cm['marks_obtained'];
                    }
                }
                $cohortScores[$cStudId] = $studTotalObtained;
                $sectionScores[$cClassId][$cStudId] = $studTotalObtained;
            }

            // Helper to compute Rank with ties
            $computeRank = function($scoresArr, $targetStudentId) {
                arsort($scoresArr);
                $rank = 1;
                $prevScore = null;
                $counter = 0;
                foreach ($scoresArr as $id => $score) {
                    $counter++;
                    if ($prevScore !== null && $score < $prevScore) {
                        $rank = $counter;
                    }
                    if ($id === $targetStudentId) {
                        return $rank;
                    }
                    $prevScore = $score;
                }
                return 1;
            };

            $subjectMarks = [];
            $totalMax = 0.0;
            $totalObtained = 0.0;
            $allPassed = true;
            $anyData = false;

            foreach ($papers as $p) {
                $pid = (int)$p['id'];
                $m = $marksMap[$pid] ?? null;
                $maxM = (float)$p['max_marks'];
                $passM = (float)$p['passing_marks'];
                
                $obtained = null;
                $absent = false;
                $remarks = '';
                $passed = false;
                $subjectGrade = 'F';

                if ($m) {
                    $anyData = true;
                    $absent = (int)$m['is_absent'] === 1;
                    if (!$absent) {
                        $rawObtained = $m['marks_obtained'];
                        $isGradePaper = ((float)$p['max_marks'] === 0.0) || (!is_null($rawObtained) && $rawObtained !== '' && !is_numeric($rawObtained) && strtoupper(trim((string)$rawObtained)) !== 'ABSENT');
                        if ($isGradePaper) {
                            $obtained = (!is_null($rawObtained) && $rawObtained !== '') ? (string)$rawObtained : '—';
                            $subjectGrade = $obtained !== '—' ? $obtained : 'A';
                            $normalizedGrade = strtoupper(trim((string)$subjectGrade));
                            $passed = in_array($normalizedGrade, ['A+', 'A', 'B+', 'B', 'C+', 'C'], true);
                        } else {
                            $obtained = (float)$rawObtained;
                            $totalObtained += $obtained;
                            $passed = $obtained >= $passM;
                            $subjectPct = ($maxM > 0) ? ($obtained / $maxM) * 100 : 0.0;
                            $subjectGrade = $resolveGrade($subjectPct);
                        }
                    } else {
                        $subjectGrade = 'F';
                        $passed = false;
                    }
                    $remarks = $m['remarks'] ?: '';
                }

                if (!$passed) {
                    $allPassed = false;
                }
                if ((float)$p['max_marks'] > 0) {
                    $totalMax += $maxM;
                }

                $isGradeSubject = ((float)$p['max_marks'] === 0.0) || (($p['evaluation_type'] ?? '') === 'grade') || ($m && !is_null($m['marks_obtained']) && $m['marks_obtained'] !== '' && !is_numeric($m['marks_obtained']) && strtoupper(trim((string)$m['marks_obtained'])) !== 'ABSENT');

                $subjectMarks[] = [
                    'subject_id' => (int)($p['subject_id'] ?? 0),
                    'subject_name' => $p['subject_name'],
                    'evaluation_type' => $isGradeSubject ? 'grade' : 'marks',
                    'is_grade_only' => $isGradeSubject,
                    'max_marks' => $isGradeSubject ? 'GRADE' : $maxM,
                    'passing_marks' => $isGradeSubject ? 'C' : $passM,
                    'marks_obtained' => $absent ? 'ABSENT' : ($obtained !== null ? $obtained : '-'),
                    'grade' => $absent ? 'F' : ($obtained !== null ? $subjectGrade : '-'),
                    'remarks' => $remarks,
                    'result' => $absent ? 'FAIL' : ($obtained !== null ? ($passed ? 'PASS' : 'FAIL') : '-')
                ];
            }

            usort($subjectMarks, function($a, $b) {
                $aGrade = !empty($a['is_grade_only']) || ($a['evaluation_type'] ?? '') === 'grade' || ($a['max_marks'] ?? '') === 'GRADE' || (float)($a['max_marks'] ?? 0) === 0.0 || $a['max_marks'] === '—' || $a['max_marks'] === '-';
                $bGrade = !empty($b['is_grade_only']) || ($b['evaluation_type'] ?? '') === 'grade' || ($b['max_marks'] ?? '') === 'GRADE' || (float)($b['max_marks'] ?? 0) === 0.0 || $b['max_marks'] === '—' || $b['max_marks'] === '-';
                if ($aGrade !== $bGrade) {
                    return $aGrade ? 1 : -1;
                }
                return ($a['subject_id'] ?? 0) <=> ($b['subject_id'] ?? 0);
            });

            // Attendance rate
            $stmtAtt = $pdo->prepare("
                SELECT 
                    COUNT(*) AS total,
                    SUM(CASE WHEN LOWER(status) IN ('present', 'late') THEN 1 ELSE 0 END) AS present
                FROM attendance
                WHERE student_id = :sid AND date BETWEEN :start_d AND :end_d
            ");
            $stmtAtt->execute([
                ':sid' => $studentId,
                ':start_d' => $startD,
                ':end_d' => $endD
            ]);
            $att = $stmtAtt->fetch(\PDO::FETCH_ASSOC);
            $attTotal = (int)($att['total'] ?? 0);
            $attPresent = (int)($att['present'] ?? 0);
            $attRate = $attTotal > 0 ? round(($attPresent / $attTotal) * 100, 2) : 0.00;

            $percentage = $totalMax > 0 ? round(($totalObtained / $totalMax) * 100, 2) : 0.0;
            $overallGrade = $resolveGrade($percentage);

            $classRank = $computeRank($cohortScores, $studentId);
            $sectionRank = $computeRank($sectionScores[$ex['class_id']] ?? [], $studentId);

            $classSize = count($cohortScores);
            $sectionSize = count($sectionScores[$ex['class_id']] ?? []);

            $reportCards[] = [
                'exam_id' => $examId,
                'exam_name' => $ex['exam_name'],
                'student_id' => $studentId,
                'student_name' => $student['name'],
                'roll_no' => $student['roll_no'],
                'admission_no' => $student['sr_no'] ?? $student['admission_no'] ?? '',
                'father_name' => $student['father_name'] ?? '',
                'mother_name' => $student['mother_name'] ?? '',
                'dob' => $student['dob'] ?? '',
                'class_name' => $this->formatShortClassName($ex['class_name'] ?: ''),
                'class_section' => $ex['class_section'],
                'academic_year_name' => $ex['academic_year_name'],
                'school_name' => $school['name'] ?? 'Academic Portal',
                'school_address' => $schoolAddress,
                'school_logo' => $schoolLogoUrl,
                'class_teacher_signature' => $sigData['class_teacher_signature'],
                'principal_signature' => $sigData['principal_signature'],
                'class_teacher_signature_path' => $sigData['class_teacher_signature_path'],
                'principal_signature_path' => $sigData['principal_signature_path'],
                'report_card_remark' => $resolveTeacherRemark($percentage),
                'teacher_remark' => $resolveTeacherRemark($percentage),
                'template_code' => $tplCode,
                'subjects' => $subjectMarks,
                'total_max' => $totalMax,
                'total_obtained' => $totalObtained,
                'percentage' => $percentage,
                'grade' => $overallGrade,
                'result' => $allPassed && $anyData ? 'PASS' : 'FAIL',
                'class_rank' => "{$classRank} of {$classSize}",
                'section_rank' => "{$sectionRank} of {$sectionSize}",
                'attendance' => [
                    'working_days' => $attTotal,
                    'present_days' => $attPresent,
                    'attendance_rate' => $attRate
                ],
                'status' => 'Published'
            ];
        }

        return $reportCards;
    }

    private function compileFinalAcademicReportCard(
        array $user,
        array $student,
        array $school,
        string $schoolAddress,
        ?string $schoolLogoUrl,
        string $tplCode,
        array $publishedExams,
        array $gradeScales,
        callable $resolveGrade,
        array $annualExam
    ): array {
        $studentId = (int)$student['id'];
        $classId = (int)$student['class_id'];
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
        $reqBaseUrl = $host !== '' ? "{$scheme}://{$host}" : '';
        $sigAcademicYearId = (int)($annualExam['academic_year_id'] ?? $student['academic_year_id'] ?? 0);
        $sigData = SignatureHelper::resolveReportCardSignatures($pdo, $schoolId, $classId, $reqBaseUrl, $sigAcademicYearId);

        // 1. Collect published exam names & IDs for this academic year
        $sessionExams = [];
        $publishedExamIds = [];
        foreach ($publishedExams as $pe) {
            $eName = $pe['exam_name'];
            if (!in_array($eName, $sessionExams)) {
                $sessionExams[] = $eName;
            }
            $publishedExamIds[] = (int)$pe['id'];
        }

        if (empty($publishedExamIds)) {
            $publishedExamIds[] = (int)$annualExam['id'];
        }
        $inExamIds = implode(',', $publishedExamIds);

        // Fetch papers for these exams in student's class
        $stmtPapers = $pdo->prepare("
            SELECT ep.*, s.name AS subject_name, e.name AS exam_name
            FROM examination_papers ep
            JOIN subjects s ON ep.subject_id = s.id
            JOIN examinations e ON ep.exam_id = e.id
            WHERE ep.exam_id IN ({$inExamIds}) AND ep.class_id = :cid
            ORDER BY ep.exam_date ASC, s.id ASC
        ");
        $stmtPapers->execute([':cid' => $classId]);
        $allPapers = $stmtPapers->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        // Fetch marks for this student across these exams
        $stmtMarks = $pdo->prepare("
            SELECT * FROM examination_marks 
            WHERE exam_id IN ({$inExamIds}) AND student_id = :sid
        ");
        $stmtMarks->execute([':sid' => $studentId]);
        $allMarks = $stmtMarks->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $marksByPaperId = [];
        foreach ($allMarks as $m) {
            $marksByPaperId[(int)$m['paper_id']] = $m;
        }

        // Group scores by subject_name -> exam_name
        $subjectScoresMap = [];
        foreach ($allPapers as $p) {
            $subjName = $p['subject_name'];
            $exName = $p['exam_name'];
            $pid = (int)$p['id'];
            $m = $marksByPaperId[$pid] ?? null;

            $maxM = (float)$p['max_marks'];
            $passM = (float)$p['passing_marks'];
            $obt = null;
            $isAbsent = false;

            if ($m) {
                $isAbsent = ((int)$m['is_absent'] === 1);
                if (!$isAbsent && $m['marks_obtained'] !== null) {
                    $obt = (float)$m['marks_obtained'];
                }
            }

            if (!isset($subjectScoresMap[$subjName])) {
                $subjectScoresMap[$subjName] = [];
            }
            $subjectScoresMap[$subjName][$exName] = [
                'max_marks' => $maxM,
                'passing_marks' => $passM,
                'marks_obtained' => $isAbsent ? 'ABSENT' : ($obt !== null ? $obt : '—'),
                'raw_obtained' => $isAbsent ? 0.0 : ($obt !== null ? $obt : 0.0),
                'is_absent' => $isAbsent,
                'has_score' => ($obt !== null && !$isAbsent)
            ];
        }

        $finalSubjects = [];
        $grandSessionMax = 0.0;
        $grandSessionObtained = 0.0;
        $allPassed = true;

        foreach ($subjectScoresMap as $subjName => $examScores) {
            $subGrandMax = 0.0;
            $subGrandObt = 0.0;

            foreach ($sessionExams as $exName) {
                $sc = $examScores[$exName] ?? null;
                if ($sc) {
                    $subGrandMax += (float)$sc['max_marks'];
                    if ($sc['has_score']) {
                        $subGrandObt += (float)$sc['raw_obtained'];
                    }
                }
            }

            $subPct = $subGrandMax > 0 ? ($subGrandObt / $subGrandMax) * 100 : 0.0;
            $subGrade = $resolveGrade($subPct);
            $subPassed = $subGrandMax > 0 ? ($subGrandObt >= ($subGrandMax * 0.33)) : true;
            if (!$subPassed) {
                $allPassed = false;
            }

            $grandSessionMax += $subGrandMax;
            $grandSessionObtained += $subGrandObt;

            $finalSubjects[] = [
                'subject_name' => $subjName,
                'exam_scores' => $examScores,
                'grand_total_max' => $subGrandMax,
                'grand_total_obtained' => $subGrandObt,
                'max_marks' => $subGrandMax,
                'marks_obtained' => $subGrandObt,
                'passing_marks' => round($subGrandMax * 0.33, 2),
                'grade' => $subGrade,
                'result' => $subPassed ? 'PASS' : 'FAIL'
            ];
        }

        $overallPct = $grandSessionMax > 0 ? round(($grandSessionObtained / $grandSessionMax) * 100, 2) : 0.0;
        $overallGrade = $resolveGrade($overallPct);

        $examTotalsMap = [];
        foreach ($sessionExams as $exName) {
            $exMax = 0.0;
            $exObt = 0.0;
            foreach ($subjectScoresMap as $subjScores) {
                $sc = $subjScores[$exName] ?? null;
                if ($sc) {
                    $exMax += (float)$sc['max_marks'];
                    if ($sc['has_score']) {
                        $exObt += (float)$sc['raw_obtained'];
                    }
                }
            }
            $examTotalsMap[$exName] = [
                'max_marks' => $exMax,
                'marks_obtained' => $exObt
            ];
        }

        // Fetch Attendance
        $stmtAY = $pdo->prepare("SELECT * FROM academic_years WHERE id = :id LIMIT 1");
        $stmtAY->execute([':id' => $annualExam['academic_year_id']]);
        $ayDetail = $stmtAY->fetch(\PDO::FETCH_ASSOC);
        $startD = $ayDetail ? $ayDetail['start_date'] : '2020-01-01';
        $endD = $ayDetail ? $ayDetail['end_date'] : '2030-12-31';

        $stmtAtt = $pdo->prepare("
            SELECT 
                COUNT(*) AS total,
                SUM(CASE WHEN LOWER(status) IN ('present', 'late') THEN 1 ELSE 0 END) AS present
            FROM attendance
            WHERE student_id = :sid AND date BETWEEN :start_d AND :end_d
        ");
        $stmtAtt->execute([
            ':sid' => $studentId,
            ':start_d' => $startD,
            ':end_d' => $endD
        ]);
        $att = $stmtAtt->fetch(\PDO::FETCH_ASSOC);
        $attTotal = (int)($att['total'] ?? 0);
        $attPresent = (int)($att['present'] ?? 0);
        $attRate = $attTotal > 0 ? round(($attPresent / $attTotal) * 100, 2) : 0.00;

        $teacherRemark = '';
        $schoolRemarkSetting = trim((string)($school['report_card_remark'] ?? ''));
        if ($schoolRemarkSetting !== '') {
            foreach ($gradeScales as $gs) {
                $min = (float)($gs['min_percentage'] ?? $gs['min_percent'] ?? 0);
                $max = (float)($gs['max_percentage'] ?? $gs['max_percent'] ?? 100);
                $effectiveMax = $max < 100 ? $max + 0.999 : $max;
                if ($overallPct >= $min && $overallPct <= $effectiveMax) {
                    if (!empty($gs['remark']) && trim($gs['remark']) !== '') {
                        $teacherRemark = trim($gs['remark']);
                        break;
                    }
                }
            }
            if ($teacherRemark === '') {
                if (strtoupper($schoolRemarkSetting) !== 'DYNAMIC') {
                    $teacherRemark = $schoolRemarkSetting;
                } else {
                    if ($overallPct >= 75) $teacherRemark = 'It was excellent performance by you really appreciable work you have done.';
                    else if ($overallPct >= 60) $teacherRemark = 'Good performance in examinations, keep working hard to excel further.';
                    else if ($overallPct >= 40) $teacherRemark = 'Average performance, needs to pay more attention and practice in studies.';
                    else $teacherRemark = 'Poor performance, requires immediate attention and improvement.';
                }
            }
        }

        return [
            'is_final_session_report' => true,
            'badge_title' => 'FINAL ACADEMIC REPORT CARD',
            'exam_id' => (int)$annualExam['id'],
            'exam_name' => 'FINAL ACADEMIC REPORT CARD',
            'original_exam_name' => $annualExam['exam_name'],
            'student_id' => $studentId,
            'student_name' => $student['name'],
            'roll_no' => $student['roll_no'],
            'admission_no' => $student['sr_no'] ?? $student['admission_no'] ?? '',
            'father_name' => $student['father_name'] ?? '',
            'mother_name' => $student['mother_name'] ?? '',
            'dob' => $student['dob'] ?? '',
            'class_name' => $annualExam['class_name'],
            'class_section' => $annualExam['class_section'],
            'academic_year_name' => $annualExam['academic_year_name'],
            'school_name' => $school['name'] ?? 'Academic Portal',
            'school_address' => $schoolAddress,
            'school_logo' => $schoolLogoUrl,
            'class_teacher_signature' => $sigData['class_teacher_signature'],
            'principal_signature' => $sigData['principal_signature'],
            'class_teacher_signature_path' => $sigData['class_teacher_signature_path'],
            'principal_signature_path' => $sigData['principal_signature_path'],
            'report_card_remark' => $teacherRemark,
            'teacher_remark' => $teacherRemark,
            'template_code' => $tplCode,
            'session_exams' => $sessionExams,
            'subjects' => $finalSubjects,
            'exam_totals' => $examTotalsMap,
            'total_max' => $grandSessionMax,
            'total_obtained' => $grandSessionObtained,
            'percentage' => $overallPct,
            'grade' => $overallGrade,
            'result' => $allPassed ? 'PASS' : 'FAIL',
            'class_rank' => "1 of 1",
            'section_rank' => "1 of 1",
            'attendance' => [
                'working_days' => $attTotal,
                'present_days' => $attPresent,
                'attendance_rate' => $attRate
            ],
            'status' => 'Published'
        ];
    }

    public function getFeesCard(array $user): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int)$student['id'];
        $classId = (int)$student['class_id'];
        $schoolId = (int)($user['school_id'] ?? 0);
        $academicYearId = (int)($student['academic_year_id'] ?? 0);
        
        $pdo = $this->repo->getPdo();

        if ($academicYearId > 0) {
            $this->syncTransportFees($schoolId, $academicYearId, $pdo);
        }

        // 1. Fetch class fee config
        if ($academicYearId > 0) {
            $stmtCfg = $pdo->prepare("SELECT * FROM class_fee_configurations WHERE school_id = :sid AND class_id = :cid AND academic_year_id = :ayid LIMIT 1");
            $stmtCfg->execute([':sid' => $schoolId, ':cid' => $classId, ':ayid' => $academicYearId]);
        } else {
            $stmtCfg = $pdo->prepare("SELECT * FROM class_fee_configurations WHERE school_id = :sid AND class_id = :cid LIMIT 1");
            $stmtCfg->execute([':sid' => $schoolId, ':cid' => $classId]);
        }
        $config = $stmtCfg->fetch();
        if (!$config && $classId) {
            if ($academicYearId > 0) {
                $stmtFallback = $pdo->prepare("
                    SELECT cfg.* 
                    FROM class_fee_configurations cfg
                    JOIN classes c1 ON cfg.class_id = c1.id
                    JOIN classes c2 ON c1.name COLLATE utf8mb4_unicode_ci = c2.name COLLATE utf8mb4_unicode_ci AND c1.school_id = c2.school_id
                    WHERE cfg.school_id = :sid AND c2.id = :cid AND cfg.academic_year_id = :ayid
                    LIMIT 1
                ");
                $stmtFallback->execute([':sid' => $schoolId, ':cid' => $classId, ':ayid' => $academicYearId]);
            } else {
                $stmtFallback = $pdo->prepare("
                    SELECT cfg.* 
                    FROM class_fee_configurations cfg
                    JOIN classes c1 ON cfg.class_id = c1.id
                    JOIN classes c2 ON c1.name COLLATE utf8mb4_unicode_ci = c2.name COLLATE utf8mb4_unicode_ci AND c1.school_id = c2.school_id
                    WHERE cfg.school_id = :sid AND c2.id = :cid
                    LIMIT 1
                ");
                $stmtFallback->execute([':sid' => $schoolId, ':cid' => $classId]);
            }
            $config = $stmtFallback->fetch();
        }
        $monthlyFeesAmountMap = [];
        if ($config) {
            $monthlyFeesAmountMap = is_string($config['monthly_fees']) ? json_decode($config['monthly_fees'], true) : $config['monthly_fees'];
        }

        // 2. Fetch fee structures to find any fallback monthly fee
        $fallbackAmount = 0.0;
        $stmtFeeStruct = $pdo->prepare("SELECT amount FROM fee_structures WHERE school_id = :sid AND (class_id = :cid OR class_id IS NULL) AND frequency = 'Monthly' LIMIT 1");
        $stmtFeeStruct->execute([':sid' => $schoolId, ':cid' => $classId]);
        $fallbackAmount = (float)($stmtFeeStruct->fetchColumn() ?: 0.0);

        // 3. Fetch paid records from fee_payments for current academic year
        if ($academicYearId > 0) {
            $stmtPay = $pdo->prepare("SELECT * FROM fee_payments WHERE school_id = :sid AND student_id = :stid AND (academic_year_id = :ayid OR academic_year_id IS NULL)");
            $stmtPay->execute([':sid' => $schoolId, ':stid' => $studentId, ':ayid' => $academicYearId]);
        } else {
            $stmtPay = $pdo->prepare("SELECT * FROM fee_payments WHERE school_id = :sid AND student_id = :stid");
            $stmtPay->execute([':sid' => $schoolId, ':stid' => $studentId]);
        }
        $payments = $stmtPay->fetchAll();
        $paidAmountByMonth = [];
        $discountAmountByMonth = [];
        $latestPaymentByMonth = [];
        $paymentsByMonth = [];
        foreach ($payments as $p) {
            $mName = $p['fee_month'];
            if ($mName) {
                $paidAmountByMonth[$mName] = ($paidAmountByMonth[$mName] ?? 0.0) + (float)($p['amount_paid'] ?? 0.0);
                $discountAmountByMonth[$mName] = ($discountAmountByMonth[$mName] ?? 0.0) + (float)($p['discount_amount'] ?? 0.0);
                if (!isset($latestPaymentByMonth[$mName]) || $p['id'] > $latestPaymentByMonth[$mName]['id']) {
                    $latestPaymentByMonth[$mName] = $p;
                }
                $paymentsByMonth[$mName][] = [
                    'id' => (int)$p['id'],
                    'receipt_no' => $p['receipt_no'],
                    'amount_paid' => (float)($p['amount_paid'] ?? 0.0),
                    'discount_amount' => (float)($p['discount_amount'] ?? 0.0),
                    'payment_date' => $p['payment_date'],
                    'status' => $p['status'] ?? 'PAID',
                ];
            }
        }

        // Generate months structure
        $allAcademicMonths = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
        $currentMonthName = date('F');
        $currentMonthIdx = array_search($currentMonthName, $allAcademicMonths, true);
        if ($currentMonthIdx === false) {
            $currentMonthIdx = 11;
        }

        $monthlyFees = [];
        $monthlyDue = 0.0;
        foreach ($allAcademicMonths as $month) {
            $monthAmount = isset($monthlyFeesAmountMap[$month]) ? (float)$monthlyFeesAmountMap[$month] : $fallbackAmount;
            $monthIdx = array_search($month, $allAcademicMonths, true);
            $isFuture = $monthIdx > $currentMonthIdx;

            $paidSoFar = $paidAmountByMonth[$month] ?? 0.0;
            $discountSoFar = $discountAmountByMonth[$month] ?? 0.0;
            $totalSettled = $paidSoFar + $discountSoFar;
            $remaining = max(0.0, $monthAmount - $totalSettled);
            $latestP = $latestPaymentByMonth[$month] ?? null;

            $latestStatus = $latestP ? strtolower($latestP['status'] ?? '') : '';

            if ($totalSettled >= $monthAmount - 0.01 && $monthAmount > 0) {
                $statusStr = 'Paid';
            } elseif ($latestStatus === 'paid') {
                $statusStr = 'Paid';
            } elseif ($paidSoFar > 0 || $totalSettled > 0 || $latestStatus === 'partial') {
                $statusStr = 'Partially Paid';
            } else {
                $statusStr = 'Unpaid';
            }

            if (!$isFuture) {
                $monthlyDue += $remaining;
            }

            $mPayments = $paymentsByMonth[$month] ?? [];
            usort($mPayments, function($a, $b) {
                return $a['id'] <=> $b['id'];
            });

            $monthlyFees[] = [
                'id' => $latestP ? (int)$latestP['id'] : 0,
                'month' => $month,
                'amount' => (int)round($monthAmount),
                'paid_amount' => (int)round($paidSoFar),
                'discount_amount' => (int)round($discountSoFar),
                'remaining_amount' => (int)round($remaining),
                'payment_date' => $latestP ? $latestP['payment_date'] : null,
                'status' => $statusStr,
                'receipt_no' => $latestP ? $latestP['receipt_no'] : null,
                'payments' => $mPayments,
            ];
        }

        // 4. Fetch additional fee payments for current academic year (or Previous Year Dues)
        if ($academicYearId > 0) {
            $stmtAdd = $pdo->prepare("
                SELECT afp.*, aft.name AS fee_name, aft.due_date AS type_due_date
                FROM additional_fee_payments afp
                JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
                WHERE afp.school_id = :sid AND afp.student_id = :stid AND (aft.academic_year_id = :ayid OR aft.academic_year_id IS NULL OR aft.name = 'Previous Year Dues')
            ");
            $stmtAdd->execute([':sid' => $schoolId, ':stid' => $studentId, ':ayid' => $academicYearId]);
        } else {
            $stmtAdd = $pdo->prepare("
                SELECT afp.*, aft.name AS fee_name, aft.due_date AS type_due_date
                FROM additional_fee_payments afp
                JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
                WHERE afp.school_id = :sid AND afp.student_id = :stid
            ");
            $stmtAdd->execute([':sid' => $schoolId, ':stid' => $studentId]);
        }
        $additionalPayments = $stmtAdd->fetchAll();

        // Fetch payment history for additional fees
        $stmtHistory = $pdo->prepare("
            SELECT id, payment_id, amount_paid, discount_amount, receipt_no, payment_date, created_at
            FROM additional_fee_payment_history
            WHERE school_id = :sid AND student_id = :stid
            ORDER BY id ASC
        ");
        $stmtHistory->execute([':sid' => $schoolId, ':stid' => $studentId]);
        $historyRows = $stmtHistory->fetchAll(PDO::FETCH_ASSOC);
        $historyByPaymentId = [];
        foreach ($historyRows as $h) {
            $historyByPaymentId[(int)$h['payment_id']][] = [
                'id' => (int)$h['id'],
                'receipt_no' => $h['receipt_no'],
                'amount_paid' => (float)$h['amount_paid'],
                'discount_amount' => (float)($h['discount_amount'] ?? 0.0),
                'payment_date' => $h['payment_date'],
            ];
        }

        $additionalFees = [];
        $additionalDue = 0.0;
        foreach ($additionalPayments as $row) {
            $totalAmt = (float)$row['amount'];
            $paidAmt = isset($row['amount_paid']) ? (float)$row['amount_paid'] : (strtolower($row['status']) === 'paid' ? $totalAmt : 0.0);
            $discAmt = (float)($row['discount_amount'] ?? 0.0);
            $settledAmt = $paidAmt + $discAmt;
            $remAmt = max(0.0, $totalAmt - $settledAmt);

            $rawStatus = strtolower($row['status']);
            if ($rawStatus === 'paid' || $settledAmt >= $totalAmt - 0.01) {
                $statusStr = 'Paid';
            } elseif ($settledAmt > 0 || $rawStatus === 'partial') {
                $statusStr = 'Partially Paid';
            } else {
                $statusStr = 'Pending';
            }

            $dueDate = $row['type_due_date'];
            if ($row['fee_name'] === 'Transport Fees' && !empty($row['fee_month'])) {
                try {
                    $dt = new \DateTime("last day of " . $row['fee_month']);
                    $dueDate = $dt->format('Y-m-d');
                } catch (\Exception $e) {
                    $dueDate = null;
                }
            }

            $pId = (int)$row['id'];
            $hist = $historyByPaymentId[$pId] ?? [];
            if (empty($hist) && !empty($row['receipt_no'])) {
                $hist = [
                    [
                        'id' => $pId,
                        'receipt_no' => $row['receipt_no'],
                        'amount_paid' => (float)$paidAmt,
                        'discount_amount' => (float)$discAmt,
                        'payment_date' => $row['payment_date'],
                    ]
                ];
            }

            $additionalFees[] = [
                'id' => $pId,
                'description' => strtoupper($row['fee_name'] === 'Transport Fees' ? 'Transport Fee' : $row['fee_name']),
                'custom_description' => $row['description'] ?? '',
                'amount' => (int)round($totalAmt),
                'paid_amount' => (int)round($paidAmt),
                'discount_amount' => (int)round($discAmt),
                'remaining_amount' => (int)round($remAmt),
                'payment_date' => $row['payment_date'],
                'due_date' => $dueDate,
                'status' => $statusStr,
                'receipt_no' => $row['receipt_no'],
                'payments' => $hist,
            ];
            $additionalDue += $remAmt;
        }

        $totalOutstanding = $monthlyDue + $additionalDue;

        return [
            'total_outstanding' => (int)round($totalOutstanding),
            'monthly_due' => (int)round($monthlyDue),
            'additional_due' => (int)round($additionalDue),
            'monthly_fees' => $monthlyFees,
            'additional_fees' => $additionalFees
        ];
    }

    public function getFeeReceipt(array $user, int $paymentId, bool $isAdditional, ?string $receiptNo = null): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int)$student['id'];
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
        $reqBaseUrl = $host !== '' ? "{$scheme}://{$host}" : '';
        $receiptClassId = (int)($student['class_id'] ?? 0);
        $receiptAyId = (int)($student['academic_year_id'] ?? 0);
        $sigData = SignatureHelper::resolveReportCardSignatures($pdo, $schoolId, $receiptClassId, $reqBaseUrl, $receiptAyId);

        if ($isAdditional) {
            $targetReceiptNo = !empty($receiptNo) ? trim($receiptNo) : null;
            if (empty($targetReceiptNo) && $paymentId > 0) {
                // Check if paymentId corresponds directly to a history record ID
                $stmtHistCheck = $pdo->prepare("SELECT receipt_no FROM additional_fee_payment_history WHERE id = :hid AND student_id = :stid AND school_id = :sid LIMIT 1");
                $stmtHistCheck->execute([':hid' => $paymentId, ':stid' => $studentId, ':sid' => $schoolId]);
                $foundRno = $stmtHistCheck->fetchColumn();
                if (!empty($foundRno)) {
                    $targetReceiptNo = trim($foundRno);
                }
            }

            if (empty($targetReceiptNo)) {
                // Locate target payment or history record
                $stmtTarget = $pdo->prepare("
                    SELECT 
                        afp.id AS payment_id,
                        afph.id AS history_id,
                        COALESCE(afph.receipt_no, afp.receipt_no) AS receipt_no
                    FROM additional_fee_payments afp
                    LEFT JOIN additional_fee_payment_history afph ON afph.payment_id = afp.id
                    WHERE (afp.id = :pid OR afph.id = :hid OR afp.receipt_no = :rno OR afph.receipt_no = :rno2)
                      AND afp.student_id = :student_id
                      AND afp.school_id = :sid
                    ORDER BY afph.id DESC
                    LIMIT 1
                ");
                $stmtTarget->execute([
                    ':pid' => $paymentId,
                    ':hid' => $paymentId,
                    ':rno' => (string)$paymentId,
                    ':rno2' => (string)$paymentId,
                    ':student_id' => $studentId,
                    ':sid' => $schoolId
                ]);
                $targetRec = $stmtTarget->fetch(PDO::FETCH_ASSOC);
                if (!$targetRec) {
                    throw new NotFoundException('Additional fee payment record not found');
                }
                $targetReceiptNo = !empty($targetRec['receipt_no']) ? trim($targetRec['receipt_no']) : null;
            }

            if (!empty($targetReceiptNo)) {
                $stmt = $pdo->prepare("
                    SELECT 
                        afph.id AS history_id,
                        afp.id,
                        COALESCE(afph.receipt_no, afp.receipt_no) AS receipt_no,
                        COALESCE(afph.amount_paid, afp.amount_paid, afp.amount) AS tx_amount_paid,
                        COALESCE(afph.discount_amount, afp.discount_amount, 0.00) AS tx_discount_amount,
                        afp.amount AS gross_amount,
                        COALESCE(afph.payment_method, afp.payment_method) AS payment_method,
                        COALESCE(afph.collected_by, afp.collected_by) AS collected_by,
                        COALESCE(afph.payment_date, afp.payment_date) AS payment_date,
                        s.first_name, s.last_name, s.roll_no, s.sr_no, c.name AS class_name, c.section, sch.name AS school_name, sch.logo_path, aft.name AS fee_name, ay.name AS academic_year_name,
                        afp.status
                    FROM additional_fee_payments afp
                    JOIN students s ON afp.student_id = s.id
                    LEFT JOIN classes c ON s.class_id = c.id
                    JOIN schools sch ON afp.school_id = sch.id
                    JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
                    LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                    LEFT JOIN additional_fee_payment_history afph ON (afph.payment_id = afp.id AND afph.receipt_no = :rno_h)
                    WHERE (afph.receipt_no = :rno_1 OR afp.receipt_no = :rno_2) 
                      AND afp.student_id = :student_id 
                      AND afp.school_id = :sid
                    ORDER BY afp.id ASC
                ");
                $stmt->execute([
                    ':rno_h' => $targetReceiptNo,
                    ':rno_1' => $targetReceiptNo,
                    ':rno_2' => $targetReceiptNo,
                    ':student_id' => $studentId,
                    ':sid' => $schoolId
                ]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $stmt = $pdo->prepare("
                    SELECT 
                        afph.id AS history_id,
                        afp.id,
                        COALESCE(afph.receipt_no, afp.receipt_no) AS receipt_no,
                        COALESCE(afph.amount_paid, afp.amount_paid, afp.amount) AS tx_amount_paid,
                        COALESCE(afph.discount_amount, afp.discount_amount, 0.00) AS tx_discount_amount,
                        afp.amount AS gross_amount,
                        COALESCE(afph.payment_method, afp.payment_method) AS payment_method,
                        COALESCE(afph.collected_by, afp.collected_by) AS collected_by,
                        COALESCE(afph.payment_date, afp.payment_date) AS payment_date,
                        s.first_name, s.last_name, s.roll_no, s.sr_no, c.name AS class_name, c.section, sch.name AS school_name, sch.logo_path, aft.name AS fee_name, ay.name AS academic_year_name,
                        afp.status
                    FROM additional_fee_payments afp
                    LEFT JOIN additional_fee_payment_history afph ON afph.payment_id = afp.id
                    JOIN students s ON afp.student_id = s.id
                    LEFT JOIN classes c ON s.class_id = c.id
                    JOIN schools sch ON afp.school_id = sch.id
                    JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
                    LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                    WHERE afp.id = :id AND afp.student_id = :student_id AND afp.school_id = :sid
                    ORDER BY afph.id DESC
                    LIMIT 1
                ");
                $stmt->execute([':id' => $paymentId, ':student_id' => $studentId, ':sid' => $schoolId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if (empty($rows)) {
                throw new NotFoundException('Additional fee payment record not found');
            }

            $groupedRows = [];
            $seenPids = [];
            foreach ($rows as $r) {
                $pid = (int)$r['id'];
                if (!isset($seenPids[$pid])) {
                    $seenPids[$pid] = true;
                    $groupedRows[] = $r;
                }
            }

            $payment = $groupedRows[0];
            $feeNames = array_values(array_unique(array_filter(array_column($groupedRows, 'fee_name'))));
            $title = implode(', ', $feeNames);

            $billingItem = "Description: " . $title;
            $receiptNo = !empty($payment['receipt_no']) ? $payment['receipt_no'] : ("AFP-" . str_pad((string)$payment['id'], 5, '0', STR_PAD_LEFT));
            $monthTitle = $title;
            $payment['tx_amount_paid'] = array_sum(array_column($groupedRows, 'tx_amount_paid'));
            $payment['tx_discount_amount'] = array_sum(array_column($groupedRows, 'tx_discount_amount'));
        } else {
            $payment = null;
            if (!empty($receiptNo)) {
                $stmtRno = $pdo->prepare("
                    SELECT fp.*, s.first_name, s.last_name, s.roll_no, s.sr_no, c.name AS class_name, c.section, sch.name AS school_name, sch.logo_path, ay.name AS academic_year_name, s.class_id
                    FROM fee_payments fp
                    JOIN students s ON fp.student_id = s.id
                    LEFT JOIN classes c ON s.class_id = c.id
                    JOIN schools sch ON fp.school_id = sch.id
                    LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                    WHERE fp.receipt_no = :rno AND fp.student_id = :student_id AND fp.school_id = :sid
                    LIMIT 1
                ");
                $stmtRno->execute([':rno' => $receiptNo, ':student_id' => $studentId, ':sid' => $schoolId]);
                $payment = $stmtRno->fetch(PDO::FETCH_ASSOC);
            }

            if (!$payment) {
                $stmt = $pdo->prepare("
                    SELECT fp.*, s.first_name, s.last_name, s.roll_no, s.sr_no, c.name AS class_name, c.section, sch.name AS school_name, sch.logo_path, ay.name AS academic_year_name, s.class_id
                    FROM fee_payments fp
                    JOIN students s ON fp.student_id = s.id
                    LEFT JOIN classes c ON s.class_id = c.id
                    JOIN schools sch ON fp.school_id = sch.id
                    LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                    WHERE fp.id = :id AND fp.student_id = :student_id AND fp.school_id = :sid
                    LIMIT 1
                ");
                $stmt->execute([':id' => $paymentId, ':student_id' => $studentId, ':sid' => $schoolId]);
                $payment = $stmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$payment) {
                throw new NotFoundException('Fee payment record not found');
            }
            $billingItem = "Billing Month: " . $payment['fee_month'];
            $receiptNo = $payment['receipt_no'];
            $monthTitle = $payment['fee_month'];
        }

        // Format payment date
        $months = [
            '01' => 'Jan', '02' => 'Feb', '03' => 'Mar', '04' => 'Apr',
            '05' => 'May', '06' => 'Jun', '07' => 'Jul', '08' => 'Aug',
            '09' => 'Sep', '10' => 'Oct', '11' => 'Nov', '12' => 'Dec'
        ];
        $paymentDateFormatted = '—';
        if (!empty($payment['payment_date'])) {
            $parts = explode('-', $payment['payment_date']);
            if (count($parts) === 3) {
                $mWord = $months[$parts[1]] ?? '';
                $paymentDateFormatted = "{$parts[2]} {$mWord} {$parts[0]}";
            }
        }

        $studentName = trim($payment['first_name'] . ' ' . ($payment['last_name'] !== '.' ? $payment['last_name'] : ''));
        $classDisplay = $payment['class_name'] . (!empty($payment['section']) ? ' - ' . $payment['section'] : '');

        $paymentMethod = !empty($payment['payment_method']) ? $payment['payment_method'] : 'Cash';
        $m = strtolower($paymentMethod);
        if ($m === 'cash') {
            $paymentMode = 'Cash';
        } elseif ($m === 'cheque') {
            $paymentMode = 'Cheque';
        } else {
            $paymentMode = 'Online';
        }

        $rollNo = $payment['roll_no'] ?? '—';
        $srNo = $payment['sr_no'] ?? '—';
        $rollSrDisplay = "{$rollNo} / {$srNo}";

        $rawAcademicYear = !empty($payment['academic_year_name']) ? $payment['academic_year_name'] : '2026-2027';
        $academicYear = str_replace(['–', '—'], '-', $rawAcademicYear);

        $feeMonthDisplay = '';
        $totalDiscountAmount = 0.0;
        $totalRemainingDue = 0.0;
        $isPartial = false;

        if (!$isAdditional) {
            $stmtGrp = $pdo->prepare("SELECT id, fee_month, amount_paid, COALESCE(discount_amount, 0) AS discount_amount, status FROM fee_payments WHERE receipt_no = :receipt_no AND school_id = :sid");
            $stmtGrp->execute([':receipt_no' => $receiptNo, ':sid' => $schoolId]);
            $groupPayments = $stmtGrp->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Fetch class fee configuration to know the full monthly fee
            $classFeeConfig = null;
            $targetClassId = (int)($payment['class_id'] ?? 0);
            $targetAyId = (int)($payment['academic_year_id'] ?? 0);
            if ($targetClassId > 0 && $targetAyId > 0) {
                $stmtCfg = $pdo->prepare("
                    SELECT monthly_fees FROM class_fee_configurations 
                    WHERE school_id = :school_id AND class_id = :class_id AND academic_year_id = :academic_year_id
                    LIMIT 1
                ");
                $stmtCfg->execute([
                    ':school_id' => $schoolId,
                    ':class_id' => $targetClassId,
                    ':academic_year_id' => $targetAyId
                ]);
                $cfgRow = $stmtCfg->fetch(PDO::FETCH_ASSOC);
                if ($cfgRow && !empty($cfgRow['monthly_fees'])) {
                    $classFeeConfig = is_string($cfgRow['monthly_fees']) ? json_decode($cfgRow['monthly_fees'], true) : $cfgRow['monthly_fees'];
                }
            }
            if (!$classFeeConfig && $targetClassId > 0 && $targetAyId > 0) {
                $stmtSameClassCfg = $pdo->prepare("
                    SELECT cfg.monthly_fees
                    FROM class_fee_configurations cfg
                    JOIN classes c1 ON cfg.class_id = c1.id
                    JOIN classes c2 ON c1.name COLLATE utf8mb4_unicode_ci = c2.name COLLATE utf8mb4_unicode_ci AND c1.school_id = c2.school_id
                    WHERE cfg.school_id = :school_id AND c2.id = :class_id AND cfg.academic_year_id = :academic_year_id
                    LIMIT 1
                ");
                $stmtSameClassCfg->execute([
                    ':school_id' => $schoolId,
                    ':class_id' => $targetClassId,
                    ':academic_year_id' => $targetAyId
                ]);
                $sameClassRow = $stmtSameClassCfg->fetch(PDO::FETCH_ASSOC);
                if ($sameClassRow && !empty($sameClassRow['monthly_fees'])) {
                    $classFeeConfig = is_string($sameClassRow['monthly_fees']) ? json_decode($sameClassRow['monthly_fees'], true) : $sameClassRow['monthly_fees'];
                }
            }

            $academicMonths = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
            if (!empty($groupPayments)) {
                usort($groupPayments, function($a, $b) use ($academicMonths) {
                    $idxA = array_search(trim($a['fee_month']), $academicMonths);
                    $idxB = array_search(trim($b['fee_month']), $academicMonths);
                    if ($idxA === false) $idxA = 99;
                    if ($idxB === false) $idxB = 99;
                    return $idxA - $idxB;
                });
                
                $monthsList = array_values(array_filter(array_column($groupPayments, 'fee_month')));
                if (empty($monthsList)) {
                    $monthsList = [!empty($payment['fee_month']) ? $payment['fee_month'] : 'April'];
                }

                $indices = [];
                foreach ($monthsList as $m) {
                    $idx = array_search(trim($m), $academicMonths);
                    if ($idx !== false) {
                        $indices[] = $idx;
                    }
                }
                $isConsecutive = false;
                if (count($indices) > 1 && count($indices) === count($monthsList)) {
                    $isConsecutive = true;
                    for ($i = 1; $i < count($indices); $i++) {
                        if ($indices[$i] !== $indices[$i - 1] + 1) {
                            $isConsecutive = false;
                            break;
                        }
                    }
                }
                if ($isConsecutive && count($monthsList) > 1) {
                    $feeMonthDisplay = reset($monthsList) . " To " . end($monthsList);
                } else {
                    $feeMonthDisplay = implode(', ', $monthsList);
                }
                $billingItemLabel = count($monthsList) > 1 ? "Billing Months: " : "Billing Month: ";
            } else {
                $feeMonthDisplay = !empty($payment['fee_month']) ? $payment['fee_month'] : 'April';
                $billingItemLabel = "Billing Month: ";
            }

            $itemsForCalc = !empty($groupPayments) ? $groupPayments : [$payment];
            $totalAmountPaid = 0.0;
            $totalDiscountAmount = 0.0;
            $totalPayableAmount = 0.0;
            $totalRemainingDue = 0.0;

            foreach ($itemsForCalc as $gp) {
                $m = $gp['fee_month'] ?? 'April';
                $pPaid = (float)($gp['amount_paid'] ?? 0.0);
                $pDisc = (float)($gp['discount_amount'] ?? 0.0);
                $gpId = (int)($gp['id'] ?? 0);

                $totalAmountPaid += $pPaid;
                $totalDiscountAmount += $pDisc;

                if (strcasecmp($gp['status'] ?? '', 'Partial') === 0) {
                    $isPartial = true;
                }

                $mConfigured = isset($classFeeConfig[$m]) ? (float)$classFeeConfig[$m] : ($pPaid + $pDisc);

                // Cumulative prior payments before this receipt
                $priorPaid = 0.0;
                if ($gpId > 0) {
                    $stmtPrior = $pdo->prepare("
                        SELECT COALESCE(SUM(amount_paid + discount_amount), 0)
                        FROM fee_payments
                        WHERE student_id = :student_id 
                          AND school_id = :school_id 
                          AND fee_month = :month 
                          AND (academic_year_id = :ayid OR academic_year_id IS NULL)
                          AND id < :curr_id
                    ");
                    $stmtPrior->execute([
                        ':student_id' => $payment['student_id'],
                        ':school_id' => $schoolId,
                        ':month' => $m,
                        ':ayid' => $payment['academic_year_id'],
                        ':curr_id' => $gpId
                    ]);
                    $priorPaid = (float)$stmtPrior->fetchColumn();
                }

                $mPayableBefore = max(0.0, $mConfigured - $priorPaid);
                $mRemainingAfter = max(0.0, round($mConfigured - ($priorPaid + $pPaid + $pDisc), 2));

                $totalPayableAmount += $mPayableBefore;
                $totalRemainingDue += $mRemainingAfter;
            }

            if ($totalRemainingDue > 0.01) {
                $isPartial = true;
            }

            $amountPaidFormatted = "Rs " . number_format((float)$totalAmountPaid, 0);
        } else {
            $feeMonthDisplay = !empty($payment['fee_name']) ? $payment['fee_name'] : (!empty($payment['fee_month']) ? $payment['fee_month'] : 'Additional Fee');
            $totalAmountPaid = (float)($payment['tx_amount_paid'] ?? $payment['amount_paid'] ?? $payment['amount'] ?? 0.0);
            $totalDiscountAmount = (float)($payment['tx_discount_amount'] ?? $payment['discount_amount'] ?? 0.0);
            $totalGross = (float)($payment['gross_amount'] ?? $payment['amount'] ?? ($totalAmountPaid + $totalDiscountAmount));

            // Cumulative prior history payments
            $priorPaid = 0.0;
            if (!empty($payment['history_id'])) {
                $stmtPrior = $pdo->prepare("
                    SELECT COALESCE(SUM(amount_paid + discount_amount), 0)
                    FROM additional_fee_payment_history
                    WHERE payment_id = :pid AND id < :hid
                ");
                $stmtPrior->execute([':pid' => $payment['id'], ':hid' => $payment['history_id']]);
                $priorPaid = (float)$stmtPrior->fetchColumn();
            }

            $totalPayableAmount = max(0.0, $totalGross - $priorPaid);
            $totalRemainingDue = max(0.0, round($totalGross - ($priorPaid + $totalAmountPaid + $totalDiscountAmount), 2));

            if (strcasecmp($payment['status'] ?? '', 'Partial') === 0 || $totalRemainingDue > 0.01) {
                $isPartial = true;
            }

            $amountPaidFormatted = "Rs " . number_format((float)$totalAmountPaid, 0);
            $billingItemLabel = "Description: ";
        }

        $lines = [
            "FEE PAYMENT RECEIPT",
            "Logo Path: " . ($payment['logo_path'] ?? ''),
            "---",
            "Mode of Payment: " . $paymentMode,
            "Student Name: " . strtoupper($studentName),
            "Class & Section: " . $classDisplay,
            "Roll Number / SR No: " . $rollSrDisplay,
            "Ref No: " . $receiptNo,
            "Academic Year: " . $academicYear,
            "Payment Date: " . $paymentDateFormatted,
            "---",
            $billingItemLabel . $feeMonthDisplay,
        ];

        if ($isPartial || $totalDiscountAmount > 0) {
            $lines[] = "Payable Amount: Rs " . number_format($totalPayableAmount, 0);
        }

        if ($totalDiscountAmount > 0) {
            $lines[] = "Discount: Rs " . number_format($totalDiscountAmount, 0);
        }

        if ($isPartial && $totalRemainingDue > 0) {
            $lines[] = "Remaining Due: Rs " . number_format($totalRemainingDue, 0);
        }

        $lines[] = "Total Amount: " . $amountPaidFormatted;
        $lines[] = "---";
        $lines[] = $isPartial ? "Status: PARTIALLY PAID" : "Status: PAID";
        $lines[] = "---";
        $lines[] = "This is an automated system generated receipt. Thank you for your payment.";

        $pdf = new \App\Shared\Pdf\SimplePdf();
        $pdfData = $pdf->render(strtoupper($payment['school_name']), $lines);
        $filename = str_replace(' ', '_', $monthTitle) . "_Fee_Receipt.pdf";

        return [
            'data' => $pdfData,
            'filename' => $filename
        ];
    }

    private function ensureNotificationIsolationSchema(PDO $pdo): void
    {
        if ($this->notificationIsolationSchemaEnsured) {
            return;
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS notification_student_states (
                id INT AUTO_INCREMENT PRIMARY KEY,
                notification_id INT NOT NULL,
                student_id INT NOT NULL,
                is_read TINYINT(1) NOT NULL DEFAULT 0,
                is_deleted TINYINT(1) NOT NULL DEFAULT 0,
                read_at TIMESTAMP NULL DEFAULT NULL,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_notif_student (notification_id, student_id),
                KEY idx_student_id (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $this->notificationIsolationSchemaEnsured = true;
    }

    private function getLinkedStudentsContext(PDO $pdo, array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $contacts = $this->resolveUserContacts($pdo, $user);
        $userPhone = $contacts['phone'];
        $userPhone10 = $contacts['phone10'];
        $userEmail = $contacts['email'];

        $conds = [];
        $params = [':school_id' => $schoolId];

        if ($userPhone !== '') {
            $conds[] = "((s.student_mobile = :p1 AND s.student_mobile IS NOT NULL AND s.student_mobile != '') OR (s.parent_phone = :p2 AND s.parent_phone IS NOT NULL AND s.parent_phone != '') OR (s.father_phone = :p3 AND s.father_phone IS NOT NULL AND s.father_phone != '') OR (s.mother_phone = :p4 AND s.mother_phone IS NOT NULL AND s.mother_phone != '') OR (s.guardian_phone = :p5 AND s.guardian_phone IS NOT NULL AND s.guardian_phone != ''))";
            $params[':p1'] = $userPhone;
            $params[':p2'] = $userPhone;
            $params[':p3'] = $userPhone;
            $params[':p4'] = $userPhone;
            $params[':p5'] = $userPhone;
            if (strlen($userPhone10) === 10) {
                $conds[] = "((s.student_mobile IS NOT NULL AND s.student_mobile != '' AND RIGHT(TRIM(s.student_mobile), 10) = :q1) OR (s.parent_phone IS NOT NULL AND s.parent_phone != '' AND RIGHT(TRIM(s.parent_phone), 10) = :q2) OR (s.father_phone IS NOT NULL AND s.father_phone != '' AND RIGHT(TRIM(s.father_phone), 10) = :q3) OR (s.mother_phone IS NOT NULL AND s.mother_phone != '' AND RIGHT(TRIM(s.mother_phone), 10) = :q4) OR (s.guardian_phone IS NOT NULL AND s.guardian_phone != '' AND RIGHT(TRIM(s.guardian_phone), 10) = :q5))";
                $params[':q1'] = $userPhone10;
                $params[':q2'] = $userPhone10;
                $params[':q3'] = $userPhone10;
                $params[':q4'] = $userPhone10;
                $params[':q5'] = $userPhone10;
            }
        }
        if ($userEmail !== '') {
            $conds[] = "(LOWER(COALESCE(s.email, '')) = LOWER(:em1) OR LOWER(COALESCE(s.student_email, '')) = LOWER(:em2))";
            $params[':em1'] = $userEmail;
            $params[':em2'] = $userEmail;
        }

        if (empty($conds)) {
            return ['students' => [], 'sibling_count' => 0];
        }

        $stmt = $pdo->prepare("
            SELECT s.id, s.admission_no, s.name
            FROM students s
            LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
            WHERE s.school_id = :school_id
              AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
              AND s.exit_date IS NULL
              AND (" . implode(' OR ', $conds) . ")
            ORDER BY (CASE WHEN ay.status = 'ACTIVE' THEN 2 WHEN ay.is_current = 1 THEN 1 ELSE 0 END) DESC, s.id DESC
        ");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $deduped = [];
        $seen = [];
        foreach ($rows as $row) {
            $adm = trim((string)($row['admission_no'] ?? ''));
            $nm = mb_strtolower(trim((string)($row['name'] ?? '')));
            $identity = $adm !== '' ? 'ADM_' . $adm : 'NAME_' . $nm;
            if (!isset($seen[$identity])) {
                $seen[$identity] = true;
                $deduped[] = $row;
            }
        }

        return [
            'students' => $deduped,
            'sibling_count' => count($deduped),
        ];
    }

    private function resolveNotificationStudentScope(PDO $pdo, array $user, array $params = [], array $body = []): array
    {
        $role = strtoupper((string)($user['role'] ?? ''));
        if ($role !== 'STUDENT' && $role !== 'PARENT') {
            return [
                'is_student_side' => false,
                'active_student_id' => null,
                'sibling_count' => 0,
            ];
        }

        $scopedUser = $user;
        $reqSid = $this->extractRequestedStudentId($user, $params, $body);
        if ($reqSid !== null) {
            $scopedUser['_requested_student_id'] = $reqSid;
        }

        $activeStudentId = null;
        try {
            $resolved = $this->resolveStudent($scopedUser);
            $activeStudentId = (int)$resolved['id'];
        } catch (\Throwable $e) {
            $activeStudentId = null;
        }

        $ctx = $this->getLinkedStudentsContext($pdo, $user);

        return [
            'is_student_side' => true,
            'active_student_id' => $activeStudentId,
            'sibling_count' => (int)$ctx['sibling_count'],
        ];
    }

    private function nonAnnouncementFilterSql(string $alias = 'dn'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        return "({$p}link != '/notice' OR {$p}link IS NULL) AND ({$p}event_key != 'ANNOUNCEMENT_PUBLISHED' OR {$p}event_key IS NULL) AND ({$p}category != 'ANNOUNCEMENT' OR {$p}category IS NULL)";
    }

    private function broadcastStudentScopeConditionSql(int $siblingCount, string $alias = 'dn'): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        if ($siblingCount > 1) {
            return "(
                {$p}student_id IS NULL AND (
                    ({$p}user_id IS NULL AND {$p}user_role = :role_b)
                    OR (
                        {$p}user_id = :uid_b AND (
                            {$p}event_key IN ('HOLIDAY_ANNOUNCED', 'EXAM_SCHEDULED', 'ACHIEVEMENTS_UNLOCKED')
                            OR {$p}title IN ('New School Holiday', 'Achievements Unlocked')
                        )
                    )
                )
            )";
        }

        return "(
            {$p}student_id IS NULL AND (
                {$p}user_id = :uid_b
                OR ({$p}user_id IS NULL AND {$p}user_role = :role_b)
            )
        )";
    }

    private function buildNotificationModuleCondition(
        string $module,
        string $eventKey = '',
        string $link = '',
        string $title = '',
        string $alias = 'dn'
    ): ?array {
        $p = $alias !== '' ? $alias . '.' : '';
        $module = strtolower(trim($module));

        $notAchievement = "(COALESCE({$p}category, '') != 'ACHIEVEMENT' AND ({$p}event_key IS NULL OR {$p}event_key NOT LIKE 'ACHIEVEMENT%') AND ({$p}link IS NULL OR {$p}link NOT LIKE '%achievement%'))";
        $notExam = "(COALESCE({$p}category, '') != 'EXAM' AND ({$p}event_key IS NULL OR {$p}event_key NOT LIKE '%EXAM%') AND ({$p}link IS NULL OR {$p}link NOT LIKE '%/exam%'))";
        $notHomework = "(COALESCE({$p}category, '') != 'HOMEWORK' AND ({$p}event_key IS NULL OR {$p}event_key NOT LIKE '%HOMEWORK%') AND ({$p}link IS NULL OR {$p}link NOT LIKE '%homework%'))";
        $notFees = "(COALESCE({$p}category, '') != 'FEES' AND ({$p}event_key IS NULL OR ({$p}event_key NOT LIKE 'FEE_%' AND {$p}event_key != 'SALARY_DISBURSED')) AND ({$p}link IS NULL OR {$p}link NOT LIKE '%/student/fees%'))";
        $notLeave = "(COALESCE({$p}category, '') NOT IN ('LEAVE', 'LEAVE_MANAGEMENT') AND ({$p}event_key IS NULL OR ({$p}event_key NOT LIKE '%LEAVE%' AND {$p}event_key != 'HOLIDAY_ANNOUNCED')) AND ({$p}link IS NULL OR {$p}link NOT LIKE '%leave%'))";
        $notAttendance = "(COALESCE({$p}category, '') != 'ATTENDANCE' AND ({$p}event_key IS NULL OR {$p}event_key != 'ATTENDANCE_MARKED_ABSENT') AND ({$p}link IS NULL OR {$p}link NOT LIKE '%attendance%'))";
        $notTimetable = "(COALESCE({$p}category, '') != 'TIMETABLE' AND ({$p}event_key IS NULL OR ({$p}event_key NOT LIKE '%TIMETABLE%' AND {$p}event_key != 'SUBSTITUTE_ASSIGNED')) AND ({$p}link IS NULL OR {$p}link NOT LIKE '%timetable%'))";

        if ($module === 'all' || $module === 'notifications') {
            return ['sql' => '1=1', 'params' => []];
        }
        if ($module === 'timetable') {
            return [
                'sql' => "({$p}event_key LIKE '%TIMETABLE%' OR {$p}event_key = 'SUBSTITUTE_ASSIGNED' OR {$p}category = 'TIMETABLE' OR ({$notExam} AND {$notAchievement} AND {$notHomework} AND {$notLeave} AND {$notAttendance} AND {$notFees} AND ({$p}link LIKE '%timetable%' OR LOWER(COALESCE({$p}title, '')) LIKE '%timetable%' OR LOWER(COALESCE({$p}title, '')) LIKE '%time table%')))",
                'params' => [],
            ];
        }
        if ($module === 'salary') {
            return [
                'sql' => "({$p}event_key = 'SALARY_DISBURSED' OR {$p}category IN ('Finance', 'SALARY') OR {$p}link LIKE '%salary%' OR LOWER(COALESCE({$p}title, '')) LIKE '%salary%')",
                'params' => [],
            ];
        }
        if ($module === 'exams' || $module === 'exam') {
            return [
                'sql' => "({$p}event_key LIKE '%EXAM%' OR {$p}category = 'EXAM' OR ({$notAchievement} AND {$notTimetable} AND {$notHomework} AND {$notLeave} AND {$notAttendance} AND {$notFees} AND ({$p}link LIKE '%exam%' OR LOWER(COALESCE({$p}title, '')) LIKE '%exam%' OR LOWER(COALESCE({$p}title, '')) LIKE '%examination%' OR LOWER(COALESCE({$p}title, '')) LIKE '%admit card%' OR LOWER(COALESCE({$p}title, '')) LIKE '%report card%' OR LOWER(COALESCE({$p}title, '')) LIKE '%scheme%' OR LOWER(COALESCE({$p}title, '')) LIKE '%datesheet%')))",
                'params' => [],
            ];
        }
        if ($module === 'leave' || $module === 'leaves' || $module === 'leave_request' || $module === 'leave-request') {
            return [
                'sql' => "({$p}event_key LIKE '%LEAVE%' OR {$p}event_key = 'HOLIDAY_ANNOUNCED' OR {$p}category IN ('LEAVE', 'LEAVE_MANAGEMENT') OR ({$notAchievement} AND {$notExam} AND {$notTimetable} AND {$notHomework} AND {$notAttendance} AND {$notFees} AND ({$p}link LIKE '%leave%' OR LOWER(COALESCE({$p}title, '')) LIKE '%leave%' OR LOWER(COALESCE({$p}title, '')) LIKE '%holiday%')))",
                'params' => [],
            ];
        }
        if ($module === 'attendance') {
            return [
                'sql' => "(COALESCE({$p}event_key, '') != 'LATE_TEACHERS_ALERT' AND ({$p}link IS NULL OR ({$p}link NOT LIKE '%teacher-attendance%' AND {$p}link NOT LIKE '%/tar%')) AND ({$p}event_key = 'ATTENDANCE_MARKED_ABSENT' OR {$p}category = 'ATTENDANCE' OR ({$notAchievement} AND {$notExam} AND {$notTimetable} AND {$notHomework} AND {$notLeave} AND {$notFees} AND ({$p}link LIKE '%attendance%' OR LOWER(COALESCE({$p}title, '')) LIKE '%absent%' OR LOWER(COALESCE({$p}title, '')) LIKE '%attendance%'))))",
                'params' => [],
            ];
        }
        if ($module === 'fees' || $module === 'fee' || $module === 'fees_card' || $module === 'fees-card') {
            return [
                'sql' => "(COALESCE({$p}event_key, '') NOT IN ('SALARY_DISBURSED','FEE_FOLLOWUP_DUE_TODAY','FEE_FOLLOWUP_OVERDUE','EXPENSE_APPROVAL_REQUEST','FINANCIAL_REPORT_APPROVAL_REQUEST','DISCOUNT_REQUEST_APPROVED','DISCOUNT_REQUEST_REJECTED') AND ({$p}event_key IN ('FEE_ADMISSION_ADDED','FEE_ANNUAL_ADDED','FEE_TRANSPORT_GENERATED','FEE_PAYMENT_RECORDED','FEE_PAYMENT_REVERTED','FEE_PENALTY_APPLIED','FEE_DUE_REMINDER') OR {$p}category = 'FEES' OR ({$notAchievement} AND {$notExam} AND {$notTimetable} AND {$notHomework} AND {$notLeave} AND {$notAttendance} AND ({$p}link LIKE '%/student/fees%' OR {$p}link LIKE '%fees-card%' OR LOWER(COALESCE({$p}title, '')) LIKE '%fee deposited%' OR LOWER(COALESCE({$p}title, '')) LIKE '%fee payment%' OR LOWER(COALESCE({$p}title, '')) LIKE '%late payment penalty%' OR LOWER(COALESCE({$p}title, '')) LIKE '%admission fee%' OR LOWER(COALESCE({$p}title, '')) LIKE '%annual fee%' OR LOWER(COALESCE({$p}title, '')) LIKE '%transport fee%'))))",
                'params' => [],
            ];
        }
        if ($module === 'homework' || $module === 'assignments') {
            return [
                'sql' => "({$p}event_key LIKE '%HOMEWORK%' OR {$p}category = 'HOMEWORK' OR ({$notAchievement} AND {$notExam} AND {$notTimetable} AND {$notLeave} AND {$notAttendance} AND {$notFees} AND ({$p}link LIKE '%homework%' OR LOWER(COALESCE({$p}title, '')) LIKE '%homework%')))",
                'params' => [],
            ];
        }
        if ($module === 'test_series' || $module === 'test-series') {
            return [
                'sql' => "({$p}event_key LIKE '%TEST_SERIES%' OR {$p}link LIKE '%test-series%' OR LOWER(COALESCE({$p}title, '')) LIKE '%test series%')",
                'params' => [],
            ];
        }
        if ($module === 'achievements' || $module === 'achievement') {
            return [
                'sql' => "({$p}event_key LIKE '%ACHIEVEMENT%' OR {$p}category = 'ACHIEVEMENT' OR ({$notExam} AND {$notTimetable} AND {$notHomework} AND {$notLeave} AND {$notAttendance} AND {$notFees} AND ({$p}link LIKE '%achievement%' OR LOWER(COALESCE({$p}title, '')) LIKE '%achievement%' OR LOWER(COALESCE({$p}title, '')) LIKE '%certificate%' OR LOWER(COALESCE({$p}title, '')) LIKE '%champion%' OR LOWER(COALESCE({$p}title, '')) LIKE '%topper%')))",
                'params' => [],
            ];
        }
        if ($eventKey !== '') {
            return ['sql' => "{$p}event_key = :ekey", 'params' => [':ekey' => $eventKey]];
        }
        if ($link !== '') {
            return ['sql' => "{$p}link = :link", 'params' => [':link' => $link]];
        }
        if ($title !== '') {
            return ['sql' => "{$p}title = :title", 'params' => [':title' => $title]];
        }

        return null;
    }

    public function getNotifications(array $user, array $params = []): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? '');
        $limit = isset($params['limit']) ? max(1, (int)$params['limit']) : 10;
        $offset = isset($params['offset']) ? max(0, (int)$params['offset']) : 0;
        $pdo = $this->repo->getPdo();
        $this->ensureNotificationIsolationSchema($pdo);

        $scope = $this->resolveNotificationStudentScope($pdo, $user, $params);
        $nonAnn = $this->nonAnnouncementFilterSql('dn');

        if ($scope['is_student_side'] && !empty($scope['active_student_id'])) {
            $activeStudentId = (int)$scope['active_student_id'];
            $siblingCount = (int)$scope['sibling_count'];
            $broadcastCond = $this->broadcastStudentScopeConditionSql($siblingCount, 'dn');

            $sql = "
                SELECT dn.*,
                       CASE
                           WHEN dn.student_id IS NOT NULL THEN dn.is_read
                           ELSE GREATEST(COALESCE(dn.is_read, 0), COALESCE(nss.is_read, 0))
                       END AS effective_is_read
                FROM dashboard_notifications dn
                LEFT JOIN notification_student_states nss
                       ON nss.notification_id = dn.id AND nss.student_id = :nss_sid
                WHERE dn.school_id = :school_id
                  AND {$nonAnn}
                  AND COALESCE(nss.is_deleted, 0) = 0
                  AND (
                      (dn.student_id = :active_sid AND (dn.user_id = :uid_p OR (dn.user_id IS NULL AND dn.user_role IN ('STUDENT', 'PARENT'))))
                      OR {$broadcastCond}
                  )
                ORDER BY dn.id DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':nss_sid', $activeStudentId, PDO::PARAM_INT);
            $stmt->bindValue(':school_id', $schoolId, PDO::PARAM_INT);
            $stmt->bindValue(':active_sid', $activeStudentId, PDO::PARAM_INT);
            $stmt->bindValue(':uid_p', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':uid_b', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':role_b', $role, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$r) {
                $r['is_read'] = (int)$r['effective_is_read'];
                unset($r['effective_is_read']);
            }
            unset($r);
            return $rows;
        }

        // Fallback when user has no active student profile or is TEACHER
        $extraStudentFilter = ($scope['is_student_side']) ? " AND dn.student_id IS NULL " : "";
        $stmt = $pdo->prepare("
            SELECT dn.*
            FROM dashboard_notifications dn
            WHERE dn.school_id = :school_id
              AND (dn.user_id = :user_id OR (dn.user_role = :role AND dn.user_id IS NULL))
              {$extraStudentFilter}
              AND {$nonAnn}
            ORDER BY dn.id DESC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':school_id', $schoolId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':role', $role, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function deleteNotification(array $user, int $id): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? '');
        $pdo = $this->repo->getPdo();
        $this->ensureNotificationIsolationSchema($pdo);

        $scope = $this->resolveNotificationStudentScope($pdo, $user);

        if ($scope['is_student_side'] && !empty($scope['active_student_id'])) {
            $activeStudentId = (int)$scope['active_student_id'];

            $stmtRow = $pdo->prepare("
                SELECT id, user_id, user_role, student_id
                FROM dashboard_notifications
                WHERE id = :id AND school_id = :school_id
                LIMIT 1
            ");
            $stmtRow->execute([':id' => $id, ':school_id' => $schoolId]);
            $row = $stmtRow->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['success' => true];
            }

            $rowRole = strtoupper((string)($row['user_role'] ?? ''));
            $rowUid = $row['user_id'] !== null ? (int)$row['user_id'] : null;

            if ($row['student_id'] !== null) {
                if ((int)$row['student_id'] === $activeStudentId
                    && ($rowUid === $userId || ($rowUid === null && in_array($rowRole, ['STUDENT', 'PARENT'], true)))) {
                    $stmtDel = $pdo->prepare("
                        DELETE FROM dashboard_notifications
                        WHERE id = :id AND school_id = :school_id AND student_id = :stid
                    ");
                    $stmtDel->execute([':id' => $id, ':school_id' => $schoolId, ':stid' => $activeStudentId]);
                }
            } else {
                // Shared broadcast notification: soft-delete per sibling only
                if ($rowUid === $userId || ($rowUid === null && $rowRole === $role)) {
                    $stmtState = $pdo->prepare("
                        INSERT INTO notification_student_states (notification_id, student_id, is_deleted, is_read, read_at)
                        VALUES (:nid, :stid, 1, 1, NOW())
                        ON DUPLICATE KEY UPDATE is_deleted = 1, is_read = 1, read_at = COALESCE(read_at, NOW())
                    ");
                    $stmtState->execute([':nid' => $id, ':stid' => $activeStudentId]);
                }
            }

            return ['success' => true];
        }

        $stmt = $pdo->prepare("
            DELETE FROM dashboard_notifications
            WHERE id = :id AND school_id = :school_id AND (user_id = :user_id OR (user_role = :role AND user_id IS NULL))
        ");
        $stmt->execute([':id' => $id, ':school_id' => $schoolId, ':user_id' => $userId, ':role' => $role]);

        return ['success' => true];
    }

    public function markAllNotificationsRead(array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? '');
        $pdo = $this->repo->getPdo();
        $this->ensureNotificationIsolationSchema($pdo);

        $scope = $this->resolveNotificationStudentScope($pdo, $user);
        if ($scope['is_student_side'] && !empty($scope['active_student_id'])) {
            return $this->markNotificationRead($user, 0, ['module' => 'all']);
        }

        $nonAnn = $this->nonAnnouncementFilterSql('dn');
        $extraStudentFilter = ($scope['is_student_side']) ? " AND dn.student_id IS NULL " : "";

        $stmt = $pdo->prepare("
            UPDATE dashboard_notifications dn
            SET dn.is_read = 1
            WHERE dn.school_id = :school_id
              AND (dn.user_id = :user_id OR (dn.user_role = :role AND dn.user_id IS NULL))
              {$extraStudentFilter}
              AND dn.is_read = 0
              AND {$nonAnn}
        ");
        $stmt->execute([':school_id' => $schoolId, ':user_id' => $userId, ':role' => $role]);

        return ['success' => true];
    }

    private function ensureAnnouncementsSchema(PDO $pdo): void
    {
        if ($this->announcementsSchemaEnsured) {
            return;
        }

        $stmtUrl = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'audio_url'");
        $hasAudioUrl = $stmtUrl && (bool)$stmtUrl->fetch(PDO::FETCH_ASSOC);
        if ($stmtUrl) {
            $stmtUrl->closeCursor();
        }
        if (!$hasAudioUrl) {
            try {
                $pdo->exec("ALTER TABLE announcements ADD COLUMN audio_url VARCHAR(500) NULL DEFAULT NULL AFTER description");
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1060) {
                    throw $e;
                }
            }
        }

        $stmtDur = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'audio_duration'");
        $hasAudioDuration = $stmtDur && (bool)$stmtDur->fetch(PDO::FETCH_ASSOC);
        if ($stmtDur) {
            $stmtDur->closeCursor();
        }
        if (!$hasAudioDuration) {
            try {
                $pdo->exec("ALTER TABLE announcements ADD COLUMN audio_duration INT NULL DEFAULT NULL AFTER audio_url");
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1060) {
                    throw $e;
                }
            }
        }

        $stmtSt = $pdo->query("SHOW COLUMNS FROM announcements LIKE 'student_id'");
        $hasStudentId = $stmtSt && (bool)$stmtSt->fetch(PDO::FETCH_ASSOC);
        if ($stmtSt) {
            $stmtSt->closeCursor();
        }
        if (!$hasStudentId) {
            try {
                $pdo->exec("ALTER TABLE announcements ADD COLUMN student_id INT NULL DEFAULT NULL AFTER audience");
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1060) {
                    throw $e;
                }
            }
        }

        $stmtReads = $pdo->query("SHOW TABLES LIKE 'announcement_reads'");
        $hasReadsTable = $stmtReads && (bool)$stmtReads->fetch(PDO::FETCH_NUM);
        if ($stmtReads) {
            $stmtReads->closeCursor();
        }
        if (!$hasReadsTable) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS announcement_reads (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    announcement_id INT NOT NULL,
                    user_id INT NOT NULL,
                    student_id INT NOT NULL DEFAULT 0,
                    read_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY unique_announcement_user_student (announcement_id, user_id, student_id),
                    KEY user_id (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } else {
            $stmtStCol = $pdo->query("SHOW COLUMNS FROM announcement_reads LIKE 'student_id'");
            $hasStudentIdCol = $stmtStCol && (bool)$stmtStCol->fetch(PDO::FETCH_ASSOC);
            if ($stmtStCol) {
                $stmtStCol->closeCursor();
            }
            if (!$hasStudentIdCol) {
                try {
                    $pdo->exec("ALTER TABLE announcement_reads ADD COLUMN student_id INT NOT NULL DEFAULT 0 AFTER user_id");
                } catch (\PDOException $e) {
                    if ((int)($e->errorInfo[1] ?? 0) !== 1060) {
                        throw $e;
                    }
                }
            }

            $stmtNewIdx = $pdo->query("SHOW INDEX FROM announcement_reads WHERE Key_name = 'unique_announcement_user_student'");
            $hasNewIdx = $stmtNewIdx && (bool)$stmtNewIdx->fetch(PDO::FETCH_ASSOC);
            if ($stmtNewIdx) {
                $stmtNewIdx->closeCursor();
            }
            if (!$hasNewIdx) {
                try {
                    $pdo->exec("ALTER TABLE announcement_reads ADD UNIQUE INDEX unique_announcement_user_student (announcement_id, user_id, student_id)");
                } catch (\PDOException $e) {
                    if ((int)($e->errorInfo[1] ?? 0) !== 1061) {
                        throw $e;
                    }
                }
            }

            $stmtOldIdx = $pdo->query("SHOW INDEX FROM announcement_reads WHERE Key_name = 'unique_announcement_user'");
            $hasOldIdx = $stmtOldIdx && (bool)$stmtOldIdx->fetch(PDO::FETCH_ASSOC);
            if ($stmtOldIdx) {
                $stmtOldIdx->closeCursor();
            }
            if ($hasOldIdx) {
                try {
                    $pdo->exec("ALTER TABLE announcement_reads DROP INDEX unique_announcement_user");
                } catch (\PDOException $e) {
                    // Ignore if already dropped
                }
            }
        }

        $this->announcementsSchemaEnsured = true;
    }

    private function resolveNoticeStudentId(PDO $pdo, array $user): int
    {
        $role = strtoupper((string)($user['role'] ?? ''));
        if ($role !== 'STUDENT' && $role !== 'PARENT') {
            return 0;
        }
        $scope = $this->resolveNotificationStudentScope($pdo, $user);
        return (int)($scope['active_student_id'] ?? 0);
    }

    private function isUserPrincipal(PDO $pdo, array $user): bool
    {
        $role = strtoupper((string)($user['role'] ?? ''));
        if ($role === 'PRINCIPAL' || !empty($user['is_principal'])) {
            return true;
        }
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        if ($schoolId <= 0 || ($userId <= 0 && empty($user['phone']))) {
            return false;
        }
        $phone = trim((string)($user['phone'] ?? ''));
        if ($phone === '' && $userId > 0) {
            $stmt = $pdo->prepare("SELECT phone FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $phone = trim((string)($stmt->fetchColumn() ?: ''));
        }
        if ($phone === '') {
            return false;
        }
        $phone10 = substr(preg_replace('/[^0-9]/', '', $phone), -10);
        $params = [':sid' => $schoolId, ':phone' => $phone];
        $phoneCond = "phone = :phone";
        if (strlen($phone10) === 10) {
            $phoneCond .= " OR RIGHT(phone, 10) = :phone10";
            $params[':phone10'] = $phone10;
        }

        try {
            $stmtStaff = $pdo->prepare("
                SELECT is_principal, role
                FROM staff
                WHERE school_id = :sid
                  AND ($phoneCond)
                  AND (status IS NULL OR status = '' OR UPPER(status) = 'ACTIVE')
                ORDER BY id DESC
            ");
            $stmtStaff->execute($params);
            $rows = $stmtStaff->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $staff) {
                if ((int)($staff['is_principal'] ?? 0) === 1 || strtoupper((string)($staff['role'] ?? '')) === 'PRINCIPAL') {
                    return true;
                }
            }
            return false;
        } catch (\PDOException $e) {
            $stmtStaff = $pdo->prepare("
                SELECT role
                FROM staff
                WHERE school_id = :sid
                  AND ($phoneCond)
                  AND (status IS NULL OR status = '' OR UPPER(status) = 'ACTIVE')
                ORDER BY id DESC
            ");
            $stmtStaff->execute($params);
            $rows = $stmtStaff->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $staff) {
                if (strtoupper((string)($staff['role'] ?? '')) === 'PRINCIPAL') {
                    return true;
                }
            }
            return false;
        }
    }

    private function resolveUserDisplayName(PDO $pdo, array $user): string
    {
        $name = trim((string)($user['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
        $userId = (int)($user['id'] ?? 0);
        if ($userId > 0) {
            $stmt = $pdo->prepare("SELECT name FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $name = trim((string)($stmt->fetchColumn() ?: ''));
        }
        return $name;
    }

    public function getActiveNotices(array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? '');
        $pdo = $this->repo->getPdo();
        $this->ensureAnnouncementsSchema($pdo);
        $isPrincipalOrAdmin = ($role === 'SCHOOL_ADMIN' || $role === 'SUPER_ADMIN' || $this->isUserPrincipal($pdo, $user));

        $allowedAud = [];
        if ($isPrincipalOrAdmin) {
            $allowedAud = ['Teachers', 'Students', 'Both'];
        } elseif ($role === 'TEACHER') {
            $allowedAud = ['Teachers', 'Both'];
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $allowedAud = ['Students', 'Both'];
        } else {
            return []; // Unauthorized roles see nothing
        }

        $statusClause = $isPrincipalOrAdmin ? "1=1" : "a.status = 'Published'";
        $noticeStudentId = $this->resolveNoticeStudentId($pdo, $user);

        $targetClause = "1=1";
        if ($role === 'TEACHER') {
            $targetClause = "a.student_id IS NULL";
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $targetClause = "(a.student_id IS NULL OR a.student_id = " . (int)$noticeStudentId . ")";
        }

        // Build in clause query
        $inQuery = implode(',', array_fill(0, count($allowedAud), '?'));
        $stmt = $pdo->prepare("
            SELECT a.*, 
                   (CASE WHEN ar.id IS NOT NULL THEN 1 ELSE 0 END) AS is_read
            FROM announcements a
            LEFT JOIN announcement_reads ar ON a.id = ar.announcement_id AND ar.user_id = ? AND ar.student_id = ?
            WHERE a.school_id = ? AND a.audience IN ({$inQuery}) AND {$statusClause} AND {$targetClause}
            ORDER BY a.created_at DESC
        ");

        $params = array_merge([$userId, $noticeStudentId, $schoolId], $allowedAud);
        $stmt->execute($params);
        $announcements = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (empty($announcements)) {
            return [];
        }

        // Fetch School name
        $stmtSchool = $pdo->prepare("SELECT name FROM schools WHERE id = :sid LIMIT 1");
        $stmtSchool->execute([':sid' => $schoolId]);
        $schoolName = trim($stmtSchool->fetchColumn() ?: '');

        $creators = array_unique(array_filter(array_column($announcements, 'created_by')));
        $authorMap = [];
        if (!empty($creators)) {
            $placeholders = implode(',', array_fill(0, count($creators), '?'));
            $paramsMap = array_merge(array_values($creators), array_values($creators));

            $stmtUsers = $pdo->prepare("SELECT phone, id, name, role FROM users WHERE phone IN ($placeholders) OR id IN ($placeholders)");
            $stmtUsers->execute($paramsMap);
            while ($row = $stmtUsers->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['name'])) {
                    if ($row['role'] === 'SCHOOL_ADMIN' || $row['role'] === 'SUPER_ADMIN') {
                        $roleLabel = !empty($schoolName) ? $schoolName : 'School Administration';
                        $authorMap[$row['phone']] = $roleLabel;
                        $authorMap[(string)$row['id']] = $roleLabel;
                    } else {
                        $roleLabel = ($row['role'] === 'PRINCIPAL') ? 'Principal' : 'Teacher';
                        $authorMap[$row['phone']] = $row['name'] . ' (' . $roleLabel . ')';
                        $authorMap[(string)$row['id']] = $row['name'] . ' (' . $roleLabel . ')';
                    }
                }
            }

            $stmtStaff = $pdo->prepare("SELECT phone, id, name, role, is_principal FROM staff WHERE phone IN ($placeholders) OR id IN ($placeholders)");
            $stmtStaff->execute($paramsMap);
            while ($row = $stmtStaff->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['name'])) {
                    $isPrinc = !empty($row['is_principal']) || strtoupper($row['role'] ?? '') === 'PRINCIPAL';
                    $roleLabel = $isPrinc ? 'Principal' : 'Teacher';
                    if (empty($authorMap[$row['phone']])) {
                        $authorMap[$row['phone']] = $row['name'] . ' (' . $roleLabel . ')';
                    }
                    if (empty($authorMap[(string)$row['id']])) {
                        $authorMap[(string)$row['id']] = $row['name'] . ' (' . $roleLabel . ')';
                    }
                }
            }
        }

        $userName = $this->resolveUserDisplayName($pdo, $user);
        $userPhone = trim($user['phone'] ?? '');

        foreach ($announcements as &$a) {
            $cb = trim((string)($a['created_by'] ?? ''));

            // Check if current user is the creator
            $isCreator = false;
            if (!empty($userId) && $cb === (string)$userId) $isCreator = true;
            if (!empty($userPhone) && $cb === $userPhone) $isCreator = true;
            if (!empty($userName) && stripos($cb, $userName) !== false) $isCreator = true;
            if ($isCreator) {
                $a['is_read'] = 1;
            }

            // Determine author name display (School name if created by school admin)
            if (!empty($schoolName) && (strcasecmp($cb, $schoolName) === 0 || stripos($cb, 'Admin') !== false || stripos($cb, 'Super Admin') !== false)) {
                $a['author_name'] = $schoolName;
            } else {
                $a['author_name'] = $authorMap[$cb] ?? (!empty($cb) && !is_numeric($cb) ? $cb : ($schoolName ?: 'Principal'));
            }
        }
        unset($a);

        return $announcements;
    }

    public function getUnreadNoticesCount(array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? '');
        $pdo = $this->repo->getPdo();
        $this->ensureAnnouncementsSchema($pdo);
        $isPrincipalOrAdmin = ($role === 'SCHOOL_ADMIN' || $role === 'SUPER_ADMIN' || $this->isUserPrincipal($pdo, $user));

        $allowedAud = [];
        if ($isPrincipalOrAdmin) {
            $allowedAud = ['Teachers', 'Students', 'Both'];
        } elseif ($role === 'TEACHER') {
            $allowedAud = ['Teachers', 'Both'];
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $allowedAud = ['Students', 'Both'];
        } else {
            return ['unread_count' => 0];
        }

        $userName = $this->resolveUserDisplayName($pdo, $user);
        $userPhone = trim($user['phone'] ?? '');
        $noticeStudentId = $this->resolveNoticeStudentId($pdo, $user);

        $targetClause = "1=1";
        if ($role === 'TEACHER') {
            $targetClause = "a.student_id IS NULL";
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $targetClause = "(a.student_id IS NULL OR a.student_id = " . (int)$noticeStudentId . ")";
        }

        $inQuery = implode(',', array_fill(0, count($allowedAud), '?'));
        $sql = "
            SELECT a.id, a.created_by
            FROM announcements a
            LEFT JOIN announcement_reads ar ON a.id = ar.announcement_id AND ar.user_id = ? AND ar.student_id = ?
            WHERE a.school_id = ? 
              AND a.audience IN ({$inQuery}) 
              AND a.status = 'Published'
              AND {$targetClause}
              AND ar.id IS NULL
        ";
        $params = array_merge([$userId, $noticeStudentId, $schoolId], $allowedAud);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $unreadCount = 0;
        foreach ($rows as $row) {
            $cb = trim((string)($row['created_by'] ?? ''));
            $isCreator = false;
            if (!empty($userId) && $cb === (string)$userId) $isCreator = true;
            if (!empty($userPhone) && $cb === $userPhone) $isCreator = true;
            if (!empty($userName) && stripos($cb, $userName) !== false) $isCreator = true;
            if (!$isCreator) {
                $unreadCount++;
            }
        }

        return ['unread_count' => $unreadCount];
    }

    public function markAllNoticesRead(array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? '');
        $pdo = $this->repo->getPdo();
        $this->ensureAnnouncementsSchema($pdo);

        if (empty($userId)) {
            return ['success' => false, 'message' => 'Invalid user'];
        }

        $isPrincipalOrAdmin = ($role === 'SCHOOL_ADMIN' || $role === 'SUPER_ADMIN' || $this->isUserPrincipal($pdo, $user));
        $allowedAud = [];
        if ($isPrincipalOrAdmin) {
            $allowedAud = ['Teachers', 'Students', 'Both'];
        } elseif ($role === 'TEACHER') {
            $allowedAud = ['Teachers', 'Both'];
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $allowedAud = ['Students', 'Both'];
        } else {
            return ['success' => true, 'marked_count' => 0];
        }

        $noticeStudentId = $this->resolveNoticeStudentId($pdo, $user);

        $targetClause = "1=1";
        if ($role === 'TEACHER') {
            $targetClause = "a.student_id IS NULL";
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $targetClause = "(a.student_id IS NULL OR a.student_id = " . (int)$noticeStudentId . ")";
        }

        $inQuery = implode(',', array_fill(0, count($allowedAud), '?'));
        $sql = "
            SELECT a.id 
            FROM announcements a
            LEFT JOIN announcement_reads ar ON a.id = ar.announcement_id AND ar.user_id = ? AND ar.student_id = ?
            WHERE a.school_id = ? 
              AND a.audience IN ({$inQuery}) 
              AND a.status = 'Published'
              AND {$targetClause}
              AND ar.id IS NULL
        ";
        $params = array_merge([$userId, $noticeStudentId, $schoolId], $allowedAud);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $annIds = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        if (!empty($annIds)) {
            $insertStmt = $pdo->prepare("
                INSERT IGNORE INTO announcement_reads (announcement_id, user_id, student_id)
                VALUES (?, ?, ?)
            ");
            foreach ($annIds as $annId) {
                $insertStmt->execute([(int)$annId, $userId, $noticeStudentId]);
            }
        }

        return ['success' => true, 'marked_count' => count($annIds)];
    }

    public function markNoticeRead(array $user, int $announcementId): array
    {
        $userId = (int)($user['id'] ?? 0);
        if (empty($userId)) {
            return ['success' => false];
        }
        $pdo = $this->repo->getPdo();
        $this->ensureAnnouncementsSchema($pdo);
        $noticeStudentId = $this->resolveNoticeStudentId($pdo, $user);

        $stmt = $pdo->prepare("
            INSERT IGNORE INTO announcement_reads (announcement_id, user_id, student_id)
            VALUES (:ann, :uid, :stid)
        ");
        $stmt->execute([
            ':ann' => $announcementId,
            ':uid' => $userId,
            ':stid' => $noticeStudentId
        ]);

        return ['success' => true];
    }

    public function getExamsList(array $user): array
    {
        $student = $this->resolveStudent($user);
        $classId = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);
        $academicYearId = (int) ($student['academic_year_id'] ?? 0);
        $pdo = $this->repo->getPdo();

        // 1. Resolve working academic year for the student/class
        if ($academicYearId <= 0 && $classId > 0) {
            $stmtClassAy = $pdo->prepare("SELECT academic_year_id FROM classes WHERE id = :cid LIMIT 1");
            $stmtClassAy->execute([':cid' => $classId]);
            $academicYearId = (int)($stmtClassAy->fetchColumn() ?: 0);
        }
        if ($academicYearId <= 0) {
            $stmtAy = $pdo->prepare("SELECT id FROM academic_years WHERE school_id = :sid AND (status = 'ACTIVE' OR is_current = 1) ORDER BY start_date DESC LIMIT 1");
            $stmtAy->execute([':sid' => $schoolId]);
            $academicYearId = (int)($stmtAy->fetchColumn() ?: 0);
        }
        if ($academicYearId <= 0) {
            $stmtAy = $pdo->prepare("SELECT id FROM academic_years WHERE school_id = :sid ORDER BY start_date DESC LIMIT 1");
            $stmtAy->execute([':sid' => $schoolId]);
            $academicYearId = (int)($stmtAy->fetchColumn() ?: 0);
        }

        // 2. Resolve template code
        $tplCode = null;
        if ($academicYearId > 0) {
            $stmtAyTpl = $pdo->prepare("
                SELECT rct.code 
                FROM academic_years ay 
                JOIN report_card_templates rct ON ay.report_card_template_id = rct.id 
                WHERE ay.id = :ayid AND ay.school_id = :sid 
                LIMIT 1
            ");
            $stmtAyTpl->execute([':ayid' => $academicYearId, ':sid' => $schoolId]);
            $tplCode = $stmtAyTpl->fetchColumn();

            if (!$tplCode) {
                $stmtExTpl = $pdo->prepare("
                    SELECT template_code 
                    FROM examinations 
                    WHERE school_id = :sid AND academic_year_id = :ayid AND template_code IS NOT NULL AND template_code != '' 
                    LIMIT 1
                ");
                $stmtExTpl->execute([':sid' => $schoolId, ':ayid' => $academicYearId]);
                $tplCode = $stmtExTpl->fetchColumn();
            }
        }
        if (!$tplCode) {
            $stmtSchoolTpl = $pdo->prepare("
                SELECT rct.code 
                FROM schools s 
                LEFT JOIN report_card_templates rct ON s.report_card_template_id = rct.id 
                WHERE s.id = :sid 
                LIMIT 1
            ");
            $stmtSchoolTpl->execute([':sid' => $schoolId]);
            $tplCode = $stmtSchoolTpl->fetchColumn();
        }
        $tplCode = strtolower((string)($tplCode ?: 'cbse_classic'));

        if ($academicYearId > 0) {
            $refSA = new \ReflectionClass(\App\Domain\SchoolAdmin\Services\SchoolAdminService::class);
            $schoolAdminService = $refSA->newInstanceWithoutConstructor();
            $schoolAdminService->autoSeedDefaultSessionExams($pdo, $schoolId, $academicYearId);
        }

        // Check if there are any child exams (sub-tests) or CBSE family template in this school
        $stmtHasChildren = $pdo->prepare("SELECT COUNT(*) FROM examinations WHERE school_id = :sid AND parent_id IS NOT NULL");
        $stmtHasChildren->execute([':sid' => $schoolId]);
        $hasChildren = ((int)$stmtHasChildren->fetchColumn()) > 0;

        $isCbseFamily = ($tplCode === 'cbse_classic' || str_starts_with($tplCode, 'cbse_') || $hasChildren);

        if ($isCbseFamily) {
            // Fetch top level terminal exams (FIRST TERM EXAMINATION, SECOND TERM EXAMINATION)
            $sqlTerm = "
                SELECT e.id, e.name, e.description, COALESCE(e.template_code, 'cbse_classic') AS template_code
                FROM examinations e
                WHERE e.school_id = :school_id
                  AND e.parent_id IS NULL
                  AND (
                    e.template_code = 'cbse_classic' 
                    OR e.template_code LIKE 'cbse_%' 
                    OR e.template_code IS NULL 
                    OR LOWER(e.name) LIKE '%first term%' 
                    OR LOWER(e.name) LIKE '%second term%'
                    OR EXISTS (SELECT 1 FROM examinations c WHERE c.parent_id = e.id)
                  )
            ";
            $paramsTerm = [':school_id' => $schoolId];
            if ($academicYearId > 0) {
                $sqlTerm .= " AND (e.academic_year_id = :ayid OR e.academic_year_id IS NULL OR e.academic_year_id = 0)";
                $paramsTerm[':ayid'] = $academicYearId;
            }
            $sqlTerm .= " ORDER BY 
                CASE 
                  WHEN LOWER(e.name) LIKE '%first%' THEN 1 
                  WHEN LOWER(e.name) LIKE '%second%' THEN 2 
                  ELSE 3 
                END ASC, e.id ASC";

            $stmtTerm = $pdo->prepare($sqlTerm);
            $stmtTerm->execute($paramsTerm);
            $termExams = $stmtTerm->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Fetch all PUBLISHED sub-tests under these terms for this school & class (or tests with published scheme/admit-card)
            $sqlSubs = "
                SELECT e.id, e.parent_id, e.name, 
                       COALESCE(e.start_date, (SELECT MIN(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep_s OR ep.class_id IS NULL OR ep.class_id = 0))) AS start_date,
                       COALESCE(e.end_date, (SELECT MAX(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep_e OR ep.class_id IS NULL OR ep.class_id = 0))) AS end_date,
                       e.max_marks, e.status AS exam_status,
                       COALESCE(ecs.scheme_published, 0) AS scheme_published,
                       COALESCE(ecs.admit_card_published, 0) AS admit_card_published,
                       COALESCE(ecs.status, 'Draft') AS result_status
                FROM examinations e
                LEFT JOIN examination_class_status ecs ON e.id = ecs.exam_id AND ecs.class_id = :class_id
                LEFT JOIN examinations p ON e.parent_id = p.id
                WHERE e.school_id = :school_id 
                  AND e.parent_id IS NOT NULL
                  AND (
                    e.status = 'Published'
                    OR COALESCE(ecs.scheme_published, 0) = 1
                    OR COALESCE(ecs.admit_card_published, 0) = 1
                    OR ecs.status = 'Published'
                    OR (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep_c OR ep.class_id IS NULL OR ep.class_id = 0)) > 0
                  )
                  AND (
                    (e.start_date IS NOT NULL AND e.start_date != '' AND e.start_date != '0000-00-00')
                    OR (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep OR ep.class_id IS NULL OR ep.class_id = 0)) > 0
                  )
            ";
            $paramsSubs = [
                ':class_id' => $classId,
                ':class_id_ep' => $classId,
                ':class_id_ep_c' => $classId,
                ':class_id_ep_s' => $classId,
                ':class_id_ep_e' => $classId,
                ':school_id' => $schoolId
            ];
            if ($academicYearId > 0) {
                $sqlSubs .= " AND (e.academic_year_id = :ayid OR e.academic_year_id IS NULL OR e.academic_year_id = 0)";
                $paramsSubs[':ayid'] = $academicYearId;
            }
            $sqlSubs .= " ORDER BY e.id ASC";

            $stmtSubs = $pdo->prepare($sqlSubs);
            $stmtSubs->execute($paramsSubs);
            $subTests = $stmtSubs->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $today = date('Y-m-d');
            $subTestsByParent = [];
            foreach ($subTests as $st) {
                $st['id'] = (int)$st['id'];
                $st['parent_id'] = (int)$st['parent_id'];
                $st['scheme_published'] = (int)$st['scheme_published'];
                $st['admit_card_published'] = (int)$st['admit_card_published'];
                $st['result_published'] = ($st['result_status'] === 'Published') ? 1 : 0;
                
                if (!empty($st['start_date']) && $st['start_date'] > $today) {
                    $st['status'] = 'Upcoming';
                } elseif (!empty($st['start_date']) && !empty($st['end_date']) && $st['start_date'] <= $today && $st['end_date'] >= $today) {
                    $st['status'] = 'Current';
                } elseif (!empty($st['end_date']) && $st['end_date'] < $today) {
                    $st['status'] = 'Completed';
                } else {
                    $st['status'] = 'Upcoming';
                }
                
                $subTestsByParent[$st['parent_id']][] = $st;
            }

            if (!empty($termExams)) {
                $resultList = [];
                foreach ($termExams as $term) {
                    $termId = (int)$term['id'];
                    $subs = $subTestsByParent[$termId] ?? [];
                    
                    $resultList[] = [
                        'id' => $termId,
                        'name' => $term['name'],
                        'description' => $term['description'] ?? '',
                        'template_code' => 'cbse_classic',
                        'is_terminal' => true,
                        'sub_tests' => $subs
                    ];
                }

                return $resultList;
            }
        }

        // Modern School Report (or default flat template flow):
        $sql = "
            SELECT DISTINCT e.id, e.name, 
                   COALESCE(e.start_date, (SELECT MIN(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep_s OR ep.class_id IS NULL OR ep.class_id = 0))) AS start_date,
                   COALESCE(e.end_date, (SELECT MAX(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep_e OR ep.class_id IS NULL OR ep.class_id = 0))) AS end_date,
                   COALESCE(ecs.scheme_published, 0) AS scheme_published,
                   COALESCE(ecs.admit_card_published, 0) AS admit_card_published,
                   COALESCE(ecs.status, 'Draft') AS result_status,
                   COALESCE(e.template_code, 'modern') AS template_code
            FROM examinations e
            LEFT JOIN examination_class_status ecs ON e.id = ecs.exam_id AND ecs.class_id = :class_id
            WHERE e.school_id = :school_id 
              AND (
                e.status = 'Published'
                OR COALESCE(ecs.scheme_published, 0) = 1
                OR COALESCE(ecs.admit_card_published, 0) = 1
                OR ecs.status = 'Published'
                OR (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_ep_c OR ep.class_id IS NULL OR ep.class_id = 0)) > 0
              )
        ";
        $params = [
            ':class_id' => $classId,
            ':class_id_ep_s' => $classId,
            ':class_id_ep_e' => $classId,
            ':class_id_ep_c' => $classId,
            ':school_id' => $schoolId
        ];

        if ($academicYearId > 0) {
            $sql .= " AND (e.academic_year_id = :ayid OR e.academic_year_id IS NULL OR e.academic_year_id = 0)";
            $params[':ayid'] = $academicYearId;
        }

        $sql .= " ORDER BY 
            CASE 
              WHEN LOWER(e.name) LIKE '%quarterly%' THEN 1 
              WHEN LOWER(e.name) LIKE '%half%' THEN 2 
              WHEN LOWER(e.name) LIKE '%annual%' THEN 3 
              ELSE 4 
            END ASC, e.start_date ASC, e.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $exams = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $today = date('Y-m-d');
        foreach ($exams as &$e) {
            $e['id'] = (int)$e['id'];
            $e['scheme_published'] = (int)$e['scheme_published'];
            $e['admit_card_published'] = (int)$e['admit_card_published'];
            $e['result_published'] = $e['result_status'] === 'Published' ? 1 : 0;
            $e['template_code'] = $e['template_code'] ?: 'modern';
            
            if ($e['start_date'] > $today) {
                $e['status'] = 'Upcoming';
            } elseif ($e['start_date'] <= $today && $e['end_date'] >= $today) {
                $e['status'] = 'Current';
            } else {
                $e['status'] = 'Completed';
            }
        }

        return $exams;
    }

    public function getStudentOutstandingDue(array $student, int $schoolId): float
    {
        $studentId = (int)$student['id'];
        $classId = (int)$student['class_id'];
        $pdo = $this->repo->getPdo();

        // 1. Fetch class base monthly fee configurations (monthly_fees JSON column)
        $stmtBase = $pdo->prepare("
            SELECT monthly_fees FROM class_fee_configurations 
            WHERE class_id = :class_id AND school_id = :school_id 
            ORDER BY id DESC LIMIT 1
        ");
        $stmtBase->execute([':class_id' => $classId, ':school_id' => $schoolId]);
        $rawMonthlyFees = $stmtBase->fetchColumn();
        $classMonthlyFees = [];
        if ($rawMonthlyFees) {
            $classMonthlyFees = json_decode((string)$rawMonthlyFees, true) ?: [];
        }

        // 2. Fetch specific student monthly fee configurations
        $stmtMonths = $pdo->prepare("
            SELECT fee_month, amount 
            FROM student_monthly_fee_configurations 
            WHERE student_id = :student_id AND school_id = :school_id
        ");
        $stmtMonths->execute([':student_id' => $studentId, ':school_id' => $schoolId]);
        $studentMonthlyFees = $stmtMonths->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        // 3. Fetch paid records from fee_payments (only count status = PAID / SUCCESS)
        $stmtPay = $pdo->prepare("
            SELECT fee_month, SUM(COALESCE(amount_paid, 0)) AS total_paid
            FROM fee_payments
            WHERE school_id = :sid AND student_id = :stid AND (LOWER(status) = 'paid' OR LOWER(status) = 'success')
            GROUP BY fee_month
        ");
        $stmtPay->execute([':sid' => $schoolId, ':stid' => $studentId]);
        $paidMap = $stmtPay->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

        // Generate months structure
        $allAcademicMonths = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
        $currentMonthName = date('F');
        $currentMonthIdx = array_search($currentMonthName, $allAcademicMonths, true);
        if ($currentMonthIdx === false) {
            $currentMonthIdx = 11;
        }

        $monthlyDue = 0.0;
        foreach ($allAcademicMonths as $month) {
            if (isset($studentMonthlyFees[$month])) {
                $monthAmount = (float)$studentMonthlyFees[$month];
            } else if (isset($classMonthlyFees[$month])) {
                $monthAmount = (float)$classMonthlyFees[$month];
            } else {
                $monthAmount = 0.0;
            }

            $monthIdx = array_search($month, $allAcademicMonths, true);
            $isFuture = $monthIdx > $currentMonthIdx;

            if (!$isFuture && $monthAmount > 0) {
                $paidForMonth = isset($paidMap[$month]) ? (float)$paidMap[$month] : 0.0;
                $dueForMonth = max(0.0, $monthAmount - $paidForMonth);
                $monthlyDue += $dueForMonth;
            }
        }

        // 4. Fetch additional fee payments (where status is NOT Paid)
        $stmtAdd = $pdo->prepare("
            SELECT COALESCE(SUM(afp.amount), 0)
            FROM additional_fee_payments afp
            WHERE afp.school_id = :sid AND afp.student_id = :stid AND LOWER(afp.status) != 'paid'
        ");
        $stmtAdd->execute([':sid' => $schoolId, ':stid' => $studentId]);
        $additionalDue = (float)$stmtAdd->fetchColumn();

        return round($monthlyDue + $additionalDue, 2);
    }

    public function getExamDetails(array $user, int $examId): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int) $student['id'];
        $classId = (int) $student['class_id'];
        $schoolId = (int) ($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();

        // 1. Fetch exam publish status for this class
        $stmtStatus = $pdo->prepare("
            SELECT COALESCE(scheme_published, 0) AS scheme_published,
                   COALESCE(admit_card_published, 0) AS admit_card_published,
                   COALESCE(status, 'Draft') AS result_status
            FROM examination_class_status
            WHERE exam_id = :exam_id AND class_id = :class_id
            LIMIT 1
        ");
        $stmtStatus->execute([':exam_id' => $examId, ':class_id' => $classId]);
        $statusInfo = $stmtStatus->fetch(PDO::FETCH_ASSOC);

        $schemePublished = $statusInfo ? (int)$statusInfo['scheme_published'] : 0;
        $admitCardPublished = $statusInfo ? (int)$statusInfo['admit_card_published'] : 0;
        $resultPublished = ($statusInfo && $statusInfo['result_status'] === 'Published') ? 1 : 0;

        // Fetch Exam basic info
        $stmtExam = $pdo->prepare("
            SELECT e.name, 
                   COALESCE(e.start_date, (SELECT MIN(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_s OR ep.class_id IS NULL OR ep.class_id = 0))) AS start_date,
                   COALESCE(e.end_date, (SELECT MAX(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id AND (ep.class_id = :class_id_e OR ep.class_id IS NULL OR ep.class_id = 0))) AS end_date
            FROM examinations e
            WHERE e.id = :id AND e.school_id = :sid
            LIMIT 1
        ");
        $stmtExam->execute([':id' => $examId, ':sid' => $schoolId, ':class_id_s' => $classId, ':class_id_e' => $classId]);
        $exam = $stmtExam->fetch(PDO::FETCH_ASSOC);
        if (!$exam) {
            throw new NotFoundException('Examination not found.');
        }

        // Check if there is an active finance setting for due restriction
        $academicYearId = (int)($student['academic_year_id'] ?? 0);
        $stmtSetting = $pdo->prepare("
            SELECT enable_due_restriction, max_allowed_due, restrict_admit_card, restrict_exam_result FROM school_finance_settings 
            WHERE school_id = :sid AND (academic_year_id = :ayid OR academic_year_id IS NULL OR academic_year_id = 0)
            ORDER BY id DESC LIMIT 1
        ");
        $stmtSetting->execute([':sid' => $schoolId, ':ayid' => $academicYearId]);
        $settings = $stmtSetting->fetch(PDO::FETCH_ASSOC);

        if (!$settings) {
            $stmtSettingFallback = $pdo->prepare("
                SELECT enable_due_restriction, max_allowed_due, restrict_admit_card, restrict_exam_result 
                FROM school_finance_settings 
                WHERE school_id = :sid 
                ORDER BY id DESC LIMIT 1
            ");
            $stmtSettingFallback->execute([':sid' => $schoolId]);
            $settings = $stmtSettingFallback->fetch(PDO::FETCH_ASSOC);
        }

        $admitCardRestricted = false;
        $resultRestricted = false;
        $outstandingDue = 0.0;
        $maxAllowedDue = 0.0;

        if ($settings && (int)$settings['enable_due_restriction'] === 1) {
            $outstandingDue = $this->getStudentOutstandingDue($student, $schoolId);
            $maxAllowedDue = (float)$settings['max_allowed_due'];
            if ($outstandingDue > $maxAllowedDue) {
                if ((int)$settings['restrict_admit_card'] === 1) {
                    $admitCardRestricted = true;
                }
                if ((int)$settings['restrict_exam_result'] === 1) {
                    $resultRestricted = true;
                }
            }
        }

        $response = [
            'exam_name' => $exam['name'],
            'start_date' => $exam['start_date'],
            'end_date' => $exam['end_date'],
            'scheme_published' => $schemePublished,
            'admit_card_published' => $admitCardPublished,
            'result_published' => $resultPublished,
            'scheme' => null,
            'admit_card' => null,
            'result' => null,
            'is_restricted' => ($admitCardRestricted || $resultRestricted),
            'admit_card_restricted' => $admitCardRestricted,
            'result_restricted' => $resultRestricted,
            'max_allowed_due' => $maxAllowedDue,
            'outstanding_due' => $outstandingDue
        ];

        // 2. Fetch scheme if published (always visible)
        if ($schemePublished) {
            $stmtScheme = $pdo->prepare("
                SELECT ep.id, ep.exam_date, ep.start_time, ep.end_time, ep.max_marks, ep.passing_marks, ep.room, s.name AS subject_name
                FROM examination_papers ep
                JOIN subjects s ON ep.subject_id = s.id
                WHERE ep.exam_id = :exam_id AND ep.class_id = :class_id
                ORDER BY ep.exam_date ASC, ep.start_time ASC
            ");
            $stmtScheme->execute([':exam_id' => $examId, ':class_id' => $classId]);
            $response['scheme'] = $stmtScheme->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        // 3. Fetch admit card if published and NOT restricted
        if ($admitCardPublished && !$admitCardRestricted) {
            $stmtAdmit = $pdo->prepare("
                SELECT esa.seat_number, esa.room_name, esa.bench_number, esa.seat_position,
                       s.name AS school_name, ay.name AS academic_year, c.name AS class_name, c.section AS class_section,
                       std.name AS student_name, std.roll_no
                FROM examination_seating_allocations esa
                JOIN examination_seating_plans esp ON esa.seating_plan_id = esp.id
                JOIN academic_years ay ON esp.academic_year_id = ay.id
                JOIN schools s ON esp.school_id = s.id
                JOIN students std ON esa.student_id = std.id
                LEFT JOIN classes c ON std.class_id = c.id
                WHERE esp.exam_id = :exam_id AND esa.student_id = :student_id
                LIMIT 1
            ");
            $stmtAdmit->execute([':exam_id' => $examId, ':student_id' => $studentId]);
            $admit = $stmtAdmit->fetch(PDO::FETCH_ASSOC);
            if ($admit) {
                $baseShort = $this->formatShortClassName($admit['class_name'] ?: '');
                $fullClassName = $baseShort;
                if (!empty($admit['class_section']) && strpos($fullClassName, $admit['class_section']) === false) {
                    $fullClassName .= ' - ' . $admit['class_section'];
                }

                $response['admit_card'] = [
                    'school_name' => $admit['school_name'],
                    'academic_year' => $admit['academic_year'],
                    'student_name' => $admit['student_name'],
                    'class_name' => $fullClassName ?: '—',
                    'roll_no' => $admit['roll_no'] ?: '—',
                    'room_name' => $admit['room_name'],
                    'bench_number' => $admit['bench_number'],
                    'seat_position' => $admit['seat_position'],
                    'seat_number' => $admit['seat_number'],
                ];
            }
        }

        // 4. Fetch result if published and NOT restricted
        if ($resultPublished && !$resultRestricted) {
            $stmtResult = $pdo->prepare("
                SELECT em.marks_obtained, em.is_absent, em.remarks, ep.max_marks, ep.passing_marks, s.name AS subject_name
                FROM examination_marks em
                JOIN examination_papers ep ON em.paper_id = ep.id
                JOIN subjects s ON ep.subject_id = s.id
                WHERE ep.exam_id = :exam_id AND em.student_id = :student_id
            ");
            $stmtResult->execute([':exam_id' => $examId, ':student_id' => $studentId]);
            $marks = $stmtResult->fetchAll(PDO::FETCH_ASSOC) ?: [];
            
            if (!empty($marks)) {
                $totalMax = 0;
                $totalObtained = 0;
                $allPassed = true;
                
                foreach ($marks as &$m) {
                    $m['max_marks'] = (float)$m['max_marks'];
                    $m['passing_marks'] = (float)$m['passing_marks'];
                    $m['marks_obtained'] = $m['marks_obtained'] !== null ? (float)$m['marks_obtained'] : null;
                    
                    if (!$m['is_absent'] && $m['marks_obtained'] !== null) {
                        $totalObtained += $m['marks_obtained'];
                        if ($m['marks_obtained'] < $m['passing_marks']) {
                            $allPassed = false;
                        }
                    } else {
                        $allPassed = false;
                    }
                    $totalMax += $m['max_marks'];
                }
                
                $response['result'] = [
                    'papers' => $marks,
                    'total_max_marks' => $totalMax,
                    'total_marks_obtained' => $totalObtained,
                    'status' => $allPassed ? 'Pass' : 'Fail'
                ];

                // Attach full report_card data for mobile view & download
                $allRC = $this->getPublishedReportCards($user);
                foreach ($allRC as $rc) {
                    if ((int)$rc['exam_id'] === $examId) {
                        $response['report_card'] = $rc;
                        break;
                    }
                }
            } else {
                $response['result_published'] = 0;
            }
        }

        return $response;
    }

    private function calculateTransportCharge(string $startDateStr, float $monthlyFee, string $targetMonthStr): float
    {
        $startDate = new \DateTime($startDateStr);
        $targetMonthDate = new \DateTime($targetMonthStr);

        $startYearMonth = $startDate->format('Y-m');
        $targetYearMonth = $targetMonthDate->format('Y-m');

        if ($targetYearMonth < $startYearMonth) {
            return 0.0;
        }

        if ($targetYearMonth === $startYearMonth) {
            $startDay = (int)$startDate->format('d');
            if ($startDay === 1) {
                return $monthlyFee;
            }
            $totalDays = (int)$startDate->format('t');
            $remainingDays = $totalDays - $startDay + 1;
            if ($remainingDays < 0) {
                $remainingDays = 0;
            }
            $dailyFee = round($monthlyFee / $totalDays, 2);
            return round($dailyFee * $remainingDays, 2);
        }

        return $monthlyFee;
    }

    public function syncTransportFees(int $schoolId, int $academicYearId, PDO $pdo): void
    {
        $stmtAY = $pdo->prepare("SELECT start_date, end_date FROM academic_years WHERE id = :ayid AND school_id = :sid LIMIT 1");
        $stmtAY->execute([':ayid' => $academicYearId, ':sid' => $schoolId]);
        $ay = $stmtAY->fetch(PDO::FETCH_ASSOC);
        if (!$ay) {
            return;
        }

        $ayStartDate = new \DateTime($ay['start_date']);
        $ayEndDate = new \DateTime($ay['end_date']);
        $currentDate = new \DateTime();

        $targetDate = $currentDate < $ayEndDate ? $currentDate : $ayEndDate;

        $stmtType = $pdo->prepare("SELECT id FROM additional_fee_types WHERE school_id = :sid AND academic_year_id = :ayid AND name = 'Transport Fees' LIMIT 1");
        $stmtType->execute([':sid' => $schoolId, ':ayid' => $academicYearId]);
        $typeId = $stmtType->fetchColumn();

        if ($typeId === false) {
            $stmtInsType = $pdo->prepare("
                INSERT INTO additional_fee_types (school_id, name, amount, academic_year_id, category)
                VALUES (:sid, 'Transport Fees', 0.0, :ayid, 'System Generated')
            ");
            $stmtInsType->execute([':sid' => $schoolId, ':ayid' => $academicYearId]);
            $typeId = (int)$pdo->lastInsertId();
        } else {
            $typeId = (int)$typeId;
        }

        $stmtConfigs = $pdo->prepare("SELECT * FROM student_transport_fees WHERE school_id = :sid AND academic_year_id = :ayid AND status = 'Active'");
        $stmtConfigs->execute([':sid' => $schoolId, ':ayid' => $academicYearId]);
        $configs = $stmtConfigs->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $stmtCheck = $pdo->prepare("
            SELECT id FROM additional_fee_payments 
            WHERE school_id = :sid AND student_id = :student_id AND fee_type_id = :fee_type_id AND fee_month = :fee_month 
            LIMIT 1
        ");

        $stmtInsPay = $pdo->prepare("
            INSERT INTO additional_fee_payments (school_id, student_id, fee_type_id, amount, status, fee_month)
            VALUES (:sid, :student_id, :fee_type_id, :amount, 'Pending', :fee_month)
        ");

        foreach ($configs as $cfg) {
            $studentId = (int)$cfg['student_id'];
            $monthlyFee = (float)$cfg['monthly_fee'];
            $startDateStr = $cfg['start_date'];
            $startDate = new \DateTime($startDateStr);

            $temp = new \DateTime($startDate->format('Y-m-01'));
            $endTemp = new \DateTime($targetDate->format('Y-m-01'));

            while ($temp <= $endTemp) {
                $tempStart = new \DateTime($temp->format('Y-m-01'));
                $tempEnd = new \DateTime($temp->format('Y-m-t'));

                if ($tempEnd >= $ayStartDate && $tempStart <= $ayEndDate) {
                    $monthStr = $temp->format('F Y');
                    $monthDateStr = $temp->format('Y-m-d');

                    $stmtCheck->execute([
                        ':sid' => $schoolId,
                        ':student_id' => $studentId,
                        ':fee_type_id' => $typeId,
                        ':fee_month' => $monthStr
                    ]);
                    $existingPaymentId = $stmtCheck->fetchColumn();

                    if ($existingPaymentId === false) {
                        $amount = $this->calculateTransportCharge($startDateStr, $monthlyFee, $monthDateStr);
                        if ($amount > 0) {
                            $stmtInsPay->execute([
                                ':sid' => $schoolId,
                                ':student_id' => $studentId,
                                ':fee_type_id' => $typeId,
                                ':amount' => $amount,
                                ':fee_month' => $monthStr
                            ]);
                        }
                    }
                }
                $temp->modify('+1 month');
            }
        }
    }

    public function getGameProgress(array $user): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int)$student['id'];
        $schoolId = (int)$student['school_id'];
        $studentWithClass = $this->repo->findWithClass($studentId) ?? $student;
        $className = $studentWithClass['class_name'] ?? '';

        $pdo = $this->repo->getPdo();

        // 1. Get or create game progress
        $stmt = $pdo->prepare("SELECT * FROM student_game_progress WHERE student_id = :student_id AND game_key = 'word-builder' LIMIT 1");
        $stmt->execute([':student_id' => $studentId]);
        $progress = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$progress) {
            $stmtInsert = $pdo->prepare("
                INSERT INTO student_game_progress 
                (student_id, school_id, game_key, coins, score, current_level, current_streak, highest_streak, correct_answers, wrong_answers, total_play_time)
                VALUES 
                (:student_id, :school_id, 'word-builder', 0, 0, 1, 0, 0, 0, 0, 0)
            ");
            $stmtInsert->execute([
                ':student_id' => $studentId,
                ':school_id' => $schoolId
            ]);
            $stmt->execute([':student_id' => $studentId]);
            $progress = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        // 2. Get learned words
        $stmtWords = $pdo->prepare("SELECT word FROM student_learned_words WHERE student_id = :student_id AND game_key = 'word-builder'");
        $stmtWords->execute([':student_id' => $studentId]);
        $words = $stmtWords->fetchAll(PDO::FETCH_COLUMN) ?: [];

        return [
            'progress' => [
                'coins' => (int)$progress['coins'],
                'score' => (int)$progress['score'],
                'current_level' => (int)$progress['current_level'],
                'current_streak' => (int)$progress['current_streak'],
                'highest_streak' => (int)$progress['highest_streak'],
                'correct_answers' => (int)$progress['correct_answers'],
                'wrong_answers' => (int)$progress['wrong_answers'],
                'total_play_time' => (int)$progress['total_play_time'],
                'last_login_reward_date' => $progress['last_login_reward_date']
            ],
            'learned_words' => $words,
            'student_class' => $className
        ];
    }

    public function syncGameProgress(array $user, array $data): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int)$student['id'];
        $schoolId = (int)$student['school_id'];
        $pdo = $this->repo->getPdo();

        // Check if progress already exists
        $stmt = $pdo->prepare("SELECT id FROM student_game_progress WHERE student_id = :student_id AND game_key = 'word-builder' LIMIT 1");
        $stmt->execute([':student_id' => $studentId]);
        $exists = $stmt->fetchColumn();

        if ($exists) {
            $stmtUpdate = $pdo->prepare("
                UPDATE student_game_progress 
                SET coins = :coins,
                    score = :score,
                    current_level = :current_level,
                    current_streak = :current_streak,
                    highest_streak = :highest_streak,
                    correct_answers = :correct_answers,
                    wrong_answers = :wrong_answers,
                    total_play_time = :total_play_time
                WHERE student_id = :student_id AND game_key = 'word-builder'
            ");
            $stmtUpdate->execute([
                ':coins' => (int)($data['coins'] ?? 0),
                ':score' => (int)($data['score'] ?? 0),
                ':current_level' => (int)($data['current_level'] ?? 1),
                ':current_streak' => (int)($data['current_streak'] ?? 0),
                ':highest_streak' => (int)($data['highest_streak'] ?? 0),
                ':correct_answers' => (int)($data['correct_answers'] ?? 0),
                ':wrong_answers' => (int)($data['wrong_answers'] ?? 0),
                ':total_play_time' => (int)($data['total_play_time'] ?? 0),
                ':student_id' => $studentId
            ]);
        } else {
            $stmtInsert = $pdo->prepare("
                INSERT INTO student_game_progress 
                (student_id, school_id, game_key, coins, score, current_level, current_streak, highest_streak, correct_answers, wrong_answers, total_play_time)
                VALUES 
                (:student_id, :school_id, 'word-builder', :coins, :score, :current_level, :current_streak, :highest_streak, :correct_answers, :wrong_answers, :total_play_time)
            ");
            $stmtInsert->execute([
                ':student_id' => $studentId,
                ':school_id' => $schoolId,
                ':coins' => (int)($data['coins'] ?? 0),
                ':score' => (int)($data['score'] ?? 0),
                ':current_level' => (int)($data['current_level'] ?? 1),
                ':current_streak' => (int)($data['current_streak'] ?? 0),
                ':highest_streak' => (int)($data['highest_streak'] ?? 0),
                ':correct_answers' => (int)($data['correct_answers'] ?? 0),
                ':wrong_answers' => (int)($data['wrong_answers'] ?? 0),
                ':total_play_time' => (int)($data['total_play_time'] ?? 0)
            ]);
        }

        // Save new learned words
        if (isset($data['new_words']) && is_array($data['new_words'])) {
            $stmtWord = $pdo->prepare("
                INSERT IGNORE INTO student_learned_words 
                (student_id, school_id, game_key, word) 
                VALUES 
                (:student_id, :school_id, 'word-builder', :word)
            ");
            foreach ($data['new_words'] as $w) {
                if (is_string($w) && !empty(trim($w))) {
                    $stmtWord->execute([
                        ':student_id' => $studentId,
                        ':school_id' => $schoolId,
                        ':word' => trim($w)
                    ]);
                }
            }
        }

        return $this->getGameProgress($user);
    }

    public function claimDailyLogin(array $user): array
    {
        $student = $this->resolveStudent($user);
        $studentId = (int)$student['id'];
        $schoolId = (int)$student['school_id'];
        $pdo = $this->repo->getPdo();

        $today = date('Y-m-d');

        // Check if progress already exists
        $stmt = $pdo->prepare("SELECT * FROM student_game_progress WHERE student_id = :student_id AND game_key = 'word-builder' LIMIT 1");
        $stmt->execute([':student_id' => $studentId]);
        $progress = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($progress) {
            if ($progress['last_login_reward_date'] === $today) {
                return [
                    'success' => false,
                    'message' => 'Daily login reward already claimed today.',
                    'progress' => [
                        'coins' => (int)$progress['coins'],
                        'last_login_reward_date' => $progress['last_login_reward_date']
                    ]
                ];
            }

            $newCoins = (int)$progress['coins'] + 20;
            $stmtUpdate = $pdo->prepare("
                UPDATE student_game_progress 
                SET coins = :coins, last_login_reward_date = :today
                WHERE student_id = :student_id AND game_key = 'word-builder'
            ");
            $stmtUpdate->execute([
                ':coins' => $newCoins,
                ':today' => $today,
                ':student_id' => $studentId
            ]);
        } else {
            $stmtInsert = $pdo->prepare("
                INSERT INTO student_game_progress 
                (student_id, school_id, game_key, coins, score, current_level, current_streak, highest_streak, correct_answers, wrong_answers, total_play_time, last_login_reward_date)
                VALUES 
                (:student_id, :school_id, 'word-builder', 20, 0, 1, 0, 0, 0, 0, 0, :today)
            ");
            $stmtInsert->execute([
                ':student_id' => $studentId,
                ':school_id' => $schoolId,
                ':today' => $today
            ]);
        }

        return [
            'success' => true,
            'message' => 'Daily login reward claimed successfully! +20 Coins.',
            'data' => $this->getGameProgress($user)
        ];
    }

    public function markNotificationRead(array $user, int $id, array $body = []): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? 'STUDENT');
        $pdo = $this->repo->getPdo();
        $this->ensureNotificationIsolationSchema($pdo);

        $scope = $this->resolveNotificationStudentScope($pdo, $user, [], $body);
        $nonAnn = $this->nonAnnouncementFilterSql('dn');

        if ($scope['is_student_side'] && !empty($scope['active_student_id'])) {
            $activeStudentId = (int)$scope['active_student_id'];
            $siblingCount = (int)$scope['sibling_count'];

            if ($id > 0) {
                $stmtRow = $pdo->prepare("
                    SELECT id, user_id, user_role, student_id
                    FROM dashboard_notifications
                    WHERE id = :id AND school_id = :school_id
                    LIMIT 1
                ");
                $stmtRow->execute([':id' => $id, ':school_id' => $schoolId]);
                $row = $stmtRow->fetch(PDO::FETCH_ASSOC);

                if ($row) {
                    $rowRole = strtoupper((string)($row['user_role'] ?? ''));
                    $rowUid = $row['user_id'] !== null ? (int)$row['user_id'] : null;

                    if ($row['student_id'] !== null) {
                        if ((int)$row['student_id'] === $activeStudentId
                            && ($rowUid === $userId || ($rowUid === null && in_array($rowRole, ['STUDENT', 'PARENT'], true)))) {
                            $stmt = $pdo->prepare("
                                UPDATE dashboard_notifications
                                SET is_read = 1
                                WHERE id = :id AND school_id = :school_id AND student_id = :stid
                            ");
                            $stmt->execute([
                                ':id' => $id,
                                ':school_id' => $schoolId,
                                ':stid' => $activeStudentId,
                            ]);
                        }
                    } else {
                        if ($rowUid === $userId || ($rowUid === null && $rowRole === $role)) {
                            $stmtState = $pdo->prepare("
                                INSERT INTO notification_student_states (notification_id, student_id, is_read, read_at)
                                VALUES (:nid, :stid, 1, NOW())
                                ON DUPLICATE KEY UPDATE is_read = 1, read_at = COALESCE(read_at, NOW())
                            ");
                            $stmtState->execute([':nid' => $id, ':stid' => $activeStudentId]);
                        }
                    }
                }
            } else {
                $module = strtolower((string)($body['module'] ?? ''));
                $eventKey = (string)($body['event_key'] ?? '');
                $link = (string)($body['link'] ?? '');
                $title = (string)($body['title'] ?? '');

                $mod = $this->buildNotificationModuleCondition($module, $eventKey, $link, $title, 'dn');
                if ($mod !== null) {
                    // 1. Mark personal student-scoped notifications read
                    $personalSql = "
                        UPDATE dashboard_notifications dn
                        SET dn.is_read = 1
                        WHERE dn.school_id = :sid
                          AND dn.is_read = 0
                          AND dn.student_id = :active_sid
                          AND (dn.user_id = :uid_p OR (dn.user_id IS NULL AND dn.user_role IN ('STUDENT', 'PARENT')))
                          AND {$nonAnn}
                          AND {$mod['sql']}
                    ";
                    $personalParams = array_merge([
                        ':sid' => $schoolId,
                        ':active_sid' => $activeStudentId,
                        ':uid_p' => $userId,
                    ], $mod['params']);
                    $stmtPersonal = $pdo->prepare($personalSql);
                    $stmtPersonal->execute($personalParams);

                    // 2. Mark matching broadcast notifications read ONLY for this sibling in notification_student_states
                    $broadcastCond = $this->broadcastStudentScopeConditionSql($siblingCount, 'dn');
                    $broadcastSelectSql = "
                        SELECT dn.id
                        FROM dashboard_notifications dn
                        LEFT JOIN notification_student_states nss
                               ON nss.notification_id = dn.id AND nss.student_id = :nss_sid
                        WHERE dn.school_id = :sid
                          AND dn.is_read = 0
                          AND COALESCE(nss.is_read, 0) = 0
                          AND COALESCE(nss.is_deleted, 0) = 0
                          AND {$broadcastCond}
                          AND {$nonAnn}
                          AND {$mod['sql']}
                    ";
                    $broadcastParams = array_merge([
                        ':nss_sid' => $activeStudentId,
                        ':sid' => $schoolId,
                        ':uid_b' => $userId,
                        ':role_b' => $role,
                    ], $mod['params']);
                    $stmtBroadcast = $pdo->prepare($broadcastSelectSql);
                    $stmtBroadcast->execute($broadcastParams);
                    $broadcastIds = $stmtBroadcast->fetchAll(PDO::FETCH_COLUMN) ?: [];

                    if (!empty($broadcastIds)) {
                        $stmtUpsertState = $pdo->prepare("
                            INSERT INTO notification_student_states (notification_id, student_id, is_read, read_at)
                            VALUES (:nid, :stid, 1, NOW())
                            ON DUPLICATE KEY UPDATE is_read = 1, read_at = COALESCE(read_at, NOW())
                        ");
                        foreach ($broadcastIds as $bnid) {
                            $stmtUpsertState->execute([':nid' => (int)$bnid, ':stid' => $activeStudentId]);
                        }
                    }
                }
            }

            return ['status' => 'success', 'success' => true];
        }

        // TEACHER or unlinked fallback path
        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE dashboard_notifications
                SET is_read = 1
                WHERE id = :id AND school_id = :school_id
            ");
            $stmt->execute([
                ':id' => $id,
                ':school_id' => $schoolId,
            ]);
        } else {
            $module = strtolower((string)($body['module'] ?? ''));
            $eventKey = (string)($body['event_key'] ?? '');
            $link = (string)($body['link'] ?? '');
            $title = (string)($body['title'] ?? '');

            $mod = $this->buildNotificationModuleCondition($module, $eventKey, $link, $title, 'dn');
            if ($mod !== null) {
                $extraStudentFilter = ($scope['is_student_side']) ? " AND dn.student_id IS NULL " : "";
                $query = "
                    UPDATE dashboard_notifications dn
                    SET dn.is_read = 1
                    WHERE dn.school_id = :sid
                      AND dn.is_read = 0
                      AND (dn.user_id = :uid OR (dn.user_role = :role AND dn.user_id IS NULL))
                      {$extraStudentFilter}
                      AND {$nonAnn}
                      AND {$mod['sql']}
                ";
                $params = array_merge([
                    ':sid' => $schoolId,
                    ':uid' => $userId,
                    ':role' => $role,
                ], $mod['params']);

                $stmt = $pdo->prepare($query);
                $stmt->execute($params);
            }
        }

        return ['status' => 'success', 'success' => true];
    }

    private function formatShortClassName(string $className): string
    {
        $trimmed = trim($className);

        if (preg_match('/\(([^)]+)\)/', $trimmed, $matches)) {
            return trim($matches[1]);
        }

        $lower = strtolower($trimmed);
        if (strpos($lower, 'lower kindergarten') !== false) {
            return 'LKG';
        }
        if (strpos($lower, 'upper kindergarten') !== false) {
            return 'UKG';
        }
        if (strpos($lower, 'playgroup') !== false || strpos($lower, 'play group') !== false) {
            return 'PG';
        }
        if (strpos($lower, 'pre nursery') !== false || strpos($lower, 'pre-nursery') !== false) {
            return 'Pre-Nur';
        }

        return $trimmed;
    }
}

