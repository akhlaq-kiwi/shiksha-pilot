<?php

declare(strict_types=1);

namespace App\Domain\Teacher\Services;

use App\Domain\SchoolAdmin\Repositories\AttendanceRepository;
use App\Domain\SchoolAdmin\Repositories\ExamRepository;
use App\Domain\Teacher\Repositories\AssignmentRepository;
use App\Domain\Teacher\Repositories\MaterialRepository;
use App\Domain\Teacher\Repositories\TeacherRepository;
use App\Shared\BaseService;
use App\Shared\Exceptions\ValidationException;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Pdf\SimplePdf;
use Psr\Log\LoggerInterface;
use PDO;

class TeacherService extends BaseService
{
    public function __construct(
        private TeacherRepository    $teacherRepo,
        private AssignmentRepository $assignmentRepo,
        private MaterialRepository   $materialRepo,
        private AttendanceRepository $attendanceRepo,
        private ExamRepository       $examRepo,
        ?LoggerInterface             $logger = null,
    ) {
        parent::__construct($logger);
    }

    public function getDashboard(int $userId, int $schoolId): array
    {
        $schedule = $this->getTodaySchedule($userId, $schoolId);
        $classes = $this->getMyClasses($userId, $schoolId, false);
        return [
            'schedule' => $schedule,
            'tasks' => [],
            'upcomingExams' => [],
            'classes' => $classes,
        ];
    }

    // -------------------------------------------------------------------------
    // Schedule / Classes
    // -------------------------------------------------------------------------

