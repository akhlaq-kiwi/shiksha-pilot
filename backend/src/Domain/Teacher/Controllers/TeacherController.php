<?php

declare(strict_types=1);

namespace App\Domain\Teacher\Controllers;

use App\Domain\Teacher\Services\TeacherService;
use App\Shared\Auth\TokenService;
use App\Shared\BaseController;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use App\Domain\SchoolAdmin\Services\TeacherAttendanceService;
use App\Shared\Http\RequestParser;

class TeacherController extends BaseController
{
    public function __construct(
        TokenService    $tokenService,
        private TeacherService $service,
        private TeacherAttendanceService $teacherAttendanceService,
    ) {
        parent::__construct($tokenService);
    }

    public function getDashboard(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $data = $this->service->getDashboard((int) $user['id'], (int) $user['school_id']);

        return $this->success($response, $data);
    }

    // -------------------------------------------------------------------------
    // Schedule / Classes
    // -------------------------------------------------------------------------

    public function getTodaySchedule(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $params = $request->getQueryParams();
        $date = $params['date'] ?? null;

        $data = $this->service->getTodaySchedule((int) $user['id'], (int) $user['school_id'], $date);

        return $this->success($response, $data);
    }

    public function getMyClasses(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, ['TEACHER', 'PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN']);

        $params = $request->getQueryParams();
        $rawOnlyAssigned = strtolower(trim((string)($params['only_assigned'] ?? '')));
        $onlyAssigned = in_array($rawOnlyAssigned, ['1', 'true', 'yes'], true);
        $academicYearId = isset($params['academic_year_id']) && is_numeric($params['academic_year_id'])
            ? (int)$params['academic_year_id']
            : null;

        $data = $this->service->getMyClasses((int) $user['id'], (int) $user['school_id'], $onlyAssigned, $user, $academicYearId);

