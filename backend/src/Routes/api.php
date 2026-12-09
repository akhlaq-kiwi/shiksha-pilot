<?php

declare(strict_types=1);

namespace App\Routes;

use Slim\App;
use App\Domain\Auth\Controllers\AuthController;
use App\Domain\Platform\Controllers\PlatformController;
use App\Domain\SchoolAdmin\Controllers\SchoolAdminController;
use App\Domain\Teacher\Controllers\TeacherController;
use App\Domain\Student\Controllers\StudentController;
use App\Domain\SchoolAdmin\Controllers\LeaveRequestController;
use App\Domain\Student\Controllers\VocabularyController;
use App\Domain\Teacher\Controllers\HomeworkController;
use App\Domain\TestSeries\Controllers\TestSeriesController;

use App\Domain\Platform\Controllers\ReportCardTemplateController;
use App\Domain\Platform\Controllers\DatabaseBackupController;
use App\Domain\Platform\Controllers\AppVersionController;
use App\Shared\Notifications\DeviceTokenController;

return function (App $app) {
    // Auth Domain
    $app->post('/api/auth/identify', [AuthController::class, 'identify']);
    $app->post('/api/auth/login', [AuthController::class, 'login']);
    $app->post('/api/auth/change-password', [AuthController::class, 'changePassword']);
    $app->post('/api/auth/verify-password', [AuthController::class, 'verifyPassword']);
    $app->post('/api/auth/app-lock', [AuthController::class, 'enableAppLock']);
    $app->post('/api/auth/app-lock/verify', [AuthController::class, 'verifyAppLock']);
    $app->post('/api/auth/app-lock/disable', [AuthController::class, 'disableAppLock']);
    $app->post('/api/auth/app-lock/forgot-pin/request-otp', [AuthController::class, 'requestAppLockForgotPinOtp']);
    $app->post('/api/auth/app-lock/forgot-pin/verify-otp', [AuthController::class, 'verifyAppLockForgotPinOtp']);
    $app->get('/api/auth/profile', [AuthController::class, 'getProfile']);
    $app->get('/api/auth/signature', [AuthController::class, 'getSignature']);
    $app->post('/api/auth/signature/extract', [AuthController::class, 'extractSignature']);
    $app->post('/api/auth/signature', [AuthController::class, 'saveSignature']);
    $app->delete('/api/auth/signature', [AuthController::class, 'removeSignature']);
    
    // Platform / Super Admin Domain
    $app->get('/api/platform/schools', [PlatformController::class, 'getSchools']);
    $app->post('/api/platform/schools', [PlatformController::class, 'createSchool']);
    $app->post('/api/platform/invitations', [PlatformController::class, 'inviteSchool']);
    $app->put('/api/platform/schools/{id}', [PlatformController::class, 'updateSchool']);
    $app->get('/api/platform/schools/{id}/credentials', [PlatformController::class, 'getSchoolCredentials']);
    $app->put('/api/platform/schools/{id}/credentials', [PlatformController::class, 'updateSchoolCredentials']);
    $app->delete('/api/platform/schools/{id}', [PlatformController::class, 'deleteSchool']);
    $app->get('/api/platform/schools/{id}/upgrade-preview', [PlatformController::class, 'previewUpgrade']);
    $app->post('/api/platform/schools/{id}/upgrade', [PlatformController::class, 'upgradePlan']);
    $app->get('/api/platform/plans', [PlatformController::class, 'getPlans']);
    $app->post('/api/platform/plans', [PlatformController::class, 'createPlan']);
    $app->put('/api/platform/plans/{id}', [PlatformController::class, 'updatePlan']);
    $app->get('/api/platform/subscriptions', [PlatformController::class, 'getSubscriptions']);
    $app->get('/api/platform/subscription/audit-logs', [PlatformController::class, 'getAuditLogs']);
    $app->get('/api/platform/stats', [PlatformController::class, 'getStats']);
    $app->get('/api/platform/growth-chart', [PlatformController::class, 'getGrowthChart']);
    $app->get('/api/platform/schools/{id}/stats', [PlatformController::class, 'getSchoolStats']);
    $app->delete('/api/platform/plans/{id}', [PlatformController::class, 'deletePlan']);
    $app->get('/api/platform/schools/{id}/teachers', [PlatformController::class, 'getSchoolTeachers']);
    $app->get('/api/platform/website-leads', [PlatformController::class, 'getWebsiteLeads']);
    $app->delete('/api/platform/website-leads/{id}', [PlatformController::class, 'deleteWebsiteLead']);

    // Early access sign-ups for the Android app (marketing site -> tester list)
    $app->get('/api/platform/early-access', [PlatformController::class, 'getEarlyAccessRequests']);
    $app->put('/api/platform/early-access/{id}', [PlatformController::class, 'updateEarlyAccessRequest']);
    $app->delete('/api/platform/early-access/{id}', [PlatformController::class, 'deleteEarlyAccessRequest']);
    $app->get('/api/platform/schools/{id}/students', [PlatformController::class, 'getSchoolStudents']);
    $app->get('/api/platform/schools/{id}/subscriptions', [PlatformController::class, 'getSchoolSubscriptions']);
    $app->get('/api/platform/schools/{id}/academic-years', [PlatformController::class, 'getSchoolAcademicYears']);
    $app->get('/api/platform/schools/{id}/classes', [PlatformController::class, 'getSchoolClasses']);
    $app->get('/api/platform/admins', [PlatformController::class, 'getAdmins']);
    $app->post('/api/platform/admins', [PlatformController::class, 'createAdmin']);

    // Super Admin Report Card Templates
    // Database backups (Super Admin)
    $app->get('/api/platform/backups', [DatabaseBackupController::class, 'listBackups']);
    $app->post('/api/platform/backups', [DatabaseBackupController::class, 'createBackup']);
    $app->get('/api/platform/backups/{id}/download', [DatabaseBackupController::class, 'getDownloadUrl']);
    $app->get('/api/platform/backups/{id}/file', [DatabaseBackupController::class, 'downloadFile']);
    $app->delete('/api/platform/backups/{id}', [DatabaseBackupController::class, 'deleteBackup']);

    // Mobile app version control: Super Admin sets it, the app checks it (public).
    $app->get('/api/platform/app-version', [AppVersionController::class, 'getSettings']);
    $app->post('/api/platform/app-version', [AppVersionController::class, 'publish']);
    $app->get('/api/app/version', [AppVersionController::class, 'check']);

    $app->get('/api/platform/report-card-templates', [ReportCardTemplateController::class, 'listTemplates']);
    $app->get('/api/platform/report-card-templates/{id}/schools', [ReportCardTemplateController::class, 'getAssignedSchools']);
    $app->post('/api/platform/report-card-templates', [ReportCardTemplateController::class, 'createTemplate']);
    $app->put('/api/platform/report-card-templates/{id}', [ReportCardTemplateController::class, 'updateTemplate']);
    $app->delete('/api/platform/report-card-templates/{id}', [ReportCardTemplateController::class, 'deleteTemplate']);
    $app->post('/api/platform/schools/{id}/report-card-template', [ReportCardTemplateController::class, 'assignTemplateToSchool']);

    // School Admin Domain
    $app->get('/api/school/stats', [SchoolAdminController::class, 'getDashboardStats']);
    $app->get('/api/school/students', [SchoolAdminController::class, 'getStudents']);
    $app->get('/api/school/students/check-sr-no', [SchoolAdminController::class, 'checkSrNo']);
    $app->get('/api/school/students/next-sr-no', [SchoolAdminController::class, 'getNextSrNo']);
    $app->get('/api/school/students/check-roll-no', [SchoolAdminController::class, 'checkRollNo']);
    $app->get('/api/school/students/{id}', [SchoolAdminController::class, 'getStudentById']);
    $app->get('/api/school/students/{student_id}/fees/receipt', [SchoolAdminController::class, 'getFeeReceipt']);
    $app->post('/api/school/students', [SchoolAdminController::class, 'createStudent']);
    $app->put('/api/school/students/{id}', [SchoolAdminController::class, 'updateStudent']);
    $app->post('/api/school/students/{id}/advance', [SchoolAdminController::class, 'advanceStudent']);
    $app->post('/api/school/upload', [SchoolAdminController::class, 'uploadDocument']);
    $app->get('/api/school/staff', [SchoolAdminController::class, 'getStaff']);
    $app->post('/api/school/staff', [SchoolAdminController::class, 'createStaff']);
    $app->put('/api/school/staff/{id}', [SchoolAdminController::class, 'updateStaff']);
    $app->get('/api/school/staff/{id}', [SchoolAdminController::class, 'getStaffDetails']);
    $app->post('/api/school/staff/{id}/request-principal-otp', [SchoolAdminController::class, 'requestPrincipalOtp']);
    $app->post('/api/school/staff/{id}/assign-principal', [SchoolAdminController::class, 'assignPrincipalRole']);
    $app->post('/api/school/staff/{id}/request-fee-collector-otp', [SchoolAdminController::class, 'requestFeeCollectorOtp']);
    $app->post('/api/school/staff/{id}/assign-fee-collector', [SchoolAdminController::class, 'assignFeeCollectorRole']);
    $app->get('/api/school/staff-payments', [SchoolAdminController::class, 'getStaffPayments']);
    $app->post('/api/school/staff-payments', [SchoolAdminController::class, 'payStaffSalary']);
    $app->post('/api/school/staff-payments/disburse-previous-year', [SchoolAdminController::class, 'disbursePreviousYearStaffSalary']);
    $app->delete('/api/school/staff-payments/{id}', [SchoolAdminController::class, 'revertStaffSalary']);
    $app->get('/api/school/financial-reports/preview', [SchoolAdminController::class, 'getFinancialPreview']);
    $app->get('/api/school/financial-reports/preview/export', [SchoolAdminController::class, 'exportFinancialPreviewReport']);
    $app->get('/api/school/financial-reports', [SchoolAdminController::class, 'getFinancialReports']);
    $app->post('/api/school/financial-reports', [SchoolAdminController::class, 'createFinancialReport']);
    $app->put('/api/school/financial-reports/{id}/settle', [SchoolAdminController::class, 'updateFinancialReportStatus']);
    $app->post('/api/school/financial-reports/{id}/settlement-request', [SchoolAdminController::class, 'submitSettlementRequest']);
    $app->delete('/api/school/financial-reports/{id}', [SchoolAdminController::class, 'deleteFinancialReport']);
    $app->get('/api/school/financial-reports/{id}/export', [SchoolAdminController::class, 'exportFinancialReport']);
    $app->get('/api/public/financial-reports/{id}/settlement/approve', [SchoolAdminController::class, 'ownerApproveSettlement']);
    $app->get('/api/public/financial-reports/{id}/settlement/reject', [SchoolAdminController::class, 'ownerRejectSettlement']);
    $app->get('/api/school/financial-reports/pending-count', [SchoolAdminController::class, 'getPendingFinancialReportCount']);
    $app->get('/api/school/expenses/pending-count', [SchoolAdminController::class, 'getPendingExpenseCount']);
    $app->get('/api/school/expenses/settings', [SchoolAdminController::class, 'getExpenseSettings']);
    $app->post('/api/school/expenses/settings', [SchoolAdminController::class, 'updateExpenseSettings']);
    $app->post('/api/school/expenses/{id}/approve', [SchoolAdminController::class, 'approveSchoolExpense']);
    $app->post('/api/school/expenses/{id}/reject', [SchoolAdminController::class, 'rejectSchoolExpense']);
    // Manage Discount / Discount Approval
    $app->get('/api/school/discount/settings', [SchoolAdminController::class, 'getDiscountSettings']);
    $app->post('/api/school/discount/settings', [SchoolAdminController::class, 'updateDiscountSettings']);
    $app->get('/api/school/discount-requests', [SchoolAdminController::class, 'getDiscountRequests']);
    $app->post('/api/school/discount-requests', [SchoolAdminController::class, 'createDiscountRequest']);
    $app->post('/api/school/discount-requests/{id}/approve', [SchoolAdminController::class, 'approveDiscountRequest']);
    $app->post('/api/school/discount-requests/{id}/reject', [SchoolAdminController::class, 'rejectDiscountRequest']);
    $app->post('/api/school/discount-requests/{id}/cancel', [SchoolAdminController::class, 'cancelDiscountRequest']);
    $app->get('/api/school/expenses', [SchoolAdminController::class, 'getSchoolExpenses']);
    $app->post('/api/school/expenses', [SchoolAdminController::class, 'createSchoolExpense']);
    $app->put('/api/school/expenses/{id}', [SchoolAdminController::class, 'updateSchoolExpense']);
    $app->delete('/api/school/expenses/{id}', [SchoolAdminController::class, 'deleteSchoolExpense']);
    $app->get('/api/school/additional-fees/types', [SchoolAdminController::class, 'getAdditionalFeeTypes']);
    $app->post('/api/school/additional-fees/types', [SchoolAdminController::class, 'createAdditionalFeeType']);
    $app->get('/api/school/admission-fees', [SchoolAdminController::class, 'getAdmissionFee']);
    $app->post('/api/school/admission-fees', [SchoolAdminController::class, 'createAdmissionFee']);
    $app->post('/api/school/annual-fees', [SchoolAdminController::class, 'createAnnualFee']);
    $app->put('/api/school/additional-fees/types/{id}', [SchoolAdminController::class, 'updateAdditionalFeeType']);
    $app->delete('/api/school/additional-fees/types/{id}', [SchoolAdminController::class, 'deleteAdditionalFeeType']);
    $app->get('/api/school/additional-fees/payments', [SchoolAdminController::class, 'getAdditionalFeePayments']);
    $app->post('/api/school/additional-fees/payments/{id}/pay', [SchoolAdminController::class, 'collectAdditionalFeePayment']);
    $app->post('/api/school/additional-fees/payments/{id}/revert', [SchoolAdminController::class, 'revertAdditionalFeePayment']);
    $app->post('/api/school/fees/request-revert-otp', [SchoolAdminController::class, 'requestFeeRevertOtp']);

    // Transport Fee Management
    $app->get('/api/school/transport-fees', [SchoolAdminController::class, 'getTransportFees']);
    $app->post('/api/school/transport-fees', [SchoolAdminController::class, 'assignTransportFee']);
    $app->put('/api/school/transport-fees/{id}', [SchoolAdminController::class, 'updateTransportFee']);
    $app->delete('/api/school/transport-fees/{id}', [SchoolAdminController::class, 'deleteTransportFee']);
    $app->put('/api/school/transport-fees/{id}/status', [SchoolAdminController::class, 'toggleTransportFeeStatus']);

    // Late Payment Penalty Management
    $app->get('/api/school/late-payment-penalty/stats', [SchoolAdminController::class, 'getLatePaymentPenaltyStats']);
    $app->get('/api/school/late-payment-penalty/config', [SchoolAdminController::class, 'getLatePaymentPenaltyConfig']);
    $app->post('/api/school/late-payment-penalty/config', [SchoolAdminController::class, 'saveLatePaymentPenaltyConfig']);
    $app->delete('/api/school/late-payment-penalty/config', [SchoolAdminController::class, 'deleteLatePaymentPenaltyConfig']);
    $app->get('/api/school/late-payment-penalty/config/check', [SchoolAdminController::class, 'checkLatePaymentPenaltyConfig']);
    $app->get('/api/school/late-payment-penalty/history', [SchoolAdminController::class, 'getLatePaymentPenaltyHistory']);

    // School Finance Settings Management
    $app->get('/api/school/finance-settings', [SchoolAdminController::class, 'getFinanceSettings']);
    $app->post('/api/school/finance-settings', [SchoolAdminController::class, 'saveFinanceSettings']);


    $app->get('/api/school/master-catalog', [SchoolAdminController::class, 'getMasterCatalog']);
    $app->get('/api/school/classes/access', [SchoolAdminController::class, 'getClassesAccess']);
    $app->get('/api/school/classes/permissions', [SchoolAdminController::class, 'getClassesPermissions']);
    $app->post('/api/school/classes/permissions', [SchoolAdminController::class, 'setClassesPermission']);
    $app->get('/api/school/classes', [SchoolAdminController::class, 'getClasses']);
    $app->post('/api/school/classes', [SchoolAdminController::class, 'createClass']);
    $app->put('/api/school/classes', [SchoolAdminController::class, 'updateClass']);
    $app->delete('/api/school/classes', [SchoolAdminController::class, 'deleteClass']);
    $app->post('/api/school/classes/transfer-students', [SchoolAdminController::class, 'transferStudents']);
    $app->delete('/api/school/classes/sections', [SchoolAdminController::class, 'deleteSection']);
    $app->get('/api/school/classes/{class_id}/next-roll-no', [SchoolAdminController::class, 'getNextRollNo']);
    $app->get('/api/school/academic-years', [SchoolAdminController::class, 'getAcademicYears']);
    $app->post('/api/school/academic-years', [SchoolAdminController::class, 'createAcademicYear']);
    $app->post('/api/school/academic-years/{id}/activate', [SchoolAdminController::class, 'activateAcademicYear']);
    $app->post('/api/school/academic-years/{id}/migrate', [SchoolAdminController::class, 'migrateAcademicYear']);
    $app->get('/api/school/attendance', [SchoolAdminController::class, 'getAttendance']);
    $app->post('/api/school/attendance', [SchoolAdminController::class, 'markAttendance']);
    $app->get('/api/school/attendance/leaderboard', [SchoolAdminController::class, 'getAttendanceLeaderboard']);

    // Teacher Attendance Admin Routes
    $app->get('/api/school/teacher-attendance', [SchoolAdminController::class, 'getTeacherAttendance']);
    $app->post('/api/school/teacher-attendance', [SchoolAdminController::class, 'markTeacherAttendance']);
    $app->get('/api/school/teacher-attendance/report', [SchoolAdminController::class, 'getTeacherAttendanceReport']);
    $app->get('/api/school/teacher-attendance/settings', [SchoolAdminController::class, 'getTeacherAttendanceSettings']);
    $app->post('/api/school/teacher-attendance/settings', [SchoolAdminController::class, 'saveTeacherAttendanceSettings']);
    $app->get('/api/school/teacher-attendance/qr-token', [SchoolAdminController::class, 'getTeacherAttendanceQrToken']);
    $app->post('/api/school/teacher-attendance/qr-token/refresh', [SchoolAdminController::class, 'refreshTeacherAttendanceQrToken']);
    $app->post('/api/school/teacher-attendance/check-late-alerts', [SchoolAdminController::class, 'checkLateTeacherAlerts']);
    $app->get('/api/school/holidays', [SchoolAdminController::class, 'getHolidays']);
    $app->post('/api/school/holidays', [SchoolAdminController::class, 'createHoliday']);
    $app->put('/api/school/holidays/{id}', [SchoolAdminController::class, 'updateHoliday']);
    $app->delete('/api/school/holidays/{id}', [SchoolAdminController::class, 'deleteHoliday']);
    $app->get('/api/school/exams', [SchoolAdminController::class, 'getExams']);
    $app->post('/api/school/exams', [SchoolAdminController::class, 'createExam']);
    $app->get('/api/school/exam-marks', [SchoolAdminController::class, 'getExamMarks']);
    $app->post('/api/school/exam-marks', [SchoolAdminController::class, 'enterMarks']);

    // New Exams System
    $app->get('/api/school/exams-new', [SchoolAdminController::class, 'getExaminations']);
    $app->post('/api/school/exams-new', [SchoolAdminController::class, 'createExamination']);
    $app->get('/api/school/exams-new/{id}', [SchoolAdminController::class, 'getExaminationDetails']);
    $app->put('/api/school/exams-new/{id}', [SchoolAdminController::class, 'updateExamination']);
    $app->delete('/api/school/exams-new/{id}', [SchoolAdminController::class, 'deleteExamination']);
    $app->post('/api/school/exams-new/{id}/request-delete-otp', [SchoolAdminController::class, 'requestExamDeleteOtp']);
    $app->get('/api/school/exams-new/{id}/all-schemes', [SchoolAdminController::class, 'getAllExamSchemes']);
    $app->get('/api/school/exams-new/{id}/timetable', [SchoolAdminController::class, 'getExamTimetable']);
    $app->post('/api/school/exams-new/{id}/timetable', [SchoolAdminController::class, 'saveExamTimetable']);
    $app->get('/api/school/exams-new/{id}/marks', [SchoolAdminController::class, 'getExamMarksSheet']);
    $app->post('/api/school/exams-new/{id}/marks', [SchoolAdminController::class, 'saveExamMark']);
    $app->post('/api/school/exams-new/{id}/publish', [SchoolAdminController::class, 'publishExamResults']);
    $app->post('/api/school/exams-new/{id}/publish-scheme', [SchoolAdminController::class, 'publishExamScheme']);
    $app->post('/api/school/exams-new/{id}/unpublish-scheme', [SchoolAdminController::class, 'unpublishExamScheme']);
    $app->post('/api/school/exams-new/{id}/publish-admit-card', [SchoolAdminController::class, 'publishExamAdmitCards']);
    $app->post('/api/school/exams-new/{id}/unpublish-admit-card', [SchoolAdminController::class, 'unpublishExamAdmitCards']);
    $app->get('/api/school/exams-new/{id}/report-cards', [SchoolAdminController::class, 'getReportCards']);
    $app->get('/api/school/exams-new/{id}/report-cards-print', [SchoolAdminController::class, 'getExamReportCardsPrintHtml']);
    $app->get('/api/school/exams-new/{id}/class-status', [SchoolAdminController::class, 'getExamClassStatuses']);
    $app->get('/api/school/exams-new/{id}/instructions', [SchoolAdminController::class, 'getExamInstructions']);
    $app->post('/api/school/exams-new/{id}/instructions', [SchoolAdminController::class, 'saveExamInstructions']);
    $app->get('/api/school/exams-new/{id}/seating-plan', [SchoolAdminController::class, 'getSeatingPlan']);
    $app->post('/api/school/exams-new/{id}/seating-plan/preview', [SchoolAdminController::class, 'previewSeatingPlan']);
    $app->post('/api/school/exams-new/{id}/seating-plan', [SchoolAdminController::class, 'generateSeatingPlan']);
    $app->delete('/api/school/exams-new/{id}/seating-plan', [SchoolAdminController::class, 'deleteSeatingPlan']);
    
    // Grade configurations
    $app->get('/api/school/grade-configurations', [SchoolAdminController::class, 'getGradeConfigurations']);
    $app->post('/api/school/grade-configurations', [SchoolAdminController::class, 'saveGradeConfigurations']);

    // Report Card Templates
    $app->get('/api/school/report-card-templates', [SchoolAdminController::class, 'getReportCardTemplates']);
    $app->get('/api/school/report-card-templates/{theme}/preview-html', [SchoolAdminController::class, 'getReportCardTemplatePreviewHtml']);
    $app->post('/api/school/report-card-templates/select', [SchoolAdminController::class, 'selectReportCardTemplate']);
    $app->get('/api/school/fee-structures', [SchoolAdminController::class, 'getFeeStructures']);
    $app->post('/api/school/fee-structures', [SchoolAdminController::class, 'createFeeStructure']);
    $app->get('/api/school/fee-payments', [SchoolAdminController::class, 'getFeePayments']);
    $app->get('/api/school/collection-history', [SchoolAdminController::class, 'getCollectionHistory']);
    $app->post('/api/school/fee-payments', [SchoolAdminController::class, 'createFeePayment']);
    $app->delete('/api/school/fee-payments/{id}', [SchoolAdminController::class, 'deleteFeePayment']);

    $app->get('/api/school/class-fee-configurations', [SchoolAdminController::class, 'getClassFeeConfigurations']);
    $app->post('/api/school/class-fee-configurations', [SchoolAdminController::class, 'saveClassFeeConfiguration']);
    $app->post('/api/school/class-fee-configurations/lock', [SchoolAdminController::class, 'lockClassFeeConfiguration']);

    $app->get('/api/school/class-course-fee-configurations', [SchoolAdminController::class, 'getClassCourseFeeConfigurations']);
    $app->post('/api/school/class-course-fee-configurations', [SchoolAdminController::class, 'saveClassCourseFeeConfiguration']);

    // Fee Follow-up System
    $app->get('/api/school/fee-follow-ups', [SchoolAdminController::class, 'getFeeFollowUps']);
    $app->post('/api/school/fee-follow-ups', [SchoolAdminController::class, 'createFeeFollowUp']);
    $app->get('/api/school/fee-follow-ups/{id}', [SchoolAdminController::class, 'getFeeFollowUpDetails']);
    $app->put('/api/school/fee-follow-ups/{id}', [SchoolAdminController::class, 'updateFeeFollowUp']);
    $app->delete('/api/school/fee-follow-ups/{id}', [SchoolAdminController::class, 'deleteFeeFollowUp']);
    $app->put('/api/school/fee-follow-ups/{id}/extend', [SchoolAdminController::class, 'extendFeeFollowUp']);
    $app->put('/api/school/fee-follow-ups/{id}/status', [SchoolAdminController::class, 'updateFeeFollowUpStatus']);
    $app->post('/api/school/fee-follow-ups/{id}/notes', [SchoolAdminController::class, 'addFollowUpNote']);
    $app->post('/api/school/fee-follow-ups/{id}/contacted', [SchoolAdminController::class, 'markFollowUpContacted']);
    $app->get('/api/school/students/{id}/outstanding-fee', [SchoolAdminController::class, 'getStudentOutstandingFee']);
    $app->get('/api/school/students/{id}/follow-ups', [SchoolAdminController::class, 'getStudentFollowUps']);
    $app->get('/api/school/students/{id}/active-follow-up', [SchoolAdminController::class, 'getStudentActiveFollowUp']);
    
    // Persisted Dashboard Notifications
    $app->get('/api/school/notifications', [SchoolAdminController::class, 'getNotifications']);
    $app->post('/api/school/notifications/{id}/read', [SchoolAdminController::class, 'markNotificationRead']);
    $app->delete('/api/school/notifications/{id}', [SchoolAdminController::class, 'deleteNotification']);
    $app->post('/api/school/badges/seen', [SchoolAdminController::class, 'markFeatureBadgeSeen']);

    // Announcements Domain
    $app->get('/api/school/announcements', [SchoolAdminController::class, 'getAnnouncements']);
    $app->post('/api/school/announcements', [SchoolAdminController::class, 'createAnnouncement']);
    $app->post('/api/school/announcements/upload-audio', [SchoolAdminController::class, 'uploadAnnouncementAudio']);
    $app->put('/api/school/announcements/{id}', [SchoolAdminController::class, 'updateAnnouncement']);
    $app->delete('/api/school/announcements/{id}', [SchoolAdminController::class, 'deleteAnnouncement']);

    // Leave Requests System
    $app->get('/api/school/leave-requests', [LeaveRequestController::class, 'getLeaveRequests']);
    $app->get('/api/school/leave-requests/disabled-dates', [LeaveRequestController::class, 'getDisabledDates']);
    $app->post('/api/school/leave-requests', [LeaveRequestController::class, 'applyLeaveRequest']);
    $app->put('/api/school/leave-requests/{id}/status', [LeaveRequestController::class, 'updateLeaveStatus']);
    $app->put('/api/school/leave-requests/{id}/cancel', [LeaveRequestController::class, 'cancelLeaveRequest']);
    $app->post('/api/school/leave-requests/upload', [LeaveRequestController::class, 'uploadAttachment']);
    $app->get('/api/parent/children', [LeaveRequestController::class, 'getChildren']);

    // Credentials management
    $app->get('/api/school/credentials/{role}/{id}', [SchoolAdminController::class, 'getCredentials']);
    $app->post('/api/school/credentials/generate', [SchoolAdminController::class, 'generateCredentials']);

    $app->get('/api/school/timetable/access', [SchoolAdminController::class, 'getTimetableAccess']);
    $app->get('/api/school/timetable/permissions', [SchoolAdminController::class, 'getTimetablePermissions']);
    $app->post('/api/school/timetable/permissions', [SchoolAdminController::class, 'setTimetablePermission']);
    $app->get('/api/school/timetable', [SchoolAdminController::class, 'getTimetable']);
    $app->post('/api/school/timetable', [SchoolAdminController::class, 'addTimetablePeriod']);
    $app->delete('/api/school/timetable/{id}', [SchoolAdminController::class, 'deleteTimetablePeriod']);
    $app->post('/api/school/timetable/delete-day', [SchoolAdminController::class, 'deleteDayTimetable']);
    $app->post('/api/school/timetable/backup', [SchoolAdminController::class, 'assignBackupTeacher']);
    $app->post('/api/school/timetable/replace', [SchoolAdminController::class, 'replaceTeacher']);
    $app->post('/api/school/timetable/publish', [SchoolAdminController::class, 'publishTimetable']);
    $app->post('/api/school/timetable/paste', [SchoolAdminController::class, 'pasteTimetableSchedule']);

    $app->get('/api/school/subjects', [SchoolAdminController::class, 'getSubjects']);
    $app->post('/api/school/subjects', [SchoolAdminController::class, 'createSubject']);
    $app->put('/api/school/subjects/{id}', [SchoolAdminController::class, 'updateSubject']);
    $app->delete('/api/school/subjects/{id}', [SchoolAdminController::class, 'deleteSubject']);

    $app->get('/api/school/period-configurations', [SchoolAdminController::class, 'getPeriodConfigurations']);
    $app->get('/api/school/timetable-settings', [SchoolAdminController::class, 'getTimetableSettings']);
    $app->post('/api/school/timetable-settings', [SchoolAdminController::class, 'saveTimetableSettings']);

    $app->get('/api/school/profile', [SchoolAdminController::class, 'getSchoolProfile']);
    $app->post('/api/school/profile', [SchoolAdminController::class, 'updateSchoolProfile']);
    $app->post('/api/school/profile/logo', [SchoolAdminController::class, 'uploadSchoolLogo']);
    $app->delete('/api/school/profile/logo', [SchoolAdminController::class, 'removeSchoolLogo']);
    $app->post('/api/school/profile/signature', [SchoolAdminController::class, 'uploadPrincipalSignature']);
    $app->delete('/api/school/profile/signature', [SchoolAdminController::class, 'removePrincipalSignature']);
    $app->get('/api/school/plans', [SchoolAdminController::class, 'getActivePlans']);
    $app->get('/api/school/subscriptions', [SchoolAdminController::class, 'getSubscriptionHistory']);

    // Menu Permissions & Class Assignments
    $app->get('/api/school/menu-permissions', [SchoolAdminController::class, 'getMenuPermissions']);
    $app->post('/api/school/menu-permissions', [SchoolAdminController::class, 'saveMenuPermissions']);
    $app->get('/api/school/class-teacher-assignments', [SchoolAdminController::class, 'getClassTeacherAssignments']);
    $app->post('/api/school/class-teacher-assignments', [SchoolAdminController::class, 'saveClassTeacherAssignments']);
    $app->get('/api/school/my-permissions', [SchoolAdminController::class, 'getMyPermissions']);

    // Security Domain
    $app->get('/api/school/security/audit-logs', [SchoolAdminController::class, 'getSchoolAuditLogs']);
    $app->post('/api/school/security/audit-logs/log', [SchoolAdminController::class, 'logClientAuditAction']);
    $app->get('/api/school/security/login-history', [SchoolAdminController::class, 'getSchoolLoginHistory']);

    // Public Achievements Gallery & Media Base64 Domain
    $app->get('/api/school/achievements', [SchoolAdminController::class, 'getAchievements']);
    $app->get('/api/school/achievements/{id}/report-card', [SchoolAdminController::class, 'getAchievementReportCard']);
    // Account deletion (PF-04) — user-facing, any authenticated role.
    $app->get('/api/account/deletion-request', [AuthController::class, 'getAccountDeletionRequest']);
    $app->post('/api/account/deletion-request', [AuthController::class, 'requestAccountDeletion']);
    $app->delete('/api/account/deletion-request/{id}', [AuthController::class, 'cancelAccountDeletion']);

    // Account deletion queue — school admin fulfils the requests.
    $app->get('/api/school/account-deletion-requests', [SchoolAdminController::class, 'getAccountDeletionRequests']);
    $app->post('/api/school/account-deletion-requests/{id}/resolve', [SchoolAdminController::class, 'resolveAccountDeletionRequest']);

    $app->get('/api/common/media', [SchoolAdminController::class, 'streamMedia']);
    $app->get('/api/common/media-base64', [SchoolAdminController::class, 'getMediaBase64']);

    // Teacher Domain
    $app->get('/api/teacher/dashboard', [TeacherController::class, 'getDashboard']);
    $app->get('/api/teacher/classes', [TeacherController::class, 'getMyClasses']);
    $app->get('/api/teacher/students', [TeacherController::class, 'getStudentList']);
    $app->get('/api/teacher/outstanding', [TeacherController::class, 'getOutstanding']);
    $app->post('/api/teacher/attendance', [TeacherController::class, 'markAttendance']);
    $app->get('/api/teacher/attendance', [TeacherController::class, 'getAttendanceHistory']);
    $app->post('/api/teacher/attendance/scan-qr', [TeacherController::class, 'scanTeacherAttendanceQr']);
    $app->get('/api/teacher/attendance/my-history', [TeacherController::class, 'getMyTeacherAttendanceHistory']);
    $app->get('/api/teacher/assignments', [TeacherController::class, 'getAssignments']);
    $app->post('/api/teacher/assignments', [TeacherController::class, 'createAssignment']);
    $app->get('/api/teacher/materials', [TeacherController::class, 'getMaterials']);
    $app->post('/api/teacher/materials', [TeacherController::class, 'createMaterial']);
    $app->get('/api/teacher/exams', [TeacherController::class, 'getExams']);
    $app->post('/api/teacher/marks', [TeacherController::class, 'enterMarks']);
    $app->get('/api/teacher/exams-new', [TeacherController::class, 'getExamsList']);
    $app->get('/api/teacher/exams-new/{id}/details', [TeacherController::class, 'getExamDetails']);
    $app->get('/api/teacher/exams-new/{id}/marks-sheet', [TeacherController::class, 'getMarksSheet']);
    $app->post('/api/teacher/exams-new/{id}/marks-sheet', [TeacherController::class, 'saveMarksSheet']);
    $app->get('/api/teacher/schedule/today', [TeacherController::class, 'getTodaySchedule']);
    $app->get('/api/teacher/salaries', [TeacherController::class, 'getSalaries']);
    $app->get('/api/teacher/salaries/receipt', [TeacherController::class, 'getSalarySlip']);
    $app->get('/api/teacher/notifications', [TeacherController::class, 'getNotifications']);
    $app->post('/api/teacher/notifications/{id}/read', [TeacherController::class, 'markNotificationRead']);
    $app->delete('/api/teacher/notifications/{id}', [TeacherController::class, 'deleteNotification']);

    // Student / Parent Domain
    $app->get('/api/student/dashboard', [StudentController::class, 'getDashboard']);
    $app->get('/api/student/timetable', [StudentController::class, 'getTimetable']);
    $app->get('/api/student/attendance', [StudentController::class, 'getAttendance']);
    $app->get('/api/student/results', [StudentController::class, 'getExamResults']);
    $app->get('/api/student/exams-new', [StudentController::class, 'getExamsList']);
    $app->get('/api/student/exams-new/{id}/details', [StudentController::class, 'getExamDetails']);
    $app->get('/api/student/exams-new/report-cards', [StudentController::class, 'getPublishedReportCards']);
    $app->get('/api/student/assignments', [StudentController::class, 'getAssignments']);
    $app->get('/api/student/fees', [StudentController::class, 'getFees']);
    $app->get('/api/student/fee-payments', [StudentController::class, 'getFeePayments']);
    $app->get('/api/student/fees/card', [StudentController::class, 'getFeesCard']);
    $app->get('/api/student/fees/receipt', [StudentController::class, 'getFeeReceipt']);
    $app->get('/api/student/materials', [StudentController::class, 'getMaterials']);
    $app->get('/api/student/notifications', [StudentController::class, 'getNotifications']);
    $app->post('/api/student/notifications/read-all', [StudentController::class, 'markAllNotificationsRead']);
    $app->post('/api/student/notifications/{id}/read', [StudentController::class, 'markNotificationRead']);
    $app->delete('/api/student/notifications/{id}', [StudentController::class, 'deleteNotification']);

    // Homework Module
    $app->post('/api/homework/upload-attachment', [HomeworkController::class, 'uploadAttachment']);
    $app->get('/api/teacher/homework', [HomeworkController::class, 'getTeacherHomework']);
    $app->post('/api/teacher/homework', [HomeworkController::class, 'createHomework']);
    $app->put('/api/teacher/homework/{id}', [HomeworkController::class, 'updateHomework']);
    $app->delete('/api/teacher/homework/{id}', [HomeworkController::class, 'deleteHomework']);
    $app->get('/api/student/homework', [HomeworkController::class, 'getStudentHomework']);
    $app->get('/uploads/{filename:.+}', [HomeworkController::class, 'serveUpload']);

    // Test Series Module
    $app->get('/api/teacher/test-series/access', [TestSeriesController::class, 'getAccess']);
    $app->get('/api/teacher/test-series/permissions', [TestSeriesController::class, 'getPermissions']);
    $app->post('/api/teacher/test-series/permissions', [TestSeriesController::class, 'setPermission']);
    $app->post('/api/teacher/test-series/upload-image', [TestSeriesController::class, 'uploadImage']);
    $app->get('/api/teacher/test-series', [TestSeriesController::class, 'listForTeacher']);
    $app->post('/api/teacher/test-series', [TestSeriesController::class, 'create']);
    $app->get('/api/teacher/test-series/drafts', [TestSeriesController::class, 'listDrafts']);
    $app->post('/api/teacher/test-series/drafts', [TestSeriesController::class, 'saveDraft']);
    $app->delete('/api/teacher/test-series/drafts/{id}', [TestSeriesController::class, 'deleteDraft']);
    $app->get('/api/teacher/test-series/{id}', [TestSeriesController::class, 'getTeacherDetail']);
    $app->put('/api/teacher/test-series/{id}', [TestSeriesController::class, 'update']);
    $app->delete('/api/teacher/test-series/{id}', [TestSeriesController::class, 'delete']);
    $app->get('/api/teacher/test-series/{id}/leaderboard', [TestSeriesController::class, 'getTeacherLeaderboard']);

    $app->get('/api/student/test-series', [TestSeriesController::class, 'listForStudent']);
    $app->get('/api/student/test-series/{id}/attempt', [TestSeriesController::class, 'startAttempt']);
    $app->post('/api/student/test-series/{id}/pause', [TestSeriesController::class, 'pauseAttempt']);
    $app->post('/api/student/test-series/{id}/submit', [TestSeriesController::class, 'submitAttempt']);
    $app->get('/api/student/test-series/{id}/leaderboard', [TestSeriesController::class, 'getStudentLeaderboard']);

    // Word Builder Game endpoints
    $app->get('/api/student/game/word-builder/progress', [VocabularyController::class, 'getGameProgress']);
    $app->post('/api/student/game/word-builder/progress', [VocabularyController::class, 'syncGameProgress']);
    $app->post('/api/student/game/word-builder/claim-daily', [StudentController::class, 'claimDailyLogin']);

    // Gamification & Challenges
    $app->get('/api/student/vocabulary/challenge/daily', [VocabularyController::class, 'getDailyChallenge']);
    $app->post('/api/student/vocabulary/challenge/daily', [VocabularyController::class, 'submitDailyChallenge']);
    $app->get('/api/student/vocabulary/challenge/weekly', [VocabularyController::class, 'getWeeklyChallenge']);
    $app->post('/api/student/vocabulary/challenge/weekly', [VocabularyController::class, 'submitWeeklyChallenge']);
    $app->get('/api/student/vocabulary/leaderboard', [VocabularyController::class, 'getLeaderboard']);
    $app->get('/api/student/vocabulary/achievements', [VocabularyController::class, 'getAchievements']);

    // Dashboard Analytics Reports
    $app->get('/api/parent/vocabulary/report', [VocabularyController::class, 'getParentReport']);
    $app->get('/api/teacher/vocabulary/report', [VocabularyController::class, 'getTeacherReport']);
    $app->get('/api/school/vocabulary/analytics', [VocabularyController::class, 'getSchoolAnalytics']);

    // Mobile Notices Domain
    $app->get('/api/student/announcements', [StudentController::class, 'getActiveNotices']);
    $app->get('/api/student/announcements/unread-count', [StudentController::class, 'getUnreadNoticesCount']);
    $app->post('/api/student/announcements/read-all', [StudentController::class, 'markAllNoticesRead']);
    $app->post('/api/student/announcements/{id}/read', [StudentController::class, 'markNoticeRead']);

    // Push Notifications — device registration is role-agnostic, so these are
    // shared rather than duplicated per domain like the read endpoints above.
    $app->post('/api/notifications/device', [DeviceTokenController::class, 'register']);
    $app->delete('/api/notifications/device', [DeviceTokenController::class, 'unregister']);
    $app->get('/api/notifications/catalog', [DeviceTokenController::class, 'catalog']);
    $app->post('/api/notifications/test-push', [DeviceTokenController::class, 'testPush']);
};
