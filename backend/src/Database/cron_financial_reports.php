<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

// CLI scripts don't go through App::create(), so match the app's timezone here;
// otherwise date() uses the server default (often UTC) and day/time checks drift.
date_default_timezone_set('Asia/Kolkata');

use App\Domain\SchoolAdmin\Services\ExcelGenerator;
use App\Domain\SchoolAdmin\Services\SmtpMailer;

// 1. Load .env file from api root
$envFile = __DIR__ . '/../../.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
        [$key, $val] = explode('=', $line, 2);
        $val = trim($val, " \t\"'");
        putenv(trim($key) . '=' . $val);
    }
}

$host   = getenv('DB_HOST') ?: 'db';
$dbname = getenv('DB_NAME') ?: 'shiksha_pilot';
$user   = getenv('DB_USER') ?: 'root';
$pass   = getenv('DB_PASS') ?: 'admin123';

$logFile = __DIR__ . '/../../sent_emails.log';

function cron_log(string $msg) {
    global $logFile;
    file_put_contents($logFile, "[" . date('Y-m-d H:i:s') . "] [CRON_FINANCIAL_REPORTS] " . $msg . "\n", FILE_APPEND);
    echo $msg . "\n";
}

cron_log("Starting automatic monthly financial report scheduler...");

try {
    $pdo = new PDO("mysql:host={$host};dbname={$dbname};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $e) {
    cron_log("Database connection failed: " . $e->getMessage());
    exit(1);
}

try {
    // 1. Get all schools in the system
    $stmtSchools = $pdo->prepare("SELECT id, name, contact_email FROM schools");
    $stmtSchools->execute();
    $schools = $stmtSchools->fetchAll();

    foreach ($schools as $school) {
        $schoolId = (int)$school['id'];
        $schoolName = $school['name'];

        // 2. Get eligible academic years for this school (status ACTIVE only)
        $stmtYears = $pdo->prepare("SELECT * FROM academic_years WHERE school_id = :sid AND status = 'ACTIVE'");
        $stmtYears->execute([':sid' => $schoolId]);
        $years = $stmtYears->fetchAll();

        foreach ($years as $year) {
            $yearId = (int)$year['id'];
            $yearName = $year['name'];
            $ayStart = $year['start_date'];
            $ayEnd = $year['end_date'];
            $today = date('Y-m-d');

            $currentMonthStart = date('Y-m-01', strtotime($ayStart));

            while ($currentMonthStart <= $ayEnd) {
                $monthEnd = date('Y-m-t', strtotime($currentMonthStart));

                // If current month is not completed yet, stop
                if ($today <= $monthEnd) {
                    break;
                }

                $stmtCheckDup = $pdo->prepare("
                    SELECT COUNT(*) FROM financial_reports 
                    WHERE school_id = :sid AND (
                        (`from_date` = :f1 AND `to_date` = :t1)
                        OR (`from_date` <= :f2 AND `to_date` >= :t2)
                    )
                ");
                $stmtCheckDup->execute([
                    ':sid' => $schoolId,
                    ':f1' => $currentMonthStart,
                    ':t1' => $monthEnd,
                    ':f2' => $currentMonthStart,
                    ':t2' => $monthEnd
                ]);

                if ((int)$stmtCheckDup->fetchColumn() > 0) {
                    $currentMonthStart = date('Y-m-d', strtotime($currentMonthStart . ' +1 month'));
                    continue;
                }

                $from = $currentMonthStart;
                $to = $monthEnd;
                $fromTs = $from . ' 00:00:00';
                $toTs = $to . ' 23:59:59';

                // 6. Compute financial metrics for the period using Academic Year ownership
                // Fees collected
                $stmtFees = $pdo->prepare("
                    SELECT COALESCE(SUM(amount_paid), 0) 
                    FROM fee_payments 
                    WHERE school_id = :sid 
                      AND academic_year_id = :ayid
                      AND status = 'PAID'
                      AND created_at >= :from_ts AND created_at <= :to_ts
                ");
                $stmtFees->execute([
                    ':sid' => $schoolId,
                    ':ayid' => $yearId,
                    ':from_ts' => $fromTs,
                    ':to_ts' => $toTs
                ]);
                $tuitionCollected = (float)$stmtFees->fetchColumn();

                // Additional fees
                $stmtAddFees = $pdo->prepare("
                    SELECT COALESCE(SUM(afp.amount), 0) 
                    FROM additional_fee_payments afp
                    JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
                    WHERE afp.school_id = :sid 
                      AND afp.status = 'Paid' 
                      AND aft.academic_year_id = :ayid 
                      AND afp.updated_at >= :from_ts AND afp.updated_at <= :to_ts
                ");
                $stmtAddFees->execute([
                    ':sid' => $schoolId,
                    ':ayid' => $yearId,
                    ':from_ts' => $fromTs,
                    ':to_ts' => $toTs
                ]);
                $addFeesCollected = (float)$stmtAddFees->fetchColumn();

                $totalFees = $tuitionCollected + $addFeesCollected;

                // Salaries paid
                $stmtSalaries = $pdo->prepare("
                    SELECT COALESCE(SUM(amount_paid), 0) 
                    FROM staff_payments 
                    WHERE school_id = :sid 
                      AND academic_year_id = :ayid 
                      AND created_at >= :from_ts AND created_at <= :to_ts
                ");
                $stmtSalaries->execute([
                    ':sid' => $schoolId,
                    ':ayid' => $yearId,
                    ':from_ts' => $fromTs,
                    ':to_ts' => $toTs
                ]);
                $salariesPaid = (float)$stmtSalaries->fetchColumn();

            // Expenses paid (only approved expenses)
            $stmtExpenses = $pdo->prepare("
                SELECT COALESCE(SUM(amount), 0) 
                FROM school_expenses 
                WHERE school_id = :sid 
                  AND (approval_status IS NULL OR approval_status = 'Approved')
                  AND academic_year_id = :ayid 
                  AND created_at >= :from_ts AND created_at <= :to_ts
            ");
            $stmtExpenses->execute([
                ':sid' => $schoolId,
                ':ayid' => $yearId,
                ':from_ts' => $fromTs,
                ':to_ts' => $toTs
            ]);
            $expensesPaid = (float)$stmtExpenses->fetchColumn();

            $totalExpenses = $salariesPaid + $expensesPaid;
            $profitLoss = $totalFees - $totalExpenses;

            // 7. Auto-generate Financial Report REP-XXX with status 'Pending'
            if ($yearId !== null) {
                $stmtReports = $pdo->prepare("
                    SELECT report_id FROM financial_reports 
                    WHERE school_id = :sid AND academic_year_id = :ayid
                ");
                $stmtReports->execute([':sid' => $schoolId, ':ayid' => $yearId]);
            } else {
                $stmtReports = $pdo->prepare("
                    SELECT report_id FROM financial_reports 
                    WHERE school_id = :sid AND academic_year_id IS NULL
                ");
                $stmtReports->execute([':sid' => $schoolId]);
            }
            $existingReportIds = $stmtReports->fetchAll(PDO::FETCH_COLUMN);

            $maxSeq = 0;
            foreach ($existingReportIds as $repId) {
                if (preg_match('/REP-(\d+)/i', $repId, $matches)) {
                    $num = (int)$matches[1];
                    if ($num > $maxSeq) {
                        $maxSeq = $num;
                    }
                }
            }
            $reportId = 'REP-' . str_pad((string)($maxSeq + 1), 3, '0', STR_PAD_LEFT);

            $stmtIns = $pdo->prepare("
                INSERT INTO financial_reports (school_id, academic_year_id, report_id, `from_date`, `to_date`, fees_collected, salary_paid, profit_loss, status)
                VALUES (:sid, :ayid, :report_id, :from_date, :to_date, :fees_collected, :salary_paid, :profit_loss, 'Pending')
            ");
            $stmtIns->execute([
                ':sid' => $schoolId,
                ':ayid' => $yearId,
                ':report_id' => $reportId,
                ':from_date' => $from,
                ':to_date' => $to,
                ':fees_collected' => $totalFees,
                ':salary_paid' => $totalExpenses,
                ':profit_loss' => $profitLoss
            ]);

            $newReportId = (int)$pdo->lastInsertId();
            $stmtNewReport = $pdo->prepare("SELECT * FROM financial_reports WHERE id = :id LIMIT 1");
            $stmtNewReport->execute([':id' => $newReportId]);
            $newReport = $stmtNewReport->fetch();

            // Find bounds of transactions contributing to this report
            $stmtPrev = $pdo->prepare("
                SELECT * FROM financial_reports 
                WHERE school_id = :sid AND created_at < :created_at 
                ORDER BY created_at DESC LIMIT 1
            ");
            $stmtPrev->execute([':sid' => $schoolId, ':created_at' => $newReport['created_at']]);
            $prevReport = $stmtPrev->fetch();

            if ($prevReport) {
                $from_ts = $prevReport['created_at'];
                $operator = '>';
            } else {
                $from_ts = $newReport['from_date'] . ' 00:00:00';
                $operator = '>=';
            }

            $createdDate = date('Y-m-d', strtotime($newReport['created_at']));
            if ($newReport['to_date'] === $createdDate) {
                $to_ts = $newReport['created_at'];
            } else {
                $to_ts = $newReport['to_date'] . ' 23:59:59';
            }

            // Fetch Student Fee Collections
            $stmtFeeList = $pdo->prepare("
                SELECT 
                    fp.id,
                    fp.receipt_no,
                    fp.student_id,
                    fp.created_at AS deposit_time, 
                    s.name AS student_name, 
                    c.name AS class_name, 
                    c.section AS class_section,
                    c.id AS class_id, 
                    s.roll_no, 
                    'Monthly Fee' AS fee_type, 
                    fp.fee_month AS months_covered, 
                    COALESCE(fp.discount_amount, 0) AS discount_amount,
                    fp.amount_paid AS amount,
                    COALESCE(u.phone, '') AS collector_phone,
                    COALESCE(fp.collected_by, 'School Admin') AS collected_by,
                    'monthly' AS item_type
                FROM fee_payments fp
                JOIN students s ON fp.student_id = s.id
                LEFT JOIN classes c ON s.class_id = c.id
                LEFT JOIN users u ON (u.name COLLATE utf8mb4_unicode_ci = fp.collected_by COLLATE utf8mb4_unicode_ci AND u.school_id = fp.school_id)
                WHERE fp.school_id = :sid 
                  AND LOWER(fp.status) IN ('paid', 'partial')
                  AND fp.created_at {$operator} :from_ts 
                  AND fp.created_at <= :to_ts
            ");
            $stmtFeeList->execute([':sid' => $schoolId, ':from_ts' => $from_ts, ':to_ts' => $to_ts]);
            $feePayments = $stmtFeeList->fetchAll();

            $stmtAddFeeList = $pdo->prepare("
                SELECT 
                    afph.id,
                    COALESCE(afph.receipt_no, afp.receipt_no) AS receipt_no,
                    afp.student_id,
                    afph.created_at AS deposit_time, 
                    s.name AS student_name, 
                    c.name AS class_name, 
                    c.section AS class_section,
                    c.id AS class_id, 
                    s.roll_no, 
                    aft.name AS fee_type, 
                    'N/A' AS months_covered, 
                    COALESCE(afph.discount_amount, afp.discount_amount, 0) AS discount_amount,
                    afph.amount_paid AS amount,
                    COALESCE(u.phone, '') AS collector_phone,
                    COALESCE(afph.collected_by, afp.collected_by, 'School Admin') AS collected_by,
                    'additional' AS item_type
                FROM additional_fee_payment_history afph
                JOIN additional_fee_payments afp ON afph.payment_id = afp.id
                JOIN students s ON afp.student_id = s.id
                LEFT JOIN classes c ON s.class_id = c.id
                JOIN additional_fee_types aft ON afp.fee_type_id = aft.id
                LEFT JOIN users u ON (u.name COLLATE utf8mb4_unicode_ci = afph.collected_by COLLATE utf8mb4_unicode_ci AND u.school_id = afp.school_id)
                WHERE afp.school_id = :sid 
                  AND afph.created_at {$operator} :from_ts 
                  AND afph.created_at <= :to_ts
            ");
            $stmtAddFeeList->execute([':sid' => $schoolId, ':from_ts' => $from_ts, ':to_ts' => $to_ts]);
            $addPayments = $stmtAddFeeList->fetchAll();

            $feeCollections = ExcelGenerator::consolidateFeeCollections(array_merge($feePayments, $addPayments));

            $stmtSalaryList = $pdo->prepare("
                SELECT 
                    st.name AS description, 
                    CONCAT(
                        'Salary Payment',
                        CASE 
                            WHEN sp.payment_month IS NOT NULL AND sp.payment_month != '' THEN CONCAT(' (', REPLACE(sp.payment_month, 'Previous Year - ', ''), ')')
                            ELSE ''
                        END,
                        CASE 
                            WHEN ay.name IS NOT NULL AND ay.name != '' THEN CONCAT(' [', ay.name, ']')
                            ELSE ''
                        END
                    ) AS category, 
                    COALESCE(sp.payment_date, DATE(sp.created_at)) AS expense_date, 
                    sp.created_at,
                    sp.amount_paid AS amount,
                    CASE
                        WHEN u.id IS NULL OR UPPER(COALESCE(u.role, '')) IN ('SCHOOL_ADMIN', 'ADMIN') THEN ''
                        ELSE COALESCE(u.phone, '')
                    END AS added_by_phone,
                    CASE
                        WHEN u.id IS NULL OR UPPER(COALESCE(u.role, '')) IN ('SCHOOL_ADMIN', 'ADMIN') THEN 'School Admin'
                        ELSE COALESCE(NULLIF(TRIM(u.name), ''), 'School Admin')
                    END AS added_by
                FROM staff_payments sp
                JOIN staff st ON sp.staff_id = st.id
                LEFT JOIN academic_years ay ON sp.academic_year_id = ay.id
                LEFT JOIN users u ON u.id = sp.created_by
                WHERE sp.school_id = :sid 
                  AND sp.created_at {$operator} :from_ts 
                  AND sp.created_at <= :to_ts
            ");
            $stmtSalaryList->execute([':sid' => $schoolId, ':from_ts' => $from_ts, ':to_ts' => $to_ts]);
            $salaryPayments = $stmtSalaryList->fetchAll();

            $stmtExpenseList = $pdo->prepare("
                SELECT 
                    se.description, 
                    'School Expense' AS category, 
                    COALESCE(se.expense_date, DATE(se.created_at)) AS expense_date, 
                    se.created_at,
                    se.amount,
                    COALESCE(u.phone, '') AS added_by_phone,
                    COALESCE(u.name, 'School Admin') AS added_by
                FROM school_expenses se
                LEFT JOIN users u ON u.id = se.created_by
                WHERE se.school_id = :sid 
                  AND (se.approval_status IS NULL OR se.approval_status = 'Approved')
                  AND se.created_at {$operator} :from_ts 
                  AND se.created_at <= :to_ts
            ");
            $stmtExpenseList->execute([':sid' => $schoolId, ':from_ts' => $from_ts, ':to_ts' => $to_ts]);
            $expensesItems = $stmtExpenseList->fetchAll();

            $expenses = array_merge($salaryPayments, $expensesItems);
            usort($expenses, function($a, $b) {
                $timeA = !empty($a['expense_date']) ? strtotime((string)$a['expense_date']) : (!empty($a['created_at']) ? strtotime((string)$a['created_at']) : 0);
                $timeB = !empty($b['expense_date']) ? strtotime((string)$b['expense_date']) : (!empty($b['created_at']) ? strtotime((string)$b['created_at']) : 0);
                if ($timeA !== $timeB) {
                    return $timeB <=> $timeA;
                }
                $createdA = !empty($a['created_at']) ? strtotime((string)$a['created_at']) : 0;
                $createdB = !empty($b['created_at']) ? strtotime((string)$b['created_at']) : 0;
                if ($createdA !== $createdB) {
                    return $createdB <=> $createdA;
                }
                return strcmp($a['description'] ?? '', $b['description'] ?? '');
            });

            $summary = [
                'revenue' => (float)$newReport['fees_collected'],
                'expenses' => (float)$newReport['salary_paid'],
            ];

            // Excel file generation
            $excelData = ExcelGenerator::generate($feeCollections, $expenses, $summary);

            $fromFormatted = date('j F Y', strtotime($newReport['from_date']));
            $toFormatted = date('j F Y', strtotime($newReport['to_date']));
            
            $subject = "Financial Report - {$fromFormatted} to {$toFormatted}";
            
            $emailBodyHtml = "
            <p>Dear School Owner,</p>
            <p>Your financial report has been successfully generated.</p>
            <p><strong>Reporting Period:</strong><br />
            {$fromFormatted} - {$toFormatted}</p>
            <p>The attached Excel report contains:</p>
            <ul>
                <li>Collected Fees</li>
                <li>Expenses</li>
                <li>Profit/Loss Summary</li>
            </ul>
            <p>Please keep this report for your financial records.</p>
            <p>Regards,<br />
            ShikshaPilot</p>
            ";

            $toEmail = isset($school['contact_email']) ? trim((string)$school['contact_email']) : '';
            if (!empty($toEmail) && filter_var($toEmail, FILTER_VALIDATE_EMAIL) !== false) {
                $fromFile = date('j M Y', strtotime($newReport['from_date']));
                $toFile = date('j M Y', strtotime($newReport['to_date']));
                $filename = "Financial Report - {$fromFile} to {$toFile}.xlsx";
                
                try {
                    SmtpMailer::send($toEmail, $subject, $emailBodyHtml, $excelData, $filename);
                    cron_log("Successfully sent automatic financial report email to {$toEmail} for report {$reportId}.");
                } catch (Exception $e) {
                    cron_log("Failed to send automatic financial report email to {$toEmail}: " . $e->getMessage());
                }
            } else {
                cron_log("No valid email registered for School ID {$schoolId}. Skipping email send.");
            }

            cron_log("Successfully generated Financial Report {$reportId} for school ID {$schoolId} ({$schoolName}) year {$yearName} for period {$from} to {$to}.");
            $currentMonthStart = date('Y-m-d', strtotime($currentMonthStart . ' +1 month'));
        }
    }
}
    cron_log("Automatic monthly financial report scheduler execution finished successfully.");
} catch (Exception $e) {
    cron_log("Error during automatic financial report generation: " . $e->getMessage());
    exit(1);
}