    /**
     * Return today's timetable entries for the authenticated teacher.
     */
    public function getTodaySchedule(int $teacherId, int $schoolId, ?string $date = null): array
    {
        $pdo = $this->teacherRepo->getPdo();
        $targetDate = $date ?? date('Y-m-d');
        $weekday = (new \DateTime($targetDate))->format('l');

        // Resolve teacher's staff ID using their user phone
        $stmtUser = $pdo->prepare("SELECT phone, role FROM users WHERE id = :id LIMIT 1");
        $stmtUser->execute([':id' => $teacherId]);
        $userObj = $stmtUser->fetch();
        if (!$userObj || !in_array($userObj['role'], ['TEACHER', 'PRINCIPAL'])) {
            return [];
        }
        $phone = $userObj['phone'];

        $stmtYear = $pdo->prepare("SELECT id FROM academic_years WHERE school_id = :sid AND (status = 'ACTIVE' OR is_current = 1) LIMIT 1");
        $stmtYear->execute([':sid' => $schoolId]);
        $workingYearId = $stmtYear->fetchColumn();
        if (!$workingYearId) {
            return [];
        }

        $stmtStaff = $pdo->prepare("SELECT id FROM staff WHERE school_id = :sid AND phone = :phone");
        $stmtStaff->execute([':sid' => $schoolId, ':phone' => $phone]);
        $staffIds = array_map('intval', $stmtStaff->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if (empty($staffIds) && isset($userObj['id'])) {
            $staffIds = [(int)$userObj['id']];
        }
        if (empty($staffIds)) {
            return [];
        }

        $inStaffIds = implode(',', $staffIds);

        // 1. Get the teacher's own scheduled periods for this weekday
        $stmtOwn = $pdo->prepare("
            SELECT t.*, c.name AS class_name, c.section AS class_section, s.name AS subject_name,
                   pc.start_time, pc.end_time
            FROM timetable t
            LEFT JOIN classes c ON t.class_id = c.id
            LEFT JOIN subjects s ON t.subject_id = s.id
            LEFT JOIN period_configurations pc ON t.period_number = pc.period_number AND t.school_id = pc.school_id AND pc.end_date IS NULL
            WHERE t.teacher_id IN ({$inStaffIds})
              AND t.day_of_week = :day
              AND (t.start_date IS NULL OR t.start_date <= :tdate1)
              AND (t.end_date IS NULL OR t.end_date >= :tdate2)
              AND (
                t.is_published = 1 OR 
                EXISTS (SELECT 1 FROM timetable t2 WHERE t2.class_id = t.class_id AND t2.day_of_week = t.day_of_week AND t2.is_published = 1)
              )
        ");
        $stmtOwn->execute([':day' => $weekday, ':tdate1' => $targetDate, ':tdate2' => $targetDate]);
        $ownPeriods = $stmtOwn->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // 2. Fetch backups where this teacher is assigned as a backup on this date
        $stmtBackup = $pdo->prepare("
            SELECT tb.id AS backup_record_id, t.*, c.name AS class_name, c.section AS class_section, s.name AS subject_name,
                   pc.start_time, pc.end_time
            FROM timetable_backups tb
            JOIN timetable t ON tb.timetable_id = t.id
            LEFT JOIN classes c ON t.class_id = c.id
            LEFT JOIN subjects s ON t.subject_id = s.id
            LEFT JOIN period_configurations pc ON t.period_number = pc.period_number AND t.school_id = pc.school_id AND pc.end_date IS NULL
            WHERE tb.backup_teacher_id IN ({$inStaffIds})
              AND tb.date = :date
              AND (t.start_date IS NULL OR t.start_date <= :tdate1)
              AND (t.end_date IS NULL OR t.end_date >= :tdate2)
        ");
        $stmtBackup->execute([':date' => $targetDate, ':tdate1' => $targetDate, ':tdate2' => $targetDate]);
        $backupPeriods = $stmtBackup->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // 3. Find if any of their own periods are replaced on this date
        $stmtReplaced = $pdo->prepare("
            SELECT timetable_id 
            FROM timetable_backups 
            WHERE date = :date AND school_id = :school_id
        ");
        $stmtReplaced->execute([':date' => $targetDate, ':school_id' => $schoolId]);
        $replacedTimetableIds = $stmtReplaced->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $replacedTimetableIds = array_map('intval', $replacedTimetableIds);

        // Filter out own periods that have been replaced
        $activeOwnPeriods = [];
        foreach ($ownPeriods as $op) {
            if (!in_array((int)$op['id'], $replacedTimetableIds, true)) {
                $op['is_backup'] = false;
                $op['room'] = 'Room ' . (100 + (int)$op['class_id']);
                $activeOwnPeriods[] = $op;
            }
        }

        // Format backup periods
        $formattedBackupPeriods = [];
        foreach ($backupPeriods as $bp) {
            $bp['is_backup'] = true;
            $bp['room'] = 'Room ' . (100 + (int)$bp['class_id']);
            $formattedBackupPeriods[] = $bp;
        }

        // 4. Combine both lists
        $combined = array_merge($activeOwnPeriods, $formattedBackupPeriods);

        // Sort by period_number
        usort($combined, function ($a, $b) {
            return (int)$a['period_number'] <=> (int)$b['period_number'];
        });

        // 5. Generate Free Periods from configurations
        $stmtPeriods = $pdo->prepare("
            SELECT * FROM period_configurations 
            WHERE school_id = :sid AND end_date IS NULL 
            ORDER BY period_number
        ");
        $stmtPeriods->execute([':sid' => $schoolId]);
        $periodConfigs = $stmtPeriods->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $periodsMap = [];
        foreach ($combined as $item) {
            $periodsMap[(int)$item['period_number']][] = $item;
        }

        $finalSchedule = [];
        foreach ($periodConfigs as $config) {
            $pNum = (int)$config['period_number'];
            if (isset($periodsMap[$pNum])) {
                foreach ($periodsMap[$pNum] as $item) {
                    $item['has_conflict'] = count($periodsMap[$pNum]) > 1;
                    $finalSchedule[] = $item;
                }
            } else {
                $finalSchedule[] = [
                    'is_free' => true,
                    'period_number' => $pNum,
                    'start_time' => $config['start_time'],
                    'end_time' => $config['end_time'],
                    'school_id' => $schoolId
                ];
            }
        }

        return $finalSchedule;
    }

    private function resolveRequestedAcademicYearId(PDO $pdo, int $schoolId, ?int $explicitAyId = null): ?int
    {
        $candidate = $explicitAyId;
        if ($candidate === null || $candidate <= 0) {
            $raw = $_SERVER['HTTP_X_ACADEMIC_YEAR_ID'] ?? $_SERVER['X_ACADEMIC_YEAR_ID'] ?? $_GET['academic_year_id'] ?? null;
            if ($raw !== null && is_numeric($raw) && (int)$raw > 0) {
                $candidate = (int)$raw;
            }
        }

        if ($candidate !== null && $candidate > 0) {
            $stmtCheck = $pdo->prepare("SELECT id FROM academic_years WHERE id = :id AND school_id = :sid LIMIT 1");
            $stmtCheck->execute([':id' => $candidate, ':sid' => $schoolId]);
            $found = $stmtCheck->fetchColumn();
            if ($found !== false) {
                return (int)$found;
            }
        }

        $stmtActive = $pdo->prepare("
            SELECT id FROM academic_years
            WHERE school_id = :sid AND (is_current = 1 OR status = 'ACTIVE')
            ORDER BY is_current DESC, start_date DESC, id DESC
            LIMIT 1
        ");
        $stmtActive->execute([':sid' => $schoolId]);
        $activeId = $stmtActive->fetchColumn();
        return $activeId !== false ? (int)$activeId : null;
    }

    public function getMyClasses(int $teacherId, int $schoolId, bool $onlyAssigned = false, array $user = [], ?int $academicYearId = null): array
    {
        $pdo = $this->teacherRepo->getPdo();
        $userPayload = !empty($user) ? $user : ['id' => $teacherId, 'school_id' => $schoolId];

        if ($onlyAssigned) {
            return $this->getTeacherAssignedClasses($pdo, $userPayload, $academicYearId);
        }

        $targetAyId = $this->resolveRequestedAcademicYearId($pdo, $schoolId, $academicYearId);
        if ($targetAyId !== null) {
            $stmt = $pdo->prepare("
                SELECT c.*, ay.name AS academic_year_name
                FROM classes c
                LEFT JOIN academic_years ay ON c.academic_year_id = ay.id
                WHERE c.school_id = :school_id AND c.academic_year_id = :ay_id
                ORDER BY c.name ASC, c.id ASC
            ");
            $stmt->execute([':school_id' => $schoolId, ':ay_id' => $targetAyId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $res = $this->teacherRepo->getClasses($teacherId, $schoolId);
        if (empty($res)) {
            $stmt = $pdo->prepare("
                SELECT c.*, ay.name AS academic_year_name 
                FROM classes c 
                LEFT JOIN academic_years ay ON c.academic_year_id = ay.id 
                WHERE c.school_id = :school_id 
                  AND (ay.is_current = 1 OR ay.status = 'ACTIVE' OR ay.id IS NULL)
                ORDER BY c.name ASC, c.id ASC
            ");
            $stmt->execute([':school_id' => $schoolId]);
            $res = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        return $res;
    }

    private function isPrincipal(\PDO $pdo, array $user): bool
    {
        $role = strtoupper((string)($user['role'] ?? ''));
        if ($role === 'PRINCIPAL' || $role === 'SCHOOL_ADMIN' || $role === 'ADMIN') {
            return true;
        }
        if (!empty($user['is_principal'])) {
            return true;
        }
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        if ($schoolId <= 0 || $userId <= 0) {
            return false;
        }
        $phone = trim((string)($user['phone'] ?? ''));
        if ($phone === '') {
            $stmt = $pdo->prepare("SELECT phone FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $phone = (string)$stmt->fetchColumn();
        }
        if ($phone === '') {
            return false;
        }
        $stmtStaff = $pdo->prepare("
            SELECT is_principal, role 
            FROM staff 
            WHERE school_id = :sid AND phone = :phone AND status = 'ACTIVE' 
            ORDER BY id DESC 
            LIMIT 1
        ");
        $stmtStaff->execute([':sid' => $schoolId, ':phone' => $phone]);
        $staff = $stmtStaff->fetch(\PDO::FETCH_ASSOC);
        if ($staff) {
            if (!empty($staff['is_principal']) || strtoupper((string)$staff['role']) === 'PRINCIPAL') {
                return true;
            }
        }
        return false;
    }

    private function validateClassTeacherAssignment(\PDO $pdo, array $user, int $classId): void
    {
        $schoolId = (int)$user['school_id'];
        
        $stmtUser = $pdo->prepare("SELECT id, phone, email, role FROM users WHERE id = :id AND school_id = :sid LIMIT 1");
        $stmtUser->execute([':id' => $user['id'], ':sid' => $schoolId]);
        $userObj = $stmtUser->fetch(\PDO::FETCH_ASSOC);
        if (!$userObj || (!in_array($userObj['role'], ['TEACHER', 'PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN'], true))) {
            throw new \App\Shared\Exceptions\ForbiddenException("Access denied.");
        }

        $mergedUser = array_merge($user, $userObj);

        // Principal / School Admin has oversight over all classes
        if ($this->isPrincipal($pdo, $mergedUser)) {
            return;
        }

        // Must be assigned as the class teacher for this class (check in the class's own academic year)
        $stmtClassAy = $pdo->prepare("SELECT academic_year_id FROM classes WHERE id = :cid AND school_id = :sid LIMIT 1");
        $stmtClassAy->execute([':cid' => $classId, ':sid' => $schoolId]);
        $classAyVal = $stmtClassAy->fetchColumn();
        $classAyId = ($classAyVal !== false && $classAyVal !== null) ? (int)$classAyVal : null;

        $assigned = $this->getTeacherAssignedClasses($pdo, $mergedUser, $classAyId);
        $assignedClassIds = array_map(function($c) { return (int)$c['id']; }, $assigned);

        if (!in_array($classId, $assignedClassIds, true)) {
            throw new \App\Shared\Exceptions\ForbiddenException("You are not assigned as the class teacher for this class.");
        }
    }

    public function getOutstandingStudents(array $user, ?int $requestClassId = null): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->attendanceRepo->getPdo();

        // 1. Resolve staff ID for this teacher
        $stmtStaff = $pdo->prepare("SELECT id FROM staff WHERE phone = :phone AND school_id = :sid ORDER BY id DESC LIMIT 1");
        $stmtStaff->execute([':phone' => $user['phone'] ?? '', ':sid' => $schoolId]);
        $staffId = (int)$stmtStaff->fetchColumn();

        if ($staffId <= 0) {
            return [
                'has_class' => false,
                'class_id' => null,
                'class_name' => null,
                'section' => null,
                'full_class_name' => null,
                'assigned_classes' => [],
                'students' => []
            ];
        }

        // 2. Resolve all classes assigned to this class teacher in the active academic year
        $stmtClass = $pdo->prepare("
            SELECT c.id, c.name, c.section, c.academic_year_id
            FROM class_teacher_assignments cta
            JOIN classes c ON cta.class_id = c.id
            JOIN academic_years ay ON c.academic_year_id = ay.id
            WHERE cta.teacher_id = :tid AND cta.school_id = :sid
              AND (ay.status = 'ACTIVE' OR ay.is_current = 1)
            ORDER BY c.name ASC, c.section ASC
        ");
        $stmtClass->execute([':tid' => $staffId, ':sid' => $schoolId]);
        $allClasses = $stmtClass->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        if (empty($allClasses)) {
            return [
                'has_class' => false,
                'class_id' => null,
                'class_name' => null,
                'section' => null,
                'full_class_name' => null,
                'assigned_classes' => [],
                'students' => []
            ];
        }

        $assignedClassesFormatted = array_map(function($c) {
            $cName = $c['name'] ?? '';
            $sec = $c['section'] ?? '';
            return [
                'id' => (int)$c['id'],
                'name' => $cName,
                'section' => $sec,
                'full_class_name' => (!empty($sec)) ? "{$cName}-{$sec}" : $cName,
            ];
        }, $allClasses);

        // Target class selection
        $classRow = $allClasses[0];
        if ($requestClassId !== null) {
            foreach ($allClasses as $cItem) {
                if ((int)$cItem['id'] === $requestClassId) {
                    $classRow = $cItem;
                    break;
                }
            }
        }

        $classId = (int)$classRow['id'];
        $className = $classRow['name'] ?? '';
        $section = $classRow['section'] ?? '';
        $fullClassName = (!empty($section)) ? "{$className}-{$section}" : $className;

        $workingYearId = (int)($classRow['academic_year_id'] ?? 0);
        if ($workingYearId <= 0) {
            $stmtAY = $pdo->prepare("SELECT id FROM academic_years WHERE school_id = :sid AND (is_current = 1 OR status = 'ACTIVE') LIMIT 1");
            $stmtAY->execute([':sid' => $schoolId]);
            $workingYearId = (int)$stmtAY->fetchColumn();
        }

        // 3. Fetch active students in class sorted by Roll No numeric ASC, then name ASC
        $stmtStu = $pdo->prepare("
            SELECT s.id, s.roll_no, s.first_name, s.middle_name, s.last_name, s.photo_path,
                   CASE 
                     WHEN s.last_name = '.' OR s.last_name IS NULL OR TRIM(s.last_name) = '' THEN 
                       TRIM(CONCAT(s.first_name, ' ', COALESCE(s.middle_name, '')))
                     ELSE 
                       TRIM(CONCAT(s.first_name, ' ', COALESCE(s.middle_name, ''), ' ', s.last_name))
                   END AS name
            FROM students s
            WHERE s.class_id = :cid AND s.school_id = :sid AND s.status = 'ACTIVE'
            ORDER BY CASE WHEN s.roll_no IS NULL OR s.roll_no = '' THEN 1 ELSE 0 END, CAST(s.roll_no AS UNSIGNED) ASC, name ASC
        ");
        $stmtStu->execute([':cid' => $classId, ':sid' => $schoolId]);
        $students = $stmtStu->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $resultList = [];
        foreach ($students as $stu) {
            $stuId = (int)$stu['id'];
            $dueAmt = $this->calculateStudentOutstandingBalance($pdo, $stuId, $schoolId, $workingYearId);

            $resultList[] = [
                'id' => $stuId,
                'roll_no' => $stu['roll_no'] ?? '',
                'name' => $stu['name'] ?? '',
                'photo_path' => $stu['photo_path'] ?? null,
                'outstanding_amount' => (int)round($dueAmt)
            ];
        }

        return [
            'has_class' => true,
            'class_id' => $classId,
            'class_name' => $className,
            'section' => $section,
            'full_class_name' => $fullClassName,
            'assigned_classes' => $assignedClassesFormatted,
            'students' => $resultList
        ];
    }

    private function calculateStudentOutstandingBalance(\PDO $pdo, int $studentId, int $schoolId, int $academicYearId): float
    {
        $stmtStu = $pdo->prepare("SELECT class_id FROM students WHERE id = :id AND school_id = :sid LIMIT 1");
        $stmtStu->execute([':id' => $studentId, ':sid' => $schoolId]);
        $classId = $stmtStu->fetchColumn();
        if ($classId === false || $classId === null) {
            return 0.0;
        }

        $stmtCfg = $pdo->prepare("
            SELECT monthly_fees FROM class_fee_configurations 
            WHERE school_id = :school_id AND class_id = :class_id AND academic_year_id = :academic_year_id
            LIMIT 1
        ");
        $stmtCfg->execute([
            ':school_id' => $schoolId,
            ':class_id' => $classId,
            ':academic_year_id' => $academicYearId
        ]);
        $cfgRow = $stmtCfg->fetch(\PDO::FETCH_ASSOC);
        $monthlyFees = [];
        if ($cfgRow) {
            $monthlyFees = json_decode($cfgRow['monthly_fees'], true) ?: [];
        }

        // Fetch paid amounts per month for this student in this academic year (including partial payments)
        $stmtPaid = $pdo->prepare("
            SELECT fee_month, COALESCE(SUM(amount_paid + COALESCE(discount_amount, 0)), 0) AS total_paid 
            FROM fee_payments 
            WHERE student_id = :student_id 
              AND school_id = :school_id 
              AND (academic_year_id = :academic_year_id OR academic_year_id IS NULL)
              AND UPPER(status) IN ('PAID', 'PARTIAL', 'COMPLETED')
            GROUP BY fee_month
        ");
        $stmtPaid->execute([
            ':student_id' => $studentId,
            ':school_id' => $schoolId,
            ':academic_year_id' => $academicYearId
        ]);
        $paidRows = $stmtPaid->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        $paidByMonth = [];
        foreach ($paidRows as $pRow) {
            $mKey = strtoupper(trim((string)$pRow['fee_month']));
            $paidByMonth[$mKey] = (float)$pRow['total_paid'];
        }

        $monthsToEvaluate = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
        $stmtAY = $pdo->prepare("SELECT start_date, end_date, status FROM academic_years WHERE id = :ayid AND school_id = :sid LIMIT 1");
        $stmtAY->execute([':ayid' => $academicYearId, ':sid' => $schoolId]);
        $ayRow = $stmtAY->fetch(\PDO::FETCH_ASSOC);
        if ($ayRow && !empty($ayRow['start_date']) && !empty($ayRow['end_date'])) {
            $monthsToEvaluate = $this->getMonthsDueUpToCurrentHelper($ayRow['start_date'], $ayRow['end_date'], $ayRow['status']);
        }

        $outstanding = 0.0;
        foreach ($monthsToEvaluate as $m) {
            $mUpper = strtoupper(trim($m));
            $totalConfiguredFee = isset($monthlyFees[$m]) ? (float)$monthlyFees[$m] : 0.0;
            $alreadyPaidForMonth = $paidByMonth[$mUpper] ?? 0.0;
            $remForMonth = max(0.0, round($totalConfiguredFee - $alreadyPaidForMonth, 2));
            $outstanding += $remForMonth;
        }

        $stmtAddPending = $pdo->prepare("
            SELECT COALESCE(SUM(afp.amount - (COALESCE(afp.amount_paid, 0) + COALESCE(afp.discount_amount, 0))), 0)
            FROM additional_fee_payments afp
            JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
            WHERE afp.student_id = :student_id
              AND afp.school_id = :school_id
              AND LOWER(afp.status) IN ('pending', 'partial')
              AND (aft.academic_year_id = :academic_year_id OR aft.academic_year_id IS NULL OR aft.name = 'Previous Year Dues')
        ");
        $stmtAddPending->execute([
            ':student_id' => $studentId,
            ':school_id' => $schoolId,
            ':academic_year_id' => $academicYearId
        ]);
        $outstanding += (float)$stmtAddPending->fetchColumn();

        return $outstanding;
    }

    private function getMonthsDueUpToCurrentHelper(string $startDateStr, string $endDateStr, ?string $status = 'ACTIVE'): array
    {
        $academicMonths = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
        
        if ($status === 'Archived') {
            return $academicMonths;
        }

        try {
            $now = new \DateTime();
            $endDate = new \DateTime($endDateStr);
            
            if ($now > $endDate) {
                return $academicMonths;
            }
            
            $currentMonthName = $now->format('F');
            $idx = array_search($currentMonthName, $academicMonths);
            if ($idx === false) {
                return $academicMonths;
            }
            
            return array_slice($academicMonths, 0, $idx + 1);
        } catch (\Throwable $e) {
            return $academicMonths;
        }
    }

    /**
     * Return active students belonging to a class within the teacher's school.
     *
     * @throws ValidationException when class_id is missing.
     */
    public function getStudentList(int $schoolId, ?int $classId, array $user = []): array
    {
        if ($classId === null) {
            throw new ValidationException('class_id query parameter is required');
        }

        $pdo  = $this->attendanceRepo->getPdo();

        if (!empty($user)) {
            $this->validateClassTeacherAssignment($pdo, $user, $classId);
        }

        $stmtYearStatus = $pdo->prepare("
            SELECT ay.status
            FROM classes c
            LEFT JOIN academic_years ay ON c.academic_year_id = ay.id
            WHERE c.id = :class_id AND c.school_id = :school_id
            LIMIT 1
        ");
        $stmtYearStatus->execute([':class_id' => $classId, ':school_id' => $schoolId]);
        $ayStatus = strtoupper(trim((string)($stmtYearStatus->fetchColumn() ?: '')));
        $statusFilter = $ayStatus === 'ARCHIVED'
            ? "s.status IN ('ACTIVE', 'Alumni')"
            : "s.status = 'ACTIVE'";

        $stmt = $pdo->prepare("
            SELECT s.*,
                   CASE 
                     WHEN s.last_name = '.' OR s.last_name IS NULL OR TRIM(s.last_name) = '' THEN 
                       TRIM(CONCAT(s.first_name, ' ', COALESCE(s.middle_name, '')))
                     ELSE 
                       TRIM(CONCAT(s.first_name, ' ', COALESCE(s.middle_name, ''), ' ', s.last_name))
                   END AS name,
                   c.name AS class_name, c.section
            FROM students s
            LEFT JOIN classes c ON s.class_id = c.id
            WHERE s.class_id = :class_id AND s.school_id = :school_id AND {$statusFilter}
              AND (s.academic_year_id = c.academic_year_id OR c.academic_year_id IS NULL OR s.academic_year_id IS NULL)
            ORDER BY CASE WHEN s.roll_no IS NULL OR s.roll_no = '' THEN 1 ELSE 0 END, CAST(s.roll_no AS UNSIGNED) ASC, name
        ");
        $stmt->execute([':class_id' => $classId, ':school_id' => $schoolId]);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // -------------------------------------------------------------------------
    // Attendance
    // -------------------------------------------------------------------------

    /**
     * Upsert a single attendance record.
     *
     * @throws ValidationException when student_id is missing.
     */
    public function markAttendance(array $user, array $data): array
    {
        $schoolId = (int)$user['school_id'];
        $pdo = $this->attendanceRepo->getPdo();

        $records = $data['students'] ?? $data['records'] ?? null;
        if (is_array($records) && !empty($records)) {
            $date = $data['date'] ?? date('Y-m-d');
            $classId = isset($data['class_id']) ? (int)$data['class_id'] : (isset($data['classId']) ? (int)$data['classId'] : null);

            if ($classId !== null) {
                $this->validateClassTeacherAssignment($pdo, $user, $classId);
            }

            // Boundary date validation (Strictly enforce active Academic Year)
            $stmt = $pdo->prepare("SELECT * FROM academic_years WHERE school_id = :sid AND (status = 'ACTIVE' OR is_current = 1) ORDER BY is_current DESC, id DESC LIMIT 1");
            $stmt->execute([':sid' => $schoolId]);
            $workingYear = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($workingYear) {
                $startDate = $workingYear['start_date'];
                $endDate = $workingYear['end_date'] ?? null;
                $today = date('Y-m-d');
                if ($date < $startDate) {
                    throw new ValidationException(['date' => "Cannot mark attendance before the academic year started ($startDate)."]);
                }
                if ($endDate && $date > $endDate) {
                    throw new ValidationException(['date' => "Cannot mark attendance after the academic year ended ($endDate)."]);
                }
                if ($date > $today) {
                    throw new ValidationException(['date' => "Cannot mark attendance for a future date."]);
                }
            }

            // Sunday validation
            if (date('N', strtotime($date)) == 7) {
                throw new ValidationException(['date' => 'Cannot mark attendance on a Sunday.']);
            }

            // Holiday validation
            $stmtHCheck = $pdo->prepare("SELECT id FROM holidays WHERE school_id = :sid AND date = :date LIMIT 1");
            $stmtHCheck->execute([':sid' => $schoolId, ':date' => $date]);
            if ($stmtHCheck->fetchColumn() !== false) {
                throw new ValidationException(['date' => 'Cannot mark attendance on a holiday.']);
            }

            $pdo->beginTransaction();
            $absentStudentIds = [];
            try {
                foreach ($records as $item) {
                    $stId = (int)($item['student_id'] ?? $item['id'] ?? 0);
                    if (!$stId) continue;
                    $stStatus = $item['status'] ?? 'Present';
                    $stClassId = isset($item['class_id']) ? (int)$item['class_id'] : $classId;

                    if (strtolower((string)$stStatus) === 'absent') {
                        $absentStudentIds[] = $stId;
                    }

                    $this->attendanceRepo->upsert([
                        ':school_id'  => $schoolId,
                        ':student_id' => $stId,
                        ':class_id'   => $stClassId,
                        ':date'       => $date,
                        ':status'     => $stStatus,
                        ':marked_by'  => (int) $user['id'],
                    ]);
                }
                $pdo->commit();

                $this->dispatchAbsentNotifications($pdo, $schoolId, $absentStudentIds, $date);

                return ['success' => true, 'date' => $date, 'count' => count($records)];
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        }

        $studentId = isset($data['student_id']) ? (int) $data['student_id'] : null;

        if ($studentId === null) {
            throw new ValidationException('student_id is required');
        }

        $date    = $data['date']     ?? date('Y-m-d');
        $status  = $data['status']   ?? 'Present';
        $classId = isset($data['class_id']) ? (int) $data['class_id'] : null;

        if ($classId !== null) {
            $this->validateClassTeacherAssignment($pdo, $user, $classId);
        }
        
        $stmt = $pdo->prepare("SELECT * FROM academic_years WHERE school_id = :sid AND (status = 'ACTIVE' OR is_current = 1) ORDER BY is_current DESC, id DESC LIMIT 1");
        $stmt->execute([':sid' => $schoolId]);
        $workingYear = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($workingYear) {
            $startDate = $workingYear['start_date'];
            $today = date('Y-m-d');
            if ($date < $startDate) {
                throw new ValidationException(['date' => "Cannot mark attendance before the academic year started ($startDate)."]);
            }
            if ($date > $today) {
                throw new ValidationException(['date' => "Cannot mark attendance for a future date."]);
            }
        }

        // Sunday validation
        if (date('N', strtotime($date)) == 7) {
            throw new ValidationException(['date' => 'Cannot mark attendance on a Sunday.']);
        }

        // Holiday validation
        $stmtHCheck = $pdo->prepare("SELECT id FROM holidays WHERE school_id = :sid AND date = :date LIMIT 1");
        $stmtHCheck->execute([':sid' => $schoolId, ':date' => $date]);
        if ($stmtHCheck->fetchColumn() !== false) {
            throw new ValidationException(['date' => 'Cannot mark attendance on a holiday.']);
        }

        $this->attendanceRepo->upsert([
            ':school_id'  => (int) $user['school_id'],
            ':student_id' => $studentId,
            ':class_id'   => $classId,
            ':date'       => $date,
            ':status'     => $status,
            ':marked_by'  => (int) $user['id'],
        ]);

        if (strtolower((string)$status) === 'absent') {
            $this->dispatchAbsentNotifications($pdo, $schoolId, [$studentId], $date);
        }

        return ['success' => true, 'date' => $date, 'status' => $status];
    }

    private function dispatchAbsentNotifications(PDO $pdo, int $schoolId, array $absentStudentIds, ?string $attendanceDate = null): void
    {
        if (empty($absentStudentIds)) return;
        $normalizedDate = $attendanceDate !== null ? substr(trim($attendanceDate), 0, 10) : date('Y-m-d');
        if ($normalizedDate !== date('Y-m-d')) {
            return;
        }
        try {
            $dispatcher = new \App\Shared\Notifications\PushDispatcher(
                $pdo,
                new \App\Shared\Notifications\FcmClient($pdo)
            );

            $stmtStudent = $pdo->prepare("
                SELECT id,
                       CASE 
                         WHEN last_name = '.' OR last_name IS NULL OR TRIM(last_name) = '' THEN 
                           TRIM(CONCAT(first_name, ' ', COALESCE(middle_name, '')))
                         ELSE 
                           TRIM(CONCAT(first_name, ' ', COALESCE(middle_name, ''), ' ', last_name))
                       END AS name
                FROM students 
                WHERE id = :id AND school_id = :sid 
                LIMIT 1
            ");

            $stmtUsers = $pdo->prepare("
                SELECT DISTINCT u.id AS user_id, u.role
                FROM students s
                JOIN users u ON u.school_id = s.school_id AND (
                    u.phone = s.student_mobile OR 
                    u.phone = s.parent_phone OR 
                    u.phone = s.father_phone OR 
                    u.phone = s.mother_phone OR 
                    u.phone = s.guardian_phone OR 
                    (u.email IS NOT NULL AND u.email = s.email AND u.email != '')
                )
                WHERE s.id = :st_id
                  AND s.school_id = :sid 
                  AND u.role IN ('STUDENT', 'PARENT')
            ");

            $uniqueAbsentIds = array_unique(array_map('intval', $absentStudentIds));

            foreach ($uniqueAbsentIds as $stId) {
                if ($stId <= 0) continue;

                $stmtStudent->execute([':id' => $stId, ':sid' => $schoolId]);
                $stRow = $stmtStudent->fetch(PDO::FETCH_ASSOC);
                $studentName = !empty($stRow['name']) ? $stRow['name'] : 'Student';

                $stmtUsers->execute([':st_id' => $stId, ':sid' => $schoolId]);
                $recipients = $stmtUsers->fetchAll(PDO::FETCH_ASSOC);

                if (!empty($recipients)) {
                    $title = "{$studentName} is Absent Today";
                    $message = "{$studentName} has been marked absent for today. Tap to view details.";
                    $dispatcher->toUsers(
                        $schoolId,
                        $recipients,
                        'ATTENDANCE_MARKED_ABSENT',
                        $title,
                        $message,
                        '/attendance',
                        $stId
                    );
                }
            }
        } catch (\Throwable $ne) {
            // Suppress notification errors so attendance commit is preserved
        }
    }

    public function getAttendanceHistory(int $teacherId, array $filters = [], array $user = []): array
    {
        $classId = isset($filters['class_id']) ? (int)$filters['class_id'] : null;
        if ($classId !== null && !empty($user)) {
            $pdo = $this->attendanceRepo->getPdo();
            $this->validateClassTeacherAssignment($pdo, $user, $classId);
        }
        if (!empty($user['school_id']) && empty($filters['school_id'])) {
            $filters['school_id'] = (int)$user['school_id'];
        }
        return $this->attendanceRepo->findByMarker($teacherId, $filters);
    }

    // -------------------------------------------------------------------------
    // Assignments
    // -------------------------------------------------------------------------

    public function getAssignments(int $teacherId, int $schoolId): array
    {
        return $this->assignmentRepo->findByTeacher($teacherId, $schoolId);
    }

    /**
     * @throws ValidationException when title is missing.
     */
    public function createAssignment(array $user, array $data): array
    {
        $title = trim($data['title'] ?? '');

        if ($title === '') {
            throw new ValidationException('Assignment title is required');
        }

        $id = $this->assignmentRepo->create([
            'school_id'   => (int) $user['school_id'],
            'class_id'    => isset($data['class_id'])   ? (int) $data['class_id']   : null,
            'subject_id'  => isset($data['subject_id']) ? (int) $data['subject_id'] : null,
            'teacher_id'  => (int) $user['id'],
            'title'       => $title,
            'description' => $data['description'] ?? null,
            'due_date'    => $data['due_date']    ?? null,
        ]);

        return $this->assignmentRepo->findById($id) ?? [];
    }

    // -------------------------------------------------------------------------
    // Learning Materials
    // -------------------------------------------------------------------------

    public function getMaterials(int $teacherId, int $schoolId): array
    {
        return $this->materialRepo->findByTeacher($teacherId, $schoolId);
    }

    /**
     * @throws ValidationException when title is missing.
     */
    public function createMaterial(array $user, array $data): array
    {
        $title = trim($data['title'] ?? '');

        if ($title === '') {
            throw new ValidationException('Material title is required');
        }

        $id = $this->materialRepo->create([
            'school_id'  => (int) $user['school_id'],
            'class_id'   => isset($data['class_id'])   ? (int) $data['class_id']   : null,
            'subject_id' => isset($data['subject_id']) ? (int) $data['subject_id'] : null,
            'teacher_id' => (int) $user['id'],
            'title'      => $title,
            'type'       => $data['type'] ?? 'Other',
            'url'        => $data['url']  ?? null,
        ]);

        return $this->materialRepo->findById($id) ?? [];
    }

    // -------------------------------------------------------------------------
    // Exams / Marks
    // -------------------------------------------------------------------------

    public function getExams(int $teacherId, int $schoolId): array
    {
        return $this->examRepo->findByTeacher($teacherId, $schoolId);
    }

    /**
     * Upsert exam marks for a student.
     *
     * @throws ValidationException when exam_id or student_id are missing.
     */
    public function enterMarks(array $data): array
    {
        $examId    = isset($data['exam_id'])    ? (int) $data['exam_id']    : null;
        $studentId = isset($data['student_id']) ? (int) $data['student_id'] : null;

        if ($examId === null || $studentId === null) {
            throw new ValidationException('exam_id and student_id are required');
        }

        $this->examRepo->upsertMarks([
            ':exam_id'        => $examId,
            ':student_id'     => $studentId,
            ':marks_obtained' => $data['marks_obtained'] ?? null,
            ':grade'          => $data['grade']          ?? null,
            ':remarks'        => $data['remarks']        ?? null,
        ]);

        return ['success' => true];
    }

    public function getSalaries(int $userId, int $schoolId): array
    {
        $pdo = $this->teacherRepo->getPdo();

        $defaultSalaryResponse = [
            'current_year' => [
                'academic_year_name' => '2026–2027',
                'salary' => 0.0,
                'payments' => []
            ],
            'previous_year' => [
                'academic_year_name' => '',
                'salary' => 0.0,
                'has_unpaid' => false,
                'payments' => []
            ]
        ];

        // 1. Get user details (role and phone)
        $stmtUser = $pdo->prepare("SELECT phone, role FROM users WHERE id = :id LIMIT 1");
        $stmtUser->execute([':id' => $userId]);
        $userObj = $stmtUser->fetch();
        if (!$userObj || !in_array($userObj['role'], ['TEACHER', 'PRINCIPAL'])) {
            return $defaultSalaryResponse;
        }
        $phone = $userObj['phone'];

        // 2. Get working academic year
        $stmtYear = $pdo->prepare("SELECT * FROM academic_years WHERE school_id = :sid AND (status = 'ACTIVE' OR is_current = 1) ORDER BY is_current DESC, id DESC LIMIT 1");
        $stmtYear->execute([':sid' => $schoolId]);
        $workingYear = $stmtYear->fetch();
        if (!$workingYear) {
            return $defaultSalaryResponse;
        }
        $currYearId = (int)$workingYear['id'];
        $currYearName = $workingYear['name'];
        $defaultSalaryResponse['current_year']['academic_year_name'] = $currYearName;

        // 3. Find active year staff record (fallback to any staff record by phone if academic_year_id differs)
        $stmtStaff = $pdo->prepare("SELECT * FROM staff WHERE school_id = :sid AND phone = :phone AND academic_year_id = :ayid LIMIT 1");
        $stmtStaff->execute([':sid' => $schoolId, ':phone' => $phone, ':ayid' => $currYearId]);
        $currStaff = $stmtStaff->fetch();
        if (!$currStaff) {
            $stmtStaff = $pdo->prepare("SELECT * FROM staff WHERE school_id = :sid AND phone = :phone ORDER BY id DESC LIMIT 1");
            $stmtStaff->execute([':sid' => $schoolId, ':phone' => $phone]);
            $currStaff = $stmtStaff->fetch();
        }
        if (!$currStaff) {
            return $defaultSalaryResponse;
        }
        $currStaffId = (int)$currStaff['id'];
        $currSalary = (float)($currStaff['salary'] ?? 0.0);

        // Find previous academic year & previous staff record
        $stmtPrevYear = $pdo->prepare("
            SELECT * FROM academic_years 
            WHERE school_id = :sid AND start_date < :curr_start_date 
            ORDER BY start_date DESC LIMIT 1
        ");
        $stmtPrevYear->execute([':sid' => $schoolId, ':curr_start_date' => $workingYear['start_date']]);
        $prevYear = $stmtPrevYear->fetch();
        $prevStaff = null;
        if ($prevYear) {
            $rawCurrEmpId = trim((string)($currStaff['employee_id'] ?? ''));
            if ($rawCurrEmpId !== '') {
                $stmtPrevStaff = $pdo->prepare("SELECT * FROM staff WHERE school_id = :sid AND academic_year_id = :ayid AND employee_id = :emp_id LIMIT 1");
                $stmtPrevStaff->execute([':sid' => $schoolId, ':ayid' => (int)$prevYear['id'], ':emp_id' => $rawCurrEmpId]);
                $prevStaff = $stmtPrevStaff->fetch();
            }
            if (!$prevStaff && !empty($phone)) {
                $digits = preg_replace('/[^0-9]/', '', $phone);
                $last10 = strlen($digits) >= 10 ? substr($digits, -10) : '';
                if ($last10 !== '') {
                    $stmtPrevStaff = $pdo->prepare("
                        SELECT * FROM staff
                        WHERE school_id = :sid AND academic_year_id = :ayid
                          AND (phone = :phone OR (phone IS NOT NULL AND RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = :last10))
                        LIMIT 1
                    ");
                    $stmtPrevStaff->execute([':sid' => $schoolId, ':ayid' => (int)$prevYear['id'], ':phone' => $phone, ':last10' => $last10]);
                } else {
                    $stmtPrevStaff = $pdo->prepare("SELECT * FROM staff WHERE school_id = :sid AND academic_year_id = :ayid AND phone = :phone LIMIT 1");
                    $stmtPrevStaff->execute([':sid' => $schoolId, ':ayid' => (int)$prevYear['id'], ':phone' => $phone]);
                }
                $prevStaff = $stmtPrevStaff->fetch();
            }
            if (!$prevStaff && !empty($currStaff['email'])) {
                $stmtPrevStaff = $pdo->prepare("SELECT * FROM staff WHERE school_id = :sid AND academic_year_id = :ayid AND LOWER(TRIM(email)) = LOWER(TRIM(:email)) LIMIT 1");
                $stmtPrevStaff->execute([':sid' => $schoolId, ':ayid' => (int)$prevYear['id'], ':email' => $currStaff['email']]);
                $prevStaff = $stmtPrevStaff->fetch();
            }
        }
        $prevStaffId = $prevStaff ? (int)$prevStaff['id'] : $currStaffId;
        $staffIds = array_filter(array_unique([$currStaffId, $prevStaffId]));
        if (!empty($currStaff['employee_id'])) {
            $stmtAllStaff = $pdo->prepare("SELECT id FROM staff WHERE school_id = :sid AND employee_id = :emp_id");
            $stmtAllStaff->execute([':sid' => $schoolId, ':emp_id' => $currStaff['employee_id']]);
            $staffIds = array_filter(array_unique(array_merge($staffIds, $stmtAllStaff->fetchAll(PDO::FETCH_COLUMN))));
        }
        if (!empty($phone)) {
            $stmtAllStaff = $pdo->prepare("SELECT id FROM staff WHERE school_id = :sid AND phone = :phone");
            $stmtAllStaff->execute([':sid' => $schoolId, ':phone' => $phone]);
            $staffIds = array_filter(array_unique(array_merge($staffIds, $stmtAllStaff->fetchAll(PDO::FETCH_COLUMN))));
        }
        if (!empty($currStaff['email'])) {
            $stmtAllStaff = $pdo->prepare("SELECT id FROM staff WHERE school_id = :sid AND LOWER(TRIM(email)) = LOWER(TRIM(:email))");
            $stmtAllStaff->execute([':sid' => $schoolId, ':email' => $currStaff['email']]);
            $staffIds = array_filter(array_unique(array_merge($staffIds, $stmtAllStaff->fetchAll(PDO::FETCH_COLUMN))));
        }
        $inStaffIds = implode(',', array_map('intval', $staffIds));

        // 4. Fetch paid months for current year
        $stmtPayments = $pdo->query("
            SELECT * FROM staff_payments 
            WHERE school_id = {$schoolId} 
              AND staff_id IN ({$inStaffIds}) 
              AND academic_year_id = {$currYearId}
              AND payment_month NOT LIKE 'Previous Year - %'
        ");
        $payments = $stmtPayments->fetchAll();
        $paymentsMap = [];
        foreach ($payments as $p) {
            $paymentsMap[$p['payment_month']] = $p;
        }

        // Generate months structure starting from teacher joining month
        $allAcademicMonths = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
        $startMonthIndex = 0;
        if (!empty($currStaff['joining_date'])) {
            try {
                $joiningDate = new \DateTime($currStaff['joining_date']);
                $joiningYM = $joiningDate->format('Y-m');
                $ayStartYear = (int)date('Y', strtotime($workingYear['start_date'] ?? date('Y-04-01')));

                $monthMap = [
                    'January' => '01', 'February' => '02', 'March' => '03',
                    'April' => '04', 'May' => '05', 'June' => '06',
                    'July' => '07', 'August' => '08', 'September' => '09',
                    'October' => '10', 'November' => '11', 'December' => '12'
                ];

                foreach ($allAcademicMonths as $idx => $mName) {
                    $mNum = $monthMap[$mName] ?? '01';
                    $mYear = ($idx >= 9) ? ($ayStartYear + 1) : $ayStartYear;
                    $targetYM = "{$mYear}-{$mNum}";
                    if ($targetYM >= $joiningYM) {
                        $startMonthIndex = $idx;
                        break;
                    }
                }
            } catch (\Exception $e) {
                $startMonthIndex = 0;
            }
        }
        $currAcademicMonths = array_slice($allAcademicMonths, $startMonthIndex);

        // Fetch allowed leaves configuration for this school
        $stmtSett = $pdo->prepare("SELECT allowed_leaves FROM teacher_attendance_settings WHERE school_id = :sid LIMIT 1");
        $stmtSett->execute([':sid' => $schoolId]);
        $allowedLeavesRaw = $stmtSett->fetchColumn();
        $allowedLeaves = ($allowedLeavesRaw !== false && $allowedLeavesRaw !== null && $allowedLeavesRaw !== '') ? (int)$allowedLeavesRaw : 0;

        $monthMapNums = [
            'January' => '01', 'February' => '02', 'March' => '03',
            'April' => '04', 'May' => '05', 'June' => '06',
            'July' => '07', 'August' => '08', 'September' => '09',
            'October' => '10', 'November' => '11', 'December' => '12'
        ];

        $currentPayments = [];
        foreach ($currAcademicMonths as $month) {
            if (isset($paymentsMap[$month])) {
                $currentPayments[] = [
                    'id' => (int)$paymentsMap[$month]['id'],
                    'month' => $month,
                    'salary' => (float)$paymentsMap[$month]['amount_paid'],
                    'disbursed_date' => $paymentsMap[$month]['payment_date'],
                    'status' => 'Paid'
                ];
            } else {
                $staffIdForCalc = !empty($currStaff['id']) ? (int)$currStaff['id'] : 0;
                $monthSalary = $this->calculateStaffMonthlySalary($pdo, $schoolId, $staffIdForCalc, $currSalary, $month, $workingYear ?: []);

                $currentPayments[] = [
                    'id' => 0,
                    'month' => $month,
                    'salary' => $monthSalary,
                    'disbursed_date' => null,
                    'status' => 'Pending'
                ];
            }
        }

        // 5. Handle previous academic year (only if the teacher actually existed in that previous year)
        $prevPayments = [];
        $hasUnpaidPrev = false;
        $prevYearName = '';
        $prevAcademicMonths = [];
        $oldPaidMonthsMap = [];
        $prevSalary = $currSalary;

        if ($prevYear && $prevStaff) {
            $prevYearId = (int)$prevYear['id'];
            $prevYearName = $prevYear['name'];
            $prevSalary = (float)($prevStaff['salary'] ?? $currSalary);

            // Find next academic year after $prevYear (if any)
            $stmtNextAy = $pdo->prepare("
                SELECT id FROM academic_years 
                WHERE school_id = :sid AND start_date > :prev_start_date 
                ORDER BY start_date ASC LIMIT 1
            ");
            $stmtNextAy->execute([':sid' => $schoolId, ':prev_start_date' => $prevYear['start_date']]);
            $nextAyId = (int)$stmtNextAy->fetchColumn();

            // Fetch all staff_payments matching previous year
            $stmtOldPaid = $pdo->prepare("
                SELECT * FROM staff_payments 
                WHERE school_id = :sid 
                  AND staff_id IN ({$inStaffIds}) 
                  AND (
                      (academic_year_id = :prev_ayid AND payment_month NOT LIKE 'Previous Year - %')
                      OR (
                          academic_year_id IN (
                              SELECT id FROM academic_years 
                              WHERE school_id = :sid_ay AND start_date > :prev_start_date
                          )
                          AND payment_month LIKE 'Previous Year - %'
                      )
                  )
            ");
            $paramsOldPaid = [
                ':sid' => $schoolId,
                ':prev_ayid' => $prevYearId,
                ':sid_ay' => $schoolId,
                ':prev_start_date' => $prevYear['start_date']
            ];
            $stmtOldPaid->execute($paramsOldPaid);
            $oldPaidRecords = $stmtOldPaid->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $oldPaidMonthsMap = [];
            foreach ($oldPaidRecords as $opr) {
                $mStr = trim(str_replace('Previous Year - ', '', $opr['payment_month']));
                $subMs = array_map('trim', explode(',', $mStr));
                foreach ($subMs as $sm) {
                    $rangeParts = preg_split('/[-–]/', $sm);
                    if (count($rangeParts) > 1) {
                        $allM = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
                        $sIdx = array_search(trim($rangeParts[0]), $allM);
                        $eIdx = array_search(trim($rangeParts[1]), $allM);
                        if ($sIdx !== false && $eIdx !== false) {
                            for ($i = $sIdx; $i <= $eIdx; $i++) {
                                $oldPaidMonthsMap[$allM[$i]] = $opr;
                            }
                        }
                    } else {
                        $oldPaidMonthsMap[$sm] = $opr;
                    }
                }
            }

            // Generate previous year months structure starting from joining month
            $prevAcademicMonths = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'];
            $prevStartMonthIndex = 0;
            $prevJoiningDateStr = !empty($prevStaff['joining_date']) ? $prevStaff['joining_date'] : (!empty($currStaff['joining_date']) ? $currStaff['joining_date'] : null);
            if (!empty($prevJoiningDateStr)) {
                try {
                    $joiningDate = new \DateTime($prevJoiningDateStr);
                    $joiningYM = $joiningDate->format('Y-m');
                    $ayStartYear = (int)date('Y', strtotime($prevYear['start_date'] ?? date('Y-04-01')));

                    $monthMap = [
                        'January' => '01', 'February' => '02', 'March' => '03',
                        'April' => '04', 'May' => '05', 'June' => '06',
                        'July' => '07', 'August' => '08', 'September' => '09',
                        'October' => '10', 'November' => '11', 'December' => '12'
                    ];

                    foreach ($prevAcademicMonths as $idx => $mName) {
                        $mNum = $monthMap[$mName] ?? '01';
                        $mYear = ($idx >= 9) ? ($ayStartYear + 1) : $ayStartYear;
                        $targetYM = "{$mYear}-{$mNum}";
                        if ($targetYM >= $joiningYM) {
                            $prevStartMonthIndex = $idx;
                            break;
                        }
                    }
                } catch (\Exception $e) {
                    $prevStartMonthIndex = 0;
                }
            }
            $prevAcademicMonths = array_slice($prevAcademicMonths, $prevStartMonthIndex);

            foreach ($prevAcademicMonths as $month) {
                if (isset($oldPaidMonthsMap[$month])) {
                    $rec = $oldPaidMonthsMap[$month];
                    $prevPayments[] = [
                        'id' => (int)$rec['id'],
                        'month' => $month,
                        'salary' => (float)$rec['amount_paid'],
                        'disbursed_date' => $rec['payment_date'],
                        'status' => 'Paid'
                    ];
                } else {
                    $monthSalary = $this->calculateStaffMonthlySalary($pdo, $schoolId, (int)$prevStaff['id'], $prevSalary, $month, $prevYear);

                    $prevPayments[] = [
                        'id' => 0,
                        'month' => $month,
                        'salary' => $monthSalary,
                        'disbursed_date' => null,
                        'status' => 'Pending'
                    ];
                    $hasUnpaidPrev = true;
                }
            }
        }

        return [
            'academic_year' => $workingYear ? $workingYear['name'] : '—',
            'base_salary' => $currSalary,
            'allowed_leaves' => $allowedLeaves,
            'payments' => $currentPayments,
            'current_year' => [
                'academic_year_name' => $workingYear ? $workingYear['name'] : '—',
                'salary' => $currSalary,
                'payments' => $currentPayments
            ],
            'previous_year' => [
                'academic_year_name' => $prevYearName,
                'salary' => $prevSalary,
                'has_unpaid' => $hasUnpaidPrev,
                'payments' => $prevPayments
            ],
            'previous_year_pending' => $hasUnpaidPrev ? [
                'academic_year_id' => $prevYear ? (int)$prevYear['id'] : 0,
                'academic_year_name' => $prevYearName,
                'salary' => $prevSalary,
                'pending_months' => array_values(array_filter($prevAcademicMonths ?? [], fn($m) => !isset($oldPaidMonthsMap[$m]))),
                'valid_months' => $prevAcademicMonths ?? [],
                'joining_month_proration' => $joiningProrationData ?? null
            ] : null
        ];
    }

    private function calculateStaffMonthlySalary(PDO $pdo, int $schoolId, int $staffId, float $baseSalary, string $monthName, array $workingYear): float
    {
        $monthMapNums = [
            'January' => '01', 'February' => '02', 'March' => '03',
            'April' => '04', 'May' => '05', 'June' => '06',
            'July' => '07', 'August' => '08', 'September' => '09',
            'October' => '10', 'November' => '11', 'December' => '12'
        ];
        $allAcademicMonths = [
            'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'
        ];
        $ayStartYear = !empty($workingYear['start_date']) ? (int)date('Y', strtotime($workingYear['start_date'])) : (int)date('Y');

        $mNum = $monthMapNums[$monthName] ?? '01';
        $mYearIndex = array_search($monthName, $allAcademicMonths);
        $mYear = ($mYearIndex !== false && $mYearIndex >= 9) ? ($ayStartYear + 1) : $ayStartYear;
        $ymPrefix = sprintf("%04d-%02d", $mYear, (int)$mNum);

        $startDate = "{$ymPrefix}-01";
        $totalDaysInMonth = (int)date('t', strtotime($startDate));
        $endDate = sprintf("%04d-%02d-%02d", $mYear, (int)$mNum, $totalDaysInMonth);

        $stmtStaff = $pdo->prepare("SELECT joining_date FROM staff WHERE id = :st_id LIMIT 1");
        $stmtStaff->execute([':st_id' => $staffId]);
        $joiningDateRaw = $stmtStaff->fetchColumn();
        $joiningDateStr = !empty($joiningDateRaw) ? substr((string)$joiningDateRaw, 0, 10) : '';

        $currentDate = date('Y-m-d');
        if ($currentDate <= $endDate) {
            // Month is currently in progress or in the future -> Return base salary (or joining month prorated salary)
            if ($joiningDateStr !== '') {
                try {
                    $joiningDateObj = new \DateTime((string)$joiningDateStr);
                    $joiningYM = $joiningDateObj->format('Y-m');
                    $targetYM = sprintf("%04d-%02d", $mYear, (int)$mNum);

                    if ($targetYM === $joiningYM) {
                        $daysInMonth = (int)$joiningDateObj->format('t');
                        $dayNum = (int)$joiningDateObj->format('d');
                        $workedDays = ($daysInMonth - $dayNum) + 1;
                        if ($workedDays < $daysInMonth && $workedDays > 0) {
                            return round(($workedDays / $daysInMonth) * $baseSalary);
                        }
                    }
                } catch (\Exception $e) {}
            }
            return $baseSalary;
        }

        // 1. Fetch Allowed Leaves & Late Penalty Amount
        $stmtSett = $pdo->prepare("SELECT allowed_leaves, late_penalty_amount FROM teacher_attendance_settings WHERE school_id = :sid LIMIT 1");
        $stmtSett->execute([':sid' => $schoolId]);
        $settRow = $stmtSett->fetch(PDO::FETCH_ASSOC);
        $allowedLeavesRaw = $settRow['allowed_leaves'] ?? null;
        $allowedLeaves = ($allowedLeavesRaw !== false && $allowedLeavesRaw !== null && $allowedLeavesRaw !== '') ? (int)$allowedLeavesRaw : 0;
        $latePenaltyAmount = (float)($settRow['late_penalty_amount'] ?? 0.0);

        // 2. Count Present days in month
        $stmtPres = $pdo->prepare("
            SELECT COUNT(*) FROM teacher_attendance 
            WHERE school_id = :sid AND staff_id = :st_id AND date >= :sdate AND date <= :edate AND status = 'Present'
        ");
        $stmtPres->execute([':sid' => $schoolId, ':st_id' => $staffId, ':sdate' => $startDate, ':edate' => $endDate]);
        $presentCount = (int)$stmtPres->fetchColumn();

        // 3. Count Leave days in month
        $stmtLeave = $pdo->prepare("
            SELECT COUNT(*) FROM teacher_attendance 
            WHERE school_id = :sid AND staff_id = :st_id AND date >= :sdate AND date <= :edate AND status = 'Leave'
        ");
        $stmtLeave->execute([':sid' => $schoolId, ':st_id' => $staffId, ':sdate' => $startDate, ':edate' => $endDate]);
        $leaveCount = (int)$stmtLeave->fetchColumn();

        // 4. Count Sundays in month (excluding pre-joining dates)
        $sundayCount = 0;
        for ($d = 1; $d <= $totalDaysInMonth; $d++) {
            $dtStr = sprintf("%04d-%02d-%02d", $mYear, (int)$mNum, $d);
            if ($joiningDateStr !== '' && $dtStr < $joiningDateStr) {
                continue;
            }
            if (date('N', strtotime($dtStr)) == 7) {
                $sundayCount++;
            }
        }

        // 5. Count Holidays in month (excluding Sundays and pre-joining dates)
        $stmtHol = $pdo->prepare("
            SELECT date FROM holidays 
            WHERE school_id = :sid AND date >= :sdate AND date <= :edate
        ");
        $stmtHol->execute([':sid' => $schoolId, ':sdate' => $startDate, ':edate' => $endDate]);
        $holidays = $stmtHol->fetchAll(PDO::FETCH_COLUMN);
        $holidayCount = 0;
        foreach ($holidays as $hDate) {
            if ($joiningDateStr !== '' && $hDate < $joiningDateStr) {
                continue;
            }
            if (date('N', strtotime($hDate)) != 7) {
                $holidayCount++;
            }
        }

        $paidLeaveDays = min($leaveCount, $allowedLeaves);
        $paidDays = $presentCount + $paidLeaveDays + $sundayCount + $holidayCount;

        $basePay = ($paidDays >= $totalDaysInMonth) ? $baseSalary : round(($paidDays / $totalDaysInMonth) * $baseSalary);

        if ($latePenaltyAmount > 0) {
            $stmtLate = $pdo->prepare("
                SELECT COUNT(*) FROM teacher_attendance 
                WHERE school_id = :sid AND staff_id = :st_id AND date >= :sdate AND date <= :edate AND status = 'Present' AND is_late = 1
            ");
            $stmtLate->execute([':sid' => $schoolId, ':st_id' => $staffId, ':sdate' => $startDate, ':edate' => $endDate]);
            $lateDaysCount = (int)$stmtLate->fetchColumn();
            $latePenaltyDeduction = $lateDaysCount * $latePenaltyAmount;
            return max(0.0, (float)($basePay - $latePenaltyDeduction));
        }

        return (float)$basePay;
    }

    public function getSalarySlip(int $userId, int $schoolId, int $paymentId): array
    {
        $pdo = $this->teacherRepo->getPdo();

        // 1. Get user phone & email
        $stmtUser = $pdo->prepare("SELECT phone, email FROM users WHERE id = :id LIMIT 1");
        $stmtUser->execute([':id' => $userId]);
        $uRow = $stmtUser->fetch(PDO::FETCH_ASSOC);
        $phone = $uRow['phone'] ?? '';
        $cleanPhone = preg_replace('/\D/', '', $phone);
        $last10 = strlen($cleanPhone) >= 10 ? substr($cleanPhone, -10) : $cleanPhone;

        // 2. Fetch staff payment details
        $stmt = $pdo->prepare("
            SELECT sp.*, st.id AS staff_id, st.name AS staff_name, st.employee_id, st.role, st.department, st.salary AS base_salary, st.joining_date,
                   sch.name AS school_name, sch.logo_path,
                   ay.start_date AS ay_start_date, ay.end_date AS ay_end_date, ay.name AS ay_name
            FROM staff_payments sp
            JOIN staff st ON sp.staff_id = st.id
            JOIN schools sch ON sp.school_id = sch.id
            LEFT JOIN academic_years ay ON sp.academic_year_id = ay.id
            WHERE sp.id = :id AND sp.school_id = :sid
            LIMIT 1
        ");
        $stmt->execute([':id' => $paymentId, ':sid' => $schoolId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            throw new NotFoundException('Salary payment record not found');
        }

        // Verify this payment belongs to this teacher (or teacher's associated staff record)
        $staffIds = $this->getTeacherStaffIds($pdo, ['id' => $userId, 'school_id' => $schoolId, 'phone' => $phone, 'email' => $uRow['email'] ?? '']);
        if (!in_array((int)$payment['staff_id'], $staffIds, true) && (string)$payment['phone'] !== (string)$phone && substr(preg_replace('/\D/', '', (string)($payment['phone'] ?? '')), -10) !== $last10) {
            // Also allow if user is Principal or School Admin
            $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = :id LIMIT 1");
            $stmtRole->execute([':id' => $userId]);
            $userRole = $stmtRole->fetchColumn();
            if ($userRole !== 'PRINCIPAL' && $userRole !== 'SCHOOL_ADMIN' && $userRole !== 'ADMIN') {
                throw new NotFoundException('Salary payment record not found for this user');
            }
        }

        // Compute attendance breakdown & deductions
        $details = $this->computeSalaryBreakdownDetails($pdo, $payment);

        // 3. Generate PDF content
        $pdf = new SimplePdf();
        
        $months = [
            '01' => 'January', '02' => 'February', '03' => 'March', '04' => 'April',
            '05' => 'May', '06' => 'June', '07' => 'July', '08' => 'August',
            '09' => 'September', '10' => 'October', '11' => 'November', '12' => 'December'
        ];
        
        // Format payment date
        $paymentDateFormatted = '—';
        if (!empty($payment['payment_date'])) {
            $parts = explode('-', $payment['payment_date']);
            if (count($parts) === 3) {
                $mWord = $months[$parts[1]] ?? '';
                $paymentDateFormatted = "{$parts[2]} {$mWord} {$parts[0]}";
            }
        }

        $lines = [
            "School: " . strtoupper($payment['school_name']),
            "Logo Path: " . ($payment['logo_path'] ?? ''),
            "---",
            "Employee Name: " . $payment['staff_name'],
            "Employee ID: " . ($payment['employee_id'] ?: '—'),
            "Designation: " . ($payment['role'] ?: 'Teacher'),
            "Department: " . ($payment['department'] ?: 'General'),
            "Academic Year: " . ($payment['ay_name'] ?: ($details['year'] . '-' . ($details['year'] + 1))),
            "Month: " . $payment['payment_month'] . ' ' . $details['year'],
            "Payment Month: " . $payment['payment_month'],
            "Payment Date: " . $paymentDateFormatted,
            "Transaction ID: TXN-SL-" . str_pad((string)$payment['id'], 5, '0', STR_PAD_LEFT),
            "Status: PAID",
            "---",
            "Base Salary: " . number_format($details['base_salary'], 2),
            "Total Days: " . $details['total_days'] . " Days",
            "Paid Days: " . $details['paid_days'] . " Days",
            "Present Days: " . $details['present_count'] . " Days",
            "Paid Leaves: " . $details['paid_leave_count'] . " Day(s)",
            "Unpaid Leaves: " . $details['unpaid_leave_count'] . " Day(s)",
            "Sundays & Holidays: " . ($details['sunday_count'] + $details['holiday_count']) . " Days",
            "Absent Days: " . $details['pure_absent_count'] . " Days",
            "Absent Dates: " . ($details['pure_absent_dates_display'] ?: 'None'),
            "Unpaid Leave Dates: " . ($details['unpaid_leave_dates_display'] ?: 'None'),
            "Paid Leave Dates: " . ($details['paid_leave_dates_display'] ?: 'None'),
            "All Unpaid Dates: " . $details['absent_dates_display'],
            "Attendance Deduction: " . number_format($details['attendance_deduction'], 2),
            "Late Penalty Deduction: " . number_format($details['late_penalty_deduction'], 2),
            "Amount Disbursed: " . number_format((float)$payment['amount_paid'], 2),
            "Disbursed Date: " . $paymentDateFormatted,
            "---",
            "This is a computer-generated salary slip. No signature is required."
        ];

        $pdfData = $pdf->render("SALARY SLIP", $lines);
        $filename = "Salary_Slip_" . str_replace(' ', '_', $payment['payment_month']) . ".pdf";

        return [
            'data' => $pdfData,
            'filename' => $filename
        ];
    }

    public function computeSalaryBreakdownDetails(PDO $pdo, array $payment): array
    {
        $schoolId = (int)$payment['school_id'];
        $staffId = (int)$payment['staff_id'];
        $month = trim($payment['payment_month'] ?? '');
        $baseSalary = (float)($payment['base_salary'] ?? $payment['amount_paid'] ?? 0.0);
        $joiningDate = $payment['joining_date'] ?? null;

        $monthMapNums = [
            'January' => '01', 'February' => '02', 'March' => '03',
            'April' => '04', 'May' => '05', 'June' => '06',
            'July' => '07', 'August' => '08', 'September' => '09',
            'October' => '10', 'November' => '11', 'December' => '12'
        ];
        $allAcademicMonths = [
            'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December', 'January', 'February', 'March'
        ];
        $ayStartYear = !empty($payment['ay_start_date']) ? (int)date('Y', strtotime($payment['ay_start_date'])) : (int)date('Y');
        $mNum = $monthMapNums[$month] ?? (!empty($payment['payment_date']) ? date('m', strtotime($payment['payment_date'])) : '01');
        $mYearIndex = array_search($month, $allAcademicMonths);
        $mYear = ($mYearIndex !== false && $mYearIndex >= 9) ? ($ayStartYear + 1) : $ayStartYear;
        $ymPrefix = sprintf("%04d-%02d", $mYear, (int)$mNum);

        $startDate = "{$ymPrefix}-01";
        $totalDaysInMonth = (int)date('t', strtotime($startDate));
        $endDate = sprintf("%04d-%02d-%02d", $mYear, (int)$mNum, $totalDaysInMonth);

        // Settings
        $stmtSett = $pdo->prepare("SELECT allowed_leaves, late_penalty_amount FROM teacher_attendance_settings WHERE school_id = :sid LIMIT 1");
        $stmtSett->execute([':sid' => $schoolId]);
        $settRow = $stmtSett->fetch(PDO::FETCH_ASSOC);
        $allowedLeaves = (isset($settRow['allowed_leaves']) && $settRow['allowed_leaves'] !== '') ? (int)$settRow['allowed_leaves'] : 0;
        $latePenaltyAmount = (float)($settRow['late_penalty_amount'] ?? 0.0);

        // Holidays
        $stmtHol = $pdo->prepare("SELECT date, name FROM holidays WHERE school_id = :sid AND date >= :sdate AND date <= :edate");
        $stmtHol->execute([':sid' => $schoolId, ':sdate' => $startDate, ':edate' => $endDate]);
        $holidayRows = $stmtHol->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $holidayMap = [];
        foreach ($holidayRows as $h) {
            $holidayMap[$h['date']] = $h['name'];
        }

        // Attendance
        $stmtAtt = $pdo->prepare("SELECT date, status, is_late FROM teacher_attendance WHERE school_id = :sid AND staff_id = :st_id AND date >= :sdate AND date <= :edate ORDER BY date ASC");
        $stmtAtt->execute([':sid' => $schoolId, ':st_id' => $staffId, ':sdate' => $startDate, ':edate' => $endDate]);
        $attRows = $stmtAtt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $attendanceMap = [];
        foreach ($attRows as $a) {
            $attendanceMap[$a['date']] = $a;
        }

        $presentDates = [];
        $leaveDates = [];
        $absentDates = [];
        $sundayDates = [];
        $holidayDates = [];
        $lateDates = [];
        $preJoiningDates = [];

        for ($d = 1; $d <= $totalDaysInMonth; $d++) {
            $dateStr = sprintf("%04d-%02d-%02d", $mYear, (int)$mNum, $d);

            if (!empty($joiningDate) && $dateStr < $joiningDate) {
                $preJoiningDates[] = $dateStr;
                continue;
            }

            if (date('N', strtotime($dateStr)) == 7) {
                $sundayDates[] = $dateStr;
                continue;
            }

            if (isset($holidayMap[$dateStr])) {
                $holidayDates[] = $dateStr;
                continue;
            }

            if (isset($attendanceMap[$dateStr])) {
                $rec = $attendanceMap[$dateStr];
                if ($rec['status'] === 'Present') {
                    $presentDates[] = $dateStr;
                    if (!empty($rec['is_late'])) {
                        $lateDates[] = $dateStr;
                    }
                } elseif ($rec['status'] === 'Leave') {
                    $leaveDates[] = $dateStr;
                } else {
                    $absentDates[] = $dateStr;
                }
            } else {
                $absentDates[] = $dateStr;
            }
        }

        $presentCount = count($presentDates);
        $leaveCount = count($leaveDates);
        $sundayCount = count($sundayDates);
        $holidayCount = count($holidayDates);
        $preJoiningCount = count($preJoiningDates);

        $paidLeaveDays = min($leaveCount, $allowedLeaves);
        $unpaidLeaveDays = max(0, $leaveCount - $allowedLeaves);
        
        $paidLeaveDates = [];
        $unpaidLeaveDates = [];
        if ($paidLeaveDays > 0) {
            $paidLeaveDates = array_slice($leaveDates, 0, $paidLeaveDays);
        }
        if ($unpaidLeaveDays > 0) {
            $unpaidLeaveDates = array_slice($leaveDates, $paidLeaveDays);
        }
        
        $allUnpaidDates = array_merge($absentDates, $unpaidLeaveDates);
        sort($allUnpaidDates);

        $paidDays = $presentCount + $paidLeaveDays + $sundayCount + $holidayCount;
        
        $latePenaltyDeduction = 0.0;
        if ($latePenaltyAmount > 0 && count($lateDates) > 0) {
            $latePenaltyDeduction = count($lateDates) * $latePenaltyAmount;
        }
        
        $amountPaid = (float)($payment['amount_paid'] ?? 0.0);
        $totalDeduction = max(0.0, $baseSalary - $amountPaid);
        $attendanceDeduction = max(0.0, $totalDeduction - $latePenaltyDeduction);

        $monthShort = substr($month, 0, 3);

        $formattedPureAbsentDates = [];
        foreach ($absentDates as $ad) {
            $formattedPureAbsentDates[] = date('d', strtotime($ad));
        }
        $pureAbsentDatesDisplay = !empty($formattedPureAbsentDates)
            ? implode(', ', $formattedPureAbsentDates) . ' ' . $monthShort
            : '';

        $formattedUnpaidLeaveDates = [];
        foreach ($unpaidLeaveDates as $uld) {
            $formattedUnpaidLeaveDates[] = date('d', strtotime($uld));
        }
        $unpaidLeaveDatesDisplay = !empty($formattedUnpaidLeaveDates)
            ? implode(', ', $formattedUnpaidLeaveDates) . ' ' . $monthShort
            : '';

        $formattedPaidLeaveDates = [];
        foreach ($paidLeaveDates as $pld) {
            $formattedPaidLeaveDates[] = date('d', strtotime($pld));
        }
        $paidLeaveDatesDisplay = !empty($formattedPaidLeaveDates)
            ? implode(', ', $formattedPaidLeaveDates) . ' ' . $monthShort
            : '';

        $formattedAbsentDates = [];
        foreach ($allUnpaidDates as $ud) {
            $formattedAbsentDates[] = date('d', strtotime($ud));
        }
        $absentDatesDisplay = !empty($formattedAbsentDates) 
            ? implode(', ', $formattedAbsentDates) . ' ' . $monthShort
            : 'None (Full Attendance)';

        return [
            'base_salary' => $baseSalary,
            'total_days' => $totalDaysInMonth,
            'paid_days' => $paidDays,
            'present_count' => $presentCount,
            'leave_count' => $leaveCount,
            'allowed_leaves' => $allowedLeaves,
            'paid_leave_count' => $paidLeaveDays,
            'paid_leave_dates' => $paidLeaveDates,
            'paid_leave_dates_display' => $paidLeaveDatesDisplay,
            'unpaid_leave_count' => $unpaidLeaveDays,
            'unpaid_leave_dates' => $unpaidLeaveDates,
            'unpaid_leave_dates_display' => $unpaidLeaveDatesDisplay,
            'pure_absent_count' => count($absentDates),
            'pure_absent_dates' => $absentDates,
            'pure_absent_dates_display' => $pureAbsentDatesDisplay,
            'sunday_count' => $sundayCount,
            'holiday_count' => $holidayCount,
            'pre_joining_count' => $preJoiningCount,
            'absent_count' => count($allUnpaidDates),
            'absent_dates_list' => $allUnpaidDates,
            'absent_dates_display' => $absentDatesDisplay,
            'late_count' => count($lateDates),
            'late_penalty_amount' => $latePenaltyAmount,
            'late_penalty_deduction' => $latePenaltyDeduction,
            'attendance_deduction' => $attendanceDeduction,
            'amount_paid' => $amountPaid,
            'month' => $month,
            'year' => $mYear
        ];
    }

    private function getTeacherStaffIds(PDO $pdo, array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);

        $phone = trim((string)($user['phone'] ?? ''));
        $email = trim((string)($user['email'] ?? ''));

        if ($userId > 0 && ($phone === '' || $email === '')) {
            $stmtUser = $pdo->prepare("SELECT phone, email FROM users WHERE id = :id LIMIT 1");
            $stmtUser->execute([':id' => $userId]);
            $uRow = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                if ($phone === '') $phone = trim((string)($uRow['phone'] ?? ''));
                if ($email === '') $email = trim((string)($uRow['email'] ?? ''));
            }
        }

        $ids = [];
        if ($userId > 0) {
            $ids[] = $userId;
        }

        $cleanPhone = preg_replace('/\D/', '', $phone);
        $last10Phone = strlen($cleanPhone) >= 10 ? substr($cleanPhone, -10) : $cleanPhone;

        $stmtStaff = $pdo->prepare("SELECT id, phone, email FROM staff WHERE school_id = :sid");
        $stmtStaff->execute([':sid' => $schoolId]);
        $allStaff = $stmtStaff->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($allStaff as $st) {
            $stId = (int)$st['id'];
            $stEmail = trim((string)($st['email'] ?? ''));
            $stPhone = preg_replace('/\D/', '', (string)($st['phone'] ?? ''));
            $stLast10 = strlen($stPhone) >= 10 ? substr($stPhone, -10) : $stPhone;

            if ($email !== '' && !empty($stEmail) && strtolower($email) === strtolower($stEmail)) {
                $ids[] = $stId;
            } elseif ($last10Phone !== '' && !empty($stLast10) && $last10Phone === $stLast10) {
                $ids[] = $stId;
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function getTeacherAssignedClasses(PDO $pdo, array $user, ?int $academicYearId = null): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $role = strtoupper((string)($user['role'] ?? ''));
        $isPrincipalOrAdmin = in_array($role, ['PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN'], true) || $this->isPrincipal($pdo, $user);
        $targetAyId = $this->resolveRequestedAcademicYearId($pdo, $schoolId, $academicYearId);

        $filterUnsectioned = function(array $list): array {
            $hasSections = [];
            foreach ($list as $c) {
                $name = strtolower(trim((string)($c['name'] ?? '')));
                $sec = trim((string)($c['section'] ?? ''));
                if ($sec !== '') {
                    $hasSections[$name] = true;
                }
            }
            $res = [];
            foreach ($list as $c) {
                $name = strtolower(trim((string)($c['name'] ?? '')));
                $sec = trim((string)($c['section'] ?? ''));
                if ($sec === '' && !empty($hasSections[$name])) {
                    continue; // Skip unsectioned duplicate since sectioned entries exist
                }
                $res[] = $c;
            }
            return $res;
        };

        $ayCondition = $targetAyId !== null
            ? "c.academic_year_id = :ay_id"
            : "(ay.status = 'ACTIVE' OR ay.is_current = 1)";

        // Principal / School Admin can access all school classes in the working academic year
        if ($isPrincipalOrAdmin) {
            $stmtAll = $pdo->prepare("
                SELECT DISTINCT c.id, c.name, c.section, c.academic_year_id
                FROM classes c
                JOIN academic_years ay ON c.academic_year_id = ay.id
                WHERE c.school_id = :sid
                  AND {$ayCondition}
                ORDER BY c.name ASC, c.section ASC
            ");
            $params = [':sid' => $schoolId];
            if ($targetAyId !== null) {
                $params[':ay_id'] = $targetAyId;
            }
            $stmtAll->execute($params);
            $allSchoolClasses = $stmtAll->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (!empty($allSchoolClasses)) {
                return $filterUnsectioned($allSchoolClasses);
            }
            return [];
        }

        $staffIds = $this->getTeacherStaffIds($pdo, $user);
        if (empty($staffIds)) {
            return [];
        }

        $inClause = implode(',', array_map('intval', $staffIds));

        // 1. Fetch direct class assignments belonging to working academic year
        $stmtAssign = $pdo->prepare("
            SELECT DISTINCT c.id, c.name, c.section, c.academic_year_id
            FROM class_teacher_assignments cta
            JOIN classes c ON cta.class_id = c.id
            JOIN academic_years ay ON c.academic_year_id = ay.id
            WHERE cta.school_id = :sid AND cta.teacher_id IN ({$inClause})
              AND {$ayCondition}
            ORDER BY c.name ASC, c.section ASC
        ");
        $paramsAssign = [':sid' => $schoolId];
        if ($targetAyId !== null) {
            $paramsAssign[':ay_id'] = $targetAyId;
        }
        $stmtAssign->execute($paramsAssign);
        $activeClasses = $stmtAssign->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $filterUnsectioned($activeClasses);
    }

    private function getTeacherClassId(PDO $pdo, array $user, ?int $requestAyId = null, ?int $passedClassId = null): ?int
    {
        $assigned = $this->getTeacherAssignedClasses($pdo, $user, $requestAyId);
        $role = strtoupper((string)($user['role'] ?? ''));
        $isPrincipalOrAdmin = in_array($role, ['PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN'], true) || $this->isPrincipal($pdo, $user);

        // Only principal or school admin can fall back to all school classes if not assigned
        if (empty($assigned) && $isPrincipalOrAdmin) {
            $schoolId = (int)($user['school_id'] ?? 0);
            $targetAyId = $this->resolveRequestedAcademicYearId($pdo, $schoolId, $requestAyId);
            $ayCondition = $targetAyId !== null
                ? "c.academic_year_id = :ay_id"
                : "(ay.is_current = 1 OR ay.status = 'ACTIVE')";
            $stmt = $pdo->prepare("
                SELECT c.id, c.name, c.section, c.academic_year_id 
                FROM classes c 
                JOIN academic_years ay ON c.academic_year_id = ay.id 
                WHERE c.school_id = :sid 
                  AND {$ayCondition}
                ORDER BY c.name ASC, c.section ASC
            ");
            $params = [':sid' => $schoolId];
            if ($targetAyId !== null) {
                $params[':ay_id'] = $targetAyId;
            }
            $stmt->execute($params);
            $assigned = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        if (empty($assigned)) {
            return ($passedClassId !== null && $passedClassId > 0 && $isPrincipalOrAdmin) ? (int)$passedClassId : null;
        }

        $assignedIds = array_map(function($c) { return (int)$c['id']; }, $assigned);

        if ($passedClassId !== null && $passedClassId > 0) {
            if (in_array((int)$passedClassId, $assignedIds, true) || $isPrincipalOrAdmin) {
                return (int)$passedClassId;
            }
            return null;
        }

        return (int)$assigned[0]['id'];
    }

    public function getExamsList(array $user, ?int $passedClassId = null): array
    {
        $pdo = $this->teacherRepo->getPdo();
        $schoolId = (int)$user['school_id'];
        $classId = $this->getTeacherClassId($pdo, $user, null, $passedClassId);
        if (!$classId) {
            throw new ValidationException([], 'You have no assigned class.');
        }

        // 1. Fetch active working academic year (prefer class's academic year)
        $academicYearId = 0;
        if ($classId > 0) {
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

        // 2. Resolve academic year's assigned report card template code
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

        // 3. Auto-seed default session exams if needed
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

            $sqlSubs = "
                SELECT e.id, e.parent_id, e.name, 
                       COALESCE(e.start_date, (SELECT MIN(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep_s OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ")) AS start_date,
                       COALESCE(e.end_date, (SELECT MAX(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep_e OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ")) AS end_date,
                       e.max_marks, e.status AS exam_status,
                       COALESCE(MAX(ecs.scheme_published), 0) AS scheme_published,
                       COALESCE(MAX(ecs.admit_card_published), 0) AS admit_card_published,
                       (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep1 OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ") AS papers_count,
                       COALESCE(MAX(CASE WHEN ecs.status = 'Published' THEN 1 ELSE 0 END), 0) AS result_status_val
                FROM examinations e
                LEFT JOIN examination_class_status ecs ON e.id = ecs.exam_id " . ($classId ? "AND ecs.class_id = :class_id" : "") . "
                LEFT JOIN examinations p ON e.parent_id = p.id
                WHERE e.school_id = :school_id 
                  AND e.parent_id IS NOT NULL
                  AND (
                    e.status = 'Published' 
                    OR COALESCE(ecs.scheme_published, 0) = 1 
                    OR COALESCE(ecs.admit_card_published, 0) = 1 
                    OR ecs.status = 'Published'
                    OR (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep_c OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ") > 0
                  )
                  AND (
                    (e.start_date IS NOT NULL AND e.start_date != '' AND e.start_date != '0000-00-00')
                    OR (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep2 OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ") > 0
                  )
            ";
            $paramsSubs = [':school_id' => $schoolId];
            if ($classId) {
                $paramsSubs[':class_id'] = $classId;
                $paramsSubs[':class_id_ep1'] = $classId;
                $paramsSubs[':class_id_ep2'] = $classId;
                $paramsSubs[':class_id_ep_s'] = $classId;
                $paramsSubs[':class_id_ep_e'] = $classId;
                $paramsSubs[':class_id_ep_c'] = $classId;
            }
            if ($academicYearId > 0) {
                $sqlSubs .= " AND (e.academic_year_id = :ayid OR e.academic_year_id IS NULL OR e.academic_year_id = 0)";
                $paramsSubs[':ayid'] = $academicYearId;
            }
            $sqlSubs .= " GROUP BY e.id, e.parent_id, e.name, e.start_date, e.end_date, e.max_marks, e.status";
            $sqlSubs .= " ORDER BY e.id ASC";

            $stmtSubs = $pdo->prepare($sqlSubs);
            $stmtSubs->execute($paramsSubs);
            $subTests = $stmtSubs->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $today = date('Y-m-d');
            $subTestsByParent = [];
            foreach ($subTests as $st) {
                $st['id'] = (int)$st['id'];
                $st['parent_id'] = (int)$st['parent_id'];
                $hasAddedPapers = ((int)($st['papers_count'] ?? 0)) > 0;
                $st['scheme_published'] = (((int)$st['scheme_published'] === 1) && $hasAddedPapers) ? 1 : 0;
                $st['admit_card_published'] = (((int)($st['admit_card_published'] ?? 0) === 1) || $hasAddedPapers) ? 1 : 0;
                $st['result_published'] = (int)($st['result_status_val'] ?? 0);
                unset($st['result_status_val']);
                unset($st['papers_count']);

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

        // Fetch all examinations for this school (Modern School Report / flat flow fallback)
        $sql = "
            SELECT DISTINCT e.id, e.name, 
                   COALESCE(e.start_date, (SELECT MIN(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep_s OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ")) AS start_date,
                   COALESCE(e.end_date, (SELECT MAX(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep_e OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ")) AS end_date,
                   e.status AS exam_status,
                   COALESCE(MAX(ecs.scheme_published), 0) AS scheme_published,
                   COALESCE(MAX(ecs.admit_card_published), 0) AS admit_card_published,
                   COALESCE(MAX(CASE WHEN ecs.status = 'Published' THEN 1 ELSE 0 END), 0) AS result_status_val,
                   COALESCE(e.template_code, 'modern') AS template_code
            FROM examinations e
            LEFT JOIN examination_class_status ecs ON e.id = ecs.exam_id " . ($classId ? "AND ecs.class_id = :class_id" : "") . "
            WHERE e.school_id = :school_id
              AND (
                e.status = 'Published' 
                OR COALESCE(ecs.scheme_published, 0) = 1 
                OR COALESCE(ecs.admit_card_published, 0) = 1 
                OR ecs.status = 'Published' 
                OR (SELECT COUNT(*) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_ep_c OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ") > 0
              )
        ";
        $params = [':school_id' => $schoolId];
        if ($classId) {
            $params[':class_id'] = $classId;
            $params[':class_id_ep_s'] = $classId;
            $params[':class_id_ep_e'] = $classId;
            $params[':class_id_ep_c'] = $classId;
        }

        if ($academicYearId > 0) {
            $sql .= " AND (e.academic_year_id = :ayid OR e.academic_year_id IS NULL OR e.academic_year_id = 0)";
            $params[':ayid'] = $academicYearId;
        }

        $sql .= " GROUP BY e.id, e.name, e.start_date, e.end_date";
        $sql .= " ORDER BY 
            CASE 
              WHEN LOWER(e.name) LIKE '%quarterly%' THEN 1 
              WHEN LOWER(e.name) LIKE '%half%' THEN 2 
              WHEN LOWER(e.name) LIKE '%annual%' THEN 3 
              ELSE 4 
            END ASC, e.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $exams = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $today = date('Y-m-d');
        foreach ($exams as &$e) {
            $e['id'] = (int)$e['id'];
            $e['scheme_published'] = (int)$e['scheme_published'];
            $e['admit_card_published'] = (int)($e['admit_card_published'] ?? 0);
            $e['result_published'] = (int)($e['result_status_val'] ?? 0);
            $e['template_code'] = $e['template_code'] ?: 'modern';
            unset($e['result_status_val']);
            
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

    public function getExamDetails(array $user, int $examId, ?int $passedClassId = null): array
    {
        $pdo = $this->teacherRepo->getPdo();
        $schoolId = (int)$user['school_id'];
        $classId = $this->getTeacherClassId($pdo, $user, null, $passedClassId);

        // Fallback: if teacher is not assigned to a class, pick the first class in this exam's timetable or school
        if (!$classId) {
            $stmtFirstClass = $pdo->prepare("SELECT class_id FROM examination_papers WHERE exam_id = :exam_id LIMIT 1");
            $stmtFirstClass->execute([':exam_id' => $examId]);
            $classId = (int)($stmtFirstClass->fetchColumn() ?: 0);
        }
        if (!$classId) {
            $stmtSchoolClass = $pdo->prepare("SELECT id FROM classes WHERE school_id = :sid LIMIT 1");
            $stmtSchoolClass->execute([':sid' => $schoolId]);
            $classId = (int)($stmtSchoolClass->fetchColumn() ?: 0);
        }

        // 1. Fetch exam publish status for this class
        $stmtStatus = $pdo->prepare("
            SELECT COALESCE(scheme_published, 0) AS scheme_published,
                   COALESCE(status, 'Draft') AS result_status
            FROM examination_class_status
            WHERE exam_id = :exam_id AND class_id = :class_id
            LIMIT 1
        ");
        $stmtStatus->execute([':exam_id' => $examId, ':class_id' => $classId]);
        $statusInfo = $stmtStatus->fetch(PDO::FETCH_ASSOC);

        $schemePublished = $statusInfo ? (int)$statusInfo['scheme_published'] : 0;
        $resultPublished = ($statusInfo && $statusInfo['result_status'] === 'Published') ? 1 : 0;

        // Fetch Exam basic info
        $stmtExam = $pdo->prepare("
            SELECT e.name, 
                   COALESCE(e.start_date, (SELECT MIN(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_s OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ")) AS start_date,
                   COALESCE(e.end_date, (SELECT MAX(ep.exam_date) FROM examination_papers ep WHERE ep.exam_id = e.id " . ($classId ? "AND (ep.class_id = :class_id_e OR ep.class_id IS NULL OR ep.class_id = 0)" : "") . ")) AS end_date
            FROM examinations e
            WHERE e.id = :id AND e.school_id = :sid
            LIMIT 1
        ");
        $paramsExam = [':id' => $examId, ':sid' => $schoolId];
        if ($classId) {
            $paramsExam[':class_id_s'] = $classId;
            $paramsExam[':class_id_e'] = $classId;
        }
        $stmtExam->execute($paramsExam);
        $exam = $stmtExam->fetch(PDO::FETCH_ASSOC);
        if (!$exam) {
            throw new NotFoundException('Examination not found.');
        }

        // Fetch assigned classes for this teacher
        $phone = trim((string)($user['phone'] ?? ''));
        $email = trim((string)($user['email'] ?? ''));
        $assignedClasses = [];
        if ($phone !== '' || $email !== '') {
            $stmtStaff = $pdo->prepare("SELECT id FROM staff WHERE school_id = :sid AND (phone = :phone OR email = :email) ORDER BY id DESC LIMIT 1");
            $stmtStaff->execute([':sid' => $schoolId, ':phone' => $phone, ':email' => $email]);
            $staffId = (int)$stmtStaff->fetchColumn();

            if ($staffId > 0) {
                $stmtClassAssignments = $pdo->prepare("
                    SELECT c.id, c.name, c.section
                    FROM class_teacher_assignments cta
                    JOIN classes c ON cta.class_id = c.id
                    JOIN academic_years ay ON c.academic_year_id = ay.id
                    WHERE cta.teacher_id = :tid AND cta.school_id = :sid
                      AND (ay.status = 'ACTIVE' OR ay.is_current = 1)
                    ORDER BY c.name ASC, c.section ASC
                ");
                $stmtClassAssignments->execute([':tid' => $staffId, ':sid' => $schoolId]);
                $allClasses = $stmtClassAssignments->fetchAll(\PDO::FETCH_ASSOC) ?: [];

                $assignedClasses = array_map(function($c) {
                    $cName = $c['name'] ?? '';
                    $sec = $c['section'] ?? '';
                    return [
                        'id' => (int)$c['id'],
                        'name' => $cName,
                        'section' => $sec,
                        'full_class_name' => (!empty($sec)) ? "{$cName}-{$sec}" : $cName,
                    ];
                }, $allClasses);
            }
        }

        $stmtClassRow = $pdo->prepare("SELECT name, section FROM classes WHERE id = :cid LIMIT 1");
        $stmtClassRow->execute([':cid' => $classId]);
        $classRow = $stmtClassRow->fetch(\PDO::FETCH_ASSOC);
        $cName = $classRow['name'] ?? '';
        $cSec = $classRow['section'] ?? '';
        $fullClassName = (!empty($cSec)) ? "{$cName}-{$cSec}" : $cName;

        $response = [
            'exam_name' => $exam['name'],
            'start_date' => $exam['start_date'],
            'end_date' => $exam['end_date'],
            'class_id' => $classId,
            'class_name' => $cName,
            'full_class_name' => $fullClassName,
            'assigned_classes' => $assignedClasses,
            'scheme_published' => $schemePublished,
            'result_published' => $resultPublished,
            'scheme' => null,
            'result' => null
        ];

        // Fetch current live scheme papers for teacher class
        $stmtScheme = $pdo->prepare("
            SELECT ep.id, ep.subject_id, ep.exam_date, ep.start_time, ep.end_time, ep.max_marks, ep.passing_marks, ep.room,
                   CASE WHEN ep.max_marks = 0 THEN 'grade' ELSE 'marks' END AS evaluation_type,
                   UPPER(s.name) AS subject_name, ep.class_id
            FROM examination_papers ep
            JOIN subjects s ON ep.subject_id = s.id
            WHERE ep.exam_id = :exam_id AND ep.class_id = :class_id
            ORDER BY ep.exam_date ASC, ep.start_time ASC
        ");
        $stmtScheme->execute([':exam_id' => $examId, ':class_id' => $classId]);
        $schemePapers = $stmtScheme->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $response['scheme'] = $schemePapers;
        $response['has_papers'] = !empty($schemePapers) ? 1 : 0;
        if (empty($schemePapers)) {
            $response['scheme_published'] = 0;
        }

        // Fetch all published class examination schemes for the school (sorted in logical class order)
        $stmtClasses = $pdo->prepare("
            SELECT DISTINCT c.id AS class_id, c.name, c.section, COALESCE(ecs.scheme_published, 0) AS scheme_published
            FROM examination_class_status ecs
            JOIN classes c ON ecs.class_id = c.id
            WHERE ecs.exam_id = :exam_id AND ecs.scheme_published = 1 AND c.school_id = :sid
        ");
        $stmtClasses->execute([':exam_id' => $examId, ':sid' => $schoolId]);
        $publishedClasses = $stmtClasses->fetchAll(PDO::FETCH_ASSOC) ?: [];

        usort($publishedClasses, function ($a, $b) {
            $nameA = trim(($a['name'] ?? '') . ' ' . ($a['section'] ?? ''));
            $nameB = trim(($b['name'] ?? '') . ' ' . ($b['section'] ?? ''));
            return strnatcasecmp($nameA, $nameB);
        });

        $publishedClassSchemes = [];
        foreach ($publishedClasses as $c) {
            $cid = (int)$c['class_id'];
            $cName = trim(($c['name'] ?? '') . ' ' . ($c['section'] ?? ''));
            $stmtScheme->execute([':exam_id' => $examId, ':class_id' => $cid]);
            $papers = $stmtScheme->fetchAll(PDO::FETCH_ASSOC) ?: [];
            
            $publishedClassSchemes[] = [
                'class_id' => $cid,
                'class_name' => $cName,
                'scheme' => $papers
            ];
        }
        $response['published_class_schemes'] = $publishedClassSchemes;

        // 3. Fetch result if published
        if ($resultPublished) {
            // Get all students in the class
            $stmtStudents = $pdo->prepare("
                SELECT id, roll_no, name FROM students 
                WHERE class_id = :class_id AND school_id = :sid
                ORDER BY CAST(roll_no AS UNSIGNED) ASC, name ASC
            ");
            $stmtStudents->execute([':class_id' => $classId, ':sid' => $schoolId]);
            $studentsList = $stmtStudents->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Get all marks for this class's exam papers
            $stmtMarks = $pdo->prepare("
                SELECT em.student_id, em.marks_obtained, em.is_absent, ep.max_marks, ep.passing_marks, s.name AS subject_name
                FROM examination_marks em
                JOIN examination_papers ep ON em.paper_id = ep.id
                JOIN subjects s ON ep.subject_id = s.id
                WHERE ep.exam_id = :exam_id AND ep.class_id = :class_id
            ");
            $stmtMarks->execute([':exam_id' => $examId, ':class_id' => $classId]);
            $marksList = $stmtMarks->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Group marks by student
            $marksByStudent = [];
            foreach ($marksList as $m) {
                $stId = (int)$m['student_id'];
                $marksByStudent[$stId][] = [
                    'subject_name' => $m['subject_name'],
                    'marks_obtained' => $m['marks_obtained'] !== null ? (float)$m['marks_obtained'] : null,
                    'is_absent' => (int)$m['is_absent'],
                    'max_marks' => (float)$m['max_marks'],
                    'passing_marks' => (float)$m['passing_marks']
                ];
            }

            // Assemble student results
            $resultsData = [];
            foreach ($studentsList as $st) {
                $stId = (int)$st['id'];
                $stMarks = $marksByStudent[$stId] ?? [];
                
                $totalMax = 0;
                $totalObtained = 0;
                $allPassed = true;
                
                foreach ($stMarks as $sm) {
                    $totalMax += $sm['max_marks'];
                    if (!$sm['is_absent'] && $sm['marks_obtained'] !== null) {
                        $totalObtained += $sm['marks_obtained'];
                        if ($sm['marks_obtained'] < $sm['passing_marks']) {
                            $allPassed = false;
                        }
                    } else {
                        $allPassed = false;
                    }
                }
                
                $resultsData[] = [
                    'student_id' => $stId,
                    'roll_number' => $st['roll_no'] ?? '',
                    'student_name' => $st['name'],
                    'papers' => $stMarks,
                    'total_max_marks' => $totalMax,
                    'total_marks_obtained' => $totalObtained,
                    'status' => (empty($stMarks)) ? 'No Marks' : ($allPassed ? 'Pass' : 'Fail')
                ];
            }

            $response['result'] = $resultsData;
        }

        return $response;
    }

    public function getMarksSheet(array $user, int $examId, int $subjectId, ?int $passedClassId = null): array
    {
        $pdo = $this->teacherRepo->getPdo();
        $schoolId = (int)$user['school_id'];
        $classId = ($passedClassId !== null && $passedClassId > 0)
            ? (int)$passedClassId
            : $this->getTeacherClassId($pdo, $user, null, $passedClassId);

        if (!$classId) {
            $stmtFirstClass = $pdo->prepare("SELECT class_id FROM examination_papers WHERE exam_id = :exam_id AND class_id IS NOT NULL AND class_id > 0 LIMIT 1");
            $stmtFirstClass->execute([':exam_id' => $examId]);
            $classId = (int)($stmtFirstClass->fetchColumn() ?: 0);
        }
        if (!$classId) {
            throw new \App\Shared\Exceptions\ForbiddenException("You have no assigned class.");
        }

        // Fetch Exam
        $stmtCheck = $pdo->prepare("SELECT name FROM examinations WHERE id = :id AND school_id = :sid LIMIT 1");
        $stmtCheck->execute([':id' => $examId, ':sid' => $schoolId]);
        $examName = $stmtCheck->fetchColumn();
        if (!$examName) {
            throw new NotFoundException('Examination not found.');
        }

        // Fetch Paper Details
        if ($classId > 0) {
            $stmtPaper = $pdo->prepare("SELECT ep.*, UPPER(s.name) AS subject_name FROM examination_papers ep JOIN subjects s ON ep.subject_id = s.id WHERE ep.exam_id = :exam_id AND (ep.class_id = :class_id OR ep.class_id IS NULL OR ep.class_id = 0) AND ep.subject_id = :subid LIMIT 1");
            $stmtPaper->execute([':exam_id' => $examId, ':class_id' => $classId, ':subid' => $subjectId]);
        } else {
            $stmtPaper = $pdo->prepare("SELECT ep.*, UPPER(s.name) AS subject_name FROM examination_papers ep JOIN subjects s ON ep.subject_id = s.id WHERE ep.exam_id = :exam_id AND ep.subject_id = :subid LIMIT 1");
            $stmtPaper->execute([':exam_id' => $examId, ':subid' => $subjectId]);
        }
        $paper = $stmtPaper->fetch(PDO::FETCH_ASSOC);

        if (!$paper) {
            throw new ValidationException(['subject_id' => 'This subject is not scheduled in the exam timetable for your class.']);
        }

        // Fetch Class Details
        $stmtClass = $pdo->prepare("SELECT name, section FROM classes WHERE id = :cid LIMIT 1");
        $stmtClass->execute([':cid' => $classId]);
        $classRow = $stmtClass->fetch(PDO::FETCH_ASSOC);
        $className = $classRow ? trim(($classRow['name'] ?? '') . ' ' . ($classRow['section'] ?? '')) : 'Class';

        // Check if report card / result status is published for this class
        $stmtStatus = $pdo->prepare("SELECT status FROM examination_class_status WHERE exam_id = :exam_id AND class_id = :class_id LIMIT 1");
        $stmtStatus->execute([':exam_id' => $examId, ':class_id' => $classId]);
        $resultStatus = $stmtStatus->fetchColumn();
        $isResultPublished = ($resultStatus === 'Published');

        // Fetch Class Students
        $stmtStudents = $pdo->prepare("
            SELECT id, roll_no, name, sr_no, photo_path 
            FROM students 
            WHERE class_id = :cid AND school_id = :sid AND (status = 'ACTIVE' OR status IS NULL)
            ORDER BY CAST(roll_no AS UNSIGNED) ASC, name ASC
        ");
        $stmtStudents->execute([':cid' => $classId, ':sid' => $schoolId]);
        $students = $stmtStudents->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Fetch Marks Obtained
        $stmtMarks = $pdo->prepare("
            SELECT * FROM examination_marks 
            WHERE exam_id = :exam_id AND paper_id = :paper_id
        ");
        $stmtMarks->execute([':exam_id' => $examId, ':paper_id' => $paper['id']]);
        $marksList = $stmtMarks->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $marksMap = [];
        foreach ($marksList as $m) {
            $sid = (int)$m['student_id'];
            $marksMap[$sid] = $m;
        }

        $list = [];
        foreach ($students as $s) {
            $studentId = (int)$s['id'];
            $m = $marksMap[$studentId] ?? ['marks_obtained' => null, 'is_absent' => 0, 'remarks' => ''];
            $isGradePaper = ($paper['evaluation_type'] ?? '') === 'grade' || (float)$paper['max_marks'] == 0;
            $rawMarks = $m['marks_obtained'] ?? null;

            $list[] = [
                'student_id' => $studentId,
                'student_name' => $s['name'],
                'roll_no' => $s['roll_no'] ?? '',
                'sr_no' => $s['sr_no'] ?? '',
                'photo_path' => $s['photo_path'] ?? '',
                'marks_obtained' => ($rawMarks !== null && $rawMarks !== '') ? ($isGradePaper ? (string)$rawMarks : (float)$rawMarks) : null,
                'is_absent' => (int)$m['is_absent'],
                'remarks' => $m['remarks'] ?: ''
            ];
        }

        $stmtGrades = $pdo->prepare("SELECT grade FROM grade_configurations WHERE school_id = :sid ORDER BY min_percentage DESC");
        $stmtGrades->execute([':sid' => $schoolId]);
        $configuredGrades = $stmtGrades->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (empty($configuredGrades)) {
            $configuredGrades = ['A', 'B', 'C', 'D'];
        }

        return [
            'exam_name' => $examName,
            'class_name' => $className,
            'subject_name' => $paper['subject_name'],
            'evaluation_type' => $paper['evaluation_type'] ?? ((float)$paper['max_marks'] == 0 ? 'grade' : 'marks'),
            'max_marks' => (float)$paper['max_marks'],
            'passing_marks' => (float)$paper['passing_marks'],
            'available_grades' => array_values(array_unique($configuredGrades)),
            'is_result_published' => $isResultPublished,
            'students' => $list
        ];
    }

    public function saveMarksSheet(array $user, int $examId, array $data): array
    {
        $pdo = $this->teacherRepo->getPdo();
        $passedClassId = isset($data['class_id']) ? (int)$data['class_id'] : null;
        $classId = ($passedClassId !== null && $passedClassId > 0)
            ? (int)$passedClassId
            : $this->getTeacherClassId($pdo, $user, null, $passedClassId);
        $subjectId = isset($data['subject_id']) ? (int)$data['subject_id'] : 0;
        if (!$classId) {
            $stmtFirstClass = $pdo->prepare("SELECT class_id FROM examination_papers WHERE exam_id = :exam_id AND class_id IS NOT NULL AND class_id > 0 LIMIT 1");
            $stmtFirstClass->execute([':exam_id' => $examId]);
            $classId = (int)($stmtFirstClass->fetchColumn() ?: 0);
        }
        if (!$classId) {
            throw new \App\Shared\Exceptions\ForbiddenException("You have no assigned class.");
        }
        $schoolId = (int)$user['school_id'];

        // Block updating marks if Report Card / Result is Published
        $stmtStatus = $pdo->prepare("SELECT status FROM examination_class_status WHERE exam_id = :exam_id AND class_id = :class_id LIMIT 1");
        $stmtStatus->execute([':exam_id' => $examId, ':class_id' => $classId]);
        $resultStatus = $stmtStatus->fetchColumn();
        if ($resultStatus === 'Published') {
            throw new ValidationException(['result_status' => 'Cannot edit marks of a published class examination.'], 'Cannot edit marks of a published class examination.');
        }

        if (empty($data['subject_id'])) {
            throw new ValidationException(['subject_id' => 'Subject ID is required.']);
        }
        $subjectId = (int)$data['subject_id'];

        // Fetch Paper Details
        $stmtPaper = $pdo->prepare("SELECT * FROM examination_papers WHERE exam_id = :exam_id AND (class_id = :class_id OR class_id IS NULL OR :class_id2 = 0) AND subject_id = :subid LIMIT 1");
        $stmtPaper->execute([':exam_id' => $examId, ':class_id' => $classId, ':class_id2' => $classId, ':subid' => $subjectId]);
        $paper = $stmtPaper->fetch(PDO::FETCH_ASSOC);

        if (!$paper) {
            $stmtPaperFallback = $pdo->prepare("SELECT * FROM examination_papers WHERE exam_id = :exam_id AND subject_id = :subid LIMIT 1");
            $stmtPaperFallback->execute([':exam_id' => $examId, ':subid' => $subjectId]);
            $paper = $stmtPaperFallback->fetch(PDO::FETCH_ASSOC);
        }

        if (!$paper) {
            throw new ValidationException(['subject_id' => 'Subject is not scheduled in the exam timetable.']);
        }

        $marksItems = $data['marks'] ?? [];
        if (!is_array($marksItems) || empty($marksItems)) {
            if (!empty($data['student_id'])) {
                $marksItems = [$data];
            }
        }

        $stmtUpsert = $pdo->prepare("
            INSERT INTO examination_marks (exam_id, paper_id, student_id, marks_obtained, is_absent, remarks)
            VALUES (:exam_id, :paper_id, :student_id, :marks_obtained, :is_absent, :remarks)
            ON DUPLICATE KEY UPDATE
                marks_obtained = VALUES(marks_obtained),
                is_absent = VALUES(is_absent),
                remarks = VALUES(remarks)
        ");

        $maxMarks = (float)$paper['max_marks'];
        $savedCount = 0;

        foreach ($marksItems as $item) {
            if (empty($item['student_id'])) continue;
            $studentId = (int)$item['student_id'];
            $isAbsent = !empty($item['is_absent']) ? 1 : 0;
            
            $isGradePaper = ($paper['evaluation_type'] ?? '') === 'grade' || (float)$paper['max_marks'] == 0;
            $rawMarks = $item['marks_obtained'] ?? null;
            if ($rawMarks !== null && $rawMarks !== '' && !$isAbsent) {
                if ($isGradePaper) {
                    $marksObtained = trim((string)$rawMarks);
                } else {
                    $marksObtained = (float)$rawMarks;
                    if ($marksObtained < 0) $marksObtained = 0;
                    if ($maxMarks > 0 && $marksObtained > $maxMarks) $marksObtained = $maxMarks;
                }
            } else {
                $marksObtained = null;
            }
            $remarks = $item['remarks'] ?? null;

            $stmtUpsert->execute([
                ':exam_id' => $examId,
                ':paper_id' => (int)$paper['id'],
                ':student_id' => $studentId,
                ':marks_obtained' => $marksObtained,
                ':is_absent' => $isAbsent,
                ':remarks' => $remarks
            ]);
            $savedCount++;
        }

        return ['saved_count' => $savedCount];
    }

    public function getNotifications(array $user, int $limit = 50, int $offset = 0): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? 'TEACHER');
        $pdo = $this->teacherRepo->getPdo();

        $isPrincipal = $this->isPrincipal($pdo, $user);

        if ($isPrincipal) {
            $stmt = $pdo->prepare("
                SELECT * FROM dashboard_notifications
                WHERE school_id = :school_id 
                  AND (user_id = :user_id OR (user_id IS NULL AND (user_role = 'PRINCIPAL' OR user_role = 'TEACHER')))
                  AND (link != '/notice' OR link IS NULL)
                  AND (event_key != 'ANNOUNCEMENT_PUBLISHED' OR event_key IS NULL)
                  AND (category != 'ANNOUNCEMENT' OR category IS NULL)
                  AND (event_key NOT IN ('EXAM_ADMIT_CARD_PUBLISHED', 'EXAM_ADMIT_CARD_UNPUBLISHED') OR event_key IS NULL)
                  AND (LOWER(COALESCE(title, '')) NOT LIKE '%admit card%')
                ORDER BY id DESC
                LIMIT :limit OFFSET :offset
            ");
            $stmt->bindValue(':school_id', $schoolId, PDO::PARAM_INT);
            $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $stmt = $pdo->prepare("
            SELECT * FROM dashboard_notifications
            WHERE school_id = :school_id 
              AND (user_id = :user_id OR (user_role = :role AND user_id IS NULL))
              AND (link != '/notice' OR link IS NULL)
              AND (event_key != 'ANNOUNCEMENT_PUBLISHED' OR event_key IS NULL)
              AND (category != 'ANNOUNCEMENT' OR category IS NULL)
              AND (event_key NOT IN ('EXAM_ADMIT_CARD_PUBLISHED', 'EXAM_ADMIT_CARD_UNPUBLISHED') OR event_key IS NULL)
              AND (LOWER(COALESCE(title, '')) NOT LIKE '%admit card%')
            ORDER BY id DESC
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

    public function markNotificationRead(array $user, int $id, array $body = []): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? 'TEACHER');
        $pdo = $this->teacherRepo->getPdo();
        $isPrincipal = $this->isPrincipal($pdo, $user);

        if ($id > 0) {
            $roleCond = $isPrincipal
                ? "(user_id = :user_id OR (user_id IS NULL AND (user_role = 'PRINCIPAL' OR user_role = 'TEACHER')))"
                : "(user_id = :user_id OR (user_role = :role AND user_id IS NULL))";

            $stmt = $pdo->prepare("
                UPDATE dashboard_notifications
                SET is_read = 1
                WHERE id = :id AND school_id = :school_id AND $roleCond
            ");
            $params = [
                ':id' => $id,
                ':school_id' => $schoolId,
                ':user_id' => $userId,
            ];
            if (!$isPrincipal) {
                $params[':role'] = $role;
            }
            $stmt->execute($params);
        } else {
            $module = strtolower(trim((string)($body['module'] ?? '')));
            $eventKey = (string)($body['event_key'] ?? '');
            $link = (string)($body['link'] ?? '');
            $title = (string)($body['title'] ?? '');

            if (!empty($module) || !empty($eventKey) || !empty($link) || !empty($title)) {
                $query = "UPDATE dashboard_notifications SET is_read = 1 WHERE school_id = :sid AND is_read = 0";
                $params = [':sid' => $schoolId, ':uid' => $userId];

                if ($isPrincipal) {
                    $query .= " AND (user_id = :uid OR (user_id IS NULL AND (user_role = 'TEACHER' OR user_role = 'PRINCIPAL')))";
                } else {
                    $query .= " AND (user_id = :uid OR (user_id IS NULL AND user_role = :role))";
                    $params[':role'] = $role;
                }

                if ($module === 'timetable') {
                    $query .= " AND (event_key LIKE '%TIMETABLE%' OR event_key = 'SUBSTITUTE_ASSIGNED' OR category = 'TIMETABLE' OR (COALESCE(category, '') != 'EXAM' AND (event_key IS NULL OR event_key NOT LIKE '%EXAM%') AND (link LIKE '%timetable%' OR LOWER(COALESCE(title, '')) LIKE '%timetable%' OR LOWER(COALESCE(title, '')) LIKE '%time table%')))";
                } elseif ($module === 'salary') {
                    $query .= " AND (event_key = 'SALARY_DISBURSED' OR event_key LIKE '%SALARY%' OR link LIKE '%salary%' OR LOWER(COALESCE(title, '')) LIKE '%salary%' OR category IN ('Finance', 'SALARY'))";
                } elseif ($module === 'fee_reminder' || $module === 'fee-reminder' || $module === 'fee_follow_up' || $module === 'fee-follow-up') {
                    $query .= " AND (event_key LIKE '%FEE_REMINDER%' OR event_key LIKE '%FEE_FOLLOWUP%' OR category = 'FEE_REMINDER' OR link LIKE '%fee-reminder%' OR link LIKE '%fee-follow-up%' OR LOWER(COALESCE(title, '')) LIKE '%fee reminder%' OR LOWER(COALESCE(title, '')) LIKE '%fee follow-up%' OR LOWER(COALESCE(title, '')) LIKE '%due today%')";
                } elseif ($module === 'tar') {
                    $query .= " AND (event_key = 'LATE_TEACHERS_ALERT' OR link LIKE '%teacher-attendance%' OR link LIKE '%/tar%' OR LOWER(COALESCE(title, '')) LIKE '%late teacher%')";
                } elseif ($module === 'achievements' || $module === 'achievement') {
                    $query .= " AND (event_key LIKE '%ACHIEVEMENT%' OR category = 'ACHIEVEMENT' OR link LIKE '%achievement%' OR LOWER(COALESCE(title, '')) LIKE '%achievement%' OR LOWER(COALESCE(title, '')) LIKE '%certificate%' OR LOWER(COALESCE(title, '')) LIKE '%champion%' OR LOWER(COALESCE(title, '')) LIKE '%topper%')";
                } elseif ($module === 'homework' || $module === 'assignments') {
                    $query .= " AND (event_key LIKE '%HOMEWORK%' OR category = 'HOMEWORK' OR link LIKE '%homework%' OR LOWER(COALESCE(title, '')) LIKE '%homework%')";
                } elseif ($module === 'test_series' || $module === 'test-series') {
                    $query .= " AND (event_key LIKE '%TEST_SERIES%' OR link LIKE '%test-series%' OR LOWER(COALESCE(title, '')) LIKE '%test series%')";
                } elseif ($module === 'attendance') {
                    $query .= " AND (COALESCE(event_key, '') != 'LATE_TEACHERS_ALERT' AND (link IS NULL OR (link NOT LIKE '%teacher-attendance%' AND link NOT LIKE '%/tar%')) AND (event_key = 'ATTENDANCE_MARKED_ABSENT' OR category = 'ATTENDANCE' OR link LIKE '%attendance%' OR LOWER(COALESCE(title, '')) LIKE '%absent%' OR LOWER(COALESCE(title, '')) LIKE '%attendance%'))";
                } elseif ($module === 'fees_portal' || $module === 'fees-portal' || $module === 'discount' || $module === 'discount_request' || $module === 'manage_discount') {
                    $query .= " AND (event_key LIKE 'DISCOUNT_REQUEST_%' OR link LIKE '%fees-portal%' OR LOWER(COALESCE(title, '')) LIKE '%discount request%')";
                } elseif ($module === 'fees' || $module === 'fee' || $module === 'fees_card' || $module === 'fees-card') {
                    $query .= " AND (COALESCE(event_key, '') NOT IN ('SALARY_DISBURSED', 'FEE_FOLLOWUP_DUE_TODAY', 'FEE_FOLLOWUP_OVERDUE', 'EXPENSE_APPROVAL_REQUEST', 'FINANCIAL_REPORT_APPROVAL_REQUEST') AND (event_key LIKE 'FEE_%' OR event_key LIKE 'DISCOUNT_REQUEST_%' OR category = 'FEES' OR link LIKE '%fees%' OR LOWER(COALESCE(title, '')) LIKE '%discount request%' OR LOWER(COALESCE(title, '')) LIKE '%fee deposited%' OR LOWER(COALESCE(title, '')) LIKE '%fee payment%'))";
                } elseif ($module === 'expense' || $module === 'expenses') {
                    $query .= " AND (event_key LIKE '%EXPENSE%' OR link LIKE '%expense%' OR LOWER(COALESCE(title, '')) LIKE '%expense%')";
                } elseif ($module === 'financial_report' || $module === 'financial-report' || $module === 'financial-reports' || $module === 'revenue') {
                    $query .= " AND (event_key LIKE '%FINANCIAL_REPORT%' OR link LIKE '%financial-report%' OR link LIKE '%revenue%' OR LOWER(COALESCE(title, '')) LIKE '%financial report%' OR LOWER(COALESCE(title, '')) LIKE '%settlement%')";
                } elseif ($module === 'exams' || $module === 'exam') {
                    $query .= " AND (event_key LIKE '%EXAM%' OR category = 'EXAM' OR (COALESCE(category, '') != 'TIMETABLE' AND (link LIKE '%exam%' OR LOWER(COALESCE(title, '')) LIKE '%exam%' OR LOWER(COALESCE(title, '')) LIKE '%examination%' OR LOWER(COALESCE(title, '')) LIKE '%report card%' OR LOWER(COALESCE(title, '')) LIKE '%scheme%' OR LOWER(COALESCE(title, '')) LIKE '%datesheet%')))";
                    $query .= " AND (event_key NOT IN ('EXAM_ADMIT_CARD_PUBLISHED', 'EXAM_ADMIT_CARD_UNPUBLISHED') OR event_key IS NULL) AND (LOWER(COALESCE(title, '')) NOT LIKE '%admit card%')";
                } elseif ($module === 'leave' || $module === 'leaves' || $module === 'leave_request' || $module === 'leave-request') {
                    $query .= " AND (event_key LIKE '%LEAVE%' OR event_key = 'HOLIDAY_ANNOUNCED' OR category = 'LEAVE' OR category = 'LEAVE_MANAGEMENT' OR (COALESCE(category, '') NOT IN ('EXAM', 'TIMETABLE', 'HOMEWORK', 'ACHIEVEMENT', 'FEES') AND (link LIKE '%leave%' OR LOWER(COALESCE(title, '')) LIKE '%leave%' OR LOWER(COALESCE(title, '')) LIKE '%holiday%')))";
                } elseif ($module === 'all' || $module === 'notifications') {
                    $query .= " AND (link != '/notice' OR link IS NULL) AND (event_key != 'ANNOUNCEMENT_PUBLISHED' OR event_key IS NULL) AND (category != 'ANNOUNCEMENT' OR category IS NULL)";
                } elseif (!empty($eventKey)) {
                    $query .= " AND event_key = :ekey";
                    $params[':ekey'] = $eventKey;
                } elseif (!empty($link)) {
                    $query .= " AND link = :link";
                    $params[':link'] = $link;
                } elseif (!empty($title)) {
                    $query .= " AND title = :title";
                    $params[':title'] = $title;
                }

                $stmt = $pdo->prepare($query);
                $stmt->execute($params);
            }
        }

        return ['status' => 'success', 'success' => true];
    }

    public function deleteNotification(array $user, int $id): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);
        $role = strtoupper($user['role'] ?? 'TEACHER');
        $pdo = $this->teacherRepo->getPdo();
        $isPrincipal = $this->isPrincipal($pdo, $user);

        $roleCond = $isPrincipal
            ? "(user_id = :user_id OR (user_id IS NULL AND (user_role = 'PRINCIPAL' OR user_role = 'TEACHER')))"
            : "(user_id = :user_id OR (user_role = :role AND user_id IS NULL))";

        $stmt = $pdo->prepare("
            DELETE FROM dashboard_notifications
            WHERE id = :id AND school_id = :school_id AND $roleCond
        ");
        $params = [
            ':id' => $id,
            ':school_id' => $schoolId,
            ':user_id' => $userId,
        ];
        if (!$isPrincipal) {
            $params[':role'] = $role;
        }
        $stmt->execute($params);
        return ['status' => 'success'];
    }
}
