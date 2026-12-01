<?php

declare(strict_types=1);

namespace App\Domain\Teacher\Services;

use App\Shared\BaseService;
use App\Shared\Exceptions\ValidationException;
use App\Shared\Exceptions\NotFoundException;
use App\Shared\Notifications\NotificationCatalog;
use App\Shared\Notifications\PushDispatcher;
use App\Shared\Storage\StorageService;
use Psr\Log\LoggerInterface;
use PDO;

class HomeworkService extends BaseService
{
    private PDO $pdo;
    private StorageService $storage;

    public function __construct(PDO $pdo, ?StorageService $storage = null, ?LoggerInterface $logger = null)
    {
        parent::__construct($logger);
        $this->pdo = $pdo;
        $this->storage = $storage ?? new StorageService();
    }

    public function uploadAttachment($uploadedFile): array
    {
        if ($uploadedFile === null || $uploadedFile->getError() !== UPLOAD_ERR_OK) {
            throw new ValidationException(['file' => 'Unable to upload attachment. Please try again.'], 'Unable to upload attachment. Please try again.');
        }

        $originalFilename = $uploadedFile->getClientFilename();
        $extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'm4a', 'mp3', 'aac', 'wav'];

        if (!in_array($extension, $allowedExtensions, true)) {
            throw new ValidationException(['file' => 'Unsupported file format.'], 'Unsupported file format.');
        }

        $size = $uploadedFile->getSize();
        if ($size > 25 * 1024 * 1024) { // 10MB limit
            throw new ValidationException(['file' => 'File size exceeds the allowed limit.'], 'File size exceeds the allowed limit.');
        }

        $stored = $this->storage->storeUploadedFile($uploadedFile, StorageService::CATEGORY_HOMEWORK, 'hw');

        $isAudio = in_array($extension, ['m4a', 'mp3', 'aac', 'wav'], true);
        $fileType = ($extension === 'pdf') ? 'pdf' : ($isAudio ? 'audio' : 'image');

