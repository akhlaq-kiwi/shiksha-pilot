<?php

declare(strict_types=1);

namespace App\Domain\SchoolAdmin\Services;

use App\Domain\SchoolAdmin\Repositories\LeaveRequestRepository;
use App\Domain\SchoolAdmin\Repositories\AttendanceRepository;
use App\Shared\BaseService;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Exceptions\ValidationException;
use App\Shared\Exceptions\ForbiddenException;
use App\Shared\Notifications\NotificationCatalog;
use App\Shared\Notifications\PushDispatcher;
use Psr\Log\LoggerInterface;
use PDO;

class LeaveRequestService extends BaseService
{
    public function __construct(
        private readonly LeaveRequestRepository $repo,
        private readonly SchoolAdminService $schoolAdminService,
        private readonly AttendanceRepository $attendanceRepo,
        ?LoggerInterface $logger = null,
    ) {
        parent::__construct($logger);
    }

    public function getChildrenForUser(array $user): array
    {
        return $this->resolveStudentsForUser($user);
    }

    public function getLeaveRequests(array $user, array $filters): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();

        // Retrieve active academic year if not provided
        if (empty($filters['academic_year_id'])) {
            $workingYear = $this->schoolAdminService->getWorkingAcademicYear($pdo, $schoolId);
            $filters['academic_year_id'] = $workingYear ? (int)$workingYear['id'] : 0;
        }

        $role = strtoupper((string)($user['role'] ?? ''));
        $isPrincipal = $role === 'PRINCIPAL' || $this->schoolAdminService->isPrincipal($user);

        if ($role === 'SUPER_ADMIN' || $role === 'SCHOOL_ADMIN' || $isPrincipal) {
            return $this->repo->findWithDetails($schoolId, $filters);
        } elseif ($role === 'TEACHER') {
            $teacher = $this->resolveTeacher($user);
            $teacherId = (int)$teacher['id'];

            // A teacher can view:
            // 1. Their own leave requests
            // 2. Student leave requests for classes they teach (if class_id is taught by them)
            $type = $filters['view_type'] ?? 'OWN'; // 'OWN' or 'STUDENTS'

            if ($type === 'OWN') {
                $filters['teacher_id'] = $teacherId;
                $filters['applicant_role'] = 'TEACHER';
                return $this->repo->findWithDetails($schoolId, $filters);
            } else {
                // Fetch classes the teacher teaches
                $classIds = $this->getAssignedClassIds($teacherId, $schoolId);
                if (empty($classIds)) {
                    return [];
                }

                $filters['applicant_role'] = 'STUDENT';
                $allLeaves = $this->repo->findWithDetails($schoolId, $filters);

                // Filter leaves by assigned classes
                return array_values(array_filter($allLeaves, function($lr) use ($classIds) {
                    return in_array((int)($lr['class_id'] ?? 0), $classIds, true);
                }));
            }
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            // Resolve students linked to parent/student
            $students = $this->resolveStudentsForUser($user);
            if (empty($students)) {
                return [];
            }

            $allowedIds = array_map(fn($s) => (int)$s['id'], $students);
            if (!empty($filters['student_id'])) {
                $reqId = (int)$filters['student_id'];
                if (in_array($reqId, $allowedIds, true)) {
                    $allowedIds = [$reqId];
                }
            }
            $filters['applicant_role'] = 'STUDENT';
            $allLeaves = $this->repo->findWithDetails($schoolId, $filters);

            return array_values(array_filter($allLeaves, function($lr) use ($allowedIds) {
                return in_array((int)($lr['student_id'] ?? 0), $allowedIds, true);
            }));
        }