        return $this->success($response, $data);
    }

    // -------------------------------------------------------------------------
    // Students
    // -------------------------------------------------------------------------

    public function getStudentList(Request $request, Response $response): Response
    {
        $user    = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $params  = $request->getQueryParams();
        $classId = isset($params['class_id']) ? (int) $params['class_id'] : null;

        $data = $this->service->getStudentList((int) $user['school_id'], $classId, $user);

        return $this->success($response, $data);
    }

    public function getOutstanding(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $params = $request->getQueryParams();
        $classId = isset($params['class_id']) ? (int)$params['class_id'] : null;

        $data = $this->service->getOutstandingStudents($user, $classId);

        return $this->success($response, $data);
    }

    // -------------------------------------------------------------------------
    // Attendance
    // -------------------------------------------------------------------------

    public function markAttendance(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $body   = (array) $request->getParsedBody();
        $result = $this->service->markAttendance($user, $body);

        return $this->success($response, $result);
    }

    public function getAttendanceHistory(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $filters = $request->getQueryParams();
        $data    = $this->service->getAttendanceHistory((int) $user['id'], $filters, $user);

        return $this->success($response, $data);
    }

    // -------------------------------------------------------------------------
    // Assignments
    // -------------------------------------------------------------------------

    public function getAssignments(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $data = $this->service->getAssignments((int) $user['id'], (int) $user['school_id']);

        return $this->success($response, $data);
    }

    public function createAssignment(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $body   = (array) $request->getParsedBody();
        $result = $this->service->createAssignment($user, $body);

        return $this->success($response, $result, 'Created', 201);
    }

    // -------------------------------------------------------------------------
    // Learning Materials
    // -------------------------------------------------------------------------

    public function getMaterials(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $data = $this->service->getMaterials((int) $user['id'], (int) $user['school_id']);

        return $this->success($response, $data);
    }

    public function createMaterial(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $body   = (array) $request->getParsedBody();
        $result = $this->service->createMaterial($user, $body);

        return $this->success($response, $result, 'Created', 201);
    }

    // -------------------------------------------------------------------------
    // Exams / Marks
    // -------------------------------------------------------------------------

    public function getExams(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $data = $this->service->getExams((int) $user['id'], (int) $user['school_id']);

        return $this->success($response, $data);
    }

    public function enterMarks(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $body   = (array) $request->getParsedBody();
        $result = $this->service->enterMarks($body);

        return $this->success($response, $result);
    }

    public function getSalaries(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $data = $this->service->getSalaries((int) $user['id'], (int) $user['school_id']);

        return $this->success($response, $data);
    }

    public function getSalarySlip(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $params = $request->getQueryParams();
        $id = isset($params['id']) ? (int)$params['id'] : 0;

        $slip = $this->service->getSalarySlip((int) $user['id'], (int) $user['school_id'], $id);

        $response->getBody()->write($slip['data']);
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $slip['filename'] . '"')
            ->withStatus(200);
    }

    public function getExamsList(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, ['TEACHER', 'PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN']);
        $queryParams = $request->getQueryParams();
        $classId = isset($queryParams['class_id']) ? (int)$queryParams['class_id'] : null;
        $data = $this->service->getExamsList($user, $classId);
        return $this->success($response, $data);
    }

    public function getExamDetails(Request $request, Response $response, array $args): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, ['TEACHER', 'PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN']);
        $examId = (int)$args['id'];
        $queryParams = $request->getQueryParams();
        $classId = isset($queryParams['class_id']) ? (int)$queryParams['class_id'] : null;
        $data = $this->service->getExamDetails($user, $examId, $classId);
        return $this->success($response, $data);
    }

    public function getMarksSheet(Request $request, Response $response, array $args): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, ['TEACHER', 'PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN']);
        $examId = (int)$args['id'];
        $queryParams = $request->getQueryParams();
        $subjectId = (int)($queryParams['subject_id'] ?? 0);
        $classId = isset($queryParams['class_id']) ? (int)$queryParams['class_id'] : null;
        $data = $this->service->getMarksSheet($user, $examId, $subjectId, $classId);
        return $this->success($response, $data);
    }

    public function saveMarksSheet(Request $request, Response $response, array $args): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, ['TEACHER', 'PRINCIPAL', 'SCHOOL_ADMIN', 'ADMIN']);
        $examId = (int)$args['id'];
        $body = (array)$request->getParsedBody();
        $data = $this->service->saveMarksSheet($user, $examId, $body);
        return $this->success($response, $data, 'Marks saved successfully');
    }

    public function getNotifications(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');
        $queryParams = $request->getQueryParams();
        $limit = isset($queryParams['limit']) ? (int)$queryParams['limit'] : 50;
        $offset = isset($queryParams['offset']) ? (int)$queryParams['offset'] : 0;
        $data = $this->service->getNotifications($user, $limit, $offset);
        return $this->success($response, $data);
    }

    public function markNotificationRead(Request $request, Response $response, array $args): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');
        $id = (int)($args['id'] ?? 0);
        $body = RequestParser::body($request);
        $data = $this->service->markNotificationRead($user, $id, $body);
        return $this->success($response, $data);
    }

    public function deleteNotification(Request $request, Response $response, array $args): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');
        $id = (int)$args['id'];
        $data = $this->service->deleteNotification($user, $id);
        return $this->success($response, $data);
    }

    // -------------------------------------------------------------------------
    // Teacher Attendance (Own QR Scanning & History)
    // -------------------------------------------------------------------------

    public function scanTeacherAttendanceQr(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $body = RequestParser::body($request);
        $qrPayload = (string)($body['qr_payload'] ?? $body['token'] ?? '');

        $data = $this->teacherAttendanceService->scanTeacherQr($user, $qrPayload);

        return $this->success($response, $data, $data['message'] ?? 'Attendance processed');
    }

    public function getMyTeacherAttendanceHistory(Request $request, Response $response): Response
    {
        $user = $this->authenticate($request);
        $this->requireRole($user, 'TEACHER');

        $data = $this->teacherAttendanceService->getTeacherHistory($user);

        return $this->success($response, $data);
    }
}