        return [
            'file_name' => $originalFilename,
            'file_path' => $stored['url'],
            'file_type' => $fileType,
            'file_size' => $size,
        ];
    }

    public function getTeacherHomework(array $user, ?int $classId = null): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);

        // Fetch staff ID if teacher
        $teacherId = $userId;

        $sql = "
            SELECT h.*, c.name AS class_name, c.section AS class_section,
                   (SELECT COUNT(*) FROM homework_attachments ha WHERE ha.homework_id = h.id) AS attachments_count
            FROM homework h
            LEFT JOIN classes c ON h.class_id = c.id
            WHERE h.school_id = :sid AND (h.teacher_id = :tid OR h.teacher_id = :uid)
        ";
        $params = [':sid' => $schoolId, ':tid' => $teacherId, ':uid' => $userId];
        if ($classId !== null && $classId > 0) {
            $sql .= " AND h.class_id = :cid";
            $params[':cid'] = $classId;
        }
        $sql .= " ORDER BY h.id ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map(fn($row) => $this->formatHomeworkRow($row), $rows);
    }

    public function getStudentHomework(array $user, ?int $headerStudentId = null): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);

        // Resolve student class_id cleanly (scoping to active students linked to user)
        $stmtStudent = $this->pdo->prepare("
            SELECT s.class_id, s.id AS student_id
            FROM students s
            JOIN users u ON u.school_id = s.school_id AND (
                (s.student_mobile IS NOT NULL AND s.student_mobile != '' AND u.phone = s.student_mobile) OR
                (s.parent_phone IS NOT NULL AND s.parent_phone != '' AND u.phone = s.parent_phone) OR
                (s.father_phone IS NOT NULL AND s.father_phone != '' AND u.phone = s.father_phone) OR
                (s.mother_phone IS NOT NULL AND s.mother_phone != '' AND u.phone = s.mother_phone) OR
                (s.guardian_phone IS NOT NULL AND s.guardian_phone != '' AND u.phone = s.guardian_phone) OR
                (u.email IS NOT NULL AND u.email != '' AND (u.email = s.email OR u.email = s.student_email))
            )
            WHERE u.id = :uid
              AND s.school_id = :sid
              AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
              AND s.exit_date IS NULL
              " . ($headerStudentId ? "AND s.id = :header_sid " : "") . "
            ORDER BY s.id DESC
            LIMIT 1
        ");
        $params = [':uid' => $userId, ':sid' => $schoolId];
        if ($headerStudentId) {
            $params[':header_sid'] = $headerStudentId;
        }
        $stmtStudent->execute($params);
        $studentInfo = $stmtStudent->fetch(PDO::FETCH_ASSOC);

        $classId = $studentInfo['class_id'] ?? null;

        if (!$classId) {
            return [];
        }

        $stmt = $this->pdo->prepare("
            SELECT h.*, c.name AS class_name, c.section AS class_section,
                   COALESCE(u.name, 'Teacher') AS teacher_name,
                   (SELECT COUNT(*) FROM homework_attachments ha WHERE ha.homework_id = h.id) AS attachments_count
            FROM homework h
            LEFT JOIN classes c ON h.class_id = c.id
            LEFT JOIN users u ON h.teacher_id = u.id
            WHERE h.school_id = :sid AND (h.class_id = :cid OR h.class_id IS NULL)
            ORDER BY h.id ASC
        ");
        $stmt->execute([':sid' => $schoolId, ':cid' => $classId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_map(fn($row) => $this->formatHomeworkRow($row), $rows);
    }

    public function createHomework(array $user, array $data): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);

        $title = trim((string)($data['title'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $classId = !empty($data['class_id']) ? (int)$data['class_id'] : null;
        $subjectId = !empty($data['subject_id']) ? (int)$data['subject_id'] : null;
        $attachments = is_array($data['attachments'] ?? null) ? $data['attachments'] : [];

        if (empty($description) && empty($attachments)) {
            throw new ValidationException(['description' => 'Please enter a homework description or upload at least one attachment.'], 'Please enter a homework description or upload at least one attachment.');
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO homework (school_id, class_id, subject_id, teacher_id, title, description)
            VALUES (:sid, :cid, :subid, :tid, :title, :desc)
        ");
        $stmt->execute([
            ':sid' => $schoolId,
            ':cid' => $classId,
            ':subid' => $subjectId,
            ':tid' => $userId,
            ':title' => !empty($title) ? $title : null,
            ':desc' => !empty($description) ? $description : null,
        ]);
        $homeworkId = (int)$this->pdo->lastInsertId();

        $this->saveAttachments($homeworkId, $attachments);

        // Send push notification to target class students & parents
        if ($classId) {
            $this->sendHomeworkNotification($schoolId, $classId, $homeworkId);
        }

        return $this->getHomeworkById($schoolId, $homeworkId);
    }

    public function updateHomework(array $user, int $id, array $data): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $userId = (int)($user['id'] ?? 0);

        $existing = $this->getHomeworkById($schoolId, $id);
        if (!$existing) {
            throw new NotFoundException('Homework not found');
        }

        // 1-hour modification window rule
        $createdAt = !empty($existing['created_at']) ? strtotime($existing['created_at']) : time();
        if ((time() - $createdAt) > 3600) {
            throw new ValidationException(
                ['time_limit' => 'Homework can only be edited within 1 hour of creation.'],
                'Homework can only be edited within 1 hour of creation.'
            );
        }

        $title = trim((string)($data['title'] ?? ''));
        $description = trim((string)($data['description'] ?? ''));
        $classId = !empty($data['class_id']) ? (int)$data['class_id'] : ($existing['class_id'] ?? null);
        $subjectId = array_key_exists('subject_id', $data)
            ? (!empty($data['subject_id']) ? (int)$data['subject_id'] : null)
            : ($existing['subject_id'] ?? null);
        $attachments = is_array($data['attachments'] ?? null) ? $data['attachments'] : [];

        if (empty($description) && empty($attachments)) {
            throw new ValidationException(['description' => 'Please enter a homework description or upload at least one attachment.'], 'Please enter a homework description or upload at least one attachment.');
        }

        $stmt = $this->pdo->prepare("
            UPDATE homework
            SET title = :title, description = :desc, class_id = :cid, subject_id = :subid
            WHERE id = :id AND school_id = :sid
        ");
        $stmt->execute([
            ':title' => !empty($title) ? $title : null,
            ':desc' => !empty($description) ? $description : null,
            ':cid' => $classId,
            ':subid' => $subjectId,
            ':id' => $id,
            ':sid' => $schoolId,
        ]);

        // Remove old attachments and replace with updated set
        $stmtDel = $this->pdo->prepare("DELETE FROM homework_attachments WHERE homework_id = :hid");
        $stmtDel->execute([':hid' => $id]);

        $this->saveAttachments($id, $attachments);

        return $this->getHomeworkById($schoolId, $id);
    }

    public function deleteHomework(array $user, int $id): array
    {
        $schoolId = (int)($user['school_id'] ?? 0);
        $existing = $this->getHomeworkById($schoolId, $id);
        if (!$existing) {
            throw new NotFoundException('Homework not found');
        }

        // 1-hour deletion window rule
        $createdAt = !empty($existing['created_at']) ? strtotime($existing['created_at']) : time();
        if ((time() - $createdAt) > 3600) {
            throw new ValidationException(
                ['time_limit' => 'Homework can only be deleted within 1 hour of creation.'],
                'Homework can only be deleted within 1 hour of creation.'
            );
        }

        // Remove the stored attachments (S3 objects or local files).
        if (!empty($existing['attachments'])) {
            foreach ($existing['attachments'] as $att) {
                if (!empty($att['file_path'])) {
                    $this->storage->delete((string)$att['file_path']);
                }
            }
        }

        $stmt = $this->pdo->prepare("DELETE FROM homework WHERE id = :id AND school_id = :sid");
        $stmt->execute([':id' => $id, ':sid' => $schoolId]);

        return ['status' => 'success', 'message' => 'Homework deleted successfully'];
    }

    private function getHomeworkById(int $schoolId, int $id): array
    {
        $stmt = $this->pdo->prepare("
            SELECT h.*, c.name AS class_name, c.section AS class_section,
                   COALESCE(u.name, 'Teacher') AS teacher_name,
                   (SELECT COUNT(*) FROM homework_attachments ha WHERE ha.homework_id = h.id) AS attachments_count
            FROM homework h
            LEFT JOIN classes c ON h.class_id = c.id
            LEFT JOIN users u ON h.teacher_id = u.id
            WHERE h.id = :id AND h.school_id = :sid
            LIMIT 1
        ");
        $stmt->execute([':id' => $id, ':sid' => $schoolId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->formatHomeworkRow($row) : [];
    }

    private function saveAttachments(int $homeworkId, array $attachments): void
    {
        if (empty($attachments)) return;

        $stmtAtt = $this->pdo->prepare("
            INSERT INTO homework_attachments (homework_id, file_name, file_path, file_type, file_size)
            VALUES (:hid, :fname, :fpath, :ftype, :fsize)
        ");

        foreach ($attachments as $att) {
            if (empty($att['file_name']) || empty($att['file_path'])) continue;
            $stmtAtt->execute([
                ':hid' => $homeworkId,
                ':fname' => $att['file_name'],
                ':fpath' => $att['file_path'],
                ':ftype' => $att['file_type'] ?? 'file',
                ':fsize' => (int)($att['file_size'] ?? 0),
            ]);
        }
    }

    private function formatHomeworkRow(array $row): array
    {
        $id = (int)$row['id'];

        // Fetch attachments
        $stmtAtt = $this->pdo->prepare("
            SELECT id, file_name, file_path, file_type, file_size
            FROM homework_attachments
            WHERE homework_id = :hid
            ORDER BY id ASC
        ");
        $stmtAtt->execute([':hid' => $id]);
        $attachments = $stmtAtt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $dt = new \DateTime($row['created_at'] ?? 'now');
        $assignedDate = $dt->format('d M Y'); // e.g. 05 Aug 2026
        $assignedTime = $dt->format('g:i A'); // e.g. 2:30 PM

        $className = !empty($row['class_name']) 
            ? $row['class_name'] . (!empty($row['class_section']) ? ' - ' . $row['class_section'] : '')
            : 'All Classes';

        return [
            'id' => $id,
            'school_id' => (int)$row['school_id'],
            'class_id' => $row['class_id'] !== null ? (int)$row['class_id'] : null,
            'subject_id' => isset($row['subject_id']) && $row['subject_id'] !== null ? (int)$row['subject_id'] : null,
            'class_name' => $className,
            'teacher_id' => $row['teacher_id'] !== null ? (int)$row['teacher_id'] : null,
            'teacher_name' => $row['teacher_name'] ?? 'Teacher',
            'title' => $row['title'] ?? '',
            'description' => $row['description'] ?? '',
            'assigned_date' => $assignedDate,
            'assigned_time' => $assignedTime,
            'created_at' => $row['created_at'],
            'attachments_count' => count($attachments),
            'attachments' => $attachments,
        ];
    }

    private function sendHomeworkNotification(int $schoolId, int $classId, int $homeworkId): void
    {
        $hw = $this->getHomeworkById($schoolId, $homeworkId);
        $subjectTitle = !empty($hw['title']) ? $hw['title'] : 'Homework';
        $className = !empty($hw['class_name']) ? $hw['class_name'] : '';

        // Query target student/parent user IDs paired with their exact active student_id for this class
        $stmtUsers = $this->pdo->prepare("
            SELECT DISTINCT s.id AS student_id, u.id AS user_id, u.role
            FROM students s
            JOIN users u ON u.school_id = s.school_id AND (
                (s.student_mobile IS NOT NULL AND s.student_mobile != '' AND u.phone = s.student_mobile) OR
                (s.parent_phone IS NOT NULL AND s.parent_phone != '' AND u.phone = s.parent_phone) OR
                (s.father_phone IS NOT NULL AND s.father_phone != '' AND u.phone = s.father_phone) OR
                (s.mother_phone IS NOT NULL AND s.mother_phone != '' AND u.phone = s.mother_phone) OR
                (s.guardian_phone IS NOT NULL AND s.guardian_phone != '' AND u.phone = s.guardian_phone) OR
                (u.email IS NOT NULL AND u.email != '' AND (u.email = s.email OR u.email = s.student_email))
            )
            WHERE s.school_id = :school_id
              AND s.class_id = :class_id
              AND (s.status IS NULL OR UPPER(s.status) = 'ACTIVE')
              AND s.exit_date IS NULL
              AND (u.status IS NULL OR UPPER(u.status) = 'ACTIVE')
              AND u.role IN ('STUDENT', 'PARENT')
        ");
        $stmtUsers->execute([':class_id' => $classId, ':school_id' => $schoolId]);
        $targetUsers = $stmtUsers->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $title = "New Homework: $subjectTitle";
        $message = "New homework assigned" . ($className ? " for $className" : "") . ". Tap to view.";
        $link = '/homework';

        $eventKey = 'HOMEWORK_ASSIGNED';
        $category = NotificationCatalog::categoryFor($eventKey);

        $stmtIns = $this->pdo->prepare("
            INSERT INTO dashboard_notifications (school_id, user_id, user_role, student_id, title, message, link, category, event_key, is_read)
            VALUES (:sid, :uid, :role, :stid, :title, :msg, :link, :cat, :ekey, 0)
        ");

        $pushedUserIds = [];
        foreach ($targetUsers as $u) {
            $uid = (int)$u['user_id'];
            $stId = (int)$u['student_id'];
            $uRole = (string)$u['role'];

            $stmtIns->execute([
                ':sid' => $schoolId,
                ':uid' => $uid,
                ':role' => $uRole,
                ':stid' => $stId,
                ':title' => $title,
                ':msg' => $message,
                ':link' => $link,
                ':cat' => $category,
                ':ekey' => $eventKey,
            ]);

            if (!isset($pushedUserIds[$uid])) {
                $pushedUserIds[$uid] = true;
                PushDispatcher::pushOnly(
                    $this->pdo, $schoolId, $uRole, $uid,
                    $eventKey, $title, $message, $link
                );
            }
        }
    }
}