        return [];
    }

    public function applyLeaveRequest(array $user, array $data): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $workingYear = $this->schoolAdminService->getWorkingAcademicYear($pdo, $schoolId);
        if ($workingYear && $workingYear['status'] === 'Archived') {
            throw new ValidationException(['fields' => 'Archived academic years are read-only and cannot be modified.']);
        }

        // 1. Validate basic inputs
        if (empty($data['leave_type'])) {
            throw new ValidationException(['leave_type' => 'Leave Type is required.']);
        }
        if (empty($data['from_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['from_date'])) {
            throw new ValidationException(['from_date' => 'Valid start date (YYYY-MM-DD) is required.']);
        }
        if (empty($data['to_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $data['to_date'])) {
            throw new ValidationException(['to_date' => 'Valid end date (YYYY-MM-DD) is required.']);
        }
        if (strtotime($data['to_date']) < strtotime($data['from_date'])) {
            throw new ValidationException(['to_date' => 'End date cannot be earlier than start date.']);
        }
        if (empty($data['reason'])) {
            throw new ValidationException(['reason' => 'Reason for leave is required.']);
        }

        // 2. Validate reason length (max 100 words)
        $wordCount = count(array_filter(explode(' ', preg_replace('/\s+/', ' ', trim($data['reason'])))));
        if ($wordCount > 100) {
            throw new ValidationException(['reason' => 'Reason cannot exceed 100 words. Current count: ' . $wordCount]);
        }

        // 3. Boundary validation: check if dates fall inside active academic year
        $workingYear = $this->schoolAdminService->getWorkingAcademicYear($pdo, $schoolId);
        if ($workingYear === null) {
            throw new ValidationException(['from_date' => 'No active academic year found for this school.']);
        }

        $startDate = $workingYear['start_date'];
        $endDate = $workingYear['end_date'];
        $ayid = (int)$workingYear['id'];

        if ($data['from_date'] < $startDate || $data['to_date'] > $endDate) {
            throw new ValidationException([
                'from_date' => "Leave dates must fall within the current academic year ($startDate to $endDate)."
            ]);
        }

        // 4. Resolve applicant details based on role
        $role = $user['role'] ?? '';
        $studentId = null;
        $teacherId = null;
        $applicantRole = 'STUDENT';

        if ($role === 'TEACHER') {
            $teacher = $this->resolveTeacher($user);
            $teacherId = (int)$teacher['id'];
            $applicantRole = 'TEACHER';
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $applicantRole = 'STUDENT';
            $students = $this->resolveStudentsForUser($user);
            if (empty($students)) {
                throw new NotFoundException('Student record not found.');
            }
            $allowedIds = array_map(fn($s) => (int)$s['id'], $students);

            if (!empty($data['student_id'])) {
                $requestedId = (int)$data['student_id'];
                if (!in_array($requestedId, $allowedIds, true)) {
                    throw new ForbiddenException('You are not authorized to apply leave for this student.');
                }
                $studentId = $requestedId;
            } elseif ($role === 'PARENT') {
                throw new ValidationException(['student_id' => 'Please select a child.']);
            } else {
                $studentId = (int)$students[0]['id'];
            }
        } else {
            throw new ForbiddenException('Only teachers, students, or parents can apply for leave.');
        }

        // Validate that no date in from_date to to_date is a Sunday, Holiday, or Present
        $fromDt = new \DateTime($data['from_date']);
        $toDt = (new \DateTime($data['to_date']))->modify('+1 day');
        $checkPeriod = new \DatePeriod($fromDt, new \DateInterval('P1D'), $toDt);

        $disabledData = $this->getDisabledDates($user, ['student_id' => $studentId]);
        $holidaysSet = array_flip($disabledData['holiday_dates']);
        $presentsSet = array_flip($disabledData['present_dates']);
        $holidayNamesMap = $disabledData['holiday_names'] ?? [];
        $existingLeavesSet = array_flip($disabledData['existing_leave_dates'] ?? []);

        foreach ($checkPeriod as $dt) {
            $dStr = $dt->format('Y-m-d');
            $dayOfWeek = (int)$dt->format('N');

            if ($dayOfWeek === 7) {
                throw new ValidationException(['from_date' => "Leave cannot be applied on Sunday ($dStr)."]);
            }
            if (isset($holidaysSet[$dStr])) {
                $hName = $holidayNamesMap[$dStr] ?? 'Official Holiday';
                throw new ValidationException(['from_date' => "Leave cannot be applied on official school holiday ($dStr - $hName)."]);
            }
            if (isset($presentsSet[$dStr])) {
                throw new ValidationException(['from_date' => "Leave cannot be applied on $dStr because attendance is already marked as Present."]);
            }
            if (isset($existingLeavesSet[$dStr])) {
                throw new ValidationException(['from_date' => "A leave request is already submitted or approved for $dStr."]);
            }
        }

        // 5. Create leave request record
        $id = $this->repo->create([
            'school_id' => $schoolId,
            'academic_year_id' => $ayid,
            'applicant_role' => $applicantRole,
            'student_id' => $studentId,
            'teacher_id' => $teacherId,
            'leave_type' => $data['leave_type'],
            'from_date' => $data['from_date'],
            'to_date' => $data['to_date'],
            'reason' => trim($data['reason']),
            'attachment_path' => $data['attachment_path'] ?? null,
            'status' => 'PENDING',
            'created_by' => (int)$user['id']
        ]);

        // 6. Notify ONLY Principals (no web or mobile notification for School Admin)
        $applicantName = $role === 'TEACHER' ? $teacher['name'] : ($this->getStudentName($pdo, $studentId) ?? 'Student');
        $notifTitle = 'New Leave Request';
        $notifMsg = "Leave request submitted by $applicantName ($applicantRole)";
        $notifLink = '/school-admin/leave-requests';
        $eventKey = 'LEAVE_REQUEST_SUBMITTED';

        $this->notifyPrincipals($pdo, $schoolId, $notifTitle, $notifMsg, $notifLink, $eventKey);

        $this->log('Leave request applied', ['id' => $id, 'role' => $applicantRole, 'school_id' => $schoolId]);

        return $this->repo->findByIdWithDetails($schoolId, $id);
    }

    public function updateLeaveStatus(array $user, int $id, array $data): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $workingYear = $this->schoolAdminService->getWorkingAcademicYear($pdo, $schoolId);
        if ($workingYear && $workingYear['status'] === 'Archived') {
            throw new ValidationException(['fields' => 'Archived academic years are read-only and cannot be modified.']);
        }

        $leave = $this->repo->findById($id);
        if ($leave === null || (int)$leave['school_id'] !== $schoolId) {
            throw new NotFoundException('Leave request not found.');
        }

        if (($leave['status'] ?? '') !== 'PENDING') {
            throw new ValidationException(['status' => 'Only pending leave requests can be updated.']);
        }

        $newStatus = $data['status'] ?? '';
        if (!in_array($newStatus, ['APPROVED', 'REJECTED'], true)) {
            throw new ValidationException(['status' => 'Invalid status. Can only approve or reject.']);
        }

        $rejectReason = null;
        if ($newStatus === 'REJECTED') {
            if (empty($data['reject_reason'])) {
                throw new ValidationException(['reject_reason' => 'Reason for rejection is required.']);
            }
            $rejectReason = trim($data['reject_reason']);
        }

        $this->beginTransaction($pdo);
        try {
            $updateData = [
                'status' => $newStatus,
                'updated_at' => date('Y-m-d H:i:s')
            ];

            if ($newStatus === 'APPROVED') {
                $updateData['approved_by'] = (int)$user['id'];
                $updateData['approved_at'] = date('Y-m-d H:i:s');

                // Automatically update attendance status to 'Leave' for approved leave dates
                $from = new \DateTime($leave['from_date']);
                $to = new \DateTime($leave['to_date']);
                $toForPeriod = (clone $to)->modify('+1 day');
                $interval = new \DateInterval('P1D');
                $period = new \DatePeriod($from, $interval, $toForPeriod);

                if (($leave['applicant_role'] ?? '') === 'TEACHER' && !empty($leave['teacher_id'])) {
                    $stmtAttUpsert = $pdo->prepare("
                        INSERT INTO teacher_attendance (school_id, academic_year_id, staff_id, date, status, reach_time)
                        VALUES (:sid, :ayid, :staff_id, :date, 'Leave', NULL)
                        ON DUPLICATE KEY UPDATE status = 'Leave', updated_at = NOW()
                    ");
                    foreach ($period as $dt) {
                        $dateStr = $dt->format('Y-m-d');
                        $stmtAttUpsert->execute([
                            ':sid' => $schoolId,
                            ':ayid' => (int)$leave['academic_year_id'],
                            ':staff_id' => (int)$leave['teacher_id'],
                            ':date' => $dateStr
                        ]);
                    }
                } elseif (($leave['applicant_role'] ?? '') === 'STUDENT' && !empty($leave['student_id'])) {
                    $studentId = (int)$leave['student_id'];
                    $stmtClass = $pdo->prepare("SELECT class_id FROM students WHERE id = :st_id LIMIT 1");
                    $stmtClass->execute([':st_id' => $studentId]);
                    $classId = (int)($stmtClass->fetchColumn() ?: 0);

                    $stmtStAttUpsert = $pdo->prepare("
                        INSERT INTO attendance (school_id, class_id, student_id, date, status, created_at)
                        VALUES (:sid, :cid, :student_id, :date, 'LEAVE', NOW())
                        ON DUPLICATE KEY UPDATE status = 'LEAVE'
                    ");
                    foreach ($period as $dt) {
                        $dateStr = $dt->format('Y-m-d');
                        $stmtStAttUpsert->execute([
                            ':sid' => $schoolId,
                            ':cid' => $classId,
                            ':student_id' => $studentId,
                            ':date' => $dateStr
                        ]);
                    }
                }
            } else {
                $updateData['rejected_by'] = (int)$user['id'];
                $updateData['rejected_at'] = date('Y-m-d H:i:s');
                $updateData['reject_reason'] = $rejectReason;
            }

            $this->repo->update($id, $updateData);

            // Notify applicant (In-App & Push Notification to Teacher/Student/Parent)
            $dateRange = $this->formatLeaveDateRange($leave['from_date'], $leave['to_date']);

            if ($newStatus === 'APPROVED') {
                $title = 'Leave Request Approved';
                $message = "Your leave request for $dateRange has been approved.";
                $eventKey = 'LEAVE_APPROVED';
            } else {
                $title = 'Leave Request Rejected';
                $message = !empty($rejectReason)
                    ? "Your leave request for $dateRange has been rejected. Reason: $rejectReason"
                    : "Your leave request for $dateRange has been rejected.";
                $eventKey = 'LEAVE_REJECTED';
            }

            $targetStudentId = (($leave['applicant_role'] ?? '') === 'STUDENT' && !empty($leave['student_id']))
                ? (int)$leave['student_id']
                : null;

            $recipients = $this->resolveRecipientsForLeaveRequest($pdo, $leave);
            if (!empty($recipients)) {
                $dispatcher = new PushDispatcher($pdo, new \App\Shared\Notifications\FcmClient($pdo));
                foreach ($recipients as $rec) {
                    $recRole = $rec['role'];
                    $recUserId = (int)$rec['user_id'];
                    $link = ($recRole === 'TEACHER') 
                        ? '/teacher/leaves' 
                        : (($recRole === 'STUDENT') ? '/student/leaves' : '/parent/leaves');

                    $dispatcher->toUser($schoolId, $recUserId, $recRole, $eventKey, $title, $message, $link, $targetStudentId);
                }
            } else {
                $applicantUserRole = $leave['applicant_role'] === 'TEACHER' ? 'TEACHER' : 'PARENT';
                $link = $leave['applicant_role'] === 'TEACHER' ? '/teacher/leaves' : '/parent/leaves';
                $this->createNotification($pdo, $schoolId, $applicantUserRole, $title, $message, $link, $eventKey, $targetStudentId);
            }

            $this->commit($pdo);
        } catch (\Exception $e) {
            $this->rollback($pdo);
            throw $e;
        }

        $this->log('Leave request status updated', ['id' => $id, 'status' => $newStatus, 'school_id' => $schoolId]);

        return $this->repo->findByIdWithDetails($schoolId, $id);
    }

    public function cancelLeaveRequest(array $user, int $id): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $workingYear = $this->schoolAdminService->getWorkingAcademicYear($pdo, $schoolId);
        if ($workingYear && $workingYear['status'] === 'Archived') {
            throw new ValidationException(['fields' => 'Archived academic years are read-only and cannot be modified.']);
        }

        $leave = $this->repo->findById($id);
        if ($leave === null || (int)$leave['school_id'] !== $schoolId) {
            throw new NotFoundException('Leave request not found.');
        }

        // Cancel permission: Applicant user or school admin
        $isAdmin = in_array($user['role'] ?? '', ['SUPER_ADMIN', 'SCHOOL_ADMIN'], true);
        $isCreator = (int)($leave['created_by'] ?? 0) === (int)$user['id'];

        if (!$isAdmin && !$isCreator) {
            throw new ForbiddenException('You are not authorized to cancel this leave request.');
        }

        if (in_array($leave['status'] ?? '', ['CANCELLED', 'REJECTED'], true)) {
            throw new ValidationException(['status' => 'This leave request is already rejected or cancelled.']);
        }

        $this->beginTransaction($pdo);
        try {
            $oldStatus = $leave['status'];

            $this->repo->update($id, [
                'status' => 'CANCELLED',
                'updated_at' => date('Y-m-d H:i:s')
            ]);

            // If creator cancelled, notify ONLY Principals. If admin cancelled, notify creator.
            if ($isCreator) {
                $this->notifyPrincipals(
                    $pdo,
                    $schoolId,
                    'Leave Request Cancelled',
                    'A leave request was cancelled by the applicant.',
                    '/school-admin/leave-requests',
                    'LEAVE_CANCELLED_BY_APPLICANT'
                );
            } else {
                $applicantUserRole = $leave['applicant_role'] === 'TEACHER' ? 'TEACHER' : 'PARENT';
                $targetStudentId = (($leave['applicant_role'] ?? '') === 'STUDENT' && !empty($leave['student_id']))
                    ? (int)$leave['student_id']
                    : null;
                $this->createNotification(
                    $pdo,
                    $schoolId,
                    $applicantUserRole,
                    "Leave Request Cancelled by Admin",
                    "Your leave request has been cancelled by an administrator.",
                    $leave['applicant_role'] === 'TEACHER' ? '/teacher/leaves' : '/parent/leaves',
                    'LEAVE_CANCELLED_BY_ADMIN',
                    $targetStudentId
                );
            }

            $this->commit($pdo);
        } catch (\Exception $e) {
            $this->rollback($pdo);
            throw $e;
        }

        $this->log('Leave request cancelled', ['id' => $id, 'school_id' => $schoolId]);

        return $this->repo->findByIdWithDetails($schoolId, $id);
    }

    // Helpers

    private function resolveTeacher(array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $userId = (int)($user['id'] ?? 0);
        $phone = trim((string)($user['phone'] ?? ''));
        $email = trim((string)($user['email'] ?? ''));

        if ($userId > 0 && ($phone === '' || $email === '')) {
            $stmtU = $pdo->prepare("SELECT phone, email FROM users WHERE id = :id LIMIT 1");
            $stmtU->execute([':id' => $userId]);
            $uRow = $stmtU->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                if ($phone === '') $phone = trim((string)($uRow['phone'] ?? ''));
                if ($email === '') $email = trim((string)($uRow['email'] ?? ''));
            }
        }

        // 1. Direct ID match check
        if ($userId > 0) {
            $stmt = $pdo->prepare("SELECT * FROM staff WHERE id = :id AND school_id = :sid LIMIT 1");
            $stmt->execute([':id' => $userId, ':sid' => $schoolId]);
            $staff = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($staff) {
                return $staff;
            }
        }

        // 2. Email or Phone match (including clean phone / last 10 digits)
        $cleanPhone = preg_replace('/\D/', '', $phone);
        $last10 = strlen($cleanPhone) >= 10 ? substr($cleanPhone, -10) : $cleanPhone;

        if ($last10 !== '') {
            $stmt = $pdo->prepare("
                SELECT * FROM staff 
                WHERE school_id = :sid 
                  AND (phone = :phone OR RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = :last10)
                ORDER BY id DESC LIMIT 1
            ");
            $stmt->execute([':sid' => $schoolId, ':phone' => $phone, ':last10' => $last10]);
            $staff = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($staff) {
                return $staff;
            }
        }

        if ($email !== '') {
            $stmt = $pdo->prepare("SELECT * FROM staff WHERE school_id = :sid AND LOWER(email) = LOWER(:email) ORDER BY id DESC LIMIT 1");
            $stmt->execute([':sid' => $schoolId, ':email' => $email]);
            $staff = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($staff) {
                return $staff;
            }
        }

        // Return a virtual staff record fallback if no staff table row exists yet
        return [
            'id'        => $userId,
            'school_id' => $schoolId,
            'name'      => $user['name'] ?? 'Teacher User',
            'phone'     => $phone,
            'email'     => $email,
            'role'      => 'Teacher',
        ];
    }

    private function resolveStudentsForUser(array $user): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $phone = trim((string)($user['phone'] ?? ''));
        $email = trim((string)($user['email'] ?? ''));
        $pdo = $this->repo->getPdo();

        if (empty($phone) && isset($user['id'])) {
            $stmt = $pdo->prepare("SELECT phone, email FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $user['id']]);
            $uRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                if (empty($phone)) $phone = trim((string)($uRow['phone'] ?? ''));
                if (empty($email)) $email = trim((string)($uRow['email'] ?? ''));
            }
        }

        $digits = preg_replace('/[^0-9]/', '', $phone);
        $phone10 = strlen($digits) >= 10 ? substr($digits, -10) : '';

        if (empty($phone) || (strlen($phone) < 10 && $phone10 === '')) {
            if (!empty($email)) {
                $stmt = $pdo->prepare("
                    SELECT s.*, 
                           c.name AS class_name, 
                           c.section AS section_name,
                           ay.name AS academic_year_name,
                           ay.status AS academic_year_status,
                           (CASE WHEN UPPER(COALESCE(ay.status, '')) = 'ACTIVE' OR ay.is_current = 1 OR s.academic_year_id IS NULL THEN 1 ELSE 0 END) AS is_current_academic_year
                    FROM students s
                    LEFT JOIN classes c ON s.class_id = c.id
                    LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
                    WHERE s.school_id = :sid
                      AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
                      AND s.exit_date IS NULL
                      AND (LOWER(COALESCE(s.email, '')) = LOWER(:email1) OR LOWER(COALESCE(s.student_email, '')) = LOWER(:email2))
                    ORDER BY (CASE WHEN UPPER(COALESCE(ay.status, '')) = 'ACTIVE' THEN 2 WHEN ay.is_current = 1 THEN 1 ELSE 0 END) DESC, s.id DESC
                ");
                $stmt->execute([':sid' => $schoolId, ':email1' => $email, ':email2' => $email]);
                $raw = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $filtered = [];
                $seen = [];
                foreach ($raw as $st) {
                    $st['id'] = (int)$st['id'];
                    $st['is_current_academic_year'] = (int)($st['is_current_academic_year'] ?? 0);
                    $identity = !empty($st['admission_no']) ? 'ADM_' . $st['admission_no'] : 'NAME_' . mb_strtolower(trim($st['name'] ?? ''));
                    if (!isset($seen[$identity])) {
                        $seen[$identity] = true;
                        $filtered[] = $st;
                    }
                }
                return $filtered;
            }
            return [];
        }

        $phoneSql = "
            (s.parent_phone = :p1 AND s.parent_phone IS NOT NULL AND s.parent_phone != '') OR
            (s.father_phone = :p2 AND s.father_phone IS NOT NULL AND s.father_phone != '') OR
            (s.mother_phone = :p3 AND s.mother_phone IS NOT NULL AND s.mother_phone != '') OR
            (s.guardian_phone = :p4 AND s.guardian_phone IS NOT NULL AND s.guardian_phone != '') OR
            (s.student_mobile = :p5 AND s.student_mobile IS NOT NULL AND s.student_mobile != '')
        ";
        $params = [
            ':sid' => $schoolId,
            ':p1'  => $phone,
            ':p2'  => $phone,
            ':p3'  => $phone,
            ':p4'  => $phone,
            ':p5'  => $phone,
        ];
        if (strlen($phone10) === 10) {
            $phoneSql .= "
                OR (s.parent_phone IS NOT NULL AND s.parent_phone != '' AND RIGHT(TRIM(s.parent_phone), 10) = :q1)
                OR (s.father_phone IS NOT NULL AND s.father_phone != '' AND RIGHT(TRIM(s.father_phone), 10) = :q2)
                OR (s.mother_phone IS NOT NULL AND s.mother_phone != '' AND RIGHT(TRIM(s.mother_phone), 10) = :q3)
                OR (s.guardian_phone IS NOT NULL AND s.guardian_phone != '' AND RIGHT(TRIM(s.guardian_phone), 10) = :q4)
                OR (s.student_mobile IS NOT NULL AND s.student_mobile != '' AND RIGHT(TRIM(s.student_mobile), 10) = :q5)
            ";
            $params[':q1'] = $phone10;
            $params[':q2'] = $phone10;
            $params[':q3'] = $phone10;
            $params[':q4'] = $phone10;
            $params[':q5'] = $phone10;
        }

        $stmt = $pdo->prepare("
            SELECT s.*, 
                   c.name AS class_name, 
                   c.section AS section_name,
                   ay.name AS academic_year_name,
                   ay.status AS academic_year_status,
                   (CASE WHEN UPPER(COALESCE(ay.status, '')) = 'ACTIVE' OR ay.is_current = 1 OR s.academic_year_id IS NULL THEN 1 ELSE 0 END) AS is_current_academic_year
            FROM students s
            LEFT JOIN classes c ON s.class_id = c.id
            LEFT JOIN academic_years ay ON s.academic_year_id = ay.id
            WHERE s.school_id = :sid
              AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
              AND s.exit_date IS NULL
              AND ($phoneSql)
            ORDER BY (CASE WHEN UPPER(COALESCE(ay.status, '')) = 'ACTIVE' THEN 2 WHEN ay.is_current = 1 THEN 1 ELSE 0 END) DESC, s.id DESC
        ");

        $stmt->execute($params);

        $rawStudents = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $filtered = [];
        $seenIdentityMap = [];
        foreach ($rawStudents as $st) {
            $st['id'] = (int)$st['id'];
            $st['is_current_academic_year'] = (int)($st['is_current_academic_year'] ?? 0);
            $identity = !empty($st['admission_no']) ? 'ADM_' . $st['admission_no'] : 'NAME_' . mb_strtolower(trim($st['name'] ?? ''));
            if (!isset($seenIdentityMap[$identity])) {
                $seenIdentityMap[$identity] = true;
                $filtered[] = $st;
            }
        }

        return $filtered;
    }

    private function getAssignedClassIds(int $teacherId, int $schoolId): array
    {
        $stmt = $this->repo->getPdo()->prepare("
            SELECT DISTINCT class_id 
            FROM subjects 
            WHERE teacher_id = :teacher_id AND school_id = :school_id
        ");
        $stmt->execute([':teacher_id' => $teacherId, ':school_id' => $schoolId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function getStudentName(PDO $pdo, int $studentId): ?string
    {
        $stmt = $pdo->prepare("SELECT name FROM students WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $studentId]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (string)$val : null;
    }

    private function getStudentClassId(PDO $pdo, int $studentId): ?int
    {
        $stmt = $pdo->prepare("SELECT class_id FROM students WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $studentId]);
        $val = $stmt->fetchColumn();
        return $val !== false ? (int)$val : null;
    }

    private function getHolidaysList(PDO $pdo, int $schoolId): array
    {
        $stmt = $pdo->prepare("SELECT date FROM holidays WHERE school_id = :sid");
        $stmt->execute([':sid' => $schoolId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function formatLeaveDateRange(string $fromDate, string $toDate): string
    {
        $fromTs = strtotime($fromDate);
        $toTs = strtotime($toDate);

        if ($fromTs === $toTs) {
            return date('j M Y', $fromTs);
        }

        return date('j M Y', $fromTs) . ' - ' . date('j M Y', $toTs);
    }

    private function resolveRecipientsForLeaveRequest(PDO $pdo, array $leave): array
    {
        $recipients = [];
        $addedUserIds = [];
        $addedPhones = [];

        $normalizePhone = static function (?string $raw): string {
            $digits = preg_replace('/[^0-9]/', '', (string)$raw);
            return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
        };

        $addRecipient = static function (array $row) use (&$recipients, &$addedUserIds, &$addedPhones, $normalizePhone): void {
            $uid = (int)($row['id'] ?? 0);
            if ($uid <= 0 || isset($addedUserIds[$uid])) {
                return;
            }
            $normPhone = $normalizePhone($row['phone'] ?? '');
            if ($normPhone !== '' && isset($addedPhones[$normPhone])) {
                return;
            }
            $addedUserIds[$uid] = true;
            if ($normPhone !== '') {
                $addedPhones[$normPhone] = true;
            }
            $recipients[] = [
                'user_id' => $uid,
                'role' => strtoupper((string)($row['role'] ?? '')),
            ];
        };

        $schoolId = (int)($leave['school_id'] ?? 0);
        $createdBy = (int)($leave['created_by'] ?? 0);

        // 1. Primary recipient: the exact user account that submitted the leave request
        if ($createdBy > 0) {
            $stmt = $pdo->prepare("
                SELECT id, role, phone FROM users
                WHERE id = :id AND school_id = :sid AND (status IS NULL OR UPPER(status) = 'ACTIVE')
                LIMIT 1
            ");
            $stmt->execute([':id' => $createdBy, ':sid' => $schoolId]);
            $creator = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($creator) {
                $addRecipient($creator);
                return $recipients;
            }
        }

        // 2. Fallback for TEACHER leave request if creator account is unavailable
        if (($leave['applicant_role'] ?? '') === 'TEACHER' && !empty($leave['teacher_id'])) {
            $stmtStaff = $pdo->prepare("SELECT phone, email FROM staff WHERE id = :id LIMIT 1");
            $stmtStaff->execute([':id' => (int)$leave['teacher_id']]);
            $staff = $stmtStaff->fetch(PDO::FETCH_ASSOC);
            if ($staff) {
                $phone = trim($staff['phone'] ?? '');
                $email = trim($staff['email'] ?? '');
                if ($phone !== '' || $email !== '') {
                    $conds = [];
                    $params = [':sid' => $schoolId];
                    if ($phone !== '') {
                        $conds[] = "phone = :phone";
                        $params[':phone'] = $phone;
                    }
                    if ($email !== '') {
                        $conds[] = "email = :email";
                        $params[':email'] = $email;
                    }
                    $sql = "SELECT id, role, phone FROM users WHERE school_id = :sid AND (status IS NULL OR UPPER(status) = 'ACTIVE') AND UPPER(role) = 'TEACHER' AND (" . implode(' OR ', $conds) . ") LIMIT 1";
                    $stmtUser = $pdo->prepare($sql);
                    $stmtUser->execute($params);
                    $teacher = $stmtUser->fetch(PDO::FETCH_ASSOC);
                    if ($teacher) {
                        $addRecipient($teacher);
                    }
                }
            }
        }

        // 3. Fallback for STUDENT leave request if creator account is unavailable
        if (($leave['applicant_role'] ?? '') === 'STUDENT' && !empty($leave['student_id'])) {
            $studentId = (int)$leave['student_id'];
            $stmtSt = $pdo->prepare("
                SELECT id, student_mobile, parent_phone, father_phone, mother_phone, guardian_phone, email, student_email 
                FROM students 
                WHERE id = :id LIMIT 1
            ");
            $stmtSt->execute([':id' => $studentId]);
            $st = $stmtSt->fetch(PDO::FETCH_ASSOC);
            if ($st) {
                $parentPhones = array_values(array_filter(array_map('trim', [
                    $st['parent_phone'] ?? '',
                    $st['father_phone'] ?? '',
                    $st['mother_phone'] ?? '',
                    $st['guardian_phone'] ?? ''
                ])));
                $studentPhones = array_values(array_filter(array_map('trim', [
                    $st['student_mobile'] ?? ''
                ])));
                $studentEmails = array_values(array_filter(array_map('trim', [
                    $st['student_email'] ?? '',
                    $st['email'] ?? ''
                ])));

                // A. Match PARENT user account first
                if (!empty($parentPhones) || !empty($studentEmails)) {
                    $pConds = [];
                    $pParams = [':sid' => $schoolId];

                    if (!empty($parentPhones)) {
                        $pPlaceholders = [];
                        foreach ($parentPhones as $idx => $ph) {
                            $k = ":pph_$idx";
                            $pPlaceholders[] = "phone = $k";
                            $pParams[$k] = $ph;
                        }
                        $pConds[] = "(" . implode(' OR ', $pPlaceholders) . ")";
                    }
                    if (!empty($studentEmails)) {
                        $ePlaceholders = [];
                        foreach ($studentEmails as $idx => $em) {
                            $k = ":pem_$idx";
                            $ePlaceholders[] = "email = $k";
                            $pParams[$k] = $em;
                        }
                        $pConds[] = "(" . implode(' OR ', $ePlaceholders) . ")";
                    }

                    $sqlParent = "SELECT id, role, phone FROM users WHERE school_id = :sid AND (status IS NULL OR UPPER(status) = 'ACTIVE') AND UPPER(role) = 'PARENT' AND (" . implode(' OR ', $pConds) . ") ORDER BY id ASC LIMIT 1";
                    $stmtP = $pdo->prepare($sqlParent);
                    $stmtP->execute($pParams);
                    $parent = $stmtP->fetch(PDO::FETCH_ASSOC);
                    if ($parent) {
                        $addRecipient($parent);
                    }
                }

                // B. Match STUDENT user account only if no parent recipient was resolved
                if (empty($recipients) && (!empty($studentPhones) || !empty($studentEmails))) {
                    $sConds = [];
                    $sParams = [':sid' => $schoolId];

                    if (!empty($studentPhones)) {
                        $sPlaceholders = [];
                        foreach ($studentPhones as $idx => $sph) {
                            $k = ":sph_$idx";
                            $sPlaceholders[] = "phone = $k";
                            $sParams[$k] = $sph;
                        }
                        $sConds[] = "(" . implode(' OR ', $sPlaceholders) . ")";
                    }
                    if (!empty($studentEmails)) {
                        $sePlaceholders = [];
                        foreach ($studentEmails as $idx => $sem) {
                            $k = ":sem_$idx";
                            $sePlaceholders[] = "email = $k";
                            $sParams[$k] = $sem;
                        }
                        $sConds[] = "(" . implode(' OR ', $sePlaceholders) . ")";
                    }

                    $sqlStudent = "SELECT id, role, phone FROM users WHERE school_id = :sid AND (status IS NULL OR UPPER(status) = 'ACTIVE') AND UPPER(role) = 'STUDENT' AND (" . implode(' OR ', $sConds) . ") ORDER BY id ASC LIMIT 1";
                    $stmtS = $pdo->prepare($sqlStudent);
                    $stmtS->execute($sParams);
                    $student = $stmtS->fetch(PDO::FETCH_ASSOC);
                    if ($student) {
                        $addRecipient($student);
                    }
                }
            }
        }

        return $recipients;
    }

    private function notifyPrincipals(PDO $pdo, int $schoolId, string $title, string $message, string $link, string $eventKey): void
    {
        try {
            $stmtPrincipals = $pdo->prepare("
                SELECT DISTINCT u.id, u.role
                FROM users u
                LEFT JOIN staff st ON (
                    u.school_id = st.school_id
                    AND (
                        (u.phone IS NOT NULL AND u.phone != '' AND u.phone = st.phone)
                        OR (
                            u.phone IS NOT NULL AND st.phone IS NOT NULL
                            AND LENGTH(REGEXP_REPLACE(u.phone, '[^0-9]', '')) >= 10
                            AND RIGHT(REGEXP_REPLACE(u.phone, '[^0-9]', ''), 10) = RIGHT(REGEXP_REPLACE(st.phone, '[^0-9]', ''), 10)
                        )
                    )
                )
                WHERE u.school_id = :sid
                  AND (u.status IS NULL OR UPPER(u.status) = 'ACTIVE')
                  AND UPPER(COALESCE(u.role, '')) != 'SCHOOL_ADMIN'
                  AND (
                      UPPER(COALESCE(u.role, '')) = 'PRINCIPAL'
                      OR (
                          (st.status IS NULL OR UPPER(st.status) = 'ACTIVE')
                          AND (
                              UPPER(COALESCE(st.role, '')) = 'PRINCIPAL'
                              OR COALESCE(st.is_principal, 0) = 1
                          )
                      )
                  )
            ");
            $stmtPrincipals->execute([':sid' => $schoolId]);
            $principals = $stmtPrincipals->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $notifiedUserIds = [];
            $category = NotificationCatalog::categoryFor($eventKey);
            foreach ($principals as $pr) {
                $pUid = (int)$pr['id'];
                if ($pUid <= 0 || isset($notifiedUserIds[$pUid])) {
                    continue;
                }
                $notifiedUserIds[$pUid] = true;
                $pRole = strtoupper($pr['role'] ?? 'TEACHER');

                $stmtNotif = $pdo->prepare("
                    INSERT INTO dashboard_notifications (school_id, user_role, user_id, title, message, link, category, event_key, is_read)
                    VALUES (:school_id, :user_role, :user_id, :title, :message, :link, :category, :event_key, 0)
                ");
                $stmtNotif->execute([
                    ':school_id' => $schoolId,
                    ':user_role' => $pRole,
                    ':user_id' => $pUid,
                    ':title' => $title,
                    ':message' => $message,
                    ':link' => $link,
                    ':category' => $category,
                    ':event_key' => $eventKey,
                ]);

                PushDispatcher::pushOnly($pdo, $schoolId, $pRole, $pUid, $eventKey, $title, $message, $link);
            }
        } catch (\Throwable $e) {
            error_log('[leave] Failed to notify principals: ' . $e->getMessage());
        }
    }

    private function createNotification(PDO $pdo, int $schoolId, string $role, string $title, string $message, ?string $link = null, ?string $eventKey = null, ?int $studentId = null): void
    {
        $stmt = $pdo->prepare("
            INSERT INTO dashboard_notifications (school_id, user_role, student_id, title, message, link, category, event_key, is_read)
            VALUES (:school_id, :user_role, :student_id, :title, :message, :link, :category, :event_key, 0)
        ");
        $stmt->execute([
            ':school_id' => $schoolId,
            ':user_role' => $role,
            ':student_id' => $studentId,
            ':title' => $title,
            ':message' => $message,
            ':link' => $link,
            ':category' => $eventKey !== null ? NotificationCatalog::categoryFor($eventKey) : null,
            ':event_key' => $eventKey,
        ]);

        if ($eventKey !== null && $role !== 'SCHOOL_ADMIN') {
            PushDispatcher::pushOnly($pdo, $schoolId, $role, null, $eventKey, $title, $message, $link);
        }
    }

    public function getDisabledDates(array $user, array $params = []): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $pdo = $this->repo->getPdo();
        $role = strtoupper($user['role'] ?? '');

        // 1. Fetch official holidays
        $stmtHol = $pdo->prepare("SELECT date, name FROM holidays WHERE school_id = :sid");
        $stmtHol->execute([':sid' => $schoolId]);
        $holidays = $stmtHol->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $holidayDates = [];
        $holidayNames = [];
        foreach ($holidays as $h) {
            $d = $h['date'] ?? null;
            $name = $h['name'] ?? 'Official Holiday';
            if (!empty($d)) {
                $holidayDates[] = $d;
                $holidayNames[$d] = $name;
            }
        }
        $holidayDates = array_values(array_unique($holidayDates));

        // 2. Fetch Present dates and existing leave dates
        $presentDates = [];
        $existingLeaveDates = [];

        if ($role === 'TEACHER') {
            $teacher = $this->resolveTeacher($user);
            $staffId = (int)($teacher['id'] ?? 0);
            $uid = (int)($user['id'] ?? 0);

            // Collect all possible identifier IDs for this teacher
            $staffIds = array_filter([$staffId, $uid]);
            $phone = trim((string)($user['phone'] ?? $teacher['phone'] ?? ''));
            $cleanPhone = preg_replace('/\D/', '', $phone);
            $last10 = strlen($cleanPhone) >= 10 ? substr($cleanPhone, -10) : $cleanPhone;
            if ($last10 !== '') {
                $stmtMore = $pdo->prepare("
                    SELECT id FROM staff 
                    WHERE school_id = :sid 
                      AND (phone = :rawPhone OR RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = :last10)
                ");
                $stmtMore->execute([':sid' => $schoolId, ':rawPhone' => $phone, ':last10' => $last10]);
                $more = $stmtMore->fetchAll(PDO::FETCH_COLUMN) ?: [];
                foreach ($more as $mid) {
                    $staffIds[] = (int)$mid;
                }
            }
            $staffIds = array_values(array_unique(array_filter($staffIds)));
            $inStaff = !empty($staffIds) ? implode(',', $staffIds) : '0';

            // Present dates in teacher_attendance
            $stmtPres = $pdo->prepare("
                SELECT DISTINCT date FROM teacher_attendance 
                WHERE school_id = :sid 
                  AND (staff_id IN ({$inStaff}) OR (user_id IS NOT NULL AND user_id IN ({$inStaff})))
                  AND UPPER(status) = 'PRESENT'
            ");
            $stmtPres->execute([':sid' => $schoolId]);
            $presentDates = $stmtPres->fetchAll(PDO::FETCH_COLUMN) ?: [];

            // Existing pending/approved leave requests
            $stmtLeaves = $pdo->prepare("
                SELECT `from_date`, `to_date` FROM `leave_requests` 
                WHERE school_id = :sid 
                  AND (teacher_id IN ({$inStaff}) OR created_by IN ({$inStaff})) 
                  AND status IN ('PENDING', 'APPROVED')
            ");
            $stmtLeaves->execute([':sid' => $schoolId]);
            $leaves = $stmtLeaves->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($leaves as $lv) {
                $s = $lv['from_date'];
                $e = $lv['to_date'];
                if ($s && $e) {
                    try {
                        $startDt = new \DateTime($s);
                        $endDt = (new \DateTime($e))->modify('+1 day');
                        foreach (new \DatePeriod($startDt, new \DateInterval('P1D'), $endDt) as $dt) {
                            $existingLeaveDates[] = $dt->format('Y-m-d');
                        }
                    } catch (\Exception $ex) {
                        $existingLeaveDates[] = $s;
                    }
                }
            }
        } elseif ($role === 'PARENT' || $role === 'STUDENT') {
            $students = $this->resolveStudentsForUser($user);
            $studentId = null;
            if (!empty($params['student_id'])) {
                $studentId = (int)$params['student_id'];
            } elseif (!empty($students)) {
                $studentId = (int)$students[0]['id'];
            }

            if ($studentId > 0) {
                // Present dates in student attendance
                $stmtPres = $pdo->prepare("
                    SELECT DISTINCT date FROM attendance 
                    WHERE school_id = :sid AND student_id = :st_id AND UPPER(status) = 'PRESENT'
                ");
                $stmtPres->execute([':sid' => $schoolId, ':st_id' => $studentId]);
                $presentDates = $stmtPres->fetchAll(PDO::FETCH_COLUMN) ?: [];

                // Existing pending/approved leave requests
                $stmtLeaves = $pdo->prepare("
                    SELECT `from_date`, `to_date` FROM `leave_requests` 
                    WHERE school_id = :sid AND student_id = :st_id AND status IN ('PENDING', 'APPROVED')
                ");
                $stmtLeaves->execute([':sid' => $schoolId, ':st_id' => $studentId]);
                $leaves = $stmtLeaves->fetchAll(PDO::FETCH_ASSOC) ?: [];
                foreach ($leaves as $lv) {
                    $s = $lv['from_date'];
                    $e = $lv['to_date'];
                    if ($s && $e) {
                        try {
                            $startDt = new \DateTime($s);
                            $endDt = (new \DateTime($e))->modify('+1 day');
                            foreach (new \DatePeriod($startDt, new \DateInterval('P1D'), $endDt) as $dt) {
                                $existingLeaveDates[] = $dt->format('Y-m-d');
                            }
                        } catch (\Exception $ex) {
                            $existingLeaveDates[] = $s;
                        }
                    }
                }
            }
        }

        $presentDates = array_values(array_unique($presentDates));
        $existingLeaveDates = array_values(array_unique($existingLeaveDates));
        $disabledDates = array_values(array_unique(array_merge($presentDates, $holidayDates, $existingLeaveDates)));

        return [
            'present_dates' => $presentDates,
            'holiday_dates' => $holidayDates,
            'holiday_names' => $holidayNames,
            'existing_leave_dates' => $existingLeaveDates,
            'disabled_dates' => $disabledDates,
        ];
    }
}
